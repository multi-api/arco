<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

final class ConfigResolver
{
    /** The dns() value that means Cloudflare (a profile with this name is not reachable through dns()). */
    public const CLOUDFLARE = 'cloudflare';

    private const DEFAULTS = [
        'concurrency' => null,
        'timeout' => 30,
        'maxInstances' => null,
        'rateLimit' => null,
        'auth' => 'public',
        'logLevel' => 'info',
        'role' => null,
        'kmsKey' => null,
        'permissionsBoundary' => null,
        'vpc' => null,
        'web' => null,
        'profile' => null,
        'account' => null,
        'dns' => null,
        'tenantDomainTarget' => null,
        'certificate' => null,
        'consoleTimeout' => 900,
        'consoleMemory' => 2048,
        'cacheDriver' => null,
        'protected' => null,
        'bundleVariables' => false,
        'accessLog' => false,
        'releaseDatabaseConnections' => false,
        'telemetry' => true,
        'console' => null,
        'scheduler' => null,
        'logRetention' => null,
        'cache' => null,
        'failedJobsTable' => null,
    ];

    private const RUNTIME_DEFAULTS = [
        'build' => null,
        'frankenphp' => null,
        'php' => null,
        'binary' => null,
        'phpBinary' => null,
        'workers' => 4,
        'maxThreads' => 64,
        'threads' => 8,
        'mode' => 'direct',
    ];

    /**
     * The environments arco.php declares, and the config layer's when arco.php does not.
     *
     * @param array<string, mixed> $raw
     * @return list<string>
     */
    public static function environments(array $raw, ?ConfigLayer $layer = null): array
    {
        $environments = $raw['environments'] ?? [];
        $names = is_array($environments) ? array_map('strval', array_keys($environments)) : [];
        if ($layer !== null && ! in_array($layer->environment, $names, true)) {
            $names[] = $layer->environment;
        }
        return $names;
    }

    /**
     * What arco.php would hold for a config layer used without one: the app and the layer's environment,
     * everything else Arco's defaults. Both name and region must be in the layer; resolve() takes the region from it.
     *
     * @return array<string, mixed>
     */
    public static function layerOnly(ConfigLayer $layer): array
    {
        if ($layer->name === null) {
            throw ConfigException::make('config.layer_missing', ['key' => 'name']);
        }
        if ($layer->region === null) {
            throw ConfigException::make('config.layer_missing', ['key' => 'region']);
        }
        // The region is left to the layer, so it is reported as the layer's (source cloud).
        return App::make($layer->name)->environment($layer->environment)->toArray();
    }

