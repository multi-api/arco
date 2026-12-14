<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy\Domains;

use Multiapi\Arco\Arco;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Config\HttpRoutes;

/** The CloudFormation template that puts an environment's endpoint behind CloudFront. */
final class DomainStack
{
    public const CACHING_DISABLED = '4135ea2d-6df8-44a3-9df3-4b5a84be39ad';
    public const CACHING_OPTIMIZED = '658327ea-f89d-4fab-a63d-7e88639e58f6';
    public const ALL_VIEWER_EXCEPT_HOST_HEADER = 'b689b0a8-53d0-40ab-baf2-68738e2966ac';
    /** "Always sign, preserve viewer authorization"; CloudFront rejects always, never and no-override for Web Function origins. */
    public const SIGNING_BEHAVIOR = 'always-amz-auth';
    private const ORIGIN_ID = 'arco-endpoint';
    /** CloudFront's default quota "Cache behaviors per distribution" (extra routes and cached paths together). */
    public const MAX_BEHAVIORS = 75;
    /** The viewer-request function's source, relative to the package root. */
    public const FUNCTION_SOURCE = 'resources/cloudfront/viewer-request.js';
    /** The storage behaviors' viewer-request function's source, relative to the package root. */
    public const STORAGE_FUNCTION_SOURCE = 'resources/cloudfront/storage-request.js';

    public static function stackName(AppConfig $config): string
    {
        return substr('arco-' . $config->functionName(), 0, 128);
    }

    /** CloudFront function names are unique per account and at most 64 characters. */
    public static function functionName(AppConfig $config): string
    {
        return self::accountName($config, 'host');
    }

    /** Origin access control names follow the same rules as function names. */
    public static function originAccessName(AppConfig $config): string
    {
        return self::accountName($config, 'oac');
    }

    /** An account-unique name of at most 64 characters for one of the environment's CloudFront resources. */
    public static function accountName(AppConfig $config, string $suffix): string
    {
        $name = 'arco-' . $config->functionName() . '-' . $suffix;
        return strlen($name) <= 64 ? $name : substr($name, 0, 55) . '-' . substr(md5($name), 0, 8);
    }

