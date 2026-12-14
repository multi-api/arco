<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

use Multiapi\Arco\Arco;
use Multiapi\Arco\Binary\BinaryException;
use Multiapi\Arco\Binary\ElfInspector;
use Multiapi\Arco\Binary\RuntimeManifest;
use Multiapi\Arco\Build\PresetRegistry;
use Multiapi\Arco\Build\RunsCommands;
use Multiapi\Arco\ConsoleRuntime\ArgumentSplitter;
use Multiapi\Arco\Deploy\Domains\DomainStack;
use Multiapi\Arco\Secrets\InvalidReference;
use Multiapi\Arco\Secrets\SecretReference;

final class Validator
{
    public const NAME = '/^[a-z][a-z0-9-]*$/';

    /**
     * Endings of the names Arco derives from <app>-<environment> for its other resources (console
     * function, resources stack, scheduler rule, CloudFront function); `-queue-` marks a worker, `-http-` an HTTP function.
     */
    public const RESERVED_SUFFIXES = ['-console', '-resources', '-scheduler', '-host'];

    private const VARIABLE = '/^[A-Za-z_][A-Za-z0-9_]*$/';
    private const SECRET_LIKE = '/(_KEY|_SECRET|_PASSWORD|_TOKEN)$/';
    /** Disks Laravel's stock config/filesystems.php defines: a storage cannot take their names. */
    private const LARAVEL_DISKS = ['s3', 'public', 'local'];
    /** Stands for the account's 12 digits in bucket names checked before the credentials resolve it. */
    private const ACCOUNT_PLACEHOLDER = '123456789012';
    private const LOG_LEVELS = ['trace', 'debug', 'info', 'warn', 'error', 'fatal'];
    /** Environment variables Lambda sets itself and refuses in function configuration. */
    private const RESERVED = [
        '_HANDLER', '_X_AMZN_TRACE_ID', 'AWS_DEFAULT_REGION', 'AWS_REGION', 'AWS_EXECUTION_ENV',
        'AWS_ACCESS_KEY', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SECRET_KEY',
        'AWS_SESSION_TOKEN', 'LAMBDA_TASK_ROOT', 'LAMBDA_RUNTIME_DIR',
    ];
    private const RESERVED_PREFIXES = ['AWS_LAMBDA_', 'AWS_XRAY_'];
    /** Every variable starting with this belongs to Arco (the ones it sets, and the ones later versions may add). */
    private const ARCO_PREFIX = 'ARCO';
    /** ARCO* names a user may set: switches the runtime reads after the bundle and secrets (docs/telemetry.md). */
    private const USER_ARCO_VARIABLES = ['ARCO_TELEMETRY_DISABLE'];
    private const HOSTNAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    private const CERTIFICATE = '/^arn:aws[a-z-]*:acm:us-east-1:\d{12}:certificate\/[A-Za-z0-9-]+$/';
    public const MAX_DOMAINS = 10;

    /** The worker keeps 3 s to answer for its batch and skips a job with less than 4 s left: below 10 s jobs barely run. */
    public const MIN_QUEUE_TIMEOUT = 10;
    /** Minutes between schedule:run invocations: the divisors of an hour that an EventBridge rate or cron expresses. */
    public const SCHEDULER_INTERVALS = SchedulerInterval::ALLOWED;
    /** Retention periods (days) CloudWatch Logs accepts. */
    public const LOG_RETENTION_DAYS = [1, 3, 5, 7, 14, 30, 60, 90, 120, 150, 180, 365, 400, 545, 731, 1096, 1827, 2192, 2557, 2922, 3288, 3653];
    /**
     * Artisan commands that write into the code directory (bootstrap/cache, public/storage), which is
     * read-only on Lambda (/var/task): they throw. view:cache works (views compile under /tmp).
     */
    private const WRITES_CODE_DIRECTORY = ['config:cache', 'route:cache', 'event:cache', 'optimize', 'storage:link'];
    /**
     * Artisan commands whose deletes in the read-only code directory fail silently: they exit 0 and
     * change nothing (optimize:clear's cache:clear and view:clear steps are the exception).
     */
    private const NO_EFFECT = ['config:clear', 'route:clear', 'event:clear', 'optimize:clear'];
    /** Artisan commands that ask for confirmation in production (ConfirmableTrait) unless given --force. */
    private const CONFIRMS_IN_PRODUCTION = [
        'migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback',
        'db:seed', 'db:wipe', 'key:generate', 'queue:clear',
    ];
    /** Artisan commands that drop every table. */
    private const DESTROYS_DATA = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:wipe'];

    /** @param PresetRegistry|null $presets detects the app's preset for the deploy command checks */
    public function __construct(private readonly ?RuntimeManifest $manifest = null, private readonly ?PresetRegistry $presets = null)
    {
    }

    /**
     * App and environment names that would collide with a name Arco gives another resource of some
     * app and environment: ending in a reserved suffix, or containing `-queue-`, or `-http-` where another
     * environment's HTTP function could start (also across the hyphen that joins them).
     */
    private static function addReservedNameErrors(AppConfig $config, ValidationResult $result): void
    {
        $queue = false;
        $suffixed = false;
        foreach (['app' => $config->app, 'environment' => $config->environment] as $kind => $name) {
            foreach (self::RESERVED_SUFFIXES as $suffix) {
                if (str_ends_with($name, $suffix)) {
                    $result->error("validation.{$kind}_name_suffix", ['name' => $name, 'suffix' => $suffix]);
                    $suffixed = true;
                }
            }
            if (str_contains($name, '-queue-')) {
                $result->error("validation.{$kind}_name_queue", ['name' => $name]);
                $queue = true;
            }
        }
        // App `shop-eu` + environment `console` is the console function of app `shop`, environment `eu`;
        // app `shop` + environment `console` is no one's (`shop` alone is no <app>-<environment>).
        foreach ($suffixed ? [] : self::RESERVED_SUFFIXES as $suffix) {
            $rest = substr($config->functionName(), 0, -strlen($suffix));
            if (str_ends_with($config->functionName(), $suffix) && str_contains($rest, '-')) {
                $result->error('validation.function_name_suffix', ['app' => $config->app, 'environment' => $config->environment, 'function' => $config->functionName(), 'suffix' => $suffix]);
            }
        }
        if (! $queue && str_contains($config->functionName(), '-queue-')) {
            $result->error('validation.function_name_queue', ['app' => $config->app, 'environment' => $config->environment, 'function' => $config->functionName()]);
        }
        $blame = self::httpCollisions($config->app, $config->functionName());
        foreach (['app' => $config->app, 'environment' => $config->environment] as $kind => $name) {
            if (in_array($kind, $blame, true)) {
                $result->error("validation.{$kind}_name_http", ['name' => $name]);
            }
        }
        if (in_array('function', $blame, true)) {
            $result->error('validation.function_name_http', ['app' => $config->app, 'environment' => $config->environment, 'function' => $config->functionName()]);
        }
    }