    /**
     * The configuration of one environment: Arco's defaults, then arco.php's app level, its environment
     * level, then the config layer, which may only add to what arco.php resolves to (LayerConflicts).
     *
     * @param array<string, mixed> $raw arco.php's array; [] when there is none
     */
    public static function resolve(array $raw, string $environment, ?ConfigLayer $layer = null): AppConfig
    {
        /** @var array<string, array{settings: array<string, mixed>, variables: array<string, string>, runtime: array<string, mixed>, permissions?: list<array<string, mixed>>, domains?: list<string>|null, deployCommands?: list<string>|null, queues?: array<string, array<string, mixed>|false>, schedules?: array<string, array<string, mixed>|false>, storage?: array<string, array<string, mixed>|false>, tables?: array<string, array<string, mixed>|false>, http?: array<string, array<string, mixed>|false>, layers?: list<string>}> $environments */
        $environments = $raw['environments'] ?? [];
        if ($layer !== null) {
            if ($layer->environment !== $environment) {
                throw ConfigException::make('config.layer_environment', ['layer' => $layer->environment, 'environment' => $environment]);
            }
            // An environment arco.php does not declare is added, as if it had ->environment('<env>') with nothing in it.
            $environments[$environment] ??= (new Environment())->toArray();
        }
        if (! isset($environments[$environment])) {
            throw ConfigException::make('config.unknown_environment', [
                'environment' => $environment,
                'available' => implode(', ', array_keys($environments)),
            ]);
        }
        $env = $environments[$environment];

        /** @var array<string, mixed> $appSettings */
        $appSettings = $raw['settings'] ?? [];
        /** @var array<string, mixed> $declaredRuntime */
        $declaredRuntime = $raw['runtime'] ?? [];
        $appRuntime = self::inheritedRuntime($declaredRuntime, $env['runtime']);
        /** @var array<string, string> $appVariables */
        $appVariables = $raw['variables'] ?? [];
        /** @var list<array<string, mixed>> $appPermissions */
        $appPermissions = $raw['permissions'] ?? [];

        $cloud = $layer->entry ?? [];
        $cloudSettings = $cloud['settings'] ?? [];
        /** @var array<string, list<array{key: string, params: array<string, string>}>> $conflicts by kind, reported in this order */
        $conflicts = ['name' => [], 'region' => [], 'setting' => [], 'variable' => [], 'queue' => [], 'storage' => [], 'table' => [], 'schedule' => [], 'http' => []];
        /** @var list<array{key: string, params: array<string, string|int>}> $notes */
        $notes = [];

        $sources = [];
        /** @var \Closure(string): mixed $setting */
        $setting = static function (string $key) use ($appSettings, $env, $cloudSettings, &$sources): mixed {
            if (array_key_exists($key, $env['settings'])) {
                $sources[$key] = 'environment';
                return $env['settings'][$key];
            }
            if (array_key_exists($key, $appSettings)) {
                $sources[$key] = 'app';
                return $appSettings[$key];
            }
            if (array_key_exists($key, $cloudSettings)) {
                $sources[$key] = 'cloud';
                return $cloudSettings[$key];
            }
            $sources[$key] = 'default';
            return self::DEFAULTS[$key];
        };
        foreach ($cloudSettings as $key => $value) {
            $key = (string) $key;
            if ($key === 'web') {
                continue; // merged per key below (web())
            }
            $declared = array_key_exists($key, $env['settings']) ? [$env['settings'][$key]]
                : (array_key_exists($key, $appSettings) ? [$appSettings[$key]] : []);
            if ($declared !== [] && ! self::sameValue($declared[0], $value)) {
                $conflicts['setting'][] = self::conflict('setting', $key);
            }
        }

        [$name, $region] = self::layerNameAndRegion($raw, $layer, $sources, $conflicts);
        $variables = self::layerVariables($appVariables, $env['variables'], $cloud['variables'] ?? [], $sources, $conflicts);
        /** @var \Closure(string): (string|int|null) $runtimeValue */
        $runtimeValue = static function (string $key) use ($appRuntime, $env, &$sources): mixed {
            if (array_key_exists($key, $env['runtime'])) {
                $sources["runtime.$key"] = 'environment';
                return $env['runtime'][$key];
            }
            if (array_key_exists($key, $appRuntime)) {
                $sources["runtime.$key"] = 'app';
                return $appRuntime[$key];
            }
            $sources["runtime.$key"] = 'default';
            return self::RUNTIME_DEFAULTS[$key];
        };

        /** @var array<string, string|int|bool> $appIni */
        $appIni = $appRuntime['phpIni'] ?? [];
        /** @var array<string, string|int|bool> $envIni */
        $envIni = $env['runtime']['phpIni'] ?? [];

        $runtime = new RuntimeConfig(
            build: self::nullableString($runtimeValue('build')),
            frankenphp: self::nullableString($runtimeValue('frankenphp')),
            binary: self::nullableString($runtimeValue('binary')),
            workers: (int) $runtimeValue('workers'),
            maxThreads: (int) $runtimeValue('maxThreads'),
            threads: (int) $runtimeValue('threads'),
            mode: (string) $runtimeValue('mode'),
            phpIni: [...$appIni, ...$envIni],
            php: self::nullableString($runtimeValue('php')),
            phpBinary: self::nullableString($runtimeValue('phpBinary')),
            deprecatedWorkers: ($env['runtime']['deprecatedWorkers'] ?? false) === true
                || (! array_key_exists('workers', $env['runtime']) && ($appRuntime['deprecatedWorkers'] ?? false) === true),
        );

        /** @var list<string> $exclude */
        $exclude = $raw['exclude'] ?? [];
        /** @var list<string> $include */
        $include = $raw['include'] ?? [];

        /** @var list<string>|null $appDomains */
        $appDomains = $raw['domains'] ?? null;
        $envDomains = $env['domains'] ?? null;
        $sources['domains'] = $envDomains !== null ? 'environment' : ($appDomains !== null ? 'app' : 'default');
        $domains = $envDomains ?? $appDomains ?? [];
        foreach ($domains as $domain) {
            $sources["domain:$domain"] = $envDomains !== null ? 'environment' : 'app';
        }
        foreach ($cloud['domains'] ?? [] as $domain) {
            // A domain in both lists is arco.php's: listed once, where arco.php has it.
            if (! in_array($domain, $domains, true)) {
                $domains[] = $domain;
                $sources["domain:$domain"] = 'cloud';
            }
        }
        if ($sources['domains'] === 'default' && $domains !== []) {
            $sources['domains'] = 'cloud';
        }
        $dns = $setting('dns');
        $tenantDomainTarget = self::nullableString($setting('tenantDomainTarget'));
        $certificate = self::nullableString($setting('certificate'));

        /** @var list<string>|null $appCommands */
        $appCommands = $raw['deployCommands'] ?? null;
        $envCommands = $env['deployCommands'] ?? null;
        $sources['deployCommands'] = $envCommands !== null ? 'environment' : ($appCommands !== null ? 'app' : 'default');
        /** @var list<string>|null $appLayers */
        $appLayers = $raw['layers'] ?? null;
        $envLayers = $env['layers'] ?? null;
        $sources['layers'] = $envLayers !== null ? 'environment' : ($appLayers !== null ? 'app' : 'default');
        /** @var array<string, array<string, mixed>|false> $appQueues */
        $appQueues = $raw['queues'] ?? [];
        $envQueues = self::normalizedQueues($env['queues'] ?? []);
        [$mergedQueues, $adoptedQueues] = self::layerNamed('queue', self::mergeNamed(self::normalizedQueues($appQueues), $envQueues), $envQueues, $cloud['queues'] ?? [], $sources, $conflicts, $notes);
        $queues = self::queues($mergedQueues, $adoptedQueues);
        $sources['queues'] = ($env['queues'] ?? []) !== [] ? 'environment' : ($appQueues !== [] ? 'app' : (($cloud['queues'] ?? []) !== [] ? 'cloud' : 'default'));
        /** @var array<string, array<string, mixed>|false> $appHttp */
        $appHttp = $raw['http'] ?? [];
        /** @var array<string, array<string, mixed>|false> $envHttp */
        $envHttp = $env['http'] ?? [];
        [$mergedHttp] = self::layerNamed('http', self::mergeNamed($appHttp, $envHttp), $envHttp, $cloud['http'] ?? [], $sources, $conflicts, $notes);
        $http = self::http($mergedHttp);
        /** @var array<string, array<string, mixed>|false> $appSchedules */
        $appSchedules = $raw['schedules'] ?? [];
        $envSchedules = $env['schedules'] ?? [];
        [$mergedSchedules] = self::layerNamed('schedule', self::mergeNamed($appSchedules, $envSchedules), $envSchedules, $cloud['schedules'] ?? [], $sources, $conflicts, $notes);
        $schedules = self::schedules($mergedSchedules);
        $sources['schedules'] = ($env['schedules'] ?? []) !== [] ? 'environment' : ($appSchedules !== [] ? 'app' : (($cloud['schedules'] ?? []) !== [] ? 'cloud' : 'default'));
        $process = self::process($raw['process'] ?? null);
        /** @var array<string, array<string, mixed>|false> $appStorage */
        $appStorage = $raw['storage'] ?? [];
        $envStorage = $env['storage'] ?? [];
        [$mergedStorage, $adoptedStorage] = self::layerNamed('storage', self::mergeNamed($appStorage, $envStorage), $envStorage, $cloud['storage'] ?? [], $sources, $conflicts, $notes);
        $storage = self::storage($mergedStorage, $adoptedStorage);
        $sources['storage'] = ($env['storage'] ?? []) !== [] ? 'environment' : ($appStorage !== [] ? 'app' : (($cloud['storage'] ?? []) !== [] ? 'cloud' : 'default'));
        /** @var array<string, array<string, mixed>|false> $appTables */
        $appTables = $raw['tables'] ?? [];
        $envTables = $env['tables'] ?? [];
        [$mergedTables, $adoptedTables] = self::layerNamed('table', self::mergeNamed($appTables, $envTables), $envTables, $cloud['tables'] ?? [], $sources, $conflicts, $notes);
        $tables = self::genericTables($mergedTables, $adoptedTables);
        $cacheTable = self::table('cache', $setting('cache'));
        $failedJobsTable = self::table('failed-jobs', $setting('failedJobsTable'));
        $protected = $setting('protected');
        $consoleTimeout = self::nullableInt($setting('consoleTimeout')) ?? 0;
        $consoleMemory = self::nullableInt($setting('consoleMemory')) ?? 0;
        $console = $setting('console');
        $scheduler = $setting('scheduler');
        $logRetention = $setting('logRetention');
        $permissionsBoundary = $setting('permissionsBoundary');
        $vpc = self::vpc($setting('vpc'));
        $web = self::web($env['settings']['web'] ?? null, $appSettings['web'] ?? null, $cloudSettings['web'] ?? null, $sources, $conflicts);
        $bundleVariables = $setting('bundleVariables') === true;
        $accessLog = $setting('accessLog') === true;
        $releaseDatabaseConnections = $setting('releaseDatabaseConnections') === true;
        // On unless the setting is false or the shell running the CLI says otherwise (ARCO_TELEMETRY_DISABLE=1).
        $telemetry = $setting('telemetry') !== false && getenv('ARCO_TELEMETRY_DISABLE') !== '1';
        // ARCO_TELEMETRY_DISABLE => '1' in variables() too, so info, the package and the notice agree with the function.
        // A reference (arco-ssm:, arco-secret:) is resolved only in the function, whose runtime then decides.
        if ($telemetry && ($variables['ARCO_TELEMETRY_DISABLE'] ?? null) === '1') {
            $telemetry = false;
            $sources['telemetry'] = $sources['variable:ARCO_TELEMETRY_DISABLE'] ?? 'environment';
        }

        if ([...$appPermissions, ...($env['permissions'] ?? [])] === [] && ($cloud['permissions'] ?? []) !== []) {
            // Only when the layer alone has statements: info shows arco.php's as app/environment.
            $sources['permissions'] = 'cloud';
        }

        // The params name the file the layer conflicts with (or waits for): arco.json for a process app, arco.php otherwise.
        $file = isset($raw['process']) ? 'arco.json' : 'arco.php';
        $notes = array_map(
            static fn (array $note): array => $note['key'] === 'config.layer_adopt_waiting' ? ['key' => $note['key'], 'params' => $note['params'] + ['file' => $file]] : $note,
            $notes,
        );
        $errors = array_map(
            static fn (array $error): array => ['key' => $error['key'], 'params' => $error['params'] + ['file' => $file]],
            array_merge(...array_values($conflicts)),
        );
        if ($errors !== []) {
            throw new LayerConflicts($errors);
        }

        $timeout = self::nullableInt($setting('timeout')) ?? 0;
        if ($web->isEvent() && $sources['timeout'] === 'default') {
            $timeout = 28; // API Gateway's integration limit is 30 s; the source stays default
        }

        $config = new AppConfig(
            app: $name,
            environment: $environment,
            region: $region,
            concurrency: self::nullableInt($setting('concurrency')),
            timeout: $timeout,
            maxInstances: self::nullableInt($setting('maxInstances')),
            rateLimit: self::nullableInt($setting('rateLimit')),
            auth: self::nullableString($setting('auth')) ?? '',
            logLevel: self::nullableString($setting('logLevel')) ?? '',
            role: self::nullableString($setting('role')),
            kmsKey: self::nullableString($setting('kmsKey')),
            profile: self::nullableString($setting('profile')),
            account: self::nullableString($setting('account')),
            runtime: $runtime,
            variables: $variables,
            exclude: $exclude,
            include: $include,
            sources: $sources,
            permissions: [...$appPermissions, ...($env['permissions'] ?? []), ...($cloud['permissions'] ?? [])],
            domains: $domains,
            dnsProfile: is_string($dns) && $dns !== '' && $dns !== self::CLOUDFLARE ? $dns : null,
            dnsManual: $dns === false,
            certificate: $certificate,
            deployCommands: $envCommands ?? $appCommands ?? [],
            consoleTimeout: $consoleTimeout,
            consoleMemory: $consoleMemory,
            protected: is_bool($protected) ? $protected : null,
            console: is_bool($console) ? $console : null,
            scheduler: $scheduler === false ? null : self::nullableInt($scheduler),
            logRetention: $logRetention === false ? false : self::nullableInt($logRetention),
            queues: $queues,
            storage: $storage,
            cacheTable: $cacheTable,
            failedJobsTable: $failedJobsTable,
            cacheDriver: self::nullableString($setting('cacheDriver')),
            dnsCloudflare: $dns === self::CLOUDFLARE,
            tables: $tables,
            permissionsBoundary: $permissionsBoundary === false ? null : self::nullableString($permissionsBoundary),
            vpc: $vpc,
            notes: $notes,
            bundleVariables: $bundleVariables,
            accessLog: $accessLog,
            releaseDatabaseConnections: $releaseDatabaseConnections,
            telemetry: $telemetry,
            process: $process,
            schedules: $schedules,
            tenantDomainTarget: $tenantDomainTarget,
            http: $http,
            web: $web,
            declaredEnvironments: is_array($raw['environments'] ?? null) ? array_map('strval', array_keys($raw['environments'])) : [],
            layers: $envLayers ?? $appLayers ?? [],
        );

        return $config;
    }

