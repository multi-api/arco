<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\CommandPool;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Multiapi\Arco\Config\AppConfig;

/**
 * The S3 bucket that holds a Laravel app's public/ files in event web mode: CloudFront serves them from
 * here (through an origin access control) and sends everything else to the API Gateway origin. The files
 * of the previous deploy survive one deploy, because HTML cached by a browser may still reference them.
 */
final class AssetsBucket
{
    public const MANAGED = 'web-assets';
    public const MANIFEST = '.arco/manifest.json';
    // 'private' is rejected by S3-compatible emulators (Floci); this ACL is valid on AWS too.
    private const ACL = 'bucket-owner-full-control';
    private const IMMUTABLE = 'public, max-age=31536000, immutable';
    private const SHORT = 'public, max-age=300';
    /** PutObject requests in flight at once while uploading public/. */
    private const UPLOAD_CONCURRENCY = 24;
    private const TYPES = [
        'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json',
        'map' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'ico' => 'image/x-icon', 'txt' => 'text/plain', 'xml' => 'application/xml', 'html' => 'text/html',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'pdf' => 'application/pdf', 'webmanifest' => 'application/manifest+json', 'wasm' => 'application/wasm',
    ];

    public function __construct(private readonly S3Client $s3)
    {
    }

    /** Every assets bucket starts with this: no storage() bucket (<app>-<environment>-<storage>-<account>) is named so by accident. */
    public const NAME_PREFIX = 'arco-web-assets-';

    /**
     * arco-web-assets-<app>-<environment>-<account>; the app and environment part is shortened with a hash to fit 63
     * characters. The fixed prefix lets an IAM policy (and a person) tell Arco's bucket from a bucket of the app's data,
     * which a `-assets-<account>` suffix could not: `storage('assets')` makes exactly that bucket.
     */
    public static function name(AppConfig $config, string $account): string
    {
        $base = $config->app . '-' . $config->environment;
        $tail = '-' . $account;
        $room = 63 - strlen(self::NAME_PREFIX) - strlen($tail);
        if (strlen($base) > $room) {
            $base = rtrim(substr($base, 0, $room - 9), '-.') . '-' . substr(md5($base), 0, 8);
        }
        return self::NAME_PREFIX . $base . $tail;
    }

    /**
     * The name 0.30.0 gave the bucket, <app>-<environment>-assets-<account>: remove and a switch back to function mode
     * still delete it when it is Arco's (tagged arco:managed=web-assets for this environment).
     */
    public static function legacyName(AppConfig $config, string $account): string
    {
        $base = $config->app . '-' . $config->environment;
        $tail = '-assets-' . $account;
        $room = 63 - strlen($tail);
        if (strlen($base) > $room) {
            $base = rtrim(substr($base, 0, $room - 9), '-.') . '-' . substr(md5($base), 0, 8);
        }
        return $base . $tail;
    }

