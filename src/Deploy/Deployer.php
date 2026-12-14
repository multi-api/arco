<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Closure;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Package\ConsoleArtifacts;
use Multiapi\Arco\Package\Package;

interface Deployer
{
    /**
     * Before any AWS change of a deploy: reads the `arco:app`/`arco:environment` tags of every resource
     * Arco addresses by name (execution role, web function, console function, workers, scheduler rule)
     * and refuses one that carries another app's or environment's tags, or no tags and no sign that
     * Arco made it, unless the deployer was built with --force. Resources this environment owns that
     * lack the tags get them (step deploy.tags_added).
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException deploy.not_owned, deploy.untagged_resource, deploy.tags_unreadable
     */
    public function checkOwnership(AppConfig $config, Closure $onStep): void;

    /**
     * Before checkOwnership() and any change, read-only, only with layers(): reads each layer version (LayerCheck)
     * and refuses one that is missing, unreadable, built only for other architectures than arm64, or that with
     * $packageBytes (the console zip, which every classic function runs) is provably over Lambda's 250 MB.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException deploy.layer_not_found, deploy.layer_denied, deploy.layer_architecture, deploy.layers_too_large
     */
    public function checkLayers(AppConfig $config, int $packageBytes, Closure $onStep): void;

    /**
     * Right after checkOwnership() and before any change, read-only: checks each queue, bucket and table()
     * table of a config layer entry with `adopt: true` that the resources stack does not own. One whose
     * resource exists under its name must be tagged for this app and environment, or the deploy is refused
     * like one without `adopt`; deployResources() then imports it into the stack (an IMPORT change set) before
     * the update. Nothing is read without such entries.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException deploy.queue_retained, deploy.queue_dlq_retained, deploy.storage_retained,
     *         deploy.bucket_taken, deploy.generic_table_retained, deploy.lookup_denied
     */
    public function checkAdoptions(AppConfig $config, Closure $onStep): void;

    /**
     * Uploads the package and puts the code in place without moving traffic: execution role, a new
     * web revision, and (with $console) the console zip and runtime binary uploaded, the console
     * function (when the console is on) and one worker per queue updated with a published version.
     * The role comes first and carries the config's permissions boundary (step deploy.boundary_set when
     * it is put on an existing role, note deploy.boundary_kept when the config no longer sets the one
     * the role has); a denied role write with a boundary throws deploy.boundary_denied before any
     * function is changed.
     *
     * @param ConsoleArtifacts|null $console null leaves the console function as it is
     * @param array<string, string> $variables final environment variables
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     */
    public function prepare(AppConfig $config, Package $package, ?ConsoleArtifacts $console, array $variables, ?callable $onStep = null): PreparedDeploy;

    /**
     * Event web mode with domain(), after prepare() and before the deploy commands and release(): makes sure the
     * environment's assets bucket exists (AssetsBucket) and uploads the public/ files of the console package to it
     * (step deploy.step_web_assets), so pages of the new version never reference files that are not there yet.
     * attachDomains() routes them and prune() deletes the files neither this deploy nor the one before uses. Any
     * other deploy: no change.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException deploy.web_assets_not_owned, deploy.web_assets_too_many_paths
     */
    public function uploadAssets(AppConfig $config, ?ConsoleArtifacts $console, Closure $onStep): void;

    /**
     * Moves traffic to the prepared revision. The console's live alias is left alone until the
     * revision is verified (activateConsole()), and nothing is pruned (prune()).
     *
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     */
    public function release(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): DeployResult;

    /** Points the console's live alias at $version, once the matching web revision is verified. */
    public function activateConsole(AppConfig $config, string $version): void;

    /**
     * Best effort, once the deploy is verified: deletes old console versions and old packages. A
     * failure (e.g. missing permissions) is reported through $onStep as a warning, never thrown.
     *
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     */
    public function prune(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): void;

    /**
     * Sends traffic back to $revisionId and, when given, the console's live alias back to $consoleVersion
     * and each worker's live alias back to its version in $workerVersions (queue name => version), so an
     * event source mapping never feeds a version that is not live. In event web mode $revisionId is the web
     * function's version; null (its first deploy: no version to go back to) deletes the HTTP API this deploy
     * created (step deploy.web_api_removed, only when it was deleted) and leaves the function. In function mode null
     * changes nothing.
     *
     * @param array<string, string> $workerVersions
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     */
    public function rollback(AppConfig $config, ?string $revisionId, ?string $consoleVersion = null, array $workerVersions = [], ?callable $onStep = null): void;