    /**
     * web() per key: environment over app over config layer over WebConfig's default. A key the layer sets to a
     * value other than arco.php's is a conflict.
     *
     * @param array<string, string> $sources
     * @param array<string, list<array{key: string, params: array<string, string>}>> $conflicts
     */
    private static function web(mixed $env, mixed $app, mixed $cloud, array &$sources, array &$conflicts): WebConfig
    {
        $levels = [['environment', is_array($env) ? $env : []], ['app', is_array($app) ? $app : []], ['cloud', is_array($cloud) ? $cloud : []]];
        $values = [];
        foreach (['mode', 'memory', 'warm', 'requestsPerProcess', 'api'] as $key) {
            $declared = null;
            foreach ($levels as [$level, $settings]) {
                if (! array_key_exists($key, $settings)) {
                    continue;
                }
                if ($level === 'cloud') {
                    if ($declared !== null && ! self::sameValue($declared, $settings[$key])) {
                        $conflicts['setting'][] = self::conflict('setting', "web.$key");
                    }
                } elseif ($declared === null) {
                    $declared = $settings[$key];
                }
                if (! array_key_exists($key, $values)) {
                    $values[$key] = $settings[$key];
                    if ($key === 'mode') {
                        $sources['web'] = $level;
                    }
                }
            }
        }
        $sources['web'] ??= 'default';
        $defaults = new WebConfig();

        return new WebConfig(
            mode: self::nullableString($values['mode'] ?? null) ?? $defaults->mode,
            memory: self::nullableInt($values['memory'] ?? null) ?? $defaults->memory,
            warm: ($values['warm'] ?? null) === false ? false : (self::nullableInt($values['warm'] ?? null) ?? $defaults->warm),
            requestsPerProcess: self::nullableInt($values['requestsPerProcess'] ?? null),
            api: self::nullableString($values['api'] ?? null) ?? $defaults->api,
        );
    }

