<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

final readonly class AppConfig
{
    /**
     * @param array<string, string> $variables
     * @param list<string> $exclude
     * @param list<string> $include
     * @param array<string, string> $sources
     * @param list<array<string, mixed>> $permissions
     * @param list<string> $domains
     * @param list<string> $deployCommands
     * @param list<QueueConfig> $queues
     * @param list<HttpConfig> $http
     * @param list<ScheduleConfig> $schedules
     * @param list<StorageConfig> $storage
     * @param list<GenericTableConfig> $tables
     * @param list<array{key: string, params: array<string, string|int>}> $notes
     */
    public function __construct(
        public string $app,
        public string $environment,
        public ?string $region,
        /** null: AWS's default (64) with its dynamic per-instance limit */
        public ?int $concurrency,
        public int $timeout,
        public ?int $maxInstances,
        public ?int $rateLimit,
        public string $auth,
        public string $logLevel,
        public ?string $role,
        public ?string $kmsKey,
        public ?string $profile,
        public ?string $account,
        public RuntimeConfig $runtime,
        public array $variables,
        public array $exclude,
        public array $include,
        public array $sources,
        public array $permissions = [],
        public array $domains = [],
        public ?string $dnsProfile = null,
        public bool $dnsManual = false,
        public ?string $certificate = null,
        public array $deployCommands = [],
        public int $consoleTimeout = 900,
        public int $consoleMemory = 2048,
        /** null: protected when the environment is named production */
        public ?bool $protected = null,
        /** null: never set (the console function is off unless a scheduler needs it) */
        public ?bool $console = null,
        /** minutes between `schedule:run` invocations; null: no scheduler */
        public ?int $scheduler = null,
        /** days to keep logs; false: never expire; null: Arco does not manage retention */
        public int|false|null $logRetention = null,
        /** declaration order, app level first */
        public array $queues = [],
        /** declaration order, app level first */
        public array $storage = [],
        /** null: no cache table */
        public ?TableConfig $cacheTable = null,
        /** null: no failed-jobs table */
        public ?TableConfig $failedJobsTable = null,
        /** cache(driver:) when it is not 'dynamodb' (the validator refuses it); null: dynamodb */
        public ?string $cacheDriver = null,
        /** dns('cloudflare'): the custom domains' zones are on Cloudflare ($dnsProfile is then null) */
        public bool $dnsCloudflare = false,
        /** table() entries, declaration order, app level first */
        public array $tables = [],
        /**
         * IAM policy ARN for the execution role's permissions boundary, after the deploy-host override
         * (--permissions-boundary, then ARCO_PERMISSIONS_BOUNDARY, then arco.php); null: none
         */
        public ?string $permissionsBoundary = null,
        /** null: no VPC */
        public ?VpcConfig $vpc = null,
        /** warning-channel messages from resolving the config (config.layer_adopt_waiting) */
        public array $notes = [],
        /** false: the config comes from a config layer alone, there is no arco.php */
        public bool $hasArcoPhp = true,
        /** true: the variables live in one S3 object (VariableBundle), the functions keep ARCO_* and a pointer */
        public bool $bundleVariables = false,
        /** true: the web runtime writes one `{"arco":"request",...}` line per HTTP request */
        public bool $accessLog = false,
        /** true: the functions close their database connections after every request and queue invocation (ARCO_RELEASE_DB_CONNECTIONS) */
        public bool $releaseDatabaseConnections = false,
        /** false: the runtime sends no anonymous invocation counts (telemetry(false) or ARCO_TELEMETRY_DISABLE=1 at deploy) */
        public bool $telemetry = true,
        /** null: the PHP runtime */
        public ?ProcessRuntime $process = null,
        /** process apps: declaration order, app level first */
        public array $schedules = [],
        /** null: no tenant domain routing hostname */
        public ?string $tenantDomainTarget = null,
        /** declaration order, app level first */
        public array $http = [],
        /** the web() setting */
        public WebConfig $web = new WebConfig(),
        /**
         * the environment names arco.php declares (the config layer's own environment is not one)
         *
         * @var list<string>
         */
        public array $declaredEnvironments = [],
        /**
         * layers(): Lambda layer version ARNs for the classic functions, in order
         *
         * @var list<string>
         */
        public array $layers = [],
    ) {
    }

    /** The same configuration with the account the credentials resolved to (arco.php did not lock one). */
    public function withAccount(string $account): self
    {
        return $this->copy($account, $this->permissionsBoundary, $this->sources);
    }

    /** The same configuration in another region (`arco resources --region`). */
    public function withRegion(string $region): self
    {
        return $this->copy($this->account, $this->permissionsBoundary, $this->sources, region: $region);
    }

    /** The same configuration, marked as resolved from a config layer alone (there is no arco.php). */
    public function withoutArcoPhp(): self
    {
        return $this->copy($this->account, $this->permissionsBoundary, $this->sources, false);
    }

    /**
     * The same configuration with the permissions boundary a deploy-host override gives, and where it
     * came from (shown by `arco info`). See PermissionsBoundary::apply().
     */
    public function withPermissionsBoundary(?string $policyArn, string $source): self
    {
        return $this->copy($this->account, $policyArn, ['permissionsBoundary' => $source] + $this->sources);
    }

    /** @param array<string, string> $sources */
    private function copy(?string $account, ?string $permissionsBoundary, array $sources, ?bool $hasArcoPhp = null, ?string $region = null): self
    {
        return new self(
            app: $this->app,
            environment: $this->environment,
            region: $region ?? $this->region,
            concurrency: $this->concurrency,
            timeout: $this->timeout,
            maxInstances: $this->maxInstances,
            rateLimit: $this->rateLimit,
            auth: $this->auth,
            logLevel: $this->logLevel,
            role: $this->role,
            kmsKey: $this->kmsKey,
            profile: $this->profile,
            account: $account,
            runtime: $this->runtime,
            variables: $this->variables,
            exclude: $this->exclude,
            include: $this->include,
            sources: $sources,
            permissions: $this->permissions,
            domains: $this->domains,
            dnsProfile: $this->dnsProfile,
            dnsManual: $this->dnsManual,
            certificate: $this->certificate,
            deployCommands: $this->deployCommands,
            consoleTimeout: $this->consoleTimeout,
            consoleMemory: $this->consoleMemory,
            protected: $this->protected,
            console: $this->console,
            scheduler: $this->scheduler,
            logRetention: $this->logRetention,
            queues: $this->queues,
            storage: $this->storage,
            cacheTable: $this->cacheTable,
            failedJobsTable: $this->failedJobsTable,
            cacheDriver: $this->cacheDriver,
            dnsCloudflare: $this->dnsCloudflare,
            tables: $this->tables,
            permissionsBoundary: $permissionsBoundary,
            vpc: $this->vpc,
            notes: $this->notes,
            hasArcoPhp: $hasArcoPhp ?? $this->hasArcoPhp,
            bundleVariables: $this->bundleVariables,
            accessLog: $this->accessLog,
            releaseDatabaseConnections: $this->releaseDatabaseConnections,
            telemetry: $this->telemetry,
            process: $this->process,
            schedules: $this->schedules,
            tenantDomainTarget: $this->tenantDomainTarget,
            http: $this->http,
            web: $this->web,
            declaredEnvironments: $this->declaredEnvironments,
            layers: $this->layers,
        );
    }

    public function functionName(): string
    {
        return $this->app . '-' . $this->environment;
    }

    /** The web function of event mode: <app>-<environment>-web. */
    public function webFunctionName(): string
    {
        return $this->functionName() . '-web';
    }

    public function consoleFunctionName(): string
    {
        return $this->functionName() . '-console';
    }

    /** The tenantDomains() mediator: the Lambda function the app invokes to manage customer domains. */
    public function tenantMediatorFunctionName(): string
    {
        return $this->functionName() . '-tenants';
    }

    /**
     * The HTTP functions served only through the domain's CloudFront distribution.
     *
     * @return list<HttpConfig>
     */
    public function httpViaDomain(): array
    {
        return array_values(array_filter($this->http, static fn (HttpConfig $http): bool => $http->viaDomain()));
    }

    /** The function of an HTTP entry: <app>-<environment>-http-<name>. */
    public function httpFunctionName(string $name): string
    {
        return $this->httpFunctionPrefix() . $name;
    }

    /** What every HTTP function's name starts with: <app>-<environment>-http-. */
    public function httpFunctionPrefix(): string
    {
        return $this->functionName() . '-http-';
    }

    public function workerFunctionName(string $queue): string
    {
        return self::queueWorkerName($this->app, $this->environment, $queue);
    }

    /** The name of a queue's worker function: <app>-<environment>-queue-<queue>. */
    public static function queueWorkerName(string $app, string $environment, string $queue): string
    {
        return $app . '-' . $environment . '-queue-' . $queue;
    }

    public function defaultQueue(): ?QueueConfig
    {
        foreach ($this->queues as $queue) {
            if ($queue->default) {
                return $queue;
            }
        }
        return null;
    }

    /**
     * The storages served through the domain's CloudFront.
     *
     * @return list<StorageConfig>
     */
    public function cdnStorage(): array
    {
        return array_values(array_filter($this->storage, static fn (StorageConfig $storage): bool => $storage->cdn !== null));
    }

    public function defaultStorage(): ?StorageConfig
    {
        foreach ($this->storage as $storage) {
            if ($storage->default) {
                return $storage;
            }
        }
        return null;
    }

    /** Whether the app runs a process (Go, ...) instead of PHP. */
    public function isProcess(): bool
    {
        return $this->process !== null;
    }

    /** Whether the console function is deployed: asked for, or needed by the scheduler (a process app: by its schedules). */
    public function consoleEnabled(): bool
    {
        if ($this->isProcess()) {
            return $this->schedules !== [];
        }
        return $this->console === true || $this->scheduler !== null;
    }

    /** Whether `arco tinker` asks for confirmation first. */
    public function isProtected(): bool
    {
        return $this->protected ?? $this->environment === 'production';
    }
}
