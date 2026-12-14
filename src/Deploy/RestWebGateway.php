<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\ApiGateway\ApiGatewayClient;
use Aws\ApiGateway\Exception\ApiGatewayException;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Config\AppConfig;

/**
 * Event web mode's front door in a region without API Gateway HTTP APIs (sa-west-1): a REGIONAL REST API named like
 * the app and environment, with method ANY on the root and on `{proxy+}`, each an AWS_PROXY integration (payload
 * 1.0, which multiapi/arco-laravel's HTTP loop serves) on the web function's live alias, deployed to the stage
 * `live`. Its URL carries the stage: https://<id>.execute-api.<region>.amazonaws.com/live.
 */
final class RestWebGateway implements WebFrontDoor
{
    public const STAGE = 'live';
    private const PROXY = '{proxy+}';
    private const BINARY = '*/*';
    /** A REST API integration waits at most 29 s. */
    private const MAX_TIMEOUT = 29;

    public function __construct(
        private readonly ApiGatewayClient $api,
        private readonly LambdaClient $lambda,
        private readonly string $region,
        private readonly string $account,
    ) {
    }

    public function find(AppConfig $config): ?array
    {
        $position = null;
        do {
            $page = $this->api->getRestApis(['limit' => 500, ...($position === null ? [] : ['position' => $position])]);
            $items = $page['items'] ?? [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item) || ($item['name'] ?? null) !== $config->functionName()) {
                    continue;
                }
                $id = $item['id'] ?? null;
                if (! is_string($id) || $id === '') {
                    continue;
                }
                return ['id' => $id, 'endpoint' => $this->endpoint($id), 'tags' => self::stringMap($item['tags'] ?? [])];
            }
            $next = $page['position'] ?? null;
            $position = is_string($next) && $next !== '' ? $next : null;
        } while ($position !== null);
        return null;
    }

    public function ensure(AppConfig $config, string $aliasArn, array $tags): array
    {
        $found = $this->find($config);
        $created = $found === null;
        if ($found === null) {
            $made = $this->api->createRestApi([
                'name' => $config->functionName(),
                'endpointConfiguration' => ['types' => ['REGIONAL']],
                // Every body passes as base64 (isBase64Encoded), so uploads and binary answers arrive intact.
                'binaryMediaTypes' => [self::BINARY],
                'tags' => $tags,
            ]);
            $id = $made['id'] ?? null;
            if (! is_string($id) || $id === '') {
                throw new \UnexpectedValueException('API Gateway returned no REST API id.');
            }
        } else {
            $id = $found['id'];
            $types = $this->api->getRestApi(['restApiId' => $id])['binaryMediaTypes'] ?? [];
            if (! is_array($types) || ! in_array(self::BINARY, $types, true)) {
                // A media type in a patch path escapes "/" as "~1".
                $this->api->updateRestApi(['restApiId' => $id, 'patchOperations' => [['op' => 'add', 'path' => '/binaryMediaTypes/*~1*']]]);
            }
        }

        $uri = "arn:aws:apigateway:{$this->region}:lambda:path/2015-03-31/functions/$aliasArn/invocations";
        $timeout = min($config->timeout + 1, self::MAX_TIMEOUT) * 1000;
        foreach ($this->resources($id) as $resourceId) {
            $this->ensureMethod($id, $resourceId, $uri, $timeout);
        }
        // A deployment snapshots the methods into the stage; one per deploy keeps the stage on what was just set.
        $this->api->createDeployment(['restApiId' => $id, 'stageName' => self::STAGE]);
        $this->ensureThrottling($config, $id);
        $this->allowInvoke($config, $id);

        return ['id' => $id, 'endpoint' => $this->endpoint($id), 'created' => $created];
    }

    public function tag(string $apiId, array $tags): void
    {
        $this->api->tagResource(['resourceArn' => "arn:aws:apigateway:{$this->region}::/restapis/$apiId", 'tags' => $tags]);
    }

    public function delete(AppConfig $config): void
    {
        $found = $this->find($config);
        if ($found !== null) {
            try {
                $this->api->deleteRestApi(['restApiId' => $found['id']]);
            } catch (ApiGatewayException $e) {
                if ($e->getAwsErrorCode() !== 'NotFoundException') {
                    throw $e;
                }
            }
        }
        try {
            $this->lambda->removePermission([
                'FunctionName' => $config->webFunctionName(),
                'Qualifier' => LambdaFunction::ALIAS,
                'StatementId' => WebGateway::STATEMENT_ID,
            ]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    private function endpoint(string $id): string
    {
        return "https://$id.execute-api.{$this->region}.amazonaws.com/" . self::STAGE;
    }

    /**
     * The root resource and `/{proxy+}` (created when missing): the root answers `/`, the proxy every other path.
     *
     * @return list<string>
     */
    private function resources(string $apiId): array
    {
        $root = null;
        $proxy = null;
        $items = $this->api->getResources(['restApiId' => $apiId, 'limit' => 500])['items'] ?? [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null)) {
                continue;
            }
            if (($item['path'] ?? null) === '/') {
                $root = $item['id'];
            } elseif (($item['path'] ?? null) === '/' . self::PROXY) {
                $proxy = $item['id'];
            }
        }
        if ($root === null) {
            throw new \UnexpectedValueException("API Gateway returned no root resource for REST API $apiId.");
        }
        if ($proxy === null) {
            $made = $this->api->createResource(['restApiId' => $apiId, 'parentId' => $root, 'pathPart' => self::PROXY]);
            $proxy = $made['id'] ?? null;
            if (! is_string($proxy) || $proxy === '') {
                throw new \UnexpectedValueException('API Gateway returned no resource id.');
            }
        }
        return [$root, $proxy];
    }

    /** Method ANY without authorization and its AWS_PROXY integration on the alias; written only when they differ. */
    private function ensureMethod(string $apiId, string $resourceId, string $uri, int $timeout): void
    {
        $key = ['restApiId' => $apiId, 'resourceId' => $resourceId, 'httpMethod' => 'ANY'];
        try {
            $method = $this->api->getMethod($key)->toArray();
        } catch (ApiGatewayException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
            $method = null;
        }
        if ($method === null || ($method['authorizationType'] ?? null) !== 'NONE') {
            if ($method !== null) {
                $this->api->deleteMethod($key);
            }
            $this->api->putMethod([...$key, 'authorizationType' => 'NONE']);
            $method = [];
        }
        $integration = is_array($method['methodIntegration'] ?? null) ? $method['methodIntegration'] : [];
        if (($integration['type'] ?? null) === 'AWS_PROXY' && ($integration['uri'] ?? null) === $uri
            && is_numeric($integration['timeoutInMillis'] ?? null) && (int) $integration['timeoutInMillis'] === $timeout) {
            return;
        }
        $this->api->putIntegration([...$key, 'type' => 'AWS_PROXY', 'integrationHttpMethod' => 'POST', 'uri' => $uri, 'timeoutInMillis' => $timeout]);
    }

    /** rateLimit() as the stage's default method throttling (every method, every path); none removes it. */
    private function ensureThrottling(AppConfig $config, string $apiId): void
    {
        $methods = $this->api->getStage(['restApiId' => $apiId, 'stageName' => self::STAGE])['methodSettings'] ?? [];
        $settings = is_array($methods) && is_array($methods['*/*'] ?? null) ? $methods['*/*'] : null;
        $limit = $config->rateLimit;
        if ($limit === null) {
            if ($settings !== null) {
                $this->api->updateStage(['restApiId' => $apiId, 'stageName' => self::STAGE, 'patchOperations' => [['op' => 'remove', 'path' => '/*/*']]]);
            }
            return;
        }
        $rate = $settings['throttlingRateLimit'] ?? null;
        $burst = $settings['throttlingBurstLimit'] ?? null;
        if (is_numeric($rate) && is_numeric($burst) && (int) $rate === $limit && (int) $burst === $limit) {
            return;
        }
        $this->api->updateStage(['restApiId' => $apiId, 'stageName' => self::STAGE, 'patchOperations' => [
            ['op' => 'replace', 'path' => '/*/*/throttling/rateLimit', 'value' => (string) $limit],
            ['op' => 'replace', 'path' => '/*/*/throttling/burstLimit', 'value' => (string) $limit],
        ]]);
    }

    private function allowInvoke(AppConfig $config, string $apiId): void
    {
        LambdaPermission::ensure($this->lambda, [
            'FunctionName' => $config->webFunctionName(),
            'Qualifier' => LambdaFunction::ALIAS,
            'StatementId' => WebGateway::STATEMENT_ID,
            'Action' => 'lambda:InvokeFunction',
            'Principal' => 'apigateway.amazonaws.com',
            // stage/method/path: any of them.
            'SourceArn' => "arn:aws:execute-api:{$this->region}:{$this->account}:$apiId/*",
        ]);
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (is_string($item)) {
                $out[(string) $key] = $item;
            }
        }
        return $out;
    }
}