    /** The vpc() setting as stored by ConfiguresDeployment::vpc(); false or unset: no VPC. */
    private static function vpc(mixed $value): ?VpcConfig
    {
        if (! is_array($value)) {
            return null;
        }
        $strings = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        $endpoints = [];
        foreach (is_array($value['endpoints'] ?? null) ? $value['endpoints'] : [] as $key => $entry) {
            // A value that is not a string is kept as its JSON text: no service or endpoint id looks like it, so the
            // validator reports it (validation.vpc_endpoint_service for a list entry, validation.vpc_endpoint_id for a value).
            $text = is_string($entry) ? $entry : (json_encode($entry) ?: get_debug_type($entry));
            $endpoints[] = is_int($key) ? ['service' => $text, 'id' => null] : ['service' => $key, 'id' => $text];
        }
        return new VpcConfig($strings($value['subnets'] ?? []), $strings($value['securityGroups'] ?? []), $endpoints, ($value['ipv6'] ?? false) === true);
    }

    /**
     * App entries with the environment's merged over them by name: `false` drops one, new names append.
     *
     * @param array<string, array<string, mixed>|false> $app
     * @param array<string, array<string, mixed>|false> $env
     * @return array<string, array<string, mixed>>
     */
    private static function mergeNamed(array $app, array $env): array
    {
        $merged = array_filter($app, 'is_array');
        foreach ($env as $name => $options) {
            $name = (string) $name;
            if ($options === false) {
                unset($merged[$name]);
            } else {
                $merged[$name] = [...($merged[$name] ?? []), ...$options];
            }
        }
        return $merged;
    }

