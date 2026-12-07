<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Arco;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Deploy\Domains\Aws;

/**
 * The web function of event mode: one <app>-<env>-web classic Lambda function (live alias, console package,
 * runtime started with ARCO_WEB_MODE=event) that API Gateway invokes. With a domain it also carries the origin
 * secret CloudFront sends, which stays the same across deploys.
 */
final class EventWebFunction
{
    public const MARKER = 'Arco web function';
    public const HANDLER = 'arco.web';
    /** The header CloudFront sends with the origin secret, and the deploy's checks with it. */
    public const ORIGIN_HEADER = 'x-arco-origin';

    private readonly LambdaFunction $function;
    private readonly LambdaChecks $checks;

    public function __construct(private readonly LambdaClient $lambda, Sleeper $sleeper)
    {
        $this->function = new LambdaFunction($lambda, $sleeper, 'deploy.web_missing', 'deploy.web_update_failed');
        $this->checks = new LambdaChecks($lambda, $sleeper);
    }

    public function function(): LambdaFunction
    {
        return $this->function;
    }

    public function checks(): LambdaChecks
    {
        return $this->checks;
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, string>
     */
    public static function environment(AppConfig $config, array $variables, ?string $originSecret): array
    {
        // Arco's own variables come last: a user variable of the same name must not turn the loop or the origin check off.
        return [
            ...$variables,
            'ARCO_WEB_MODE' => 'event',
            'ARCO_TIMEOUT' => (string) $config->timeout,
            ...($originSecret !== null && $originSecret !== '' ? ['ARCO_ORIGIN_SECRET' => $originSecret] : []),
            ...($config->web->requestsPerProcess !== null ? ['ARCO_REQUESTS_PER_PROCESS' => (string) $config->web->requestsPerProcess] : []),
        ];
    }

    /**
     * The origin secret CloudFront sends: none without a domain, otherwise the one the deployed function
     * already has, or a new one for a function that does not exist yet (or has none). Never logged.
     */
    public function originSecret(AppConfig $config): ?string
    {
        if ($config->domains === []) {
            return null;
        }
        try {
            $current = Aws::call($this->lambda, 'GetFunctionConfiguration', ['FunctionName' => $config->webFunctionName()]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
            $current = [];
        }
        $variables = is_array($current['Environment'] ?? null) ? ($current['Environment']['Variables'] ?? null) : null;
        $secret = is_array($variables) ? Aws::string($variables['ARCO_ORIGIN_SECRET'] ?? null) : null;
        return $secret !== null && $secret !== '' ? $secret : bin2hex(random_bytes(32));
    }

    /**
     * Whether the deployed web function is in a VPC: a deploy without vpc() must then take its functions out of it
     * (an update without VpcConfig leaves them there). False for a function that does not exist or cannot be read.
     */
    public function inVpc(AppConfig $config): bool
    {
        try {
            $current = Aws::call($this->lambda, 'GetFunctionConfiguration', ['FunctionName' => $config->webFunctionName()]);
        } catch (LambdaException $e) {
            if (in_array($e->getAwsErrorCode(), ['ResourceNotFoundException', 'AccessDeniedException'], true)) {
                return false;
            }
            throw $e;
        }
        $vpc = is_array($current['VpcConfig'] ?? null) ? $current['VpcConfig'] : [];
        return is_array($vpc['SubnetIds'] ?? null) && $vpc['SubnetIds'] !== [];
    }

    /**
     * @param array<string, string> $variables deploy variables plus ARCO_BINARY_*
     * @param array<string, string> $tags
     */
    public function request(AppConfig $config, string $bucket, string $key, ?string $versionId, string $roleArn, array $variables, ?string $originSecret, array $tags, bool $roleJustCreated = false, bool $detachVpc = false): FunctionDeploy
    {
        $code = ['S3Bucket' => $bucket, 'S3Key' => $key];
        if ($versionId !== null) {
            $code['S3ObjectVersion'] = $versionId;
        }
        return $this->function->request(
            $config->webFunctionName(),
            self::HANDLER,
            $code,
            TaggedFunctions::settings($config, self::MARKER . ' (Arco ' . Arco::version() . ')', $config->web->memory, $config->timeout, $roleArn, self::environment($config, $variables, $originSecret), $detachVpc),
            $tags,
            $roleJustCreated,
        );
    }

    /** Deletes the function (a missing one is fine). */
    public function remove(AppConfig $config): void
    {
        $this->function->delete($config->webFunctionName());
    }
}
