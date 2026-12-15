<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Multiapi\Arco\Arco;
use Multiapi\Arco\Aws\Endpoint;
use Multiapi\Arco\Aws\AwsClients;
use Aws\Exception\AwsException;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Config\Partition;
use Multiapi\Arco\Config\QueueConfig;
use Multiapi\Arco\Config\GenericTableConfig;
use Multiapi\Arco\Config\StorageConfig;
use Multiapi\Arco\Config\TableConfig;
use Multiapi\Arco\Config\WebConfig;
use Multiapi\Arco\Deploy\Domains\Certificates;
use Multiapi\Arco\Deploy\Domains\CloudFrontAccess;
use Multiapi\Arco\Deploy\Domains\CustomDomains;
use Multiapi\Arco\Deploy\Domains\DnsProvider;
use Multiapi\Arco\Deploy\Domains\DomainStack;
use Multiapi\Arco\Deploy\Domains\StackOrigin;
use Multiapi\Arco\Deploy\Domains\StackRoute;
use Multiapi\Arco\Deploy\Domains\Stacks;
use Multiapi\Arco\Deploy\Domains\TenantDomains;
use Multiapi\Arco\Deploy\Domains\TenantDomainStack;
use Multiapi\Arco\Logs\LogGroups;
use Multiapi\Arco\Package\ConsoleArtifacts;
use Multiapi\Arco\Package\Package;
use Multiapi\Arco\Secrets\SecretReference;
use Multiapi\Arco\Secrets\SecretResolver;
use UnexpectedValueException;

final class AwsDeployer implements Deployer
{
    private const KEEP_PACKAGES = 20;
    /** Console versions kept besides the live one: the newest, so recent rollbacks keep a matching console. */
    private const KEEP_CONSOLE_VERSIONS = 4;
    /** How long a remove waits for the interfaces named after the console or a worker, and between two checks. */
    private const REMOVE_INTERFACES_TIMEOUT = 1800;
    private const REMOVE_INTERFACES_POLL = 15;
    /**
     * How long after leaving the VPC a deploy still looks for the console's and workers' network interfaces before it
     * drops the ENI statements: Lambda deletes them within about 20 minutes, with the role's permissions.
     */
    private const VPC_LEFT_WINDOW_SECONDS = 86_400;
    /** Event web mode behind domain(): the origin ids of the HTTP API (the default behavior) and of the assets bucket. */
    private const EVENT_WEB_ORIGIN = 'arco-web';
    private const ASSETS_ORIGIN = 'arco-assets';

    /**
     * @param AwsClients|null $dns clients for the account holding the DNS zones (dns() profile or
     *                             --dns-profile); null for the deploy account
     * @param bool $forceDns replace existing DNS records that point elsewhere (--force-dns)
     * @param bool $force change name-addressed resources another app or environment owns, or that carry
     *                    no Arco tags (deploy --force); never used by remove
     * @param DnsProvider|null $dnsProvider the DNS provider when it is not Route 53 (dns('cloudflare'))
     * @param (Closure(EndpointPlan): EndpointPlan)|null $endpointDecider answers a gateway endpoint plan only the user can
     *        decide (EndpointPlan::DECIDE): withAssociate() or withSkip(), or throws deploy.endpoint_cancelled; null
     *        (no terminal, --yes, --json) fails the deploy with deploy.endpoint_routes_missing instead
     */
    public function __construct(
        private readonly AwsClients $aws,
        private readonly Sleeper $sleeper = new Sleeper(),
        private readonly ?AwsClients $dns = null,
        private readonly bool $forceDns = false,
        private readonly bool $force = false,
        private readonly ?DnsProvider $dnsProvider = null,
        /** HTTP client for the check through CloudFront after the endpoint is locked and for the public DNS queries of a manual tenantDomains() target; null for a default one */
        private readonly ?ClientInterface $http = null,
        private readonly ?Closure $endpointDecider = null,
        /** the directory with tenant-domains.js and lib/tenants/ the tenant mediator ships; null for the package's runtime/ */
        private readonly ?string $tenantRuntimeDir = null,
    ) {
    }

    /** @var array<string, true> names whose ownership this deployer already checked (checkOwnership()) */
    private array $verified = [];

    /** @var array<string, true> event mode: web functions whose HTTP API this deployer created (release()), deleted by rollback() without a previous version */
    private array $createdApis = [];

    /**
     * @var array<string, array{bucket: string, keys: list<string>}> event mode with domain(): per web function, the assets
     *      bucket and the public/ files this deploy uploaded (uploadAssets()), which attachDomains() routes and prune() keeps
     */
    private array $assets = [];

    /**
     * @var array<string, true> event mode: Web Functions <app>-<env> of function mode that checkOwnership() found and switchWeb() has
     *      not deleted yet. prune() keeps the connector they pin while they exist: edges may still reach them.
     */
    private array $switchPending = [];

    /**
     * @var array<string, array{url: string, auth: string}>|null per HTTP function name of the config (not yet
     *      changed by this deploy), the live Function URL and its auth type; read by syncHttp() before it changes
     *      anything, and only for an environment with domain(); a function whose URL could not be read is absent
     *      (unknown, never routed); null until read. Cleared when a deploy ends (attachDomains()) or starts (syncHttp()).
     */
    private ?array $httpBefore = null;

    /** @var list<string> http() names that went from via: 'domain' back to 'url' and passed their check: their CloudFront statements go once the stack stopped routing to them */
    private array $httpUnlink = [];

    /** @var list<string> HTTP functions of entries that left arco.php, deleted after the domain stack (it may route to them) */
    private array $httpStale = [];

    /** @var array<string, ?string> per web function, the connector version its live revision pins (read by checkOwnership()) */
    private array $liveConnectors = [];

    /** @var array<string, list<EndpointPlan>> per web function, the decided gateway endpoint plans of vpc() (made by checkOwnership()) */
    private array $endpointPlans = [];

    /**
     * @var array<string, array{arn: ?string, ids: list<string>}> per web function, its ARN (null while it does not exist or
     *      its tags were unreadable: no record is written) and the Arco gateway endpoints its record tag lists (read by checkOwnership())
     */
    private array $endpointRecords = [];