    /**
     * Once the deploy is verified: points each queue worker's live alias at the version this deploy
     * published and creates or updates its SQS event source mapping (steps deploy.worker_ready,
     * deploy.worker_mapping; warning deploy.queue_other_consumer for another consumer of an existing
     * queue). A queue whose worker fails is a warning (deploy.worker_failed), the others go on. Then
     * deletes the mapping and function of every worker whose queue left arco.php (step
     * deploy.worker_removed). Without queues and without workers left, no change.
     *
     * @param array<string, array{version: string, previous: ?string}> $workerVersions by queue name
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function syncWorkers(AppConfig $config, array $workerVersions, Closure $onStep): void;

    /**
     * Once the deploy is verified: for each http() entry, points the function's live alias at the version this
     * deploy published, makes sure its public Function URL answers the runtime's check, and only then keeps it
     * (steps deploy.http_ready, deploy.http_failed). An entry that fails is a warning and the others go on; one whose
     * clean-up fails too is deploy.http_cleanup_failed. Then deletes the function and URL of every HTTP function of
     * this environment whose entry left arco.php (deploy.http_removed, deploy.http_remove_failed). Without entries
     * and without functions left, no change. HTTP aliases move only here, so rollback() has nothing to put back.
     *
     * @param array<string, array{version: string, previous: ?string}> $httpVersions by http() name
     * @return array<string, array{function: string, url: string}> the entries that passed the check, by http() name
     */
    public function syncHttp(AppConfig $config, array $httpVersions, Closure $onStep): array;

    /**
     * Puts the deployed endpoint behind the configured custom domains (certificate, CloudFront, DNS).
     *
     * @param list<string> $cachedPaths path patterns CloudFront may cache
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     * @param string $healthPath the preset's health path, requested through CloudFront once the endpoint is locked to it
     */
    public function attachDomains(AppConfig $config, DeployResult $result, array $cachedPaths, ?callable $onStep = null, string $healthPath = '/up'): DeployResult;

    /**
     * Event web mode, once the deploy is verified: puts the warm-up rule on the web function's live alias (step
     * deploy.step_web_warm), or deletes it with web(warm: false). Function mode: no change. The caller turns a
     * failure into the warning deploy.web_warm_failed.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function warm(AppConfig $config, DeployResult $result, Closure $onStep): void;

    /**
     * Once the deploy is verified and its domains attached: finishes a switch of web mode by deleting what the other
     * mode left, and only what is this environment's. Event mode: the Web Function <app>-<env> (after the distribution
     * is Deployed on the HTTP API and CloudFront's statement is revoked). Function mode: the warm-up rule, the HTTP
     * API, the assets bucket and the web function <app>-<env>-web (after the distribution is Deployed on the Web
     * Function). Step deploy.step_web_switch; without domain() the address changes (warning deploy.web_url_changed);
     * while a domain stack left from domain() still serves the old mode, it is kept (warning deploy.web_switch_kept).
     * No switch: no change. The caller turns a failure into the warning deploy.web_switch_failed.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function switchWeb(AppConfig $config, DeployResult $result, Closure $onStep): void;

    /** Whether custom-domain resources (the CloudFront stack, a managed certificate) exist for the environment. */
    public function hasDomainResources(AppConfig $config): bool;

    /**
     * Deletes the environment. Ends with DeployException remove.leftovers when anything of it is left (apart from the
     * data it keeps); without $waitInterfaces the execution role of an environment that ran in a VPC is kept on purpose
     * for Lambda to delete the network interfaces (note remove.role_kept_for_interfaces), not a leftover.
     *
     * Customer domains (tenantDomains()) are protected: the mediator function is disabled (reserved concurrency 0, never
     * restored by a remove), the tenants counted, and any tenant is deleted only with $forceTenants, which is true
     * only when --force was given explicitly on the command line (--yes and the typed confirmation never set it).
     * Without it and with tenants the remove stops with remove.tenants_need_force before deleting anything.
     *
     * @param (callable(string, array<string, string|int>): void)|null $onStep
     * @param bool $forceTenants the user explicitly authorized deleting the customer domains of the environment
     * @param bool $eventWebSeen event web mode's API, rule or bucket are listed by tag although arco.php says function
     *     mode and the event web function is gone (a remove of them stopped half way): they are removed too
     */
    public function remove(AppConfig $config, ?callable $onStep = null, bool $waitInterfaces = true, bool $forceTenants = false, bool $eventWebSeen = false): void;

    /**
     * The tenant domains of the environment (arco info): null without an owned tenant stack, or when it cannot be
     * read. `tenants` is the number of customer domains (distribution tenants owned by the environment, every page),
     * null with the reason in `error` when it cannot be established.
     *
     * @return array{distribution: string, connectionGroup: string, target: string, endpoint: string, tenants: int|null, error: \Throwable|null}|null
     */
    public function tenantDomainsStatus(AppConfig $config): ?array;

    /**
     * Event web mode: the status of the classic web function <app>-<env>-web (state, live version) with its HTTP
     * API's host as the domain; null when the function does not exist. Function mode: the Web Function's.
     */
    public function describe(AppConfig $config): ?AppStatus;

    /**
     * The URL that serves the web: the HTTP API's in event web mode, the Web Function's endpoint otherwise; null when
     * there is none (`arco info --resources --json` `web.url`, read without the rest of the status).
     *
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function webUrl(AppConfig $config): ?string;

    /** Whether the environment's console function exists in AWS. */
    public function consoleExists(AppConfig $config): bool;

