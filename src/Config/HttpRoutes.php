<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/**
 * The routes an HTTP function serves. A route is an exact absolute path (`/api/usage`) or a prefix ending in
 * `/*` (`/hooks/*` matches `/hooks/x` and `/hooks/x/y`, not `/hooks`). Matching is on the decoded path,
 * case-sensitive, ignoring one trailing slash. Routes are written decoded (`/a b`, not `/a%20b`), so `%` is not
 * accepted. No query strings, no `{param}` syntax.
 */
final class HttpRoutes
{
    /** @param list<string> $routes */
    public static function matches(array $routes, string $path): bool
    {
        $path = self::withoutTrailingSlash($path);
        foreach ($routes as $route) {
            if (str_ends_with($route, '/*')) {
                if (str_starts_with($path, substr($route, 0, -1)) && strlen($path) > strlen($route) - 1) {
                    return true;
                }
            } elseif ($path === self::withoutTrailingSlash($route)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The CloudFront path patterns of routes: an exact route `/x` takes `/x` and `/x/`, a prefix `/p/*` takes
     * `/p/?*` (`?` is exactly one character, so `/p/` itself stays on the web function, as HttpRoutes serves only
     * paths strictly below a prefix), the root `/` takes `/`. Deduplicated, in order.
     *
     * @param list<string> $routes
     * @return list<string>
     */
    public static function pathPatterns(array $routes): array
    {
        $patterns = [];
        foreach ($routes as $route) {
            if (str_ends_with($route, '/*')) {
                $patterns[] = substr($route, 0, -1) . '?*';
                continue;
            }
            if ($route === '/') {
                $patterns[] = '/';
                continue;
            }
            $bare = self::withoutTrailingSlash($route);
            array_push($patterns, $bare, $bare . '/');
        }
        return array_values(array_unique($patterns));
    }

    /**
     * Whether a route can be served through CloudFront (`via: 'domain'`): a valid route whose path patterns use only
     * the characters CloudFront accepts in a PathPattern and fit its 255 characters, and that is not `/*`, which
     * would capture every path ahead of the default behavior.
     * Charset and length: https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/DownloadDistValuesCacheBehavior.html#DownloadDistValuesPathPattern
     * (A-Z a-z 0-9 _ - . * $ / ~ " ' @ : + &; `*` and `?` are wildcards, so `! ( ) , ; =` are not allowed).
     */
    public static function validForDomain(string $route): bool
    {
        if (! self::valid($route) || $route === '/*') {
            return false;
        }
        foreach (self::pathPatterns([$route]) as $pattern) {
            if (strlen($pattern) > 255 || preg_match('#^[A-Za-z0-9_.$/~"\'@:+&*?-]+$#', $pattern) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** Whether some path is served by both routes: equal exact paths, an exact path under a prefix, or one prefix under the other. */
    public static function overlap(string $a, string $b): bool
    {
        $aPrefix = str_ends_with($a, '/*');
        $bPrefix = str_ends_with($b, '/*');
        if ($aPrefix && $bPrefix) {
            $x = substr($a, 0, -1);
            $y = substr($b, 0, -1);
            return str_starts_with($x, $y) || str_starts_with($y, $x);
        }
        if ($aPrefix || $bPrefix) {
            return $aPrefix ? self::matches([$a], $b) : self::matches([$b], $a);
        }
        return self::withoutTrailingSlash($a) === self::withoutTrailingSlash($b);
    }

    private static function withoutTrailingSlash(string $path): string
    {
        return strlen($path) > 1 && str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
    }

    public static function valid(string $route): bool
    {
        $path = str_ends_with($route, '/*') ? substr($route, 0, -2) . '/' : $route;
        return preg_match('#^/[A-Za-z0-9._~!$&\'()+,;=:@/-]*$#', $path) === 1;
    }
}
