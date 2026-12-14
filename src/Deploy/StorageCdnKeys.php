<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
use Aws\Ssm\SsmClient;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Deploy\Domains\DomainStack;

/**
 * The environment's CloudFront signing keys for storages with `cdn`: one key group (trusted by the private
 * storage behaviors), its public keys, and the SSM SecureString parameter the functions sign with
 * (`{"keyPairId","privateKey","createdAt"}`).
 *
 * Key groups carry no tags: ownership is the group's name plus its comment `Arco <app>/<env>`; a group with our
 * name and another comment is refused before any change. The private key never leaves this class except into
 * the parameter: no step, exception or log carries it.
 *
 * The deployer never decrypts the parameter. The key it holds ("current") is the newest public key of the group
 * created no later than the parameter's LastModifiedDate: the parameter is always written after its key is
 * created and added to the group, so a key left in the group by a rotation that failed before PutParameter is
 * newer than the parameter and is not mistaken for the current one.
 */
final class StorageCdnKeys
{
    /** URLs live at most 7 days; one more day for warm containers that still sign with the previous key. */
    public const ROTATE_AFTER_SECONDS = 8 * 86400;

    private const QUOTA_ERRORS = ['TooManyPublicKeys', 'TooManyKeyGroups', 'TooManyPublicKeysInKeyGroup'];

    /** @var \Closure(): DateTimeImmutable */
    private \Closure $now;

