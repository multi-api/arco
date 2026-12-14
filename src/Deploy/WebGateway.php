<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\ApiGatewayV2\ApiGatewayV2Client;
use Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Config\AppConfig;

/**
 * The front door of event web mode: an API Gateway HTTP API named like the app and environment, with one
 * AWS_PROXY integration (payload 2.0) on the web function's live alias, a $default route and a $default
 * stage that deploys automatically.
 */
final class WebGateway implements WebFrontDoor
{
    public const STATEMENT_ID = 'arco-web-gateway';
    private const ROUTE = '$default';

    public function __construct(
        private readonly ApiGatewayV2Client $api,
        private readonly LambdaClient $lambda,
        private readonly string $region,
        private readonly string $account,
    ) {
    }

    /** The endpoint without a trailing slash. */
    public static function url(string $endpoint): string
    {
        return rtrim($endpoint, '/');
    }

    /** @return array{id: string, endpoint: string, tags: array<string, string>}|null */
    public function find(AppConfig $config): ?array
    {
        $token = null;
        do {
            $page = $this->api->getApis($token === null ? [] : ['NextToken' => $token]);
            $items = $page['Items'] ?? [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item) || ($item['Name'] ?? null) !== $config->functionName()) {
                    continue;
                }
                $id = $item['ApiId'] ?? null;
                if (! is_string($id) || $id === '') {
                    continue;
                }
                $endpoint = $item['ApiEndpoint'] ?? '';
                return ['id' => $id, 'endpoint' => is_string($endpoint) ? $endpoint : '', 'tags' => self::stringMap($item['Tags'] ?? [])];
            }
            $next = $page['NextToken'] ?? null;
            $token = is_string($next) && $next !== '' ? $next : null;
        } while ($token !== null);
        return null;
    }

    /**
     * Creates or updates the API, its integration, route, stage and the permission letting API Gateway invoke
     * the alias. An API that exists keeps its tags (callers check ownership before calling).
     *
     * @param array<string, string> $tags
     * @return array{id: string, endpoint: string, created: bool}
     */
    public function ensure(AppConfig $config, string $aliasArn, array $tags): array
    {
        $found = $this->find($config);
        $created = $found === null;
        if ($found === null) {
            $made = $this->api->createApi(['Name' => $config->functionName(), 'ProtocolType' => 'HTTP', 'Tags' => $tags]);
            $id = $made['ApiId'] ?? null;
            if (! is_string($id) || $id === '') {
                throw new \UnexpectedValueException('API Gateway returned no API id.');
            }
            $endpoint = $made['ApiEndpoint'] ?? '';
            $found = ['id' => $id, 'endpoint' => is_string($endpoint) ? $endpoint : '', 'tags' => $tags];
        }
        $id = $found['id'];

        $this->ensureIntegrationAndRoute($config, $id, $aliasArn);
        $this->ensureStage($config, $id);
        $this->allowInvoke($config, $id);

        return ['id' => $id, 'endpoint' => $found['endpoint'], 'created' => $created];
    }

    /**
     * Puts $tags on the API (an API taken over with deploy --force).
     *
     * @param array<string, string> $tags
     */
    public function tag(string $apiId, array $tags): void
    {
        $this->api->tagResource(['ResourceArn' => "arn:aws:apigateway:{$this->region}::/apis/$apiId", 'Tags' => $tags]);
    }

    /** Deletes the API and the alias statement; pieces already gone are fine. */
    public function delete(AppConfig $config): void
    {
        $found = $this->find($config);
        if ($found !== null) {
            try {
                $this->api->deleteApi(['ApiId' => $found['id']]);
            } catch (ApiGatewayV2Exception $e) {
                if ($e->getAwsErrorCode() !== 'NotFoundException') {
                    throw $e;
                }
            }
        }
        try {
            $this->lambda->removePermission([
                'FunctionName' => $config->webFunctionName(),
                'Qualifier' => LambdaFunction::ALIAS,
                'StatementId' => self::STATEMENT_ID,
            ]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    private function ensureIntegrationAndRoute(AppConfig $config, string $apiId, string $aliasArn): void
    {
        $integrations = self::items($this->api->getIntegrations(['ApiId' => $apiId])['Items'] ?? []);
        $routes = self::items($this->api->getRoutes(['ApiId' => $apiId])['Items'] ?? []);

        $route = null;
        foreach ($routes as $candidate) {
            if (($candidate['RouteKey'] ?? null) === self::ROUTE) {
                $route = $candidate;
                break;
            }
        }
        // The integration the $default route targets; the first one only when there is no route yet.
        $integration = null;
        $routeTarget = is_string($route['Target'] ?? null) ? $route['Target'] : null;
        foreach ($integrations as $candidate) {
            if (! is_string($candidate['IntegrationId'] ?? null)) {
                continue;
            }
            if ($route === null || 'integrations/' . $candidate['IntegrationId'] === $routeTarget) {
                $integration = $candidate;
                break;
            }
        }

        $timeout = min($config->timeout + 1, 30) * 1000;
        $settings = [
            'IntegrationType' => 'AWS_PROXY',
            'IntegrationUri' => $aliasArn,
            'PayloadFormatVersion' => '2.0',
            'TimeoutInMillis' => $timeout,
        ];
        if ($integration === null) {
            $made = $this->api->createIntegration(['ApiId' => $apiId, ...$settings]);
            $integrationId = $made['IntegrationId'] ?? null;
            if (! is_string($integrationId) || $integrationId === '') {
                throw new \UnexpectedValueException('API Gateway returned no integration id.');
            }
        } else {
            $integrationId = (string) $integration['IntegrationId'];
            if (($integration['IntegrationType'] ?? null) !== 'AWS_PROXY'
                || ($integration['IntegrationUri'] ?? null) !== $aliasArn
                || ($integration['PayloadFormatVersion'] ?? null) !== '2.0'
                || ! is_numeric($integration['TimeoutInMillis'] ?? null)
                || (int) $integration['TimeoutInMillis'] !== $timeout) {
                $this->api->updateIntegration(['ApiId' => $apiId, 'IntegrationId' => $integrationId, ...$settings]);
            }
        }

        $target = 'integrations/' . $integrationId;
        if ($route === null) {
            $this->api->createRoute(['ApiId' => $apiId, 'RouteKey' => self::ROUTE, 'Target' => $target]);
        } elseif ($routeTarget !== $target && is_string($route['RouteId'] ?? null)) {
            $this->api->updateRoute(['ApiId' => $apiId, 'RouteId' => $route['RouteId'], 'Target' => $target]);
        }
    }

    private function ensureStage(AppConfig $config, string $apiId): void
    {
        $limit = $config->rateLimit;
        /** @var array{ThrottlingBurstLimit?: int, ThrottlingRateLimit?: int} $wanted */
        $wanted = $limit === null ? [] : ['ThrottlingBurstLimit' => $limit, 'ThrottlingRateLimit' => $limit];

        try {
            $stage = $this->api->getStage(['ApiId' => $apiId, 'StageName' => self::ROUTE]);
        } catch (ApiGatewayV2Exception $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException' && $e->getStatusCode() !== 404) {
                throw $e;
            }
            $this->createStage($apiId, $wanted);
            return;
        }

        $current = $stage['DefaultRouteSettings'] ?? [];
        $currentLimits = [];
        foreach (['ThrottlingBurstLimit', 'ThrottlingRateLimit'] as $key) {
            if (is_array($current) && isset($current[$key]) && is_numeric($current[$key])) {
                $currentLimits[$key] = (int) $current[$key];
            }
        }
        $autoDeploy = ($stage['AutoDeploy'] ?? false) === true;
        if ($wanted === [] && $currentLimits !== []) {
            // UpdateStage is a PATCH: it can change limits but not remove them. The only way back to no
            // throttling is a new stage, a few seconds of 404 that happen only when rateLimit() is removed.
            $this->api->deleteStage(['ApiId' => $apiId, 'StageName' => self::ROUTE]);
            $this->createStage($apiId, []);
            return;
        }
        if (! $autoDeploy || ($wanted !== [] && $currentLimits !== $wanted)) {
            $args = ['ApiId' => $apiId, 'StageName' => self::ROUTE, 'AutoDeploy' => true];
            if ($wanted !== []) {
                $args['DefaultRouteSettings'] = $wanted;
            }
            $this->api->updateStage($args);
        }
    }

    /** @param array{ThrottlingBurstLimit?: int, ThrottlingRateLimit?: int} $limits */
    private function createStage(string $apiId, array $limits): void
    {
        if ($limits === []) {
            $this->api->createStage(['ApiId' => $apiId, 'StageName' => self::ROUTE, 'AutoDeploy' => true]);
            return;
        }
        $this->api->createStage(['ApiId' => $apiId, 'StageName' => self::ROUTE, 'AutoDeploy' => true, 'DefaultRouteSettings' => $limits]);
    }

    private function allowInvoke(AppConfig $config, string $apiId): void
    {
        $sourceArn = "arn:aws:execute-api:{$this->region}:{$this->account}:$apiId/*/*";
        $permission = [
            'FunctionName' => $config->webFunctionName(),
            'Qualifier' => LambdaFunction::ALIAS,
            'StatementId' => self::STATEMENT_ID,
            'Action' => 'lambda:InvokeFunction',
            'Principal' => 'apigateway.amazonaws.com',
            'SourceArn' => $sourceArn,
        ];
        LambdaPermission::ensure($this->lambda, $permission);
    }

    /** @return list<array<mixed>> */
    private static function items(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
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
