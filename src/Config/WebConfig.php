<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/**
 * The web() setting: how the web function serves HTTP. `function` (the default) is the Function URL with the
 * FrankenPHP runtime; `event` puts an API Gateway HTTP API in front of an event-driven function.
 */
final readonly class WebConfig
{
    public const FUNCTION = 'function';
    public const EVENT = 'event';

    public function __construct(
        public string $mode = self::FUNCTION,
        /** MB of memory of the web function in event mode */
        public int $memory = 1024,
        /** minutes between warming invocations (1 to 60); false: no warming */
        public int|false $warm = 5,
        /** null: the runtime's default */
        public ?int $requestsPerProcess = null,
    ) {
    }

    public function isEvent(): bool
    {
        return $this->mode === self::EVENT;
    }
}
