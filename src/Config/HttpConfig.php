<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/** One HTTP function: a plain Lambda with a public Function URL that serves only the listed routes. */
final readonly class HttpConfig
{
    public function __construct(
        public string $name,
        /** @var list<string> exact paths, or prefixes ending in `/*` */
        public array $routes,
        public int $timeout = 30,
        public int $memory = 1024,
        /** null: no reserved concurrency */
        public ?int $maxInstances = null,
        /** @var list<string> labels such as `(int)` of `routes` entries that were not strings; only the Validator reads them */
        public array $invalidRoutes = [],
    ) {
    }
}
