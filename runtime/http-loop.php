<?php declare(strict_types=1);

// Arco HTTP loop: the process http.php execs. Boots the app once, in web mode like public/index.php, and serves
// Function URL and API Gateway (payload 2.0) events through multiapi/arco-laravel's LambdaHttpLoop until the Runtime API fails.

use Multiapi\Arco\ConsoleRuntime\Preparation;
use Multiapi\Arco\ConsoleRuntime\RuntimeApi;
use Multiapi\Arco\ConsoleRuntime\Telemetry;

foreach (glob(__DIR__ . '/console/*.php') ?: [] as $file) {
    require_once $file;
}

define('LARAVEL_START', microtime(true));
// Laravel treats the CLI SAPI as a console unless told otherwise: this process serves web requests.
putenv('APP_RUNNING_IN_CONSOLE=false');
$_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

/** @var array<string, string> $env */
$env = getenv();
$root = $env['LAMBDA_TASK_ROOT'] ?? dirname(__DIR__);
$endpoint = $env['AWS_LAMBDA_RUNTIME_API'] ?? '127.0.0.1:9001';

$fail = static function (string $message) use ($endpoint): never {
    fwrite(fopen('php://stdout', 'wb') ?: STDOUT, json_encode(['arco' => 'fatal', 'error' => $message], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    (new RuntimeApi($endpoint))->initError('Arco.HttpInit', $message);
    exit(1);
};

try {
    foreach (["$root/app/vendor/autoload.php", "$root/app/bootstrap/app.php"] as $file) {
        if (! is_file($file)) {
            $fail("The app is incomplete: $file does not exist.");
        }
    }
    require "$root/app/vendor/autoload.php";
    $loop = 'Multiapi\\Arco\\Laravel\\Http\\LambdaHttpLoop';
    $optionsClass = 'Multiapi\\Arco\\Laravel\\Http\\LoopOptions';
    $event = ($env['ARCO_WEB_MODE'] ?? null) === 'event';
    if ($event && (! class_exists($loop) || ! class_exists($optionsClass))) {
        $fail('This app\'s multiapi/arco-laravel cannot serve web(\'event\'): update multiapi/arco-laravel to ^0.30.');
    }
    if (! class_exists($loop)) {
        $fail('This app\'s multiapi/arco-laravel cannot serve http() functions: update multiapi/arco-laravel to ^0.27.');
    }
    if (class_exists($optionsClass)) {
        try {
            $options = $optionsClass::fromEnvironment($env, $root);
        } catch (\InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    } else {
        // An arco-laravel before 0.30 serves http() functions with a plain list of routes.
        $routes = json_decode($env['ARCO_HTTP_ROUTES'] ?? '', true);
        if (! is_array($routes) || $routes === [] || array_filter($routes, static fn (mixed $route): bool => ! is_string($route)) !== []) {
            $fail('ARCO_HTTP_ROUTES is not a JSON list of paths (deploy again with arco deploy).');
        }
        $options = array_values($routes);
    }

    $app = require "$root/app/bootstrap/app.php";
    // Boot Laravel (config, providers) now, as the queue workers do, not on the first request: a broken provider or
    // config becomes an init error. The loop's kernel->handle() finds it bootstrapped (Kernel::bootstrap() is idempotent).
    // A placeholder request while booting: the `url` singleton needs one, and the kernel rebinds `request` per
    // invocation (the rebinding moves the URL generator onto the real request).
    $app->instance('request', \Illuminate\Http\Request::create('http://localhost/'));
    $app->make('Illuminate\\Contracts\\Http\\Kernel')->bootstrap();
    // After the boot: the boot bucket counts from the process start to the runtime being ready.
    $telemetry = null;
    try {
        $config = Preparation::config($root);
        $boot = isset($env['ARCO_BOOT_STARTED_AT']) ? (microtime(true) - (float) $env['ARCO_BOOT_STARTED_AT']) * 1000 : 0.0;
        $candidate = Telemetry::fromRuntime($env, $config, 'laravel', max(0.0, $boot));
        $telemetry = $candidate->enabled() ? $candidate : null;
    } catch (\Throwable) {
        // Telemetry never stops a function.
    }

    $runtimeApiClient = 'Multiapi\\Arco\\Laravel\\Queue\\RuntimeApiClient';
    $server = new $loop($app, new $runtimeApiClient($endpoint), $options, $telemetry, ($env['ARCO_HTTP_BEHIND_CLOUDFRONT'] ?? '') === '1');
} catch (\Throwable $e) {
    $fail($e::class . ': ' . $e->getMessage());
}

$server->run();
