<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Exception\AwsException;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Aws\ResourceGroupsTaggingAPI\ResourceGroupsTaggingAPIClient;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use Multiapi\Arco\Arco;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Deploy\Domains\Aws;
use Throwable;

/**
 * The HTTP functions: one <app>-<env>-http-<name> classic Lambda function per http() entry, running the
 * console zip through the HTTP runtime (ARCO_HTTP_FUNCTION, ARCO_HTTP_ROUTES), behind a public Function
 * URL on its live alias. A new version only takes traffic after it answers the runtime's check when invoked
 * itself, and stays only if the URL answers it too.
 *
 * @phpstan-type Created array{url: bool, flipped: string|null, sids: list<string>, restore: list<string>}
 */
final class HttpFunctions
{
    public const EPHEMERAL_STORAGE_MB = ConsoleFunction::EPHEMERAL_STORAGE_MB;
    public const HANDLER = 'arco.http';
    public const SID_URL = 'ArcoHttpUrl';
    public const SID_INVOKE = 'ArcoHttpInvoke';
    public const SID_CLOUDFRONT_URL = 'ArcoHttpCloudFrontUrl';
    public const SID_CLOUDFRONT_INVOKE = 'ArcoHttpCloudFrontInvoke';
    public const SID_CLOUDFRONT_PREFIX = 'ArcoHttpCloudFront';
    private const CHECK_PATH = '/.arco-http-check';
    private const CHECK_TRIES = 10;
    private const CHECK_PAUSE_SECONDS = 3;
    private const CHECK_TIMEOUT_SECONDS = 10;

    private readonly LambdaFunction $function;

    /** @var array<string, true> public functions whose URL activate() found AWS_IAM (they were served through the domain) */
    private array $wasIam = [];

    public function __construct(private readonly LambdaClient $lambda, private readonly Sleeper $sleeper, private readonly ResourceGroupsTaggingAPIClient $tagging, private readonly ClientInterface $http, private readonly ?EndpointSigner $signer = null)
    {
        $this->function = new LambdaFunction($lambda, $sleeper, 'deploy.http_missing', 'deploy.http_update_failed');
    }

