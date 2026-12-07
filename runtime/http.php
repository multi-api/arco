<?php declare(strict_types=1);

// Arco HTTP runtime: entrypoint of an http() function (<app>-<env>-http-<name>) and of the web function of event
// web mode (<app>-<env>-web), started by /var/task/bootstrap when ARCO_HTTP_FUNCTION or ARCO_WEB_MODE=event is set.
// Prepares the environment exactly like runtime/console.php (Preparation: variable bundle, secrets, storage,
// phpIni), then becomes `php runtime/http-loop.php`, which boots Laravel once in web mode and serves every Function
// URL or API Gateway event through the Runtime API.

use Multiapi\Arco\ConsoleRuntime\Launcher;
use Multiapi\Arco\ConsoleRuntime\Preparation;
use Multiapi\Arco\ConsoleRuntime\RuntimeApi;

foreach (glob(__DIR__ . '/console/*.php') ?: [] as $file) {
    require_once $file;
}

$started = microtime(true);
$stdout = fopen('php://stdout', 'wb');
$log = static function (array $data) use ($started, $stdout): void {
    $data['ms'] = (int) round((microtime(true) - $started) * 1000);
    fwrite($stdout, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};

/** @var array<string, string> $env */
$env = getenv();
$root = $env['LAMBDA_TASK_ROOT'] ?? dirname(__DIR__);
$api = new RuntimeApi($env['AWS_LAMBDA_RUNTIME_API'] ?? '127.0.0.1:9001');

try {
    ['env' => $childEnv, 'binary' => $binary, 'secrets' => $secrets, 'variables' => $variables] = Preparation::run($env, $root, $started);
    // The app serves web requests under the CLI SAPI: Laravel must not believe it runs in a console.
    $childEnv['APP_RUNNING_IN_CONSOLE'] = 'false';
    // FrankenPHP's php-cli takes the script as its first argument.
    $php = basename($binary) === 'frankenphp' ? [$binary, 'php-cli'] : [$binary];
    $arguments = [...array_slice($php, 1), __DIR__ . '/http-loop.php'];
    if (! chdir("$root/app")) {
        throw new \RuntimeException("Cannot enter $root/app.");
    }
    $log(['arco' => 'http_ready', 'function' => $env['ARCO_HTTP_FUNCTION'] ?? null, 'mode' => ($env['ARCO_WEB_MODE'] ?? null) === 'event' ? 'event' : 'http', 'secrets' => $secrets, 'variables' => $variables]);
} catch (\Throwable $e) {
    $log(['arco' => 'fatal', 'error' => $e->getMessage()]);
    $api->initError('Arco.HttpInit', $e->getMessage());
    exit(1);
}

/** @var array<string, string> $childEnv */
Launcher::run($php[0], $arguments, $childEnv, $api, 'Arco.HttpInit', $log);
