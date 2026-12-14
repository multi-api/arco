<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\Partition;
use Multiapi\Arco\Config\StorageConfig;

/**
 * The bucket policy of a storage Arco creates: anyone reads the public prefixes, and the app's
 * CloudFront distribution reads the whole bucket when `cdn` is on. One function renders the statements
 * for both the resources stack and a direct PutBucketPolicy, so the two never disagree.
 */
final class StorageBucketPolicy
{
    public const CDN_SID = 'ArcoCdnRead';

    /**
     * @param bool $intrinsic true renders the resource ARNs with Fn::Join and AWS::Partition (the stack);
     *                        false renders literal ARNs for the region's partition (a direct write)
     * @return list<array<string, mixed>>
     */
    public static function statements(AppConfig $config, StorageConfig $storage, ?string $distributionArn, bool $intrinsic): array
    {
        $bucket = $storage->bucketName($config);
        $partition = Partition::of($config->region ?? 'us-east-1');
        $resource = static fn (string $path): string|array => $intrinsic
            ? ['Fn::Join' => ['', ['arn:', ['Ref' => 'AWS::Partition'], ":s3:::{$bucket}/{$path}"]]]
            : "arn:{$partition}:s3:::{$bucket}/{$path}";

        $statements = [];
        foreach ($storage->public as $prefix) {
            $statements[] = [
                'Sid' => 'ArcoPublicRead' . (count($statements) + 1),
                'Effect' => 'Allow',
                'Principal' => '*',
                'Action' => 's3:GetObject',
                'Resource' => $resource("{$prefix}*"),
            ];
        }
        if ($storage->cdn !== null && $distributionArn !== null) {
            $statements[] = [
                'Sid' => self::CDN_SID,
                'Effect' => 'Allow',
                'Principal' => ['Service' => 'cloudfront.amazonaws.com'],
                'Action' => 's3:GetObject',
                'Resource' => $resource('*'),
                'Condition' => ['StringEquals' => ['AWS:SourceArn' => $distributionArn]],
            ];
        }
        return $statements;
    }

    /**
     * Makes the live policy carry exactly these statements for the Sids starting with "Arco"; statements
     * Arco did not write are kept. Writes only when something differs; deletes the policy when nothing is left.
     *
     * @param list<array<string, mixed>> $statements
     * @return bool whether it wrote (put or deleted)
     */
    public static function reconcile(S3Client $s3, string $bucket, array $statements): bool
    {
        $live = null;
        try {
            $result = $s3->getBucketPolicy(['Bucket' => $bucket]);
            $document = $result['Policy'];
            // A blob: the SDK returns a stream (a string only from hand-built results).
            $text = is_string($document) || $document instanceof \Stringable ? (string) $document : null;
            $decoded = $text === null ? null : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            $live = is_array($decoded) ? $decoded : null;
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchBucketPolicy') {
                throw $e;
            }
        }

        $liveStatements = [];
        if ($live !== null && isset($live['Statement']) && is_array($live['Statement'])) {
            $raw = $live['Statement'];
            // IAM lets a single statement be an object instead of a list.
            $liveStatements = array_is_list($raw) ? $raw : [$raw];
        }
        $foreign = array_values(array_filter(
            $liveStatements,
            static fn (mixed $s): bool => ! is_array($s) || ! is_string($s['Sid'] ?? null) || ! str_starts_with($s['Sid'], 'Arco'),
        ));
        $desired = array_merge($foreign, $statements);

        if (self::canonical($liveStatements) === self::canonical($desired)) {
            return false;
        }
        if ($desired === []) {
            $s3->deleteBucketPolicy(['Bucket' => $bucket]);
            return true;
        }
        $policy = ['Version' => '2012-10-17', 'Statement' => $desired];
        $s3->putBucketPolicy(['Bucket' => $bucket, 'Policy' => json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
        return true;
    }

    /** @param list<mixed> $statements an order-insensitive, key-order-insensitive fingerprint */
    private static function canonical(array $statements): string
    {
        $sort = static function (mixed $node) use (&$sort): mixed {
            if (! is_array($node)) {
                return $node;
            }
            $node = array_map($sort, $node);
            array_is_list($node) ? null : ksort($node);
            return $node;
        };
        $items = array_map(static fn (mixed $s): string => json_encode($sort($s), JSON_THROW_ON_ERROR), $statements);
        sort($items);
        return implode("\n", $items);
    }
}