    public function checkOwnership(AppConfig $config, Closure $onStep): void
    {
        $guard = new OwnershipGuard($this->aws);
        $names = [];
        $resources = [];
        /** @var list<NamedResource|null> $classic the console and the workers */
        $classic = [];
        if ($config->role === null) {
            $role = $guard->role($names[] = ExecutionRole::roleName($config));
            // Before any change (bucket, upload, policy), and even with --force: it overrides ownership, not the region.
            if ($role !== null) {
                ExecutionRole::refuseOtherRegion($role->name, $role->tags[ExecutionRole::REGION_TAG] ?? null, (string) $config->region);
            }
            $resources[] = $role;
        }
        $resources[] = $web = $guard->webFunction($names[] = $config->functionName(), self::prefix($config));
        // Checked whether the console is on or off: a deploy updates it, or deletes it once verified.
        $resources[] = $classic[] = $guard->lambdaFunction($names[] = $config->consoleFunctionName(), OwnershipGuard::CONSOLE_MARKER);
        foreach ($config->queues as $queue) {
            $resources[] = $classic[] = $guard->lambdaFunction($names[] = $config->workerFunctionName($queue->name), OwnershipGuard::WORKER_MARKER);
        }
        foreach ($config->http as $http) {
            // Laravel only, so never the other runtime family: not part of $classic.
            $resources[] = $guard->lambdaFunction($names[] = $config->httpFunctionName($http->name), OwnershipGuard::HTTP_MARKER);
        }
        // Event mode: <app>-<env>-web (as a Web Function another environment may own, and as the classic function), the
        // warm-up rule and the HTTP API, before the first change: the origin secret, the function, the alias, the API.
        [$eventWeb, $api] = $this->eventWebResources($guard, $config);
        if ($config->web->isEvent()) {
            $names[] = $config->webFunctionName();
            $names[] = WarmRule::name($config);
        }
        $resources = [...$resources, ...$eventWeb];
        $rule = $guard->schedulerRule(SchedulerRule::name($config));
        if ($rule !== null && OwnershipGuard::isUndescribed($rule) && ! ($config->consoleEnabled() && $config->scheduler !== null)) {
            // No rule will be put; one that may exist is only deleted once it can be described (the
            // scheduler steps warn otherwise), and then it is checked there.
            $rule = null;
        } else {
            $names[] = SchedulerRule::name($config);
        }
        $resources[] = $rule;
        // A process app's schedule rules, by the names this deploy will put: refused here, before the web
        // revision moves, rather than in the schedule step. Checked only, never claimed: with --force the
        // schedule step takes a rule over (and warns), and checks again as it runs.
        $scheduleRules = [];
        if ($config->isProcess()) {
            foreach ($config->schedules as $schedule) {
                $scheduleRules[] = $guard->schedulerRule(ProcessSchedules::ruleName($config, $schedule->name));
            }
        }
        // Read-only, before claim() tags anything: a stack refusal later would come after those tags.
        $this->checkStacks($config);
        // Refusals first: nothing more is read of a resource that is not this environment's.
        self::refuseForeignEventWeb($config, $eventWeb, $api);
        if ($config->web->isEvent()) {
            $this->checkSwitchToEvent($config, $web);
            if ($config->domains !== []) {
                // ensure() refuses it too, but only after prepare() changed the functions.
                (new AssetsBucket($this->aws->s3()))->check(AssetsBucket::name($config, $this->aws->accountId()), self::tags($config));
            }
        }
        if ($config->cdnStorage() !== []) {
            // The key group is found by name: one another app or environment made is refused here (even with --force),
            // not once prepare() changed something.
            $this->cdnKeys()->keyGroupId($config);
        }
        $this->checkApi($config, $api);
        $guard->check($config, array_values(array_filter([...$resources, ...$scheduleRules])), $this->force);
        // Before claim() tags anything, and even with --force: the console or a worker of the other kind (PHP
        // vs process) would keep its runtime through an update, and run code it cannot start.
        self::refuseKindChange($config, array_values(array_filter($classic)));
        // prepare() needs the connector the live revision pins: the one to keep with vpc(), or a leftover
        // to remove without it. A lambda-web read; lambda-core is only asked with vpc() or once a revision pins one.
        $live = null;
        if ($web !== null && RevisionFactory::servesNetworkConnectors()) {
            $live = $this->liveConnectors[$config->functionName()] = (new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->liveConnectorArn($config->functionName());
        }
        // Event mode has no Web Function revision to pin a connector: its classic functions join the VPC themselves.
        $connector = RevisionFactory::usesVpc($config) && ! $config->web->isEvent();
        if ($connector) {
            // Refused even with --force: lambda-core cannot tag a connector, so it could never be taken over.
            $this->networkConnectors()->find($config);
        }
        if ($connector || $live !== null) {
            // prepare() rewrites the operator role's policy with vpc(); prune() deletes it with a leftover connector.
            $resources[] = $guard->role($names[] = NetworkConnectors::operatorRoleName($config));
        }
        if (RevisionFactory::servesNetworkConnectors()) {
            // The record comes with the tags just read: no call. Behind an emulator there are no endpoints to use or release.
            // Tags that could not be read (--force): no ARN, so this deploy writes no record rather than drop the ids it could not see.
            $this->endpointRecords[$config->functionName()] = ['arn' => $web?->unreadable === null ? $web?->arn : null, 'ids' => self::endpointRecord($web->tags ?? [])];
            if (RevisionFactory::usesVpc($config) && $config->vpc?->endpoints !== []) {
                // Read-only, and asked (or refused) here: cancelling or failing in CI leaves AWS untouched.
                $this->endpointPlans[$config->functionName()] = $this->decideEndpoints($config);
            }
        }
        $guard->claim($config, array_values(array_filter($resources)), $this->force, $onStep);
        $this->claimApi($config, $api, $onStep);
        foreach ($names as $name) {
            $this->verified[$name] = true;
        }
    }

    /**
     * What event mode addresses by name besides the console, workers and HTTP functions, read-only: <app>-<env>-web
     * as a Web Function (the name of environment "<env>-web"'s, or app "<app>-<env>" environment "web"'s, Web Function)
     * and as the classic web function, the warm-up rule, and the HTTP API. Function mode: nothing.
     *
     * @return array{0: list<NamedResource|null>, 1: array{id: string, endpoint: string, tags: array<string, string>}|null}
     */
    private function eventWebResources(OwnershipGuard $guard, AppConfig $config): array
    {
        if (! $config->web->isEvent()) {
            return [[], null];
        }
        $name = $config->webFunctionName();
        return [[
            $guard->webFunction($name, self::prefix($config)),
            $guard->lambdaFunction($name, OwnershipGuard::WEB_MARKER),
            $guard->schedulerRule(WarmRule::name($config), WarmRule::MARKER),
        ], $this->webGateway($config)->find($config)];
    }

    /**
     * The event mode resources outside a deploy's checkOwnership() (a caller that goes straight to prepare(),
     * release() or warm()): checked and claimed once per deployer, before the first change.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function claimEventWeb(AppConfig $config, callable $step): void
    {
        $name = $config->webFunctionName();
        if (isset($this->verified[$name])) {
            return;
        }
        $guard = new OwnershipGuard($this->aws);
        [$resources, $api] = $this->eventWebResources($guard, $config);
        self::refuseForeignEventWeb($config, $resources, $api);
        $resources = array_values(array_filter($resources));
        $this->checkApi($config, $api);
        $guard->check($config, $resources, $this->force);
        $guard->claim($config, $resources, $this->force, $step);
        $this->claimApi($config, $api, $step);
        $this->verified[$name] = true;
        $this->verified[WarmRule::name($config)] = true;
    }

    /**
     * Even with --force: an event mode name another app or environment tags as its own is never taken over. Its Web
     * Function (environment "<env>-web") can never become this environment's classic function, and re-tagging it,
     * its function, API or rule would lock the owner out. --force keeps its meaning for untagged or unreadable ones.
     *
     * @param list<NamedResource|null> $resources
     * @param array{id: string, endpoint: string, tags: array<string, string>}|null $api
     * @throws DeployException deploy.not_owned
     */
    private static function refuseForeignEventWeb(AppConfig $config, array $resources, ?array $api): void
    {
        foreach ($resources as $resource) {
            if ($resource !== null) {
                Ownership::check($resource->tags, $config, $resource->name, false, true);
            }
        }
        if ($api !== null) {
            Ownership::check($api['tags'], $config, self::apiResource($config), false, true);
        }
        foreach ($resources as $resource) {
            // Not another owner's (checked above), yet a Web Function: event mode's classic function can never take its name.
            if ($resource !== null && $resource->type === NamedResource::WEB) {
                throw DeployException::make('deploy.web_name_taken', ['function' => $resource->name]);
            }
        }
    }

    /**
     * Event mode, with the Web Function <app>-<env> of function mode still there: switchWeb() deletes it once the new
     * mode serves, so --force never takes it over (another owner's, untagged without Arco's revision, or unreadable).
     * Without domain() but with the domain stack left, its distribution would lose its origin: refused too.
     *
     * @throws DeployException deploy.not_owned, deploy.untagged_resource, deploy.tags_unreadable, deploy.web_switch_domain_left
     */
    private function checkSwitchToEvent(AppConfig $config, ?NamedResource $web): void
    {
        if ($web === null) {
            return;
        }
        if ($web->unreadable !== null) {
            throw DeployException::make('deploy.tags_unreadable', ['resource' => $web->name, ...$web->unreadable]);
        }
        Ownership::check($web->tags, $config, $web->name, false, $web->arcoMade);
        if ($config->domains === [] && $this->stackExists($config)) {
            throw DeployException::make('deploy.web_switch_domain_left', ['stack' => DomainStack::stackName($config), 'from' => WebConfig::FUNCTION, 'to' => WebConfig::EVENT]);
        }
        $this->switchPending[$config->functionName()] = true;
    }

    /** The HTTP API in ownership messages: it has the name the Web Function of function mode has. */
    private static function apiResource(AppConfig $config): string
    {
        return $config->functionName() . ($config->web->isRest() ? ' (REST API)' : ' (HTTP API)');
    }

    /**
     * Refuses an HTTP API another app or environment owns, or one without Arco's tags (Arco always tags the APIs it
     * creates), unless --force.
     *
     * @param array{id: string, endpoint: string, tags: array<string, string>}|null $api
     * @throws DeployException deploy.not_owned, deploy.untagged_resource
     */
    private function checkApi(AppConfig $config, ?array $api): void
    {
        if ($api !== null) {
            Ownership::check($api['tags'], $config, self::apiResource($config), $this->force);
        }
    }

    /**
     * After checkApi(): an API taken over with --force gets this environment's tags.
     *
     * @param array{id: string, endpoint: string, tags: array<string, string>}|null $api
     * @param callable(string, array<string, string|int>): void $step
     */
    private function claimApi(AppConfig $config, ?array $api, callable $step): void
    {
        if ($api === null || Ownership::tagged($api['tags'], $config)) {
            return;
        }
        $resource = self::apiResource($config);
        $step('deploy.ownership_forced', ['resource' => $resource, 'app' => $config->app, 'environment' => $config->environment]);
        try {
            $this->webGateway($config)->tag($api['id'], self::tags($config));
        } catch (AwsException $e) {
            $step('deploy.tags_not_added', ['resource' => $resource, 'error' => self::awsError($e)]);
        }
    }

    /**
     * Refuses an environment whose existing console or worker runs the other kind's runtime family: provided.*
     * for PHP, nodejs* for a process app. A function whose runtime was not returned is not judged.
     *
     * @param list<NamedResource> $functions
     * @throws DeployException deploy.runtime_kind_changed
     */
    private static function refuseKindChange(AppConfig $config, array $functions): void
    {
        $family = $config->isProcess() ? 'nodejs' : 'provided.';
        foreach ($functions as $function) {
            if ($function->runtime !== null && ! str_starts_with($function->runtime, $family)) {
                throw DeployException::make('deploy.runtime_kind_changed', ['function' => $function->name, 'runtime' => $function->runtime]);
            }
        }
    }

    /**
     * The stacks a deploy would refuse to update (stack.not_ours, domains.stack_not_ours) are read
     * here, before checkOwnership() tags or changes anything, and refused even with --force (it overrides
     * the ownership of functions, role and rule, never of a stack). deployResources() and the domains
     * step check again when they run.
     *
     * @throws DeployException stack.not_ours, domains.stack_not_ours, and with tenantDomains() what
     *         TenantDomains::preflight() refuses (stack, changed target, occupied or unverifiable DNS target)
     * @throws AwsException a refused read of the resources stack while the config has resources (the
     *         deploy would stop on it in deployResources() anyway), or of the tenant stack or its DNS zone
     */
    private function checkStacks(AppConfig $config): void
    {
        $stacks = new Stacks($this->aws->cloudFormation(), $this->sleeper);
        /** @var array<string, mixed> $resources */
        $resources = ResourcesStack::template($config)['Resources'];
        // Without resources, someone else's stack with the name is left alone: nothing to refuse.
        if ($resources !== []) {
            $name = ResourcesStack::name($config);
            $stack = $stacks->describe($name);
            if ($stack !== null && ! self::ownsStack($stack, $config)) {
                throw DeployException::make('stack.not_ours', ['stack' => $name, 'app' => $config->app, 'environment' => $config->environment]);
            }
        }
        if ($config->tenantDomainTarget !== null) {
            // The tenant stack's ownership and target, and a target that is free, before anything changes. A read
            // that is refused or fails stops the deploy here: tenant domains never go on what could not be checked.
            $this->tenantDomains($config)->preflight($config);
            // The mediator's function and role, and the code it ships: refused before traffic moves, not after.
            $this->tenantMediator()->preflight($config);
        }
        if ($config->domains !== []) {
            $name = DomainStack::stackName($config);
            try {
                $stack = $stacks->describe($name);
            } catch (AwsException $e) {
                // The domains step reports a refused CloudFormation read when it runs.
                if (in_array($e->getAwsErrorCode(), ['AccessDenied', 'AccessDeniedException'], true)) {
                    return;
                }
                throw $e;
            }
            CustomDomains::assertOwned($stack, $name, $config);
        }
    }

    /** @param array{tags: array<string, string>} $stack */
    private static function ownsStack(array $stack, AppConfig $config): bool
    {
        return ($stack['tags']['arco:app'] ?? null) === $config->app && ($stack['tags']['arco:environment'] ?? null) === $config->environment;
    }

    public function checkLayers(AppConfig $config, int $packageBytes, Closure $onStep): void
    {
        if ($config->layers === []) {
            return;
        }
        (new LayerCheck($this->aws->lambda()))->check($config->layers, $packageBytes, $onStep);
    }

    public function checkAdoptions(AppConfig $config, Closure $onStep): void
    {
        if (! self::adopts($config)) {
            return;
        }
        $name = ResourcesStack::name($config);
        $stacks = new Stacks($this->aws->cloudFormation(), $this->sleeper);
        $stack = $stacks->describe($name);
        if ($stack !== null && ! self::ownsStack($stack, $config)) {
            // checkStacks() refuses it (stack.not_ours), as deployResources() does.
            return;
        }
        $imports = $this->adoptions($config, $stack === null ? [] : $this->ownedResources($name));
        if ($imports !== []) {
            // The import needs the running template: refused here, before any change, when it cannot be read.
            self::deployedTemplate($stacks, $name, $stack);
        }
    }

    /**
     * The template the stack runs, kept unchanged by an import; null for a stack to create (none, or an empty
     * one deleted first: its creation rolled back, or an interrupted import left it in REVIEW_IN_PROGRESS).
     *
     * @param array{status: string}|null $stack
     * @return array<string, mixed>|null
     * @throws DeployException deploy.import_failed when the template cannot be read
     */
    private static function deployedTemplate(Stacks $stacks, string $name, ?array $stack): ?array
    {
        if ($stack === null || in_array($stack['status'], Stacks::EMPTY, true)) {
            return null;
        }
        return $stacks->template($name) ?? throw DeployException::make('deploy.import_failed', ['stack' => $name, 'reason' => 'cloudformation:GetTemplate']);
    }

    /** Whether a queue, bucket or table() table Arco creates comes from a config layer entry with `adopt: true`. */
    private static function adopts(AppConfig $config): bool
    {
        foreach ([...ResourcesStack::createdQueues($config), ...ResourcesStack::createdStorage($config), ...ResourcesStack::createdGenericTables($config)] as $resource) {
            if ($resource->adopt) {
                return true;
            }
        }
        return false;
    }

    /**
     * The resources of the config layer's `adopt` entries to import into the resources stack: not owned by it,
     * existing under their name, and tagged for this app and environment (arco:resource, when present, as
     * ResourcesStack writes it). A queue and its dead-letter queue are checked together. Read-only; an entry
     * whose resource exists but is not provably this environment's (other tags, or tags that cannot be
     * read) throws the error a deploy without `adopt` throws. A free name is created as usual.
     *
     * @param array<string, array{type: string, id: string}> $owned
     * @return list<array{ResourceType: string, LogicalResourceId: string, ResourceIdentifier: array<string, string>}>
     * @throws DeployException deploy.queue_retained, deploy.queue_dlq_retained, deploy.storage_retained,
     *         deploy.bucket_taken, deploy.generic_table_retained, deploy.lookup_denied
     */
    private function adoptions(AppConfig $config, array $owned): array
    {
        $import = [];
        $add = static function (string $type, string $id, array $identifier) use (&$import): void {
            /** @var array<string, string> $identifier */
            $import[] = ['ResourceType' => $type, 'LogicalResourceId' => $id, 'ResourceIdentifier' => $identifier];
        };
        $queues = new Queues($this->aws->sqs(), $this->aws->lambda());
        foreach (ResourcesStack::createdQueues($config) as $queue) {
            if (! $queue->adopt) {
                continue;
            }
            $id = ResourcesStack::logicalId($queue->name);
            if (! isset($owned[$id])) {
                $url = $queues->url($queue->physicalName($config));
                if ($url !== null) {
                    if (! self::provablyOurs($config, "queue:{$queue->name}", static fn () => $queues->tags($url))) {
                        throw DeployException::make('deploy.queue_retained', ['queue' => $queue->name, 'existing' => "queue('{$queue->name}', existing: '" . self::queueArn($url) . "')"]);
                    }
                    $add('AWS::SQS::Queue', $id, ['QueueUrl' => $url]);
                }
            }
            $dlq = $queue->dlqName($config);
            $dlqId = ResourcesStack::dlqLogicalId($queue->name);
            if ($dlq !== null && ! isset($owned[$dlqId])) {
                $url = $queues->url($dlq);
                if ($url !== null) {
                    if (! self::provablyOurs($config, "queue:{$queue->name}:dlq", static fn () => $queues->tags($url))) {
                        throw DeployException::make('deploy.queue_dlq_retained', ['queue' => $queue->name, 'dlq' => $dlq]);
                    }
                    $add('AWS::SQS::Queue', $dlqId, ['QueueUrl' => $url]);
                }
            }
        }
        $buckets = new Buckets($this->aws->s3());
        foreach (ResourcesStack::createdStorage($config) as $bucket) {
            $id = ResourcesStack::bucketLogicalId($bucket->name);
            if (! $bucket->adopt || isset($owned[$id])) {
                continue;
            }
            $bucketName = $bucket->bucketName($config);
            $holder = $buckets->exists($bucketName);
            if ($holder === 'taken') {
                throw DeployException::make('deploy.bucket_taken', ['bucket' => $bucketName]);
            }
            if ($holder === 'ours') {
                if (! self::provablyOurs($config, "storage:{$bucket->name}", static fn () => $buckets->tags($bucketName))) {
                    throw DeployException::make('deploy.storage_retained', ['storage' => $bucket->name, 'existing' => "storage('{$bucket->name}', existing: '{$bucketName}')"]);
                }
                $add('AWS::S3::Bucket', $id, ['BucketName' => $bucketName]);
            }
        }
        $tables = new Tables($this->aws->dynamoDb());
        foreach (ResourcesStack::createdGenericTables($config) as $table) {
            $id = ResourcesStack::genericTableLogicalId($table->name);
            if (! $table->adopt || isset($owned[$id])) {
                continue;
            }
            $tableName = $table->tableName($config);
            if ($tables->exists($tableName)) {
                if (! self::provablyOurs($config, "table:{$table->name}", static fn () => $tables->tags($tableName))) {
                    throw DeployException::make('deploy.generic_table_retained', ['kind' => 'table', 'name' => $table->name, 'table' => $tableName, 'existing' => "table('{$table->name}', existing: '{$tableName}')"]);
                }
                $add('AWS::DynamoDB::Table', $id, ['TableName' => $tableName]);
            }
        }
        return $import;
    }

    /**
     * Whether a resource's tags say it is this environment's $resource: arco:app and arco:environment equal,
     * arco:resource equal when present. Tags that cannot be read (an AWS error, an answer without what
     * the read needs) prove nothing.
     *
     * @param Closure(): array<string, string> $read
     */
    private static function provablyOurs(AppConfig $config, string $resource, Closure $read): bool
    {
        try {
            $tags = $read();
        } catch (AwsException|UnexpectedValueException) {
            return false;
        }
        return ($tags['arco:app'] ?? null) === $config->app
            && ($tags['arco:environment'] ?? null) === $config->environment
            && ($tags['arco:resource'] ?? $resource) === $resource;
    }

    /**
     * Checks one name-addressed resource outside a deploy's checkOwnership() (scheduler:set --apply, the
     * console's removal): skipped when this deployer already checked it.
     *
     * @param Closure(OwnershipGuard): ?NamedResource $read
     * @param callable(string, array<string, string|int>): void $onStep
     */
    private function claimOne(AppConfig $config, string $name, Closure $read, callable $onStep): void
    {
        if (isset($this->verified[$name])) {
            return;
        }
        $guard = new OwnershipGuard($this->aws);
        $resource = $read($guard);
        $guard->claim($config, $resource === null ? [] : [$resource], $this->force, $onStep);
        $this->verified[$name] = true;
    }

    public function prepare(AppConfig $config, Package $package, ?ConsoleArtifacts $console, array $variables, ?callable $onStep = null): PreparedDeploy
    {
        $step = $onStep ?? static function (string $key, array $params = []): void {};
        $function = $config->functionName();
        $event = $config->web->isEvent();
        if ($event) {
            if ($console === null) {
                // The web function runs the console zip: DeployPipeline refuses this before any change too.
                throw DeployException::make('deploy.web_package_too_large', ['max' => (int) round(ConsoleFunction::MAX_UNZIPPED_BYTES / 1048576)]);
            }
            // Before the first change: the bucket, the role, the origin secret read, the function.
            $this->claimEventWeb($config, $step);
        }
        $account = $this->aws->accountId();
        $region = (string) $config->region;
        $web = new WebFunctions($this->aws->lambdaWeb(), $this->sleeper);
        $bucket = CodeBucket::name($account, $region);
        $codeBucket = new CodeBucket($this->aws->s3(), $this->sleeper);

        $step('deploy.step_bucket', ['bucket' => $bucket]);
        $codeBucket->ensure($bucket, $region, $account);

        $key = self::prefix($config) . "{$package->hash}.zip";
        $versionId = null;
        // Event mode: the web function runs the console zip (it keeps app/, public/ included), so the web zip is not sent.
        if (! $event) {
            $step('deploy.step_upload', self::sizeParams(self::fileBytes($package)));
            $versionId = $codeBucket->upload($bucket, $key, $package->path, $step, self::uploadProgress($step));
        }

        $tags = self::tags($config);
        $liveConnector = $this->liveConnectors[$function] ?? null;
        // vpc() left arco.php (or a removal deploy failed its verification): this deploy takes everything out of
        // the VPC, whoever owns the connector. prune() removes Arco's connector once the new revision is verified.
        // Event mode pins no connector: its classic functions are in the VPC themselves, which the web function tells.
        $outOfVpc = $config->vpc === null && ($liveConnector !== null || ($event && RevisionFactory::servesNetworkConnectors() && $this->eventWebFunction()->inVpc($config)));
        $leftover = $liveConnector !== null && $outOfVpc && $this->ownConnector($config, $liveConnector, 'deploy.', $step);
        if ($config->cdnStorage() !== []) {
            // Before the role and any function: ARCO_CDN_KEY references the parameter, and a function whose
            // arco-ssm: reference is missing refuses to start. The role policy grants it through that reference.
            $this->cdnKeys()->ensure($config, $step);
        }
        $references = SecretResolver::references($variables);
        // cdn turned off: the earlier version (the rollback target, an alias this deploy may not move) still reads
        // ARCO_CDN_KEY at cold start. The grant stays while the parameter does; prune() deletes it once nothing uses it.
        // Unknown (the lookup failed): keep the grant, which exposes nothing if the parameter is gone, and leave the
        // deletion to a deploy that knows.
        $cdnKey = $config->cdnStorage() === [] ? $this->cdnParameterLeft($config) : false;
        $cdnKeyLeft = $cdnKey === true;
        if ($cdnKey !== false) {
            $references['ARCO_CDN_KEY'] = SecretReference::parse('arco-ssm:' . StorageCdnKeys::parameterName($config));
        }
        $roleCreated = false;
        if ($config->role !== null) {
            $roleArn = $config->role;
        } else {
            $step('deploy.step_role', ['role' => ExecutionRole::roleName($config), ...($config->permissionsBoundary === null ? [] : ['boundary' => $config->permissionsBoundary])]);
            // runtime/* stays readable even when this console carries bin/php: the role is shared by every
            // console version, and an older download-based one can still be live (a failed verification,
            // a console skipped for size, arco rollback). Dropping it waits for the storage clean-up.
            // Leaving the VPC keeps the ENI statements: the automatic rollback may bring back a VPC console or worker.
            // After that, they stay while Lambda may still be deleting the old network interfaces with them.
            $vpcAccess = RevisionFactory::usesVpc($config) || $outOfVpc;
            $policy = fn (array $roleTags): array => PolicyBuilder::document($region, $account, $function, $references, $config->permissions, $bucket,
                array_map(fn (QueueConfig $queue) => $queue->arn($config), $config->queues),
                [...array_map(fn (QueueConfig $queue) => $config->workerFunctionName($queue->name), $config->queues), ...array_map(fn (HttpConfig $http) => $config->httpFunctionName($http->name), $config->http), ...($event ? [$config->webFunctionName()] : [])],
                array_map(fn (StorageConfig $storage) => $storage->arn($config), $config->storage),
                array_map(fn (TableConfig $table) => $table->arn($config), array_values(array_filter([$config->cacheTable, $config->failedJobsTable]))),
                array_map(fn (GenericTableConfig $table) => $table->arn($config), $config->tables),
                $vpcAccess || $this->interfacesMayRemain($config, $roleTags, $step),
                VariableBundle::prefix($config),
                $config->kmsKey,
                $config->tenantDomainTarget === null ? null : TenantMediator::arn($config, $region, $account));
            ['arn' => $roleArn, 'created' => $roleCreated] = (new ExecutionRole($this->aws->iam()))->ensure(ExecutionRole::roleName($config), $policy, $tags, $region, $step, $config->permissionsBoundary);
        }

        // After the execution role, before the connector and the revision: the new revision's first cold start already reaches S3.
        ['keep' => $keepEndpoints, 'release' => $releaseEndpoints, 'record' => $endpointRecord] = $this->applyEndpoints($config, $tags, $step);
        $functionArn = $this->endpointRecords[$function]['arn'] ?? null;
        if ($endpointRecord !== null && $functionArn !== null) {
            // Right away: a deploy that fails after this point still finds the usage tags it put through the record.
            $this->writeEndpointRecord($function, $functionArn, $endpointRecord, $step);
        }

        $connectorArn = null;
        if (RevisionFactory::usesVpc($config)) {
            // Before any revision: a failed connector stops the deploy with the live revision untouched. The operator
            // role is Arco's even with role(), which only names the execution role. Event mode has no revision: its web
            // function joins the VPC as the console does.
            if (! $event) {
                $connectorArn = $this->networkConnectors()->ensure($config, $tags, $step, $liveConnector);
            }
        } elseif ($config->vpc !== null) {
            $step('deploy.vpc_unsupported_emulator', ['function' => $function]);
        }

        $variablesKey = null;
        if ($config->bundleVariables) {
            // After the role (whose policy needs every arco-ssm:/arco-secret: reference), before any function: from
            // here on the functions get ARCO_* and the pointer, the runtimes load the rest.
            ['variables' => $variables, 'key' => $variablesKey] = (new VariableBundle($this->aws->s3()))->store($config, $bucket, $variables, $step);
        }

        $previous = null;
        $revisionId = null;
        $eventWeb = null;
        $originSecret = null;
        if ($event) {
            // No Web Function: the web function is published with the console and the workers below, and live moves in release().
            $eventWeb = $this->eventWebFunction();
            $originSecret = $eventWeb->originSecret($config);
            $previous = $eventWeb->function()->liveVersion($config->webFunctionName());
        } else {
            $revision = RevisionFactory::revision($config, $bucket, $key, $versionId, $roleArn, $variables, $connectorArn);
            if ($web->get($function) === null) {
                $step('deploy.step_function', ['function' => $function]);
                $created = $endpointRecord === null ? $tags : [...$tags, GatewayEndpoints::RECORD_TAG => implode(' ', $endpointRecord)];
                $revisionId = $web->create($function, $revision, RevisionFactory::initialEndpoint($config), $created, $roleCreated);
            } else {
                $endpoint = $web->endpoint($function);
                $previous = $endpoint === null ? null : WebFunctions::activeRevision($endpoint);
                $step('deploy.step_revision', ['function' => $function]);
                $revisionId = $web->createRevision($function, $revision, $roleCreated);
            }
            if ($console === null) {
                $web->waitRevision($function, $revisionId);
            }
        }
        // With a console (or queues) the wait comes after the functions update below: AWS activates the revision on
        // its own, so the ~18 s of code updates run meanwhile. Nothing goes live before verification either way.

        // The ENI statements are new to the role when no live revision pinned a connector: the console and the
        // workers retry the error a not-yet-propagated permission gives, as with a role created now.
        $functionsRoleNew = $roleCreated || ($config->role === null && RevisionFactory::usesVpc($config) && $liveConnector === null);
        $consoleVersion = null;
        $previousConsole = null;
        $consoleKey = null;
        $workerVersions = [];
        $httpVersions = [];
        if ($console !== null) {
            // The console zip also runs the queue workers: it is built (and uploaded) when queues exist even if the console is off.
            $consoleKey = self::consolePrefix($config) . "{$console->package->hash}.zip";
            // The ~180 MB console zip and the runtime binary upload under their own step, before the console's:
            // the console's Lambda update (minutes in a VPC) then gets a fresh step whose elapsed time shows.
            // Both files are one progress run; a file already in the bucket counts as sent once the other is.
            $zipBytes = self::fileBytes($console->package);
            $uploadBytes = $zipBytes + ($console->download->bytes ?? 0);
            $step('deploy.step_upload_console', self::sizeParams($uploadBytes));
            $progress = self::uploadProgress($step);
            $sentAny = false;
            $consoleObject = $codeBucket->upload($bucket, $consoleKey, $console->package->path, $step, function (int $sent) use ($progress, $uploadBytes, &$sentAny): void {
                $sentAny = true;
                $progress($sent, $uploadBytes);
            });
            if ($console->download !== null) {
                $codeBucket->uploadBinary($bucket, $console->download->key, $console->download->path, $console->download->bytes, $step, function (int $sent) use ($progress, $uploadBytes, $zipBytes, &$sentAny): void {
                    $sentAny = true;
                    $progress($zipBytes + $sent, $uploadBytes);
                });
            }
            if ($sentAny) {
                $progress($uploadBytes, $uploadBytes);
            }
            if ($eventWeb !== null) {
                $step('deploy.step_web_function', ['function' => $config->webFunctionName()]);
            }
            if ($config->consoleEnabled()) {
                $step('deploy.step_console', ['function' => $config->consoleFunctionName()]);
            }
            $runtimeVariables = [...$variables, ...self::binaryVariables($bucket, $console)];
            // The console and the workers are updated together (LambdaFunction::deployAll): each runs the
            // same ~180 MB zip, and Lambda takes its time over each code update.
            $requests = [];
            if ($eventWeb !== null) {
                // ARCO_WEB_MODE and the origin secret go on this function only, never on the console, workers or HTTP functions.
                $requests[] = $eventWeb->request($config, $bucket, $consoleKey, $consoleObject, $roleArn, $runtimeVariables, $originSecret, $tags, $functionsRoleNew, $outOfVpc);
            }
            if ($config->consoleEnabled()) {
                $functions = $this->consoleFunction();
                $previousConsole = $functions->liveVersion($config->consoleFunctionName());
                $requests[] = $functions->request($config, $bucket, $consoleKey, $consoleObject, $roleArn, $runtimeVariables, $tags, $functionsRoleNew, $outOfVpc);
            }
            $workers = $this->workerFunctions();
            $previousWorkers = [];
            foreach ($config->queues as $queue) {
                $name = $config->workerFunctionName($queue->name);
                $step('deploy.step_worker', ['function' => $name, 'queue' => $queue->name]);
                $previousWorkers[$queue->name] = $workers->function()->liveVersion($name);
                $requests[] = $workers->request($config, $queue, $bucket, $consoleKey, $consoleObject, $roleArn, $runtimeVariables, $tags, $functionsRoleNew, $outOfVpc);
            }
            $httpFunctions = $this->httpFunctions();
            $previousHttp = [];
            foreach ($config->http as $http) {
                $name = $config->httpFunctionName($http->name);
                $step('deploy.step_http', ['function' => $name, 'name' => $http->name]);
                $previousHttp[$http->name] = $httpFunctions->function()->liveVersion($name);
                $requests[] = $httpFunctions->request($config, $http, $bucket, $consoleKey, $consoleObject, $roleArn, $runtimeVariables, $tags, $functionsRoleNew, $outOfVpc);
            }
            $versions = $originSecret === null
                ? LambdaFunction::deployAll($this->sleeper, $requests)
                : self::withoutSecret($originSecret, $config->webFunctionName(), fn () => LambdaFunction::deployAll($this->sleeper, $requests));
            if ($config->consoleEnabled()) {
                $consoleVersion = $versions[$config->consoleFunctionName()];
            }
            foreach ($config->queues as $queue) {
                $workerVersions[$queue->name] = ['version' => $versions[$config->workerFunctionName($queue->name)], 'previous' => $previousWorkers[$queue->name]];
            }
            foreach ($config->http as $http) {
                $httpVersions[$http->name] = ['version' => $versions[$config->httpFunctionName($http->name)], 'previous' => $previousHttp[$http->name]];
            }
            if ($eventWeb !== null) {
                $revisionId = $versions[$config->webFunctionName()];
                // The version itself, before deploy commands and before live moves: a version that does not boot changes nothing public.
                $failure = $eventWeb->checks()->precheck($config->webFunctionName(), $revisionId, $originSecret === null ? [] : [EventWebFunction::ORIGIN_HEADER => $originSecret]);
                if ($failure !== null) {
                    throw DeployException::make($previous === null ? 'deploy.web_check_failed_first' : 'deploy.web_check_failed', [
                        'function' => $config->webFunctionName(),
                        'version' => $revisionId,
                        'error' => $originSecret === null ? $failure : self::redact($failure, $originSecret),
                    ]);
                }
            } elseif ($revisionId !== null) {
                $web->waitRevision($function, $revisionId);
            }
        }

        // Event mode: the package this deploy runs is the console zip (the web zip was not uploaded).
        return new PreparedDeploy($revisionId, $previous, $bucket, $event ? $consoleKey : $key, $consoleVersion, $previousConsole, $consoleKey, $console?->download?->key, $workerVersions,
            $leftover, array_values(array_unique(array_filter([$liveConnector, $connectorArn], fn (?string $arn) => $arn !== null))), $outOfVpc,
            releaseEndpoints: $releaseEndpoints, keepEndpoints: $keepEndpoints, variablesKey: $variablesKey, httpVersions: $httpVersions, originSecret: $originSecret,
            cdnKeyLeft: $cdnKeyLeft);
    }

    /**
     * The gateway endpoint plans checkOwnership() makes, read-only. A plan only the user can decide goes to the decider;
     * without one the deploy stops here, before anything changed, with what to run or write in arco.php.
     *
     * @return list<EndpointPlan>
     * @throws DeployException deploy.endpoint_routes_missing, deploy.endpoint_cancelled (from the decider), and plan()'s
     */
    private function decideEndpoints(AppConfig $config): array
    {
        $plans = [];
        foreach ($this->gatewayEndpoints($config)->plan($config) as $plan) {
            if ($plan->action === EndpointPlan::DECIDE) {
                $plan = $this->endpointDecider === null ? throw DeployException::make('deploy.endpoint_routes_missing', self::routesMissing($config, $plan)) : ($this->endpointDecider)($plan);
                if ($plan->action === EndpointPlan::DECIDE) {
                    throw new \LogicException('The endpoint decider must answer with withAssociate() or withSkip().');
                }
            }
            $plans[] = $plan;
        }
        return $plans;
    }

    /**
     * deploy.endpoint_routes_missing: with a single user endpoint, the command and the arco.php line name it.
     *
     * @return array<string, string>
     */
    private static function routesMissing(AppConfig $config, EndpointPlan $plan): array
    {
        $only = count($plan->userEndpoints) === 1 ? $plan->userEndpoints[0] : null;
        return [
            'service' => $plan->service,
            'endpoints' => implode(', ', $plan->userEndpoints),
            'route_tables' => implode(', ', $plan->missing),
            'command' => $plan->awsCommand($only ?? 'vpce-...', (string) $config->region),
            'config' => ($only === null ? $plan : $plan->withAssociate($only))->configLine(),
        ];
    }

    /**
     * Carries out the plans checkOwnership() decided (create, associate, usage tags), and compares the endpoints the
     * environment relies on now with its record: the ones it no longer uses are released by prune(), after the verification.
     *
     * @param array<string, string> $tags
     * @param callable(string, array<string, string|int>): void $step
     * @return array{keep: list<string>, release: list<string>, record: list<string>|null} record: the ids the Web
     *         Function's record must list from now on (both kinds until prune() releases), null when it lists them already
     */
    private function applyEndpoints(AppConfig $config, array $tags, callable $step): array
    {
        $function = $config->functionName();
        $record = $this->endpointRecords[$function]['ids'] ?? [];
        $plans = $this->endpointPlans[$function] ?? [];
        $keep = [];
        if ($plans !== []) {
            $step('deploy.step_endpoints', ['services' => implode(', ', array_map(fn (EndpointPlan $plan) => $plan->service, $plans))]);
            $endpoints = $this->gatewayEndpoints($config);
            foreach ($plans as $plan) {
                // The user chose to go on without the endpoint (withSkip()): `missing` is what stays unserved.
                if ($plan->action === EndpointPlan::NONE && $plan->missing !== []) {
                    $step('deploy.endpoint_skipped', ['service' => $plan->service, 'route_tables' => implode(', ', $plan->missing)]);
                    continue;
                }
                $keep = [...$keep, ...$endpoints->apply($config, $plan, $tags, $step)];
            }
        }
        $keep = self::endpointIds($keep);
        $recorded = self::endpointIds([...$record, ...$keep]);
        return ['keep' => $keep, 'release' => array_values(array_diff($record, $keep)), 'record' => $recorded === $record ? null : $recorded];
    }

    /**
     * Writes the Web Function's record of the Arco gateway endpoints it uses; an empty list sets the tag to ''
     * (lambda:TagResource, the permission the other tags need), which reads as no endpoints. A failure is a warning:
     * the next deploy writes it again.
     *
     * @param list<string> $endpointIds
     * @param callable(string, array<string, string|int>): void $step
     */
    private function writeEndpointRecord(string $function, string $functionArn, array $endpointIds, callable $step): void
    {
        try {
            Domains\Aws::call($this->aws->lambdaWeb(), 'TagResource', ['resource' => $functionArn, 'tags' => [GatewayEndpoints::RECORD_TAG => implode(' ', $endpointIds)]]);
        } catch (AwsException $e) {
            $step('deploy.endpoint_record_failed', ['function' => $function, 'error' => self::awsError($e), 'permission' => 'lambda:TagResource']);
        }
    }

    /**
     * The endpoint ids the record tag lists.
     *
     * @param array<string, string> $tags the Web Function's tags
     * @return list<string> sorted
     */
    private static function endpointRecord(array $tags): array
    {
        return self::endpointIds(preg_split('/\s+/', $tags[GatewayEndpoints::RECORD_TAG] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * @param list<string> $ids
     * @return list<string> without duplicates, sorted
     */
    private static function endpointIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    private function gatewayEndpoints(AppConfig $config): GatewayEndpoints
    {
        return new GatewayEndpoints($this->aws->ec2(), $this->sleeper, (string) $config->region);
    }

    /** What the upload sends: the zip on disk, not Package::$bytes (the unzipped size the Lambda limits check). */
    private static function fileBytes(Package $package): int
    {
        $bytes = @filesize($package->path);
        return $bytes === false ? $package->bytes : $bytes;
    }

    /**
     * `size` (whole MB, the --json API since 0.x) and `mb` (the text the step prints).
     *
     * @return array{size: int, mb: string}
     */
    private static function sizeParams(int $bytes): array
    {
        return ['size' => (int) round($bytes / 1048576), 'mb' => UploadProgress::megabytes($bytes)];
    }

    /**
     * Turns CodeBucket's bytes sent into package.progress steps (percent, and sent/total in MB), one per
     * whole percent, like DeployPipeline::downloadProgress().
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return Closure(int, int): void
     */
    private static function uploadProgress(callable $step): Closure
    {
        $last = null;
        return static function (int $sent, int $total) use ($step, &$last): void {
            if ($total <= 0) {
                return;
            }
            $percent = (int) floor(min($sent, $total) * 100 / $total);
            if ($percent === $last) {
                return;
            }
            $last = $percent;
            $step('package.progress', ['percent' => $percent, 'sent' => UploadProgress::megabytes(min($sent, $total)), 'total' => UploadProgress::megabytes($total)]);
        };
    }

    /**
     * Where the console bootstrap downloads the FrankenPHP binary from, and its checksum. No S3
     * version is pinned: runtime/* keys are immutable and the checksum verifies the bytes.
     *
     * @return array<string, string>
     */
    private static function binaryVariables(string $bucket, ConsoleArtifacts $console): array
    {
        if ($console->download === null) {
            return [];
        }
        return ['ARCO_BINARY_BUCKET' => $bucket, 'ARCO_BINARY_KEY' => $console->download->key, 'ARCO_BINARY_SHA256' => $console->download->sha256];
    }

    public function uploadAssets(AppConfig $config, ?ConsoleArtifacts $console, Closure $onStep): void
    {
        if (! $config->web->isEvent() || $config->domains === []) {
            return;
        }
        if ($console === null) {
            throw DeployException::make('deploy.web_package_too_large', ['max' => (int) round(ConsoleFunction::MAX_UNZIPPED_BYTES / 1048576)]);
        }
        $this->claimEventWeb($config, $onStep);
        $keys = AssetsBucket::entries($console->package->path);
        $behaviors = count(AssetsBucket::paths($keys));
        if ($behaviors > DomainStack::MAX_BEHAVIORS) {
            throw DeployException::make('deploy.web_assets_too_many_paths', ['count' => $behaviors, 'max' => DomainStack::MAX_BEHAVIORS]);
        }
        $bucket = AssetsBucket::name($config, $this->aws->accountId());
        $assets = new AssetsBucket($this->aws->s3());
        $onStep('deploy.step_web_assets', ['count' => count($keys)]);
        $assets->ensure($bucket, (string) $config->region, self::tags($config));
        $this->assets[$config->webFunctionName()] = ['bucket' => $bucket, 'keys' => $assets->upload($bucket, $console->package->path)];
    }

    public function release(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): DeployResult
    {
        $step = $onStep ?? static function (string $key, array $params = []): void {};
        if ($config->web->isEvent()) {
            return $this->releaseEventWeb($config, $prepared, $step);
        }
        $function = $config->functionName();
        $web = new WebFunctions($this->aws->lambdaWeb(), $this->sleeper);

        $step('deploy.step_traffic', ['revision' => $prepared->revisionId]);
        $current = $web->waitEndpoint($function);
        if (! RevisionFactory::protectsEndpoint($config) && ($current['authType'] ?? null) === 'IamAuth' && $this->domainStackLeft($config, $step)) {
            // domain() left arco.php (or an emulator now serves it): Arco's CloudFront statement goes before the
            // endpoint takes the configured auth again. The distribution outlives the deploy (only remove deletes
            // its stack), so with auth('iam') it would otherwise keep serving the app. Without a stack there is no
            // distribution to invoke the endpoint and nothing to revoke: an auth('iam') → auth('public') change of
            // an environment that never had domain() makes no policy call, as in 0.11.3.
            $this->refuseTenantDomainsLeft($config);
            $functionArn = WebFunctions::text($current['functionArn'] ?? null);
            if (RevisionFactory::authType($config) === 'ApplicationManaged') {
                $step('deploy.endpoint_unprotected', ['function' => $function]);
                $this->cloudFrontAccess($web)->revoke($functionArn);
            } elseif ($this->cloudFrontAccess($web)->revoke($functionArn)) {
                // Printed only when a statement went.
                $step('deploy.oac_revoked', ['function' => $function]);
            }
        }
        $web->route($function, $prepared->revisionId, $config, self::routedAuth($config, $current));
        $endpoint = $web->waitEndpoint($function, 600, $prepared->revisionId);

        return new DeployResult(
            WebFunctions::text($endpoint['domainName'] ?? null),
            $prepared->revisionId,
            $prepared->previousRevisionId,
            $prepared->bucket,
            $prepared->key,
            [],
            $prepared->consoleVersion,
            $prepared->previousConsoleVersion,
            $prepared->workerVersions,
            $prepared->httpVersions,
        );
    }

    /**
     * Event mode: live moves to the prepared version, then the HTTP API (created on the first deploy) serves the
     * alias, then the reserved concurrency follows maxInstances(). When the API or the concurrency fails, live goes
     * back to the version it served.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function releaseEventWeb(AppConfig $config, PreparedDeploy $prepared, callable $step): DeployResult
    {
        $this->claimEventWeb($config, $step);
        $name = $config->webFunctionName();
        $functions = $this->eventWebFunction();
        $step('deploy.step_traffic', ['revision' => $prepared->revisionId]);
        $functions->function()->point($name, $prepared->revisionId);
        try {
            $this->removeOtherWebApi($config, $step);
            $api = $this->webGateway($config)->ensure($config, $this->webAliasArn($config), self::tags($config));
            if ($api['created']) {
                // rollback() deletes it when this first deploy fails its verification.
                $this->createdApis[$name] = true;
            }
            $url = WebGateway::url($api['endpoint']);
            $step('deploy.step_web_gateway', ['url' => $url]);
            $functions->checks()->concurrency($name, $config->maxInstances);
        } catch (\Throwable $e) {
            // Nothing unverified stays public: as after a failed verification, live goes back, or the API this
            // first deploy created goes. Best effort: the release's own error is the one reported.
            try {
                $this->undoEventWeb($config, $prepared->previousRevisionId, $step);
            } catch (\Throwable $undo) {
                $error = self::errorText($undo);
                $step('deploy.web_undo_failed', ['function' => $name, 'error' => $prepared->originSecret === null ? $error : self::redact($error, $prepared->originSecret)]);
            }
            throw $e;
        }

        return new DeployResult(
            self::webAddress($url),
            $prepared->revisionId,
            $prepared->previousRevisionId,
            $prepared->bucket,
            $prepared->key,
            [],
            $prepared->consoleVersion,
            $prepared->previousConsoleVersion,
            $prepared->workerVersions,
            $prepared->httpVersions,
            web: ['mode' => WebConfig::EVENT, 'function' => $name, 'url' => $url],
            originSecret: $prepared->originSecret,
        );
    }

    /**
     * Event mode: live back to $previous, or without one (a first deploy) the HTTP API this deployer created is
     * deleted (step deploy.web_api_removed), then the live alias, and the function stays without traffic.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function undoEventWeb(AppConfig $config, ?string $previous, callable $step): void
    {
        $name = $config->webFunctionName();
        if ($previous !== null) {
            $this->eventWebFunction()->function()->point($name, $previous);
            return;
        }
        try {
            if (isset($this->createdApis[$name])) {
                $this->webGateway($config)->delete($config);
                unset($this->createdApis[$name]);
                $step('deploy.web_api_removed', ['function' => $name]);
            }
        } finally {
            // No live alias before this deploy: none after it either, so the next deploy is a first deploy again and
            // never rolls back to this unverified version, even when the API could not be deleted.
            try {
                $this->aws->lambda()->deleteAlias(['FunctionName' => $name, 'Name' => LambdaFunction::ALIAS]);
            } catch (\Aws\Lambda\Exception\LambdaException $e) {
                if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                    throw $e;
                }
            }
        }
    }

    /**
     * Runs $deploy with the origin secret kept out of what fails: an AWS error that echoes the variables (Lambda's
     * 4 KB environment limit does) becomes deploy.web_update_failed with the value replaced, and a DeployException's
     * params lose it too. Neither keeps the original exception, which carries it.
     *
     * @template T
     * @param Closure(): T $deploy
     * @return T
     */
    private static function withoutSecret(string $secret, string $function, Closure $deploy): mixed
    {
        try {
            return $deploy();
        } catch (AwsException $e) {
            $message = self::awsError($e);
            if (! str_contains($message . $e->getMessage(), $secret)) {
                throw $e;
            }
            throw DeployException::make('deploy.web_update_failed', ['function' => $function, 'reason' => self::redact($message, $secret)]);
        } catch (DeployException $e) {
            if (! str_contains(json_encode($e->params) ?: '', $secret) && ! str_contains($e->getMessage(), $secret)) {
                throw $e;
            }
            throw DeployException::make($e->key, array_map(fn (string|int $value) => is_string($value) ? self::redact($value, $secret) : $value, $e->params));
        }
    }

    private static function redact(string $text, string $secret): string
    {
        return str_replace($secret, '(hidden)', $text);
    }

    public function warm(AppConfig $config, DeployResult $result, Closure $onStep): void
    {
        if (! $config->web->isEvent()) {
            return;
        }
        $this->claimEventWeb($config, $onStep);
        $rule = $this->warmRule();
        $minutes = $config->web->warm;
        if ($minutes === false) {
            // Checked as this environment's in checkOwnership() (or claimEventWeb()).
            if ($rule->find($config) !== null) {
                $rule->delete($config);
            }
            return;
        }
        $onStep('deploy.step_web_warm', ['minutes' => $minutes]);
        $rule->put($config, $this->webAliasArn($config), $minutes, self::tags($config));
    }

    public function prune(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): void
    {
        $step = $onStep ?? static function (string $key, array $params = []): void {};
        if ($prepared->consoleVersion !== null) {
            try {
                // The live alias is read again right before deleting: it may have moved since prepare().
                $this->consoleFunction()->pruneVersions(
                    $config->consoleFunctionName(),
                    self::KEEP_CONSOLE_VERSIONS,
                    array_values(array_filter([$prepared->previousConsoleVersion, $prepared->consoleVersion])),
                );
            } catch (AwsException $e) {
                $step('deploy.prune_versions_failed', ['function' => $config->consoleFunctionName(), 'error' => self::awsError($e)]);
            }
        }
        foreach ($prepared->workerVersions as $queue => $versions) {
            $name = $config->workerFunctionName($queue);
            try {
                $this->workerFunctions()->function()->pruneVersions(
                    $name,
                    self::KEEP_CONSOLE_VERSIONS,
                    array_values(array_filter([$versions['previous'], $versions['version']])),
                );
            } catch (AwsException $e) {
                $step('deploy.prune_versions_failed', ['function' => $name, 'error' => self::awsError($e)]);
            }
        }
        if ($config->web->isEvent()) {
            $name = $config->webFunctionName();
            try {
                $this->eventWebFunction()->function()->pruneVersions($name, self::KEEP_CONSOLE_VERSIONS, array_values(array_filter([$prepared->previousRevisionId, $prepared->revisionId])));
            } catch (AwsException $e) {
                $step('deploy.prune_versions_failed', ['function' => $name, 'error' => self::awsError($e)]);
            }
            // Verified: the public/ files neither this deploy nor the one before uses go.
            $assets = $this->assets[$name] ?? null;
            if ($assets !== null) {
                try {
                    (new AssetsBucket($this->aws->s3()))->prune($assets['bucket'], $assets['keys']);
                } catch (AwsException | DeployException $e) {
                    $step('deploy.web_assets_prune_failed', ['bucket' => $assets['bucket'], 'error' => self::errorText($e)]);
                }
            }
        }
        foreach ($prepared->httpVersions as $name => $versions) {
            $function = $config->httpFunctionName((string) $name);
            try {
                $this->httpFunctions()->function()->pruneVersions(
                    $function,
                    self::KEEP_CONSOLE_VERSIONS,
                    array_values(array_filter([$versions['previous'], $versions['version']])),
                );
            } catch (AwsException $e) {
                $step('deploy.prune_versions_failed', ['function' => $function, 'error' => self::awsError($e)]);
            }
        }
        try {
            // Web and console zips are pruned apart: console zips never count towards the web zips kept.
            $codeBucket = new CodeBucket($this->aws->s3());
            $codeBucket->prune($prepared->bucket, self::prefix($config), self::KEEP_PACKAGES, [$prepared->key], self::consolePrefix($config));
            if ($prepared->consoleKey !== null) {
                $codeBucket->prune($prepared->bucket, self::consolePrefix($config), self::KEEP_PACKAGES, [$prepared->consoleKey]);
            }
            if ($prepared->variablesKey !== null) {
                (new VariableBundle($this->aws->s3()))->prune($config, $prepared->bucket, $prepared->variablesKey);
            }
        } catch (AwsException $e) {
            $step('deploy.prune_packages_failed', ['bucket' => $prepared->bucket, 'error' => self::awsError($e)]);
        }
        // A process app uses no FrankenPHP binary: the account-wide clean-up is left to the PHP deploys.
        if (! $config->isProcess()) {
            try {
                // Shared by every Arco app of the account and region: a binary goes only when no published
                // version of any Arco function references it (each can be rolled back to). This deploy's own
                // binary is kept outright: the tag listing may not show a function created seconds ago.
                $aws = $this->aws;
                (new RuntimeBinaries($aws->taggingApi(), $aws->lambda(), $aws->s3()))
                    ->prune($prepared->bucket, (new \DateTimeImmutable())->setTimestamp((int) $this->sleeper->now()), $prepared->binaryKey === null ? [] : [$prepared->binaryKey]);
            } catch (\Exception $e) {
                $step('deploy.prune_runtime_failed', ['bucket' => $prepared->bucket, 'error' => $e instanceof AwsException ? self::awsError($e) : $e->getMessage()]);
            }
        }
        if ($prepared->leftVpc) {
            // Before the next deploy drops the ENI statements from the execution role, which Lambda needs to delete them.
            $this->retireVpcVersions($config, array_map(fn (QueueConfig $queue) => $queue->name, $config->queues), $step);
        }
        if ($prepared->leftoverConnector && isset($this->switchPending[$config->functionName()])) {
            // A switch to event mode that did not finish: the Web Function still pins the connector, and edges may still
            // reach it. The next deploy finds both again.
        } elseif ($prepared->leftoverConnector) {
            // The new revision is verified and serves without the connector: it goes, then its operator role.
            $this->removeConnector($config, 'deploy.', $step);
        } elseif (RevisionFactory::usesVpc($config) && ! $config->web->isEvent()) {
            $this->networkConnectors()->pruneVersions($config, $prepared->keepConnectorVersions, $step);
        }
        if ($prepared->releaseEndpoints !== []) {
            $this->releaseEndpoints($config, $prepared, $step);
        }
        if ($config->domains !== [] || $prepared->cdnKeyLeft) {
            $this->pruneCdn($config, $prepared, $step);
        }
    }

    /**
     * After a verified deploy whose functions no longer reference what goes: the buckets of storages no longer served
     * through the domain lose the CloudFront statement the deployer wrote itself (the resources stack drops its own),
     * and with no storage served at all, the key group (the stack update dropped the behaviors that used it), its
     * keys and the parameter go. They stay, with a warning, while a live alias may still serve a version that signs
     * with them, or while a distribution domain() left behind still routes to them; the next deploy tries again.
     * Only for an environment that has a key group; a failure is a warning.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function pruneCdn(AppConfig $config, PreparedDeploy $prepared, callable $step): void
    {
        $keys = $this->cdnKeys();
        $group = StorageCdnKeys::groupName($config);
        $cdn = $config->cdnStorage() !== [];
        if (! $cdn) {
            try {
                if ($keys->keyGroupId($config) === null && ! $prepared->cdnKeyLeft) {
                    return;
                }
            } catch (DeployException) {
                // Another environment's group under this name (checked at every deploy with cdn): never touched.
                return;
            } catch (\Throwable $e) {
                // A profile that never used cdn may lack the CloudFront key permissions: nothing of it to clean up.
                if (! ($e instanceof AwsException && self::isAccessDenied($e))) {
                    $step('deploy.cdn_keys_remove_failed', ['group' => $group, 'error' => self::errorText($e)]);
                }
                return;
            }
        }
        foreach (ResourcesStack::createdStorage($config) as $storage) {
            if ($storage->cdn !== null) {
                continue;
            }
            $bucket = $storage->bucketName($config);
            try {
                if (StorageBucketPolicy::reconcile($this->aws->s3(), $bucket, StorageBucketPolicy::statements($config, $storage, null, false))) {
                    $step('deploy.cdn_policy_removed', ['bucket' => $bucket]);
                }
            } catch (\Throwable $e) {
                $step('deploy.cdn_policy_failed', ['bucket' => $bucket, 'error' => self::errorText($e)]);
            }
        }
        if ($cdn) {
            return;
        }
        try {
            // domain() left arco.php: its distribution stays until remove, with the behaviors that trust the group.
            $usedByStack = $config->domains === [] && $this->stackExists($config);
        } catch (\Throwable $e) {
            $step('deploy.cdn_keys_remove_failed', ['group' => $group, 'error' => self::errorText($e)]);
            return;
        }
        if ($prepared->aliasesBehind || $usedByStack) {
            $step('deploy.cdn_keys_kept', ['group' => $group, 'parameter' => StorageCdnKeys::parameterName($config)]);
            return;
        }
        try {
            $keys->remove($config, static function (string $key, array $params) use ($step): void {
                $step($key === 'remove.cdn_keys' ? 'deploy.cdn_keys_removed' : $key, $params);
            });
        } catch (\Throwable $e) {
            $step('deploy.cdn_keys_remove_failed', ['group' => $group, 'error' => self::errorText($e)]);
        }
    }

    /**
     * remove: the key group, its keys and the parameter, once nothing uses them. A profile without the CloudFront key
     * permissions never made a group; a parameter left by it is named by the leftovers check.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeCdnKeys(AppConfig $config, callable $step): void
    {
        try {
            $this->cdnKeys()->remove($config, $step);
        } catch (\Throwable $e) {
            if ($e instanceof AwsException && self::isAccessDenied($e)) {
                return;
            }
            if ($config->cdnStorage() !== []) {
                throw $e;
            }
            // Without cdn this is only a look for a leftover: it never fails the remove of an app that may never have
            // used it (throttling, a foreign group, an emulator without key groups). A real leftover parameter is
            // still named by the leftovers check.
            $step('remove.cdn_keys_failed', ['error' => self::errorText($e)]);
        }
    }

    /**
     * After a verified deploy: releases the gateway endpoints the environment stopped using, then records only the ones
     * it keeps. When a release failed, the record stays as it is, so the next deploy tries again.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function releaseEndpoints(AppConfig $config, PreparedDeploy $prepared, callable $step): void
    {
        if (! $this->gatewayEndpoints($config)->release($config, $prepared->releaseEndpoints, $step, 'deploy.')) {
            return;
        }
        $function = $config->functionName();
        try {
            $web = (new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->get($function);
        } catch (AwsException $e) {
            $step('deploy.endpoint_record_failed', ['function' => $function, 'error' => self::awsError($e), 'permission' => 'lambda:GetWebFunction']);
            return;
        }
        if ($web !== null) {
            $this->writeEndpointRecord($function, WebFunctions::text($web['functionArn'] ?? null), $prepared->keepEndpoints, $step);
        }
    }

    /**
     * The console and worker functions with a version still in a VPC (classic VpcConfig, $LATEST included).
     *
     * @param list<string> $queues queue names
     * @param list<string> $http http() names
     * @param bool $eventWeb include event web mode's web function in function mode (its leftovers, at remove)
     * @return array<string, array<string, array{subnets: list<string>, groups: list<string>}>> the VPC versions by function name
     * @throws AwsException a refused or failed listing
     */
    private function vpcVersions(AppConfig $config, array $queues, array $http = [], bool $eventWeb = false): array
    {
        $function = new LambdaFunction($this->aws->lambda(), $this->sleeper);
        $found = [];
        // Event web mode: the web function is a classic function that runs in the VPC like the console.
        $web = $config->web->isEvent() || $eventWeb ? [$config->webFunctionName()] : [];
        foreach ([$config->consoleFunctionName(), ...array_map(fn (string $queue) => $config->workerFunctionName($queue), $queues), ...array_map(fn (string $name) => $config->httpFunctionName($name), $http), ...$web] as $name) {
            $versions = $function->vpcVersions($name);
            if ($versions !== []) {
                $found[$name] = $versions;
            }
        }
        return $found;
    }

    /**
     * The subnets and security groups the environment's console and workers ran with: those of vpc(), of their
     * versions still in a VPC and of the connector (a console or worker already deleted used the same).
     *
     * @param array<string, array<string, array{subnets: list<string>, groups: list<string>}>> $versions from vpcVersions()
     * @return list<array{subnets: list<string>, groups: list<string>}> groups sorted
     */
    private function vpcNetworks(AppConfig $config, array $versions): array
    {
        $networks = [];
        $add = function (array $subnets, array $groups) use (&$networks): void {
            $subnets = array_values(array_filter($subnets, 'is_string'));
            $groups = array_values(array_filter($groups, 'is_string'));
            sort($subnets);
            sort($groups);
            if ($subnets !== []) {
                $networks[json_encode([$subnets, $groups])] = ['subnets' => $subnets, 'groups' => $groups];
            }
        };
        if ($config->vpc !== null) {
            $add($config->vpc->subnets, $config->vpc->securityGroups);
        }
        foreach ($versions as $byVersion) {
            foreach ($byVersion as $network) {
                $add($network['subnets'], $network['groups']);
            }
        }
        try {
            $connector = $this->networkConnectors()->find($config);
            $configuration = is_array($connector['Configuration'] ?? null) ? $connector['Configuration'] : [];
            $egress = $configuration['VpcEgressConfiguration'] ?? null;
            if (is_array($egress)) {
                $add(is_array($egress['SubnetIds'] ?? null) ? $egress['SubnetIds'] : [], is_array($egress['SecurityGroupIds'] ?? null) ? $egress['SecurityGroupIds'] : []);
            }
        } catch (DeployException|AwsException) {
            // A foreign or unreadable connector adds nothing: vpc() and the versions still say where they ran.
        }
        return array_values($networks);
    }

    /**
     * Whether the execution role keeps its ENI statements in a deploy out of the VPC: its arco:vpc-left tag says the
     * environment left less than a day ago and Lambda has not deleted every network interface named after the console
     * or a worker yet (one DescribeNetworkInterfaces call). An unreadable listing keeps them. No tag, no call.
     *
     * @param array<mixed> $roleTags the execution role's tags by key, from the GetRole the role update made
     * @param callable(string, array<string, string|int>): void $step
     */
    private function interfacesMayRemain(AppConfig $config, array $roleTags, callable $step): bool
    {
        $left = ExecutionRole::leftVpcAt($roleTags);
        if ($left === null || $this->sleeper->now() - $left >= self::VPC_LEFT_WINDOW_SECONDS || ! RevisionFactory::servesNetworkConnectors()) {
            return false;
        }
        $role = ExecutionRole::roleName($config);
        try {
            $interfaces = (new VpcInterfaces($this->aws->ec2(), $this->aws->lambda(), $this->sleeper))->named($config);
        } catch (AwsException $e) {
            $step('deploy.vpc_access_unchecked', ['role' => $role, 'functions' => VpcInterfaces::functions($config), 'error' => self::awsError($e)]);
            return true;
        }
        if ($interfaces === []) {
            return false;
        }
        $step('deploy.vpc_access_kept', ['role' => $role, 'interfaces' => implode(' ', $interfaces)]);
        return true;
    }

    /**
     * After a verified deploy out of the VPC: deletes the console and worker versions still in it (never the one a
     * live alias points to, nor $LATEST, which already left). Those versions are no rollback target any more: the
     * connector goes in the same prune. Lambda then deletes their network interfaces (also those of a console or
     * worker this deploy deleted) in the background, with the execution role's ENI statements: the role is tagged
     * arco:vpc-left, so the next deploys keep them while an interface is left (interfacesMayRemain()). When the tag
     * cannot be written, this deploy waits for the interfaces instead. A failure or a timeout is a warning.
     *
     * @param list<string> $queues queue names
     * @param callable(string, array<string, string|int>): void $step
     */
    private function retireVpcVersions(AppConfig $config, array $queues, callable $step): void
    {
        try {
            $function = new LambdaFunction($this->aws->lambda(), $this->sleeper);
            $found = $this->vpcVersions($config, $queues, array_map(fn (HttpConfig $http) => $http->name, $config->http));
            $networks = $this->vpcNetworks($config, $found);
            foreach ($found as $name => $versions) {
                $live = $function->liveVersion($name);
                foreach (array_keys($versions) as $version) {
                    $version = (string) $version;
                    if ($version !== '$LATEST' && $version !== $live) {
                        $function->deleteVersion($name, $version);
                    }
                }
            }
            if ($networks === []) {
                return;
            }
            if ($config->role !== null) {
                // Arco never edits the policy of the user's role: its ENI permissions stay as they are.
                $step('deploy.vpc_interfaces_background', ['functions' => VpcInterfaces::functions($config), 'role' => $config->role]);
                return;
            }
            $role = ExecutionRole::roleName($config);
            try {
                (new ExecutionRole($this->aws->iam()))->markLeftVpc($role, (int) $this->sleeper->now());
            } catch (AwsException $e) {
                $step('deploy.tags_not_added', ['resource' => $role, 'error' => (string) $e->getAwsErrorCode()]);
                $this->waitInterfaces($config, $networks, 'deploy.', $step);
                return;
            }
            $step('deploy.vpc_interfaces_background', ['functions' => VpcInterfaces::functions($config), 'role' => $role]);
        } catch (AwsException $e) {
            $step('deploy.vpc_interfaces_failed', ['functions' => VpcInterfaces::functions($config), 'region' => (string) $config->region, 'error' => self::awsError($e)]);
        }
    }

    /**
     * Waits until Lambda has deleted the network interfaces of the environment's console and workers. Whether they
     * are gone; one still there at the deadline is a warning ({$prefix}vpc_interfaces_pending).
     *
     * @param list<array{subnets: list<string>, groups: list<string>}> $networks from vpcNetworks()
     * @param 'deploy.'|'remove.' $prefix
     * @param callable(string, array<string, string|int>): void $step
     * @throws AwsException a refused or failed lookup
     */
    private function waitInterfaces(AppConfig $config, array $networks, string $prefix, callable $step): bool
    {
        if ($networks === []) {
            return true;
        }
        $step($prefix . 'step_vpc_interfaces', ['functions' => VpcInterfaces::functions($config)]);
        $left = (new VpcInterfaces($this->aws->ec2(), $this->aws->lambda(), $this->sleeper))->waitGone($config, $networks);
        if ($left === []) {
            return true;
        }
        $step($prefix . 'vpc_interfaces_pending', ['interfaces' => implode(' ', $left), 'region' => (string) $config->region,
            'role' => ExecutionRole::roleName($config)]);
        return false;
    }

    private function networkConnectors(): NetworkConnectors
    {
        return new NetworkConnectors($this->aws->lambdaCore(), new ExecutionRole($this->aws->iam()), $this->aws->accountId(), $this->sleeper);
    }

    /**
     * Whether the environment's connector is Arco's and, with $versionArn, whether that version is one of its own.
     * Another owner's connector with the name is a warning ({$prefix}network_foreign_kept): Arco leaves it alone.
     *
     * @param 'deploy.'|'remove.' $prefix
     * @param callable(string, array<string, string|int>): void $step
     */
    private function ownConnector(AppConfig $config, ?string $versionArn, string $prefix, callable $step): bool
    {
        try {
            $connector = $this->networkConnectors()->find($config);
        } catch (DeployException $e) {
            if ($e->key !== 'deploy.network_foreign') {
                throw $e;
            }
            $step($prefix . 'network_foreign_kept', $e->params);
            return false;
        }
        return $connector !== null && ($versionArn === null || NetworkConnectors::pins($connector, $versionArn));
    }

    /**
     * Deletes the connector (until it is gone) and its operator role. A failure is a warning with the commands
     * that finish the job by hand ({$prefix}network_cleanup_failed / remove.network_failed): nothing tries again.
     *
     * @param 'deploy.'|'remove.' $prefix
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeConnector(AppConfig $config, string $prefix, callable $step): void
    {
        $failed = fn (string $error) => $step($prefix === 'deploy.' ? 'deploy.network_cleanup_failed' : 'remove.network_failed', [
            'connector' => $config->functionName(),
            'role' => NetworkConnectors::operatorRoleName($config),
            'region' => (string) $config->region,
            'error' => $error,
        ]);
        try {
            if ($prefix === 'deploy.' && ! $this->ownConnector($config, null, $prefix, $step)) {
                return;
            }
            if ($prefix === 'remove.') {
                $step('remove.step_network', ['connector' => $config->functionName()]);
            }
            $this->networkConnectors()->delete($config, $step);
        } catch (AwsException $e) {
            $failed(trim((string) $e->getAwsErrorCode() . ' ' . (string) $e->getAwsErrorMessage()));
        } catch (DeployException $e) {
            $failed((string) ($e->params['reason'] ?? $e->params['code'] ?? $e->key));
        }
    }

    private static function awsError(AwsException $e): string
    {
        $message = $e->getAwsErrorMessage();
        return is_string($message) && $message !== '' ? $message : $e->getMessage();
    }

    public function activateConsole(AppConfig $config, string $version): void
    {
        $this->consoleFunction()->point($config->consoleFunctionName(), $version);
    }

    public function rollback(AppConfig $config, ?string $revisionId, ?string $consoleVersion = null, array $workerVersions = [], ?callable $onStep = null): void
    {
        if ($config->web->isEvent()) {
            $this->undoEventWeb($config, $revisionId, $onStep ?? static function (string $key, array $params = []): void {});
        } elseif ($revisionId !== null) {
            $web = new WebFunctions($this->aws->lambdaWeb(), $this->sleeper);
            $current = $web->waitEndpoint($config->functionName());
            $web->route($config->functionName(), $revisionId, $config, self::routedAuth($config, $current));
            $web->waitEndpoint($config->functionName(), 600, $revisionId);
        }
        if ($consoleVersion !== null) {
            $this->consoleFunction()->point($config->consoleFunctionName(), $consoleVersion);
        }
        foreach ($workerVersions as $queue => $version) {
            // Only the alias moves back: the event source mapping follows it.
            $this->workerFunctions()->function()->point($config->workerFunctionName((string) $queue), $version);
        }
    }

    public function syncWorkers(AppConfig $config, array $workerVersions, Closure $onStep): void
    {
        $workers = $this->workerFunctions();
        $failed = static fn (string $queue, string $function, \Throwable $e) => $onStep('deploy.worker_failed', ['queue' => $queue, 'function' => $function, 'error' => self::errorText($e)]);
        foreach ($config->queues as $queue) {
            $version = $workerVersions[$queue->name]['version'] ?? null;
            if ($version === null) {
                continue;
            }
            try {
                $workers->activate($config, $queue, $version, $onStep);
            } catch (\Throwable $e) {
                $failed($queue->name, $config->workerFunctionName($queue->name), $e);
            }
        }

        // Workers of queues that left arco.php. Without queues in arco.php, the lookup is only worth a
        // warning when the profile may read functions: profiles that never used queues stay quiet.
        $kept = array_map(static fn (QueueConfig $queue): string => $queue->name, $config->queues);
        try {
            $stale = array_values(array_diff($workers->existing($config, self::tags($config)), $kept));
        } catch (\Throwable $e) {
            // Nothing to clean up is the common case: an app without queues never hears about a failed lookup.
            if ($config->queues !== []) {
                $onStep('deploy.worker_scan_failed', ['error' => self::errorText($e)]);
            }
            return;
        }
        foreach ($stale as $queue) {
            try {
                $workers->remove($config, $queue);
                $onStep('deploy.worker_removed', ['queue' => $queue, 'function' => $config->workerFunctionName($queue)]);
            } catch (\Throwable $e) {
                $failed($queue, $config->workerFunctionName($queue), $e);
            }
        }
    }

    public function syncHttp(AppConfig $config, array $httpVersions, Closure $onStep): array
    {
        $functions = $this->httpFunctions();
        $live = [];
        $this->clearHttpState();
        // Read before anything changes: which functions were behind the domain, and which distributions exist.
        $this->httpBefore($config, $onStep);
        $arns = $config->httpViaDomain() === [] ? [] : $this->distributionArns($config);
        foreach ($config->http as $http) {
            $versions = $httpVersions[$http->name] ?? null;
            if ($versions === null) {
                continue;
            }
            $function = $config->httpFunctionName($http->name);
            try {
                // A function going back to via: 'url' is made public here (NONE, public statements) before its check.
                $url = $functions->activate($config, $http, $versions['version'], $versions['previous'], $onStep, $http->viaDomain() ? $arns : []);
            } catch (\Throwable $e) {
                // activate() already reported deploy.http_failed; its clean-up failed too, and the others still get their turn.
                $onStep('deploy.http_cleanup_failed', ['name' => $http->name, 'function' => $function, 'error' => self::errorText($e)]);
                continue;
            }
            if ($url !== null) {
                $live[$http->name] = ['function' => $function, 'url' => $url];
                if (! $http->viaDomain() && $functions->wasViaDomain($function)) {
                    // Back on via: 'url' and public again: its CloudFront statements go once the stack stopped routing
                    // to it; without domain() there is no stack, so at once.
                    if ($config->domains === []) {
                        $this->unlinkHttp($config, $http->name, $onStep);
                    } else {
                        $this->httpUnlink[] = $http->name;
                    }
                }
            }
        }

        // HTTP functions of entries that left arco.php. Without entries in arco.php the lookup is only worth a
        // warning when it matters: apps that never used http() stay quiet.
        $kept = array_map(static fn (HttpConfig $http): string => $http->name, $config->http);
        try {
            $stale = array_values(array_diff($functions->existing($config, self::tags($config)), $kept));
        } catch (\Throwable $e) {
            if ($config->http !== []) {
                $onStep('deploy.http_scan_failed', ['error' => self::errorText($e)]);
            }
            return $live;
        }
        if ($config->domains !== []) {
            // The domain stack may still route to one whose URL is AWS_IAM (it was via: 'domain'; one that cannot be
            // read counts as one): those go after attachDomains(). A public one is deleted now, as without domain().
            $now = [];
            foreach ($stale as $name) {
                try {
                    $current = $functions->urlAuth($config->httpFunctionName($name));
                } catch (\Throwable) {
                    $this->httpStale[] = $name;
                    continue;
                }
                if ($current !== null && $current['auth'] === 'AWS_IAM') {
                    $this->httpStale[] = $name;
                } else {
                    $now[] = $name;
                }
            }
            $stale = $now;
        }
        $this->removeStaleHttp($config, $stale, $onStep);
        return $live;
    }

    private function clearHttpState(): void
    {
        $this->httpBefore = null;
        $this->httpUnlink = [];
        $this->httpStale = [];
    }

    /** @param callable(string, array<string, string|int>): void $step */
    private function unlinkHttp(AppConfig $config, string $name, callable $step): void
    {
        try {
            $this->httpFunctions()->unlinkCloudFront($config, $name);
            $step('deploy.http_unlinked', ['name' => $name, 'function' => $config->httpFunctionName($name)]);
        } catch (\Throwable $e) {
            $step('deploy.http_link_failed', ['name' => $name, 'function' => $config->httpFunctionName($name), 'error' => self::errorText($e)]);
        }
    }

    /**
     * @param list<string> $names
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    private function removeStaleHttp(AppConfig $config, array $names, Closure $onStep): void
    {
        $functions = $this->httpFunctions();
        foreach ($names as $name) {
            $function = $config->httpFunctionName($name);
            try {
                $functions->remove($config, $name);
                $onStep('deploy.http_removed', ['name' => $name, 'function' => $function]);
            } catch (\Throwable $e) {
                $onStep('deploy.http_remove_failed', ['name' => $name, 'function' => $function, 'error' => self::errorText($e)]);
            }
        }
    }

    /**
     * The live Function URL and auth type of each HTTP function of the config, by function name. Read once, before
     * the deploy changes any of them; only with domain() (an environment without one has nothing behind CloudFront).
     * A function whose URL cannot be read is reported (a warning) and left out: it is never routed through the domain.
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return array<string, array{url: string, auth: string}>
     */
    private function httpBefore(AppConfig $config, callable $step): array
    {
        if ($this->httpBefore !== null) {
            return $this->httpBefore;
        }
        $before = [];
        if ($config->domains !== []) {
            $functions = $this->httpFunctions();
            foreach ($config->http as $http) {
                $name = $config->httpFunctionName($http->name);
                try {
                    $current = $functions->urlAuth($name);
                } catch (\Throwable $e) {
                    $step('deploy.http_url_unreadable', ['name' => $http->name, 'function' => $name, 'error' => self::errorText($e)]);
                    continue;
                }
                if ($current !== null) {
                    $before[$name] = $current;
                }
            }
        }
        return $this->httpBefore = $before;
    }

    /**
     * The ARNs of the distributions of this environment's stacks (domain(), and tenantDomains() with its own), read
     * from their DistributionId outputs; none for a stack that does not exist yet (CustomDomains::deploy() links
     * the function once the stack is complete).
     *
     * @return list<string>
     */
    private function distributionArns(AppConfig $config): array
    {
        $stacks = new Stacks($this->aws->cloudFormation(), $this->sleeper);
        $names = $config->domains === [] ? [] : [DomainStack::stackName($config)];
        if ($config->tenantDomainTarget !== null) {
            $names[] = TenantDomainStack::stackName($config);
        }
        $arns = [];
        foreach ($names as $name) {
            $stack = $stacks->describe($name);
            if ($stack === null || ! self::ownsStack($stack, $config) || in_array($stack['status'], Stacks::EMPTY, true)) {
                continue;
            }
            $id = $stack['outputs']['DistributionId'] ?? '';
            if ($id !== '') {
                $arns[] = $this->distributionArn($config, $id);
            }
        }
        return $arns;
    }

    private function distributionArn(AppConfig $config, string $distributionId): string
    {
        return 'arn:' . Partition::of($config->region ?? '') . ':cloudfront::' . ($config->account ?? $this->aws->accountId()) . ':distribution/' . $distributionId;
    }

    /**
     * The origins and behaviors the stacks keep: the via: 'domain' functions that passed this deploy's check, and any
     * function of the config whose URL was AWS_IAM before the deploy and that is not live as public in this deploy (a
     * via: 'domain' function that failed its check, or one switched back to 'url' that failed it): their IAM URL still
     * works and their routes stay. A function without a working URL is never routed to.
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return array{list<StackOrigin>, list<StackRoute>, list<HttpConfig>} origins, routes, and the functions they belong to
     */
    private function httpStack(AppConfig $config, DeployResult $result, callable $step): array
    {
        $before = $this->httpBefore($config, $step);
        $urls = [];
        $included = [];
        foreach ($config->http as $http) {
            $function = $config->httpFunctionName($http->name);
            $live = $result->http[$http->name]['url'] ?? null;
            $kept = ($before[$function]['auth'] ?? null) === 'AWS_IAM' ? $before[$function]['url'] : null;
            $url = $http->viaDomain() ? ($live ?? $kept) : ($live === null ? $kept : null);
            $host = $url === null ? null : parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $urls[$http->name] = $host;
                $included[] = $http;
            }
        }
        [$origins, $routes] = DomainStack::httpOrigins($config, $urls, $included);
        return [$origins, $routes, $included];
    }

    /**
     * The host of $url with its port when it has one. AWS hands out https://<id>.execute-api.<region>.amazonaws.com
     * (no port); an emulator may hand out http://<id>.execute-api.<region>.localhost.floci.io:4566, which must keep it.
     */
    private static function authority(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        return is_int($port) ? "$host:$port" : $host;
    }

    private static function errorText(\Throwable $e): string
    {
        $message = $e instanceof AwsException ? $e->getAwsErrorMessage() : null;
        return is_string($message) && $message !== '' ? $message : $e->getMessage();
    }

    public function attachDomains(AppConfig $config, DeployResult $result, array $cachedPaths, ?callable $onStep = null, string $healthPath = '/up'): DeployResult
    {
        if ($config->domains === []) {
            // tenantDomains() needs domain() (validation.tenant_domain_requires_domain): nothing to attach either.
            return $result;
        }
        $step = $onStep ?? static function (string $key, array $params = []): void {};
        if ($config->web->isEvent()) {
            try {
                $result = $this->attachEventDomains($config, $result, $step);
                // No via: 'domain' route in event mode: this only drops the CloudFront statements and the functions the stack no longer routes to.
                $this->finishHttp($config, [], $step);
                return $result;
            } finally {
                $this->clearHttpState();
            }
        }
        // The functions behind the domain are linked to each distribution the moment it exists (a new environment
        // has none when they are activated), before DNS points at it.
        try {
            [$origins, $routes, $included] = $this->httpStack($config, $result, $step);
            $link = $included === [] ? null : function (string $distributionId) use ($config, $included, $step): void {
                foreach ($included as $http) {
                    // A function that cannot be linked is a warning (the stack is built, the Web Function must still be protected).
                    try {
                        if ($this->httpFunctions()->linkCloudFront($config, $http, [$this->distributionArn($config, $distributionId)])) {
                            $step('deploy.http_linked', ['name' => $http->name, 'function' => $config->httpFunctionName($http->name)]);
                        }
                    } catch (\Throwable $e) {
                        $step('deploy.http_link_failed', ['name' => $http->name, 'function' => $config->httpFunctionName($http->name), 'error' => self::errorText($e)]);
                    }
                }
            };
            $result = $this->attachStacks($config, $result, $cachedPaths, $step, $healthPath, $origins, $routes, $link, $this->storageStack($config));
            // Only now, with the stacks routing to the functions that work and no longer to the ones that left:
            $this->finishHttp($config, $included, $step);
            return $result;
        } finally {
            // Whatever happened, the next deploy starts from what it reads itself.
            $this->clearHttpState();
        }
    }

    /**
     * What follows the stack update(s): the CloudFront statements match the distributions that exist; a function back
     * on via: 'url' loses them (the URL is public again, so nothing routed through CloudFront breaks); the functions
     * of entries that left arco.php are deleted. A failure is a warning: the stacks are already as configured.
     *
     * @param list<HttpConfig> $included the via: 'domain' functions the stacks route to
     * @param callable(string, array<string, string|int>): void $step
     */
    private function finishHttp(AppConfig $config, array $included, callable $step): void
    {
        $functions = $this->httpFunctions();
        if ($included !== []) {
            $arns = $this->distributionArns($config);
            foreach ($included as $http) {
                try {
                    if ($functions->reconcileCloudFront($config, $http, $arns)) {
                        $step('deploy.http_linked', ['name' => $http->name, 'function' => $config->httpFunctionName($http->name)]);
                    }
                } catch (\Throwable $e) {
                    $step('deploy.http_link_failed', ['name' => $http->name, 'function' => $config->httpFunctionName($http->name), 'error' => self::errorText($e)]);
                }
            }
        }
        foreach ($this->httpUnlink as $name) {
            $this->unlinkHttp($config, $name, $step);
        }
        $this->httpUnlink = [];
        $stale = $this->httpStale;
        $this->httpStale = [];
        $this->removeStaleHttp($config, $stale, Closure::fromCallable($step));
    }

    /**
     * @param list<string> $cachedPaths
     * @param list<StackOrigin> $origins
     * @param list<StackRoute> $routes
     * @param (Closure(string): void)|null $link runs with a distribution id once its stack is complete, before DNS
     * @param array{list<StackOrigin>, list<StackRoute>} $storage the storages served through the domain (cdn): the
     *     main distribution only, never the tenant one
     * @param callable(string, array<string, string|int>): void $step
     */
    private function attachStacks(AppConfig $config, DeployResult $result, array $cachedPaths, callable $step, string $healthPath, array $origins, array $routes, ?Closure $link, array $storage = [[], []]): DeployResult
    {
        $tenants = $config->tenantDomainTarget === null ? null : $this->tenantDomains($config);
        [$storageOrigins, $storageRoutes] = $storage;
        $mainOrigins = [...$origins, ...$storageOrigins];
        $mainRoutes = [...$routes, ...$storageRoutes];
        if (! RevisionFactory::protectsEndpoint($config)) {
            // An emulator endpoint (AWS_ENDPOINT_URL): no origin access control, no policy, the configured auth.
            $step('deploy.endpoint_unprotected_emulator', ['function' => $config->functionName()]);
            $result = $result->withDomains($this->customDomains($config)->deploy($config, $result->domainName, $cachedPaths, self::tags($config), $step,
                $link === null && $config->cdnStorage() === [] ? null : function (string $distributionId, string $distributionDomain) use ($config, $link, $step): void {
                    if ($link !== null) {
                        $link($distributionId);
                    }
                    $this->allowCdn($config, $distributionId, $step);
                }, $mainOrigins, $mainRoutes));
            if ($tenants !== null) {
                $infra = $tenants->deploy($config, $result->domainName, $cachedPaths, self::tags($config), $step, $link, false, $origins, $routes);
                // Last: no tenant can be added before the routing target is verified.
                $this->tenantMediator()->deploy($config, $infra, self::tags($config), $step);
            }
            return $result;
        }
        $access = $this->cloudFrontAccess(new WebFunctions($this->aws->lambdaWeb(), $this->sleeper));
        $domains = $this->customDomains($config)->deploy($config, $result->domainName, $cachedPaths, self::tags($config), $step,
            function (string $distributionId, string $distributionDomain) use ($config, $access, $healthPath, $step, $link): void {
                $access->protect($config, $distributionId, $distributionDomain, $healthPath, $step);
                if ($link !== null) {
                    $link($distributionId);
                }
                $this->allowCdn($config, $distributionId, $step);
            }, $mainOrigins, $mainRoutes);
        // After domain(): the endpoint is IamAuth by now, so the tenant distribution only gains its own statement.
        // The tenant path itself is not checked here (a multi-tenant distribution serves nothing without a tenant).
        if ($tenants !== null) {
            $infra = $tenants->deploy($config, $result->domainName, $cachedPaths, self::tags($config), $step,
                function (string $distributionId) use ($config, $access, $healthPath, $step, $link): void {
                    $access->protectTenant($config, $distributionId, null, $healthPath, $step);
                    if ($link !== null) {
                        $link($distributionId);
                    }
                }, true, $origins, $routes);
            // Last: no tenant can be added before the routing target is verified.
            $this->tenantMediator()->deploy($config, $infra, self::tags($config), $step);
        }
        return $result->withDomains($domains);
    }

    /**
     * Event mode: the distribution's default origin is the API (no access control: CloudFront sends the origin secret
     * in x-arco-origin, which the loop checks), and one cached behavior per top-level entry of public/ goes to the
     * assets bucket, which only Arco's distributions may read (allowed once a stack made one, before DNS). The preset's
     * cached paths are not used: the bucket serves them (two behaviors with one path pattern are refused).
     *
     * With tenantDomains(), the tenant stack's multi-tenant distribution gets the same origins and routes (not the
     * storages served through the domain, which stay the main distribution's), then the mediator is deployed: tenants
     * cannot hang off the standard domain() distribution. The bucket lets both distributions read it.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function attachEventDomains(AppConfig $config, DeployResult $result, callable $step): DeployResult
    {
        $secret = $result->originSecret ?? throw new \LogicException('Event mode with domain() has an origin secret (prepare()).');
        $assets = $this->assets[$config->webFunctionName()] ?? throw new \LogicException('uploadAssets() runs before attachDomains() in event mode.');
        // A REST API's address carries its stage (`<id>.execute-api.<region>.amazonaws.com/live`): CloudFront takes the
        // host as the origin and the stage as its origin path, so the viewer's /foo reaches the API as /live/foo.
        [$apiHost, $apiPath] = self::splitWebAddress($result->domainName);
        $default = new StackOrigin(self::EVENT_WEB_ORIGIN, $apiHost, StackOrigin::NONE, min($config->timeout + 2, 60), [EventWebFunction::ORIGIN_HEADER => $secret], $apiPath);
        $assetRoutes = array_map(static fn (string $path): StackRoute => new StackRoute($path, self::ASSETS_ORIGIN, false, true), AssetsBucket::paths($assets['keys']));
        $assetOrigins = $assetRoutes === [] ? [] : [new StackOrigin(self::ASSETS_ORIGIN, $assets['bucket'] . '.s3.' . $config->region . '.amazonaws.com', StackOrigin::S3, 30)];
        [$storageOrigins, $storageRoutes] = $this->storageStack($config);
        $origins = [...$assetOrigins, ...$storageOrigins];
        $routes = [...$assetRoutes, ...$storageRoutes];
        $tenants = $config->tenantDomainTarget === null ? null : $this->tenantDomains($config);
        // Behind an emulator the S3 origin is not signed (no access control): no policy to write.
        $allow = null;
        if (RevisionFactory::protectsEndpoint($config)) {
            $bucket = new AssetsBucket($this->aws->s3());
            /** @var array<string, true> $readers the ARNs of the distributions that may read the files */
            $readers = [];
            $allow = function (string $distributionId) use (&$readers, $bucket, $assets, $config): void {
                $readers[$this->distributionArn($config, $distributionId)] = true;
                $bucket->allow($assets['bucket'], array_keys($readers));
            };
            // Existing distributions (a switch, a redeploy): their edges send the files to the bucket as soon as each takes
            // the update, so the policy comes first, and names every one of them: a policy for one alone would cut the other
            // off. Their ARNs do not change with the update. A new one: once it exists.
            $stackName = DomainStack::stackName($config);
            $stack = $this->domainStack($config);
            CustomDomains::assertOwned($stack, $stackName, $config);
            $existing = [$stack['outputs']['DistributionId'] ?? null, $this->tenantDistributionId($config)];
            foreach (array_filter($existing, static fn (?string $id): bool => $id !== null && $id !== '') as $id) {
                $readers[$this->distributionArn($config, $id)] = true;
            }
            if ($readers !== []) {
                $bucket->allow($assets['bucket'], array_keys($readers));
            }
        }
        $onDistribution = $allow === null && $config->cdnStorage() === [] ? null : function (string $distributionId) use ($config, $allow, $step): void {
            if ($allow !== null) {
                $allow($distributionId);
            }
            $this->allowCdn($config, $distributionId, $step);
        };
        $domains = $this->customDomains($config)->deploy($config, $apiHost, [], self::tags($config), $step, $onDistribution, $origins, $routes, $default);
        if ($tenants !== null) {
            $infra = $tenants->deploy($config, $apiHost, [], self::tags($config), $step, $allow, RevisionFactory::protectsEndpoint($config), $assetOrigins, $assetRoutes, $default);
            // Last: no tenant can be added before the routing target is verified.
            $this->tenantMediator()->deploy($config, $infra, self::tags($config), $step);
        }
        return $result->withDomains($domains);
    }

    /**
     * The distribution of this environment's own tenant stack, whatever arco.php says (a stack left by a removed
     * tenantDomains() still serves customer domains); null without one, or before its first complete deploy.
     */
    private function tenantDistributionId(AppConfig $config): ?string
    {
        $stack = (new Stacks($this->aws->cloudFormation(), $this->sleeper))->describe(TenantDomainStack::stackName($config));
        if ($stack === null || ! self::ownsStack($stack, $config) || in_array($stack['status'], Stacks::EMPTY, true)) {
            return null;
        }
        $id = $stack['outputs']['DistributionId'] ?? '';
        return $id === '' ? null : $id;
    }

    /**
     * The origins and behaviors of the storages served through the domain (cdn), signed with the environment's key
     * group (prepare() made it). For the main distribution only: the tenant stack defines none of their resources.
     *
     * @return array{list<StackOrigin>, list<StackRoute>}
     */
    private function storageStack(AppConfig $config): array
    {
        if ($config->cdnStorage() === []) {
            return [[], []];
        }
        // prepare() made it: gone since (deleted by hand), the functions already sign URLs no behavior would accept.
        $group = $this->cdnKeys()->keyGroupId($config) ?? throw DeployException::make('deploy.cdn_key_group_missing', ['group' => StorageCdnKeys::groupName($config)]);
        return DomainStack::storageOrigins($config, $group);
    }

    /**
     * Whether the storage CDN key's parameter is there: false when it is not, or when the profile lacks
     * ssm:DescribeParameters (it never made one); null when the lookup failed otherwise (throttling, a 5xx, the
     * network), which must not fail the deploy of an app that may never have used cdn.
     */
    private function cdnParameterLeft(AppConfig $config): ?bool
    {
        try {
            return $this->cdnKeys()->parameterExists($config);
        } catch (AwsException $e) {
            return self::isAccessDenied($e) ? false : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Once the distribution exists and before DNS: each storage served through the domain lets it read the bucket.
     * The resources stack carries the same statement from the next deploy on (deployResources() reads the ARN); this
     * covers the deploy that creates the distribution, and is a read only when the policy already matches.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function allowCdn(AppConfig $config, string $distributionId, callable $step): void
    {
        if ($config->cdnStorage() === []) {
            return;
        }
        $arn = $this->distributionArn($config, $distributionId);
        foreach ($config->cdnStorage() as $storage) {
            $bucket = $storage->bucketName($config);
            if (StorageBucketPolicy::reconcile($this->aws->s3(), $bucket, StorageBucketPolicy::statements($config, $storage, $arn, false))) {
                $step('deploy.cdn_policy', ['bucket' => $bucket]);
            }
        }
    }

    /** The ARN of the domain's distribution for the resources stack's bucket policies: only with a storage served through it, and once the stack made it. */
    private function cdnDistributionArn(AppConfig $config): ?string
    {
        if ($config->cdnStorage() === []) {
            return null;
        }
        $stack = $this->domainStack($config);
        CustomDomains::assertOwned($stack, DomainStack::stackName($config), $config);
        $id = $stack === null || in_array($stack['status'], Stacks::EMPTY, true) ? '' : ($stack['outputs']['DistributionId'] ?? '');
        return $id === '' ? null : $this->distributionArn($config, $id);
    }

    private function cdnKeys(): StorageCdnKeys
    {
        return new StorageCdnKeys($this->aws->cloudFront(), $this->aws->ssm());
    }

    public function switchWeb(AppConfig $config, DeployResult $result, Closure $onStep): void
    {
        if ($config->web->isEvent()) {
            $this->leaveFunctionMode($config, $result, $onStep);
        } else {
            $this->leaveEventMode($config, $result, $onStep);
        }
    }

    /**
     * function → event: the Web Function <app>-<env> goes once the HTTP API serves the environment. With domain(), the
     * distribution must be Deployed on the API first, then CloudFront's statement goes, then the function. Without
     * it, the address changes (deploy.web_url_changed). Only a Web Function tagged for this environment is deleted
     * (checkOwnership() refused or tagged it).
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function leaveFunctionMode(AppConfig $config, DeployResult $result, callable $step): void
    {
        $name = $config->functionName();
        $found = (new OwnershipGuard($this->aws))->webFunction($name, self::prefix($config));
        if ($found === null) {
            unset($this->switchPending[$name]);
            return;
        }
        if ($found->unreadable !== null || ! Ownership::tagged($found->tags, $config)) {
            // Taken over with --force but its tags could not be written, or unreadable: not deleted on a guess.
            $step('deploy.web_switch_skipped', ['function' => $name]);
            return;
        }
        $web = new WebFunctions($this->aws->lambdaWeb(), $this->sleeper);
        $from = null;
        if ($config->domains !== []) {
            $step('deploy.step_web_switch', ['from' => WebConfig::FUNCTION, 'to' => WebConfig::EVENT]);
            if (RevisionFactory::protectsEndpoint($config)) {
                $access = $this->cloudFrontAccess($web);
                // Edge locations keep the old origin until the distribution is Deployed.
                $access->waitDeployed($this->distributionId($config));
                $access->revoke($found->arn);
            }
        } else {
            try {
                $left = $this->domainStack($config) !== null;
            } catch (AwsException $e) {
                if (! self::isAccessDenied($e)) {
                    throw $e;
                }
                // Unknown: a left distribution may still serve the Web Function.
                $step('deploy.web_switch_stack_unreadable', ['stack' => DomainStack::stackName($config), 'function' => $name, 'error' => self::awsError($e)]);
                return;
            }
            if ($left) {
                // checkOwnership() refuses this; a direct caller keeps the Web Function the left distribution serves.
                $step('deploy.web_switch_kept', ['from' => WebConfig::FUNCTION, 'to' => WebConfig::EVENT, 'stack' => DomainStack::stackName($config)]);
                return;
            }
            $endpoint = WebFunctions::text($web->endpoint($name)['domainName'] ?? null);
            $from = $endpoint === '' ? null : Endpoint::scheme() . '://' . $endpoint;
            $step('deploy.step_web_switch', ['from' => WebConfig::FUNCTION, 'to' => WebConfig::EVENT]);
        }
        $web->delete($name);
        unset($this->switchPending[$name]);
        if ($from !== null) {
            $step('deploy.web_url_changed', ['from' => $from, 'to' => $result->web['url'] ?? $result->url()]);
        }
    }

    /**
     * event → function: once the Web Function is verified (and with domain() the distribution is Deployed on it), the
     * warm-up rule, the HTTP API, the assets bucket and the web function <app>-<env>-web go, each only when tagged for
     * this environment. The function goes last: a clean-up stopped half way is found again by the next deploy. A
     * profile that never used event mode may not read the function: no switch then.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function leaveEventMode(AppConfig $config, DeployResult $result, callable $step): void
    {
        try {
            $function = (new OwnershipGuard($this->aws))->lambdaFunction($config->webFunctionName(), OwnershipGuard::WEB_MARKER);
        } catch (AwsException $e) {
            // Most profiles of function-only apps may not read *-web: no switch then, silently.
            if (! self::isAccessDenied($e)) {
                $step('deploy.web_switch_unchecked', ['function' => $config->webFunctionName(), 'error' => self::awsError($e)]);
            }
            return;
        }
        if ($function === null || $function->unreadable !== null || ! $function->arcoMade || ! Ownership::tagged($function->tags, $config)) {
            return;
        }
        $gateway = $this->webGateway($config);
        $api = $gateway->find($config);
        if ($config->domains !== []) {
            $step('deploy.step_web_switch', ['from' => WebConfig::EVENT, 'to' => WebConfig::FUNCTION]);
            if (RevisionFactory::protectsEndpoint($config)) {
                $this->cloudFrontAccess(new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->waitDeployed($this->distributionId($config));
            }
        } elseif ($this->stackExists($config)) {
            // domain() left arco.php: its distribution, kept until arco remove, still serves the HTTP API and the bucket.
            $step('deploy.web_switch_kept', ['from' => WebConfig::EVENT, 'to' => WebConfig::FUNCTION, 'stack' => DomainStack::stackName($config)]);
            return;
        } else {
            $step('deploy.step_web_switch', ['from' => WebConfig::EVENT, 'to' => WebConfig::FUNCTION]);
        }
        $tags = self::tags($config);
        $rule = $this->warmRule()->find($config);
        if ($rule !== null && Ownership::tagged($rule['tags'], $config)) {
            $this->warmRule()->delete($config);
        }
        if ($api !== null && Ownership::tagged($api['tags'], $config)) {
            $gateway->delete($config);
        }
        // Arco's build output, not user data: emptied and deleted. The name 0.30.0 used goes too, when it is Arco's.
        foreach ([AssetsBucket::name($config, $this->aws->accountId()), $this->legacyAssetsBucket($config)] as $bucket) {
            if ($bucket === null) {
                continue;
            }
            try {
                (new AssetsBucket($this->aws->s3()))->remove($bucket, $tags);
            } catch (DeployException $e) {
                if ($e->key !== 'deploy.web_assets_not_owned') {
                    throw $e;
                }
            }
        }
        $this->eventWebFunction()->remove($config);
        if ($config->domains === [] && $api !== null && Ownership::tagged($api['tags'], $config)) {
            $step('deploy.web_url_changed', ['from' => WebGateway::url($api['endpoint']), 'to' => $result->url()]);
        }
    }

    /** @throws DeployException domains.distribution_missing */
    private function distributionId(AppConfig $config): string
    {
        return $this->domainStack($config)['outputs']['DistributionId']
            ?? throw DeployException::make('domains.distribution_missing', ['stack' => DomainStack::stackName($config), 'output' => 'DistributionId']);
    }

    /**
     * The auth type traffic moves with. With domain(), the endpoint keeps the one it has: it becomes
     * IamAuth only once its distribution signs and may invoke it (CloudFrontAccess::protect(), after
     * the domains stack), so an upgrade never leaves CloudFront unable to reach it.
     *
     * @param array<string, mixed> $endpoint
     */
    private static function routedAuth(AppConfig $config, array $endpoint): string
    {
        $current = $endpoint['authType'] ?? null;
        return RevisionFactory::protectsEndpoint($config) && in_array($current, ['IamAuth', 'ApplicationManaged'], true) ? $current : RevisionFactory::authType($config);
    }

    private function cloudFrontAccess(WebFunctions $web): CloudFrontAccess
    {
        return new CloudFrontAccess($web, $this->aws->cloudFront(), $this->sleeper, $this->http ?? new Client());
    }

    public function hasDomainResources(AppConfig $config): bool
    {
        return $this->stackExists($config) || $this->tenantStackExists($config) || ($config->domains !== [] && $this->tolerateAccessDenied(
            fn () => (new Certificates($this->aws->acm(), $this->sleeper))->managed($config) !== [],
        ));
    }

    public function remove(AppConfig $config, ?callable $onStep = null, bool $waitInterfaces = true, bool $forceTenants = false, bool $eventWebSeen = false): void
    {
        $step = $onStep ?? static function (string $key, array $params = []): void {};
        ['queues' => $queues, 'http' => $http, 'eventWeb' => $eventWebLeft] = $this->functionsToRemove($config, $step);
        // Before anything is deleted: a resource another app or environment owns stops the whole remove.
        $executionRole = null;
        $eventWeb = null;
        // Event web mode's resources go whatever web() says: an environment switched in arco.php without a deploy
        // still has them, and remove removes the whole environment. In function mode, the web function the tags
        // list is the sign (the switch's clean-up deletes it last), or the leftovers the caller saw in the tag listing
        // when that function is already gone; no extra call is made without either.
        $web = $this->checkRemoval($config, $queues, $http, $executionRole, $eventWeb, $config->web->isEvent() || $eventWebLeft || $eventWebSeen);
        $webExists = $web !== null;
        if ($config->cdnStorage() !== []) {
            // Another environment's key group under this environment's name stops the remove before any change.
            $this->cdnKeys()->keyGroupId($config);
        }
        // Read with the ownership check, while the Web Function still carries it; released once the functions are gone.
        // With the Web Function gone (a remove stopped half way), the endpoints carrying the environment's usage tag.
        $endpoints = RevisionFactory::servesNetworkConnectors() ? self::endpointRecord($web->tags ?? []) : [];
        if (! $webExists && RevisionFactory::servesNetworkConnectors()) {
            $endpoints = self::endpointIds([...$endpoints, ...$this->endpointsInUse($config)]);
        }
        $connector = $this->connectorToRemove($config, $webExists, $step);
        // The connector's operator role left behind when the connector went without it (a timeout, a failed delete).
        $operatorRole = ! $connector && RevisionFactory::servesNetworkConnectors() ? $this->orphanOperatorRole($config) : null;
        // Their network interfaces must be gone before the execution role is: Lambda deletes them with it. Where they
        // ran is read now, while the functions and the connector exist; unreadable, the role is kept.
        $networks = [];
        if ($config->role === null && RevisionFactory::servesNetworkConnectors() && ($connector || RevisionFactory::usesVpc($config))) {
            try {
                $networks = $this->vpcNetworks($config, $this->vpcVersions($config, $queues, $http, $eventWeb !== null));
            } catch (AwsException $e) {
                $step('remove.vpc_interfaces_failed', ['functions' => VpcInterfaces::functions($config), 'role' => ExecutionRole::roleName($config), 'region' => (string) $config->region, 'error' => self::awsError($e)]);
                $networks = null;
            }
        }
        // A process app's schedule rules, found by tag (so all this environment's), read before anything is deleted.
        $scheduleRules = $config->isProcess() ? $this->scheduleRulesToRemove($config, $step) : [];
        // Customer domains first: the mediator is disabled and any tenant counted (and deleted, with --force) before
        // the distribution, the function and everything else of the environment can go. Read-only for an
        // environment that never had tenant domains.
        $this->tenantRemoval($config)->remove($config, $forceTenants, $web?->arn, $step);
        $domains = $config->domains !== [] || $this->stackExists($config);
        if ($domains) {
            $this->customDomains($config)->remove($config, $step);
        }
        if ($eventWeb !== null) {
            $this->removeEventWeb($config, $eventWeb, $step);
        }
        // The rule goes first: it would otherwise keep invoking a function that no longer exists.
        if ($this->schedulerRuleExists($config, fn (string $error) => $step('remove.scheduler_unreadable', ['rule' => SchedulerRule::name($config), 'error' => $error]))) {
            $step('remove.step_scheduler', ['rule' => SchedulerRule::name($config)]);
            $this->schedulerRule()->delete($config);
        }
        foreach ($scheduleRules as $rule) {
            $step('remove.step_schedule', ['schedule' => $rule['schedule'], 'rule' => $rule['rule']]);
            $this->processSchedules()->delete($config, $rule['schedule'], $rule['rule']);
        }
        $this->removeWorkers($config, $queues, $step);
        $this->removeHttp($config, $http, $step);
        $this->removeResources($config, $step);
        $step('remove.step_console', ['function' => $config->consoleFunctionName()]);
        $this->consoleFunction()->delete($config->consoleFunctionName());
        // Event web mode has no Web Function, unless a switch from function mode was left unfinished.
        if (! $config->web->isEvent() || $webExists) {
            $step('remove.step_function', ['function' => $config->functionName()]);
            (new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->delete($config->functionName());
        }
        // After the distribution (a key group its behaviors use cannot be deleted) and the functions that sign with it.
        // Always, domain() or not: a key left by an earlier failed clean-up must never keep remove stuck on leftovers.
        $this->removeCdnKeys($config, $step);
        // After the functions that use it; the execution role after it, like every deploy keeps them.
        if ($connector) {
            $this->removeConnector($config, 'remove.', $step);
        }
        if ($operatorRole !== null) {
            $step('remove.step_operator_role', ['role' => $operatorRole]);
            try {
                (new ExecutionRole($this->aws->iam()))->delete($operatorRole);
            } catch (AwsException) {
                // Still there: the check for leftovers names it (GetRole lists it), and the next remove deletes it.
            }
        }
        /** @var list<array{type: string, name: string}> $known what this remove knows it left */
        $known = [];
        foreach ($endpoints as $endpoint) {
            if (! $this->gatewayEndpoints($config)->release($config, [$endpoint], $step, 'remove.')) {
                $known[] = ['type' => 'ec2:vpc-endpoint', 'name' => $endpoint];
            }
        }
        $roleKeptForInterfaces = false;
        if ($config->role === null) {
            $role = ExecutionRole::roleName($config);
            $gone = $this->interfacesGoneBeforeRole($config, $networks, $executionRole->tags ?? [], $waitInterfaces, $step);
            if ($gone === true || $executionRole === null) {
                // A role that does not exist is deleted all the same: both deletions tolerate NoSuchEntity.
                (new ExecutionRole($this->aws->iam()))->delete($role);
            } elseif ($gone === null) {
                // Not waiting (--no-wait-interfaces): Lambda still needs the role to delete the network interfaces,
                // so it is kept on purpose, a note rather than a leftover.
                $step('remove.role_kept_for_interfaces', ['role' => $role, 'region' => (string) $config->region, 'functions' => VpcInterfaces::functions($config)]);
                $roleKeptForInterfaces = true;
            } else {
                $known[] = ['type' => 'iam:role', 'name' => $role];
            }
        }
        $this->removeGroup($config, $step);
        $this->failOnLeftovers($config, $known, $roleKeptForInterfaces, $step);
    }

    /**
     * Whether the execution role may go now: Lambda deletes the console's and workers' network interfaces with it, so
     * it must outlive them. Where they ran ($networks: vpc(), their VPC versions, the connector) is waited for; when
     * none is known, the interfaces named after the console or a worker (VpcInterfaces::named()) are looked for when
     * the environment left the VPC less than a day ago (arco:vpc-left), or when the remove does not wait (the
     * connector of a connector-only VPC may be gone already). Unreadable, the role is kept (remove.vpc_interfaces_failed).
     *
     * @param list<array{subnets: list<string>, groups: list<string>}>|null $networks from vpcNetworks(), null when unreadable
     * @param array<string, string> $roleTags
     * @param callable(string, array<string, string|int>): void $step
     * @return bool|null true: delete the role; false: kept, a leftover; null: kept on purpose (not waiting)
     */
    private function interfacesGoneBeforeRole(AppConfig $config, ?array $networks, array $roleTags, bool $waitInterfaces, callable $step): ?bool
    {
        if ($networks === null) {
            return $waitInterfaces ? false : null;
        }
        if ($networks !== []) {
            return $waitInterfaces ? $this->interfacesGoneForRemove($config, $networks, $step) : null;
        }
        $left = ExecutionRole::leftVpcAt($roleTags);
        $recentlyLeft = $left !== null && $this->sleeper->now() - $left < self::VPC_LEFT_WINDOW_SECONDS;
        if (! RevisionFactory::servesNetworkConnectors() || ($waitInterfaces && ! $recentlyLeft)) {
            return true;
        }
        $interfaces = new VpcInterfaces($this->aws->ec2(), $this->aws->lambda(), $this->sleeper);
        $deadline = $this->sleeper->now() + self::REMOVE_INTERFACES_TIMEOUT;
        $announced = false;
        try {
            while (true) {
                $ids = $interfaces->named($config);
                if ($ids === []) {
                    return true;
                }
                if (! $waitInterfaces) {
                    return null;
                }
                if ($this->sleeper->now() >= $deadline) {
                    $step('remove.vpc_interfaces_pending', ['interfaces' => implode(' ', $ids), 'region' => (string) $config->region, 'role' => ExecutionRole::roleName($config)]);
                    return false;
                }
                if (! $announced) {
                    $step('remove.step_vpc_interfaces', ['functions' => VpcInterfaces::functions($config)]);
                    $announced = true;
                }
                $this->sleeper->sleep(self::REMOVE_INTERFACES_POLL);
            }
        } catch (AwsException $e) {
            $step('remove.vpc_interfaces_failed', ['functions' => VpcInterfaces::functions($config), 'role' => ExecutionRole::roleName($config), 'region' => (string) $config->region, 'error' => self::awsError($e)]);
            return $waitInterfaces ? false : null;
        }
    }

    /**
     * The ids of the gateway endpoints carrying this environment's usage tag. Unreadable (no ec2:DescribeVpcEndpoints,
     * as for an environment that never used vpc()), none.
     *
     * @return list<string>
     */
    private function endpointsInUse(AppConfig $config): array
    {
        try {
            return $this->gatewayEndpoints($config)->usedBy($config);
        } catch (AwsException) {
            return [];
        }
    }

    /**
     * The connector's operator role when it outlived the connector: it exists, is this environment's (another owner's
     * stops the remove before anything is deleted) and no connector of the environment is left that needs it.
     */
    private function orphanOperatorRole(AppConfig $config): ?string
    {
        $name = NetworkConnectors::operatorRoleName($config);
        $guard = new OwnershipGuard($this->aws);
        try {
            $role = $guard->role($name);
        } catch (AwsException) {
            return null;
        }
        if ($role === null) {
            return null;
        }
        $guard->checkRemoval($config, [$role]);
        try {
            return $this->networkConnectors()->find($config) === null ? $name : null;
        } catch (DeployException|AwsException) {
            return null;
        }
    }

    /**
     * Last in a remove: what the tags still list for the environment, apart from the data remove keeps, is a leftover,
     * and so is what this remove knows it left ($known: the execution role kept after a failed wait for the network
     * interfaces, a gateway endpoint it could not release). Any leftover fails the remove,
     * so it never reports `removed` while something of the environment is left; the next remove deletes it. The role
     * kept on purpose by --no-wait-interfaces (remove.role_kept_for_interfaces) is not a leftover. The Tagging API can
     * keep listing a deleted resource for many minutes, so each listed one is confirmed with a direct read for its
     * type first (ExistingResources) instead of waiting for the listing to catch up. Without tag:GetResources it warns
     * and only $known counts.
     *
     * @param list<array{type: string, name: string}> $known
     * @param callable(string, array<string, string|int>): void $step
     * @throws DeployException remove.leftovers
     */
    private function failOnLeftovers(AppConfig $config, array $known, bool $roleKeptForInterfaces, callable $step): void
    {
        $role = ExecutionRole::roleName($config);
        $leftover = static fn (array $resource): bool => ! $resource['retained'] && ! ($roleKeptForInterfaces && $resource['type'] === 'iam:role' && $resource['name'] === $role);
        try {
            $left = array_values(array_filter($this->resources($config, true), $leftover));
        } catch (\Throwable $e) {
            $step('remove.leftovers_unchecked', ['error' => self::errorText($e)]);
            $left = [];
        }
        foreach ($known as $resource) {
            if (array_filter($left, static fn (array $l): bool => $l['type'] === $resource['type'] && $l['name'] === $resource['name']) === []) {
                $left[] = $resource;
            }
        }
        if ($left !== []) {
            throw DeployException::make('remove.leftovers', ['resources' => implode(', ', array_map(static fn (array $resource): string => $resource['type'] . ' ' . $resource['name'], $left))]);
        }
    }

    /**
     * Whether the execution role may go: the network interfaces of the console and workers remove deleted are
     * gone. Otherwise the role is kept, with a warning that names the commands for later.
     *
     * @param list<array{subnets: list<string>, groups: list<string>}> $networks from vpcNetworks()
     * @param callable(string, array<string, string|int>): void $step
     */
    private function interfacesGoneForRemove(AppConfig $config, array $networks, callable $step): bool
    {
        try {
            return $this->waitInterfaces($config, $networks, 'remove.', $step);
        } catch (AwsException $e) {
            $step('remove.vpc_interfaces_failed', ['functions' => VpcInterfaces::functions($config), 'role' => ExecutionRole::roleName($config), 'region' => (string) $config->region, 'error' => self::awsError($e)]);
            return false;
        }
    }

    /**
     * Whether remove deletes the network connector: Arco's connector exists and vpc() is set or the live revision
     * pins it. An environment that never used vpc() makes no lambda-core call; behind an emulator there is none.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function connectorToRemove(AppConfig $config, bool $webExists, callable $step): bool
    {
        if (! RevisionFactory::servesNetworkConnectors()) {
            return false;
        }
        if ($config->vpc !== null) {
            $remove = $this->ownConnector($config, null, 'remove.', $step);
        } else {
            $live = $webExists ? (new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->liveConnectorArn($config->functionName()) : null;
            // Otherwise (the Web Function gone after a remove stopped half way, or a connector a deploy failed to
            // delete) the connector's tags say it is still this environment's.
            $remove = $live !== null ? $this->ownConnector($config, $live, 'remove.', $step)
                : $this->connectorTagged($config) && $this->ownConnector($config, null, 'remove.', $step);
        }
        if ($remove) {
            // Its operator role goes with it: refused, before anything is deleted, when another environment owns it.
            $guard = new OwnershipGuard($this->aws);
            $role = $guard->role(NetworkConnectors::operatorRoleName($config));
            $guard->checkRemoval($config, $role === null ? [] : [$role]);
        }
        return $remove;
    }

    /** Whether the tags list a network connector of the environment; an unreadable listing lists none. */
    private function connectorTagged(AppConfig $config): bool
    {
        try {
            $resources = $this->resources($config);
        } catch (\Throwable) {
            return false;
        }
        return array_filter($resources, static fn (array $resource): bool => $resource['type'] === 'lambda:network-connector') !== [];
    }

    /**
     * Last in a remove: the Resource Group, when its query is this environment's. A convenience view, so
     * nothing here fails the remove: a refusal or another owner's group is a note.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeGroup(AppConfig $config, callable $step): void
    {
        $name = EnvironmentGroup::name($config);
        try {
            if ((new EnvironmentGroup($this->aws->resourceGroups()))->delete($config)) {
                $step('remove.step_group', ['group' => $name]);
            }
        } catch (DeployException $e) {
            $step($e->key, $e->params);
        } catch (AwsException $e) {
            $denied = in_array($e->getAwsErrorCode(), EnvironmentGroup::DENIED, true);
            $step($denied ? 'remove.group_denied' : 'remove.group_failed', ['group' => $name, 'error' => self::awsError($e)]);
        } catch (\Throwable $e) {
            // Anything else (a dropped connection, an unexpected answer): still only a note, the remove succeeded.
            $step('remove.group_failed', ['group' => $name, 'error' => self::errorText($e)]);
        }
    }

    public function syncGroup(AppConfig $config, Closure $onStep): void
    {
        $name = EnvironmentGroup::name($config);
        try {
            $changed = (new EnvironmentGroup($this->aws->resourceGroups()))->ensure($config);
        } catch (DeployException $e) {
            $onStep($e->key, $e->params);
            return;
        } catch (AwsException $e) {
            $denied = in_array($e->getAwsErrorCode(), EnvironmentGroup::DENIED, true);
            $onStep($denied ? 'deploy.group_denied' : 'deploy.group_failed', ['group' => $name, 'error' => self::awsError($e)]);
            return;
        }
        // Printed when the deploy created the group or updated its query: an unchanged group is not news.
        if ($changed) {
            $onStep('deploy.group_ready', ['group' => $name]);
        }
    }

    public function resources(AppConfig $config, bool $confirmed = false): array
    {
        $resources = (new TaggedResources($this->aws->taggingApi(), new OwnershipGuard($this->aws), $this->aws->globalTaggingApi()))->list($config);
        return $confirmed ? (new ExistingResources($this->aws))->filter($config, $resources) : $resources;
    }

    public function schedulePauses(AppConfig $config): array
    {
        if (! $config->isProcess()) {
            return [];
        }
        $paused = [];
        foreach ($this->processSchedules()->rules($config) as $name => $rule) {
            $paused[$name] = $rule['state'] === ProcessSchedules::DISABLED;
        }
        return $paused;
    }

    public function httpStatus(AppConfig $config): array
    {
        $http = [];
        $httpFunctions = $config->http === [] ? null : $this->httpFunctions();
        foreach ($config->http as $entry) {
            try {
                $http[$entry->name] = ['url' => $httpFunctions?->url($config->httpFunctionName($entry->name)), 'error' => null];
            } catch (AwsException $e) {
                // Unknown (e.g. without lambda:GetFunctionUrlConfig), never "not deployed yet".
                $http[$entry->name] = ['url' => null, 'error' => $e->getAwsErrorCode() ?? 'UnknownError'];
            }
        }
        return $http;
    }

    public function schedulerPaused(AppConfig $config): ?bool
    {
        if ($config->scheduler === null) {
            return null;
        }
        $state = $this->schedulerRule()->state($config);
        return $state === null ? null : $state === SchedulerRule::DISABLED;
    }

    /**
     * The queues whose workers and the http() entries whose functions remove deletes: those in arco.php and any
     * left from entries removed earlier (found by tag, in one lookup; when it fails, only the ones in arco.php,
     * with a warning for each kind that has any).
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return array{queues: list<string>, http: list<string>, eventWeb: bool} eventWeb: the tags list event web mode's
     *         web function <app>-<env>-web (false when the lookup failed)
     */
    private function functionsToRemove(AppConfig $config, callable $step): array
    {
        $queues = array_map(static fn (QueueConfig $queue): string => $queue->name, $config->queues);
        $http = array_map(static fn (HttpConfig $http): string => $http->name, $config->http);
        try {
            $names = TaggedFunctions::names($this->aws->taggingApi(), self::tags($config));
        } catch (\Throwable $e) {
            // Only the ones in arco.php are removed; without any, there is nothing to warn about.
            if ($config->queues !== []) {
                $step('remove.worker_scan_failed', ['error' => self::errorText($e)]);
            }
            if ($config->http !== []) {
                $step('remove.http_scan_failed', ['error' => self::errorText($e)]);
            }
            return ['queues' => $queues, 'http' => $http, 'eventWeb' => false];
        }
        return [
            'queues' => array_values(array_unique([...$queues, ...TaggedFunctions::strip($names, $config->functionName() . '-queue-')])),
            'http' => array_values(array_unique([...$http, ...TaggedFunctions::strip($names, $config->httpFunctionPrefix())])),
            'eventWeb' => in_array($config->webFunctionName(), $names, true),
        ];
    }

    /**
     * Reads the tags of every name-addressed resource remove deletes and refuses, before any is
     * deleted, when one belongs to another app or environment (or carries no sign of Arco).
     *
     * @param list<string> $queues
     * @param list<string> $http
     * @param NamedResource|null $executionRole set to the execution role Arco manages, null when there is none
     * @param array{webFunction: ?NamedResource, function: ?NamedResource, rule: ?NamedResource, api: array{id: string, endpoint: string, tags: array<string, string>}|null, bucket: ?string, legacyBucket: ?string}|null $eventWeb
     *        set to what of event web mode exists (eventWebToRemove()) with $withEventWeb, null otherwise
     * @param bool $withEventWeb read (and check) event web mode's resources: event mode, or their leftovers in function mode
     * @return NamedResource|null the web function, null when it does not exist
     * @throws DeployException remove.not_owned, remove.untagged_resource, remove.tags_unreadable
     */
    private function checkRemoval(AppConfig $config, array $queues, array $http, ?NamedResource &$executionRole = null, ?array &$eventWeb = null, bool $withEventWeb = false): ?NamedResource
    {
        $guard = new OwnershipGuard($this->aws);
        // Event web mode first: its HTTP API and assets bucket are checked here, the rest with the other resources below.
        $eventWeb = $withEventWeb ? $this->eventWebToRemove($config, $guard) : null;
        $rule = $guard->schedulerRule(SchedulerRule::name($config));
        // A rule EventBridge refuses to describe is not deleted either (remove.scheduler_unreadable).
        $resources = [$rule !== null && OwnershipGuard::isUndescribed($rule) ? null : $rule];
        foreach ($queues as $queue) {
            $resources[] = $guard->lambdaFunction($config->workerFunctionName($queue), OwnershipGuard::WORKER_MARKER);
        }
        foreach ($http as $name) {
            $resources[] = $guard->lambdaFunction($config->httpFunctionName($name), OwnershipGuard::HTTP_MARKER);
        }
        $resources[] = $guard->lambdaFunction($config->consoleFunctionName(), OwnershipGuard::CONSOLE_MARKER);
        $resources[] = $web = $guard->webFunction($config->functionName(), self::prefix($config));
        if ($eventWeb !== null) {
            // A Web Function by the web function's name (environment "<env>-web"'s) is never this environment's: refused.
            $resources = [...$resources, $eventWeb['webFunction'], $eventWeb['function'], $eventWeb['rule']];
        }
        if ($config->role === null) {
            $role = $executionRole = $guard->role(ExecutionRole::roleName($config));
            // The role (and CloudFront) serve the function in the role's region: a region() change followed by
            // remove would otherwise delete them from under the environment still live there.
            if ($role !== null) {
                ExecutionRole::refuseOtherRegion($role->name, $role->tags[ExecutionRole::REGION_TAG] ?? null, (string) $config->region);
            }
            $resources[] = $role;
        }
        $guard->checkRemoval($config, array_values(array_filter($resources)));
        return $web;
    }

    /**
     * Event web mode, read-only before anything is deleted: the classic web function, the warm-up rule, the HTTP API
     * and the assets bucket that exist. The API and the bucket are refused here when another app or environment owns
     * them (or nothing shows they are Arco's); the functions and the rule with the other resources (checkRemoval()).
     * A bucket by the assets bucket's name without arco:managed=web-assets is not the assets bucket (a storage()
     * bucket named "assets", say): it is kept, like every user bucket.
     *
     * @return array{webFunction: ?NamedResource, function: ?NamedResource, rule: ?NamedResource, api: array{id: string, endpoint: string, tags: array<string, string>}|null, bucket: ?string, legacyBucket: ?string}
     * @throws DeployException remove.not_owned, remove.untagged_resource, remove.tags_unreadable
     */
    private function eventWebToRemove(AppConfig $config, OwnershipGuard $guard): array
    {
        $name = $config->webFunctionName();
        try {
            $api = $this->webGateway($config)->find($config);
        } catch (AwsException $e) {
            if ($e->getStatusCode() !== 403 && ! self::isAccessDenied($e)) {
                throw $e;
            }
            throw DeployException::make('remove.tags_unreadable', ['resource' => self::apiResource($config), 'action' => 'apigateway:GET', 'error' => self::awsError($e)]);
        }
        if ($api !== null) {
            Ownership::check($api['tags'], $config, self::apiResource($config), false, false, 'remove');
        }
        $bucket = AssetsBucket::name($config, $this->aws->accountId());
        try {
            $tags = (new AssetsBucket($this->aws->s3()))->tags($bucket);
        } catch (AwsException $e) {
            if ($e->getStatusCode() !== 403 && ! self::isAccessDenied($e)) {
                throw $e;
            }
            throw DeployException::make('remove.tags_unreadable', ['resource' => $bucket, 'action' => 's3:GetBucketTagging', 'error' => self::awsError($e)]);
        }
        if ($tags !== null && ($tags['arco:managed'] ?? null) === AssetsBucket::MANAGED) {
            Ownership::check($tags, $config, $bucket, false, false, 'remove');
        } else {
            $bucket = null;
        }
        return [
            'webFunction' => $guard->webFunction($name, self::prefix($config)),
            'function' => $guard->lambdaFunction($name, OwnershipGuard::WEB_MARKER),
            'rule' => $guard->schedulerRule(WarmRule::name($config), WarmRule::MARKER),
            'api' => $api,
            'bucket' => $bucket,
            'legacyBucket' => $this->legacyAssetsBucket($config),
        ];
    }

    /**
     * The assets bucket under the name 0.30.0 used (AssetsBucket::legacyName()), only when it is Arco's for this
     * environment: tagged arco:managed=web-assets with this app and environment. A bucket of that name that is anything
     * else (storage('assets') makes one) is never touched, nor is one that cannot be read: null.
     */
    private function legacyAssetsBucket(AppConfig $config): ?string
    {
        $bucket = AssetsBucket::legacyName($config, $this->aws->accountId());
        try {
            $tags = (new AssetsBucket($this->aws->s3()))->tags($bucket);
        } catch (AwsException) {
            return null;
        }
        if ($tags === null || ($tags['arco:managed'] ?? null) !== AssetsBucket::MANAGED || ! Ownership::tagged($tags, $config)) {
            return null;
        }
        return $bucket;
    }

    /**
     * Event web mode, after the distribution: the warm-up rule (it would otherwise keep invoking the function), the HTTP
     * API, the web function, then the assets bucket, emptied first (Arco's build output, not user data). Only what
     * eventWebToRemove() found, after checkRemoval().
     *
     * @param array{webFunction: ?NamedResource, function: ?NamedResource, rule: ?NamedResource, api: array{id: string, endpoint: string, tags: array<string, string>}|null, bucket: ?string, legacyBucket: ?string} $eventWeb
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeEventWeb(AppConfig $config, array $eventWeb, callable $step): void
    {
        if ($eventWeb['rule'] !== null) {
            $step('remove.step_web', ['name' => WarmRule::name($config)]);
            $this->warmRule()->delete($config);
        }
        if ($eventWeb['api'] !== null) {
            $step('remove.step_web', ['name' => self::apiResource($config)]);
            $this->webGateway($config)->delete($config);
        }
        if ($eventWeb['function'] !== null) {
            $step('remove.step_web', ['name' => $config->webFunctionName()]);
            $this->eventWebFunction()->remove($config);
        }
        foreach ([$eventWeb['bucket'], $eventWeb['legacyBucket']] as $bucket) {
            if ($bucket === null) {
                continue;
            }
            $step('remove.step_web', ['name' => $bucket]);
            try {
                (new AssetsBucket($this->aws->s3()))->remove($bucket, self::tags($config));
            } catch (DeployException $e) {
                // AssetsBucket speaks deploy.*: a remove reports remove.* keys.
                if (! in_array($e->key, ['deploy.web_assets_not_owned', 'deploy.web_assets_remove_stuck'], true)) {
                    throw $e;
                }
                throw DeployException::make('remove.' . substr($e->key, strlen('deploy.')), $e->params, $e);
            }
        }
    }

    /**
     * The schedule rules of a process environment (ProcessSchedules::all()). A failed lookup is a warning: the
     * rules, if any, are left (they then fail to invoke the removed console).
     *
     * @param callable(string, array<string, string|int>): void $step
     * @return list<array{schedule: string, rule: string, state: string}>
     */
    private function scheduleRulesToRemove(AppConfig $config, callable $step): array
    {
        try {
            return $this->processSchedules()->all($config);
        } catch (AwsException $e) {
            $step('remove.schedule_scan_failed', ['error' => self::errorText($e)]);
            return [];
        }
    }

    /**
     * Deletes the event source mappings and functions of the environment's workers (workerQueues()).
     *
     * @param list<string> $queues
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeWorkers(AppConfig $config, array $queues, callable $step): void
    {
        $workers = $this->workerFunctions();
        foreach ($queues as $queue) {
            $step('remove.step_worker', ['queue' => $queue, 'function' => $config->workerFunctionName($queue)]);
            $workers->remove($config, $queue);
        }
    }

    /**
     * Deletes the Function URL and function of each HTTP function of the environment (functionsToRemove()).
     *
     * @param list<string> $http http() names
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeHttp(AppConfig $config, array $http, callable $step): void
    {
        $functions = $this->httpFunctions();
        foreach ($http as $name) {
            $step('remove.step_http', ['name' => $name, 'function' => $config->httpFunctionName($name)]);
            $functions->remove($config, $name);
        }
    }

    /**
     * Deletes the resources stack. Queues, buckets and tables are retained: each is listed with what
     * is still in it (messages, files, items), for the user to read and delete.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeResources(AppConfig $config, callable $step): void
    {
        $name = ResourcesStack::name($config);
        $stacks = new Stacks($this->aws->cloudFormation(), $this->sleeper);
        try {
            $stack = $stacks->describe($name);
        } catch (AwsException $e) {
            // Profiles that never used queues, storage or tables may lack CloudFormation permissions: no stack.
            if (in_array($e->getAwsErrorCode(), ['AccessDenied', 'AccessDeniedException'], true)) {
                return;
            }
            throw $e;
        }
        if ($stack === null) {
            return;
        }
        if (($stack['tags']['arco:app'] ?? null) !== $config->app || ($stack['tags']['arco:environment'] ?? null) !== $config->environment) {
            // Not ours: left alone, the rest of the remove goes on.
            return;
        }
        $owned = $this->ownedResources($name);
        $step('remove.step_resources', ['stack' => $name]);
        $stacks->delete($name);
        $this->reportKept($owned, $step, 'remove.');
    }

    public function consoleExists(AppConfig $config): bool
    {
        return $this->consoleFunction()->get($config->consoleFunctionName()) !== null;
    }

    public function removeConsole(AppConfig $config, Closure $onStep): void
    {
        $this->claimOne($config, $config->consoleFunctionName(), fn (OwnershipGuard $guard) => $guard->lambdaFunction($config->consoleFunctionName(), OwnershipGuard::CONSOLE_MARKER), $onStep);
        // The scheduler rule goes before the function it invokes. A process app has no Laravel rule: its
        // schedule rules went in syncScheduler(), which the pipeline runs first.
        if (! $config->isProcess()) {
            $this->removeScheduler($config, $onStep);
        }
        $this->consoleFunction()->delete($config->consoleFunctionName());
        $onStep('deploy.console_removed', ['function' => $config->consoleFunctionName()]);
    }

    public function removeScheduler(AppConfig $config, Closure $onStep): void
    {
        $unreadable = fn (string $error) => $onStep('deploy.scheduler_unreadable', ['rule' => SchedulerRule::name($config), 'function' => $config->consoleFunctionName(), 'error' => $error]);
        if ($this->schedulerRuleExists($config, $unreadable)) {
            $this->claimRule($config, $onStep);
            $this->schedulerRule()->delete($config);
            $onStep('deploy.scheduler_removed', []);
        }
    }

    /** @param callable(string, array<string, string|int>): void $onStep */
    private function claimRule(AppConfig $config, callable $onStep): void
    {
        $this->claimOne($config, SchedulerRule::name($config), fn (OwnershipGuard $guard) => $guard->schedulerRule(SchedulerRule::name($config)), $onStep);
    }

    public function syncScheduler(AppConfig $config, Closure $onStep): void
    {
        if ($config->isProcess()) {
            // Never the Laravel rule: a process app has one rule per schedule.
            $this->syncProcessSchedules($config, $onStep);
            return;
        }
        if ($config->scheduler === null) {
            // Without EventBridge read access, only a rule this console's alias still lets in is worth a warning.
            $unreadable = function (string $error) use ($config, $onStep): void {
                if ($this->schedulerRule()->hasInvokePermission($config)) {
                    $onStep('deploy.scheduler_unreadable', ['rule' => SchedulerRule::name($config), 'function' => $config->consoleFunctionName(), 'error' => $error]);
                }
            };
            if ($this->schedulerRuleExists($config, $unreadable)) {
                $this->claimRule($config, $onStep);
                $this->schedulerRule()->delete($config);
                $onStep('deploy.scheduler_removed', []);
            }
            return;
        }
        $function = $config->consoleFunctionName();
        $alias = $this->consoleFunction()->aliasArn($function) ?? throw DeployException::make('deploy.console_missing', ['function' => $function]);
        $this->claimRule($config, $onStep);
        $paused = $this->schedulerRule()->put($config, $alias, self::tags($config));
        $onStep('deploy.scheduler_set', ['every' => $config->scheduler]);
        if ($paused) {
            $onStep('deploy.scheduler_paused', ['environment' => $config->environment]);
        }
    }

    /**
     * A process app's schedule rules, pointed at the console's live alias; called after verification, with
     * or without schedules (none left: only the stale rules go, see ProcessSchedules::sync()).
     */
    private function syncProcessSchedules(AppConfig $config, Closure $onStep): void
    {
        $alias = null;
        if ($config->schedules !== []) {
            $function = $config->consoleFunctionName();
            $alias = $this->consoleFunction()->aliasArn($function) ?? throw DeployException::make('deploy.console_missing', ['function' => $function]);
        }
        $this->processSchedules()->sync($config, $alias, self::tags($config), $onStep, $this->force);
    }

    /** Days CloudWatch keeps the logs of an environment without a logRetention() setting. */
    public const DEFAULT_LOG_RETENTION = 30;

    public function applyLogRetention(AppConfig $config, Closure $onStep): void
    {
        // No setting: the default applies (and is announced when it changes a group), so groups never silently keep logs forever.
        $days = $config->logRetention ?? self::DEFAULT_LOG_RETENTION;
        $scope = self::logRetentionScope($config);
        $groups = LogGroups::for($config, 'web');
        if ($config->consoleEnabled()) {
            $groups = [...$groups, ...LogGroups::for($config, 'console')];
        }
        $region = (string) $config->region;
        // Lambda makes a group untagged on the first invoke: Arco adopts it and tags it for the environment.
        ['untagged' => $untagged, 'changed' => $changed] = (new LogRetention($this->aws->logs()))->apply([...$groups, ...LogGroups::for($config, 'queues'), ...LogGroups::for($config, 'http')], $days, self::tags($config),
            fn (string $group): string => LogGroups::arn($region, $this->aws->accountId(), $group));
        if ($untagged !== []) {
            // One note for the deploy, not one per group, and only when a tag was attempted and refused.
            $onStep('deploy.log_tags_not_added', ['groups' => implode(', ', array_column($untagged, 'group')), 'error' => $untagged[0]['error']]);
        }
        if ($config->logRetention === null) {
            // The default is announced when it changes a group (new, or kept forever until now), not on every deploy.
            if ($changed !== []) {
                // A process app is configured by arco.json, so the hint names its syntax, not arco.php's.
                $onStep($config->isProcess() ? 'deploy.log_retention_default_json' : 'deploy.log_retention_default', ['groups' => $scope]);
            }
            return;
        }
        // {groups} is a code (web, all, web_queues, all_queues, each with an optional _http) the step printer translates: only the groups touched are named.
        $onStep(...self::logRetentionStep($config->logRetention, $scope));
    }

    /**
     * Which log groups get the retention: web always, the console's while it is on, and each queue
     * worker's whenever queues exist (workers run even with the console off), and each HTTP function's whenever
     * http() entries exist.
     */
    public static function logRetentionScope(AppConfig $config): string
    {
        return ($config->consoleEnabled() ? 'all' : 'web') . ($config->queues === [] ? '' : '_queues') . ($config->http === [] ? '' : '_http');
    }

    /**
     * The step reporting an applied retention: its key (days, one day or never) and params.
     *
     * @return array{0: string, 1: array<string, string|int>}
     */
    public static function logRetentionStep(int|false $days, string $scope): array
    {
        return match (true) {
            $days === false => ['deploy.log_retention_never', ['groups' => $scope]],
            $days === 1 => ['deploy.log_retention_one_day', ['groups' => $scope]],
            default => ['deploy.log_retention', ['days' => $days, 'groups' => $scope]],
        };
    }

    public function webUrl(AppConfig $config): ?string
    {
        if ($config->web->isEvent()) {
            $api = $this->webGateway($config)->find($config);
            return $api === null || $api['endpoint'] === '' ? null : WebGateway::url($api['endpoint']);
        }
        $endpoint = (new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->endpoint($config->functionName());
        $domain = $endpoint === null ? '' : WebFunctions::text($endpoint['domainName'] ?? null);
        return $domain === '' ? null : Endpoint::scheme() . '://' . $domain;
    }

    /**
     * What describe() reports of the web: its function's name and state, the domain that serves it and the live
     * revision (Web Function) or version (event mode); null when the function does not exist.
     *
     * @return array{0: string, 1: string, 2: ?string, 3: ?string}|null
     */
    private function webStatus(AppConfig $config): ?array
    {
        if ($config->web->isEvent()) {
            $name = $config->webFunctionName();
            $functions = $this->eventWebFunction()->function();
            $function = $functions->get($name);
            if ($function === null) {
                return null;
            }
            $version = null;
            $domain = null;
            try {
                $version = $functions->liveVersion($name);
            } catch (AwsException) {
                // Unknown without lambda:GetAlias; the rest of the status still shows.
            }
            try {
                $url = $this->webUrl($config);
                $domain = $url === null ? null : self::webAddress($url);
            } catch (AwsException) {
                // Unknown without apigateway:GET; the rest of the status still shows.
            }
            return [$name, WebFunctions::text($function['State'] ?? null), $domain, $version];
        }
        $web = new WebFunctions($this->aws->lambdaWeb(), $this->sleeper);
        $function = $web->get($config->functionName());
        if ($function === null) {
            return null;
        }
        $endpoint = $web->endpoint($config->functionName());
        return [
            $config->functionName(),
            WebFunctions::text($function['state'] ?? null),
            $endpoint === null ? null : WebFunctions::text($endpoint['domainName'] ?? null),
            $endpoint === null ? null : WebFunctions::activeRevision($endpoint),
        ];
    }

    public function describe(AppConfig $config): ?AppStatus
    {
        $web = $this->webStatus($config);
        if ($web === null) {
            return null;
        }
        $consoleVersion = null;
        $consoleVersionError = null;
        try {
            // No lookup while the console is off: the function is not expected to exist.
            if ($config->consoleEnabled()) {
                $consoleVersion = $this->consoleFunction()->liveVersion($config->consoleFunctionName());
            }
        } catch (AwsException $e) {
            // Shown as unknown (e.g. without lambda:GetAlias), never as "not deployed yet".
            $consoleVersionError = $e->getAwsErrorCode() ?? 'UnknownError';
        }
        $distribution = null;
        if ($config->domains !== []) {
            try {
                $distribution = $this->customDomains($config)->describe($config);
            } catch (AwsException) {
                // The function status is still useful without CloudFormation access.
            }
        }
        $schedulerPaused = null;
        if ($config->scheduler !== null) {
            try {
                $schedulerPaused = $this->schedulerPaused($config);
            } catch (AwsException) {
                // Unknown without EventBridge read access; the rest of the status still shows.
            }
        }
        $schedules = [];
        if ($config->isProcess()) {
            try {
                foreach ($this->processSchedules()->rules($config) as $name => $rule) {
                    $schedules[$name] = $rule['state'] === ProcessSchedules::DISABLED;
                }
            } catch (AwsException) {
                // Unknown without tag:GetResources or EventBridge read access; the rest of the status still shows.
            }
        }
        $vpc = null;
        if (RevisionFactory::usesVpc($config)) {
            try {
                $connector = $this->networkConnectors()->find($config);
                $vpc = $connector === null ? null : NetworkConnectors::summary($connector);
            } catch (AwsException|DeployException) {
                // Unreadable or another owner's: the rest of the status still shows.
            }
        }
        $endpoints = null;
        if (RevisionFactory::usesVpc($config)) {
            $endpoints = $config->vpc?->endpointIds() === [] ? [] : $this->endpointStatus($config);
        }
        $http = $this->httpStatus($config);
        $located = $this->located($config);
        return new AppStatus(
            $web[0],
            $web[1],
            $web[2],
            $web[3],
            $distribution['domain'] ?? null,
            $distribution['status'] ?? null,
            $config->consoleEnabled() ? $config->consoleFunctionName() : null,
            $consoleVersion,
            $consoleVersionError,
            $schedulerPaused,
            $this->queueStatus($config, $located),
            $located?->account,
            $vpc,
            $endpoints,
            $schedules,
            $http,
        );
    }

    /**
     * The gateway endpoint of each service of vpc() as info shows it (read-only: no decider, no write); null when
     * the plan cannot be read (no EC2 access, a named endpoint that is gone or wrong).
     *
     * @return list<array{service: string, id: ?string, arco: bool, environments: ?int, route_tables: list<string>, missing_route_tables: list<string>}>|null
     */
    private function endpointStatus(AppConfig $config): ?array
    {
        try {
            $plans = $this->gatewayEndpoints($config)->plan($config);
        } catch (AwsException|DeployException) {
            return null;
        }
        return array_map(function (EndpointPlan $plan): array {
            $covering = $plan->covering;
            usort($covering, fn (array $a, array $b) => $a['id'] <=> $b['id']);
            $shown = null;
            foreach ($covering as $endpoint) {
                if ($endpoint['arco']) {
                    $shown = $endpoint;
                    break;
                }
            }
            $shown ??= $covering[0] ?? null;
            $id = $shown['id'] ?? $plan->target;
            $arco = $shown !== null ? $shown['arco'] : ($id !== null && $plan->targetIsArco);
            return [
                'service' => $plan->service,
                'id' => $id,
                'arco' => $arco,
                'environments' => $arco && $shown !== null ? $shown['uses'] : null,
                'route_tables' => $plan->routeTables,
                'missing_route_tables' => $plan->missing,
            ];
        }, $plans);
    }

    /**
     * The config with its account, read from AWS only when arco.php has none and a queue or a created
     * storage needs it (URL, bucket name); null when it could not be read. Apps without these make no call.
     */
    private function located(AppConfig $config): ?AppConfig
    {
        if ($config->account !== null) {
            return $config;
        }
        $created = array_filter($config->storage, fn ($storage) => $storage->existing === null);
        if ($config->queues === [] && $created === []) {
            return null;
        }
        try {
            return $config->withAccount($this->aws->accountId());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The URL of each queue and the live version of its worker. A version that cannot be read (e.g.
     * without lambda:GetAlias) is unknown, with its error code, never "not deployed yet".
     *
     * @return array<string, array{url: ?string, version: ?string, error: ?string}>
     */
    private function queueStatus(AppConfig $config, ?AppConfig $located): array
    {
        if ($config->queues === []) {
            return [];
        }
        $workers = $this->workerFunctions()->function();
        $status = [];
        foreach ($config->queues as $queue) {
            $version = null;
            $error = null;
            try {
                $version = $workers->liveVersion($config->workerFunctionName($queue->name));
            } catch (AwsException $e) {
                $error = $e->getAwsErrorCode() ?? 'UnknownError';
            }
            $status[$queue->name] = ['url' => $located === null ? null : $queue->url($located), 'version' => $version, 'error' => $error];
        }
        return $status;
    }

    public function deployResources(AppConfig $config, Closure $onStep): void
    {
        $name = ResourcesStack::name($config);
        $template = ResourcesStack::template($config, $this->cdnDistributionArn($config));
        /** @var array<string, mixed> $resources */
        $resources = $template['Resources'];
        $wanted = $resources !== [];
        $created = ResourcesStack::createdQueues($config);
        $storage = ResourcesStack::createdStorage($config);
        $tables = ResourcesStack::createdTables($config);
        $generic = ResourcesStack::createdGenericTables($config);
        $stacks = new Stacks($this->aws->cloudFormation(), $this->sleeper);
        try {
            $stack = $stacks->describe($name);
        } catch (AwsException $e) {
            // Without resources, profiles that never used them may lack CloudFormation permissions: no stack.
            if ($wanted || ! in_array($e->getAwsErrorCode(), ['AccessDenied', 'AccessDeniedException'], true)) {
                throw $e;
            }
            return;
        }
        if ($stack === null && ! $wanted) {
            return;
        }
        if ($stack !== null && (($stack['tags']['arco:app'] ?? null) !== $config->app || ($stack['tags']['arco:environment'] ?? null) !== $config->environment)) {
            if (! $wanted) {
                // Someone else's stack with this name, and nothing to deploy: left alone.
                return;
            }
            throw DeployException::make('stack.not_ours', ['stack' => $name, 'app' => $config->app, 'environment' => $config->environment]);
        }
        $owned = $stack === null ? [] : $this->ownedResources($name);
        $queues = new Queues($this->aws->sqs(), $this->aws->lambda());

        // A new QueueName (fifo switched) would make CloudFormation replace the queue: the old one is
        // retained with its messages and the new one may collide with it. Stop before any change.
        foreach ($created as $queue) {
            $names = [ResourcesStack::logicalId($queue->name) => $queue->physicalName($config)];
            $dlq = $queue->dlqName($config);
            if ($dlq !== null) {
                $names[ResourcesStack::dlqLogicalId($queue->name)] = $dlq;
            }
            foreach ($names as $id => $to) {
                if (isset($owned[$id]) && self::queueName($owned[$id]['id']) !== $to) {
                    throw DeployException::make('deploy.queue_replaced', ['queue' => $queue->name, 'from' => self::queueName($owned[$id]['id']), 'to' => $to]);
                }
            }
        }
        // The same for a bucket or table whose name would change.
        $names = [];
        foreach ($storage as $bucket) {
            $names[ResourcesStack::bucketLogicalId($bucket->name)] = ["storage:{$bucket->name}", $bucket->bucketName($config)];
        }
        foreach ($tables as $table) {
            $names[ResourcesStack::tableLogicalId($table->kind)] = [$table->kind, $table->tableName($config)];
        }
        foreach ($generic as $table) {
            $names[ResourcesStack::genericTableLogicalId($table->name)] = ["table:{$table->name}", $table->tableName($config)];
        }
        foreach ($names as $id => [$resource, $to]) {
            if (isset($owned[$id]) && $owned[$id]['id'] !== $to) {
                throw DeployException::make('deploy.resource_replaced', ['resource' => $resource, 'from' => $owned[$id]['id'], 'to' => $to]);
            }
        }

        // A config layer entry with `adopt` imports its retained resource when it is provably this
        // environment's, and is refused like any other otherwise: checked here, still before any change.
        $imports = self::adopts($config) ? $this->adoptions($config, $owned) : [];

        // A queue, bucket or table removed earlier is retained under its name: CloudFormation would
        // fail creating it again, so the deploy stops here, before any change, and offers to reference
        // it instead. A bucket name another account holds stops it the same way.
        foreach ($created as $queue) {
            if ($queue->adopt) {
                continue;
            }
            if (! isset($owned[ResourcesStack::logicalId($queue->name)])) {
                $url = $queues->url($queue->physicalName($config));
                if ($url !== null) {
                    throw DeployException::make('deploy.queue_retained', ['queue' => $queue->name, 'existing' => "queue('{$queue->name}', existing: '" . self::queueArn($url) . "')"]);
                }
            }
            $dlq = $queue->dlqName($config);
            if ($dlq !== null && ! isset($owned[ResourcesStack::dlqLogicalId($queue->name)]) && $queues->url($dlq) !== null) {
                throw DeployException::make('deploy.queue_dlq_retained', ['queue' => $queue->name, 'dlq' => $dlq]);
            }
        }
        $buckets = new Buckets($this->aws->s3());
        foreach ($storage as $bucket) {
            if ($bucket->adopt || isset($owned[ResourcesStack::bucketLogicalId($bucket->name)])) {
                continue;
            }
            $bucketName = $bucket->bucketName($config);
            match ($buckets->exists($bucketName)) {
                'ours' => throw DeployException::make('deploy.storage_retained', ['storage' => $bucket->name, 'existing' => "storage('{$bucket->name}', existing: '{$bucketName}')"]),
                'taken' => throw DeployException::make('deploy.bucket_taken', ['bucket' => $bucketName]),
                'free' => null,
            };
        }
        $lookup = new Tables($this->aws->dynamoDb());
        foreach ($tables as $table) {
            if (! isset($owned[ResourcesStack::tableLogicalId($table->kind)]) && $lookup->exists($table->tableName($config))) {
                $method = $table->kind === 'cache' ? 'cache' : 'failedJobsTable';
                throw DeployException::make('deploy.table_retained', ['kind' => $table->kind, 'table' => $table->tableName($config), 'existing' => "{$method}(existing: '{$table->tableName($config)}')"]);
            }
        }
        foreach ($generic as $table) {
            if (! $table->adopt && ! isset($owned[ResourcesStack::genericTableLogicalId($table->name)]) && $lookup->exists($table->tableName($config))) {
                throw DeployException::make('deploy.generic_table_retained', ['kind' => 'table', 'name' => $table->name, 'table' => $table->tableName($config), 'existing' => "table('{$table->name}', existing: '{$table->tableName($config)}')"]);
            }
        }

        $removed = array_diff_key($owned, $resources);

        $onStep('deploy.step_resources', ['stack' => $name]);
        if (! $wanted) {
            // The queues, buckets and tables stay (Retain): only the empty stack goes.
            $stacks->delete($name);
        } else {
            $adopted = [];
            if ($imports === []) {
                // What the stack runs now, to say which resources this update changes. Unknown: reported as changed.
                // An empty stack (left in review, or its creation rolled back) holds nothing and is about to be replaced.
                // [] (nothing changed) is deliberate for Stacks::EMPTY: the stack is deleted and created again.
                $changed = $stack === null || in_array($stack['status'], Stacks::EMPTY, true) ? [] : ResourcesStack::changedResources($stacks->template($name), $template);
            } else {
                // The import must keep the running template as it is: it cannot be guessed.
                $deployed = self::deployedTemplate($stacks, $name, $stack);
                $changed = $deployed === null ? [] : ResourcesStack::changedResources($deployed, $template);
                $onStep(count($imports) === 1 ? 'deploy.step_import_one' : 'deploy.step_import', ['stack' => $name, 'count' => count($imports)]);
                if ($deployed === null) {
                    // An import cannot add stack tags, and a stack without them is not provably Arco's: a new
                    // stack is created first, tagged, holding only a placeholder the update below removes.
                    $deployed = ResourcesStack::placeholderTemplate($config);
                    $stacks->deploy($name, ResourcesStack::body($deployed), self::tags($config));
                }
                $stacks->import($name, ResourcesStack::body(ResourcesStack::importTemplate($config, $deployed, array_column($imports, 'LogicalResourceId'))), $imports);
                $adopted = array_fill_keys(array_column($imports, 'LogicalResourceId'), true);
            }
            try {
                $stacks->deploy($name, ResourcesStack::body($template), self::tags($config));
            } catch (DeployException $e) {
                throw self::publicPolicyFailure($config, $e) ?? $e;
            }
            foreach ($created as $queue) {
                $id = ResourcesStack::logicalId($queue->name);
                $key = isset($adopted[$id]) ? 'deploy.queue_adopted' : (! isset($owned[$id]) ? 'deploy.queue_created' : (self::isChanged($changed, $id) ? 'deploy.queue_changed' : 'deploy.queue_updated'));
                $onStep($key, ['queue' => $queue->name, 'name' => $queue->physicalName($config)]);
                $dlq = $queue->dlqName($config);
                if ($dlq !== null && isset($adopted[ResourcesStack::dlqLogicalId($queue->name)])) {
                    $onStep('deploy.queue_dlq_adopted', ['queue' => $queue->name, 'name' => $dlq]);
                }
            }
            foreach ($storage as $bucket) {
                $id = ResourcesStack::bucketLogicalId($bucket->name);
                $key = isset($adopted[$id]) ? 'deploy.storage_adopted' : (! isset($owned[$id]) ? 'deploy.storage_created' : (self::isChanged($changed, $id) ? 'deploy.storage_changed' : 'deploy.storage_updated'));
                $onStep($key, ['storage' => $bucket->name, 'bucket' => $bucket->bucketName($config)]);
                if ($bucket->public !== []) {
                    $onStep('deploy.storage_public', ['storage' => $bucket->name, 'prefixes' => implode(', ', $bucket->public), 'url' => $bucket->url($config)]);
                }
            }
            foreach ($tables as $table) {
                $id = ResourcesStack::tableLogicalId($table->kind);
                $key = ! isset($owned[$id]) ? 'deploy.table_created' : (self::isChanged($changed, $id) ? 'deploy.table_changed' : 'deploy.table_updated');
                $onStep($key, ['kind' => $table->kind, 'name' => $table->tableName($config)]);
            }
            foreach ($generic as $table) {
                $id = ResourcesStack::genericTableLogicalId($table->name);
                $key = isset($adopted[$id]) ? 'deploy.generic_table_adopted' : (! isset($owned[$id]) ? 'deploy.generic_table_created' : (self::isChanged($changed, $id) ? 'deploy.generic_table_changed' : 'deploy.generic_table_updated'));
                $onStep($key, ['table' => $table->name, 'name' => $table->tableName($config)]);
            }
        }
        $this->reportKept($removed, $onStep, 'deploy.', $config);
    }

    /** @param array<string, true>|null $changed null: unknown, so any resource may have changed */
    private static function isChanged(?array $changed, string $id): bool
    {
        return $changed === null || isset($changed[$id]);
    }

    /**
     * The stack failed on the bucket policy of a public prefix: say why in Arco's words. AWS names the
     * account (or bucket) Block Public Access setting that refused the policy; a plain access denial
     * may be that setting or the profile lacking s3:PutBucketPolicy.
     */
    private static function publicPolicyFailure(AppConfig $config, DeployException $e): ?DeployException
    {
        $reason = (string) ($e->params['reason'] ?? '');
        if ($e->key !== 'stack.failed') {
            return null;
        }
        foreach (ResourcesStack::createdStorage($config) as $storage) {
            if ($storage->public === []) {
                continue;
            }
            $bucket = $storage->bucketName($config);
            $onPolicy = str_starts_with($reason, ResourcesStack::bucketPolicyLogicalId($storage->name) . ':');
            if (($onPolicy || str_contains($reason, $bucket)) && preg_match('/BlockPublicPolicy|RestrictPublicBuckets|block public access|public policies are blocked/i', $reason) === 1) {
                return DeployException::make('deploy.public_blocked', ['bucket' => $bucket], $e);
            }
            if ($onPolicy && preg_match('/access ?denied|not authorized/i', $reason) === 1) {
                return DeployException::make('deploy.public_policy_denied', ['bucket' => $bucket, 'reason' => $reason], $e);
            }
        }
        return null;
    }

    /**
     * Names each queue, bucket and table that left the resources stack, which AWS kept (Retain), with
     * what is still in it. On deploy, one that arco.php now references with `existing` (or the
     * dead-letter queue of such a queue) is still in use: no advice to delete it.
     *
     * @param array<string, array{type: string, id: string}> $removed
     * @param callable(string, array<string, string|int>): void $step
     * @param 'deploy.'|'remove.' $prefix
     */
    private function reportKept(array $removed, callable $step, string $prefix, ?AppConfig $config = null): void
    {
        $queues = new Queues($this->aws->sqs(), $this->aws->lambda());
        $buckets = new Buckets($this->aws->s3());
        $tables = new Tables($this->aws->dynamoDb());
        foreach ($removed as $resource) {
            $id = $resource['id'];
            $referenced = $config === null ? null : self::stillReferenced($config, $resource['type'], $id);
            if ($referenced !== null) {
                $step($referenced[0], $referenced[1]);
                continue;
            }
            match ($resource['type']) {
                'AWS::SQS::Queue' => $step($prefix . 'queue_kept', ['queue' => self::queueName($id), 'url' => $id, 'messages' => $queues->messageCount($id) ?? '?']),
                'AWS::S3::Bucket' => $step($prefix . 'storage_kept', ['bucket' => $id, 'objects' => match ($buckets->hasObjects($id)) {
                    true => 'some',
                    false => 'none',
                    null => 'unknown',
                }]),
                default => ($items = $tables->itemCount($id)) === null
                    ? $step($prefix . 'table_kept_unknown', ['table' => $id])
                    : $step($prefix . 'table_kept', ['table' => $id, 'items' => $items]),
            };
        }
    }

    /**
     * Whether a resource that left the resources stack is referenced in arco.php with `existing`.
     *
     * @return array{0: string, 1: array<string, string>}|null the step key and its params
     */
    private static function stillReferenced(AppConfig $config, string $type, string $id): ?array
    {
        if ($type === 'AWS::SQS::Queue') {
            $queue = self::queueReferenced($config, $id);
            return $queue === null ? null : [$queue[0], ['queue' => self::queueName($id), 'as' => $queue[1]]];
        }
        if ($type === 'AWS::S3::Bucket') {
            foreach ($config->storage as $storage) {
                if ($storage->existing === $id) {
                    return ['deploy.storage_now_existing', ['bucket' => $id, 'as' => $storage->name]];
                }
            }
            return null;
        }
        foreach ([$config->cacheTable, $config->failedJobsTable] as $table) {
            if ($table !== null && $table->existing === $id) {
                return ['deploy.table_now_existing', ['table' => $id, 'as' => $table->kind]];
            }
        }
        // By ARN: an `existing` ARN of another region or account with the same name is another table.
        $removed = GenericTableConfig::arnOf($id, $config);
        foreach ($config->tables as $table) {
            if ($table->existing !== null && GenericTableConfig::sameTable($table->arn($config), $removed)) {
                return ['deploy.generic_table_now_existing', ['table' => $id, 'as' => $table->name]];
            }
        }
        return null;
    }

    /**
     * Whether a queue that left the resources stack is an `existing` queue of arco.php, or the
     * dead-letter queue Arco gave it (`<name>-dlq`, plus `.fifo`).
     *
     * @return array{0: string, 1: string}|null the step key and the arco.php queue name
     */
    private static function queueReferenced(AppConfig $config, string $url): ?array
    {
        $removed = QueueConfig::parseExisting($url);
        if ($removed === null) {
            return null;
        }
        foreach ($config->queues as $queue) {
            if ($queue->existing === null) {
                continue;
            }
            $referenced = QueueConfig::parseExisting($queue->url($config));
            if ($referenced === null || $referenced['region'] !== $removed['region'] || $referenced['account'] !== $removed['account']) {
                continue;
            }
            if ($referenced['name'] === $removed['name']) {
                return ['deploy.queue_now_existing', $queue->name];
            }
            $fifo = str_ends_with($referenced['name'], '.fifo');
            $dlq = ($fifo ? substr($referenced['name'], 0, -5) : $referenced['name']) . '-dlq' . ($fifo ? '.fifo' : '');
            if ($dlq === $removed['name']) {
                return ['deploy.queue_dlq_now_existing', $queue->name];
            }
        }
        return null;
    }

    /** Resource types of the resources stack that hold data, and are retained when they leave it. */
    private const RETAINED_TYPES = ['AWS::SQS::Queue', 'AWS::S3::Bucket', 'AWS::DynamoDB::Table'];

    /**
     * The queues, buckets and tables the stack owns, by logical id, with their physical id: the URL of
     * a queue, the name of a bucket or table.
     *
     * @return array<string, array{type: string, id: string}>
     */
    private function ownedResources(string $stack): array
    {
        $owned = [];
        $result = Domains\Aws::call($this->aws->cloudFormation(), 'DescribeStackResources', ['StackName' => $stack]);
        foreach (Domains\Aws::maps($result['StackResources'] ?? []) as $resource) {
            $id = Domains\Aws::string($resource['LogicalResourceId'] ?? null);
            $physical = Domains\Aws::string($resource['PhysicalResourceId'] ?? null);
            $type = Domains\Aws::string($resource['ResourceType'] ?? null);
            $status = (string) Domains\Aws::string($resource['ResourceStatus'] ?? null);
            if ($id !== null && $physical !== null && $type !== null && in_array($type, self::RETAINED_TYPES, true)
                && ! in_array($status, ['CREATE_FAILED', 'DELETE_COMPLETE', 'DELETE_SKIPPED'], true)) {
                $owned[$id] = ['type' => $type, 'id' => $physical];
            }
        }
        return $owned;
    }

    private static function queueName(string $url): string
    {
        return substr($url, (int) strrpos($url, '/') + 1);
    }

    /** The ARN of a queue from its URL (https://sqs.<region>.amazonaws.com/<account>/<name>). */
    private static function queueArn(string $url): string
    {
        $parsed = \Multiapi\Arco\Config\QueueConfig::parseExisting($url);
        return $parsed === null ? $url : "arn:aws:sqs:{$parsed['region']}:{$parsed['account']}:{$parsed['name']}";
    }

    /** @return array<string, string> */
    private static function tags(AppConfig $config): array
    {
        return Ownership::tags($config);
    }

    /** S3 prefix of the environment's web zips. */
    private static function prefix(AppConfig $config): string
    {
        return "{$config->app}/{$config->environment}/";
    }

    /** S3 prefix of the environment's console zips (inside the web prefix). */
    private static function consolePrefix(AppConfig $config): string
    {
        return self::prefix($config) . 'console-';
    }

    private function eventWebFunction(): EventWebFunction
    {
        return new EventWebFunction($this->aws->lambda(), $this->sleeper);
    }

    /**
     * web(api: 'rest') on an environment that had the HTTP API: that API, when Arco made it for this environment, goes
     * before the REST API is made (both use the same invoke statement on the alias, which ensure() adds again). Only
     * in that direction, so a deploy with the default HTTP API makes no extra call; going back to 'http' leaves the
     * REST API to delete by hand (docs: event web mode).
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function removeOtherWebApi(AppConfig $config, callable $step): void
    {
        $region = (string) $config->region;
        if (! $config->web->isRest() || ! Arco::hasHttpApis($region)) {
            return;
        }
        $http = new WebGateway($this->aws->apiGatewayV2(), $this->aws->lambda(), $region, $this->aws->accountId());
        $found = $http->find($config);
        if ($found === null || ! Ownership::tagged($found['tags'], $config)) {
            return;
        }
        $step('deploy.web_api_switched', ['from' => 'HTTP', 'to' => 'REST']);
        $http->delete($config);
    }

    /**
     * Event web mode's URL as DeployResult and AppStatus keep it (scheme left out): the host with its port when it has
     * one (authority()), plus a REST API's stage path (`<id>.execute-api.<region>.amazonaws.com/live`), so url() and the
     * /up check include the stage.
     */
    private static function webAddress(string $url): string
    {
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        return self::authority($url) . $path;
    }

    /**
     * webAddress() back into host and path (`/live`, or '' for an HTTP API). The host drops an emulator's port: a
     * CloudFront origin domain carries none.
     *
     * @return array{string, string}
     */
    private static function splitWebAddress(string $address): array
    {
        $slash = strpos($address, '/');
        [$authority, $path] = $slash === false ? [$address, ''] : [substr($address, 0, $slash), rtrim(substr($address, $slash), '/')];
        return [(string) preg_replace('/:\d+$/', '', $authority), $path];
    }

    private function webGateway(AppConfig $config): WebFrontDoor
    {
        $region = (string) $config->region;
        if ($config->web->isRest()) {
            return new RestWebGateway($this->aws->apiGateway(), $this->aws->lambda(), $region, $this->aws->accountId());
        }
        return new WebGateway($this->aws->apiGatewayV2(), $this->aws->lambda(), $region, $this->aws->accountId());
    }

    private function warmRule(): WarmRule
    {
        return new WarmRule($this->aws->eventBridge(), $this->aws->lambda());
    }

    /** The live alias of event mode's web function: what the HTTP API and the warm-up rule invoke. */
    private function webAliasArn(AppConfig $config): string
    {
        return "arn:aws:lambda:" . (string) $config->region . ":{$this->aws->accountId()}:function:{$config->webFunctionName()}:" . LambdaFunction::ALIAS;
    }

    private function consoleFunction(): ConsoleFunction
    {
        return new ConsoleFunction($this->aws->lambda(), $this->sleeper);
    }

    private function workerFunctions(): WorkerFunctions
    {
        return new WorkerFunctions($this->aws->lambda(), $this->sleeper, new Queues($this->aws->sqs(), $this->aws->lambda()), $this->aws->taggingApi());
    }

    private ?HttpFunctions $httpFunctionsMemo = null;

    private function httpFunctions(): HttpFunctions
    {
        return $this->httpFunctionsMemo ??= new HttpFunctions($this->aws->lambda(), $this->sleeper, $this->aws->taggingApi(), $this->http ?? new Client(), EndpointSigner::for($this->aws));
    }

    private function processSchedules(): ProcessSchedules
    {
        return new ProcessSchedules($this->aws->eventBridge(), $this->aws->lambda(), $this->aws->taggingApi());
    }

    private function schedulerRule(): SchedulerRule
    {
        return new SchedulerRule($this->aws->eventBridge(), $this->aws->lambda());
    }

    /**
     * Whether the scheduler rule exists. When EventBridge refuses the lookup, $onDenied gets the AWS
     * message (the caller warns: the rule may still be there) and the answer is "no rule".
     *
     * @param Closure(string): void $onDenied
     */
    private function schedulerRuleExists(AppConfig $config, Closure $onDenied): bool
    {
        try {
            return $this->schedulerRule()->exists($config);
        } catch (AwsException $e) {
            if (! in_array($e->getAwsErrorCode(), ['AccessDenied', 'AccessDeniedException'], true)) {
                throw $e;
            }
            $onDenied(self::awsError($e));
            return false;
        }
    }

    private function customDomains(AppConfig $config): CustomDomains
    {
        return CustomDomains::create($config, $this->aws, $this->dns, $this->sleeper, $this->forceDns, $this->dnsProvider);
    }

    private function tenantRemoval(AppConfig $config): TenantRemoval
    {
        $tenants = $this->tenantDomains($config);
        return new TenantRemoval(
            $this->aws,
            $this->sleeper,
            $tenants->release(...),
            fn (string $functionArn): bool => $this->cloudFrontAccess(new WebFunctions($this->aws->lambdaWeb(), $this->sleeper))->revokeTenant($functionArn),
        );
    }

    public function tenantDomainsStatus(AppConfig $config): ?array
    {
        try {
            $stack = (new Stacks($this->aws->cloudFormation(), $this->sleeper))->describe(TenantDomainStack::stackName($config));
        } catch (AwsException) {
            // Without CloudFormation access the environment shows no tenant domains, as it shows no distribution.
            return null;
        }
        if ($stack === null || ! self::ownsStack($stack, $config) || in_array($stack['status'], Stacks::EMPTY, true)) {
            return null;
        }
        $outputs = $stack['outputs'];
        $values = [];
        foreach (['distribution' => 'DistributionId', 'connectionGroup' => 'ConnectionGroupId', 'target' => 'Target', 'endpoint' => 'RoutingEndpoint'] as $key => $output) {
            if (($outputs[$output] ?? '') === '') {
                return null;
            }
            $values[$key] = $outputs[$output];
        }
        try {
            $tenants = (new TenantInventory($this->aws->cloudFront(), $values['distribution'], $values['connectionGroup'], $config, 'info.tenant_'))->scan();
            return $values + ['tenants' => count(array_filter($tenants, static fn (Tenant $tenant): bool => $tenant->owned)), 'error' => null];
        } catch (\Throwable $e) {
            return $values + ['tenants' => null, 'error' => $e];
        }
    }

    private function tenantMediator(): TenantMediator
    {
        return new TenantMediator($this->aws, $this->sleeper, $this->tenantRuntimeDir);
    }

    private function tenantDomains(AppConfig $config): TenantDomains
    {
        return TenantDomains::create($config, $this->aws, $this->dns, $this->sleeper, $this->dnsProvider, $this->http);
    }

    /**
     * domain() and tenantDomains() both left arco.php while the tenant stack is still there: its distribution
     * keeps serving tenant domains, and releasing the endpoint from CloudFront would let anyone call it with a
     * forged host. Refused before traffic moves or the policy changes; only remove deletes the stack.
     *
     * @throws DeployException deploy.tenant_domains_left
     */
    private function refuseTenantDomainsLeft(AppConfig $config): void
    {
        if ($config->tenantDomainTarget !== null) {
            return;
        }
        $name = TenantDomainStack::stackName($config);
        $stack = (new Stacks($this->aws->cloudFormation(), $this->sleeper))->describe($name);
        if ($stack !== null && self::ownsStack($stack, $config) && ! in_array($stack['status'], Stacks::EMPTY, true)) {
            throw DeployException::make('deploy.tenant_domains_left', ['stack' => $name]);
        }
    }

    /**
     * Whether the domains stack is still there for an environment without domain() whose endpoint is IamAuth.
     * A refused read is a warning, not a silent "no": if the stack is left, its distribution may still invoke
     * the endpoint.
     *
     * @param callable(string, array<string, string|int>): void $step
     */
    private function domainStackLeft(AppConfig $config, callable $step): bool
    {
        try {
            return $this->domainStack($config) !== null;
        } catch (AwsException $e) {
            if (! self::isAccessDenied($e)) {
                throw $e;
            }
            $step('deploy.domain_stack_unreadable', ['stack' => DomainStack::stackName($config), 'function' => $config->functionName(), 'error' => self::awsError($e)]);
            return false;
        }
    }

    /**
     * Domains removed from arco.php may have left their stack behind. Profiles that never used
     * domains may lack CloudFormation permissions, which then means "no stack".
     */
    private function stackExists(AppConfig $config): bool
    {
        return $this->tolerateAccessDenied(fn () => $this->domainStack($config) !== null);
    }

    /** Whether this environment's tenant stack is still there (tenantDomains() may have left arco.php); a refused read means "no stack", like stackExists(). */
    private function tenantStackExists(AppConfig $config): bool
    {
        return $this->tolerateAccessDenied(function () use ($config): bool {
            $stack = (new Stacks($this->aws->cloudFormation(), $this->sleeper))->describe(TenantDomainStack::stackName($config));
            // arco-<app>-X-tenants is also the domains stack of an environment called X-tenants: only ours counts.
            return $stack !== null && self::ownsStack($stack, $config);
        });
    }

    /** @return array{status: string, outputs: array<string, string>, tags: array<string, string>}|null */
    private function domainStack(AppConfig $config): ?array
    {
        return (new Stacks($this->aws->cloudFormation(), $this->sleeper))->describe(DomainStack::stackName($config));
    }

    private static function isAccessDenied(AwsException $e): bool
    {
        return in_array($e->getAwsErrorCode(), ['AccessDenied', 'AccessDeniedException'], true);
    }

    /** @param callable(): bool $check */
    private function tolerateAccessDenied(callable $check): bool
    {
        try {
            return $check();
        } catch (AwsException $e) {
            if (self::isAccessDenied($e)) {
                return false;
            }
            throw $e;
        }
    }
}
