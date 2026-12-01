<?php declare(strict_types=1);

namespace Multiapi\Arco\ConsoleRuntime;

/**
 * The environment every PHP function of the console zip (worker, HTTP) prepares before it becomes its real process,
 * exactly like runtime/console.php: variable bundle, secret references, writable storage and phpIni().
 */
final class Preparation
{
    /** @return array<array-key, mixed> arco-runtime.json, empty when missing or broken */
    public static function config(string $root): array
    {
        $config = json_decode((string) @file_get_contents("$root/arco-runtime.json"), true);

        return is_array($config) ? $config : [];
    }

    /**
     * @param array<string, string> $env the process environment
     * @return array{env: array<string, string>, binary: string, secrets: int, variables: int}
     *         env: the child's environment (bundle, resolved secrets, HOME, PHP_INI_SCAN_DIR, ARCO_BOOT_STARTED_AT)
     */
    public static function run(array $env, string $root, float $started): array
    {
        $config = self::config($root);
        // bundleVariables(): the bundle joins the environment before the secrets, so references inside it are resolved too.
        $bundled = (new Variables($env['AWS_REGION'] ?? ''))->load($env);
        $env = [...$env, ...$bundled];
        ['resolved' => $resolved, 'missing' => $missing] = (new Secrets($env['AWS_REGION'] ?? ''))->resolve($env);
        if ($missing !== []) {
            throw new \RuntimeException('These secret references do not exist or are not readable: ' . implode(', ', $missing));
        }
        $tmp = $env['ARCO_TMP'] ?? '/tmp/arco';
        Storage::prepare($tmp);
        $childEnv = [...$env, ...$resolved, 'HOME' => $tmp];
        $childEnv = [...$childEnv, ...PhpIni::prepare(PhpIni::withDefaults(is_array($config['phpIni'] ?? null) ? $config['phpIni'] : []), "$tmp/php", $childEnv)];
        // The child's telemetry boot bucket counts from this process's start: pcntl_exec gives it a new one.
        $processStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $childEnv['ARCO_BOOT_STARTED_AT'] = sprintf('%.6F', is_float($processStart) ? $processStart : $started);

        return [
            'env' => $childEnv,
            'binary' => $env['ARCO_PHP_BINARY'] ?? "$root/bin/frankenphp",
            'secrets' => count($resolved),
            'variables' => count($bundled),
        ];
    }
}