    /**
     * One level's queue options with the deprecated `concurrency` renamed to `maxInstances`, so a value at
     * the environment level overrides the app's whichever spelling each uses. `_deprecated` and `_conflict`
     * mark the entries that used the old name, or both names, at this level.
     *
     * @param array<string, array<string, mixed>|false> $level
     * @return array<string, array<string, mixed>|false>
     */
    private static function normalizedQueues(array $level): array
    {
        foreach ($level as $name => $options) {
            if (! is_array($options) || ! array_key_exists('concurrency', $options)) {
                continue;
            }
            $options['_deprecated'] = true;
            if (array_key_exists('maxInstances', $options)) {
                $options['_conflict'] = true;
            } else {
                $options['maxInstances'] = $options['concurrency'];
            }
            unset($options['concurrency']);
            $level[$name] = $options;
        }
        return $level;
    }

    /**
     * Whether no entry asks to be the default, in which case the first one is.
     *
     * @param array<string, array<string, mixed>> $merged
     */
    private static function firstIsDefault(array $merged): bool
    {
        return array_filter($merged, fn (array $o): bool => ($o['default'] ?? false) === true) === [];
    }

    /**
     * Whether every entry says `default: false` explicitly: then none is the default (storage only; an
     * entry that does not say, or says true, keeps the usual rule).
     *
     * @param array<string, array<string, mixed>> $merged
     */
    private static function allOptOutOfDefault(array $merged): bool
    {
        return $merged !== [] && array_filter($merged, fn (array $o): bool => ($o['default'] ?? null) !== false) === [];
    }

