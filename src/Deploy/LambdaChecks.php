<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Deploy\Domains\Aws;

/** What the HTTP functions and the event web function share before and after they take traffic. */
final class LambdaChecks
{
    public const CHECK_PATH = '/.arco-http-check';
    private const CHECK_TRIES = 10;
    private const CHECK_PAUSE_SECONDS = 3;

    public function __construct(private readonly LambdaClient $lambda, private readonly Sleeper $sleeper)
    {
    }

    /**
     * Invokes the version itself (not the alias, not a URL) with a synthetic 2.0 event for GET /.arco-http-check
     * and passes only on the runtime's 404 + x-arco-http: not-served and no function error. The invoke waits for
     * the version's initialisation; only a version still being made ready, or throttling, is retried.
     *
     * @param array<string, string> $headers sent with the event, next to the host
     * @return string|null why it failed, null when it passed
     */
    public function precheck(string $function, string $version, array $headers = []): ?string
    {
        $event = json_encode([
            'version' => '2.0',
            'rawPath' => self::CHECK_PATH,
            'rawQueryString' => '',
            'headers' => ['host' => 'arco-http-check.invalid', ...$headers],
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
            $answer = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];
            if (($payload['statusCode'] ?? null) === 404 && ($answer['x-arco-http'] ?? null) === 'not-served') {
                return null;
            }
            return 'HTTP ' . (is_int($payload['statusCode'] ?? null) ? $payload['statusCode'] : 'none');
        }
    }

    /** Reserved concurrency; null lifts a limit that was set, and no write is made when none is. */
    public function concurrency(string $function, ?int $reserved): void
    {
        if ($reserved !== null) {
            Aws::call($this->lambda, 'PutFunctionConcurrency', ['FunctionName' => $function, 'ReservedConcurrentExecutions' => $reserved]);
            return;
        }
        $current = Aws::call($this->lambda, 'GetFunctionConcurrency', ['FunctionName' => $function]);
        if (isset($current['ReservedConcurrentExecutions'])) {
            Aws::call($this->lambda, 'DeleteFunctionConcurrency', ['FunctionName' => $function]);
        }
    }
}
