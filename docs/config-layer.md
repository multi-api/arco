# Config layer

The config layer is a JSON document that Arco merges over `arco.php` (or, for a [process app](configuration.md#process-runtime-go),
over `arco.json`), or uses alone when there is neither.
It exists for tools that manage resources outside your code (a dashboard, a platform such as Arco Cloud): they write
the queues, buckets, tables, HTTP functions, variables and domains they own into a layer and pass it to Arco at deploy time, and
never edit `arco.php`. Without a layer Arco behaves exactly as before; nothing here changes a deploy that does not
use one.

The layer is a public contract under the [1.x promise](upgrading.md#the-1x-promise): keys, rules and error keys
below are only added to, never renamed or removed.

## Passing a layer

```bash
vendor/bin/arco deploy --env=production --config-layer=layer.json
ARCO_CONFIG_LAYER=layer.json vendor/bin/arco deploy
```

- `--config-layer=<path>` wins over `ARCO_CONFIG_LAYER`. Surrounding whitespace is trimmed, and an empty or blank
  value falls back to the other one: there is no layer only when both are empty.
- Only `deploy`, `package`, `info`, `remove`, `logs`, `resources`, `scheduler:pause`, `scheduler:resume` and `tenants:restore` read the layer. Every other command (`tinker`, `command`,
  `queue:list`, the `arco.php`-editing commands, ...) ignores both the flag and the variable, and the editing commands
  change `arco.php` only.
- A missing or unreadable file is `config.layer_not_found` (`{path}`).
- `--env` may be left out: the layer's environment is used. An `--env` that names another environment fails with
  `config.layer_environment` (`{layer, environment}`).

## The document (schema 1)

```json
{
  "schema": 1,
  "name": "shop",
  "region": "us-east-1",
  "environments": {
    "production": {
      "settings": {
        "account": "123456789012",
        "cache": true,
        "failedJobsTable": true,
        "scheduler": 1,
        "console": true,
        "consoleTimeout": 900,
        "dns": "cloudflare",
        "vpc": { "subnets": ["subnet-a", "subnet-b"], "securityGroups": ["sg-1"], "endpoints": ["s3", "dynamodb"] }
      },
      "variables": { "MAIL_FROM_ADDRESS": "hi@example.com", "STRIPE_SECRET": "arco-ssm:/arco-cloud/shop/production/STRIPE_SECRET" },
      "permissions": [ { "Effect": "Allow", "Action": "dsql:DbConnect", "Resource": "arn:aws:dsql:..." } ],
      "domains": ["shop.example.com"],
      "queues":  { "emails": { "timeout": 60, "tries": 3, "dlq": true } },
      "storage": { "uploads": { "public": ["avatars/"], "adopt": true } },
      "tables":  { "state": { "ttl": "expires_at" } },
      "http":    { "reports": { "routes": ["/api/v1/usage", "/webhooks/*"], "timeout": 30, "memory": 1024, "maxInstances": 5 } }
    }
  }
}
```

### Top level

`schema` (required, must be `1`), `name`, `region` and `environments`. Nothing else. A `schema` that is missing or not
`1` is `config.layer_schema` (`{schema}`).

`environments` has **exactly one** entry, the environment the command works on. The entry has these optional keys,
the same ones `arco.php` produces for an environment, without `runtime` and `deployCommands`, which belong with the
code:

| Key | Type |
|---|---|
| `settings` | object, see below |
| `variables` | object of name to string; values may be `arco-ssm:` / `arco-secret:` references |
| `permissions` | list of IAM statements (objects) |
| `domains` | list of host names |
| `queues` | object of queue name to options |
| `storage` | object of storage name to options |
| `tables` | object of table name to options |
| `schedules` | object of schedule name to options; process apps only |
| `http` | object of HTTP function name to options; Laravel apps only. A layer key only: `arco.json` refuses it (`unknown key`) |

### `settings`

Each key has the type the `arco.php` method stores:

| Key | Type |
|---|---|
| `concurrency`, `timeout`, `maxInstances`, `rateLimit`, `consoleTimeout`, `consoleMemory` | integer |
| `auth`, `logLevel`, `role`, `kmsKey`, `profile`, `certificate`, `cacheDriver`, `account` | string |
| `permissionsBoundary`, `dns` | string or `false` (`dns` is a profile name, `"cloudflare"` or `false`; Route 53 in the deploy account is no `dns` at all) |
| `scheduler`, `logRetention` | integer or `false` |
| `console`, `protected`, `bundleVariables`, `accessLog`, `telemetry`, `releaseDatabaseConnections` | boolean |
| `cache`, `failedJobsTable` | `true`, `false` or `{"existing": "<table>"}` |
| `tenantDomainTarget` | string: the hostname `tenantDomains()` stores (see below) |
| `vpc` | `false` or `{"subnets": [...], "securityGroups": [...], "endpoints": [...]}`, as `vpc()` stores it (`endpoints` a list of services, or `service => id`) |
| `web` | `{"mode": "event", "memory": 1024, "warm": 5, "requestsPerProcess": 250}`, as `web()` stores it: `mode` a string, `memory` and `requestsPerProcess` integers, `warm` an integer or `false`; every key optional (see below) |

`tenantDomainTarget` is the one setting that is valid in a layer and not in `arco.json`: it is what
`tenantDomains('routing.example.com')` stores, so a layer can turn on [tenant domain
routing](configuration.md#tenant-domain-routing). It merges as any setting (equal to `arco.php` is fine, different is a
`config.layer_conflict` of kind `setting` named `tenantDomainTarget`, absent from `arco.php` takes the layer's value
with source `cloud`) and the merged value goes through the usual validation: a hostname, not in `domain()`, and
`domain()` must exist in the same environment, a `domains` entry of the layer counting
(`validation.tenant_domain_target`, `validation.tenant_domain_conflict`, `validation.tenant_domain_requires_domain`).
The key is refused with `config.layer_invalid` on an older Arco (it does not know it), so a tool should gate it on the
app's Arco version. Process (Go) apps cannot use tenant domains in v1: the key in `arco.json` itself is
`config.json_invalid` (unknown key), and one in a layer over a process app is `validation.process_unsupported`
(`{key: "tenantDomainTarget"}`).

`web` sets [event web mode](configuration.md#event-web-mode) (experimental) and is, like `tenantDomainTarget`, valid in
a layer and not in `arco.json`. It merges **per key**, not as one value: each of `mode`, `memory`, `warm` and
`requestsPerProcess` that `arco.php` does not set (at the environment or app level) takes the layer's value, an equal
one is fine, and a different one is a `config.layer_conflict` of kind `setting` named `web.<key>` (`web.mode`,
`web.memory`, ...). An unknown key inside `web` is `config.layer_invalid`. The merged value goes through `web()`'s
validation (`config.web_mode_invalid`, `config.web_memory`, `config.web_warm`, `config.web_requests_per_process`, the
`config.web_event_*` rules), and `"mode": "event"` over a process app fails with `config.web_event_requires_laravel`.
`tenantDomainTarget` and `"mode": "event"` together are valid from Arco 0.36.0
([tenant domains in event web mode](configuration.md#tenant-domains-in-event-web-mode)); an older Arco refuses the pair
with `config.web_event_tenant_domains`.
An older Arco refuses the key (`config.layer_invalid`), so a tool should gate it on the app's Arco version.

### Queues, storage, tables and schedules

Named entries take the options of the `arco.php` methods, plus `adopt` (see
[Adopting retained resources](#adopting-retained-resources)):

| Entry | Option | Type |
|---|---|---|
| queue | `timeout`, `memory`, `maxInstances`, `batchSize`, `tries` | integer |
| queue | `dlq`, `fifo`, `default`, `adopt` | boolean |
| queue | `existing` | string |
| queue | `recursiveLoop` | string: `allow` or `terminate` |
| queue | `maintenance` | string: `run` or `wait` |
| queue | `route` | string; process apps only (`validation.queue_route_php` for PHP apps) |
| storage | `public`, `cors` | list of strings |
| storage | `expire` | object of prefix to integer (days) |
| storage | `existing` | string |
| storage | `default`, `adopt` | boolean |
| table | `ttl`, `existing` | string |
| table | `adopt` | boolean |
| schedule | `every`, `route` | string |
| schedule | `timeout` | integer |
| schedule | `adopt` | boolean |

Each entry is an object (`{}` for all defaults). Not accepted: the deprecated queue `concurrency`, `false` (a layer
cannot remove what `arco.php` declares) and `adopt` together with `existing`. A schedule's `adopt` only hands the name
over from `arco.json` (see [Moving a schedule](#moving-a-schedule)), and a layer with `schedules` on a PHP app fails
with `validation.schedules_php`. What schedule
and queue route options mean is in [Process runtime (Go)](configuration.md#schedules).

### HTTP functions

`http` takes the options of [`http()`](configuration.md#http-functions), keyed by the function's name (the name
becomes `<app>-<env>-http-<name>`):

| Option | Type |
|---|---|
| `routes` | list of strings: exact paths, or prefixes ending in `/*`, written decoded (no `%`). Required, as in `http()` (`config.http_routes_missing` when absent or empty) |
| `timeout`, `memory`, `maxInstances` | integer; Arco's defaults apply when absent (30 s, 1024 MB, no reserved concurrency) |
| `via` | `"url"` (default) or `"domain"`: serve the function through the environment's `domain()` instead of its public Function URL (see [Serving through the domain](configuration.md#serving-through-the-domain); `config.http_via_invalid`, `config.http_via_domain_needs_domain`) |
| `adopt` | boolean |

Each entry is an object, `false` is not accepted and unknown options are `config.layer_invalid`. The merged
configuration goes through the same validation as `http()` in `arco.php` (`config.http_name_invalid`,
`config.http_name_too_long`, `config.http_routes_missing`, `config.http_route_invalid`, `config.http_timeout_invalid`,
`config.http_memory_invalid`, `config.http_max_instances_invalid`, and for `via: "domain"` `config.http_via_invalid`,
`config.http_via_domain_needs_domain`, `config.http_via_domain_too_many_routes`, `config.http_route_taken`,
`config.http_route_cached`) and a layer `http` on a process app fails with
`config.http_requires_laravel`. A name `arco.php` declares is a conflict of kind `http`, except with `adopt: true`:
the entry then waits (`config.layer_adopt_waiting`, kind `http`) until `arco.php` stops declaring the name, and is
used from then on. An HTTP function holds no data and nothing is imported, so `adopt` only avoids the conflict: the
deploy that sees the name in the layer instead of `arco.php` updates the same function in place (same name, same
tags). An entry that leaves the layer is deleted by the next deploy, like one that leaves `arco.php`
(`deploy.http_removed`). A layer without `arco.php` may carry `http` too. `adopt` is not an option of the resolved
function: `info --resources --json` lists `{routes, timeout, memory, maxInstances, via}` with source `cloud`.

### Strictness

Unknown keys, wrong types and JSON that does not parse fail with `config.layer_invalid` (`{path, reason}`), where
`path` is a JSON pointer such as `/environments/production/queues/emails/timeout` (`""` for the document) and the
reason never repeats a value. Values of the right type are then checked by the same validation as `arco.php`, on the
merged configuration.

The strictness is deliberate: an Arco older than a layer's keys refuses the layer instead of silently ignoring part of
it. New keys arrive in later releases without changing `schema`; a breaking change would be `schema: 2`.

## Merging with `arco.php`

Order: Arco defaults, `arco.php` app level, `arco.php` environment level, layer. The layer is checked against the
environment's **resolved** `arco.php` value (an app-level value that the environment overrides or drops does not
count). The layer never overrides: a different value is a conflict and the command stops before any AWS call.

| What | Rule |
|---|---|
| `name`, `region` | The layer's value must equal `arco.php`'s when both are set |
| each `settings` key | Not set by `arco.php` (default) takes the layer's value; equal is fine; different is a conflict. A setting `arco.php` sets to `false` (`scheduler(false)`, `vpc(false)`) counts as set |
| each variable | The same, per name |
| `queues`, `storage`, `tables`, `schedules`, `http` | A name `arco.php` does not declare is added after `arco.php`'s entries; the same name is a conflict, except `adopt`. An environment-level `queue('x', false)` in `arco.php` (`"x": false` in an `arco.json` environment) frees the name: the layer may then declare `x` |
| `domains` | Appended after `arco.php`'s list. A domain in both is not a conflict: it is listed once, with `arco.php` as its source |
| `permissions` | Appended |

`default` among queues and storage follows the usual rule on the merged list: the first one is the default unless one
asks, so `arco.php`'s first queue stays the default.

Every conflict is listed, one per line, in this order of kinds. Each is `config.layer_conflict` with params
`{kind, name, file}`, where `kind` is `name`, `region`, `setting`, `variable`, `queue`, `storage`, `table`, `schedule` or `http` and
`name` is the layer's name or region, the setting's key, the variable's name (never its value) or the queue, storage,
table, schedule or HTTP function name, and `file` is the project's file (`arco.php`, or `arco.json` for a process app). In `--json`, the error carries the first conflict's key and params.

### Over `arco.json`

A process app's `arco.json` is the base configuration, exactly where `arco.php` would be: every rule above applies to
it (read `arco.php` as `arco.json`), and its `name` and `region` may be left to the layer. `runtime` is not a layer key:
the layer cannot change a process app's language, main package or command. `arco.php` and `arco.json` together are
`config.both_files`. The settings a process app cannot use (`console`, `scheduler`, `consoleTimeout`, `consoleMemory`,
`cache`, `failedJobsTable`) are valid layer keys but fail validation with `validation.process_unsupported` (`{key}`):
a tool must not send them for a process app. See [Process runtime (Go)](configuration.md#process-runtime-go).

### Without `arco.php`

With a layer and no `arco.php` (and no `arco.json`), the layer alone is the configuration: `name` and `region` are required
(`config.layer_missing`, `{key}`), the environment is the layer's, and app-level values are Arco's defaults. With
neither, `config.not_found` as always. The prompt to lock the account in `arco.php` after a deploy is skipped.
When the project root also has a `go.mod`, the layer configures a Go [process app](configuration.md#detection),
unless `composer.json` requires both `multiapi/arco` and `multiapi/arco-laravel`.

An environment that `arco.php` does not declare is allowed: the layer adds it, as if `arco.php` had an empty
`->environment('<env>')`.

## Adopting retained resources

Arco keeps queues, buckets and tables when they leave the configuration (`queue:remove`, `remove`, ...). A layer entry
with `adopt: true` takes one of them back. It exists only in the layer; `arco.php` has `existing:` for
resources that were not made by Arco.

- While `arco.php` still declares the name, the layer's entry waits: it is ignored and a note
  `config.layer_adopt_waiting` (`{kind, name, file}`, an NDJSON `warning`; `file` is `arco.php`, or `arco.json` for a
  process app) says so. Remove the name from `arco.php` to hand it over.
- Otherwise the entry is used like any layer entry, and at deploy the resources step decides:
  - the resources stack already owns it: a normal update (the usual hand-over, because the name left `arco.php` in
    the same deploy);
  - nothing with that physical name exists: created as usual;
  - it exists outside the stack and is tagged `arco:app` and `arco:environment` for this app and environment (and
    `arco:resource`, when present, as Arco would write it): **imported** into the resources stack;
  - anything else (unreadable tags, other tags): the same refusal as without `adopt` (`deploy.queue_retained`,
    `deploy.storage_retained`, `deploy.generic_table_retained`, `deploy.bucket_taken`, `deploy.queue_dlq_retained`).
- A queue and its dead-letter queue: each one that exists must pass; if either fails, nothing is imported.
- All checks are reads that run before the first change, so a refusal leaves everything untouched (`deploy --json`
  reports `changed: false`).

An import uses a CloudFormation `IMPORT` change set: the step `deploy.step_import` (`{stack, count}`;
`deploy.step_import_one`, same params, when there is one resource), then `deploy.queue_adopted` (`{queue, name}`),
`deploy.storage_adopted` (`{storage, bucket}`) or `deploy.generic_table_adopted` (`{table, name}`) per resource
instead of `_created`. An imported dead-letter queue adds `deploy.queue_dlq_adopted` (`{queue, name}`, `name` being
the DLQ) after its queue's step, which is `deploy.queue_adopted` when the queue was imported too, else its usual
`_updated` or `_changed`. Imported resources keep their data and are `Retain` during the import; the normal deploy
then applies every option (bucket policy, redrive, TTL) and the usual retention policy. If CloudFormation cannot
import, it rolls the import back and the deploy fails with `deploy.import_failed` (`{stack, reason}`); the resources
stay in AWS with their data. An import cannot add tags to a stack, so when the resources stack does not exist yet
Arco first creates it, tagged, with only a placeholder (`ArcoImportPlaceholder`, an
`AWS::CloudFormation::WaitConditionHandle` that makes nothing), imports into it, and the normal deploy then removes
the placeholder. If the deploy is cut short in between, the stack keeps the placeholder until the next deploy.
Do not run two deploys of the same environment at once.
`deploy.import_failed` is also the refusal of the checks, with `reason` `cloudformation:GetTemplate`, when an import
is due and the template the resources stack runs cannot be read (the import must keep it as it is): nothing is
written. A read the profile is denied during the checks is reported like it is without `adopt`:
`deploy.lookup_denied` (`{permission, name}`) for a refused `dynamodb:DescribeTable`, `deploy.bucket_taken` for a
refused `s3:HeadBucket`, and the usual retained refusal for tags that cannot be read. The permissions an import
needs are in [Permissions for queues](getting-started.md#permissions-for-queues) and [for storage and
tables](getting-started.md#permissions-for-storage-and-tables).

### Moving a schedule

A schedule's EventBridge rule holds no data and its name comes from the app, environment and schedule name alone, so
there is nothing to import: `adopt: true` on a layer schedule only lets the entry wait instead of conflicting. While
`arco.json` declares the name, `arco.json`'s entry is used and `config.layer_adopt_waiting` (`file` `arco.json`) is
noted; once `arco.json` no longer declares it, the layer's `{every, route, timeout}` is used. The deploy updates the
same rule in place (`deploy.schedule_updated`), never deleting and recreating it, and a paused schedule stays paused.
So the layer can declare the schedule with `adopt: true` before the name leaves `arco.json`, and no deploy runs
without it. `adopt` is not an option of the resolved schedule: `info --resources --json` lists it as
`{every, route, timeout}` with source `cloud`.

## Inventory

`arco info --resources --json` (schema 1, keys only added) says where each resource came from:

- every entry of `resources` gains `source`: `arco.php` (app or environment level), `cloud` (the layer), `default`
  (what Arco always makes: web function, execution role, log groups, stacks, resource group) or `null` (tagged for the
  environment but no longer in the configuration, such as a retained queue); and `options`: the resolved options of
  the item the resource belongs to (`toArray()` key names, defaults included), or `null`. A queue's DLQ and worker
  function carry their queue's options. A distribution, its certificate (also a reused one) and its CloudFront
  function carry the domains: `{domains, dns, certificate}`, with `arco.php` as source if any domain comes from there,
  `cloud` if every domain comes from the layer.
  An HTTP function's Lambda (`<app>-<env>-http-<name>`) carries its entry's `source` and `{routes, timeout, memory,
  maxInstances, via}`, like the `http` item of `config`.
  Event web mode's function (`<app>-<env>-web`) carries where `web()` comes from (`arco.php`, `cloud` or `default`)
  and `{mode, memory, warm, requestsPerProcess}`, so a layer's writer can leave an `arco.php` `web()` alone. Left
  over after a switch back to the Web Function, it is `default` with `null` options.
  The console function reports the stored value: `console: null` when only the scheduler turns the console on.
- `variables`: `[{"name", "source"}]`, sorted by name. Never values.
- `config`: every item the resolved configuration declares, deployed or not, `[{kind, name, source, options}]` with
  `kind` one of `queue`, `storage`, `table`, `cache`, `failedJobsTable`, `console`, `scheduler`, `domain`, `tenantDomains`,
  `vpc`, `schedule`, `http` (`name` is the queue, storage, table, schedule or HTTP function name as configured, the domain, or the kind for the
  singletons; a domain's options are `{domain, dns, certificate}`, a schedule's `{every, route, timeout}`, an HTTP function's `{routes, timeout, memory, maxInstances, via}` (listed last), and
  `tenantDomains` (listed after the domains, only when `tenantDomains()` or the layer's `tenantDomainTarget` is
  configured) has `{target}` and the `source` of the target). A queue's
  options have `route`: its route in a process app, `null` in a PHP app. Schedule rules (`events:rule`) are listed as
  resources with their schedule's options.
- `schedules` (0.20.3, after `config`): the same list as `arco info --json` below, `[]` for a PHP app. `paused` is read
  from the schedule rules only, and is `null` when they cannot be read; the rest of the document still shows.
- `scheduler` (0.20.5, after `schedules`): the Laravel scheduler, `{"every": 5, "paused": false}`, or `null` without
  `scheduler()` (and for a process app, which has `schedules` instead). `paused` is `true` when the rule is disabled
  (`arco scheduler:pause`), `false` when enabled and `null` when the rule does not exist or cannot be read (no profile,
  no `events:DescribeRule`); it never fails the command. Only the scheduler rule is read (one `DescribeRule`). It
  carries the same value as `settings.schedulerPaused` in `arco info --json`.
- `tenantDomains` (after `scheduler`, before a possible `error`): the same object as in `arco info --json`,
  `{"distribution", "connectionGroup", "target", "endpoint", "tenants"}`, present only when the environment's tenant
  stack exists and is this environment's (the key is absent otherwise, and for an environment with neither `domain()`
  nor `tenantDomains()`, which makes no extra call). `tenants` is the number of customer domains the environment owns,
  `null` when it could not be counted (`cloudfront:ListDistributionTenants` refused, for example); the stack lookup
  never fails the command. It reads the stack (`cloudformation:DescribeStacks`) and lists the distribution's tenants.
- `http` (0.28, after `tenantDomains`, before a possible `error`): the same object as in `arco info --json`, name to
  `{function, url, routes, memory, timeout, maxInstances}` plus `via` and `served` (0.29: `served` is the list of URLs through the domain, `[]` for `via` `url`) (`{}` without HTTP functions, whether they come from
  `arco.php` or the layer). `url` is the Function URL of the `live` alias, `null` when the function or its URL does not
  exist or no profile resolves, and an entry carries an `error` code when the URL could not be read
  (`lambda:GetFunctionUrlConfig`, one call per function); that never fails the command. Use `config` items of kind
  `http` to tell which entries come from the layer (`source` `cloud`).

`arco info --json` has `runtime` (`{"kind": "php"}`, or `{"kind": "process", "language": "go", "command": [...],
"healthPath": "/"}`) and `schedules`, the resolved schedules: `[{name, every, expression, route, timeout, rule,
paused}]`, where `expression` is the EventBridge expression, `rule` the rule's name and `paused` `true` or `false` from
the rule in AWS (`null` when it is not deployed or cannot be read; `[]` for PHP apps). Each `queues` entry has `route`
(`null` for PHP apps). These keys are added at the end of the document.

`variables` and `config` are present with or without a layer. `arco info` (the table) shows `cloud` in the source
column for what the layer set.

## Listing existing resources in-process

A tool that already runs PHP with Arco installed (Arco Cloud does) can list an environment's existing AWS resources
without the CLI: `arco resources --json` is a thin wrapper around `Multiapi\Arco\Resources\Inventory`.

```php
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Config\ConfigLayer;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Resources\Inventory;
use Multiapi\Arco\Resources\ResourceType;

$config = ConfigResolver::resolve([], 'production', ConfigLayer::load($path))->withAccount($accountId);
$aws = new AwsClients(null, (string) $config->region, ['credentials' => $readOnlyCredentials]);
$inventory = new Inventory('cloud');
$types = $inventory->collect($config, $aws, null, ResourceType::cases(), function (ResourceType $type): void {});
```

- `ConfigResolver::resolve([], ...)` is the configuration from the layer alone; pass `arco.php`'s array instead of `[]`
  when there is one. The account must be set (`withAccount()`): it names Arco's code bucket, which is hidden.
- `new Inventory(string $deployLabel, ?string $dnsLabel = null)`: the labels say who saw each hosted zone (`profile`
  in the zone's details). `collect()`'s third argument is the DNS account's clients, or `null`; the last one is called
  before each type is listed.
- `collect()` returns the `types` of `arco resources --json`, keyed by type: `['ok' => true, 'items' => list<ResourceItem>]`
  or `['ok' => false, 'error' => ['key' => ..., 'params' => [...]]]`. `ResourceItem::toArray()` is exactly an item of
  the JSON, `apply` included. Errors and `$inventory->warnings` (read it after `collect()`) are the JSON's without
  `message`. The top-level `vpc` of the JSON is not part of `collect()`: read `$config->vpc`.
- Only `List*`, `Describe*` and `Get*` calls are made; the permissions are in
  [Permissions for `arco resources`](getting-started.md#permissions-for-arco-resources).
- `Inventory`, `ResourceItem`, `ResourceType` and the `resources.*` error and warning keys are public API: within 0.x
  they are only added to, and a change that is not an addition comes in a minor release with a CHANGELOG entry; from
  1.0 they follow the [1.x promise](upgrading.md#the-1x-promise). `tests/Unit/Commands/fixtures/resources-contract.json`
  in the repository is the shared contract: the test suite checks both the command and `collect()` against it.

## Errors

| Key | Params | When |
|---|---|---|
| `config.layer_not_found` | `path` | The file does not exist or cannot be read |
| `config.layer_schema` | `schema` | `schema` missing or not `1` |
| `config.layer_invalid` | `path`, `reason` | Parse error, unknown key, wrong type |
| `config.layer_missing` | `key` | No `arco.php` and no `name` or `region` in the layer |
| `config.layer_environment` | `layer`, `environment` | `--env` is not the layer's environment |
| `config.layer_conflict` | `kind`, `name`, `file` | The layer sets differently what `arco.php` or `arco.json` (`file`) sets (one error per conflict) |
| `config.layer_adopt_waiting` | `kind`, `name`, `file` | Note: an `adopt` entry waits for `arco.php` or `arco.json` (`file`) to let go of the name |
| `config.both_files` | | The project has both `arco.php` and `arco.json` |
| `config.json_invalid` | `pointer`, `reason` | `arco.json`: parse error, unknown key, wrong type |
| `config.json_missing` | `key` | Neither `arco.json` nor the layer sets `name` or `region` |
| `config.json_runtime_missing`, `config.json_php_runtime` | | `arco.json` without `runtime` and without `go.mod`; `runtime.kind` `php` |
| `config.env_required` | | `arco.json` declares no environments and the command has neither `--env` nor a layer |

With `--json`, an error's `error` object carries `params` when the error has any (so far `config.layer_conflict`,
with `{kind, name}`); the key is always there. Params are only ever added to.