    /**
     * The config layer's named entries of one kind added after arco.php's resolved ones. A name arco.php
     * declares is a conflict, except for an `adopt` entry, which waits (a note) until arco.php lets it go.
     * `adopt` never reaches the options: the names to adopt are returned apart. Also records each name's source.
     *
     * @param 'queue'|'storage'|'table'|'schedule'|'http' $kind
     * @param array<string, array<string, mixed>> $merged arco.php's entries, environment level merged over the app's
     * @param array<string, array<string, mixed>|false> $envLevel arco.php's environment level, for the sources
     * @param array<string, array<string, mixed>> $layerEntries
     * @param array<string, string> $sources
     * @param array<string, list<array{key: string, params: array<string, string>}>> $conflicts
     * @param list<array{key: string, params: array<string, string|int>}> $notes
     * @return array{array<string, array<string, mixed>>, list<string>} the entries, and the names to adopt
     */
    private static function layerNamed(string $kind, array $merged, array $envLevel, array $layerEntries, array &$sources, array &$conflicts, array &$notes): array
    {
        foreach (array_keys($merged) as $name) {
            $sources["$kind:$name"] = is_array($envLevel[$name] ?? null) ? 'environment' : 'app';
        }
        $adopted = [];
        foreach ($layerEntries as $name => $options) {
            $name = (string) $name;
            $adopt = ($options['adopt'] ?? false) === true;
            unset($options['adopt']);
            if (array_key_exists($name, $merged)) {
                if ($adopt) {
                    $notes[] = ['key' => 'config.layer_adopt_waiting', 'params' => ['kind' => $kind, 'name' => $name]];
                } else {
                    $conflicts[$kind][] = self::conflict($kind, $name);
                }
                continue;
            }
            $merged[$name] = $options;
            $sources["$kind:$name"] = 'cloud';
            if ($adopt) {
                $adopted[] = $name;
            }
        }
        return [$merged, $adopted];
    }

    /**
     * The app name and region: arco.php's, else the layer's; a layer value that differs from arco.php's is a
     * conflict. Also records the region's source.
     *
     * @param array<string, mixed> $raw
     * @param array<string, string> $sources
     * @param array<string, list<array{key: string, params: array<string, string>}>> $conflicts
     * @return array{string, ?string}
     */
    private static function layerNameAndRegion(array $raw, ?ConfigLayer $layer, array &$sources, array &$conflicts): array
    {
        $name = self::nullableString($raw['name'] ?? null) ?? '';
        $region = self::nullableString($raw['region'] ?? null);
        if ($layer?->name !== null) {
            if ($name !== '' && $name !== $layer->name) {
                $conflicts['name'][] = self::conflict('name', $layer->name);
            }
            $name = $name !== '' ? $name : $layer->name;
        }
        if ($layer?->region !== null) {
            if ($region !== null && $region !== $layer->region) {
                $conflicts['region'][] = self::conflict('region', $layer->region);
            }
            $region ??= $layer->region;
        }
        // Only the layer set it (also without arco.php: layerOnly() leaves the region to the layer).
        $sources['region'] = $region !== null && ! isset($raw['region']) ? 'cloud' : 'app';

        return [$name, $region];
    }