    /** @param (\Closure(): DateTimeImmutable)|null $now */
    public function __construct(private readonly CloudFrontClient $cloudFront, private readonly SsmClient $ssm, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function parameterName(AppConfig $config): string
    {
        return "/arco/{$config->app}/{$config->environment}/cdn-key";
    }

    public static function groupName(AppConfig $config): string
    {
        return DomainStack::accountName($config, 'cdn');
    }

    public static function comment(AppConfig $config): string
    {
        return "Arco {$config->app}/{$config->environment}";
    }

    /** Whether the parameter exists, from its metadata (never its value). */
    public function parameterExists(AppConfig $config): bool
    {
        return $this->parameter($config)[0];
    }

    /** @throws DeployException deploy.cdn_key_group_foreign */
    public function keyGroupId(AppConfig $config): ?string
    {
        return $this->findGroup($config)['id'] ?? null;
    }

    /**
     * Makes sure the key group and the parameter exist; returns the key group id. A group without a parameter
     * (or the reverse) is repaired with a new key; older keys stay in the group until the next rotation.
     *
     * @param callable(string, array<string, string|int>): void $step
     * @throws DeployException deploy.cdn_key_group_foreign, deploy.cdn_key_quota
     */
    public function ensure(AppConfig $config, callable $step): string
    {
        $group = $this->findGroup($config);
        [$parameter, $modified] = $this->parameter($config);
        $name = self::groupName($config);

        // A group none of whose keys predates the parameter (an interrupted repair) does not trust the parameter's
        // key: repaired like a missing piece. A parameter without a date cannot be checked and is trusted.
        if ($group !== null && $parameter && ($modified === null || $this->currentKey($group['items'], $modified, false) !== null)) {
            $step('deploy.cdn_key_reused', ['group' => $name]);
            return $group['id'];
        }

        $key = $this->createKey($config);
        try {
            $groupId = $group === null
                ? $this->createGroup($config, $key['id'])
                : $this->updateGroup($config, $group['id'], fn (array $items): array => [...$items, $key['id']]);
        } catch (\Throwable $e) {
            $this->deleteKeyQuietly($key['id'], $key['etag']);
            throw $this->quotaError($e);
        }
        $this->writeParameter($config, $key['id'], $key['privateKey']);

        $step($group === null && ! $parameter ? 'deploy.cdn_key_created' : 'deploy.cdn_key_repaired', ['group' => $name, 'keyPairId' => $key['id']]);
        return $groupId;
    }

    /**
     * Issues a new key: the group trusts {current, new} ($force: {new} only), the parameter holds the new key,
     * and the keys that left the group are deleted. Order: CreatePublicKey, UpdateKeyGroup (add),
     * PutParameter, UpdateKeyGroup (drop), DeletePublicKey; a URL is never signed with a key the group does not
     * trust.
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return array{keyPairId: string, removed: list<string>}
     * @throws DeployException storage.rotate_key_too_soon(_one_day), storage.rotate_key_not_deployed, deploy.cdn_key_group_foreign, deploy.cdn_key_quota
     */
    public function rotate(AppConfig $config, bool $force, callable $step): array
    {
        [$exists, $modified] = $this->parameter($config);
        if (! $force && $exists) {
            // A parameter without a date has an unknown age: not old enough.
            $age = $modified === null ? 0 : ($this->now)()->getTimestamp() - $modified->getTimestamp();
            if ($age < self::ROTATE_AFTER_SECONDS) {
                $days = max(1, (int) ceil((self::ROTATE_AFTER_SECONDS - $age) / 86400));
                throw $days === 1
                    ? DeployException::make('storage.rotate_key_too_soon_one_day')
                    : DeployException::make('storage.rotate_key_too_soon', ['days' => $days]);
            }
        }

        $group = $this->findGroup($config);
        if ($group === null) {
            // A group the distribution does not reference would sign URLs CloudFront refuses: deploy first.
            throw DeployException::make('storage.rotate_key_not_deployed', ['env' => $config->environment]);
        }
        $current = $force ? null : $this->currentKey($group['items'], $modified, true);

        $key = $this->createKey($config);
        try {
            $groupId = $this->updateGroup($config, $group['id'], fn (array $items): array => [...$items, $key['id']]);
        } catch (\Throwable $e) {
            $this->deleteKeyQuietly($key['id'], $key['etag']);
            throw $this->quotaError($e);
        }
        $this->writeParameter($config, $key['id'], $key['privateKey']);

        $keep = $current === null ? [$key['id']] : [$current, $key['id']];
        $removed = [];
        $this->updateGroup($config, $groupId, function (array $items) use ($keep, &$removed): array {
            $removed = array_values(array_diff($items, $keep));
            return array_values(array_intersect($items, $keep));
        });
        foreach ($removed as $id) {
            $this->deleteKey($id);
        }

        $step('storage.rotate_key_done', ['keyPairId' => $key['id'], 'removed' => $removed === [] ? '-' : implode(', ', $removed), 'forced' => $force ? 1 : 0]);
        return ['keyPairId' => $key['id'], 'removed' => $removed];
    }

    /**
     * Deletes the key group, then its public keys (a key in a group cannot be deleted), then the parameter.
     * Pieces already gone are skipped. The private behaviors must be gone first (a group in use cannot be deleted).
     *
     * @param callable(string, array<string, string|int>): void $step
     * @throws DeployException deploy.cdn_key_group_foreign
     */
    public function remove(AppConfig $config, callable $step): void
    {
        $group = $this->findGroup($config);
        $deleted = false;
        if ($group !== null) {
            $items = $group['items'];
            try {
                $current = $this->cloudFront->getKeyGroup(['Id' => $group['id']]);
                $items = self::strings($current->search('KeyGroup.KeyGroupConfig.Items'));
                $this->cloudFront->deleteKeyGroup(['Id' => $group['id'], 'IfMatch' => self::string($current['ETag'])]);
            } catch (AwsException $e) {
                if ($e->getAwsErrorCode() !== 'NoSuchResource') {
                    throw $e;
                }
            }
            foreach ($items as $id) {
                $this->deleteKey($id);
            }
            $deleted = true;
        }

        try {
            $this->ssm->deleteParameter(['Name' => self::parameterName($config)]);
            $deleted = true;
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'ParameterNotFound') {
                throw $e;
            }
        }

        if ($deleted) {
            $step('remove.cdn_keys', ['group' => self::groupName($config), 'parameter' => self::parameterName($config)]);
        }
    }

