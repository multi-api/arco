<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy\Domains;

use Multiapi\Arco\Config\AppConfig;

/** Shared tenant distribution and connection group; tenants are managed outside the stack. */
final class TenantDomainStack
{
    public static function stackName(AppConfig $config): string
    {
        return substr('arco-' . $config->functionName(), 0, 115) . '-tenants';
    }

    /** The viewer-request CloudFront function of the stack (named like the stack's other resources). */
    public static function functionName(AppConfig $config): string
    {
        return self::name($config, 'host');
    }

    /**
     * Names the target: CloudFormation applies no change made to outputs alone, so a moved target also changes
     * this resource (updated in place) and the stack's Target output follows. At most 128 characters.
     */
    private static function functionComment(string $target): string
    {
        $comment = 'Arco tenant host and query forwarding for ' . Hostname::normalize($target);
        return strlen($comment) <= 128 ? $comment : 'Arco tenant host and query forwarding, target sha256 ' . substr(hash('sha256', Hostname::normalize($target)), 0, 16);
    }

    private static function name(AppConfig $config, string $suffix): string
    {
        $name = 'arco-' . $config->functionName() . '-tenant-' . $suffix;
        return strlen($name) <= 64 ? $name : substr($name, 0, 55) . '-' . substr(md5($name), 0, 8);
    }

