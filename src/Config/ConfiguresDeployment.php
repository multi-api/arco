<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

trait ConfiguresDeployment
{
    /** @var array<string, string|int|bool|array<string, string|int|bool|array<int|string, string>>> */
    private array $settings = [];
    /** @var array<string, string> */
    private array $variables = [];
    private ?Runtime $runtime = null;
    /** @var list<array<string, mixed>> */
    private array $permissions = [];
    /** @var list<string>|null */
    private ?array $domains = null;
    /** @var list<string>|null */
    private ?array $deployCommands = null;
    /** @var list<string>|null */
    private ?array $layers = null;
    /** @var array<string, array<string, mixed>|false> */
    private array $queues = [];
    /** @var array<string, array<string, mixed>|false> */
    private array $http = [];
    /** @var array<string, array<string, mixed>|false> */
    private array $storage = [];
    /** @var array<string, array<string, mixed>|false> */
    private array $tables = [];

    public function concurrency(int $requests): static { $this->settings['concurrency'] = $requests; return $this; }
    public function timeout(int $seconds): static { $this->settings['timeout'] = $seconds; return $this; }
    /** Upper bound on running instances (Lambda execution environments) of the function. */
    public function maxInstances(int $count): static { $this->settings['maxInstances'] = $count; return $this; }
    public function rateLimit(int $requestsPerSecond): static { $this->settings['rateLimit'] = $requestsPerSecond; return $this; }
    /** @param 'public'|'iam' $auth */
    public function auth(string $auth): static { $this->settings['auth'] = $auth; return $this; }
    public function logLevel(string $level): static { $this->settings['logLevel'] = $level; return $this; }
    public function role(string $roleArn): static { $this->settings['role'] = $roleArn; return $this; }
    public function kmsKey(string $kmsKeyArn): static { $this->settings['kmsKey'] = $kmsKeyArn; return $this; }
    public function profile(string $awsProfile): static { $this->settings['profile'] = $awsProfile; return $this; }

    /**
     * An IAM policy ARN set as the permissions boundary of the execution role Arco creates; false at the
     * environment level clears the app's. ARCO_PERMISSIONS_BOUNDARY on the deploy host, or
     * `--permissions-boundary`, overrides it. Not with role(): Arco then creates no role to bound.
     */
    public function permissionsBoundary(string|false $policyArn): static { $this->settings['permissionsBoundary'] = $policyArn; return $this; }

    /**
     * Runs the functions inside a VPC: 1-16 subnets (`subnet-...`) and 1-5 security groups (`sg-...`), attached
     * through one Lambda network connector Arco manages. An environment's call replaces the app's as a whole;
     * false at the environment level clears the app's.
     *
     * `endpoints` lists the gateway endpoints for the subnets' route tables: 's3' and/or 'dynamodb' for Arco to
     * find or create the endpoint, or 's3' => 'vpce-...' to use an existing one.
     *
     * `ipv6: true` lets the functions use IPv6 for outbound traffic (Lambda's Ipv6AllowedForDualStack, and a
     * dual-stack network connector for the Web Function): every subnet must have an IPv6 CIDR block.
     *
     * @param list<string>|false $subnets
     * @param list<string> $securityGroups
     * @param array<int|string, string> $endpoints
     */
    public function vpc(array|false $subnets, array $securityGroups = [], array $endpoints = [], bool $ipv6 = false): static
    {
        $this->settings['vpc'] = $subnets === false ? false : [
            'subnets' => $subnets,
            'securityGroups' => $securityGroups,
            ...($endpoints === [] ? [] : ['endpoints' => $endpoints]),
            ...($ipv6 ? ['ipv6' => true] : []),
        ];
        return $this;
    }

    /**
     * Custom domains served through CloudFront. Calls add to the list; an environment's list
     * replaces the app's list as a whole.
     *
     * @param list<string>|string $domains
     */
    public function domain(array|string $domains): static
    {
        $this->domains = [...($this->domains ?? []), ...(is_string($domains) ? [$domains] : $domains)];
        return $this;
    }

    /** A shared routing hostname for customer subdomains. */
    public function tenantDomains(string $target): static { $this->settings['tenantDomainTarget'] = $target; return $this; }

    /**
     * Where the DNS records go: the name of an AWS profile whose Route 53 holds the zones, 'cloudflare' when
     * the zones are on Cloudflare (token in CLOUDFLARE_API_TOKEN or --cloudflare-token; a profile named
     * "cloudflare" cannot be used here), or false when DNS is elsewhere (Arco prints the records to create).
     * Default: Route 53 in the deploy account.
     */
    public function dns(string|false $dns): static { $this->settings['dns'] = $dns; return $this; }