    /**
     * @param list<string> $cachedPaths path patterns CloudFront may cache (CachesPaths)
     * @param bool $originAccess sign origin requests (RevisionFactory::protectsEndpoint()); false only behind an emulator
     * @param list<StackOrigin> $extraOrigins origins after the Web Function's own (httpOrigins())
     * @param list<StackRoute> $extraRoutes behaviors placed before the cached paths and the default
     * @param StackOrigin|null $default the origin of the default behavior and the cached paths; null for the Web
     *     Function at $endpointDomain. Event web mode passes the HTTP API (access none, with the x-arco-origin header):
     *     the managed AllViewerExceptHostHeader policy also forwards CloudFront-Viewer-Address, so the app gets the
     *     viewer's address with no Arco origin request policy.
     * @return array<string, mixed>
     */
    public static function template(AppConfig $config, string $endpointDomain, string $certificateArn, array $cachedPaths, bool $originAccess = true, array $extraOrigins = [], array $extraRoutes = [], ?StackOrigin $default = null): array
    {
        $function = ['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']]];
        $default ??= new StackOrigin(self::ORIGIN_ID, $endpointDomain, StackOrigin::LAMBDA_WEB, min($config->timeout + 2, 60));
        $origins = [$default, ...$extraOrigins];
        $distribution = [
            'Enabled' => true,
            'Comment' => "Arco {$config->app}/{$config->environment}",
            'Aliases' => $config->domains,
            'ViewerCertificate' => [
                'AcmCertificateArn' => $certificateArn,
                'SslSupportMethod' => 'sni-only',
                'MinimumProtocolVersion' => 'TLSv1.2_2021',
            ],
            'HttpVersion' => 'http2and3',
            'IPV6Enabled' => true,
            'PriceClass' => 'PriceClass_All',
            'Origins' => self::renderOrigins($origins, false, $originAccess),
            'DefaultCacheBehavior' => [
                'TargetOriginId' => $default->id,
                'ViewerProtocolPolicy' => 'redirect-to-https',
                'AllowedMethods' => ['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'POST', 'DELETE'],
                'CachedMethods' => ['GET', 'HEAD'],
                'CachePolicyId' => self::CACHING_DISABLED,
                'OriginRequestPolicyId' => self::ALL_VIEWER_EXCEPT_HOST_HEADER,
                'Compress' => true,
                'FunctionAssociations' => [$function],
            ],
        ];
        $behaviors = self::renderRoutes($extraRoutes, $origins, self::CACHING_OPTIMIZED);
        foreach ($cachedPaths as $path) {
            $behaviors[] = [
                'PathPattern' => $path,
                'TargetOriginId' => $default->id,
                'ViewerProtocolPolicy' => 'redirect-to-https',
                'AllowedMethods' => ['GET', 'HEAD'],
                'CachedMethods' => ['GET', 'HEAD'],
                'CachePolicyId' => self::CACHING_OPTIMIZED,
                'Compress' => true,
                'FunctionAssociations' => [$function],
            ];
        }
        if ($behaviors !== []) {
            $distribution['CacheBehaviors'] = $behaviors;
        }

        $forwardHost = [
            'Type' => 'AWS::CloudFront::Function',
            'Properties' => [
                'Name' => self::functionName($config),
                'AutoPublish' => true,
                'FunctionCode' => self::functionCode(),
                'FunctionConfig' => [
                    'Comment' => 'Arco: pass the viewer host as X-Forwarded-Host, send + in the query string as %20',
                    'Runtime' => 'cloudfront-js-2.0',
                ],
            ],
        ];
        $resources = ['ForwardHost' => $forwardHost];
        $storage = array_filter($extraRoutes, static fn (StackRoute $route): bool => $route->storage) !== [];
        if ($storage) {
            $resources['StorageRequest'] = self::storageFunction($config);
        }
        if ($originAccess) {
            // Signs every origin request: with domain() the endpoint is IamAuth and only this distribution may invoke it.
            if ($default->access === StackOrigin::LAMBDA_WEB) {
                $resources['OriginAccess'] = self::originAccess($config);
            }
            $resources += self::extraAccessControls($origins, fn (string $suffix) => self::accountName($config, $suffix), "{$config->app}/{$config->environment}", 'Arco: signs requests to');
        }
        if ($storage) {
            // The cache policy only for public prefixes: an account allows 20 custom cache policies by default.
            $public = array_filter($extraRoutes, static fn (StackRoute $route): bool => $route->storage && $route->cached) !== [];
            $resources += self::storagePolicies($config, $public);
        }
        $resources['Distribution'] = ['Type' => 'AWS::CloudFront::Distribution', 'Properties' => ['DistributionConfig' => $distribution]];

        return [
            'AWSTemplateFormatVersion' => '2010-09-09',
            'Description' => "Arco custom domains for {$config->app}/{$config->environment}",
            'Resources' => $resources,
            'Outputs' => [
                'DistributionId' => ['Value' => ['Ref' => 'Distribution']],
                'DistributionDomain' => ['Value' => ['Fn::GetAtt' => ['Distribution', 'DomainName']]],
                // Lets remove find the aliases even after domain() changed in arco.php.
                'Aliases' => ['Value' => implode(',', $config->domains)],
            ],
        ];
    }

    /**
     * The origins and routes of the HTTP functions served through the domain (`via: 'domain'`): one origin
     * `http-<name>` per function (its Function URL host), and a behavior per path pattern of its routes.
     *
     * @param array<string, string> $urls function name => Function URL host; a via-domain function without an entry gets no origin
     * @param list<HttpConfig>|null $functions the functions to route (those with an entry in $urls); null: the config's via-domain ones
     * @return array{list<StackOrigin>, list<StackRoute>}
     */
    public static function httpOrigins(AppConfig $config, array $urls, ?array $functions = null): array
    {
        $origins = [];
        $routes = [];
        foreach ($functions ?? $config->httpViaDomain() as $http) {
            $host = $urls[$http->name] ?? null;
            if ($host === null) {
                // No working URL (a function that failed its check, or does not exist): never routed to.
                continue;
            }
            $id = 'http-' . $http->name;
            $origins[] = new StackOrigin($id, $host, StackOrigin::LAMBDA_URL, min($http->timeout + 2, 60));
            foreach (HttpRoutes::pathPatterns($http->routes) as $pattern) {
                $routes[] = new StackRoute($pattern, $id, true, false);
            }
        }
        return [$origins, $routes];
    }

    /**
     * The origins and routes of the storages served through the domain (`cdn`): one S3 origin `storage-<name>` per
     * storage, a cached unsigned behavior per public prefix, then the signed `<path>/*` behavior.
     *
     * @param string|null $keyGroupId the environment's key group; null: nothing is routed (no key to sign with)
     * @return array{list<StackOrigin>, list<StackRoute>}
     */
    public static function storageOrigins(AppConfig $config, ?string $keyGroupId): array
    {
        if ($keyGroupId === null) {
            return [[], []];
        }
        $origins = [];
        $routes = [];
        foreach ($config->cdnStorage() as $storage) {
            $path = $storage->cdn ?? '';
            $id = 'storage-' . $storage->name;
            $origins[] = new StackOrigin($id, $storage->bucketName($config) . '.s3.' . ($config->region ?? '') . '.amazonaws.com', StackOrigin::S3, 30);
            foreach ($storage->public as $prefix) {
                $routes[] = new StackRoute($path . '/' . $prefix . '*', $id, false, true, null, true);
            }
            $routes[] = new StackRoute($path . '/*', $id, false, false, $keyGroupId, true);
        }
        return [$origins, $routes];
    }

    /**
     * @param list<StackOrigin> $origins
     * @param bool $accessFirst the access control id comes before CustomOriginConfig (TenantDomainStack's key order)
     * @return list<array<string, mixed>>
     */
    public static function renderOrigins(array $origins, bool $accessFirst, bool $originAccess): array
    {
        $rendered = [];
        foreach ($origins as $origin) {
            $item = ['Id' => $origin->id, 'DomainName' => $origin->domain];
            if ($origin->path !== '') {
                $item['OriginPath'] = $origin->path;
            }
            $access = $originAccess && $origin->access !== StackOrigin::NONE
                ? ['OriginAccessControlId' => ['Fn::GetAtt' => [self::accessResource($origin->access), 'Id']]]
                : [];
            if ($accessFirst) {
                $item += $access;
            }
            if ($origin->access === StackOrigin::S3) {
                $item['S3OriginConfig'] = ['OriginAccessIdentity' => ''];
            } else {
                $item['CustomOriginConfig'] = [
                    'OriginProtocolPolicy' => 'https-only',
                    'HTTPSPort' => 443,
                    'OriginSSLProtocols' => ['TLSv1.2'],
                    'OriginReadTimeout' => $origin->readTimeout,
                    'OriginKeepaliveTimeout' => 5,
                ];
            }
            if (! $accessFirst) {
                $item += $access;
            }
            if ($origin->customHeaders !== []) {
                $item['OriginCustomHeaders'] = array_map(
                    static fn (string $name, string $value): array => ['HeaderName' => $name, 'HeaderValue' => $value],
                    array_keys($origin->customHeaders),
                    array_values($origin->customHeaders),
                );
            }
            $rendered[] = $item;
        }
        return $rendered;
    }

    /**
     * @param list<StackRoute> $routes
     * @param list<StackOrigin> $origins
     * @param string|array<string, mixed> $cachePolicy the CachePolicyId of cached routes
     * @return list<array<string, mixed>>
     */
    public static function renderRoutes(array $routes, array $origins, string|array $cachePolicy): array
    {
        $byId = [];
        foreach ($origins as $origin) {
            $byId[$origin->id] = $origin;
        }
        $behaviors = [];
        foreach ($routes as $route) {
            $origin = $byId[$route->originId] ?? throw new \LogicException("Route {$route->pathPattern} names the unknown origin {$route->originId}");
            $behavior = [
                'PathPattern' => $route->pathPattern,
                'TargetOriginId' => $route->originId,
                'ViewerProtocolPolicy' => 'redirect-to-https',
            ];
            if ($route->keyGroupId !== null) {
                $behavior['TrustedKeyGroups'] = [$route->keyGroupId];
            }
            $behavior['AllowedMethods'] = $route->allMethods ? ['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'POST', 'DELETE'] : ['GET', 'HEAD'];
            $behavior['CachedMethods'] = ['GET', 'HEAD'];
            if ($route->storage) {
                // Public prefixes cache as the object's Cache-Control says; signed URLs never cache, and forward only the response overrides.
                $behavior['CachePolicyId'] = $route->cached ? ['Ref' => 'StorageCachePolicy'] : self::CACHING_DISABLED;
                if (! $route->cached) {
                    $behavior['OriginRequestPolicyId'] = ['Ref' => 'StorageOriginRequest'];
                }
            } else {
                $behavior['CachePolicyId'] = $route->cached ? $cachePolicy : self::CACHING_DISABLED;
                if (! $route->cached && $origin->access !== StackOrigin::S3) {
                    $behavior['OriginRequestPolicyId'] = self::ALL_VIEWER_EXCEPT_HOST_HEADER;
                }
            }
            $behavior['Compress'] = true;
            $behavior['FunctionAssociations'] = [['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => [$route->storage ? 'StorageRequest' : 'ForwardHost', 'FunctionARN']]]];
            $behaviors[] = $behavior;
        }
        return $behaviors;
    }

    /** The resource that holds the access control of an origin kind. */
    private static function accessResource(string $access): string
    {
        return match ($access) {
            StackOrigin::LAMBDA_URL => 'OriginAccessHttp',
            StackOrigin::S3 => 'OriginAccessS3',
            default => 'OriginAccess',
        };
    }

    /**
     * The access controls of the origins that are not the Web Function's: Function URLs (type lambda, always) and S3.
     *
     * @param list<StackOrigin> $origins
     * @param callable(string): string $name the account-unique name for a suffix (`oac-http`, `oac-s3`)
     * @return array<string, array<string, mixed>>
     */
    public static function extraAccessControls(array $origins, callable $name, string $subject, string $verb): array
    {
        $kinds = array_unique(array_map(static fn (StackOrigin $o): string => $o->access, $origins));
        $resources = [];
        foreach ([StackOrigin::LAMBDA_URL => ['oac-http', 'lambda', "the HTTP functions of $subject"], StackOrigin::S3 => ['oac-s3', 's3', "the S3 origins of $subject"]] as $access => [$suffix, $type, $what]) {
            if (! in_array($access, $kinds, true)) {
                continue;
            }
            $resources[self::accessResource($access)] = [
                'Type' => 'AWS::CloudFront::OriginAccessControl',
                'Properties' => ['OriginAccessControlConfig' => [
                    'Name' => $name($suffix),
                    'Description' => "$verb $what",
                    'OriginAccessControlOriginType' => $type,
                    'SigningBehavior' => 'always',
                    'SigningProtocol' => 'sigv4',
                ]],
            ];
        }
        return $resources;
    }

    /** The JavaScript of the viewer-request function: forwards the host, rewrites '+' in the query string to %20. */
    public static function functionCode(): string
    {
        $code = file_get_contents(Arco::packageRoot() . '/' . self::FUNCTION_SOURCE);
        if ($code === false) {
            throw new \RuntimeException('Cannot read ' . self::FUNCTION_SOURCE);
        }
        return $code;
    }

    /** The JavaScript of the storage viewer-request function: drops the cdn path segment and the signed-URL query strings. */
    public static function storageFunctionCode(): string
    {
        $code = file_get_contents(Arco::packageRoot() . '/' . self::STORAGE_FUNCTION_SOURCE);
        if ($code === false) {
            throw new \RuntimeException('Cannot read ' . self::STORAGE_FUNCTION_SOURCE);
        }
        return $code;
    }

    /** The CloudFront function of the storage paths (the domain stack makes it; remove deletes it with the stack). */
    public static function storageFunctionName(AppConfig $config): string
    {
        return self::accountName($config, 'files');
    }

    /** @return array<string, mixed> */
    private static function storageFunction(AppConfig $config): array
    {
        return [
            'Type' => 'AWS::CloudFront::Function',
            'Properties' => [
                'Name' => self::storageFunctionName($config),
                'AutoPublish' => true,
                'FunctionCode' => self::storageFunctionCode(),
                'FunctionConfig' => [
                    'Comment' => 'Arco: serve storage paths from their bucket, drop the signed-URL query strings',
                    'Runtime' => 'cloudfront-js-2.0',
                ],
            ],
        ];
    }

    /**
     * The cache policy of the public storage prefixes (only when there are some) and the origin request policy of
     * the signed storage path.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function storagePolicies(AppConfig $config, bool $public): array
    {
        $policies = [
            'StorageCachePolicy' => [
                'Type' => 'AWS::CloudFront::CachePolicy',
                'Properties' => ['CachePolicyConfig' => [
                    'Name' => self::accountName($config, 'files-cache'),
                    'Comment' => 'Arco: public storage prefixes, cached only as the object\'s Cache-Control says',
                    // TTL 0 unless the object sets Cache-Control: nothing is stale unless the app asked for it.
                    'DefaultTTL' => 0,
                    'MinTTL' => 0,
                    'MaxTTL' => 31536000,
                    'ParametersInCacheKeyAndForwardedToOrigin' => [
                        'EnableAcceptEncodingGzip' => true,
                        'EnableAcceptEncodingBrotli' => true,
                        'HeadersConfig' => ['HeaderBehavior' => 'none'],
                        'CookiesConfig' => ['CookieBehavior' => 'none'],
                        'QueryStringsConfig' => ['QueryStringBehavior' => 'none'],
                    ],
                ]],
            ],
            'StorageOriginRequest' => [
                'Type' => 'AWS::CloudFront::OriginRequestPolicy',
                'Properties' => ['OriginRequestPolicyConfig' => [
                    'Name' => self::accountName($config, 'files-orp'),
                    'Comment' => 'Arco: signed storage URLs, response overrides only',
                    'HeadersConfig' => ['HeaderBehavior' => 'none'],
                    'CookiesConfig' => ['CookieBehavior' => 'none'],
                    'QueryStringsConfig' => ['QueryStringBehavior' => 'whitelist', 'QueryStrings' => ['response-content-disposition', 'response-content-type']],
                ]],
            ],
        ];
        if (! $public) {
            unset($policies['StorageCachePolicy']);
        }
        return $policies;
    }

    /** @return array<string, mixed> */
    private static function originAccess(AppConfig $config): array
    {
        return [
            'Type' => 'AWS::CloudFront::OriginAccessControl',
            'Properties' => [
                'OriginAccessControlConfig' => [
                    'Name' => self::originAccessName($config),
                    'Description' => "Arco: signs requests to {$config->app}/{$config->environment}",
                    'OriginAccessControlOriginType' => 'lambda',
                    // The only behaviour Web Function origins accept: signs, and keeps the viewer's Authorization.
                    'SigningBehavior' => self::SIGNING_BEHAVIOR,
                    // HomeRegion endpoints are regional: SigV4, not SigV4a.
                    'SigningProtocol' => 'sigv4',
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $template */
    public static function body(array $template): string
    {
        return json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