    /**
     * @param list<string> $cachedPaths
     * @param bool $originAccess sign origin requests (RevisionFactory::protectsEndpoint()); false only behind an emulator
     * @param list<StackOrigin> $extraOrigins origins after the Web Function's own (DomainStack::httpOrigins())
     * @param list<StackRoute> $extraRoutes behaviors placed before the cached paths and the default
     * @param StackOrigin|null $default the origin of the default behavior and the cached paths; null for the Web Function
     *     at $endpointDomain. Event web mode passes its API (access none, with the x-arco-origin header), as for domain():
     *     its cached routes are then the assets bucket's, the same for every customer, so they use the managed
     *     CachingOptimized policy rather than one keyed by the customer's host.
     * @return array<string, mixed>
     */
    public static function template(AppConfig $config, string $endpointDomain, array $cachedPaths, bool $originAccess = true, array $extraOrigins = [], array $extraRoutes = [], ?StackOrigin $default = null): array
    {
        $function = ['EventType' => 'viewer-request', 'FunctionARN' => ['Fn::GetAtt' => ['ForwardHost', 'FunctionARN']]];
        $default ??= new StackOrigin('arco-endpoint', $endpointDomain, StackOrigin::LAMBDA_WEB, min($config->timeout + 2, 60));
        // As domain(): every viewer header, cookie and query string except Host, which must stay the endpoint's own
        // (the origin access control signs for it). The app reads the customer's host from X-Forwarded-Host, set by
        // the viewer-request function, and the client address from X-Forwarded-For.
        $policy = DomainStack::ALL_VIEWER_EXCEPT_HOST_HEADER;
        $origins = [$default, ...$extraOrigins];
        $distribution = [
            'ConnectionMode' => 'tenant-only',
            'Enabled' => true,
            'Comment' => "Arco tenant domains {$config->app}/{$config->environment}",
            'HttpVersion' => 'http2and3',
            // No certificate of its own: each distribution tenant brings its managed certificate. Left out,
            // CloudFormation sends SSLv3 as the minimum protocol and CloudFront refuses it for a tenant-only
            // (always SNI) distribution. This is the shape CloudFront itself reports for such a distribution,
            // with the security policy domain() uses.
            'ViewerCertificate' => [
                'CloudFrontDefaultCertificate' => true,
                'SslSupportMethod' => 'sni-only',
                'MinimumProtocolVersion' => 'TLSv1.2_2021',
            ],
            'Origins' => DomainStack::renderOrigins($origins, true, true),
            'DefaultCacheBehavior' => [
                'TargetOriginId' => $default->id,
                'ViewerProtocolPolicy' => 'redirect-to-https',
                'AllowedMethods' => ['GET', 'HEAD', 'OPTIONS', 'PUT', 'PATCH', 'POST', 'DELETE'],
                'CachedMethods' => ['GET', 'HEAD'],
                'CachePolicyId' => DomainStack::CACHING_DISABLED,
                'OriginRequestPolicyId' => $policy,
                'Compress' => true,
                'FunctionAssociations' => [$function],
            ],
        ];
        $assetPolicy = ['Fn::GetAtt' => ['AssetCachePolicy', 'Id']];
        $hostKeyed = $default->access === StackOrigin::LAMBDA_WEB || $cachedPaths !== [];
        $behaviors = DomainStack::renderRoutes($extraRoutes, $origins, $hostKeyed ? $assetPolicy : DomainStack::CACHING_OPTIMIZED);
        foreach ($cachedPaths as $path) {
            $behaviors[] = [
                'PathPattern' => $path,
                'TargetOriginId' => $default->id,
                'ViewerProtocolPolicy' => 'redirect-to-https',
                'AllowedMethods' => ['GET', 'HEAD'],
                'CachedMethods' => ['GET', 'HEAD'],
                'CachePolicyId' => $assetPolicy,
                'Compress' => true,
                'FunctionAssociations' => [$function],
            ];
        }
        if ($behaviors !== []) {
            $distribution['CacheBehaviors'] = $behaviors;
        }

        // The same function as domain(). Rewriting the origin from it (cf.updateRequestOrigin) is refused by real
        // CloudFront: "The CloudFront function returned an invalid value for origin rewrite".
        $code = DomainStack::functionCode();

        if (! $originAccess) {
            $distribution['Origins'] = DomainStack::renderOrigins($origins, true, false);
        }

        $template = [
            'AWSTemplateFormatVersion' => '2010-09-09',
            'Description' => "Arco tenant domains for {$config->app}/{$config->environment}",
            'Resources' => [
                'ForwardHost' => [
                    'Type' => 'AWS::CloudFront::Function',
                    'Properties' => [
                        'Name' => self::functionName($config),
                        'AutoPublish' => true,
                        'FunctionCode' => $code,
                        'FunctionConfig' => ['Comment' => self::functionComment((string) $config->tenantDomainTarget), 'Runtime' => 'cloudfront-js-2.0'],
                    ],
                ],
                'OriginAccess' => [
                    'Type' => 'AWS::CloudFront::OriginAccessControl',
                    'Properties' => ['OriginAccessControlConfig' => [
                        'Name' => self::name($config, 'oac'),
                        'Description' => "Arco tenant domains: signs requests to {$config->app}/{$config->environment}",
                        'OriginAccessControlOriginType' => 'lambda',
                        'SigningBehavior' => DomainStack::SIGNING_BEHAVIOR,
                        'SigningProtocol' => 'sigv4',
                    ]],
                ],
                'AssetCachePolicy' => [
                    'Type' => 'AWS::CloudFront::CachePolicy',
                    'Properties' => ['CachePolicyConfig' => [
                        'Name' => self::name($config, 'assets'),
                        'MinTTL' => 1,
                        'DefaultTTL' => 86400,
                        'MaxTTL' => 31536000,
                        'ParametersInCacheKeyAndForwardedToOrigin' => [
                            'EnableAcceptEncodingBrotli' => true,
                            'EnableAcceptEncodingGzip' => true,
                            // Cached per customer host without sending Host to the origin: the function's header carries it.
                            'HeadersConfig' => ['HeaderBehavior' => 'whitelist', 'Headers' => ['x-forwarded-host']],
                            'CookiesConfig' => ['CookieBehavior' => 'none'],
                            'QueryStringsConfig' => ['QueryStringBehavior' => 'none'],
                        ],
                    ]],
                ],
                'Distribution' => ['Type' => 'AWS::CloudFront::Distribution', 'Properties' => ['DistributionConfig' => $distribution]],
                'ConnectionGroup' => [
                    'Type' => 'AWS::CloudFront::ConnectionGroup',
                    'Properties' => ['Name' => self::name($config, 'connection'), 'Enabled' => true, 'Ipv6Enabled' => true],
                ],
            ],
            'Outputs' => [
                'DistributionId' => ['Value' => ['Ref' => 'Distribution']],
                'ConnectionGroupId' => ['Value' => ['Fn::GetAtt' => ['ConnectionGroup', 'Id']]],
                'RoutingEndpoint' => ['Value' => ['Fn::GetAtt' => ['ConnectionGroup', 'RoutingEndpoint']]],
                // Lets a later deploy refuse a changed target, and remove find the record.
                'Target' => ['Value' => $config->tenantDomainTarget],
            ],
        ];
        if (! $hostKeyed) {
            // Nothing cached per customer host: an account allows 20 custom cache policies by default.
            unset($template['Resources']['AssetCachePolicy']);
        }
        if (! $originAccess || $default->access !== StackOrigin::LAMBDA_WEB) {
            // Behind an emulator nothing is signed; event mode's API takes no access control (the origin secret header guards it).
            unset($template['Resources']['OriginAccess']);
        }
        if ($originAccess) {
            $access = DomainStack::extraAccessControls($origins, fn (string $suffix) => self::name($config, $suffix), "{$config->app}/{$config->environment}", 'Arco tenant domains: signs requests to');
            $template['Resources'] = self::insertAfter($template['Resources'], isset($template['Resources']['OriginAccess']) ? 'OriginAccess' : 'ForwardHost', $access);
        }
        return $template;
    }

    /**
     * @param array<string, mixed> $resources
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    private static function insertAfter(array $resources, string $key, array $new): array
    {
        $result = [];
        foreach ($resources as $name => $resource) {
            $result[$name] = $resource;
            if ($name === $key) {
                $result += $new;
            }
        }
        return $result;
    }
}