    /** An ACM certificate in us-east-1 to use instead of looking one up or requesting one. */
    public function certificate(string $certificateArn): static { $this->settings['certificate'] = $certificateArn; return $this; }

    /**
     * Commands run on the console function during every deploy, after the new code is uploaded and
     * before traffic moves to it (e.g. 'migrate --force'). An environment's list replaces the app's.
     *
     * @param list<string> $commands
     */
    public function deployCommands(array $commands): static
    {
        $this->deployCommands = $commands;
        return $this;
    }

    /**
     * Lambda layers (layer version ARNs, `arn:aws:lambda:<region>:<account>:layer:<name>:<version>`) for the classic
     * functions: the console, the queue workers, the http() functions and the event mode web function, in this order
     * on each. Not the web function in the default mode: Web Functions take no layers. A call replaces the list; an
     * environment's list replaces the app's, [] clears it. At most 5, in the app's region, built for arm64 or for any
     * architecture.
     *
     * @param list<string> $arns
     */
    public function layers(array $arns): static
    {
        $this->layers = $arns;
        return $this;
    }

    /**
     * The console function (arco command, deploy commands, tinker, the scheduler). Off unless set;
     * scheduler() turns it on. Calling console() with any option also turns it on.
     *
     * @param int|null $timeout seconds a command may run, 3 to 900 (default 900)
     * @param int|null $memory MB of memory, 128 to 10240 (default 2048)
     */
    public function console(bool $enabled = true, ?int $timeout = null, ?int $memory = null): static
    {
        $this->settings['console'] = $enabled;
        if ($timeout !== null) {
            $this->settings['consoleTimeout'] = $timeout;
        }
        if ($memory !== null) {
            $this->settings['consoleMemory'] = $memory;
        }
        return $this;
    }

    /**
     * How the web function serves HTTP: 'function' (the default) or 'event' (an API Gateway HTTP API in front of an
     * event-driven function). The other options apply to event mode; a key not given keeps the lower level's value.
     *
     * @param string $mode 'function' or 'event'
     * @param int|null $memory MB of memory, 128 to 10240 (default 1024)
     * @param int|false|null $warm minutes between warming invocations, 1 to 60 (default 5); false: no warming
     * @param int|null $requestsPerProcess requests a PHP process serves before it restarts
     * @param string|null $api the API Gateway API in front of the function in event mode: 'http' (default, an HTTP
     *                         API) or 'rest' (a REST API, for regions without HTTP APIs such as sa-west-1)
     */
    public function web(string $mode, ?int $memory = null, int|false|null $warm = null, ?int $requestsPerProcess = null, ?string $api = null): static
    {
        $this->settings['web'] = array_filter(
            ['mode' => $mode, 'memory' => $memory, 'warm' => $warm, 'requestsPerProcess' => $requestsPerProcess, 'api' => $api],
            static fn (mixed $v): bool => $v !== null,
        );
        return $this;
    }

    /**
     * Run `schedule:run` every N minutes (1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30 or 60) from an
     * EventBridge schedule; false turns it off. Needs the console function.
     */
    public function scheduler(int|false $every = 1): static { $this->settings['scheduler'] = $every; return $this; }

    /** Days the function's CloudWatch logs are kept (a value CloudWatch accepts); false keeps them forever. */
    public function logRetention(int|false $days): static { $this->settings['logRetention'] = $days; return $this; }

    /** Ask for confirmation before `arco tinker` (on by default for an environment named production). */
    public function protected(bool $protected = true): static { $this->settings['protected'] = $protected; return $this; }

    /**
     * Store the app's variables in one S3 object (the code bucket) instead of the Lambda environment, which AWS caps
     * at 4 KB per function: the functions keep ARCO_* and a pointer, and the runtime loads the rest at cold start,
     * before it resolves arco-ssm: and arco-secret: references. false (the default) keeps every variable in Lambda.
     */
    public function bundleVariables(bool $enabled = true): static { $this->settings['bundleVariables'] = $enabled; return $this; }

    /**
     * One JSON line per HTTP request in the web function's CloudWatch logs (`{"arco":"request","status":200,
     * "method":"GET","path":"/","ms":12,"requestId":"..."}`), written by the runtime for every request, also
     * those that never reach the app. Off by default: each line is ingested and scanned like any other log line.
     */
    public function accessLog(bool $enabled = true): static { $this->settings['accessLog'] = $enabled; return $this; }

    /**
     * Close the database connections after every web request and every queue invocation instead of keeping them for
     * the next one. A warm function holds its connection open: a database that pauses when idle (Aurora Serverless v2
     * with a minimum of 0 ACU) then stays awake for as long as the function stays warm. Off by default: each request
     * that uses the database opens a new connection.
     */
    public function releaseDatabaseConnections(bool $enabled = true): static { $this->settings['releaseDatabaseConnections'] = $enabled; return $this; }
    /** Anonymous invocation counts sent by the runtime; on by default (see docs/telemetry.md) */
    public function telemetry(bool $enabled = true): static { $this->settings['telemetry'] = $enabled; return $this; }