    /**
     * @return array{id: string, items: list<string>}|null
     * @throws DeployException deploy.cdn_key_group_foreign
     */
    private function findGroup(AppConfig $config): ?array
    {
        $name = self::groupName($config);
        $marker = null;
        do {
            $result = $this->cloudFront->listKeyGroups($marker === null ? [] : ['Marker' => $marker]);
            $list = $result['KeyGroupList'];
            $entries = is_array($list) && is_array($list['Items'] ?? null) ? $list['Items'] : [];
            foreach ($entries as $entry) {
                $group = is_array($entry) ? ($entry['KeyGroup'] ?? null) : null;
                $groupConfig = is_array($group) ? ($group['KeyGroupConfig'] ?? null) : null;
                if (! is_array($group) || ! is_array($groupConfig) || ($groupConfig['Name'] ?? null) !== $name) {
                    continue;
                }
                $comment = $groupConfig['Comment'] ?? '';
                if ($comment !== self::comment($config)) {
                    throw DeployException::make('deploy.cdn_key_group_foreign', ['group' => $name, 'comment' => is_string($comment) && $comment !== '' ? $comment : '-', 'expected' => self::comment($config)]);
                }
                return ['id' => self::string($group['Id'] ?? null), 'items' => self::strings($groupConfig['Items'] ?? [])];
            }
            $next = is_array($list) ? ($list['NextMarker'] ?? null) : null;
            $marker = is_string($next) && $next !== '' ? $next : null;
        } while ($marker !== null);
        return null;
    }

    /**
     * Whether the parameter exists and its LastModifiedDate (null when AWS gives none), from its metadata, never
     * its value.
     *
     * @return array{0: bool, 1: ?DateTimeImmutable}
     */
    private function parameter(AppConfig $config): array
    {
        $result = $this->ssm->describeParameters([
            'ParameterFilters' => [['Key' => 'Name', 'Option' => 'Equals', 'Values' => [self::parameterName($config)]]],
        ]);
        $parameters = $result['Parameters'];
        if (! is_array($parameters) || ! is_array($parameters[0] ?? null)) {
            return [false, null];
        }
        return [true, self::time($parameters[0]['LastModifiedDate'] ?? null)];
    }

    /**
     * The key the parameter holds: the newest of $items created no later than the parameter was written
     * (the newest of all when there is no date; when no key qualifies, the newest of all with $fallback, else null).
     *
     * @param list<string> $items
     */
    private function currentKey(array $items, ?DateTimeImmutable $modified, bool $fallback): ?string
    {
        if ($items === []) {
            return null;
        }
        $created = array_fill_keys($items, 0);
        $marker = null;
        do {
            $result = $this->cloudFront->listPublicKeys($marker === null ? [] : ['Marker' => $marker]);
            $list = $result['PublicKeyList'];
            $entries = is_array($list) && is_array($list['Items'] ?? null) ? $list['Items'] : [];
            foreach ($entries as $entry) {
                $id = is_array($entry) ? ($entry['Id'] ?? null) : null;
                if (is_string($id) && array_key_exists($id, $created)) {
                    $created[$id] = self::time($entry['CreatedTime'] ?? null)?->getTimestamp() ?? 0;
                }
            }
            $next = is_array($list) ? ($list['NextMarker'] ?? null) : null;
            $marker = is_string($next) && $next !== '' ? $next : null;
        } while ($marker !== null);

        $eligible = $modified === null ? $created : array_filter($created, static fn (int $time): bool => $time <= $modified->getTimestamp());
        if ($eligible === []) {
            if (! $fallback) {
                return null;
            }
            $eligible = $created;
        }
        arsort($eligible);
        return (string) array_key_first($eligible);
    }

    /**
     * @return array{id: string, etag: string, privateKey: string}
     * @throws DeployException deploy.cdn_key_quota
     */
    private function createKey(AppConfig $config): array
    {
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($pair === false || ! openssl_pkey_export($pair, $privateKey) || ! is_string($privateKey)) {
            throw new \RuntimeException('OpenSSL could not generate an RSA 2048 key pair');
        }
        $details = openssl_pkey_get_details($pair);
        $publicKey = is_array($details) ? ($details['key'] ?? null) : null;
        if (! is_string($publicKey)) {
            throw new \RuntimeException('OpenSSL could not export the public key');
        }

        $name = DomainStack::accountName($config, 'cdn-' . ($this->now)()->setTimezone(new DateTimeZone('UTC'))->format('YmdHis'));
        try {
            $result = $this->cloudFront->createPublicKey(['PublicKeyConfig' => [
                'CallerReference' => $name,
                'Name' => $name,
                'EncodedKey' => $publicKey,
                'Comment' => self::comment($config),
            ]]);
        } catch (\Throwable $e) {
            throw $this->quotaError($e);
        }
        return ['id' => self::string($result->search('PublicKey.Id')), 'etag' => self::string($result['ETag']), 'privateKey' => $privateKey];
    }