    /**
     * Deletes the console function of an environment whose console is off (a missing one is fine).
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function removeConsole(AppConfig $config, Closure $onStep): void;

    /**
     * Deletes the scheduler rule and the console alias's invoke permission when the rule exists (step
     * deploy.scheduler_removed); when EventBridge refuses the lookup, warns (deploy.scheduler_unreadable)
     * and deletes nothing.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function removeScheduler(AppConfig $config, Closure $onStep): void;

    /**
     * Once the console's live alias points at this deploy's version: with a scheduler, creates or
     * updates the EventBridge rule invoking that alias (step deploy.scheduler_set); without one,
     * deletes a rule left from before (step deploy.scheduler_removed, nothing when there was none).
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function syncScheduler(AppConfig $config, Closure $onStep): void;

    /**
     * Sets the retention of the web and (when the console is on) console log groups, creating them
     * when missing, and tags each for the environment (a refused tag is the note
     * deploy.log_tags_not_added, the retention is still set). Without a logRetention() setting the default (AwsDeployer::DEFAULT_LOG_RETENTION days) is applied and announced by deploy.log_retention_default, only when it changes a group (new, or with another or no retention; always when the retention cannot be read). Steps: deploy.log_retention, deploy.log_retention_one_day, deploy.log_retention_never (AwsDeployer::logRetentionStep()) deploy.log_retention_default, or deploy.log_retention_default_json for a process app (same params; the hint names arco.json).
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function applyLogRetention(AppConfig $config, Closure $onStep): void;

    /**
     * After the build and before anything else changes: creates or updates the resources stack
     * (ResourcesStack) with the queues, buckets and tables Arco creates, and deletes it once none
     * remain. They are retained: one removed from arco.php, or left when the stack is deleted, stays
     * in AWS with its data (warning steps deploy.queue_kept, deploy.storage_kept, deploy.table_kept);
     * only a resource whose own creating operation rolls back is deleted, new and unused. Nothing happens, no change,
     * without such resources or a stack left from earlier ones (a stack with this name Arco did not
     * create is then left alone).
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException before any change: deploy.queue_retained, deploy.storage_retained or
     *         deploy.table_retained (with an `existing:` reference to use instead) or
     *         deploy.queue_dlq_retained when a resource to create already exists outside the stack;
     *         deploy.bucket_taken when another account (or region) holds a bucket name;
     *         deploy.lookup_denied when the profile may not look a table up; deploy.queue_replaced or
     *         deploy.resource_replaced when a name would change. After the stack fails:
     *         deploy.public_blocked or deploy.public_policy_denied for a refused public bucket policy;
     *         deploy.import_failed when importing the resources of `adopt` entries fails (steps
     *         deploy.step_import, or deploy.step_import_one for one resource, then deploy.queue_adopted,
     *         deploy.storage_adopted or deploy.generic_table_adopted instead of the *_created step, and
     *         deploy.queue_dlq_adopted after the queue's step for an imported dead-letter queue)
     */
    public function deployResources(AppConfig $config, Closure $onStep): void;

    /**
     * Once the deploy is verified: creates the environment's Resource Group `arco-<app>-<env>` (a tag
     * query on arco:app and arco:environment), or updates its query when it differs (step
     * deploy.group_ready, only then: an unchanged group prints nothing). A convenience view: a refused call (deploy.group_denied), a group with the
     * name someone else made (deploy.group_not_ours) or another failure (deploy.group_failed) is a note,
     * never thrown. `remove()` deletes the group last, only when its query is this environment's.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     */
    public function syncGroup(AppConfig $config, Closure $onStep): void;

    /**
     * Every resource of the region tagged for this app and environment (tag:GetResources), sorted by
     * type and name; `retained` says whether `remove()` keeps it. The Tagging API can list a resource for many
     * minutes after it was deleted: $confirmed drops each one `remove()` deletes that a direct read says is gone
     * (one read-only call per such resource; a type without a check, or a check that fails, keeps it).
     *
     * @return list<array{type: string, name: string, arn: string, retained: bool, relations: list<array{type: string, target: string}>, source: ?string, options: ?array<string, mixed>}>
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function resources(AppConfig $config, bool $confirmed = false): array;

    /**
     * Whether each deployed schedule rule of a process app is paused, by schedule name: what `info --resources`
     * reports without reading the rest of the status. Empty for a PHP app or an app without schedule rules.
     *
     * @return array<string, bool>
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function schedulePauses(AppConfig $config): array;

    /**
     * Whether the Laravel scheduler rule (scheduler()) is paused: true when disabled, false when enabled, null without
     * a scheduler or when the rule does not exist. One DescribeRule at most, for `info --resources`.
     *
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function schedulerPaused(AppConfig $config): ?bool;

    /**
     * The Function URL of each http() entry's live alias, by name, without reading the rest of the status: what
     * `info --resources` reports. url is null when the function or its URL does not exist; error is the AWS error
     * code when it could not be read (never "not deployed yet"). Empty without http() entries.
     *
     * @return array<string, array{url: ?string, error: ?string}>
     */
    public function httpStatus(AppConfig $config): array;
}
