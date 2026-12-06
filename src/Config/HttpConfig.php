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
        /** `url`: the public Function URL (default); `domain`: reached only through the environment's CloudFront distribution. Any other value is kept for the Validator to refuse. */
        public string $via = 'url',
    ) {
    }

    public function viaDomain(): bool
    {
        return $this->via === 'domain';
    }

    /**
     * The URLs the function answers on through the domain: https://<domain><route> for each domain and each route as
     * written. Customer (tenant) domains are not listed; `[]` for a function that is not served through the domain.
     *
     * @param list<string> $domains
     * @return list<string>
     */
    public function servedUrls(array $domains): array
    {
        if (!$this->viaDomain()) {
            return [];
        }
        $urls = [];
        foreach ($domains as $domain) {
            foreach ($this->routes as $route) {
                $urls[] = "https://$domain$route";
            }
        }
        return $urls;
    }
}
