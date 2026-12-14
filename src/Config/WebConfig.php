<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/**
 * The web() setting: how the web function serves HTTP. `function` (the default) is the Function URL with the
 * FrankenPHP runtime; `event` puts API Gateway in front of an event-driven function: an HTTP API (`api: 'http'`, the
 * default) or a REST API (`api: 'rest'`, for regions without HTTP APIs such as sa-west-1).
 */
final readonly class WebConfig
{
    public const FUNCTION = 'function';
    public const EVENT = 'event';
    public const API_HTTP = 'http';
    public const API_REST = 'rest';
    public const APIS = [self::API_HTTP, self::API_REST];

    public function __construct(
        public string $mode = self::FUNCTION,
        /** MB of memory of the web function in event mode */
        public int $memory = 1024,
        /** minutes between warming invocations (1 to 60); false: no warming */
        public int|false $warm = 5,
        /** null: the runtime's default */
        public ?int $requestsPerProcess = null,
        /** the API Gateway API type in front of the function in event mode: 'http' or 'rest' */
        public string $api = self::API_HTTP,
    ) {
    }

    public function isEvent(): bool
    {
        return $this->mode === self::EVENT;
    }

    /** Event mode behind a REST API (API Gateway v1) instead of an HTTP API. */
    public function isRest(): bool
    {
        return $this->isEvent() && $this->api === self::API_REST;
    }
}