    /**
     * An SQS queue with a worker function that consumes it. Options not given keep their defaults
     * (timeout 60, memory 1024, batchSize 1, tries 3, dlq on); repeated calls for a name accumulate.
     * An environment's entry merges over the app's; `queue('name', false)` drops the queue there.
     *
     * @param int|null $maxInstances most concurrent worker invocations (the event source mapping's MaximumConcurrency, at least 2)
     * @param string|null $existing name, URL or ARN of a queue Arco does not manage
     * @param int|null $concurrency deprecated: the old name of $maxInstances; removed in 1.0
     * @param string|null $recursiveLoop the worker's Lambda recursive loop detection: 'allow' lets jobs that re-queue
     *                                   themselves (release(), re-dispatch) run past AWS's ~16-hop cut-off; 'terminate'
     *                                   puts back the AWS default; unset leaves the function's setting as it is
     * @param string|null $maintenance 'run' keeps the worker consuming while the app is down for maintenance
     *                                 (php artisan down); 'wait' or unset: it waits until the app is back up
     */
    public function queue(
        string $name,
        false|null $remove = null,
        ?int $timeout = null,
        ?int $memory = null,
        ?int $maxInstances = null,
        ?int $batchSize = null,
        ?int $tries = null,
        ?bool $dlq = null,
        ?bool $fifo = null,
        ?string $existing = null,
        ?bool $default = null,
        ?int $concurrency = null,
        ?string $recursiveLoop = null,
        ?string $maintenance = null,
    ): static {
        if ($remove === false) {
            $this->queues[$name] = false;
            return $this;
        }
        $options = array_filter(
            ['timeout' => $timeout, 'memory' => $memory, 'maxInstances' => $maxInstances, 'concurrency' => $concurrency, 'batchSize' => $batchSize,
                'tries' => $tries, 'dlq' => $dlq, 'fifo' => $fifo, 'existing' => $existing, 'default' => $default,
                'recursiveLoop' => $recursiveLoop, 'maintenance' => $maintenance],
            fn (mixed $value): bool => $value !== null,
        );
        $current = $this->queues[$name] ?? [];
        $this->queues[$name] = [...(is_array($current) ? $current : []), ...$options];
        return $this;
    }

    /**
     * An HTTP function: a plain Lambda (no queue, no scheduler) with a public Function URL that serves only the
     * listed routes, so a few endpoints can scale apart from the web function. Each route is an exact absolute
     * path or a prefix ending in `/*`. Options not given keep their defaults (timeout 30, memory 1024); repeated
     * calls for a name accumulate. An environment's entry merges over the app's; `http('name', false)` drops it.
     *
     * @param list<string>|null $routes exact paths (`/api/usage`) or prefixes (`/hooks/*`, below the prefix only)
     * @param int|null $maxInstances reserved concurrency of the function (at least 1); unset: none
     * @param string|null $via `url` (default): the public Function URL; `domain`: reached only through the environment's domain() (CloudFront), the URL itself is private
     */
    public function http(
        string $name,
        false|null $remove = null,
        ?array $routes = null,
        ?int $timeout = null,
        ?int $memory = null,
        ?int $maxInstances = null,
        ?string $via = null,
    ): static {
        if ($remove === false) {
            $this->http[$name] = false;
            return $this;
        }
        $options = array_filter(
            ['routes' => $routes, 'timeout' => $timeout, 'memory' => $memory, 'maxInstances' => $maxInstances, 'via' => $via],
            fn (mixed $value): bool => $value !== null,
        );
        $current = $this->http[$name] ?? [];
        $this->http[$name] = [...(is_array($current) ? $current : []), ...$options];
        return $this;
    }

    /**
     * An S3 bucket, named <app>-<env>-<name>-<account>. Options not given keep their defaults (private,
     * no expiry, no CORS); repeated calls for a name accumulate. An environment's entry merges over the
     * app's; `storage('name', false)` drops the bucket there.
     *
     * @param list<string>|null $public key prefixes anyone can read, each ending in "/"
     * @param array<string, int>|null $expire key prefix (ending in "/") => days before its objects are deleted
     * @param list<string>|null $cors origins allowed from a browser ("https://example.com" or "*")
     * @param string|null $existing name of a bucket Arco does not manage
     * @param string|bool|null $cdn serve the bucket through the domain's CloudFront at a path: true is "/<name>", a string is the path ("/downloads"), false turns it off
     */
    public function storage(
        string $name,
        false|null $remove = null,
        ?array $public = null,
        ?array $expire = null,
        ?array $cors = null,
        ?string $existing = null,
        ?bool $default = null,
        string|bool|null $cdn = null,
    ): static {
        if ($remove === false) {
            $this->storage[$name] = false;
            return $this;
        }
        $options = array_filter(
            ['public' => $public, 'expire' => $expire, 'cors' => $cors, 'existing' => $existing, 'default' => $default, 'cdn' => $cdn],
            fn (mixed $value): bool => $value !== null,
        );
        $current = $this->storage[$name] ?? [];
        $this->storage[$name] = [...(is_array($current) ? $current : []), ...$options];
        return $this;
    }