    /**
     * Which names make `<app>-<env>` possibly another environment's HTTP function (`<app>-<environment>-http-<name>`,
     * or its console or worker, which is `<app>-<environment>-http` plus `-console` or `-queue-x`): `-http-` (or an
     * ending in `-http`) after something that is itself an `<app>-<environment>`, so with a hyphen. `-http-` as the
     * app's own words (`my-http-api` + `prod`) collides with nothing. Each occurrence is blamed by where it lies: wholly
     * inside the app name, wholly inside the environment name (after the joining hyphen), or across the join.
     *
     * @return list<'app'|'environment'|'function'>
     */
    private static function httpCollisions(string $app, string $function): array
    {
        $blame = [];
        $joined = $function . '-';
        $offset = 0;
        while (($at = strpos($joined, '-http-', $offset)) !== false) {
            $offset = $at + 1;
            if (! str_contains(substr($joined, 0, $at), '-')) {
                continue;
            }
            $blame[] = $at + 6 <= strlen($app) ? 'app' : ($at > strlen($app) ? 'environment' : 'function');
        }
        return array_values(array_unique($blame));
    }

    private function validatePhpRuntime(AppConfig $config, string $projectDir, ValidationResult $result): void
    {
        $runtime = $config->runtime;
        if ($runtime->workers < 1 || $runtime->maxThreads < $runtime->workers) {
            $result->error('validation.workers', ['workers' => $runtime->workers, 'maxThreads' => $runtime->maxThreads]);
        }
        if ($runtime->deprecatedWorkers) {
            $result->warning('deprecated.workers_min_max');
        }
        if ($runtime->threads < 1) {
            $result->error('validation.threads', ['value' => $runtime->threads]);
        }
        foreach ($runtime->phpIni as $key => $value) {
            if (! preg_match('/^[A-Za-z0-9_.-]+$/', (string) $key)) {
                $result->error('validation.php_ini_key', ['key' => (string) $key]);
            } elseif (is_string($value) && preg_match('/[\r\n\0]/', $value)) {
                $result->error('validation.php_ini_value', ['key' => (string) $key]);
            }
        }
        if (! in_array($runtime->mode, ['direct', 'proxy'], true)) {
            $result->error('validation.mode', ['value' => $runtime->mode]);
        }
        if ($runtime->binary !== null) {
            if ($runtime->build !== null || $runtime->frankenphp !== null || $runtime->php !== null) {
                $result->warning('validation.binary_overrides_build');
            }
            $path = str_starts_with($runtime->binary, '/') ? $runtime->binary : $projectDir . '/' . $runtime->binary;
            if (! is_file($path)) {
                $result->error('validation.binary_missing', ['path' => $runtime->binary]);
            } elseif (! ElfInspector::isLinuxArm64($path)) {
                $result->error('validation.binary_arch', ['path' => $runtime->binary]);
            }
            if ($runtime->phpBinary !== null) {
                $php = str_starts_with($runtime->phpBinary, '/') ? $runtime->phpBinary : $projectDir . '/' . $runtime->phpBinary;
                if (! is_file($php)) {
                    $result->error('validation.php_binary_missing', ['path' => $runtime->phpBinary]);
                } elseif (! ElfInspector::isLinuxArm64($php)) {
                    $result->error('validation.php_binary_arch', ['path' => $runtime->phpBinary]);
                }
            }
        } else {
            try {
                ($this->manifest ?? RuntimeManifest::load())->resolve($runtime->build, $runtime->frankenphp, $runtime->php);
            } catch (BinaryException $e) {
                $result->error($e->key, $e->params);
            }
        }
    }