    public function function(): LambdaFunction
    {
        return $this->function;
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, string>
     */
    public static function environment(HttpConfig $http, array $variables): array
    {
        $environment = [...$variables, 'ARCO_HTTP_FUNCTION' => $http->name, 'ARCO_HTTP_ROUTES' => json_encode($http->routes, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
        if ($http->viaDomain()) {
            $environment['ARCO_HTTP_BEHIND_CLOUDFRONT'] = '1';
        }
        return $environment;
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, mixed>
     */
    public static function settings(AppConfig $config, HttpConfig $http, string $roleArn, array $variables, bool $detachVpc = false): array
    {
        return TaggedFunctions::settings($config, "Arco HTTP function $http->name (Arco " . Arco::version() . ')', $http->memory, $http->timeout, $roleArn, $variables, $detachVpc);
    }

    /**
     * @param array<string, string> $variables deploy variables plus ARCO_BINARY_*
     * @param array<string, string> $tags
     */
    public function request(AppConfig $config, HttpConfig $http, string $bucket, string $key, ?string $versionId, string $roleArn, array $variables, array $tags, bool $roleJustCreated = false, bool $detachVpc = false): FunctionDeploy
    {
        $code = ['S3Bucket' => $bucket, 'S3Key' => $key];
        if ($versionId !== null) {
            $code['S3ObjectVersion'] = $versionId;
        }
        return $this->function->request(
            $config->httpFunctionName($http->name),
            self::HANDLER,
            $code,
            self::settings($config, $http, $roleArn, self::environment($http, $variables), $detachVpc),
            $tags,
            $roleJustCreated,
        );
    }

    /**
     * Checks the new version before anything public serves it, then points the live alias at $version, makes
     * sure the public Function URL and its two permission statements exist, and checks that the URL reaches the
     * new code. The first check invokes that exact version (lambda:Invoke with the version as qualifier) with a
     * synthetic Function URL event for GET /.arco-http-check, so a version that does not boot never takes the alias,
     * and a new function never gets its URL. A failed check, or an error on the way (any Throwable), removes
     * whatever this call created (the URL, the statements; never what was there before), puts the alias back on
     * $previous when this call moved it, reports deploy.http_failed and returns null. A clean-up that itself
     * fails is rethrown after the report, since the URL may still be public (with the rollback's error too when
     * both fail: deploy.http_cleanup_and_rollback_failed).
     * Reserved concurrency is only touched after the check passes; a failure there is the warning
     * deploy.http_concurrency_failed and the function stays live (deploy.http_ready follows).
     *
     * A via: 'domain' function gets an AWS_IAM URL instead: one pair of CloudFront statements per entry of
     * $distributionArns (none when the list is empty; linkCloudFront adds them once the distribution exists),
     * the public statements removed once the check passed, and the check is SigV4-signed with the deploy
     * credentials. Undo then also flips an auth type this call changed back and re-adds the public
     * statements this call removed.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @param list<string> $distributionArns full ARNs of the distributions allowed to invoke a via-domain function
     * @return string|null the Function URL (ends in /), null when the check failed
     */
    public function activate(AppConfig $config, HttpConfig $http, string $version, ?string $previous, Closure $onStep, array $distributionArns = []): ?string
    {
        $name = $config->httpFunctionName($http->name);
        $viaDomain = $http->viaDomain();
        unset($this->wasIam[$name]);
        if ($viaDomain && $this->signer === null) {
            throw new \LogicException('A via: \'domain\' HTTP function is checked with a signed request: HttpFunctions needs an EndpointSigner.');
        }
        /** @var Created $created what this call made, to undo exactly that */
        $created = ['url' => false, 'flipped' => null, 'sids' => [], 'restore' => []];
        $moved = false;
        $url = null;
        try {
            $error = $this->precheck($name, $version);
            if ($error === null) {
                if ($viaDomain) {
                    // A version that trusts CloudFront (ARCO_HTTP_BEHIND_CLOUDFRONT) must never serve a public URL: an existing
                    // URL is made AWS_IAM before the alias moves; a new one can only be made once the alias exists, and is IAM.
                    $current = $this->readUrl($name);
                    if ($current !== null) {
                        $url = $this->ensureUrl($name, $created, 'AWS_IAM', $current);
                    }
                    $this->function->point($name, $version);
                    $moved = true;
                    $url ??= $this->ensureUrl($name, $created, 'AWS_IAM', null);
                } else {
                    $this->function->point($name, $version);
                    $moved = true;
                    $url = $this->ensureUrl($name, $created, 'NONE', $this->readUrl($name));
                }
                if (! $viaDomain && $created['flipped'] === 'AWS_IAM') {
                    $this->wasIam[$name] = true;
                }
                if ($viaDomain) {
                    $this->linkStatements($name, $distributionArns, $created);
                    $error = $this->check($url, true);
                    if ($error === null) {
                        $this->removePublicStatements($name, $created);
                    }
                } else {
                    $this->ensureStatements($name, $created);
                    $error = $this->check($url, false);
                }
            }
        } catch (Throwable $e) {
            $error = $e instanceof AwsException ? (Aws::string($e->getAwsErrorMessage()) ?? $e->getMessage()) : $e->getMessage();
        }
        if ($error !== null || $url === null) {
            $cleanup = null;
            try {
                // A URL this call flipped from NONE to AWS_IAM goes back to NONE in undo(): the alias must be back on the
                // version that was public before that, never the new one (it trusts CloudFront) on a public URL.
                $rollbackFirst = $created['flipped'] === 'NONE';
                $rollback = $rollbackFirst ? $this->rollBack($name, $moved, $previous) : null;
                if ($rollbackFirst && $rollback !== null) {
                    // The alias is still on the new (CloudFront-trusting) version: the URL stays IAM-only, never back to NONE.
                    $created['flipped'] = null;
                }
                $cleanup = $this->undo($name, $created);
                if (! $rollbackFirst) {
                    $rollback = $this->rollBack($name, $moved, $previous);
                }
                if ($rollback !== null) {
                    if ($cleanup === null) {
                        throw $rollback;
                    }
                    // Both failed: neither may be lost, the URL may still be public and the alias is on the new version.
                    throw DeployException::make('deploy.http_cleanup_and_rollback_failed', [
                        'name' => $http->name,
                        'function' => $name,
                        'previous' => $previous ?? '',
                        'cleanup' => Aws::string($cleanup->getAwsErrorMessage()) ?? $cleanup->getMessage(),
                        'rollback' => $rollback instanceof AwsException ? (Aws::string($rollback->getAwsErrorMessage()) ?? $rollback->getMessage()) : $rollback->getMessage(),
                    ], $rollback);
                }
            } finally {
                $onStep('deploy.http_failed', ['name' => $http->name, 'function' => $name, 'error' => $error ?? '']);
            }
            if ($cleanup !== null) {
                // The URL (or a statement) this deploy made is still there: the deploy must not go on as if it were not.
                throw $cleanup;
            }
            return null;
        }

        try {
            $this->concurrency($name, $http);
        } catch (AwsException $e) {
            // The check passed: the function is live and its URL works, so this is only a warning.
            $onStep('deploy.http_concurrency_failed', ['name' => $http->name, 'function' => $name, 'error' => Aws::string($e->getAwsErrorMessage()) ?? $e->getMessage()]);
        }
        if ($viaDomain && array_filter($created['sids'], static fn (string $sid): bool => str_starts_with($sid, self::SID_CLOUDFRONT_PREFIX)) !== []) {
            $onStep('deploy.http_linked', ['name' => $http->name, 'function' => $name]);
        }
        $onStep('deploy.http_ready', ['name' => $http->name, 'function' => $name, 'version' => $version, 'url' => $url]);
        return $url;
    }

    /** Puts the alias back on $previous when this call moved it; returns the failure instead of throwing. */
    private function rollBack(string $function, bool $moved, ?string $previous): ?Throwable
    {
        if (! $moved || $previous === null) {
            return null;
        }
        try {
            $this->function->point($function, $previous);
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }

    /**
     * Invokes the version itself (not the alias, not the URL) with the check event and passes only on the
     * runtime's 404 + x-arco-http: not-served and no function error. The invoke waits for the version's
     * initialisation; only a version still being made ready, or throttling, is retried.
     *
     * @return string|null why it failed, null when it passed
     */
    private function precheck(string $function, string $version): ?string
    {
        $event = json_encode([
            'version' => '2.0',
            'rawPath' => self::CHECK_PATH,
            'rawQueryString' => '',
            'headers' => ['host' => 'arco-http-check.invalid'],
            'requestContext' => [
                'domainName' => 'arco-http-check.invalid',
                'http' => ['method' => 'GET', 'path' => self::CHECK_PATH, 'sourceIp' => '127.0.0.1'],
            ],
            'isBase64Encoded' => false,
        ], JSON_THROW_ON_ERROR);
        for ($try = 1; ; $try++) {
            try {
                $result = $this->lambda->invoke(['FunctionName' => $function, 'Qualifier' => $version, 'InvocationType' => 'RequestResponse', 'Payload' => $event]);
            } catch (LambdaException $e) {
                if ($try < self::CHECK_TRIES && in_array($e->getAwsErrorCode(), ['ResourceNotReadyException', 'TooManyRequestsException'], true)) {
                    $this->sleeper->sleep(self::CHECK_PAUSE_SECONDS);
                    continue;
                }
                throw $e;
            }
            $body = $result['Payload'] ?? '';
            $payload = json_decode(is_string($body) || $body instanceof \Stringable ? (string) $body : '', true);
            $payload = is_array($payload) ? $payload : [];
            $functionError = Aws::string($result['FunctionError'] ?? null);
            if ($functionError !== null) {
                return $functionError . ': ' . (Aws::string($payload['errorMessage'] ?? null) ?? 'the function failed');
            }
            $headers = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
            if (($payload['statusCode'] ?? null) === 404 && ($headers['x-arco-http'] ?? null) === 'not-served') {
                return null;
            }
            return 'HTTP ' . (is_int($payload['statusCode'] ?? null) ? $payload['statusCode'] : 'none');
        }
    }

    /** Whether the last activate() of this (via: 'url') function found its URL AWS_IAM, that is, it was served through the domain. */
    public function wasViaDomain(string $function): bool
    {
        return isset($this->wasIam[$function]);
    }

    /** The Function URL of the live alias, or null when the function or its URL does not exist. */
    public function url(string $function): ?string
    {
        try {
            $current = Aws::call($this->lambda, 'GetFunctionUrlConfig', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() === 'ResourceNotFoundException') {
                return null;
            }
            throw $e;
        }
        return Aws::string($current['FunctionUrl'] ?? null);
    }

    /**
     * The live alias's URL configuration, or null when it does not exist.
     *
     * @return array<array-key, mixed>|null
     */
    private function readUrl(string $function): ?array
    {
        try {
            $current = Aws::call($this->lambda, 'GetFunctionUrlConfig', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
            return null;
        }
        return $current;
    }

    /**
     * Creates the URL on the live alias, or corrects its auth type; a URL that is right is not written.
     *
     * @param Created $created
     * @param array<array-key, mixed>|null $current what readUrl() found
     */
    private function ensureUrl(string $function, array &$created, string $auth, ?array $current): string
    {
        $args = ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS];
        if ($current === null) {
            $made = Aws::call($this->lambda, 'CreateFunctionUrlConfig', $args + ['AuthType' => $auth]);
            $created['url'] = true;
            return Aws::string($made['FunctionUrl'] ?? null) ?? throw DeployException::make('deploy.http_url_missing', ['function' => $function]);
        }
        if (($current['AuthType'] ?? null) !== $auth) {
            $before = Aws::string($current['AuthType'] ?? null) ?? ($auth === 'NONE' ? 'AWS_IAM' : 'NONE');
            $current = Aws::call($this->lambda, 'UpdateFunctionUrlConfig', $args + ['AuthType' => $auth]);
            $created['flipped'] = $before;
        }
        return Aws::string($current['FunctionUrl'] ?? null) ?? throw DeployException::make('deploy.http_url_missing', ['function' => $function]);
    }

    /**
     * Adds the two statements a public Function URL needs when missing; statements of others are never touched.
     *
     * @param Created $created
     */
    private function ensureStatements(string $function, array &$created): void
    {
        $have = $this->statementIds($function);
        foreach ([self::SID_URL, self::SID_INVOKE] as $sid) {
            if (! in_array($sid, $have, true)) {
                $this->addPublicStatement($function, $sid);
                $created['sids'][] = $sid;
            }
        }
    }

    private function addPublicStatement(string $function, string $sid): void
    {
        $base = ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'Principal' => '*', 'StatementId' => $sid];
        Aws::call($this->lambda, 'AddPermission', $sid === self::SID_URL
            ? $base + ['Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'NONE']
            : $base + ['Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true]);
    }

    /**
     * Adds, for each distribution, the two statements that let CloudFront invoke an IAM Function URL; the ones
     * already there (by statement id) are kept, statements of others are never touched.
     *
     * @param list<string> $distributionArns
     * @param Created $created
     * @return bool whether a statement was added
     */
    private function linkStatements(string $function, array $distributionArns, array &$created): bool
    {
        if ($distributionArns === []) {
            return false;
        }
        $start = count($created['sids']);
        $ids = array_map(self::distributionId(...), $distributionArns);
        $have = $this->statementIds($function);
        foreach ($distributionArns as $index => $arn) {
            $id = $ids[$index];
            $base = ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'Principal' => 'cloudfront.amazonaws.com', 'SourceArn' => $arn];
            $url = self::SID_CLOUDFRONT_URL . '-' . $id;
            if (! in_array($url, $have, true)) {
                Aws::call($this->lambda, 'AddPermission', $base + ['StatementId' => $url, 'Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'AWS_IAM']);
                $created['sids'][] = $url;
            }
            $invoke = self::SID_CLOUDFRONT_INVOKE . '-' . $id;
            if (! in_array($invoke, $have, true)) {
                Aws::call($this->lambda, 'AddPermission', $base + ['StatementId' => $invoke, 'Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true]);
                $created['sids'][] = $invoke;
            }
        }
        return count($created['sids']) > $start;
    }

    /**
     * Removes the public statements a via: 'domain' function must not keep (a principal * statement would let any
     * signed AWS identity call an IAM URL); remembers which, so a failure puts them back.
     *
     * @param Created $created
     */
    private function removePublicStatements(string $function, array &$created): void
    {
        foreach ($this->statementIds($function) as $sid) {
            if ($sid === self::SID_URL || $sid === self::SID_INVOKE) {
                $this->lambda->removePermission(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'StatementId' => $sid]);
                $created['restore'][] = $sid;
            }
        }
    }

    /**
     * Adds the CloudFront statements still missing for each distribution (idempotent); the URL itself is not touched.
     *
     * @param list<string> $distributionArns
     * @return bool whether a statement was added
     */
    public function linkCloudFront(AppConfig $config, HttpConfig $http, array $distributionArns): bool
    {
        $created = ['url' => false, 'flipped' => null, 'sids' => [], 'restore' => []];
        return $this->linkStatements($config->httpFunctionName($http->name), $distributionArns, $created);
    }

    /**
     * Makes the CloudFront statements match $distributionArns: the missing ones are added, and the ones of a
     * distribution that is not among them any more (a replaced or removed stack) are removed. Only Arco's own
     * ArcoHttpCloudFront* ids are ever removed.
     *
     * @param list<string> $distributionArns
     * @return bool whether a statement was added
     */
    public function reconcileCloudFront(AppConfig $config, HttpConfig $http, array $distributionArns): bool
    {
        $keep = array_map(self::distributionId(...), $distributionArns);
        $added = $this->linkCloudFront($config, $http, $distributionArns);
        $function = $config->httpFunctionName($http->name);
        foreach ($this->statementIds($function) as $sid) {
            if (! str_starts_with($sid, self::SID_CLOUDFRONT_PREFIX)) {
                continue;
            }
            $id = preg_match('/^' . self::SID_CLOUDFRONT_PREFIX . '(?:Url|Invoke)-(.+)$/D', $sid, $match) === 1 ? $match[1] : null;
            if ($id === null || ! in_array($id, $keep, true)) {
                $this->tolerateMissing(fn () => $this->lambda->removePermission(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'StatementId' => $sid]));
            }
        }
        return $added;
    }

    /** The id of the distribution an ARN names; anything else is a bug in the caller, never guessed at. */
    private static function distributionId(string $arn): string
    {
        if (preg_match('/^arn:[^:]+:cloudfront::\d{12}:distribution\/([A-Z0-9]+)$/D', $arn, $match) !== 1) {
            throw new \LogicException("Not a CloudFront distribution ARN: $arn");
        }
        return $match[1];
    }

    /**
     * The Function URL and auth type of the live alias, or null when the function or its URL does not exist.
     *
     * @return array{url: string, auth: string}|null
     */
    public function urlAuth(string $function): ?array
    {
        try {
            $current = Aws::call($this->lambda, 'GetFunctionUrlConfig', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() === 'ResourceNotFoundException') {
                return null;
            }
            throw $e;
        }
        $url = Aws::string($current['FunctionUrl'] ?? null);
        return $url === null ? null : ['url' => $url, 'auth' => Aws::string($current['AuthType'] ?? null) ?? 'NONE'];
    }

    /** Removes the CloudFront statements (every ArcoHttpCloudFront* id); a missing one or a missing function is fine. */
    public function unlinkCloudFront(AppConfig $config, string $name): void
    {
        $function = $config->httpFunctionName($name);
        foreach ($this->statementIds($function) as $sid) {
            if (str_starts_with($sid, self::SID_CLOUDFRONT_PREFIX)) {
                $this->tolerateMissing(fn () => $this->lambda->removePermission(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'StatementId' => $sid]));
            }
        }
    }

    /** @return list<string> */
    private function statementIds(string $function): array
    {
        try {
            $policy = Aws::string(Aws::call($this->lambda, 'GetPolicy', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS])['Policy'] ?? null);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
            return [];
        }
        $document = $policy === null ? null : json_decode($policy, true);
        $ids = [];
        foreach (Aws::maps(is_array($document) ? ($document['Statement'] ?? null) : null) as $statement) {
            $sid = Aws::string($statement['Sid'] ?? null);
            if ($sid !== null) {
                $ids[] = $sid;
            }
        }
        return $ids;
    }

    /**
     * Asks the function's own check route. A new URL and its permissions take a few seconds to
     * propagate (403 at first), so it is retried. Passes only on the runtime's 404 + x-arco-http: not-served.
     * An IAM URL (via: 'domain') is asked with a SigV4-signed request.
     *
     * @return string|null why it failed, null when it passed
     */
    private function check(string $url, bool $signed): ?string
    {
        $error = '';
        for ($try = 1; $try <= self::CHECK_TRIES; $try++) {
            try {
                $options = ['http_errors' => false, 'allow_redirects' => false, 'timeout' => self::CHECK_TIMEOUT_SECONDS];
                $target = $url . ltrim(self::CHECK_PATH, '/');
                $response = $signed === false || $this->signer === null
                    ? $this->http->request('GET', $target, $options)
                    : $this->http->send($this->signer->sign(new Request('GET', $target), $this->lambda->getRegion()), $options);
                if ($response->getStatusCode() === 404 && $response->getHeaderLine('x-arco-http') === 'not-served') {
                    return null;
                }
                $error = 'HTTP ' . $response->getStatusCode();
            } catch (GuzzleException $e) {
                $error = $e->getMessage();
            }
            if ($try < self::CHECK_TRIES) {
                $this->sleeper->sleep(self::CHECK_PAUSE_SECONDS);
            }
        }
        return $error;
    }

    /** Reserved concurrency from maxInstances; a limit removed from arco.php is lifted, and no write is made when none is set. */
    private function concurrency(string $function, HttpConfig $http): void
    {
        if ($http->maxInstances !== null) {
            Aws::call($this->lambda, 'PutFunctionConcurrency', ['FunctionName' => $function, 'ReservedConcurrentExecutions' => $http->maxInstances]);
            return;
        }
        $current = Aws::call($this->lambda, 'GetFunctionConcurrency', ['FunctionName' => $function]);
        if (isset($current['ReservedConcurrentExecutions'])) {
            Aws::call($this->lambda, 'DeleteFunctionConcurrency', ['FunctionName' => $function]);
        }
    }

    /**
     * Removes the URL and statements this deploy created (not ones that were already there), each one
     * even if another fails,
     * so a failed check never leaves a public URL on code that did not pass it.
     *
     * @param Created $created
     * @return AwsException|null the first error, for the caller to surface after reporting the failure
     */
    private function undo(string $function, array $created): ?AwsException
    {
        $calls = [];
        if ($created['url']) {
            $calls[] = fn () => $this->lambda->deleteFunctionUrlConfig(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]);
        } elseif ($created['flipped'] !== null) {
            // Only a URL this call changed goes back, to the auth type it had.
            $calls[] = fn () => Aws::call($this->lambda, 'UpdateFunctionUrlConfig', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'AuthType' => $created['flipped']]);
        }
        foreach ($created['sids'] as $sid) {
            $calls[] = fn () => $this->lambda->removePermission(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'StatementId' => $sid]);
        }
        foreach ($created['restore'] as $sid) {
            $calls[] = fn () => $this->addPublicStatement($function, $sid);
        }
        $failure = null;
        foreach ($calls as $call) {
            try {
                $call();
            } catch (AwsException $e) {
                $failure ??= $e;
            }
        }
        return $failure;
    }

    /** @param Closure(): mixed $call */
    private function tolerateMissing(Closure $call): void
    {
        try {
            $call();
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    /** Deletes the function's URL, then the function itself (a missing one is fine). */
    public function remove(AppConfig $config, string $name): void
    {
        $function = $config->httpFunctionName($name);
        $this->tolerateMissing(fn () => $this->lambda->deleteFunctionUrlConfig(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]));
        $this->function->delete($function);
    }

    /**
     * The names of this environment's HTTP functions that exist in AWS, from one tag-filtered lookup and
     * the name prefix, so a similar name of another app or environment is never matched.
     *
     * @param array<string, string> $tags
     * @return list<string>
     */
    public function existing(AppConfig $config, array $tags): array
    {
        return TaggedFunctions::suffixes($this->tagging, $tags, $config->httpFunctionPrefix());
    }
}