    /**
     * The variables: the app's, the environment's over them, then the layer's new names; a layer value that
     * differs from what arco.php resolves to is a conflict. Also records each variable's source.
     *
     * @param array<string, string> $app
     * @param array<string, string> $env
     * @param array<string, string> $layer
     * @param array<string, string> $sources
     * @param array<string, list<array{key: string, params: array<string, string>}>> $conflicts
     * @return array<string, string>
     */
    private static function layerVariables(array $app, array $env, array $layer, array &$sources, array &$conflicts): array
    {
        $variables = [...$app, ...$env];
        foreach (array_keys($variables) as $key) {
            $sources["variable:$key"] = array_key_exists($key, $env) ? 'environment' : 'app';
        }
        foreach ($layer as $key => $value) {
            if (! array_key_exists($key, $variables)) {
                $variables[$key] = $value;
                $sources["variable:$key"] = 'cloud';
            } elseif ($variables[$key] !== $value) {
                $conflicts['variable'][] = self::conflict('variable', (string) $key);
            }
        }

        return $variables;
    }

    /** @return array{key: string, params: array<string, string>} */
    private static function conflict(string $kind, string $name): array
    {
        return ['key' => 'config.layer_conflict', 'params' => ['kind' => $kind, 'name' => $name]];
    }

