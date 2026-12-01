<?php declare(strict_types=1);

// Arco worker runtime: entrypoint of a queue's worker function (<app>-<env>-queue-<name>), started by
// /var/task/bootstrap when ARCO_WORKER_QUEUE is set. Prepares the environment exactly like
// runtime/console.php (Preparation: variable bundle, secrets, storage, phpIni), then becomes `php artisan arco:work`, which boots
// Laravel once and serves every invocation through the Runtime API.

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
    $config = Preparation::config($root);
    $console = is_array($config['console'] ?? null) ? $config['console'] : [];
    $entry = is_string($console['entry'] ?? null) ? $console['entry'] : null;
    if ($entry === null) {
        throw new \RuntimeException('The app has no artisan entry point: a queue worker needs Laravel (artisan).');
    }
    $artisan = "$root/app/$entry";
    if (! is_file($artisan)) {
        throw new \RuntimeException("The artisan entry point $artisan does not exist.");
    }

    ['env' => $childEnv, 'binary' => $binary, 'secrets' => $secrets, 'variables' => $variables] = Preparation::run($env, $root, $started);
    // FrankenPHP's php-cli shifts $argv by one; console-cli.php gives scripts PHP's argv back.
    $php = basename($binary) === 'frankenphp' ? [$binary, 'php-cli', __DIR__ . '/console-cli.php'] : [$binary];
    $arguments = [...array_slice($php, 1), $artisan, 'arco:work'];
    if (! chdir("$root/app")) {
        throw new \RuntimeException("Cannot enter $root/app.");
    }
    $log(['arco' => 'worker_ready', 'queue' => $env['ARCO_WORKER_QUEUE'] ?? null, 'secrets' => $secrets, 'variables' => $variables]);
} catch (\Throwable $e) {
    $log(['arco' => 'fatal', 'error' => $e->getMessage()]);
    $api->initError('Arco.WorkerInit', $e->getMessage());
    exit(1);
}

/** @var array<string, string> $childEnv */
Launcher::run($php[0], $arguments, $childEnv, $api, 'Arco.WorkerInit', $log);