    /** @param array<string, string> $tags */
    public function ensure(string $bucket, string $region, array $tags): void
    {
        try {
            $this->s3->headBucket(['Bucket' => $bucket]);
            if (! $this->owned($bucket, $tags)) {
                throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket]);
            }
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 403) {
                throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket], $e);
            }
            if ($e->getStatusCode() !== 404) {
                throw $e;
            }
            $create = ['Bucket' => $bucket];
            if ($region !== 'us-east-1') {
                $create['CreateBucketConfiguration'] = ['LocationConstraint' => $region];
            }
            try {
                $this->s3->execute($this->s3->getCommand('CreateBucket', $create));
            } catch (S3Exception $created) {
                if ($created->getAwsErrorCode() === 'BucketAlreadyExists') {
                    throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket], $created);
                }
                // BucketAlreadyOwnedByYou: created meanwhile in this account; the tags decide whose it is.
                if ($created->getAwsErrorCode() !== 'BucketAlreadyOwnedByYou' || ! $this->owned($bucket, $tags)) {
                    throw $created->getAwsErrorCode() === 'BucketAlreadyOwnedByYou' ? DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket], $created) : $created;
                }
            }
        }

        // Idempotent; applied on every call so a half-configured bucket heals itself. The tags come first:
        // they are what marks the bucket as ours.
        $tagSet = [];
        foreach ($tags + ['arco:managed' => self::MANAGED] as $key => $value) {
            $tagSet[] = ['Key' => $key, 'Value' => $value];
        }
        $this->s3->putBucketTagging(['Bucket' => $bucket, 'Tagging' => ['TagSet' => $tagSet]]);
        $this->s3->putPublicAccessBlock([
            'Bucket' => $bucket,
            'PublicAccessBlockConfiguration' => [
                'BlockPublicAcls' => true,
                'IgnorePublicAcls' => true,
                'BlockPublicPolicy' => true,
                'RestrictPublicBuckets' => true,
            ],
        ]);
        $this->s3->putBucketEncryption([
            'Bucket' => $bucket,
            'ServerSideEncryptionConfiguration' => ['Rules' => [['ApplyServerSideEncryptionByDefault' => ['SSEAlgorithm' => 'AES256']]]],
        ]);
    }

    /**
     * Read-only, before a deploy changes anything: a bucket with this name that is not this environment's
     * (another account's, or without its tags) is refused, as ensure() would refuse it later.
     *
     * @param array<string, string> $tags
     * @throws DeployException deploy.web_assets_not_owned
     */
    public function check(string $bucket, array $tags): void
    {
        try {
            $this->s3->headBucket(['Bucket' => $bucket]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return;
            }
            if ($e->getStatusCode() === 403) {
                throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket], $e);
            }
            throw $e;
        }
        if (! $this->owned($bucket, $tags)) {
            throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket]);
        }
    }

    /**
     * The bucket's tags ([] without any), read-only; null when there is no bucket by this name.
     *
     * @return array<string, string>|null
     * @throws S3Exception a refused read (403: another account's bucket, or no s3:ListBucket / s3:GetBucketTagging)
     */
    public function tags(string $bucket): ?array
    {
        try {
            $this->s3->headBucket(['Bucket' => $bucket]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }
        try {
            $set = $this->s3->getBucketTagging(['Bucket' => $bucket])['TagSet'] ?? [];
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() === 'NoSuchTagSet') {
                return [];
            }
            throw $e;
        }
        $found = [];
        foreach (self::maps($set) as $tag) {
            $found[self::text($tag['Key'] ?? null)] = self::text($tag['Value'] ?? null);
        }
        return $found;
    }

    /**
     * Lets only these CloudFront distributions read the objects (origin access control), over HTTPS: event mode's
     * domain() distribution, and with tenantDomains() the tenant distribution as well.
     *
     * @param string|list<string> $distributionArns
     */
    public function allow(string $bucket, string|array $distributionArns): void
    {
        $distributionArns = is_string($distributionArns) ? $distributionArns : (count($distributionArns) === 1 ? $distributionArns[0] : $distributionArns);
        $policy = [
            'Version' => '2012-10-17',
            'Statement' => [
                [
                    'Sid' => 'HttpsOnly',
                    'Effect' => 'Deny',
                    'Principal' => '*',
                    'Action' => 's3:*',
                    'Resource' => ["arn:aws:s3:::$bucket", "arn:aws:s3:::$bucket/*"],
                    'Condition' => ['Bool' => ['aws:SecureTransport' => 'false']],
                ],
                [
                    'Sid' => 'AllowCloudFrontRead',
                    'Effect' => 'Allow',
                    'Principal' => ['Service' => 'cloudfront.amazonaws.com'],
                    'Action' => 's3:GetObject',
                    'Resource' => "arn:aws:s3:::$bucket/*",
                    'Condition' => ['StringEquals' => ['AWS:SourceArn' => $distributionArns]],
                ],
            ],
        ];
        $this->s3->putBucketPolicy(['Bucket' => $bucket, 'Policy' => json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    }

    /**
     * The files of public/ worth serving from S3, as keys relative to public/: no PHP (php, phtml, phar, inc), no dotfiles or
     * dot directories, no top-level name CloudFront cannot take in a path pattern (space, `*`, `?`, `%`...), and no top-level storage (the storage:link symlink) or hot (Vite's dev marker).
     *
     * @return list<string>
     */
    public static function entries(string $zipPath, string $prefix = 'app/public/'): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw DeployException::make('deploy.read_package_failed', ['path' => $zipPath]);
        }
        $keys = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! str_starts_with($name, $prefix) || str_ends_with($name, '/')) {
                continue;
            }
            $key = substr($name, strlen($prefix));
            if (self::servable($key)) {
                $keys[] = $key;
            }
        }
        $zip->close();
        return $keys;
    }

    /**
     * CloudFront path patterns, one per top-level entry: a directory is /dir/*, a file is /file.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public static function paths(array $keys): array
    {
        $paths = [];
        foreach ($keys as $key) {
            $paths[str_contains($key, '/') ? '/' . explode('/', $key, 2)[0] . '/*' : '/' . $key] = true;
        }
        $paths = array_map('strval', array_keys($paths));
        sort($paths);
        return $paths;
    }

    /**
     * Puts every entry whose content differs from the object already there (S3's ETag of a single-part
     * upload is the MD5 of the body), so an unchanged file is not sent again. The ETags come from one
     * listing of the bucket (a page per 1000 objects) instead of a HeadObject per file, and the puts run
     * UPLOAD_CONCURRENCY at a time: the bucket is in the app's region, often far from where the deploy runs.
     *
     * @return list<string> the keys of every entry, uploaded or not
     */
    public function upload(string $bucket, string $zipPath, string $prefix = 'app/public/'): array
    {
        $keys = self::entries($zipPath, $prefix);
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw DeployException::make('deploy.read_package_failed', ['path' => $zipPath]);
        }
        try {
            $etags = $this->etags($bucket);
            $commands = (function () use ($zip, $zipPath, $prefix, $keys, $etags, $bucket): \Generator {
                foreach ($keys as $key) {
                    // Read one body at a time, as the pool asks for the next put: never the whole public/ in memory.
                    $body = $zip->getFromName($prefix . $key);
                    if ($body === false) {
                        throw DeployException::make('deploy.read_package_failed', ['path' => $zipPath]);
                    }
                    if (($etags[$key] ?? null) === md5($body)) {
                        continue;
                    }
                    yield $this->s3->getCommand('PutObject', [
                        'Bucket' => $bucket,
                        'Key' => $key,
                        'Body' => $body,
                        'ACL' => self::ACL,
                        'ContentType' => self::contentType($key),
                        'CacheControl' => str_starts_with($key, 'build/') ? self::IMMUTABLE : self::SHORT,
                    ]);
                }
            })();
            $failure = null;
            (new CommandPool($this->s3, $commands, [
                'concurrency' => self::UPLOAD_CONCURRENCY,
                'rejected' => static function (\Throwable $reason) use (&$failure): void {
                    $failure ??= $reason;
                },
            ]))->promise()->wait();
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            $zip->close();
        }
        return $keys;
    }

    /**
     * The ETag of every object in the bucket, by key, from ListObjectsV2.
     *
     * @return array<string, string>
     */
    private function etags(string $bucket): array
    {
        $etags = [];
        $token = null;
        do {
            $page = $this->s3->listObjectsV2(['Bucket' => $bucket] + ($token === null ? [] : ['ContinuationToken' => $token]));
            foreach (self::maps($page['Contents'] ?? null) as $object) {
                $key = self::text($object['Key'] ?? null);
                $etag = self::text($object['ETag'] ?? null);
                if ($key !== '' && $etag !== '') {
                    $etags[$key] = trim($etag, '"');
                }
            }
            $token = ($page['IsTruncated'] ?? false) === true && is_string($page['NextContinuationToken'] ?? null) ? $page['NextContinuationToken'] : null;
        } while ($token !== null);
        return $etags;
    }

    /**
     * Deletes what neither this deploy ($liveKeys) nor the one before (the manifest's current list) uses,
     * and records this deploy. Call it only after the deploy was verified: a failed deploy must keep
     * everything the live version may still reference.
     *
     * @param list<string> $liveKeys
     */
    public function prune(string $bucket, array $liveKeys): int
    {
        $manifest = $this->manifest($bucket);
        // A manifest we cannot read says nothing about the previous deploy: delete nothing this time.
        $keep = array_flip([...$liveKeys, ...$manifest['current']]);
        $delete = [];
        $token = null;
        do {
            $page = $this->s3->listObjectsV2(['Bucket' => $bucket] + ($token === null ? [] : ['ContinuationToken' => $token]));
            foreach (self::maps($page['Contents'] ?? null) as $object) {
                $key = self::text($object['Key'] ?? null);
                if ($manifest['valid'] && $key !== '' && ! str_starts_with($key, '.arco/') && ! isset($keep[$key])) {
                    $delete[] = ['Key' => $key];
                }
            }
            $token = ($page['IsTruncated'] ?? false) === true && is_string($page['NextContinuationToken'] ?? null) ? $page['NextContinuationToken'] : null;
        } while ($token !== null);

        foreach (array_chunk($delete, 1000) as $batch) {
            $this->s3->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => $batch, 'Quiet' => true]]);
        }
        $this->s3->putObject([
            'Bucket' => $bucket,
            'Key' => self::MANIFEST,
            'Body' => json_encode(['current' => $liveKeys, 'previous' => $manifest['valid'] ? $manifest['current'] : []], JSON_THROW_ON_ERROR),
            'ACL' => self::ACL,
            'ContentType' => 'application/json',
        ]);
        return count($delete);
    }

    /**
     * Empties (every version) and deletes the bucket; a bucket that is already gone is fine, one that is not ours is refused.
     *
     * @param array<string, string> $tags the arco:app and arco:environment tags the bucket must carry
     */
    public function remove(string $bucket, array $tags): void
    {
        try {
            $this->s3->headBucket(['Bucket' => $bucket]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return;
            }
            if ($e->getStatusCode() === 403) {
                throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket], $e);
            }
            throw $e;
        }
        if (! $this->owned($bucket, $tags)) {
            throw DeployException::make('deploy.web_assets_not_owned', ['bucket' => $bucket]);
        }
        $last = [];
        do {
            $page = $this->s3->listObjectVersions(['Bucket' => $bucket]);
            $objects = [];
            foreach ([...self::maps($page['Versions'] ?? null), ...self::maps($page['DeleteMarkers'] ?? null)] as $version) {
                $objects[] = ['Key' => self::text($version['Key'] ?? null), 'VersionId' => self::text($version['VersionId'] ?? null)];
            }
            if ($objects !== [] && $objects === $last) {
                throw DeployException::make('deploy.web_assets_remove_stuck', ['bucket' => $bucket]);
            }
            $last = $objects;
            if ($objects !== []) {
                $this->s3->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => $objects, 'Quiet' => true]]);
            }
            // Deleting what was listed moves the listing on: list again until nothing is left.
        } while ($objects !== []);
        $this->s3->deleteBucket(['Bucket' => $bucket]);
    }

    public static function contentType(string $key): string
    {
        return self::TYPES[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    private static function servable(string $key): bool
    {
        $segments = explode('/', $key);
        if (in_array($segments[0], ['storage', 'hot'], true) || preg_match('/\.(php\d?|phtml|phar|inc)$/i', $key) === 1) {
            return false;
        }
        // The top-level name becomes a CloudFront path pattern: only its literal characters, so no wildcard
        // captures other paths and CloudFormation does not refuse the stack. The function serves what stays out.
        if (preg_match('#^[A-Za-z0-9_.$~"\'@:+&-]+$#', $segments[0]) !== 1 || strlen($segments[0]) > 250) {
            return false;
        }
        foreach ($segments as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return false;
            }
        }
        return true;
    }

    /** @return list<array<mixed>> the arrays of a list the SDK returned */
    private static function maps(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array{current: list<string>, valid: bool} */
    private function manifest(string $bucket): array
    {
        try {
            $stream = $this->s3->getObject(['Bucket' => $bucket, 'Key' => self::MANIFEST])->get('Body');
            $body = $stream instanceof \Stringable ? (string) $stream : '';
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return ['current' => [], 'valid' => true];
            }
            throw $e;
        }
        $data = json_decode($body, true);
        if (! is_array($data) || ! is_array($data['current'] ?? null)) {
            return ['current' => [], 'valid' => false];
        }
        return ['current' => array_values(array_filter($data['current'], 'is_string')), 'valid' => true];
    }

    /**
     * Ours only when the tags say web-assets and, for each of $tags, the same value: a bucket without
     * tags, or one we cannot read the tags of, is somebody else's.
     *
     * @param array<string, string> $tags
     */
    private function owned(string $bucket, array $tags): bool
    {
        try {
            $set = $this->s3->getBucketTagging(['Bucket' => $bucket])['TagSet'] ?? [];
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() === 'NoSuchTagSet' || $e->getStatusCode() === 403) {
                return false;
            }
            throw $e;
        }
        $found = [];
        foreach (self::maps($set) as $tag) {
            $found[self::text($tag['Key'] ?? null)] = self::text($tag['Value'] ?? null);
        }
        foreach ($tags + ['arco:managed' => self::MANAGED] as $key => $value) {
            if (($found[$key] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }
}