    /** Whether two setting values are JSON-equal: maps compared whatever their key order, lists in order, 1 and 1.0 apart. */
    private static function sameValue(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): string
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map($sorted, $value);
        };
        $json = json_encode($sorted($value), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json === false ? serialize($value) : $json;
    }

    /**
     * The resolved queues, in order. The first queue is the default unless one asks for it.
     *
     * @param array<string, array<string, mixed>> $merged
     * @param list<string> $adopted names of the config layer's entries with `adopt: true`
     * @return list<QueueConfig>
     */
    private static function queues(array $merged, array $adopted): array
    {
        $firstIsDefault = self::firstIsDefault($merged);
        $queues = [];
        foreach ($merged as $name => $o) {
            $existing = isset($o['existing']) && is_scalar($o['existing']) ? (string) $o['existing'] : null;
            $queues[] = new QueueConfig(
                name: (string) $name,
                timeout: self::nullableInt($o['timeout'] ?? null) ?? 60,
                memory: self::nullableInt($o['memory'] ?? null) ?? 1024,
                maxInstances: self::nullableInt($o['maxInstances'] ?? null),
                batchSize: self::nullableInt($o['batchSize'] ?? null) ?? 1,
                tries: self::nullableInt($o['tries'] ?? null) ?? 3,
                dlq: (bool) ($o['dlq'] ?? $existing === null),
                fifo: (bool) ($o['fifo'] ?? false),
                existing: $existing,
                default: $firstIsDefault ? $queues === [] : ($o['default'] ?? false) === true,
                deprecatedConcurrency: isset($o['_deprecated']),
                conflictingConcurrency: isset($o['_conflict']),
                adopt: in_array((string) $name, $adopted, true),
                route: self::nullableString($o['route'] ?? null),
                recursiveLoop: self::nullableString($o['recursiveLoop'] ?? null),
                maintenance: self::nullableString($o['maintenance'] ?? null),
            );
        }
        return $queues;
    }

    /**
     * The resolved schedules, in order.
     *
     * @param array<string, array<string, mixed>> $merged
     * @return list<ScheduleConfig>
     */
    private static function schedules(array $merged): array
    {
        $schedules = [];
        foreach ($merged as $name => $o) {
            $schedules[] = new ScheduleConfig(
                name: (string) $name,
                every: self::nullableString($o['every'] ?? null) ?? '',
                route: self::nullableString($o['route'] ?? null),
                timeout: self::nullableInt($o['timeout'] ?? null) ?? 60,
            );
        }
        return $schedules;
    }

    /**
     * @param array<string, array<string, mixed>> $merged
     * @return list<HttpConfig>
     */
    private static function http(array $merged): array
    {
        $http = [];
        foreach ($merged as $name => $o) {
            $given = is_array($o['routes'] ?? null) ? array_values($o['routes']) : [];
            $routes = array_values(array_filter($given, 'is_string'));
            // A route that is not a string is kept apart, as its type (`(int)`), so the Validator reports it as invalid.
            $invalid = array_map(static fn (mixed $route): string => '(' . get_debug_type($route) . ')', array_values(array_filter($given, static fn (mixed $route): bool => ! is_string($route))));
            $http[] = new HttpConfig(
                name: (string) $name,
                routes: $routes,
                invalidRoutes: $invalid,
                timeout: self::nullableInt($o['timeout'] ?? null) ?? 30,
                memory: self::nullableInt($o['memory'] ?? null) ?? 1024,
                maxInstances: self::nullableInt($o['maxInstances'] ?? null),
                via: is_string($o['via'] ?? null) ? $o['via'] : 'url',
            );
        }
        return $http;
    }

    /** The raw `process` key; null (or anything that is not an object): the PHP runtime. */
    private static function process(mixed $value): ?ProcessRuntime
    {
        if (! is_array($value)) {
            return null;
        }
        $command = is_array($value['command'] ?? null) ? array_values(array_filter($value['command'], 'is_string')) : [];
        return new ProcessRuntime(
            language: self::nullableString($value['language'] ?? null) ?? '',
            main: self::nullableString($value['main'] ?? null),
            command: $command !== [] ? $command : ['bin/app'],
            healthPath: self::nullableString($value['healthPath'] ?? null) ?? '/',
        );
    }

    /**
     * The resolved buckets, in order. The first bucket is the default unless one asks for it or every bucket
     * sets `default: false`, which leaves the app without a default disk.
     *
     * @param array<string, array<string, mixed>> $merged
     * @param list<string> $adopted names of the config layer's entries with `adopt: true`
     * @return list<StorageConfig>
     */
    private static function storage(array $merged, array $adopted): array
    {
        $firstIsDefault = self::firstIsDefault($merged) && ! self::allOptOutOfDefault($merged);
        $storage = [];
        foreach ($merged as $name => $o) {
            $expire = [];
            foreach (is_array($o['expire'] ?? null) ? $o['expire'] : [] as $prefix => $days) {
                $expire[(string) $prefix] = self::nullableInt($days) ?? 0;
            }
            $storage[] = new StorageConfig(
                name: (string) $name,
                public: self::stringList($o['public'] ?? null),
                expire: $expire,
                cors: self::stringList($o['cors'] ?? null),
                existing: isset($o['existing']) && is_scalar($o['existing']) ? (string) $o['existing'] : null,
                default: $firstIsDefault ? $storage === [] : ($o['default'] ?? false) === true,
                adopt: in_array((string) $name, $adopted, true),
                cdn: ($o['cdn'] ?? false) === true ? '/' . $name : (is_string($o['cdn'] ?? null) ? $o['cdn'] : null),
            );
        }
        return $storage;
    }

    /**
     * The resolved table() entries, in order.
     *
     * @param array<string, array<string, mixed>> $merged
     * @param list<string> $adopted names of the config layer's entries with `adopt: true`
     * @return list<GenericTableConfig>
     */
    private static function genericTables(array $merged, array $adopted): array
    {
        $tables = [];
        foreach ($merged as $name => $o) {
            $tables[] = new GenericTableConfig(
                name: (string) $name,
                ttl: self::nullableString($o['ttl'] ?? null),
                existing: self::nullableString($o['existing'] ?? null),
                adopt: in_array((string) $name, $adopted, true),
            );
        }
        return $tables;
    }

    /**
     * The table a `cache` or `failedJobsTable` setting asks for: true, or ['existing' => name]; false or unset is none.
     *
     * @param 'cache'|'failed-jobs' $kind
     */
    private static function table(string $kind, mixed $value): ?TableConfig
    {
        if ($value === true) {
            return new TableConfig($kind);
        }
        if (is_array($value) && isset($value['existing']) && is_scalar($value['existing'])) {
            return new TableConfig($kind, (string) $value['existing']);
        }
        return null;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value)) : [];
    }

    /**
     * The app-level runtime values an environment inherits. The build selectors resolve per level, as
     * groups: an environment build() drops the app's php()/frankenphp(); an environment php() or
     * frankenphp() drops the app's build(); an environment binary() drops all three (binary() ignores
     * them). Within one level a mix stays, so validation rejects it.
     *
     * @param array<string, mixed> $app
     * @param array<string, mixed> $env
     * @return array<string, mixed>
     */
    private static function inheritedRuntime(array $app, array $env): array
    {
        $set = static fn (string $key): bool => ($env[$key] ?? null) !== null;
        if ($set('build') || $set('binary')) {
            unset($app['php'], $app['frankenphp']);
        }
        if ($set('php') || $set('frankenphp') || $set('binary')) {
            unset($app['build']);
        }
        return $app;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_scalar($value) ? (int) $value : null;
    }
}
