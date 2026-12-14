<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy\Domains;

/** One origin of a domain stack's distribution. */
final readonly class StackOrigin
{
    public const LAMBDA_WEB = 'lambda-web';
    public const LAMBDA_URL = 'lambda-url';
    public const S3 = 's3';
    public const NONE = 'none';

    public function __construct(
        public string $id,
        public string $domain,
        /** How CloudFront signs requests: `lambda-web` (the Web Function's access control, always-amz-auth), `lambda-url` (a Function URL, always), `s3` (S3 access control) or `none` (unsigned custom origin). */
        public string $access,
        /** Origin read timeout in seconds. */
        public int $readTimeout,
        /** @var array<string, string> header name => value, sent to the origin with every request */
        public array $customHeaders = [],
        /** CloudFront's OriginPath: a prefix put before every request path (a REST API's stage, `/live`); empty for none. */
        public string $path = '',
    ) {
    }
}