    private function createGroup(AppConfig $config, string $keyId): string
    {
        $result = $this->cloudFront->createKeyGroup(['KeyGroupConfig' => [
            'Name' => self::groupName($config), 'Items' => [$keyId], 'Comment' => self::comment($config),
        ]]);
        return self::string($result->search('KeyGroup.Id'));
    }

    /** @param callable(list<string>): list<string> $items the new items from the live ones */
    private function updateGroup(AppConfig $config, string $id, callable $items): string
    {
        $current = $this->cloudFront->getKeyGroup(['Id' => $id]);
        $this->cloudFront->updateKeyGroup([
            'Id' => $id,
            'IfMatch' => self::string($current['ETag']),
            'KeyGroupConfig' => ['Name' => self::groupName($config), 'Items' => $items(self::strings($current->search('KeyGroup.KeyGroupConfig.Items'))), 'Comment' => self::comment($config)],
        ]);
        return $id;
    }

    private function writeParameter(AppConfig $config, string $keyPairId, #[\SensitiveParameter] string $privateKey): void
    {
        $name = self::parameterName($config);
        try {
            $this->ssm->putParameter([
                'Name' => $name,
                'Value' => json_encode(['keyPairId' => $keyPairId, 'privateKey' => $privateKey, 'createdAt' => ($this->now)()->format(DateTimeInterface::ATOM)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'Type' => 'SecureString',
                'Overwrite' => true,
            ]);
        } catch (AwsException $e) {
            throw self::withoutValue($e);
        }
        // PutParameter cannot tag when it overwrites: the tags that make it the environment's follow apart.
        $tags = Ownership::tags($config);
        $this->ssm->addTagsToResource([
            'ResourceType' => 'Parameter',
            'ResourceId' => $name,
            'Tags' => array_map(static fn (string $key, string $value): array => ['Key' => $key, 'Value' => $value], array_keys($tags), array_values($tags)),
        ]);
    }

    /**
     * The SDK's exception carries the command (with the Value), the response body and a message that may quote
     * the value: a copy with only the AWS error code, type and status code and a fixed text (the AWS message is
     * dropped). $e is a SensitiveParameter so a trace with arguments does not hold the original either.
     */
    private static function withoutValue(#[\SensitiveParameter] AwsException $e): AwsException
    {
        $code = (string) $e->getAwsErrorCode();
        $message = 'SSM refused to write the storage CDN key parameter' . ($code !== '' ? " ($code)" : '');
        $status = $e->getStatusCode();
        return new AwsException("PutParameter: $message", new \Aws\Command('PutParameter'), [
            'code' => $code,
            'message' => $message,
            'type' => $e->getAwsErrorType(),
            'response' => is_int($status) ? new \GuzzleHttp\Psr7\Response($status) : null,
        ]);
    }

    private function deleteKey(string $id): void
    {
        try {
            $current = $this->cloudFront->getPublicKey(['Id' => $id]);
            $this->cloudFront->deletePublicKey(['Id' => $id, 'IfMatch' => self::string($current['ETag'])]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchPublicKey') {
                throw $e;
            }
        }
    }

    /** Best effort: a key created for a group change that failed is not left behind. */
    private function deleteKeyQuietly(string $id, string $etag): void
    {
        try {
            $this->cloudFront->deletePublicKey(['Id' => $id, 'IfMatch' => $etag]);
        } catch (\Throwable) {
        }
    }

    private function quotaError(\Throwable $e): \Throwable
    {
        if ($e instanceof AwsException && in_array($e->getAwsErrorCode(), self::QUOTA_ERRORS, true)) {
            return DeployException::make('deploy.cdn_key_quota', ['code' => (string) $e->getAwsErrorCode()], $e);
        }
        return $e;
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        if (is_int($value) || is_float($value)) {
            return new DateTimeImmutable('@' . (int) $value);
        }
        if (is_string($value) && $value !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Exception) {
                return null;
            }
        }
        return null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