    /**
     * A single-table DynamoDB table, named <app>-<env>-<name>: string keys PK (partition) and SK (sort),
     * on demand, TTL on the `ttl` attribute when given. The app finds it in ARCO_TABLES (name => table).
     * Repeated calls for a name accumulate; an environment's entry merges over the app's;
     * `table('name', false)` drops the table there. `cache` and `failed-jobs` are Arco's own tables.
     *
     * @param string|null $ttl attribute holding each item's expiry in epoch seconds
     * @param string|null $existing name or ARN of a table Arco does not manage (used as given)
     */
    public function table(
        string $name,
        false|null $remove = null,
        ?string $ttl = null,
        ?string $existing = null,
    ): static {
        if ($remove === false) {
            $this->tables[$name] = false;
            return $this;
        }
        $options = array_filter(['existing' => $existing, 'ttl' => $ttl], fn (mixed $value): bool => $value !== null);
        $current = $this->tables[$name] ?? [];
        $this->tables[$name] = [...(is_array($current) ? $current : []), ...$options];
        return $this;
    }

    /**
     * A DynamoDB table for Laravel's cache (<app>-<env>-cache); `existing` names a table Arco does not
     * manage; false turns it off.
     *
     * @param string $driver where the cache lives; only 'dynamodb' exists today (the parameter keeps room for others)
     */
    public function cache(bool $enabled = true, ?string $existing = null, string $driver = 'dynamodb'): static
    {
        $this->settings['cache'] = self::tableSetting($enabled, $existing);
        if ($driver !== 'dynamodb') {
            $this->settings['cacheDriver'] = $driver;
        }
        return $this;
    }

    /**
     * A DynamoDB table for Laravel's failed jobs (<app>-<env>-failed-jobs); `existing` names a table
     * Arco does not manage; false turns it off.
     */
    public function failedJobsTable(bool $enabled = true, ?string $existing = null): static
    {
        $this->settings['failedJobsTable'] = self::tableSetting($enabled, $existing);
        return $this;
    }

    /** @return bool|array{existing: string} */
    private static function tableSetting(bool $enabled, ?string $existing): bool|array
    {
        if ($existing !== null && $enabled) {
            return ['existing' => $existing];
        }
        return $enabled;
    }

    /** @param array<string, string> $variables */
    public function variables(array $variables): static
    {
        $this->variables = [...$this->variables, ...$variables];
        return $this;
    }

    /**
     * Extra IAM statements for the execution role Arco manages, e.g. access to an existing
     * bucket or table. App and environment statements are combined.
     *
     * @param list<array<string, mixed>> $statements
     */
    public function permissions(array $statements): static
    {
        $this->permissions = [...$this->permissions, ...$statements];
        return $this;
    }

    /** @param callable(Runtime): mixed $configure */
    public function runtime(callable $configure): static
    {
        $this->runtime ??= new Runtime();
        $configure($this->runtime);
        return $this;
    }

    /**
     * `tables` only when table() was called, so configurations without it keep their shape.
     *
     * @return array{settings: array<string, string|int|bool|array<string, string|int|bool|array<int|string, string>>>, variables: array<string, string>, runtime: array<string, mixed>, permissions: list<array<string, mixed>>, domains: list<string>|null, deployCommands: list<string>|null, queues: array<string, array<string, mixed>|false>, storage: array<string, array<string, mixed>|false>, tables?: array<string, array<string, mixed>|false>, http?: array<string, array<string, mixed>|false>, layers?: list<string>}
     */
    protected function deploymentArray(): array
    {
        return [
            'settings' => $this->settings,
            'variables' => $this->variables,
            'runtime' => $this->runtime?->toArray() ?? [],
            'permissions' => $this->permissions,
            'domains' => $this->domains,
            'deployCommands' => $this->deployCommands,
            'queues' => $this->queues,
            'storage' => $this->storage,
            ...($this->tables === [] ? [] : ['tables' => $this->tables]),
            ...($this->http === [] ? [] : ['http' => $this->http]),
            ...($this->layers === null ? [] : ['layers' => $this->layers]),
        ];
    }
}
