<?php declare(strict_types=1);

namespace Multiapi\Arco\ConsoleRuntime;

/** Becomes the real process of a PHP function (worker, HTTP): exec when possible, else spawn and wait. */
final class Launcher
{
    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param callable(array<string, mixed>): void $log
     */
    public static function run(string $binary, array $arguments, array $env, RuntimeApi $api, string $errorType, callable $log): never
    {
        if (function_exists('pcntl_exec')) {
            // The new process replaces this one: no wrapper to forward signals or the exit code.
            pcntl_exec($binary, $arguments, $env);
            // Only reached when the exec failed: fall through to the child process.
        }
        $process = proc_open([$binary, ...$arguments], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
        if (! is_resource($process)) {
            $log(['arco' => 'fatal', 'error' => "Cannot start $binary."]);
            $api->initError($errorType, "Cannot start $binary.");
            exit(1);
        }
        exit(proc_close($process));
    }
}