    public function validate(AppConfig $config, string $projectDir): ValidationResult
    {
        $result = new ValidationResult();

        if (! preg_match(self::NAME, $config->app)) {
            $result->error('validation.app_name', ['name' => $config->app]);
        }
        if (! preg_match(self::NAME, $config->environment)) {
            $result->error('validation.environment_name', ['name' => $config->environment]);
        }
        self::addReservedNameErrors($config, $result);
        if (strlen($config->functionName()) > 64) {
            $result->error('validation.function_name_length', ['name' => $config->functionName()]);
        } elseif (strlen($config->consoleFunctionName()) > 64) {
            $result->error('validation.console_function_name_length', ['name' => $config->consoleFunctionName()]);
        }
        // Always longer than the function name, which is reported above when it is already too long.
        if ($config->web->isEvent() && strlen($config->functionName()) <= 64 && strlen($config->webFunctionName()) > 64) {
            $result->error('validation.function_name_length', ['name' => $config->webFunctionName()]);
        }
        if ($config->region === null) {
            $result->error('validation.region_missing');
        } elseif (! in_array($config->region, Arco::regions(), true)) {
            $result->error('validation.region', ['region' => $config->region, 'regions' => implode(', ', Arco::regions())]);
        } elseif (! Arco::hasWebFunctions($config->region) && ! $config->web->isEvent()) {
            $result->error('validation.region_event_only', ['region' => $config->region]);
        }
        if ($config->region !== null && ! Arco::hasWebFunctions($config->region) && $config->http !== []) {
            // Lambda function URLs are missing there too (checked 2026-12-13), and http() functions are served by one.
            $result->error('validation.region_http', ['region' => $config->region]);
        }
        // A process app has no console function or scheduler: those settings are refused (validateProcess), not checked.
        $limits = ['concurrency' => $config->concurrency, 'timeout' => $config->timeout, 'maxInstances' => $config->maxInstances, 'rateLimit' => $config->rateLimit];
        if (! $config->isProcess()) {
            $limits += ['consoleTimeout' => $config->consoleTimeout, 'consoleMemory' => $config->consoleMemory];
        }
        foreach ($limits as $setting => $value) {
            self::addSettingError($result, $setting, $value);
        }
        if (! in_array($config->auth, ['public', 'iam'], true)) {
            $result->error('validation.auth', ['value' => $config->auth]);
        }
        if ($config->cacheDriver !== null) {
            $result->error('validation.cache_driver', ['value' => $config->cacheDriver]);
        }
        self::addSettingError($result, 'logLevel', $config->logLevel);
        if (! $config->isProcess()) {
            self::addSettingError($result, 'scheduler', $config->scheduler);
        }
        self::addSettingError($result, 'logRetention', $config->logRetention === false ? null : $config->logRetention);
        if (! $config->isProcess() && $config->scheduler !== null && $config->console === false) {
            $result->error('validation.scheduler_needs_console');
        }
        if ($config->account !== null && ! preg_match('/^\d{12}$/', $config->account)) {
            $result->error('validation.account', ['value' => $config->account]);
        }

        if (! $config->isProcess()) {
            $this->validatePhpRuntime($config, $projectDir, $result);
        }

        foreach ($config->permissions as $index => $statement) {
            $field = self::invalidStatementField($statement);
            if ($field !== null) {
                $result->error('validation.permission', ['index' => $index, 'field' => $field]);
            }
        }
        if ($config->permissions !== [] && $config->role !== null) {
            $result->warning('validation.permissions_with_role');
        }
        if ($config->permissionsBoundary !== null) {
            $source = $config->sources['permissionsBoundary'] ?? 'default';
            if (! PermissionsBoundary::isPolicyArn($config->permissionsBoundary)) {
                $result->error('validation.boundary_arn', ['value' => $config->permissionsBoundary, 'source' => $source]);
            }
            if ($config->role !== null) {
                $result->error('validation.boundary_with_custom_role', ['boundary' => $config->permissionsBoundary, 'source' => $source]);
            }
        }

        self::validateVpc($config, $result);
        self::validateLayers($config, $result);
        self::validateDomains($config, $result);
        self::validateQueues($config, $result);
        self::validateHttp($config, $result);
        self::validateWeb($config, $result);
        self::validateStorage($config, $result);
        foreach ($config->isProcess() ? [] : [$config->cacheTable, $config->failedJobsTable] as $table) {
            if ($table?->existing !== null && ! TableConfig::isTableName($table->existing)) {
                $result->error('validation.table_existing', ['table' => $table->kind, 'value' => $table->existing]);
            }
        }
        self::validateGenericTables($config, $result);
        self::validateProcess($config, $result);

        // The script every command goes through (artisan), as the console runtime runs it: php <entry> <args>.
        $entry = null;
        $deployCommands = $config->isProcess() ? [] : $config->deployCommands;
        if ($deployCommands !== []) {
            $preset = ($this->presets ?? PresetRegistry::default())->detect($projectDir);
            $entry = $preset instanceof RunsCommands ? $preset->commandEntry() : null;
        }
        foreach ($deployCommands as $index => $command) {
            if (trim($command) === '') {
                $result->error('validation.deploy_command_empty', ['index' => $index]);
                continue;
            }
            try {
                $arguments = ArgumentSplitter::split($command);
            } catch (\InvalidArgumentException $e) {
                $result->error('validation.deploy_command', ['command' => $command, 'reason' => $e->getMessage()]);
                continue;
            }
            if ($entry !== null) {
                self::addDeployCommandWarnings($result, $command, $arguments, $entry);
            }
        }

        foreach ($config->variables as $name => $value) {
            if (str_starts_with($name, self::ARCO_PREFIX) && ! in_array($name, self::USER_ARCO_VARIABLES, true)) {
                $result->error('validation.reserved_arco_variable', ['variable' => $name]);
                continue;
            }
            if (self::isReserved($name)) {
                $result->error('validation.reserved_variable', ['variable' => $name]);
                continue;
            }
            if (! preg_match(self::VARIABLE, $name)) {
                $result->error('validation.variable_name', ['variable' => $name]);
                continue;
            }
            if ($value === '') {
                $result->warning('validation.empty_variable', ['variable' => $name]);
                continue;
            }
            if (SecretReference::isReference($value)) {
                try {
                    SecretReference::parse($value);
                } catch (InvalidReference $e) {
                    $result->error('validation.invalid_reference', ['variable' => $name, 'reason' => $e->getMessage()]);
                }
                continue;
            }
            if (preg_match(self::SECRET_LIKE, $name)) {
                $result->warning('validation.plaintext_secret', ['variable' => $name]);
            }
        }

        return $result;
    }

    /** PHP-only settings a process app sets (any source), as the keys the error names. */
    private const PROCESS_UNSUPPORTED = [
        'console', 'scheduler', 'consoleTimeout', 'consoleMemory', 'cache', 'failedJobsTable', 'deployCommands', 'tenantDomainTarget',
        'releaseDatabaseConnections',
        'runtime.php', 'runtime.frankenphp', 'runtime.build', 'runtime.binary', 'runtime.phpBinary',
        'runtime.workers', 'runtime.maxThreads', 'runtime.threads', 'runtime.mode',
    ];

    /** Process apps refuse the PHP-only settings and check their own keys; PHP apps refuse the process-only ones. */
    private static function validateProcess(AppConfig $config, ValidationResult $result): void
    {
        $queueRoutes = [];
        foreach ($config->queues as $queue) {
            if ($queue->route !== null) {
                $queueRoutes[] = $queue;
            }
        }
        if (! $config->isProcess()) {
            foreach ($queueRoutes as $queue) {
                $result->error('validation.queue_route_php', ['queue' => $queue->name]);
            }
            if ($config->schedules !== []) {
                $result->error('validation.schedules_php', ['schedules' => implode(', ', array_map(fn (ScheduleConfig $s): string => $s->name, $config->schedules))]);
            }
            return;
        }

        foreach (self::PROCESS_UNSUPPORTED as $key) {
            if (($config->sources[$key] ?? 'default') !== 'default') {
                $result->error('validation.process_unsupported', ['key' => $key]);
            }
        }
        if ($config->runtime->phpIni !== []) {
            $result->error('validation.process_unsupported', ['key' => 'runtime.phpIni']);
        }

        $process = $config->process;
        if ($process !== null) {
            if ($process->language !== 'go') {
                $result->error('validation.process_language', ['language' => $process->language]);
            }
            if ($process->main !== null && trim($process->main) === '') {
                $result->error('validation.process_main');
            } elseif ($process->main !== null && str_starts_with($process->main, '-')) {
                // `go build` would read it as a flag.
                $result->error('validation.process_main_flag', ['main' => $process->main]);
            }
            if (! self::isRoute($process->healthPath)) {
                $result->error('validation.route', ['kind' => 'healthPath', 'name' => $process->healthPath]);
            } elseif (self::isInternalPath($process->healthPath)) {
                // The proxy answers 404 there: the deploy's check would fail and roll back.
                $result->error('validation.health_path_internal', ['path' => $process->healthPath]);
            }
            foreach ($process->command as $part) {
                if (trim($part) === '') {
                    $result->error('validation.process_command');
                    break;
                }
            }
        }

        foreach ($config->queues as $queue) {
            if (! self::isRoute($queue->route())) {
                $result->error('validation.route', ['kind' => 'queue', 'name' => $queue->name]);
            }
        }
        $byVariable = [];
        foreach ($config->queues as $queue) {
            $byVariable[QueueConfig::urlVariable($queue->name)][] = $queue->name;
        }
        foreach ($byVariable as $variable => $names) {
            if (count($names) > 1) {
                $result->error('validation.queue_variable_collision', ['queues' => implode(', ', $names), 'variable' => $variable]);
            }
        }

        foreach ($config->schedules as $schedule) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $schedule->name) !== 1 || strlen($schedule->name) > 40) {
                $result->error('validation.schedule_name', ['name' => $schedule->name]);
            }
            if (ScheduleExpression::toEventBridge($schedule->every) === null) {
                $result->error('validation.schedule_every', ['schedule' => $schedule->name, 'every' => $schedule->every]);
            }
            if ($schedule->timeout < 1 || $schedule->timeout > 900) {
                $result->error('validation.schedule_timeout', ['schedule' => $schedule->name, 'value' => $schedule->timeout]);
            }
            if (! self::isRoute($schedule->route())) {
                $result->error('validation.route', ['kind' => 'schedule', 'name' => $schedule->name]);
            }
        }
    }

    /**
     * An origin-form path Node can send as a request target: a leading `/`, then only RFC 3986 path characters
     * (unreserved, sub-delims, `:`, `@`, `/`) and `%XX` escapes. No whitespace, control characters, `?` or `#`.
     */
    private static function isRoute(string $route): bool
    {
        return preg_match("~^/(?:[A-Za-z0-9\\-._\\~!$&'()*+,;=:@/]|%[0-9A-Fa-f]{2})*\\z~", $route) === 1;
    }

    /**
     * Whether the process proxy treats the path as /_arco or /_arco/... and answers 404 (runtime/lib/supervisor.js
     * isInternalPath): every decoding level is checked (at most 5 decodes), with empty and `.` segments dropped and
     * `..` applied. A path that does not decode at all, or is still changing, counts as internal; a level that does
     * not decode further is final (a literal `%`, as in /files/100%25, is an ordinary path).
     */
    private static function isInternalPath(string $path): bool
    {
        $decoded = $path;
        for ($round = 0; $round < 5; $round++) {
            if (self::firstSegment($decoded) === '_arco') {
                return true;
            }
            // decodeURIComponent() throws on a `%` without two hex digits, and on bytes that are not UTF-8.
            $next = rawurldecode($decoded);
            if (preg_match('/%(?![0-9A-Fa-f]{2})/', $decoded) === 1 || preg_match('//u', $next) !== 1) {
                return $round === 0;
            }
            if ($next === $decoded) {
                return false;
            }
            $decoded = $next;
        }
        return true;
    }

    private static function firstSegment(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        return $segments[0] ?? null;
    }

    /**
     * The error for one scalar setting value (concurrency, timeout, maxInstances, rateLimit,
     * logLevel), or null when it is valid. Used by validate() and by `arco set` before writing.
     *
     * @return array{key: string, params: array<string, string|int>}|null
     */
    public static function settingError(string $setting, int|string $value): ?array
    {
        [$key, $ok] = match ($setting) {
            'concurrency' => ['validation.concurrency', is_int($value) && $value >= 1 && $value <= 128],
            'timeout' => ['validation.timeout', is_int($value) && $value >= 3 && $value <= 900],
            // AWS limits: maxEnvironments 2–10,000; rateLimit a multiple of 100 up to 1,000, then a
            // multiple of 1,000 up to 10,000 (0 would block all traffic, so Arco does not accept it).
            'maxInstances' => ['validation.max_instances', is_int($value) && $value >= 2 && $value <= 10000],
            'rateLimit' => ['validation.rate_limit', is_int($value) && $value >= 100 && $value <= 10000
                && $value % ($value <= 1000 ? 100 : 1000) === 0],
            'consoleTimeout' => ['validation.console_timeout', is_int($value) && $value >= 3 && $value <= 900],
            'consoleMemory' => ['validation.console_memory', is_int($value) && $value >= 128 && $value <= 10240],
            'scheduler' => ['validation.scheduler_interval', is_int($value) && in_array($value, self::SCHEDULER_INTERVALS, true)],
            'logRetention' => ['validation.log_retention', is_int($value) && in_array($value, self::LOG_RETENTION_DAYS, true)],
            'logLevel' => ['validation.log_level', in_array($value, self::LOG_LEVELS, true)],
            default => throw new \InvalidArgumentException("Unknown setting $setting."),
        };
        return $ok ? null : ['key' => $key, 'params' => ['value' => $value]];
    }

    /**
     * Warnings for deploy commands that cannot work on Lambda: the first failing command stops the deploy.
     *
     * @param list<string> $arguments
     * @param string $entry the script the runtime puts before the arguments (artisan)
     */
    private static function addDeployCommandWarnings(ValidationResult $result, string $command, array $arguments, string $entry): void
    {
        // The runtime runs `php artisan <args>`: `artisan migrate` would run `php artisan artisan migrate`
        // and fail. Warned about, not rewritten; the command after the prefix is checked as well.
        $prefix = ($arguments[0] ?? null) === 'php' ? 1 : 0;
        if (($arguments[$prefix] ?? null) === $entry) {
            $result->warning('validation.deploy_command_artisan_prefix', ['command' => $command, 'entry' => $entry]);
            $arguments = array_slice($arguments, $prefix + 1);
        }
        if ($entry !== 'artisan') {
            return;
        }
        $name = $arguments[0] ?? '';
        $params = ['command' => $command, 'name' => $name];
        if (in_array($name, self::WRITES_CODE_DIRECTORY, true)) {
            $result->warning('validation.deploy_command_read_only', $params);
        }
        if (in_array($name, self::NO_EFFECT, true)) {
            $result->warning('validation.deploy_command_no_effect', $params);
        }
        if (in_array($name, self::DESTROYS_DATA, true)) {
            $result->warning('validation.deploy_command_destroys_data', $params);
        }
        $forced = array_filter($arguments, fn (string $a): bool => $a === '--force' || str_starts_with($a, '--force='));
        if (in_array($name, self::CONFIRMS_IN_PRODUCTION, true) && $forced === []) {
            $result->warning('validation.deploy_command_needs_force', $params);
        }
    }

    private static function addSettingError(ValidationResult $result, string $setting, int|string|null $value): void
    {
        $error = $value === null ? null : self::settingError($setting, $value);
        if ($error !== null) {
            $result->error($error['key'], $error['params']);
        }
    }

    private static function validateWeb(AppConfig $config, ValidationResult $result): void
    {
        $web = $config->web;
        if (! in_array($web->mode, [WebConfig::FUNCTION, WebConfig::EVENT], true)) {
            $result->error('config.web_mode_invalid', ['mode' => $web->mode]);
            return;
        }
        if (! $web->isEvent()) {
            return;
        }
        if ($config->isProcess()) {
            $result->error('config.web_event_requires_laravel');
            return;
        }
        if ($web->memory < 128 || $web->memory > 10240) {
            $result->error('config.web_memory', ['memory' => $web->memory]);
        }
        if ($web->warm !== false && ($web->warm < 1 || $web->warm > 60)) {
            $result->error('config.web_warm', ['warm' => $web->warm]);
        }
        if ($web->requestsPerProcess !== null && $web->requestsPerProcess < 1) {
            $result->error('config.web_requests_per_process', ['value' => $web->requestsPerProcess]);
        }
        if (! in_array($web->api, WebConfig::APIS, true)) {
            $result->error('config.web_api_invalid', ['api' => $web->api]);
        } elseif ($config->region !== null && ! $web->isRest() && ! Arco::hasHttpApis($config->region)) {
            $result->error('validation.region_http_api', ['region' => $config->region]);
        }
        // API Gateway cuts an integration at 30 seconds: the function needs to answer before that.
        if ($config->timeout > 29) {
            $result->error('config.web_event_timeout', ['timeout' => $config->timeout, 'max' => 29]);
        }
        if ($config->auth === 'iam') {
            $result->error('config.web_event_auth');
        }
        if ($config->tenantDomainTarget !== null) {
            $result->error('config.web_event_tenant_domains');
        }
        foreach ($config->httpViaDomain() as $http) {
            $result->error('config.web_event_http_via_domain', ['name' => $http->name]);
        }
        if ($config->concurrency !== null) {
            $result->warning('config.web_event_ignored', ['setting' => 'concurrency']);
        }
        // <app>-<environment>-web is also the function of an environment named <environment>-web.
        if (in_array($config->environment . '-web', $config->declaredEnvironments, true)) {
            $result->error('config.web_event_name_collision', ['function' => $config->webFunctionName(), 'environment' => $config->environment . '-web']);
        }
    }

    private static function validateHttp(AppConfig $config, ValidationResult $result): void
    {
        foreach ($config->http as $http) {
            $name = $http->name;
            if ($config->isProcess()) {
                $result->error('config.http_requires_laravel', ['name' => $name]);
                continue;
            }
            if (! preg_match(self::NAME, $name)) {
                $result->error('config.http_name_invalid', ['name' => $name]);
                continue;
            }
            if (strlen($config->httpFunctionName($name)) > 64) {
                $result->error('config.http_name_too_long', ['name' => $name, 'function' => $config->httpFunctionName($name)]);
            }
            if ($http->routes === [] && $http->invalidRoutes === []) {
                $result->error('config.http_routes_missing', ['name' => $name]);
            }
            foreach ([...$http->routes, ...$http->invalidRoutes] as $route) {
                if (in_array($route, $http->invalidRoutes, true) || ! HttpRoutes::valid($route) || ($http->viaDomain() && ! HttpRoutes::validForDomain($route))) {
                    $result->error('config.http_route_invalid', ['name' => $name, 'route' => $route]);
                }
            }
            if ($http->timeout < 1 || $http->timeout > 900) {
                $result->error('config.http_timeout_invalid', ['name' => $name, 'value' => $http->timeout]);
            }
            if ($http->memory < 128 || $http->memory > 10240) {
                $result->error('config.http_memory_invalid', ['name' => $name, 'value' => $http->memory]);
            }
            if ($http->maxInstances !== null && $http->maxInstances < 1) {
                $result->error('config.http_max_instances_invalid', ['name' => $name, 'value' => $http->maxInstances]);
            }
            if ($http->via !== 'url' && $http->via !== 'domain') {
                $result->error('config.http_via_invalid', ['name' => $name]);
            } elseif ($http->viaDomain() && $config->domains === []) {
                $result->error('config.http_via_domain_needs_domain', ['name' => $name]);
            }
        }
        self::validateHttpViaDomain($config, $result);
    }

    /**
     * Two via-domain functions cannot share a CloudFront path pattern, and the patterns must fit the distribution's
     * behavior quota. Only the http patterns and the cdn storages' behaviors are counted here: the framework preset's cached paths take more slots
     * and are added by the deploy-time guard, which sees them.
     */
    private static function validateHttpViaDomain(AppConfig $config, ValidationResult $result): void
    {
        /** @var list<array{string, string}> $seen route and function name */
        $seen = [];
        $patterns = [];
        foreach ($config->httpViaDomain() as $http) {
            $own = [];
            foreach ($http->routes as $route) {
                if (! HttpRoutes::validForDomain($route)) {
                    continue;
                }
                foreach ($seen as [$other, $otherName]) {
                    if ($otherName !== $http->name && HttpRoutes::overlap($route, $other)) {
                        $result->error('config.http_route_taken', ['route' => $route, 'name' => $http->name, 'other' => $otherName]);
                        break;
                    }
                }
                $own[] = [$route, $http->name];
                foreach (HttpRoutes::pathPatterns([$route]) as $pattern) {
                    $patterns[$pattern] = true;
                }
            }
            $seen = [...$seen, ...$own];
        }
        $taken = $patterns;
        // A storage with cdn takes a behavior for its private path and one per public prefix.
        $behaviors = count($taken);
        foreach ($config->cdnStorage() as $storage) {
            $behaviors += 1 + count($storage->public);
        }
        if ($behaviors > DomainStack::MAX_BEHAVIORS) {
            $result->error('config.http_via_domain_too_many_routes', ['count' => $behaviors, 'max' => DomainStack::MAX_BEHAVIORS]);
        }
    }

    private static function validateQueues(AppConfig $config, ValidationResult $result): void
    {
        $defaults = 0;
        $deprecated = [];
        foreach ($config->queues as $queue) {
            $name = $queue->name;
            if ($queue->deprecatedConcurrency) {
                $deprecated[] = $name;
            }
            if (! preg_match(self::NAME, $name)) {
                $result->error('validation.queue_name', ['name' => $name]);
                continue;
            }
            // The dead-letter queue's name, when there is one, is the longer of the two.
            $sqsName = $queue->existing === null ? $queue->dlqName($config) ?? $queue->physicalName($config) : null;
            foreach (self::queueLengthErrors($name, $sqsName, $config->workerFunctionName($name)) as $error) {
                $result->error($error['key'], $error['params']);
            }
            if ($queue->timeout < self::MIN_QUEUE_TIMEOUT || $queue->timeout > 900) {
                $result->error('validation.queue_timeout', ['queue' => $name, 'value' => $queue->timeout]);
            }
            if ($queue->memory < 128 || $queue->memory > 10240) {
                $result->error('validation.queue_memory', ['queue' => $name, 'value' => $queue->memory]);
            }
            if ($queue->conflictingConcurrency) {
                $result->error('validation.queue_both_concurrency', ['queue' => $name]);
            }
            if ($queue->maxInstances !== null && $queue->maxInstances < 2) {
                $result->error('validation.queue_max_instances', ['queue' => $name, 'value' => $queue->maxInstances]);
            }
            $maxBatch = $queue->fifo ? 10 : 10000;
            if ($queue->batchSize < 1 || $queue->batchSize > $maxBatch) {
                $result->error('validation.queue_batch_size', ['queue' => $name, 'value' => $queue->batchSize, 'max' => $maxBatch]);
            }
            if ($queue->tries < 1) {
                $result->error('validation.queue_tries', ['queue' => $name, 'value' => $queue->tries]);
            }
            if ($queue->recursiveLoop !== null && $queue->recursionConfig() === null) {
                $result->error('validation.queue_recursive_loop', ['queue' => $name, 'value' => $queue->recursiveLoop]);
            }
            if ($queue->maintenance !== null && ! in_array($queue->maintenance, ['run', 'wait'], true)) {
                $result->error('validation.queue_maintenance', ['queue' => $name, 'value' => $queue->maintenance]);
            }
            if ($queue->default) {
                $defaults++;
            }
            if ($queue->existing !== null) {
                $parsed = QueueConfig::parseExisting($queue->existing);
                if ($parsed === null) {
                    $result->error('validation.queue_existing', ['queue' => $name, 'value' => $queue->existing]);
                } elseif (str_ends_with($parsed['name'], '.fifo') !== $queue->fifo) {
                    $result->error('validation.queue_existing_fifo', ['queue' => $name, 'value' => $queue->existing]);
                }
            }
        }
        if ($deprecated !== []) {
            $result->warning('deprecated.queue_concurrency', ['queues' => implode(', ', $deprecated)]);
        }
        if ($defaults > 1) {
            $result->error('validation.queue_default_twice');
        }
        // A created queue cannot take the name of another queue's dead-letter queue: one SQS name, two resources.
        $dlqs = [];
        foreach ($config->queues as $queue) {
            $dlq = $queue->dlqName($config);
            if ($dlq !== null) {
                $dlqs[$dlq] = $queue->name;
            }
        }
        foreach ($config->queues as $queue) {
            $owner = $queue->existing === null ? ($dlqs[$queue->physicalName($config)] ?? null) : null;
            if ($owner !== null) {
                $result->error('validation.queue_name_clash', ['queue' => $queue->name, 'other' => $owner, 'name' => $queue->physicalName($config)]);
            }
        }
    }

    /**
     * Why a queue Arco would create with the default options cannot be named so in this app and
     * environment (name rule, SQS and worker function name lengths); empty when it can.
     *
     * @return list<array{key: string, params: array<string, string>}>
     */
    public static function newQueueErrors(string $app, string $environment, string $name): array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return [['key' => 'validation.queue_name', 'params' => ['name' => $name]]];
        }
        return self::queueLengthErrors($name, QueueConfig::managedName($app, $environment, $name, dlq: true), AppConfig::queueWorkerName($app, $environment, $name));
    }

    /**
     * @param ?string $sqsName the longest SQS name Arco creates for the queue; null for an existing queue
     * @return list<array{key: string, params: array<string, string>}>
     */
    private static function queueLengthErrors(string $queue, ?string $sqsName, string $worker): array
    {
        $errors = [];
        if ($sqsName !== null && strlen($sqsName) > 80) {
            $errors[] = ['key' => 'validation.queue_name_length', 'params' => ['queue' => $queue, 'name' => $sqsName]];
        }
        if (strlen($worker) > 64) {
            $errors[] = ['key' => 'validation.worker_name_length', 'params' => ['name' => $worker]];
        }
        return $errors;
    }

    /**
     * Why a storage cannot take this name: the name rule, or one of Laravel's own disks.
     *
     * @return array{key: string, params: array<string, string>}|null
     */
    public static function storageNameError(string $name): ?array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return ['key' => 'validation.storage_name', 'params' => ['name' => $name]];
        }
        if (in_array($name, self::LARAVEL_DISKS, true)) {
            // Laravel's own disks: arco-laravel never replaces an app-defined disk, so `public` would stay
            // the local disk under /tmp on Lambda (lost on every new instance) and `s3` the default bucket.
            return ['key' => 'validation.storage_reserved', 'params' => ['name' => $name]];
        }
        return null;
    }

    /**
     * Why a storage Arco would create cannot be named so in this app and environment (name rule, bucket name length).
     *
     * @return array{key: string, params: array<string, string>}|null
     */
    public static function newStorageError(string $app, string $environment, string $name): ?array
    {
        return self::storageNameError($name)
            ?? self::bucketLengthError($name, StorageConfig::managedBucketName($app, $environment, $name, self::ACCOUNT_PLACEHOLDER));
    }

    /** @return array{key: string, params: array<string, string>}|null */
    private static function bucketLengthError(string $storage, string $bucket): ?array
    {
        return strlen($bucket) > 63 ? ['key' => 'validation.bucket_name_length', 'params' => ['storage' => $storage, 'name' => $bucket]] : null;
    }

    private static function validateStorage(AppConfig $config, ValidationResult $result): void
    {
        $defaults = 0;
        $cdnPaths = [];
        foreach ($config->storage as $storage) {
            $name = $storage->name;
            $error = self::storageNameError($name);
            if ($error !== null) {
                $result->error($error['key'], $error['params']);
                continue;
            }
            if ($storage->existing === null) {
                // Before the credentials resolve the account, count its 12 digits anyway.
                $error = self::bucketLengthError($name, $storage->bucketName($config) . ($config->account === null ? self::ACCOUNT_PLACEHOLDER : ''));
                if ($error !== null) {
                    $result->error($error['key'], $error['params']);
                }
            } elseif (! StorageConfig::isBucketName($storage->existing)) {
                $result->error('validation.storage_existing', ['storage' => $name, 'value' => $storage->existing]);
            } else {
                // Arco manages no policy, lifecycle or CORS on a bucket it did not create. A warning, not an
                // error: an environment's existing: merged over an app-level public: is legitimate.
                $ignored = array_keys(array_filter(['public' => $storage->public, 'expire' => $storage->expire, 'cors' => $storage->cors], fn (array $v) => $v !== []));
                if ($ignored !== []) {
                    $result->warning('validation.storage_existing_options', ['storage' => $name, 'options' => implode(', ', $ignored), 'bucket' => $storage->existing]);
                }
            }
            foreach ($storage->public as $prefix) {
                if ($prefix === '' || ! str_ends_with($prefix, '/')) {
                    $result->error('validation.storage_public', ['storage' => $name, 'prefix' => $prefix]);
                } elseif (strpbrk($prefix, '*?') !== false) {
                    // The prefix becomes <bucket>/<prefix>* in the bucket policy: a wildcard would make more public.
                    $result->error('validation.storage_public_wildcard', ['storage' => $name, 'prefix' => $prefix]);
                }
            }
            foreach ($storage->expire as $prefix => $days) {
                if ($days < 1 || ! str_ends_with($prefix, '/')) {
                    $result->error('validation.storage_expire', ['storage' => $name, 'prefix' => $prefix, 'days' => $days]);
                } elseif (strpbrk($prefix, '*?') !== false) {
                    $result->error('validation.storage_expire_wildcard', ['storage' => $name, 'prefix' => $prefix]);
                }
            }
            foreach ($storage->cors as $origin) {
                if ($origin !== '*' && ! preg_match('#^https?://[^\s/]+$#', $origin)) {
                    $result->error('validation.storage_cors', ['storage' => $name, 'origin' => $origin]);
                }
            }
            if ($storage->default) {
                $defaults++;
            }
            self::validateStorageCdn($config, $storage, $cdnPaths, $result);
        }
        if ($defaults > 1) {
            $result->error('validation.storage_default_twice');
        }
    }

    /**
     * `cdn:` serves the bucket through the domain's distribution, at one path segment: it needs a domain, a bucket
     * Arco manages and a PHP app, and the path must be free (the preset's cached paths are checked at deploy).
     *
     * @param array<string, string> $paths cdn path => the storage that has it, filled as storages are checked
     */
    private static function validateStorageCdn(AppConfig $config, StorageConfig $storage, array &$paths, ValidationResult $result): void
    {
        $path = $storage->cdn;
        if ($path === null) {
            return;
        }
        $name = $storage->name;
        if ($config->domains === []) {
            $result->error('validation.storage_cdn_domain', ['storage' => $name]);
        }
        if ($storage->existing !== null) {
            $result->error('validation.storage_cdn_existing', ['storage' => $name]);
        }
        if ($config->isProcess()) {
            $result->error('validation.storage_cdn_process', ['storage' => $name]);
        }
        if (preg_match('#^/[a-z0-9_-]+$#', $path) !== 1) {
            $result->error('validation.storage_cdn_path', ['storage' => $name, 'path' => $path]);
            return;
        }
        if (isset($paths[$path])) {
            $result->error('validation.storage_cdn_path_twice', ['storage' => $name, 'other' => $paths[$path], 'path' => $path]);
        }
        $paths[$path] ??= $name;
        foreach ($config->httpViaDomain() as $http) {
            foreach ($http->routes as $route) {
                if (explode('/', ltrim($route, '/'), 2)[0] === substr($path, 1)) {
                    $result->error('validation.storage_cdn_path_clash', ['storage' => $name, 'path' => $path, 'name' => $http->name, 'route' => $route]);
                    break 2;
                }
            }
        }
    }

    /** Names Arco's own tables take: <app>-<env>-cache and <app>-<env>-failed-jobs. */
    private const RESERVED_TABLE_NAMES = ['cache', 'failed-jobs'];
    /** DynamoDB's limit for table and attribute names. */
    private const DYNAMODB_NAME_MAX = 255;

    /**
     * Why a table() cannot take this name: the name rule, or one of Arco's own tables.
     *
     * @return array{key: string, params: array<string, string>}|null
     */
    public static function genericTableNameError(string $name): ?array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return ['key' => 'validation.generic_table_name', 'params' => ['name' => $name]];
        }
        if (in_array($name, self::RESERVED_TABLE_NAMES, true)) {
            return ['key' => 'validation.generic_table_reserved', 'params' => ['name' => $name]];
        }
        return null;
    }

    private static function validateGenericTables(AppConfig $config, ValidationResult $result): void
    {
        // Every DynamoDB table the app uses, ARN => call: one table cannot be two of them. Before the
        // account is known an ARN has none, and sameTable() lets it match any account.
        $taken = [];
        foreach (['cache()' => $config->cacheTable, 'failedJobsTable()' => $config->failedJobsTable] as $call => $table) {
            if ($table !== null) {
                $taken[$table->arn($config)] = $call;
            }
        }
        foreach ($config->tables as $table) {
            $name = $table->name;
            $error = self::genericTableNameError($name);
            if ($error !== null) {
                $result->error($error['key'], $error['params']);
                continue;
            }
            if ($table->existing === null) {
                $physical = $table->tableName($config);
                if (strlen($physical) > self::DYNAMODB_NAME_MAX) {
                    $result->error('validation.generic_table_name_length', ['table' => $name, 'name' => $physical]);
                    continue;
                }
            } elseif (! GenericTableConfig::isExisting($table->existing)) {
                $result->error('validation.generic_table_existing', ['table' => $name, 'value' => $table->existing]);
                continue;
            } elseif ($table->ttl !== null) {
                // TTL is set by the resources stack, which holds no table Arco did not create.
                $result->warning('validation.generic_table_existing_ttl', ['table' => $name, 'existing' => $table->existing]);
            }
            if ($table->ttl !== null && ($table->ttl === '' || strlen($table->ttl) > self::DYNAMODB_NAME_MAX)) {
                $result->error('validation.generic_table_ttl', ['table' => $name, 'value' => $table->ttl]);
            }
            $arn = $table->arn($config);
            foreach ($taken as $other => $call) {
                if (GenericTableConfig::sameTable($arn, (string) $other)) {
                    $result->error('validation.generic_table_clash', ['table' => $name, 'name' => $table->physicalName($config), 'other' => $call]);
                    continue 2;
                }
            }
            $taken[$arn] = "table('{$name}')";
        }
    }

    private static function validateVpc(AppConfig $config, ValidationResult $result): void
    {
        if ($config->vpc === null) {
            return;
        }
        $groups = [
            ['validation.vpc_subnets_count', $config->vpc->subnets, 16, '/^subnet-[0-9a-z]+$/D'],
            ['validation.vpc_security_groups_count', $config->vpc->securityGroups, 5, '/^sg-[0-9a-zA-Z]+$/D'],
        ];
        foreach ($groups as [$countKey, $ids, $max, $pattern]) {
            if ($ids === [] || count($ids) > $max) {
                $result->error($countKey, ['count' => count($ids)]);
            }
            foreach ($ids as $id) {
                if (preg_match($pattern, $id) !== 1) {
                    $result->error('validation.vpc_id', ['value' => $id]);
                }
            }
            foreach (array_keys(array_filter(array_count_values($ids), fn (int $times) => $times > 1)) as $duplicate) {
                $result->error('validation.vpc_duplicate', ['value' => (string) $duplicate]);
            }
        }
        $seen = [];
        foreach ($config->vpc->endpoints as ['service' => $service, 'id' => $id]) {
            if (! in_array($service, ['s3', 'dynamodb'], true)) {
                $result->error('validation.vpc_endpoint_service', ['value' => $service]);
            } elseif (isset($seen[$service])) {
                if ($seen[$service] !== 2) {
                    $result->error('validation.vpc_endpoint_duplicate', ['service' => $service]);
                    $seen[$service] = 2;
                }
            } else {
                $seen[$service] = 1;
            }
            if ($id !== null && preg_match('/^vpce-[0-9a-f]+$/D', $id) !== 1) {
                $result->error('validation.vpc_endpoint_id', ['value' => $id]);
            }
        }
    }

    /** layers(): version ARNs in the app's region, one version per layer, at most LambdaLayers::MAX with Arco's own. */
    private static function validateLayers(AppConfig $config, ValidationResult $result): void
    {
        if ($config->layers === []) {
            return;
        }
        $seen = [];
        foreach ($config->layers as $arn) {
            $region = LambdaLayers::region($arn);
            if ($region === null) {
                $result->error('validation.layer_arn', ['value' => $arn]);
                continue;
            }
            if ($config->region !== null && $region !== $config->region) {
                $result->error('validation.layer_region', ['layer' => $arn, 'region' => $region, 'expected' => $config->region]);
            }
            $layer = LambdaLayers::layerArn($arn);
            if (isset($seen[$layer])) {
                $result->error('validation.layer_duplicate', ['layer' => $layer]);
            }
            $seen[$layer] = true;
        }
        $count = count($config->layers) + LambdaLayers::OWN;
        if ($count > LambdaLayers::MAX) {
            $result->error('validation.layers_too_many', ['count' => $count, 'max' => LambdaLayers::MAX]);
        }
        if (! $config->web->isEvent()) {
            $result->warning('validation.layers_not_on_web_function');
        }
    }

    private static function validateDomains(AppConfig $config, ValidationResult $result): void
    {
        if ($config->tenantDomainTarget !== null) {
            $target = $config->tenantDomainTarget;
            if (! self::isHostname($target) || trim($target) !== $target) {
                $result->error('validation.tenant_domain_target', ['target' => $target]);
            }
            if (in_array($target, $config->domains, true)) {
                $result->error('validation.tenant_domain_conflict', ['target' => $target]);
            }
            // The endpoint is only locked to CloudFront (IamAuth) through a domain() whose path can be checked;
            // tenant domains alone would be served by an endpoint anyone can call with a forged host.
            if ($config->domains === []) {
                $result->error('validation.tenant_domain_requires_domain', ['target' => $target]);
            }
        }
        if ($config->domains === []) {
            if (($config->tenantDomainTarget === null && ($config->dnsProfile !== null || $config->dnsManual || $config->dnsCloudflare)) || $config->certificate !== null) {
                $result->warning('validation.domain_settings_unused');
            }
            return;
        }
        $seen = [];
        foreach ($config->domains as $domain) {
            if (str_contains($domain, '*')) {
                $result->error('validation.domain_wildcard', ['domain' => $domain]);
            } elseif (! self::isHostname($domain)) {
                $result->error('validation.domain', ['domain' => $domain]);
            } elseif (isset($seen[$domain])) {
                $result->error('validation.domain_duplicate', ['domain' => $domain]);
            }
            $seen[$domain] = true;
        }
        if (count($config->domains) > self::MAX_DOMAINS) {
            $result->error('validation.domain_count', ['count' => count($config->domains), 'max' => self::MAX_DOMAINS]);
        }
        if ($config->certificate !== null && ! preg_match(self::CERTIFICATE, $config->certificate)) {
            $result->error('validation.certificate', ['value' => $config->certificate]);
        }
    }

    /** The rules domain() values must follow: lowercase, at least two labels, no wildcard. */
    public static function isHostname(string $domain): bool
    {
        return preg_match(self::HOSTNAME, $domain) === 1;
    }

    /** Returns the first missing or malformed field of an IAM statement, or null when it is usable. */
    private static function invalidStatementField(mixed $statement): ?string
    {
        if (! is_array($statement)) {
            return 'statement';
        }
        if (! in_array($statement['Effect'] ?? null, ['Allow', 'Deny'], true)) {
            return 'Effect';
        }
        if (array_key_exists('Sid', $statement) && (! is_string($statement['Sid']) || ! preg_match('/^[A-Za-z0-9]+$/', $statement['Sid']) || str_starts_with($statement['Sid'], 'Arco'))) {
            return 'Sid';
        }
        foreach (['Action', 'Resource'] as $field) {
            $value = $statement[$field] ?? $statement["Not$field"] ?? null;
            $list = is_string($value) ? [$value] : $value;
            if (! is_array($list) || $list === [] || array_filter($list, fn ($v) => ! is_string($v) || $v === '') !== []) {
                return $field;
            }
        }
        return null;
    }

    public static function isReserved(string $name): bool
    {
        if (in_array($name, self::RESERVED, true)) {
            return true;
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
