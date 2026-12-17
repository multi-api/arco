# Configuration reference

`arco.php` at the project root returns an `App`:

```php
<?php

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\Runtime;

return App::make('myapp')
    ->region('us-east-1')
    ->concurrency(48)
    ->runtime(fn (Runtime $r) => $r
        ->php('8.5')
        ->workers(4)
        ->maxThreads(64)
        ->phpIni(['memory_limit' => '512M']))
    ->exclude(['docs/**'])
    ->environment('staging', fn (Environment $env) => $env
        ->maxInstances(2)
        ->variables(['APP_ENV' => 'staging', 'APP_KEY' => 'arco-ssm:/myapp/staging/app-key']))
    ->environment('production', fn (Environment $env) => $env
        ->account('222222222222')
        ->concurrency(64)
        ->variables(['APP_ENV' => 'production', 'APP_KEY' => 'arco-ssm:/myapp/production/app-key']));
```

The file is loaded in a separate PHP process. Validation runs before any build or AWS call.

A Go app (or another program that serves HTTP on a port) uses `arco.json` instead: see
[Process runtime (Go)](#process-runtime-go).

Upgrading from an earlier Arco? [Upgrading](upgrading.md) lists every change to `arco.php` per version, and what
1.x keeps stable.

## Names and ownership

Arco names every resource after `<app>-<env>`: the web function `<app>-<env>`, the console function
`<app>-<env>-console`, one worker `<app>-<env>-queue-<queue>` per queue, one HTTP function `<app>-<env>-http-<name>` per `http()` entry, the execution role
`arco-<app>-<env>`, the scheduler rule `arco-<app>-<env>-scheduler`, the stacks `arco-<app>-<env>` and
`arco-<app>-<env>-resources`. So that these names never collide across apps and environments:

- app and environment names must not end in `-console`, `-resources`, `-scheduler` or `-host`, and must
  not contain `-queue-`. The same holds for `<app>-<env>` as a whole when it would name another app's
  resource: app `shop-prod` with environment `queue-emails` (a worker of `shop`/`prod`), app `shop-eu` with
  environment `console` (the console function of `shop`/`eu`), app `shop-prod` with environment `http-x` (an HTTP function of `shop`/`prod`). `-http-` (or a name ending in `-http`, whose console and workers would be HTTP entries) is refused only where it could belong to another environment's HTTP function, that is when what comes before it contains a hyphen (`shop-prod-http-x`, `shop` + `prod-http`); `my-http-api` and `my-http` + `prod` are fine. Validation blames the app name, the environment name, or the pair, by where the `-http-` lies. Validation names the rule that a name breaks.
- hyphens are otherwise allowed, so app `shop-eu` with environment `prod` and app `shop` with environment
  `eu-prod` share every name. Arco tells them apart by the `arco:app` and `arco:environment` tags it puts
  on everything it creates: before a deploy changes, or `arco remove` deletes, a function, role or
  scheduler rule, Arco reads its tags and refuses (before changing anything) when they belong to another
  app or environment. A resource with Arco's name but no tags is refused too, unless Arco's own
  description is on it (every Arco version wrote one): then it is this environment's, and the deploy adds
  the tags. `arco deploy --force` overrides a refusal and tags the resource for this environment; it is
  dangerous, so use it only for a resource you know is yours. `arco remove` has no override: it never
  deletes another environment's resources. `arco command`, `arco tinker` and `scheduler:pause`/`scheduler:resume`
  check the console function or scheduler rule the same way, with no override, before they run or change
  anything. An untagged web function counts as Arco's only when its live revision carries Arco's description
  and its zip sits under this environment's `<app>/<env>/` prefix in the code bucket.
- every environment also gets an AWS Resource Group `arco-<app>-<env>` (a tag query on `arco:app` and
  `arco:environment`), so the AWS console shows its resources together; `arco info --resources` lists them in
  the terminal (also `--json`), and `arco remove` prints the same list before it asks. The group is a
  convenience: without `resource-groups:*` permissions the deploy and the remove print a note.

### One region per app

An app and its environments live in the region of `region()` (app level only). The execution role, the
CloudFront function and the bucket names are account-wide, so moving a deployed environment to another
region would leave the old function running with a role rewritten for the new one. Arco tags each new
execution role with `arco:region`, and `arco deploy` refuses, before any change and even with `--force`, when
an existing role carries another region than `region()`. For a second region, use another environment name. A role
created by an Arco before 0.9 has no `arco:region` tag: the next deploy adds it.

## Inheritance

Every setting resolves as: **Arco default < app level < environment level**. `variables()` and
`phpIni()` merge by key (later levels win per key); scalar settings are replaced. `arco info`
shows each resolved value with its source (`default`, `app` or `environment`).

Settings, `variables()`, `permissions()`, `runtime()` and the custom domain methods can be set at app level or inside `environment()`.
`domain()` is the exception to per-key merging: an environment's domain list replaces the app's list as a whole.
`queue()` merges by queue name: an environment's options for a queue go over the app's, and `queue(name, false)` drops it there.
`storage()` and `table()` merge by name the same way (`storage(name, false)`, `table(name, false)` drop one); `cache()` and `failedJobsTable()` are settings
like the others (an environment's call replaces the app's, and `cache(false)` turns it off there).
`region()`, `exclude()` and `include()` exist only at app level; `account()` only on an environment.

## Config layer

`deploy`, `package`, `info`, `remove`, `logs`, `scheduler:pause` and `scheduler:resume` also accept a JSON config layer (`--config-layer=<path>` or
`ARCO_CONFIG_LAYER`) that adds queues, buckets, tables, HTTP functions, variables, domains and settings (and, for process apps,
schedules) on top of `arco.php` or `arco.json`, or replaces them when there is none. It never overrides `arco.php`: a different value is an error. The format, the merge
rules and `adopt` are in [Config layer](config-layer.md).

## Settings

| Method | Default | Maps to |
|---|---|---|
| `App::make(name)` | required | App name. Function name is `<app>-<env>` (max 56 chars, so that the console function `<app>-<env>-console` fits Lambda's 64; lowercase letters, digits, hyphens, starting with a letter; see [Names and ownership](#names-and-ownership)) |
| `region(string)` | required | AWS region; must be one of us-east-1, us-east-2, us-west-2, ap-northeast-1, eu-west-1, or sa-west-1 with `web('event')` (it has no Lambda Web Functions: `validation.region_event_only`); app level only (see [One region per app](#one-region-per-app)) |
| `concurrency(int)` | AWS default (64) | Upper bound of requests each instance handles at once: revision `maxConcurrencyPerEnvironment` (1 to 128). Lambda applies its own dynamic limit below it |
| `timeout(int)` | 30 | Revision `timeoutSeconds` (3 to 900), and PHP's `max_execution_time` for web requests ([Responses](#responses)); in [event web mode](#event-web-mode) the function's timeout, 3 to 29, default 28 |
| `maxInstances(int)` | unset | Maximum running instances of the function: endpoint `scalingConfig.maxEnvironments` (2 to 10000); in [event web mode](#event-web-mode) the function's reserved concurrency |
| `rateLimit(int)` | unset | Endpoint `throttleConfig.rateLimit` (requests per second: 100 to 1000 in steps of 100, or 2000 to 10000 in steps of 1000); in [event web mode](#event-web-mode) the rate and burst of the HTTP API's stage |
| `auth('public'\|'iam')` | `public` | Endpoint `authType`: `public` is `ApplicationManaged`, `iam` is `IamAuth` |
| `logLevel(string)` | `info` | Revision log level: trace, debug, info, warn, error, fatal |
| `role(arn)` | managed | Your own execution role ARN instead of the managed `arco-<app>-<env>` role |
| `permissionsBoundary(string\|false $policyArn)` | unset | IAM permissions boundary (a policy ARN) on the managed execution role `arco-<app>-<env>`; `false` at environment level clears an app-level one; overridden on the deploy host by `--permissions-boundary` or `ARCO_PERMISSIONS_BOUNDARY`; cannot be combined with `role()` (see [Permissions boundary](#permissions-boundary)) |
| `kmsKey(arn)` | unset | Revision `kmsKeyArn` |
| `profile(string)` | unset | AWS profile for the environment. Without it, the first deploy asks and remembers the answer in `.arco/local.php`, not in `arco.php` (see [Choosing the AWS profile](getting-started.md#choosing-the-aws-profile)) |
| `account(string)` | written on first deploy | 12-digit account lock; environment level only |
| `variables(array)` | preset defaults | Revision environment variables. Names starting with `ARCO` are reserved for Arco and refused (except `ARCO_TELEMETRY_DISABLE`, see [Telemetry](telemetry.md)); Lambda's own (`AWS_REGION`, `AWS_LAMBDA_*`, ...) too |
| `bundleVariables(bool = true)` | off | Keep the variables in one S3 object instead of the Lambda environment, which AWS caps at 4 KB per function (see [Bundled variables](#bundled-variables)); `bundleVariables(false)` at environment level clears an app-level one |
| `permissions(array)` | `[]` | Extra IAM statements for the managed execution role (below) |
| `exclude(array)` / `include(array)` | preset rules | Packaging globs (below) |
| `domain(string\|array)` | none | Custom domains served through CloudFront (below); lowercase hostnames, no wildcards, at most 10 |
| `web(string $mode, memory: ?int, warm: int\|false\|null, requestsPerProcess: ?int, api: ?string)` | `function` | How the environment's web is served: `'function'`, the Lambda Web Function, or `'event'`, a classic Lambda function `<app>-<env>-web` behind an API Gateway HTTP API (`api: 'http'`, the default) or REST API (`api: 'rest'`), kept warm by a scheduled ping; Laravel apps only; experimental (see [Event web mode](#event-web-mode)) |
| `http(name, routes: [...], timeout: ?int, memory: ?int, maxInstances: ?int, via: ?string)` | none | A plain Lambda function with its own public Function URL that serves only the listed routes (`via: 'domain'` serves it only through the environment's `domain()`; needs `domain()`, at most 75 CloudFront path patterns in all: an exact route takes two, a prefix one; routes limited to CloudFront's path characters, no `/*`) of the app (see [HTTP functions](#http-functions)); Laravel apps only; `http(name, false)` drops an app-level entry from an environment |
| `tenantDomains(string $target)` | none | Declare a routing hostname for customer domains; needs `domain()`; experimental (see [Tenant domain routing](#tenant-domain-routing)) |
| `dns(string\|false $dns)` | Route 53 in the deploy account | `dns('profile')`: Route 53 in the account of that AWS profile; `dns('cloudflare')`: Cloudflare (see [Cloudflare](#cloudflare)), so a profile named `cloudflare` cannot be used here; `dns(false)`: DNS is elsewhere, Arco prints the records |
| `deployCommands(array)` | `[]` | Commands run on the console function during every deploy, before traffic moves; an environment's list replaces the app's |
| `console(bool = true, ?int timeout, ?int memory)` | off | Deploy the console function (`arco command`, `arco tinker`, `deployCommands()`); `console(false)` deletes an existing one on the next deploy; a scheduler implies it. `timeout:` is in seconds (3 to 900, default 900), `memory:` in MB (128 to 10240, default 2048); giving either also turns the console on |
| `scheduler(int\|false)` | off | Run Laravel's `schedule:run` every N minutes (1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30 or 60), aligned to the UTC clock; needs the console, which it turns on |
| `accessLog(bool = true)` | off | One JSON line per HTTP request in the web function's log, written by the runtime for every request, static files and requests Laravel never sees included (see [Access log](#access-log)); `accessLog(false)` at environment level clears an app-level one |
| `releaseDatabaseConnections(bool = true)` | off | Close the database connections after every web request and every queue invocation, so a database that pauses when idle (Aurora Serverless v2 at 0 ACU) can pause while the functions stay warm (see [Releasing database connections](#releasing-database-connections)); `releaseDatabaseConnections(false)` at environment level clears an app-level one |
| `telemetry(bool = true)` | on | Anonymous invocation counts sent by the runtime: kind, Arco version, region and a count, nothing that identifies you or the app (see [Telemetry](telemetry.md)); `telemetry(false)` turns them off, as do `ARCO_TELEMETRY_DISABLE=1` in the shell that runs `arco deploy` and `'ARCO_TELEMETRY_DISABLE' => '1'` in `variables()` |
| `logRetention(int\|false)` | 30 | Days CloudWatch keeps the web, console, queue worker and HTTP function logs (1, 3, 5, 7, 14, 30, 60, 90, 120, 150, 180, 365, 400, 545, 731, 1096, 1827, 2192, 2557, 2922, 3288 or 3653); `false` = never expire; not set = 30 days |
| `protected(bool = true)` | on for `production` | Ask for confirmation before `arco tinker`, `arco command`, `arco remove` and `arco queue:dlq --redrive`; `--yes` answers it, and without a terminal it is required (CI: `arco command "migrate --force" --env=production --no-interaction --yes`). Deploy commands (`deployCommands()`, `arco deploy --migrate`) are not asked. `protected(false)` turns it off |
| `certificate(arn)` | looked up or requested | ACM certificate ARN in `us-east-1` to use for the domains |
| `queue(name, ...)` | none | An SQS queue and the worker function that runs its jobs (see [Queues](#queues)); `queue(name, false)` drops an app-level queue from an environment |
| `storage(name, ...)` | none | An S3 bucket, used as a Laravel disk (see [Storage](#storage)); `storage(name, false)` drops an app-level storage from an environment |
| `cache(bool = true, existing: ?string, driver: 'dynamodb')` | off | A DynamoDB table for Laravel's cache (see [Cache and failed-jobs tables](#cache-and-failed-jobs-tables)) |
| `failedJobsTable(bool = true, existing: ?string)` | off | A DynamoDB table for Laravel's failed jobs (same section) |
| `table(name, ttl: ?string, existing: ?string)` | none | A DynamoDB table of your own (`PK`/`SK` strings, on demand) for the app to use through the AWS SDK (see [Tables](#tables)); `table(name, false)` drops an app-level table from an environment |
| `layers(array $arns)` | none | Lambda layers (layer version ARNs) on the console, the queue workers, the HTTP functions and the event mode web function, not on the Web Function; at most 5, in the app's region, for arm64; an environment's list replaces the app's, `layers([])` clears it (see [Lambda layers](#lambda-layers)) |
| `vpc(subnets: [...], securityGroups: [...], endpoints: [...], ipv6: false)` | none | Run the environment's Web Function, console, scheduler and workers inside your VPC through a Lambda network connector (see [VPC](#vpc)); 1 to 16 subnets and 1 to 5 security groups; `endpoints:` makes sure S3 and/or DynamoDB go through free gateway endpoints (see [Gateway endpoints](#gateway-endpoints)); `ipv6: true` lets the functions use IPv6 for outbound traffic in dual-stack subnets (see [IPv6](#ipv6-dual-stack-subnets)); `vpc(false)` at environment level clears an app-level `vpc()` |

An *environment* in Arco is an `environment()` in `arco.php` (staging, production), each deployed as
its own Web Function (or, in [event web mode](#event-web-mode), its own classic function behind an HTTP API). AWS calls one running copy of a function an *execution environment*; Arco calls
that an **instance**, so `maxInstances()` caps how many instances one Arco environment runs.

Variable names must be letters, digits and underscores (not starting with a digit); names
reserved by Lambda are rejected: `_HANDLER`, `_X_AMZN_TRACE_ID`, `AWS_REGION`, `AWS_DEFAULT_REGION`, `AWS_EXECUTION_ENV`, `AWS_ACCESS_KEY`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_SECRET_KEY`, `AWS_SESSION_TOKEN`, `LAMBDA_TASK_ROOT`, `LAMBDA_RUNTIME_DIR` and anything starting with `AWS_LAMBDA_` or `AWS_XRAY_`. Every name
starting with `ARCO` is reserved for Arco and rejected too, so a variable Arco adds later never collides with
one of yours. The one exception is `ARCO_TELEMETRY_DISABLE`, a switch you may set (see [Telemetry](telemetry.md)). Values may be references (`arco-ssm:...`, `arco-secret:...`).

### Variables Arco sets

| Variable | Where | Value | Status in 1.x |
|---|---|---|---|
| `ARCO` | web, console and worker functions; `arco init` and `arco scheduler:set` reading the schedule | `1` | stable: test it in your app (`env('ARCO')`) |
| `ARCO_APP` | web, console and worker functions | the app name | stable |
| `ARCO_ENV` | web, console and worker functions | the environment name | stable |
| `ARCO_BUILD` | the preset's build commands (`php artisan event:cache`) on your machine | `1` | stable: test it in code that runs during the build |
| `ARCO_QUEUES`, `ARCO_STORAGE` | web, console and worker functions, with queues / storage | JSON maps, see [Queues](#several-queues-and-onqueue) and [Laravel disks](#laravel-disks) | stable for `multiapi/arco-laravel`; their JSON shape may gain keys |
| `ARCO_CACHE_TABLE`, `ARCO_FAILED_JOBS_TABLE` | web, console and worker functions, with the tables | the table name, see [Cache and failed-jobs tables](#cache-and-failed-jobs-tables) | stable for `multiapi/arco-laravel` |
| `ARCO_QUEUE_<NAME>_URL` | web, console and worker functions of a [process app](#process-runtime-go), one per queue | the queue's URL | stable: read it in your app |
| `PORT`, `HOST` | the process of a [process app](#the-port-contract) | `8000` (`8001` when an [Arco Cloud front extension](cloud-extensions.md) is present), `127.0.0.1` | stable: always listen on `$PORT`, never a hard-coded port |
| `ARCO_TABLES` | web, console and worker functions, with `table()` | JSON map `{"<name>": "<table>"}`, see [Tables](#tables) | stable: read it in your app; its JSON shape may gain keys |
| `ARCO_WORKER_QUEUE`, `ARCO_QUEUE_ROUTE`, `ARCO_QUEUE_FIFO`, `ARCO_SCHEDULES`, `ARCO_QUEUE_TRIES`, `ARCO_QUEUE_MAX_RECEIVES`, `ARCO_QUEUE_MAINTENANCE`, `ARCO_BINARY_BUCKET`, `ARCO_BINARY_KEY`, `ARCO_BINARY_SHA256`, `ARCO_PHP_BINARY`, `ARCO_TMP`, `ARCO_S3_ENDPOINT`, `ARCO_BOOT_STARTED_AT` | the runtime of the console and worker functions | | internal: may change in any release, do not read them |
| `ARCO_TIMEOUT` | the web function | `timeout()` in seconds; the runtime sets PHP's `max_execution_time` from it | internal: may change in any release, do not read it |
| `ARCO_WEB_MODE`, `ARCO_ORIGIN_SECRET`, `ARCO_REQUESTS_PER_PROCESS` | the function `<app>-<env>-web` of [event web mode](#event-web-mode) | `event`; the origin secret (with `domain()`); `requestsPerProcess:` | internal: may change in any release, do not read them |
| `ARCO_REQUEST_ID` | each command the console function runs (with `_X_AMZN_TRACE_ID`, the invocation's trace header) | the Lambda invocation id | internal: `multiapi/arco-laravel` shares it in the log context ([Log context](#log-context)); read `context.requestId` instead |
| `ARCO_VARIABLES` | web, console and worker functions, with `bundleVariables()` | `s3://<code bucket>/variables/<app>/<env>/<sha256>.json` | internal: may change in any release, do not read it |

Arco also sets the Laravel variables of the features you use (`QUEUE_CONNECTION`, `SQS_*`, `FILESYSTEM_DISK`,
`AWS_BUCKET`, `AWS_URL`, `CACHE_STORE`, `DYNAMODB_CACHE_TABLE`, `QUEUE_FAILED_DRIVER`; see each section) and the
preset's defaults ([Laravel preset](#laravel-preset)); your own `variables()` win over those. `ARCO_LANG` is
not set by Arco: it is read on your machine to pick the CLI's language.

### Bundled variables

Lambda caps a function's environment variables at 4 KB (names and values together). An app with many variables,
long values or several queues, buckets and tables (whose `ARCO_QUEUES`, `ARCO_STORAGE` and `ARCO_TABLES` maps grow
with them) can go over it, and the deploy then fails with `InvalidParameterValueException` from Lambda. Moving long
values to `arco-ssm:` references barely helps: a reference is about as long as many values. `bundleVariables()`
takes the variables out of the Lambda environment:

```php
->environment('staging', fn (Environment $env) => $env
    ->bundleVariables()
    ->variables([...]))
```

- **On deploy**, after the execution role and before any function, Arco writes every variable except `ARCO`,
  `ARCO_APP` and `ARCO_ENV` (Arco's maps and the Laravel variables it sets included) to one JSON object in the code
  bucket, `variables/<app>/<env>/<sha256>.json`, named after the SHA-256 of its content. The web revision, the
  console and every queue worker keep only `ARCO`, `ARCO_APP`, `ARCO_ENV`, their own runtime variables
  (`ARCO_WORKER_QUEUE`, ...) and `ARCO_VARIABLES`, the object's `s3://` address: a few hundred bytes whatever
  `variables()` holds. `arco-ssm:` and `arco-secret:` references go into the object as they are written, never
  resolved, so the object holds no secret that the Lambda environment would not have held.
- **At cold start** the web, console and worker runtimes read the object (one S3 `GetObject` in the region, tens of
  milliseconds), check it against the SHA-256 in its name, and add its variables to the process environment, then
  resolve the `arco-ssm:` / `arco-secret:` references, those inside the object included, as before. A variable the
  real environment already has is never replaced. The app sees the variables as ordinary environment variables
  (`env()`, `getenv()`, libraries reading the process environment). A missing, unreadable or altered object stops
  the cold start with an error naming the object (a `fatal` log line on the web function, the init error
  `Arco.InitError` / `Arco.WorkerInit` on the console and the workers), never a start with some variables missing.
- **Rollback.** Each function version and web revision points at the object of its own deploy, so `arco rollback`
  (and the automatic rollback of a failed verification) brings back exactly the variables that version was
  deployed with. After a verified deploy Arco deletes the environment's older objects, keeping the 20 newest and
  the one in use, as for the packages.
- **Encryption.** The object is encrypted at rest by the code bucket (SSE-S3), or with your key under `kmsKey()`
  (SSE-KMS), like the Lambda environment it replaces. Whoever may read the code bucket may read it: keep secrets as
  `arco-ssm:` / `arco-secret:` references, as without the option.
- **Permissions.** The managed execution role may `s3:GetObject` the environment's objects
  (`arn:aws:s3:::arco-<account>-<region>/variables/<app>/<env>/*`, statement `ArcoVariables`) whether the option is
  on or not, so a rollback to a version deployed with it works after `bundleVariables(false)`; with `kmsKey()` also
  `kms:Decrypt` on that key through S3 (`ArcoVariablesDecrypt`). With your own `role()`, grant both yourself. The
  deploy profile needs `s3:PutObject` on the code bucket (already in the [minimal permissions](getting-started.md#minimal-iam-permissions))
  and, with `kmsKey()`, `kms:GenerateDataKey` on the key.
- **Switching** it on or off takes effect on the next deploy; nothing else changes. Without `bundleVariables()`
  every variable stays in the Lambda environment, exactly as before.

### Named arguments

`queue()`, `storage()`, `table()`, `cache()`, `failedJobsTable()`, `console()`, `http()` and the `Runtime` methods documented with
named arguments (`workers()`, `binary()` with `php:`) are covered by the 1.x promise with those names: write
`->queue('emails', timeout: 120)` or `->console(timeout: 300)`. For every other method only the positional form
is covered (`->maxInstances(10)`, not `->maxInstances(count: 10)`), and the order of the options after a queue's,
a storage's or a table's name is not: name them (`->table('state', ttl: 'expires_at')`; a positional
`->table('state', 'expires_at')` is a type error). `toArray()` on `App`, `Environment` and `Runtime` and `Runtime::mode()` are
internal. See [The 1.x promise](upgrading.md#the-1x-promise).

### Deploy commands

Each `deployCommands()` entry is an artisan command line for the Laravel preset (the runtime runs
`php artisan <entry>`), or a script and its arguments for plain PHP (`bin/console app:sync`). They run one
by one and the first failure stops the deploy, so for Laravel apps `arco deploy` and `arco init` warn about
entries that cannot work on Lambda:

- Entries starting with `artisan` or `php artisan`: Arco runs artisan for you, so `artisan migrate` would
  run `php artisan artisan migrate` and fail. Write `migrate --force`.
- Commands that write into the code directory, which is read-only on Lambda (`/var/task`), and fail:
  `config:cache`, `route:cache`, `event:cache`, `optimize`, `storage:link`. The build already runs
  `event:cache`.
- Commands that do nothing on Lambda: `config:clear`, `route:clear`, `event:clear`, `optimize:clear`.
  The files they delete are in the read-only code directory, so they exit without error and change
  nothing (`optimize:clear` still runs `cache:clear` and `view:clear`; run those directly if you need them).
  `view:cache` and `view:clear` work: compiled views live under `LARAVEL_STORAGE_PATH` (`/tmp`).
- Commands Laravel asks to confirm in production without `--force` (nobody can answer):
  `migrate`, `migrate:rollback`, `migrate:reset`, `migrate:fresh`, `migrate:refresh`, `db:seed`,
  `db:wipe`, `key:generate`, `queue:clear`. Write `migrate --force`.
- `migrate:fresh`, `migrate:refresh`, `migrate:reset` and `db:wipe` drop every table on each deploy:
  they almost never belong in `deployCommands()`; run them once with `arco command` if you must.

### Sizing

Lambda decides how many requests each instance gets with a dynamic limit based on the instance's
resource usage, and keeps spare warm instances ahead of traffic. `concurrency()` only caps that limit
(AWS default: 64), so Arco leaves it unset unless you set it.

Measured on a production Laravel app, through CloudFront over HTTP/2, ramping to 100 concurrent
requests (`/up`):

| `concurrency` | throughput at 100 concurrent | p95 | errors | instances started |
|---|---|---|---|---|
| 32 | 723 req/s | 142 ms | 0 | 41 |
| unset (AWS 64) | 729 req/s | 138 ms | 0 | 13 |

Forcing a low value gave the same throughput with three times the instances (more memory billed, more
database connections). A single instance with no Lambda routing in front of it (Docker, 2 vCPU / 2 GB,
full Inertia page) peaked at ~190 req/s around 16 concurrent requests, CPU-bound; so set a lower
`concurrency()` only for CPU-heavy apps whose latency grows with load. Use `maxInstances()` to cap
instances (cost, database connections).

## Changing settings from the CLI

`arco set <key> <value>` and `arco unset <key>` edit `arco.php` for you:

```bash
vendor/bin/arco set concurrency 16 --env=production
vendor/bin/arco set max-instances 20 --env=production
vendor/bin/arco set rate-limit 100 --env=production
vendor/bin/arco set timeout 28 --env=production
vendor/bin/arco set log-level debug --env=production
vendor/bin/arco unset rate-limit --env=production
vendor/bin/arco set timeout 60 --app          # app level (all environments)
```

| Key | Method | Accepted values |
|---|---|---|
| `concurrency` | `concurrency(int)` | 1 to 128 |
| `max-instances` | `maxInstances(int)` | 2 to 10000 |
| `rate-limit` | `rateLimit(int)` | 100–1000 (steps of 100) or 2000–10000 (steps of 1000) |
| `timeout` | `timeout(int)` | 3 to 900 |
| `log-level` | `logLevel(string)` | trace, debug, info, warn, error, fatal |
| `console-timeout` | `console(timeout:)` | 3 to 900 |
| `console-memory` | `console(memory:)` | 128 to 10240 |

- Pass exactly one of `--env=<name>` or `--app`. With a single environment and neither flag, that
  environment is used (and Arco says so).
- The value is checked with the same rules as validation before anything is written.
- `set` adds or replaces the `->method(value)` call in the environment's `fn (Environment $env) => $env ...`
  closure (a bare `->environment('x')` becomes one), or on the `App::make(...)` chain with `--app`.
  `console-timeout` and `console-memory` write the `timeout:` and `memory:` options of `->console(...)`. With `--app`, Arco warns
  about environments that set their own value, since the app-level value does not apply there.
- `unset` removes the call so the app-level or default value applies. If the setting is not set at
  that level, it says so and changes nothing.
- The edit is tokenizer-based and safe: the new file is checked with `php -l`, written atomically,
  then loaded again to confirm that only that setting changed (otherwise the original is restored).
  When the call has a shape Arco does not edit safely (a value built from variables or functions,
  named arguments, the call written twice, an app built in several statements), nothing is written and the
  command prints the line to change by hand, exiting non-zero.
- Only `arco.php` changes: run `arco deploy --env=<env>` to apply. (`scheduler:set` and `scheduler:remove`
  can also apply their change at once with `--apply`, see [Scheduler](#scheduler).)

## Using resources you already have

`arco resources --env=<env>` lists what the account already has and could be used by this environment: subnets,
security groups, gateway endpoints (`vpc()`), buckets (`storage()`), queues (`queue()`), tables (`table()`, `cache()`,
`failedJobsTable()`), ACM certificates (`certificate()`) and Route 53 zones. It only reads. In a terminal it asks you
to confirm the account, profile and region first (the default profile may be a personal account), lists one type
after another and lets you tick what to use; it then runs the commands below for you, which are the only thing that
writes, and only `arco.php`.

```bash
vendor/bin/arco resources --env=staging                       # the picker (in a terminal) or a plain list
vendor/bin/arco resources --env=staging --type=subnet --json  # the document for scripts, agents and Arco Cloud
vendor/bin/arco resources --env=staging --all                 # include the hidden resources
```

| Option | What it does |
|---|---|
| `--env`, `--profile` | The environment and the AWS profile (the usual rules) |
| `--region=<region>` | List another region. The picker never writes with a region different from the environment's: it prints the list and stops |
| `--dns-profile=<profile>` | List the Route 53 zones of that profile too (default: the environment's `dns()` profile). If it cannot be read, the deploy profile's zones are listed and a warning says so |
| `--type=<type>` | Only these types (repeatable): `subnet`, `security-group`, `endpoint`, `bucket`, `queue`, `table`, `certificate`, `zone` |
| `--all` | Also show the hidden resources |
| `--json` | The machine-readable document ([agents](agents.md#existing-aws-resources)) |

Each resource shows what makes it a good or bad choice (`arco resources` warns about public subnets, subnets with no
route out, few free addresses, security groups without outbound rules, buckets in another region (or whose region
could not be read), a queue that is a
dead-letter queue, a table whose keys do not fit the use, a gateway endpoint missing route tables, a certificate that
is not issued, expiring or not covering your domains, and private zones), the Arco name it would get, and whether it
is already in use and by what.

**Hidden by default** (with `--all` in the terminal; always in `--json` with `hidden: true`): the resources Arco
itself created for this app and environment, the gateway endpoints Arco created for any environment (never offered by
id: `endpoints: ['s3']` lets Arco find and share them), Arco's code bucket, `cdk-*` and `aws-sam-cli-*` buckets, buckets in other
regions, and the default VPC's subnets, security groups and endpoints when the account has other VPCs.

What each pick writes:

| Resource | Command it runs | Writes |
|---|---|---|
| Subnets, security groups, gateway endpoints | `vpc:set` | One `vpc()` with everything ticked, in one write |
| Bucket | `storage:add <name> --existing=<bucket>` | `->storage('<name>', existing: ...)` |
| Queue | `queue:add <name> --existing=<url>` (and `--fifo` for a `.fifo` queue) | `->queue('<name>', existing: ...)` |
| Table | `table:add`, `cache:add` or `failed-jobs:add` with `--existing=<table>` | The use you choose (the keys must fit it) |
| Certificate | `certificate:set <arn>` | `->certificate('<arn>')` |
| Hosted zone | none | Add the domain with `domain:add` (it checks the zone) |

**`vpc:set` sets the whole list; it does not merge.** `arco vpc:set --subnet=<id> --security-group=<id>
--endpoint=s3` replaces the `vpc()` at that level (the environment's, or the app's with `--app`), so pass every subnet, group and endpoint you
want to keep (with `--json`, the top-level `vpc` is the environment's current `vpc()`: start the one `vpc:set` from it,
keeping each endpoint whose `id` is `null` as `--endpoint=<service>`). The picker pre-ticks what is in use: unticking an in-use subnet, security group or endpoint removes it
from `vpc()`, while in-use ids it did not list (another region, a type that failed to list) are kept. Unticking an
in-use bucket, queue, table or certificate writes nothing; use `storage:remove`, `queue:remove`, `table:remove` or
`certificate:remove` for that. `vpc:remove` takes `vpc()` out (`->vpc(false)` when the environment would inherit the
app's), and `certificate:remove` goes back to Arco finding or requesting a certificate at the next deploy.

Known limits: a `0.0.0.0/0` route to a Transit Gateway or a peering connection counts as no route out, so such a
subnet gets the no-egress warning; and a gateway endpoint's missing route tables are only reported when the subnets
are listed in the same run.

The commands need read permissions the deploy does not: see
[Permissions for `arco resources`](getting-started.md#permissions-for-arco-resources).

## Permissions

The managed execution role only gets what Arco itself needs: writing logs (web, console and queue workers), sending to and reading the queues in `arco.php`, reading and writing the buckets and tables of `storage()`, `cache()`, `failedJobsTable()` and `table()`, reading
the console function's FrankenPHP binary (only used when it downloads it) and the secrets your variables reference. When your app uses other AWS
resources (a bucket or table not in `arco.php`, SES), add IAM statements with `permissions()`, in the same shape as an IAM
policy statement:

```php
App::make('shop')
    ->region('us-east-1')
    ->permissions([
        ['Effect' => 'Allow', 'Action' => ['s3:GetObject', 's3:PutObject'], 'Resource' => 'arn:aws:s3:::shop-files/*'],
        ['Effect' => 'Allow', 'Action' => 'ses:SendRawEmail', 'Resource' => '*'],
    ])
    ->environment('production', fn (Environment $env) => $env
        ->permissions([
            ['Effect' => 'Allow', 'Action' => ['dynamodb:GetItem', 'dynamodb:PutItem'], 'Resource' => 'arn:aws:dynamodb:us-east-1:123456789012:table/shop-production-cache'],
        ]));
```

- App and environment statements are combined (app first) and added after Arco's own statements.
- Each statement needs `Effect` (`Allow` or `Deny`), `Action` (or `NotAction`) and `Resource`
  (or `NotResource`), each a string or a non-empty list. An optional `Sid` must be alphanumeric
  and must not start with `Arco` (reserved). `Condition` is passed through as is.
- IAM limits the role's policy to 10,240 characters; a larger policy stops the deploy before
  anything changes. Use wildcards to stay under it.
- With `role(arn)` Arco does not manage the role, so `permissions()` is ignored with a warning.

### Permissions boundary

An IAM [permissions boundary](https://docs.aws.amazon.com/IAM/latest/UserGuide/access_policies_boundaries.html)
caps what the managed execution role can do, whatever its inline policy says. Accounts that hand the deploy
profile to someone else (a CI, a team, Arco Cloud) use it so that whoever deploys cannot give the app's role
more than the account owner allows: see
[Enforcing a permissions boundary](getting-started.md#enforcing-a-permissions-boundary).

```php
App::make('shop')
    ->region('us-east-1')
    ->permissionsBoundary('arn:aws:iam::123456789012:policy/arco-boundary')
    ->environment('production')
    ->environment('sandbox', fn (Environment $env) => $env
        ->permissionsBoundary(false));   // no boundary for this environment
```

- The value is a policy ARN, `arn:<partition>:iam::<12-digit account or aws>:policy/<path/name>`, on one line.
  AWS-managed policies (`arn:aws:iam::aws:policy/PowerUserAccess`) are allowed. Anything else stops `info` and
  `deploy` with `validation.boundary_arn`.
- It is a scalar setting: an environment's value replaces the app's, and `permissionsBoundary(false)` at environment
  level clears an app-level one.
- **The deploy host can set it without editing `arco.php`.** Precedence: `arco deploy --permissions-boundary=<arn>` >
  the environment variable `ARCO_PERMISSIONS_BOUNDARY` > `arco.php`. A CI that must enforce a boundary therefore wins
  over the repository's `arco.php`. The variable is read from the environment of the machine that runs Arco; it is
  not an app variable (`ARCO*` app variables stay reserved). An empty flag or variable (`--permissions-boundary=`,
  `ARCO_PERMISSIONS_BOUNDARY=`) counts as not given, as for `--profile` and `AWS_PROFILE`: a CI that writes
  `--permissions-boundary=$UNSET` deploys with whatever `arco.php` says, and an account that enforces the boundary
  (see the account guard) refuses that deploy at IAM. In `arco.php`, use `false` to clear it: an empty string
  there is not a policy ARN (`validation.boundary_arn`). The flag and variable apply to `arco deploy` and `arco info`
  only; other commands read `arco.php` alone.
- `arco info` shows the effective value in the `permissionsBoundary` row with its source (`app`, `environment`,
  `--permissions-boundary`, `ARCO_PERMISSIONS_BOUNDARY`, or `default` when unset); `arco info --json` has it as
  `permissions_boundary` (a string, or `null`).
- **Not with `role()`.** With your own role Arco creates none, so there is nothing to bound: a boundary from any
  source combined with `role(arn)` is an error (`validation.boundary_with_custom_role`). Set the boundary on your role
  in IAM instead.
- **Deploys.** A new role is created with the boundary. An existing role without it, or with another one, gets it
  (`iam:PutRolePermissionsBoundary`) before its inline policy is written, and the deploy prints
  `deploy.boundary_set`. A role that already has it costs no extra call. The deploy profile needs
  `iam:PutRolePermissionsBoundary` on `role/arco-*` (see
  [Minimal IAM permissions](getting-started.md#minimal-iam-permissions)).
- **Arco never removes a boundary.** When `arco.php` stops setting one, the role keeps the boundary it has and the
  deploy prints the note `deploy.boundary_kept`. Removing it is the account owner's call
  (`aws iam delete-role-permissions-boundary --role-name arco-<app>-<env>`).
- `arco remove` deletes a bounded role like any other.

**Effective permissions are the intersection.** IAM allows an action only when both the role's inline policy
(Arco's statements plus your `permissions()`) and the boundary allow it. An action you add with `permissions()`
that the boundary does not allow **silently does nothing**: the deploy succeeds, and the app gets `AccessDenied`
at runtime. When you add a statement to `permissions()` on a bounded environment, ask the account owner to allow
it in the boundary too.

### Sending mail with SES

Laravel's `ses` and `ses-v2` mailers take their region from `services.ses.region`, which the stock
`config/services.php` reads from `AWS_DEFAULT_REGION`: on Lambda that is the function's own region. To send through
another region's SES, set the variable `SES_REGION` (`multiapi/arco-laravel` puts it in `services.ses.region`). An app
in `sa-west-1`, which has no SES, needs it:

```php
->variables(['MAIL_MAILER' => 'ses', 'SES_REGION' => 'us-east-1'])
->permissions([
    ['Effect' => 'Allow', 'Action' => ['ses:SendRawEmail', 'ses:SendEmail'], 'Resource' => 'arn:aws:ses:us-east-1:123456789012:identity/*'],
])
```

The sending identity (domain or address) must be verified, and out of the SES sandbox, in that region. The function's
session token is added to `services.ses` for you.

## Console function

The console function is **opt-in**: by default `arco deploy` creates only the web function. Turn it on with
`->console()` in `arco.php` (or `arco console:add`); `->console(false)` (or `arco console:remove`) deletes it
on the next deploy, and a failed delete is a warning. `arco command`, `arco tinker`, `deployCommands()` and
`arco deploy --migrate` need it and fail before touching AWS when it is off, naming `arco console:add`.
`arco info` shows it as `on`, `off` or `not set` (in your language); in `--json`, `settings.console` is `true`,
`false` or `null`, `settings.scheduler` the minutes or `null` (with `settings.schedulerPaused`, see
Scheduler), `settings.consoleTimeout` the seconds, and `settings.logRetention` the days, `false`
(never expire) or `null` (not set: the 30-day default applies), as `arco.php` writes them.

An environment deployed with Arco 0.2 or 0.3 already has a console function and needs a `console()` setting:
see [Upgrading to 0.4](upgrading.md#04).

When on, `arco deploy` creates or updates `<app>-<env>-console` (runtime `provided.al2023`, arm64, 2048 MB by default (`console(memory:)`),
1024 MB of `/tmp`, timeout `console(timeout:)` (900 s by default); the name must fit Lambda's 64 characters), with the web
revision's variables, secrets and execution role. It publishes a version and points the `live` alias at it
once traffic has moved and the health check passed. If AWS refuses that alias move (for example a profile
without `lambda:UpdateAlias`), the deploy still succeeds with a warning: the web revision is live, but
`arco command` and `arco tinker` keep running the previous version until the next deploy. `arco command`
and `arco tinker` invoke `live`; deploy
commands invoke the version published by the deploy itself. The deploy keeps the live version plus the 4
newest and prunes older ones best-effort. Its logs go to `/aws/lambda/<app>-<env>-console`, which the
managed role may write. `arco remove` deletes it (log groups are kept).

Lambda limits a classic function to 250 MB of unzipped code, so the console function gets a copy of the
package **without** the FrankenPHP binary and the Node web runtime. With current runtime builds it carries
the build's static PHP CLI instead (`bin/php`, about 91 MB, same PHP version and extensions, so about 159 MB of the 250 MB
are left for your app, in the units `arco package` prints) and runs it directly, with no download at cold start. The CLI is fetched from GitHub releases
once per runtime build and machine and cached in `~/.arco/cache/runtime/<build>/php`.

The console downloads FrankenPHP instead for a custom `binary()` without `php:` (the deploy output notes it), and with a
warning in the deploy output for a runtime
build without a PHP CLI (`1.13.0-r1`) or unknown to this Arco version, when `bin/php` alone would take the
console over 250 MB (then `->exclude([...])` leaves room), or when the PHP CLI cannot be downloaded from
GitHub (the warning names the URL and the error; a size or checksum mismatch still stops the deploy). In those cases the deploy uploads the exact binary of the web revision once to
the code bucket (`runtime/<build>/frankenphp`); at a cold start the console function downloads it (about 2.5 s
for 160 MB, once per execution environment), checks its SHA-256 and keeps it in `/tmp`. The managed role may
read `runtime/*` of the code bucket in every case; with your own `role()`, allow `s3:GetObject` on
`arn:aws:s3:::arco-<account>-<region>/runtime/*` (needed whenever a console version that downloads can run;
with [`bundleVariables()`](#bundled-variables) also on `variables/<app>/<env>/*`)
and `logs:CreateLogStream` / `logs:PutLogEvents` on the console log group. If the console package is
still over 250 MB, the web function deploys, the console function is skipped with a warning and deploy
commands are refused: leave large folders out with `->exclude([...])`.

### Scheduler

`->scheduler(N)` (or `arco scheduler:set [N]`) runs Laravel's `schedule:run` every N minutes on the console
function, through an EventBridge rule named `arco-<function>-scheduler` (for example `arco-shop-production-scheduler`) that invokes the `live` alias. N is
one of 1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30 or 60. The rule is clock-aligned cron in UTC (every 5 minutes
fires at :00, :05, :10 and so on, whenever the rule was created), so `->everyFiveMinutes()` tasks line up
with it. The scheduler needs the console, so `scheduler()` turns it on and `console(false)` with a scheduler
is a config error. `scheduler:set` and `scheduler:remove` also write `->console()` where the console is not
set, so `scheduler:remove` turns the scheduler off and keeps the console; `console:remove`
refuses while a scheduler runs.

`arco scheduler:set` without N suggests an interval from your tasks: it runs
`php artisan arco:schedule-intervals` (from `multiapi/arco-laravel`) with `ARCO=1` in the environment, so
any `env('ARCO')` branch in your own app sees it while the schedule is read. A deploy warns when a task
needs a shorter interval than the one configured (for example an `everyMinute()` task with `scheduler(5)`).
The rule is only created or updated after the console function was activated successfully, so it never
fires at an older version, and it is deleted when the scheduler is off. If EventBridge cannot be read
(missing `events:DescribeRule`), the deploy warns instead of guessing.

`arco scheduler:pause --env=<env>` disables the rule in AWS at once and `arco scheduler:resume --env=<env>`
enables it again. They do not edit `arco.php`, and a deploy keeps a paused rule paused (it prints a note);
new rules start enabled. Without a rule in AWS they fail and change nothing; a rule already paused (or
active) is "nothing to change". `arco info` shows a paused scheduler as `every 5 min (paused)`, and `--json`
adds `settings.schedulerPaused`: `true`, `false`, or `null` without a scheduler, a rule or EventBridge read
access. `arco info --resources --json` carries the same state as `scheduler`: `{"every": 5, "paused": true}`, or
`null` without a scheduler (0.20.5).

`scheduler:set` and `scheduler:remove` can also apply the change without a deploy: after editing `arco.php`
they ask "Apply now in AWS without a deploy?" (default no), `--apply` applies without asking, and a
non-interactive run without `--apply` only edits `arco.php`. `scheduler:set --apply` puts the rule on the
console function's `live` alias (a paused rule stays paused); if the console is not deployed yet, nothing in
AWS changes and it asks for `arco deploy --env=<env>`. `scheduler:remove --apply` deletes the rule and the
alias's invoke permission. `--apply` needs `--env` (the app level spans every environment) and works when
`arco.php` already has the value, for example after editing it by hand.

### Log retention

`->logRetention(30)` (or `arco logs:retention 30`) sets the CloudWatch retention of the web function's log
group and, when the console is on, the console's, and each queue worker's; creating the groups first when they do not exist yet.
`->logRetention(false)` (`arco logs:retention never`) makes them never expire. With no setting the groups
keep 30 days (before 0.9 Arco left them alone, so logs never expired: set `->logRetention(false)` to keep that);
`arco logs:retention --remove` goes back to the default. A Go app sets it with `"settings": {"logRetention": 30}` (or `false`) in `arco.json`; the deploy hint
names that form (`deploy.log_retention_default_json`). Allowed days are the ones CloudWatch
accepts (1, 3, 5, 7, 14, 30, 60, 90, 120, 150, 180, 365, 400, 545, 731, 1096, 1827, 2192, 2557, 2922,
3288, 3653).

### Releasing database connections

A warm Lambda function keeps its PHP process, and with it the app's database connections, from one request or queue
invocation to the next. That saves a connect per request, but an open connection keeps a database that pauses when idle
awake: Aurora Serverless v2 with a minimum capacity of 0 ACU never pauses while a warm web or queue worker function
holds a connection to it, even when nothing runs a query.

`->releaseDatabaseConnections()` closes them instead:

```php
->environment('staging', fn (Environment $env) => $env->releaseDatabaseConnections())
```

- Arco sets `ARCO_RELEASE_DB_CONNECTIONS=1` on the functions; a value of your own in `variables()` wins.
- `multiapi/arco-laravel` closes every connection the app opened: in the web function after each request (Octane's
  `RequestTerminated` event), in event web mode and `http()` functions after each request, and in the queue workers
  after each SQS batch. The console function runs each command in its own process, which closes them when it ends.
- Laravel opens the connection again on the next query, so the app needs no change. The cost is one connect (and TLS
  handshake, if the connection uses it) per request or batch that touches the database.
- Something else that keeps querying the database, such as a scheduled command that runs every minute, still keeps it
  awake: Aurora pauses only after `SecondsUntilAutoPause` with no connection at all.

### Access log

`->accessLog()` makes the web runtime write one JSON line per HTTP request to the web function's log group
(`/aws/lambda/web/<app>-<env>`):

```json
{"arco":"request","status":200,"method":"GET","path":"/orders/42","ms":38,"requestId":"5f0c..."}
```

- `status` is the response status, `method` the HTTP method, `path` the path without the query string (cut at
  1024 characters), `ms` the time the web server took to answer, in whole milliseconds.
- `requestId` is the id `multiapi/arco-laravel` puts in the log context of the same request (`context.requestId`
  of its lines, see [Log context](#log-context)): the caller's id (`X-Request-ID`, `X-Amzn-RequestId`,
  `X-Amz-Request-Id` or `X-Amzn-Trace-Id`, in that order), else a UUID the runtime makes up for the request, since
  Lambda Web Functions add no request id of their own.
- The line comes from the web server (Caddy, inside FrankenPHP), not from Laravel, so every request is there:
  static files and requests that fail before Laravel boots. Headers, cookies, query strings and the
  client IP are never written.
- Query them with CloudWatch Logs Insights, for example
  `filter arco = "request" | stats pct(ms, 50), pct(ms, 95), count(*) by bin(5m)`. Arco Cloud's Monitoring tab
  draws its request duration from these lines. `arco logs` hides runtime lines; `--platform` shows them, and
  `--request=<id>` finds a request's line with its app lines.

It is off by default because of what it costs: each line is about 150 bytes once CloudWatch counts its overhead,
ingested at $0.50 per GB in us-east-1 (about $0.07 per million requests), and every Logs Insights query over the
web log group scans these lines too ($0.005 per GB scanned), which matters more on a busy app queried often.
Switching it on or off takes effect on the next deploy (the setting travels in the package).

### Log context

`multiapi/arco-laravel` shares these entries in Laravel's log context, so every Monolog JSON line of one unit of
work carries them under `context` and the lines of one request, command or job can be found together:

| Key | Web function | Console function | Queue workers |
|---|---|---|---|
| `requestId` | the caller's `X-Request-ID` (else `X-Amzn-RequestId`, `X-Amz-Request-Id`, `X-Amzn-Trace-Id`); without any, a UUID the runtime adds as `X-Request-ID` (Lambda Web Functions add none), the one in the [access log](#access-log) line | the Lambda invocation id | the Lambda invocation id (one per SQS batch) |
| `traceId` | from the caller's `X-Amzn-Trace-Id`, when it sends one | from `_X_AMZN_TRACE_ID` | from the message's `AWSTraceHeader`, else `_X_AMZN_TRACE_ID`; with `multiapi/arco-xray`, the trace the job was dispatched in |
| `job` | | | the job's name (its class, or `displayName()`) |

`traceId` is an X-Ray trace id (`1-<8 hex>-<24 hex>`, the Root of the trace header), left out when there is none.
A worker shares the entries again for each job, so a job never logs with the previous job's.

### Runtime binary clean-up

Each deploy that needs the FrankenPHP binary in the code bucket uploads it to `runtime/<build>/...`. After a
deploy Arco deletes `runtime/*` objects older than 24 hours that no published version of any Arco function in the region
(found by the `arco:app` tag, all versions, since any can be rolled back to) references; the 24-hour grace
period protects a deploy that has uploaded a binary but not yet published.
This is best effort: when it cannot list or delete, the deploy warns and goes on.

## Queues

`->queue('emails')` gives the environment an SQS queue and a **worker function** that runs its jobs:

```php
App::make('shop')
    ->region('us-east-1')
    ->queue('default')                                  // the default queue (the first one)
    ->queue('emails', timeout: 120, memory: 512, tries: 5)
    ->environment('staging', fn (Environment $env) => $env
        ->queue('emails', maxInstances: 2))              // merged over the app's options
    ->environment('production', fn (Environment $env) => $env
        ->queue('reports', timeout: 900, batchSize: 1)
        ->queue('legacy', existing: 'arn:aws:sqs:us-east-1:123456789012:legacy-jobs'));
```

### How it works

1. The app dispatches a job as usual (`SendEmail::dispatch($user)`). Arco sets `QUEUE_CONNECTION=sqs`, so
   Laravel's own SQS driver sends it to the queue.
2. An SQS event source mapping hands the messages to the queue's worker function,
   `<app>-<env>-queue-<name>` (for example `shop-production-queue-emails`): a classic Lambda function
   (`provided.al2023`, arm64) running the same code as the console function, from its `live` alias.
3. The worker boots Laravel **once per instance** and runs each message through Laravel's own queue
   `Worker`, as `queue:work` would: job middleware, events, `failed()`, `$backoff`, `$timeout`, `$tries`,
   `retryUntil()` and `release()` all work the usual way.

Retries are Laravel's. A job that throws is released and comes back after its `$backoff` (at once without
one); the queue's `tries` is the default for jobs without their own `$tries`. A job out of tries is failed
by Laravel: `failed()` runs and the job is stored in the app's **failed-jobs store** (`failed_jobs`, as
configured in `config/queue.php`, or the DynamoDB table of [`failedJobsTable()`](#failed-jobs)), so
`queue:failed` and `queue:retry` (through `arco command`) work as usual. If the store cannot take the job
(the app's `failed_jobs` lives in a SQLite file that does not exist on Lambda, or its database is down), the
error is reported and the message is **not** deleted: it comes back, fails again, and ends in the dead-letter
queue instead of being lost. `failed()` then runs again on each of those deliveries. Give an app without a
database for `failed_jobs` the DynamoDB table of [`failedJobsTable()`](#failed-jobs).

`php artisan arco:failed-jobs --json` (from `multiapi/arco-laravel`; on Lambda through `arco command`) lists the
failed jobs with their exception, and `arco:failed-jobs --flush` forgets them on any failed-jobs store, DynamoDB
included; Arco Cloud's queue panel uses it. `--queue=<url>` limits either to one queue: failed jobs record the
queue's full SQS URL. `--json` prints one line,
`{"store": "database"|"dynamodb", "total": N, "queues": {"<queue URL>": N}, "jobs": [...]}`: `total` and `queues`
count every matching job, `jobs` holds the 200 newest (`id`, `connection`, `queue`, `job`, `failed_at` and
`exception`, cut to 8 KB). `--flush` prints `N failed jobs forgotten.` (`{"flushed": N}` with `--json`), and
refuses, forgetting nothing and exiting with 1, when the app calls `FlushFailedCommand::prohibit()`.

Each queue Arco creates gets a **dead-letter queue** (`<app>-<env>-<name>-dlq`, messages kept 14 days) with
`maxReceiveCount` = `tries` + 2. It is a safety net, not the retry mechanism: a message only reaches it when
the worker never answered for it (the function crashed, ran out of memory or hit its Lambda timeout) or the
failed-jobs store could not take a failed job. On the
last delivery before the dead-letter queue (receive `tries` + 1), a job that would be retried again is
failed through Laravel instead (`failed()` and `failed_jobs`, with a "max attempts exceeded" error), so it
is never lost in the dead-letter queue unseen. In practice a job whose own `$tries`, `retryUntil()` or a
releasing middleware asks for more attempts than the queue's `tries` + 1 ends in `failed_jobs` earlier than
it asked: raise the queue's `tries` for such jobs. Look at the dead-letter queue with `arco queue:dlq <name>`.

With a batch (`batchSize` above 1) each message succeeds or fails on its own (partial batch responses):
only the failed and released ones come back. Each job gets the time left before the Lambda timeout minus
3 seconds (or its own `$timeout`, when shorter); messages with too little time left come back untouched.
If a job does not give control back by one second before the deadline, the worker answers for the batch
(every message not finished comes back) and its process restarts.

**Maintenance mode.** While the app is down (`php artisan down`), jobs do not run and no attempt is spent:
on a standard queue each delivery is replaced by a fresh copy delayed 60 seconds; on a FIFO queue (which
has no per-message delay) the job is released for 60 seconds, and replaced by a fresh copy in the same
message group once its deliveries reach its tries or the last delivery before the dead-letter queue (the
copy goes to the back of its group).

**Requirements for the app.** `multiapi/arco-laravel` 0.5 or later (the worker's `arco:work` and the
queue name mapping) and `aws/aws-sdk-php` (Laravel's SQS driver needs it; Arco does not install it) must be
in `require`. With queues in `arco.php`, the deploy checks the package for both before any change and stops
with the `composer require` line to run when one is missing. Job time limits use `pcntl` signals, which Arco's PHP runtime has. A signal lands
between PHP instructions, so a job blocked inside one long C call (a `curl` request, a database query) only
times out when that call returns: give HTTP clients and database connections their own timeouts.

### Options

`queue()` takes named arguments; options left out keep their defaults, and repeated calls for the same
name add to each other.

| Argument | Default | What it does |
|---|---|---|
| `timeout` | 60 | Worker function timeout in seconds (10 to 900; the worker keeps 3 of them to answer for the batch): the longest a batch may run. The queue's visibility timeout is 6 times this |
| `memory` | 1024 | Worker memory in MB (128 to 10240) |
| `maxInstances` | unset | Maximum concurrent worker invocations (event source mapping `MaximumConcurrency`, at least 2); unset means no limit beyond the account's |
| `batchSize` | 1 | Messages per invocation: 1 to 10000 on a standard queue, 1 to 10 on FIFO. Above 10 the event source mapping waits up to 1 second to gather a batch (AWS requires a batching window there) |
| `tries` | 3 | Attempts of a job without its own `$tries`; the dead-letter queue's `maxReceiveCount` is `tries` + 2 |
| `dlq` | `true` | Create a dead-letter queue (never for an `existing` queue) |
| `fifo` | `false` | Create a FIFO queue (its name ends in `.fifo`) |
| `existing` | none | Name, URL or ARN of an SQS queue Arco does not manage (below) |
| `default` | first queue | The queue jobs go to without `onQueue()`; at most one queue may say `default: true` |
| `recursiveLoop` | unset | `'allow'` or `'terminate'`: the worker's Lambda recursive loop detection (see [Jobs that re-queue themselves](#jobs-that-re-queue-themselves)). Unset leaves the function's setting as it is |
| `maintenance` | `'wait'` | `'run'` keeps the worker running jobs while the app is down (`php artisan down`), like `queue:work --force`; `'wait'` sends them back until it is up (see [Queues that run during maintenance](#queues-that-run-during-maintenance)) |

- App and environment queues merge by name: the environment's options go over the app's for that queue,
  new names are added, and `->queue('emails', false)` on an environment drops an app-level queue there.
- The **default queue** is the first queue (app-level queues come first) unless one says `default: true`.
- Queue names use lowercase letters, digits and hyphens and start with a letter. Arco names the SQS queue
  `<app>-<env>-<name>` and its dead-letter queue `<app>-<env>-<name>-dlq` (plus `.fifo` for FIFO queues):
  both must fit SQS's 80 characters, and the worker name `<app>-<env>-queue-<name>` Lambda's 64.
- A queue cannot take the SQS name of another queue's dead-letter queue (for example a queue `emails-dlq`
  next to `emails`): rename one, or turn that dead-letter queue off.

### Jobs that re-queue themselves

AWS Lambda detects recursive loops: when a function sends a message to the SQS queue that invokes it, and that
message's chain of Lambda → SQS → Lambda hops reaches about 16, Lambda stops invoking the function for it. The
message is not run: it waits for its next receive and ends in the dead-letter queue (AWS also emails the account
"Lambda recursive loop detected"). A Laravel job meets this when it sends itself back to its own queue every few
seconds for a long time: `$this->release(15)` while it waits for something, or a job that dispatches a new copy of
itself onto the same queue. Each `release()` sends a new message carrying the chain, so the 16th one is dropped.

For such a queue, turn detection off on its worker:

```php
->queue('default', recursiveLoop: 'allow')
```

The deploy then calls `PutFunctionRecursionConfig` with `Allow` on `<app>-<env>-queue-default`, after its event
source mapping (it reads the setting first and writes only a change, printing `deploy.worker_recursive_loop`).
`recursiveLoop: 'terminate'` puts back AWS's default, `Terminate`, on the next deploy. Leaving the option out
(or removing it) never touches the function, so a setting changed by hand in the Lambda console stays: to undo
`allow`, deploy once with `'terminate'` and then remove it if you like. The setting is per function, so a job
that loops by mistake on that queue is no longer stopped by AWS: keep `tries`, a job's `$tries` or `retryUntil()`
and the dead-letter queue as the limit. The deploy profile needs `lambda:GetFunctionRecursionConfig` and
`lambda:PutFunctionRecursionConfig` on the workers (see [Permissions for queues](getting-started.md#permissions-for-queues));
only queues with the option use them. In a config layer or `arco.json`, it is `"recursiveLoop": "allow"`.

### Queues that run during maintenance

By default, while the app is in maintenance mode (`php artisan down`), the Laravel worker does not run jobs. It sends
each one back a minute later without spending an attempt: on a standard queue as a fresh copy delayed by 60 seconds,
on a FIFO queue by making the message visible again after a minute (a fresh copy in the same message group once the
job is at its `$tries` or on the last delivery before the dead-letter queue). Jobs are not lost, they wait until the
app is up. Laravel keeps the maintenance state in its maintenance driver: use `APP_MAINTENANCE_DRIVER=cache` with a
shared store (Redis, DynamoDB, a database) so every Lambda instance sees `down`; the default `file` driver is per
instance.

A queue whose jobs must keep running during maintenance (mail, notifications) opts out per queue:

```php
->queue('default')
->queue('mail', maintenance: 'run')
->queue('reports', maintenance: 'wait')
```

The worker of `mail` then runs its jobs as usual while the app is down. The deploy sets `ARCO_QUEUE_MAINTENANCE=run`
on that worker function only, so `default` and `reports` keep waiting. `'wait'` is the default: setting it, or
removing the option, goes back to waiting on the next deploy. Only Laravel workers read the variable: the workers of
process apps never checked maintenance mode. In a config layer or `arco.json`, it is `"maintenance": "run"`.

### Several queues and `onQueue()`

Each queue has its own worker, so a slow queue never holds up another. Send a job to a queue by its name in
`arco.php`; no app code is needed for the mapping (Laravel 11 to 13):

```php
SendEmail::dispatch($user)->onQueue('emails');
Queue::route(SendEmail::class, 'emails');   // Laravel versions with Queue::route()
```

Arco sets these variables on the web, console and worker functions:

| Variable | Value |
|---|---|
| `QUEUE_CONNECTION` | `sqs` |
| `SQS_PREFIX` | `https://sqs.<region>.amazonaws.com/<account>` |
| `SQS_QUEUE` | the URL of the default queue |
| `ARCO_QUEUES` | JSON map of every queue name in `arco.php` to its URL |

`multiapi/arco-laravel` replaces the `sqs` connector so that the names in `ARCO_QUEUES` (`emails`) reach
their queues (`.../shop-production-emails`); a queue URL passes through, and any other name keeps Laravel's
prefix behaviour. Your own `variables()` win over Arco's: setting `QUEUE_CONNECTION`, `SQS_PREFIX` or
`SQS_QUEUE` there overrides them, and the deploy prints a note (the same holds for the variables of
[Storage](#storage) and [Cache and failed-jobs tables](#cache-and-failed-jobs-tables)). `ARCO_QUEUES` cannot be
set: names starting with `ARCO` are reserved.

### FIFO queues

`->queue('orders', fifo: true)` creates `<app>-<env>-orders.fifo` (and a FIFO dead-letter queue). Jobs of one
message group run in order: in a batch, once a job is released or fails, the messages after it come back
without running (status `held`), so no later message overtakes it. Every message sent to a FIFO queue gets a message group and a
deduplication id: Laravel's own when it sets them (Laravel 12 and 13, with the job's `messageGroup` and
`deduplicationId`), else `multiapi/arco-laravel` uses the queue name as the group and the job's UUID as the
deduplication id (Laravel 11, `queue:retry`). FIFO queues take no per-message delay, so a job's `delay()`
does not apply (the job is sent at once), and `batchSize` is at most 10. A queue cannot switch `fifo` once Arco created it (see below).

### Existing queues

`->queue('legacy', existing: '...')` points a worker at an SQS queue Arco does not manage, by name (in the
environment's account and region), URL or ARN. Arco never creates, changes or deletes it, and never gives it
a dead-letter queue: its attributes (visibility timeout, redrive policy) stay as they are. Make sure that
its visibility timeout is at least the worker `timeout` (Lambda refuses the mapping otherwise), and that a
redrive policy of its own leaves room for the job's tries (without an Arco dead-letter queue there is no
last-delivery guard). A FIFO queue needs `fifo: true` (its name ends in `.fifo`). If the queue already has
other consumers, the deploy warns: jobs are then split between all of them. A queue in another account also
needs a queue policy that allows the worker's execution role.

### Removing a queue, and what stays

Queues are **kept** by Arco, so no message is lost. Removing a queue from `arco.php` (or
`arco queue:remove`) makes the next deploy delete its worker and event source mapping and keep the SQS queue
and its dead-letter queue in AWS, with their messages: the deploy names each kept queue, its URL and about
how many messages it holds. Read or move what you need, then delete them in the SQS console. `arco remove`
does the same for every queue of the environment.

The one exception: when the deploy that creates a queue fails and CloudFormation rolls it back, that new
queue is deleted (`DeletionPolicy: RetainExceptOnCreate`). The resources stack deploys before any code, so
no app has sent to it yet; keeping it would only make the next deploy stop on its name. Buckets and tables
follow the same rule (see [What stays](#what-stays)).

- Adding a queue back under a kept name stops the deploy before any change and prints the line to attach
  the kept queue with `existing:` (or delete the kept queue, or choose another name). The same happens for a
  kept dead-letter queue (for example after `dlq: false` and back), with the option to turn it off.
- Changing `fifo` on a queue Arco created stops the deploy before any change: CloudFormation would have to
  replace the queue. Remove it and add a queue with another name instead (or attach the kept one with
  `existing:`).

### Deploys

The queues Arco creates live in a CloudFormation stack per environment, `arco-<app>-<env>-resources`, with
the buckets and tables of [Storage](#storage) and [Cache and failed-jobs tables](#cache-and-failed-jobs-tables)
(tagged with the app and environment; Arco refuses a stack of that name that is not tagged as its own, and
leaves it alone when `arco.php` has nothing to put in it). The deploy updates it **before** any code, so a
new queue exists before code that sends to it; a failure there stops the deploy before traffic moves. Workers are created or updated with the rest and switched to the new
version (alias and event source mapping) only **after** the web revision is live and verified; a worker
that cannot be set up is a warning, and the queue keeps its previous worker or none. When a queue's
reference changes (another `existing:` queue, region or account), the worker's mapping on the old queue is
deleted once the new one exists, so a worker reads only the queue `arco.php` names. The workers run the
console package (a copy without the FrankenPHP binary), which is built whenever queues exist, even with the
console off: it must fit Lambda's 250 MB, or the deploy stops before any change. Each worker keeps its live
version plus the 4 newest, like the console.

`->logRetention()` also applies to each worker's log group, `/aws/lambda/<app>-<env>-queue-<name>`, and to each HTTP
function's, `/aws/lambda/<app>-<env>-http-<name>`; `arco logs --source=http` reads them (`--source=all` includes them).

### Commands

```bash
vendor/bin/arco queue:add emails --env=production --timeout=120 --tries=5
vendor/bin/arco queue:add legacy --app --existing=arn:aws:sqs:us-east-1:123456789012:legacy-jobs
vendor/bin/arco queue:set emails max-instances 10 --env=production
vendor/bin/arco queue:set emails max-instances none --env=production   # no limit
vendor/bin/arco queue:remove emails --env=production
vendor/bin/arco queue:list --env=production
vendor/bin/arco queue:dlq emails --env=production
vendor/bin/arco queue:dlq emails --env=production --redrive
```

- `queue:add <name>` takes `--timeout`, `--memory`, `--max-instances`, `--batch-size`, `--tries`, `--no-dlq`,
  `--fifo`, `--existing=<name, URL or ARN>` and `--default`; `queue:set <name> <option> <value>` changes
  `timeout`, `memory`, `max-instances` (`none` clears it), `batch-size`, `tries`, `dlq` or `default` (`on` or
  `off`). `fifo` and `existing` cannot change once the queue exists: add a new queue instead.
  `queue:remove <name>` takes the queue out (on an environment, a queue defined at app level is dropped with
  `->queue('<name>', false)`). All three take `--env=<env>` or `--app`, edit `arco.php` only (checked like
  `arco set`) and need `arco deploy` to apply.
- `queue:list` shows each queue of the environment from AWS: its URL, whether Arco created it, messages
  waiting and in flight, the dead-letter queue and its message count, the worker's live version and its
  settings.
- `queue:dlq <name>` shows how many messages the dead-letter queue holds and a sample of up to 10 (id,
  receive count, sent time, body). Reading the sample raises their receive count but does not remove or
  delay them. `--redrive` moves them back to the queue (an SQS message move task, running in the
  background) once the cause is fixed; follow the counts with `queue:list`.
- `arco logs --queue=emails` shows one worker's logs, `--source=queues` every worker's, `--console` the
  console's (same as `--source=console`); the default `--source=all` includes the workers. Each job writes
  one JSON line with its queue, job class, message id, duration and status (`ok`, `failed`, `failed_unstored`,
  `released`, `skipped`, `held`, `maintenance`, `maintenance_requeued`). CloudWatch Live Tail follows at most 10 log groups:
  with more, `--follow` polls and says so; narrow it with `--source`, `--console` or `--queue`.
- `arco info` lists each queue with its URL and the worker's live version; `--json` adds `queues`: a list of
  `{name, url, existing, dlq, worker: {function, version}}`, where `existing` is `true` or `false`, `dlq` the
  dead-letter queue's name or `null`, and `worker.error` appears when the version could not be read.

### Queue permissions

The managed execution role gets the `ArcoQueues` statement (`sqs:SendMessage`, `sqs:ReceiveMessage`,
`sqs:DeleteMessage`, `sqs:ChangeMessageVisibility`, `sqs:GetQueueAttributes`, `sqs:GetQueueUrl` on the ARN
of every queue in `arco.php`, `existing` ones included; not on the dead-letter queues) and may write the
worker log groups. With your own `role()`, give it the same:

```json
{"Effect": "Allow", "Action": ["sqs:SendMessage", "sqs:ReceiveMessage", "sqs:DeleteMessage", "sqs:ChangeMessageVisibility", "sqs:GetQueueAttributes", "sqs:GetQueueUrl"], "Resource": ["arn:aws:sqs:<region>:<account>:<app>-<env>-emails"]},
{"Effect": "Allow", "Action": ["logs:CreateLogGroup", "logs:CreateLogStream", "logs:PutLogEvents"], "Resource": ["arn:aws:logs:<region>:<account>:log-group:/aws/lambda/<app>-<env>-queue-emails:*"]}
```

plus `s3:GetObject` on `runtime/*` of the code bucket, as for the console (workers run the console
package). The deploy profile's additions are in [Permissions for queues](getting-started.md#permissions-for-queues).

## Storage

`->storage('uploads')` gives the environment an S3 bucket, which the app uses as a Laravel disk:

```php
App::make('shop')
    ->region('us-east-1')
    ->storage('files')                                  // the default disk (the first storage)
    ->storage('uploads', public: ['avatars/'], expire: ['tmp/' => 1], cors: ['https://shop.example.com'])
    ->environment('staging', fn (Environment $env) => $env
        ->storage('uploads', expire: ['tmp/' => 7]))    // merged over the app's options
    ->environment('production', fn (Environment $env) => $env
        ->storage('legacy', existing: 'shop-legacy-files'));
```

### Buckets

Arco names the bucket `<app>-<env>-<name>-<account>` (for example `shop-production-uploads-123456789012`):
S3 bucket names are global, so the account id keeps them unique. The name must fit S3's 63 characters;
a longer one is a validation error (the account's 12 digits are counted even before the first deploy
knows them): use a shorter app, environment or storage name. Storage names use lowercase letters, digits
and hyphens and start with a letter.

Every bucket Arco creates is private: all four S3 Block Public Access settings on, encrypted with SSE-S3,
a lifecycle rule `arco-abort-incomplete-uploads` (multipart uploads left incomplete are aborted after 7 days)
plus one rule per `expire` prefix, no CORS without `cors`, and tagged `arco:app`, `arco:environment` and
`arco:resource` (`storage:<name>`). Buckets live in the resources stack with the queues (see
[Deploys](#deploys)): it is updated before any code, so a new bucket exists before code that writes to it.

### Options

`storage()` takes named arguments; options left out keep their defaults, and repeated calls for the same
name add to each other.

| Argument | Default | What it does |
|---|---|---|
| `public` | none | Key prefixes anyone can read, each ending in `/` (for example `['avatars/']`); see [Public prefixes](#public-prefixes) |
| `expire` | none | Key prefix (ending in `/`) => days (at least 1): a lifecycle rule deletes the objects under the prefix that many days after they were created |
| `cors` | none | Origins a browser may call the bucket from: `https://example.com`, `http://localhost:5173` or `*`. One CORS rule allows `GET`, `PUT`, `POST` and `HEAD` with any header (max age 3000 seconds) |
| `existing` | none | Name of an S3 bucket Arco does not manage (below) |
| `default` | first storage | The storage behind Laravel's default disk; at most one storage may say `default: true` |
| `cdn` | off | Serve the bucket through the environment's CloudFront distribution at a path: `true` is `/<name>`, a string is the path (`'/downloads'`), `false` turns it off in an environment; see [Serving a bucket through the domain](#serving-a-bucket-through-the-domain-cdn) |

- App and environment storage merge by name: the environment's options go over the app's for that storage
  (an environment's `public` list replaces the app's list as a whole), new names are added, and
  `->storage('uploads', false)` on an environment drops an app-level storage there.
- The **default storage** is the first one (app-level storage comes first) unless one says `default: true`. If every storage says `default: false`, there is no default storage: Arco injects only `ARCO_STORAGE` and Laravel keeps its own default disk.
- `public`, `expire` and `cors` apply only to buckets Arco creates. On an `existing` bucket they are
  ignored, with a validation warning (also from `storage:public`, `storage:expire` and `storage:cors`):
  configure that bucket yourself.
- Storage cannot be named `s3`, `public` or `local` (a validation error): those are the disks of Laravel's
  stock `config/filesystems.php`, which keep their own settings, so `Storage::disk('public')` would stay the
  local disk, on the function's temporary disk, lost when Lambda starts a new instance.
- Public and expire prefixes cannot contain `*` or `?` (a validation error), so a wildcard never makes more
  of a bucket public than the prefix names.

### Laravel disks

Arco sets these variables on the web, console and worker functions:

| Variable | Value |
|---|---|
| `FILESYSTEM_DISK` | `s3` |
| `AWS_BUCKET` | the default storage's bucket |
| `AWS_URL` | `https://<bucket>.s3.<region>.amazonaws.com` of the default storage |
| `ARCO_STORAGE` | JSON map of every storage name to its bucket and URL; a cdn storage's entry also has `"cdn":{"url":"https://<domain><path>"}` and its `url` is the same base |
| `ARCO_CDN_KEY` | `arco-ssm:/arco/<app>/<env>/cdn-key`, the CloudFront signing key (only with a cdn storage; Laravel reads it to sign `temporaryUrl()`) |

- The default storage is Laravel's stock `s3` disk, and the default disk: `Storage::put(...)` writes to it
  and `Storage::url($path)` gives `https://<bucket>.s3.<region>.amazonaws.com/<path>` (readable by anyone only
  under a public prefix).
- Every storage is also a disk named after it, which `multiapi/arco-laravel` (0.6 or later) registers from
  `ARCO_STORAGE`: `Storage::disk('uploads')->put(...)`. It uses the `s3` driver, the function's region and its
  temporary credentials.
- A disk your `config/filesystems.php` already defines under the same name stays as the app defines it, and
  `multiapi/arco-laravel` writes a log line `{"arco":"disk_skipped", ...}`. The stock names `local`, `public`
  and `s3` are refused by the validation for that reason. A default storage still feeds the stock `s3` disk
  through `AWS_BUCKET`, whatever its name.
- For an `existing:` bucket whose name contains dots, or in a `cn-*` region, the `AWS_URL` Arco builds
  (`https://<bucket>.s3.<region>.amazonaws.com`) is wrong (certificate mismatch, different domain): set `AWS_URL`
  yourself in `variables()`.
- Your own `variables()` win over Arco's: setting `FILESYSTEM_DISK`, `AWS_BUCKET` or `AWS_URL` there overrides
  them, and the deploy prints a note (`ARCO_STORAGE` cannot be set: names starting with `ARCO` are reserved).
- Without a default storage (every storage says `default: false`), Arco sets none of `FILESYSTEM_DISK`,
  `AWS_BUCKET` and `AWS_URL`: only `ARCO_STORAGE`, so the named disks exist and Laravel's own default disk stays.
- Laravel's S3 driver needs `league/flysystem-aws-s3-v3` and `aws/aws-sdk-php` in `require`
  (`composer require league/flysystem-aws-s3-v3 "^3.0"`), and the named disks need `multiapi/arco-laravel`
  0.6 or later. With storage in `arco.php`, the deploy checks the package for all three before any change
  and stops with the `composer require` line to run when one is missing.

### Serving a bucket through the domain (`cdn`)

```php
->domain('shop.example.com')
->storage('files', cdn: true)          // served at https://shop.example.com/files
->storage('docs', cdn: '/downloads')   // served at https://shop.example.com/downloads
```

`cdn` puts the bucket behind the environment's CloudFront distribution, at one path of the domain. Keep in mind:

- The path is **reserved for the bucket**: app routes under it (a Laravel route at `/files/...`) are no longer reached.
- It needs `domain()` in that environment, a bucket Arco creates (not `existing:`) and a PHP app; any of those missing is a
  validation error. It is not served on tenant domains.
- The path is one segment of lowercase letters, digits, `-` and `_` (`/files`), no trailing slash; two storages cannot
  share one, and it cannot be the first segment of a route of an `http()` function with `via: 'domain'`.
- Each cdn storage takes one CloudFront cache behavior plus one per `public` prefix, counted toward the distribution's
  behavior quota.
- By default CloudFront allows 10 public keys and 10 key groups per account. Each environment with `cdn` uses one key
  group and up to two public keys (two while a rotation is under way), so up to 5 cdn environments fit before you
  ask AWS to raise the quotas.
- The `public` prefixes of a cdn storage go through the CDN too (no signature). They are cached only when the object
  sets `Cache-Control`: the default TTL is 0. They are served as stored: `response-content-disposition` and
  `response-content-type` are not applied there, so set the object's `Content-Disposition` and `Content-Type` metadata
  when you upload it.
- Cost (state of 2026-12): in `sa-west-1`, data transferred out of S3 directly costs $0.2052/GB, against about
  $0.11/GB from the CloudFront edges of South America. Check the current [S3](https://aws.amazon.com/s3/pricing/) and
  [CloudFront](https://aws.amazon.com/cloudfront/pricing/) pricing pages for your region.
- Turning `cdn` **on**: during the first deploy, new CDN links can answer 404 for a few minutes, until the
  distribution update finishes.
- Turning `cdn` **off**: during the deploy the old CDN links stop working (403). The signing keys and the SSM
  parameter are deleted only once every function has moved; until then the deploy warns `deploy.cdn_keys_kept` and the
  next deploy deletes them.
- `arco rollback` to a version from before a cdn turn-off cannot start once the key is deleted (`secrets_missing`):
  turn `cdn` back on and deploy instead.
- Process apps (Go and others) are refused by the validation, with or without `domain()`.

Signed URLs live at most 7 days. To rotate the signing key run `arco storage:rotate-key --env=<env>`: the new key is
trusted next to the current one, functions that start from then on sign with it, and the older key is deleted. The
command refuses while the current key is less than 8 days old (the 7-day maximum URL plus one day for warm containers
that still sign with the previous key). `--force` is for a leaked key: it revokes every older key at once, so URLs
signed with them stop working, and warm functions keep signing with a revoked key until they recycle. Run `arco deploy`
right after `--force`.

In Laravel (`multiapi/arco-laravel`), `temporaryUrl()` of a cdn storage returns a CloudFront signed URL under the
domain, `https://shop.example.com/files/<key>?Expires=...&Signature=...&Key-Pair-Id=...`, signed in the function with
no AWS call. No app code changes:

- It applies to every `s3` disk on that storage's bucket: the named disk (`Storage::disk('files')`) and, when the cdn
  storage is the default one, Laravel's stock `s3` disk, so `Storage::temporaryUrl($path, $expiry)` works too. For a
  default cdn storage `AWS_URL` is the CDN base, so `Storage::url()` points at the domain as well.
- Supported options: `ResponseContentDisposition` and `ResponseContentType` (sent as `response-content-disposition`
  and `response-content-type`, part of what is signed). Any other option throws an `InvalidArgumentException` naming it.
  They are not applied to objects under a `public` prefix, which are served as stored: set `ContentDisposition` and
  `ContentType` when you upload them (`Storage::put($path, $contents, ['ContentDisposition' => 'attachment'])`).
- The expiry can be at most 7 days away, as with S3 presigned URLs; later throws an `InvalidArgumentException`.
- Uploads are unchanged: writes go to S3 as before, and `temporaryUploadUrl()` still returns an S3 presigned URL.
- If the signing key (`ARCO_CDN_KEY`) cannot be read, the function logs `{"arco":"cdn_key_invalid"}` once and those
  disks keep S3 presigned URLs. A missing `ARCO_CDN_KEY` (variable not set) falls back to S3 presigned URLs as well.
- An app that registers its own `s3` driver (`Storage::extend('s3', ...)`) replaces this.

### Public prefixes

`public: ['avatars/']` adds a bucket policy that lets anyone read (`s3:GetObject`) the objects under each
prefix, and nothing else: no listing, no writes, the rest of the bucket private. Files are then at
`https://<bucket>.s3.<region>.amazonaws.com/<key>`, which the deploy prints. For that policy Arco turns off
only the two Block Public Access settings about policies on that bucket (`BlockPublicPolicy` and
`RestrictPublicBuckets`); `BlockPublicAcls` and `IgnorePublicAcls` stay on, so an object ACL never makes a
file public.

- When S3 Block Public Access is on **for the whole account** (`BlockPublicPolicy`, "block public access
  granted through new public bucket policies"), it overrides the bucket's own setting: CloudFormation rolls
  the change back and the deploy stops with an error that names the setting. Turn it off in the S3 console
  (Block Public Access settings for this account) and deploy again, or remove the public prefixes. A plain
  access denial on the policy is reported with both possible causes: that setting, or a profile without
  `s3:PutBucketPolicy`.
- Removing the last public prefix (or the storage) deletes the bucket policy, so the bucket is private
  again. A bucket kept after its storage left `arco.php` keeps the two policy settings off, with no policy
  that makes anything public; turn them back on in the S3 console if you want.

### Existing buckets

`->storage('legacy', existing: 'shop-legacy-files')` uses a bucket Arco does not manage, by name. Arco never
creates, changes or deletes it, and does not apply `public`, `expire` or `cors` to it. The bucket must be in
the **app's region**: the disk's region and its URL are the app's. The execution role gets read and write
access to it (below); a bucket in another account also needs a bucket policy that allows that role.

### What stays

Buckets and tables are kept like [queues](#removing-a-queue-and-what-stays), so no file or item is lost:

- Removing a storage from `arco.php` (or `arco storage:remove`) makes the next deploy keep the bucket in AWS
  with its files and say whether it still has any. Copy what you need, then empty and delete it in the S3
  console. `arco remove` keeps every bucket of the environment the same way. Turning `cache()` or
  `failedJobsTable()` off keeps the table with its items (the deploy prints about how many).
- The one exception: a bucket or table created by a deploy that fails and rolls back is deleted
  (`DeletionPolicy: RetainExceptOnCreate`). The resources stack deploys before the app could use it, so it
  is new and empty.
- Adding a storage back under a kept name stops the deploy before any change and prints the line to use the
  kept bucket instead, `->storage('uploads', existing: '<bucket>')` (Arco then no longer manages it), or
  delete the bucket, or choose another storage name. A kept table stops the deploy the same way, with
  `->cache(existing: '<table>')` or `->failedJobsTable(existing: '<table>')`.
- Pointing a storage Arco created at its own bucket with `existing:` hands the bucket over to you: the deploy
  keeps it, says Arco no longer manages it, and the app goes on using it. The same works for a table.
- The bucket policy of public prefixes is not kept: it goes with the storage (or with its public prefixes).
  Re-attaching a formerly public bucket with `existing:` leaves it **private**, so its public URLs answer 403
  even if `arco.php` still lists `public:` prefixes (they are ignored on an `existing` bucket, with a
  warning). Add a bucket policy yourself in the S3 console if those files must stay public.
- S3 bucket names are global. Before creating a bucket the deploy checks its name: when another account
  (or this account, in another region) holds it, the deploy stops before any change. AWS answers the same
  way (403) when the profile lacks `s3:ListBucket` on a bucket of this account: allow it and deploy again.

### Commands

```bash
vendor/bin/arco storage:add uploads --env=production
vendor/bin/arco storage:add files --app --default
vendor/bin/arco storage:add legacy --env=production --existing=shop-legacy-files
vendor/bin/arco storage:public uploads avatars/ --env=production
vendor/bin/arco storage:public uploads avatars/ --env=production --remove
vendor/bin/arco storage:expire uploads tmp/ 1 --env=production
vendor/bin/arco storage:expire uploads tmp/ --env=production --remove
vendor/bin/arco storage:cors uploads https://shop.example.com http://localhost:5173 --env=production
vendor/bin/arco storage:cors uploads http://localhost:5173 --env=production --remove
vendor/bin/arco storage:remove uploads --env=production
vendor/bin/arco storage:list --env=production
```

- `storage:add <name>` takes `--existing=<bucket>` and `--default`. `storage:public <name> <prefix>` adds a
  public prefix, `storage:expire <name> <prefix> <days>` sets the days of a prefix's rule, and
  `storage:cors <name> <origin>...` adds the origins not already there; with `--remove` each takes the entry
  out. On an environment that inherits the storage from the app level, they write the environment's whole
  new value (an environment's option replaces the app's).
- `storage:remove <name>` takes the storage out (on an environment, a storage defined at app level is dropped
  with `->storage('<name>', false)`; with `--app`, Arco warns about environments that keep their own call).
  The bucket stays in AWS.
- All of them take `--env=<env>` or `--app`, edit `arco.php` only (checked like `arco set`) and need
  `arco deploy` to apply.
- `storage:list` shows each storage of the environment: bucket, URL, whether Arco created it, whether it is
  the default disk, public prefixes, expiry rules and CORS origins. Then it lists the **retained buckets**:
  buckets Arco created for this app and environment whose storage is no longer in `arco.php` (found by their
  tags with `tag:GetResources`; without it they show as unknown).
- `arco info` lists each storage with its bucket (or `<bucket> (existing, not managed by Arco)`), whether it
  is the default disk and its public prefixes. `--json` adds `storage`: a list of
  `{name, bucket, url, existing, default, public}`, where `bucket` and `url` are `null` for a bucket Arco
  creates while the account is unknown (not deployed yet, or not readable).

### Storage permissions

The managed execution role gets two statements for every bucket in `arco.php`, `existing` ones included:
`ArcoStorage` (`s3:GetObject`, `s3:PutObject`, `s3:DeleteObject`, `s3:GetObjectAcl`, `s3:PutObjectAcl`,
`s3:AbortMultipartUpload` on the bucket's objects) and `ArcoStorageList` (`s3:ListBucket` on the bucket).
With your own `role()`, give it the same:

```json
{"Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject", "s3:GetObjectAcl", "s3:PutObjectAcl", "s3:AbortMultipartUpload"], "Resource": ["arn:aws:s3:::<app>-<env>-uploads-<account>/*"]},
{"Effect": "Allow", "Action": ["s3:ListBucket"], "Resource": ["arn:aws:s3:::<app>-<env>-uploads-<account>"]}
```

The deploy profile's additions are in
[Permissions for storage and tables](getting-started.md#permissions-for-storage-and-tables).

## Cache and failed-jobs tables

`->cache()` gives the environment a DynamoDB table for Laravel's cache, and `->failedJobsTable()` one for the
failed jobs of its queues:

```php
App::make('shop')
    ->region('us-east-1')
    ->cache()                                           // shop-<env>-cache
    ->failedJobsTable()                                 // shop-<env>-failed-jobs
    ->environment('staging', fn (Environment $env) => $env
        ->cache(false))                                 // no cache table on staging
    ->environment('production', fn (Environment $env) => $env
        ->cache(existing: 'shop-cache'));               // a table Arco does not manage
```

Each is one setting: an environment's call replaces the app's, `cache(false)` turns it off, and
`existing: '<table>'` names a table Arco does not manage. The tables Arco creates are on-demand (pay per
request), have DynamoDB TTL on `expires_at`, are tagged like the buckets, live in the resources stack and
are kept when they leave `arco.php` (see [What stays](#what-stays)):

| Table | Name | Keys |
|---|---|---|
| Cache | `<app>-<env>-cache` | partition key `key` (string): the layout of Laravel's DynamoDB cache store |
| Failed jobs | `<app>-<env>-failed-jobs` | partition key `application`, sort key `uuid` (strings): the layout of Laravel's DynamoDB failed-job provider |

Both need `aws/aws-sdk-php` in `require` (as queues do), and `multiapi/arco-laravel` 0.6 or later wires the
failed-jobs table and a cache table Arco creates. Before any change, the deploy checks the package for
`aws/aws-sdk-php` (cache and failed-jobs table) and `multiapi/arco-laravel` 0.6+ (failed-jobs table: without
it Laravel's failer has no region and no failed job is recorded), and stops with the `composer require` line
to run when one is missing. A cache table works with an older `multiapi/arco-laravel` as long as
`config/cache.php` keeps Laravel's default attributes.

### Cache

| Variable | Value |
|---|---|
| `CACHE_STORE` | `dynamodb` |
| `DYNAMODB_CACHE_TABLE` | the table's name |
| `ARCO_CACHE_TABLE` | the table's name, only for a table Arco created |

- With a table Arco created, `multiapi/arco-laravel` points Laravel's `dynamodb` store at it with the
  attributes the table uses (`key`, `value`, `expires_at`) at runtime, **whatever `config/cache.php` says**
  (for example `id` / `ttl`, copied from Bref's docs). An app that removed the `dynamodb` store gets one.
- With `existing:`, Arco sets only `CACHE_STORE` and `DYNAMODB_CACHE_TABLE`: the store uses the attributes of
  your `config/cache.php` (Laravel's default: `key`, `value`, `expires_at`), which must match the table, and
  Arco does not change the table's TTL.
- DynamoDB's TTL deletes expired items in the background, which can take a while (AWS gives no exact time);
  Laravel ignores an expired item meanwhile, so it only costs storage.
- Laravel's DynamoDB store cannot be flushed: `cache:clear` on it fails ("DynamoDb does not support flushing
  an entire table").
- Your own `variables()` win: setting `CACHE_STORE` or `DYNAMODB_CACHE_TABLE` there overrides Arco's value,
  with a note in the deploy output. Arco then leaves out `ARCO_CACHE_TABLE` (unless your value is the same as
  Arco's), so `multiapi/arco-laravel` does not change the `dynamodb` store.

### Failed jobs

| Variable | Value |
|---|---|
| `QUEUE_FAILED_DRIVER` | `dynamodb` |
| `ARCO_FAILED_JOBS_TABLE` | the table's name (Arco's or the `existing` one) |

Stock `config/queue.php` does not read the table's name from the environment, so `multiapi/arco-laravel`
sets `queue.failed` at runtime: driver `dynamodb`, the table, the region and the function's credentials
(other keys of `queue.failed` stay). Laravel's failed-job handling is unchanged otherwise: `failed()` runs,
and `queue:failed`, `queue:retry` and `queue:forget` work through `arco command`; `queue:flush` does not
(Laravel's DynamoDB provider refuses it and points to TTL): use `arco:failed-jobs --flush` instead
([Queues](#queues)).

Laravel writes each failed job with `expires_at` one week after it failed, and the table's TTL deletes it
after that: **failed jobs in DynamoDB disappear after about a week**. Retry or copy them before. An
`existing` table must have Laravel's layout (`application` + `uuid`), and TTL on `expires_at` for them to
expire.

Setting `QUEUE_FAILED_DRIVER` in your own `variables()` overrides Arco's, with a note; unless your value is
`dynamodb`, Arco then leaves out `ARCO_FAILED_JOBS_TABLE`, so `multiapi/arco-laravel` does not change
`queue.failed`.

### Commands

```bash
vendor/bin/arco cache:add --env=production
vendor/bin/arco cache:add --env=production --existing=shop-cache
vendor/bin/arco cache:remove --env=staging
vendor/bin/arco failed-jobs:add --app
vendor/bin/arco failed-jobs:add --env=production --existing=shop-failed-jobs
vendor/bin/arco failed-jobs:remove --env=staging
```

- `cache:add` and `failed-jobs:add` turn the table on (Arco's, or `--existing=<table>`); `cache:remove`
  and `failed-jobs:remove` turn it off. On an environment that inherits the table from the app level,
  turning it off writes `->cache(false)` (or `->failedJobsTable(false)`); otherwise the call is removed. The
  table stays in AWS.
- `queue:failed-table [--existing=<table>] [--remove]` is the deprecated spelling of `failed-jobs:add` /
  `failed-jobs:remove`: hidden from the command list, it prints a warning and is removed in 1.0.
- `cache(driver:)` takes only `'dynamodb'`, the default, so the editor never writes it (an existing
  `driver: 'dynamodb'` is dropped when it rewrites the call).
- They take `--env=<env>` or `--app`, edit `arco.php` only and need `arco deploy` to apply.
- `arco info` shows `Cache table` and `Failed jobs table` rows with the table's name (or
  `<table> (existing, not managed by Arco)`); `--json` adds `cache` and `failedJobsTable`, each
  `{table, existing}` or `null`.

### Table permissions

The managed execution role gets the `ArcoTables` statement (`dynamodb:GetItem`, `dynamodb:PutItem`,
`dynamodb:UpdateItem`, `dynamodb:DeleteItem`, `dynamodb:Query`, `dynamodb:BatchGetItem`,
`dynamodb:BatchWriteItem`, `dynamodb:DescribeTable` on both tables, `existing` ones included). With your own
`role()`, give it the same:

```json
{"Effect": "Allow", "Action": ["dynamodb:GetItem", "dynamodb:PutItem", "dynamodb:UpdateItem", "dynamodb:DeleteItem", "dynamodb:Query", "dynamodb:BatchGetItem", "dynamodb:BatchWriteItem", "dynamodb:DescribeTable"], "Resource": ["arn:aws:dynamodb:<region>:<account>:table/<app>-<env>-cache", "arn:aws:dynamodb:<region>:<account>:table/<app>-<env>-failed-jobs"]}
```

The deploy profile's additions are in
[Permissions for storage and tables](getting-started.md#permissions-for-storage-and-tables).

## Tables

`->table('<name>')` gives the environment a DynamoDB table of its own, for single-table designs your app reads
and writes through the AWS SDK (state, idempotency keys, sessions of an external API...):

```php
App::make('shop')
    ->region('us-east-1')
    ->table('state', ttl: 'expires_at')                 // shop-<env>-state, TTL on expires_at
    ->environment('staging', fn (Environment $env) => $env
        ->table('state', false))                        // no state table on staging
    ->environment('production', fn (Environment $env) => $env
        ->table('ledger', existing: 'shop-ledger'));    // a table Arco does not manage
```

Signature: `table(string $name, ttl: ?string, existing: ?string)`; write `ttl:` and `existing:` as named
arguments (the second positional argument is reserved for `table('<name>', false)`). Tables merge by name like
`storage()`: an environment's options for a table go over the app's, and `table('<name>', false)` drops it there.

- **Name.** Lowercase letters, digits and hyphens, starting with a letter (the rule of queue and storage names).
  `cache` and `failed-jobs` are reserved: they are the names of Arco's own [cache and failed-jobs
  tables](#cache-and-failed-jobs-tables). The table name `<app>-<env>-<name>` must fit DynamoDB's 255 characters.
- **The table Arco creates** is `<app>-<env>-<name>` in the resources stack: partition key `PK` and sort key `SK`,
  both strings, on demand (`PAY_PER_REQUEST`), tagged `arco:app`, `arco:environment` and `arco:resource` =
  `table:<name>`. Other key schemas and secondary indexes are not available in 0.10.
- **`ttl:`** turns on DynamoDB TTL on that attribute: write the item's expiry there as epoch seconds (a number),
  and DynamoDB deletes the item some time after it (AWS gives no exact time; filter expired items when you read
  them). Adding, removing or renaming the TTL attribute updates the table in place, and **DynamoDB allows one TTL
  change per table per hour**: a second TTL change within the hour makes that deploy's stack update fail and
  roll back. Deploy it again an hour later.
- **`existing:`** names a table Arco does not manage, by name or ARN: no table is created, the execution role
  gets access to it, and the name is passed on as given (an ARN as an ARN: the AWS SDK accepts both as
  `TableName`). `ttl:` with `existing:` is a warning: Arco never changes that table. Two tables of
  `arco.php` (`cache()`, `failedJobsTable()` and `table()` included) cannot name the same DynamoDB table.
- **Kept on remove.** Like the cache table, a table Arco created is kept when it leaves `arco.php` and by `arco
  remove`, with its items (the deploy prints about how many; see [What stays](#what-stays)). Adding a table back
  under a kept name stops the deploy before any change and prints the line that uses the kept table,
  `->table('<name>', existing: '<table>')`. Pointing a created table at itself with `existing:` hands it over to you.

### Using a table from Laravel

Arco sets `ARCO_TABLES` on the web, console and worker functions, a JSON map from each `table()` name to its
DynamoDB table (`{"state":"shop-production-state"}`; only with at least one `table()`). Nothing in
`multiapi/arco-laravel` is needed: read the map in a config file and use the AWS SDK (`aws/aws-sdk-php`, which
picks up the function's credentials and region by itself).

```php
// config/services.php
'arco' => [
    'tables' => json_decode((string) env('ARCO_TABLES', '{}'), true) ?: [],
],
```

```php
use Aws\DynamoDb\DynamoDbClient;

$dynamo = new DynamoDbClient(['region' => env('AWS_REGION'), 'version' => 'latest']);
$table = config('services.arco.tables.state');

$dynamo->putItem(['TableName' => $table, 'Item' => [
    'PK' => ['S' => "order#$orderId"],
    'SK' => ['S' => 'status'],
    'status' => ['S' => 'paid'],
    'expires_at' => ['N' => (string) now()->addDays(30)->getTimestamp()],
]]);

$item = $dynamo->getItem([
    'TableName' => $table,
    'Key' => ['PK' => ['S' => "order#$orderId"], 'SK' => ['S' => 'status']],
])['Item'] ?? null;
```

`examples/laravel` does the same in its `/e2e/table` route.

### Commands

```bash
vendor/bin/arco table:add state --ttl=expires_at --env=production
vendor/bin/arco table:add ledger --existing=shop-ledger --app
vendor/bin/arco table:remove state --env=staging
```

- `table:add <name> [--ttl=<attribute>] [--existing=<table>]` writes `->table(...)`; `table:remove <name>`
  removes it, or writes `->table('<name>', false)` on an environment that inherits it from the app level. The
  DynamoDB table stays in AWS.
- They take `--env=<env>` or `--app`, check the name and options with the validation rules before writing, edit
  `arco.php` only and need `arco deploy` to apply.
- `arco init` does not ask for tables.
- `arco info` shows a `Table <name>` row with the table's name (or `<table> (existing, not managed by Arco)`)
  and `· TTL <attribute>`; `--json` has `tables`: a list of `{name, table, existing, ttl}` (`[]` without
  tables). `arco info --resources` lists the created tables as `dynamodb:table`.

### Permissions of `table()` tables

The managed execution role gets the `ArcoAppTables` statement on each table, created or `existing`, and its
indexes: `dynamodb:GetItem`, `dynamodb:PutItem`, `dynamodb:UpdateItem`, `dynamodb:DeleteItem`,
`dynamodb:Query`, `dynamodb:Scan`, `dynamodb:BatchGetItem`, `dynamodb:BatchWriteItem`,
`dynamodb:ConditionCheckItem`, `dynamodb:DescribeTable`. No table management action: TTL is set by the
resources stack. With your own `role()`, give it the same:

```json
{"Effect": "Allow", "Action": ["dynamodb:GetItem", "dynamodb:PutItem", "dynamodb:UpdateItem", "dynamodb:DeleteItem", "dynamodb:Query", "dynamodb:Scan", "dynamodb:BatchGetItem", "dynamodb:BatchWriteItem", "dynamodb:ConditionCheckItem", "dynamodb:DescribeTable"], "Resource": ["arn:aws:dynamodb:<region>:<account>:table/<app>-<env>-<name>", "arn:aws:dynamodb:<region>:<account>:table/<app>-<env>-<name>/index/*"]}
```

The deploy profile needs the table actions of
[Permissions for storage and tables](getting-started.md#permissions-for-storage-and-tables); the
`arn:aws:dynamodb:*:*:table/<app>-*` resource there covers these tables too.

## HTTP functions

`http()` deploys a second kind of function next to the Web Function: a plain Lambda that runs your Laravel app in web
mode behind its own public Function URL (or, with `via: 'domain'`, only through your `domain()`) and answers
**only the routes you list**.

```php
->http('reports', routes: ['/api/v1/usage', '/hooks/*'], timeout: 30, memory: 1024, maxInstances: 20)
```

It deploys `<app>-<env>-http-<name>` and prints (and `arco info` shows) its URL, which is stable across deploys
because it belongs to the function's `live` alias.

### When to use it

Use it for an endpoint that a few clients call a lot and that does not need the Web Function's size: a usage
beacon, a webhook receiver, a polling route. A Web Function instance is a 2 vCPU / 2 GB environment that handles many
requests at once and is billed for its time while it handles them; a plain Lambda with a small `memory:` handles one
request at a time and is billed per request and per millisecond at that size. Which is cheaper depends on your traffic
and on how long a request takes: measure before moving a route. For everything else, keep serving the route from the
Web Function (and its custom domain, if any).

### Options

| Option | Default | What it does |
|---|---|---|
| `routes:` | required | Absolute paths the function serves: exact (`/api/v1/usage`) or a prefix ending in `/*` (`/hooks/*`, which matches only below the prefix). Written decoded (`/a b`, not `/a%20b`: a route with `%` is refused, because requests are matched on the decoded path). No query string and no `{param}` syntax: the app's own router still resolves the request, the list only decides what reaches it |
| `timeout:` | 30 | Seconds (1 to 900) |
| `memory:` | 1024 | MB (128 to 10240); Lambda gives CPU in proportion |
| `via:` | `'url'` | `'url'` serves the function from its own public Function URL. `'domain'` serves it through the environment's `domain()` instead, and the Function URL stops being public (see [Serving through the domain](#serving-through-the-domain)) |
| `maxInstances:` | none | Reserved concurrency of the function (at least 1). It is taken from the account's unreserved Lambda concurrency pool, so it cannot be set higher than what the account has left. Not setting it lifts **any** reserved concurrency the function has, including one set outside Arco (console or API), on every deploy |

The name starts with a lowercase letter and holds lowercase letters, digits and hyphens; `<app>-<env>-http-<name>` must
fit Lambda's 64 characters. Repeated calls for a name accumulate; an environment's entry merges over the app's;
`http('reports', false)` in an environment drops an app-level entry.

### How requests are served

- **The URL is public** (`AuthType NONE`, with `via: 'url'`). Anyone who knows it can call the listed routes:
  authenticate in the app, with middleware, as you would for the Web Function with `auth('public')`. With
  `via: 'domain'` the URL is IAM-only and the function is reached through the domain.
- **Only listed routes reach the app.** Any other path answers `404` from the function itself, with the header
  `x-arco-http: not-served`, before Laravel boots a request. (With `via: 'domain'` the routes decide what CloudFront
  sends to the function, and the function serves whatever arrives through the domain.) `/.arco-http-check` is reserved:
  Arco calls it to verify a deploy, and it always answers `404` with that header.
- **Laravel apps only**, with `multiapi/arco-laravel` `^0.27` (`^0.29` for `via: 'domain'`). A process app (`arco.json` or `go.mod`)
  refuses `http()` with `config.http_requires_laravel`. `arco.json` has no `http` key. A [config layer](config-layer.md)
  carries them too, `"http": {"<name>": {"routes": [...], "timeout", "memory", "maxInstances", "via", "adopt"}}` under the
  environment (see [HTTP functions in the layer](config-layer.md#http-functions)).
- **Payload.** The Function URL has Lambda's 6 MB request and response limit and does not stream (the
  [Responses](#responses) section describes the Web Function, which does). Form and multipart bodies work.
- **Forwarded headers are Lambda's.** The client IP, host and scheme are what the Function URL reports; any incoming
  `X-Forwarded-*`, `Forwarded` or `CloudFront-*` header from the client is dropped, so `request()->ip()` and
  `request()->secure()` cannot be spoofed. A function with `via: 'domain'` is the exception: see
  [Serving through the domain](#serving-through-the-domain).
- **Telemetry:** each request counts as a `web` invocation ([Telemetry](telemetry.md)).
- **VPC:** with `vpc()` the HTTP functions run in the VPC like the workers do.

### Serving through the domain

```php
->domain('shop.example.com')
->http('status', routes: ['/_status', '/p/*'], via: 'domain')
```

With `via: 'domain'` the function is not reached at its own `*.lambda-url` address but at the environment's custom
domain: CloudFront routes the listed paths to the function and everything else to the Web Function, so a client sees
one host. The function's URL turns IAM-only (`AuthType AWS_IAM`): only the environment's CloudFront distribution may
call it, through an origin access control. `arco deploy` prints each served URL (`deploy.success_http_domain`), and
`arco info` shows them with the Function URL labelled IAM-only; `--json` has them in `served`.

Use it when the clients should call your own domain (no second hostname to document, allow-list or certificate-pin),
or when you want CloudFront in front of the function. Keep `via: 'url'` for **webhook receivers**: a provider that posts
to you does not send the header described below.

- **Needs `domain()`** in the same environment (`config.http_via_domain_needs_domain`). With `tenantDomains()` the tenant
  distribution gets the same routes, so customer domains serve them too; the served URLs list only the `domain()`
  domains. Removing `domain()` while a function is `via: 'domain'` is refused; the function is unlinked from
  CloudFront when it goes back to `via: 'url'` (with or without `domain()`).
- **Laravel apps only, with `multiapi/arco-laravel` `^0.29`**: the function must trust the host and client IP that
  CloudFront forwards (below). `arco deploy` refuses an older package.
- **Route rules.** An exact route `/x` becomes the CloudFront path patterns `/x` and `/x/`; a prefix `/p/*` becomes
  `/p/?*`, so `/p/` itself stays on the Web Function; `/*` is refused (it would take the whole site). Routes use only
  CloudFront's path-pattern characters (letters, digits and ``_ - . * $ / ~ " ' @ : + &``), at most 255
  characters (`config.http_route_invalid` otherwise). Two functions with `via: 'domain'` may not serve overlapping
  routes (`config.http_route_taken`), and a route may not overlap a path the framework preset caches, such as
  `/build/*` (`config.http_route_cached`).
- **At most 75 CloudFront behaviors** per distribution in total, counting the cached paths (`config.http_via_domain_too_many_routes`). 75 is CloudFront's default quota for cache behaviors per distribution, which AWS can raise; Arco checks the default:
  an exact route takes two, a prefix route one. Prefer prefixes when the quota is tight.
- **POST and PUT need `x-amz-content-sha256`.** Lambda requires the SHA-256 of the body, in hex, in that header for a
  request that CloudFront signs for a Function URL. Browsers and webhook providers do not send it, so a body request
  without it gets a visible `403` (every method is routed to the function on purpose, so the failure is not hidden
  behind the Web Function). Use GET routes, or call from your own client, which can add the header:

  ```js
  const body = JSON.stringify({ event: 'ping' });
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(body));
  const sha256 = [...new Uint8Array(digest)].map(b => b.toString(16).padStart(2, '0')).join('');
  await fetch('https://shop.example.com/api/v1/usage', {
    method: 'POST',
    headers: { 'content-type': 'application/json', 'x-amz-content-sha256': sha256 },
    body,
  });
  ```

  Laravel's CSRF protection also applies to a POST route that lives in `routes/web.php`: exempt it (or serve it from
  `routes/api.php`), or it answers `419`.
- **Trusted proxy.** Arco sets `ARCO_HTTP_BEHIND_CLOUDFRONT=1` on the function. It then takes the host from
  `X-Forwarded-Host` (set by Arco's viewer function on the distribution) and the client IP from `CloudFront-Viewer-Address`
  (the distribution forwards it through the managed `AllViewerExceptHostHeader` origin request policy); other forwarded
  headers are still dropped. A function with `via: 'url'` ignores these headers and drops any `CloudFront-*` header a caller sends.
  The trust boundary is IAM: an AWS principal in your account allowed `lambda:InvokeFunctionUrl` on the function can call
  its Function URL directly with a signed request, set those headers and reach any route of the app. Grant that
  permission only to roles you trust as much as CloudFront (the deploy profile needs it for its check).
- **Sessions must live in a shared store** (`database`, `redis` or `dynamodb`, not `file` or `array`) when the Web
  Function and the HTTP function both use them: they are different Lambda instances with different disks.
- **Switching** a function between `'url'` and `'domain'` is a deploy. The Web Function keeps serving the paths until
  CloudFront moves them. Switching to `'domain'` makes the Function URL IAM-only first (direct callers of the old public
  URL get `403` from then on), then the stack routes the paths to it. The function's Lambda permissions for CloudFront are `ArcoHttpCloudFrontUrl-<distributionId>`
  and `ArcoHttpCloudFrontInvoke-<distributionId>` (principal `cloudfront.amazonaws.com`, `AWS:SourceArn` the
  distribution, on the `live` alias); the public permission is removed only after a SigV4-signed check of the URL
  passes, and if that check fails CloudFront stays as it was. Switching back to `'url'` makes the URL public first, then the stack
  drops the routes, then the CloudFront statements go. For the few minutes a stack update takes, CloudFront still routes
  the paths to the function, which by then sees its own Function URL host (so `url()` links point at the
  `*.lambda-url` address, not your domain). A function removed from the configuration is deleted after the
  stack stops routing to it.

### A warm function keeps Laravel booted

Between requests a warm function keeps the application booted, as the queue workers do. Each request runs through
Laravel Octane's worker, the one a web function runs: it gets a sandbox (a copy) of the booted application, and
Octane's listeners reset, before the request, what Laravel keeps per request: auth guards, the session, queued
cookies, the locale, the configuration (a `config()->set()` lasts for its request only), the URL generator (and
`URL::defaults()`), the `array` cache, `once()`, `Str` caches, the translator, the paginator, Vite and the shared
props of Inertia, among the rest of Octane's `listeners` list. Octane's `RequestReceived`, `RequestHandled` and
`RequestTerminated` events reach the app, so packages that listen to them behave as under Octane: Sentry keeps each
request's user and breadcrumbs in a scope of its own. A published `config/octane.php` applies too (its `listeners`,
`warm` and `flush`). Arco adds what Octane does not do: a database transaction a request left open is rolled back to
level 0 on every connection already resolved, and with `releaseDatabaseConnections()` the connections close.

It does **not** reset data your code put in global state: static properties, singletons it changes, and
`View::share()` data. A middleware that sets one of these must set it on **every** request, never conditionally
("only if the header is present"), or one request's value leaks into the next. The `array` session driver keeps
nothing between requests. A service provider that reads `request()` while booting sees a placeholder
`http://localhost/` request, as in `artisan` commands.

The sandbox costs about half a millisecond per request (measured on the example app in an arm64 container: 0.4 ms
per request before, 0.9 ms with Octane's worker, for a small JSON route) and about 40 ms once, when the function
starts, to load the deferred providers and resolve the services Octane warms.

Laravel boots fully when the function starts, so a broken provider or configuration is an initialisation error
(`Arco.HttpInit` in the logs and in the deploy check), not a failure on the first request.

### Deploy, rollback and remove

The deploy creates or updates each HTTP function and publishes a version, after the Web Function has been verified.
Before anything serves it, Arco invokes that exact version (`lambda:InvokeFunction` with the version as qualifier) with
a synthetic Function URL event for `GET /.arco-http-check`, and the version must answer `404` with
`x-arco-http: not-served` and no function error. Only then does `live` move to it and, for a new function, the URL and
its public permission get created; a final call to `/.arco-http-check` through the URL confirms it. If the pre-check
fails, `live` does not move and nothing public is created; if the final check fails, an existing function goes back to
its previous version and a new function loses its URL. Either way the deploy warns (`deploy.http_failed`; the Web Function
stays deployed and the other HTTP functions go on). A clean-up that cannot finish is reported too (`deploy.http_cleanup_failed`), because the URL may still serve
the failed version. An entry removed from `arco.php` or from the config layer is deleted on the next deploy (`deploy.http_removed`), and
`arco remove` deletes all of the environment's HTTP functions. They appear in `arco info --resources` (as deleted
after a remove). `arco deploy --json` and `arco remove --json` always carry `"http"` in the result (`{}` when there
is none): name to `{function, url, via}`, only for functions that passed this deploy's check. `arco info --json` has
`http`: name to `{function, url, routes, memory, timeout, maxInstances, via, served}` (`served` lists the full URLs
through the domain, `[]` for `via: 'url'`), plus an `error` code when the URL could not
be read; `arco info --resources --json` carries the same `http`. For a function with `via: 'domain'` the deploy checks
the new version as above, signs a request to the URL with SigV4, and only then links CloudFront
(`deploy.http_linked`; `deploy.http_unlinked` when it goes back to `'url'` or `domain()` is removed). If the CloudFront
statements cannot be updated the deploy warns (`deploy.http_link_failed`) and if the Function URL cannot be read it
leaves the function off the domain for this deploy (`deploy.http_url_unreadable`).

The HTTP functions run the console package, so the package must stay under Lambda's 250 MB limit for classic functions
(`deploy.http_package_too_large` otherwise).

### HTTP function permissions

The deploy profile needs the Lambda actions listed under
[Permissions for HTTP functions](getting-started.md#permissions-for-http-functions) for `*-http-*` functions, including the Function
URL actions (`lambda:CreateFunctionUrlConfig`, `lambda:GetFunctionUrlConfig`, `lambda:UpdateFunctionUrlConfig`,
`lambda:DeleteFunctionUrlConfig`), `lambda:AddPermission`, `lambda:GetPolicy` and `lambda:RemovePermission` (the public
permission of the URL), `lambda:GetFunctionConcurrency` and `lambda:DeleteFunctionConcurrency` (every deploy reads the
reserved concurrency, to lift a limit that left `arco.php`) and, with `maxInstances:`, `lambda:PutFunctionConcurrency`. The pre-check needs `lambda:InvokeFunction` on `*-http-*` functions.
With `via: 'domain'` the deploy also calls the IAM-only Function URL signed with the profile's credentials, which needs
`lambda:InvokeFunctionUrl` on `*-http-*`, and `lambda:UpdateFunctionUrlConfig` must be allowed with `AuthType AWS_IAM`
(a guarded profile whose `lambda:FunctionUrlAuthType` condition allows only `NONE` must allow `AWS_IAM` too).
If the concurrency cannot be set or lifted, the deploy warns (`deploy.http_concurrency_failed`) and the function stays
live. Without `lambda:GetFunctionUrlConfig`, `arco info` shows the URL as
unknown (`info.http_denied`).

## Event web mode

> **Experimental.** Event web mode is new in this release. Its parts are covered by unit tests, and the end-to-end
> suite deploys it on a local emulator (the function, its check, the API and the remove), but it has not yet been run
> end to end on real AWS. Try it on a staging environment first, and tell us what you find.

By default an environment's web is a Lambda Web Function. `web('event')` serves it from a classic Lambda function
instead, `<app>-<env>-web`, behind an API Gateway **HTTP API** that Arco creates, kept warm by a ping that Arco
schedules. `domain()` keeps working: CloudFront stays in front, with the HTTP API as its origin and `public/` on S3.
`web('event', api: 'rest')` puts a REST API there instead (method ANY on `/` and `/{proxy+}`, AWS_PROXY payload 1.0,
every media type passed as binary, stage `live`); `sa-west-1`, which has no HTTP APIs, needs it
(`validation.region_http_api`). The app answers on `https://<id>.execute-api.<region>.amazonaws.com/live`, sees `/live`
as its base path (links include it), and `rateLimit()` throttles every method of the stage. With `domain()` the
distribution's API origin is the REST API's host with `/live` as its origin path: the app answers on the domain without
the stage (it reads the host from CloudFront's `X-Forwarded-Host`, so links have no `/live`), and the execute-api URL
answers only through CloudFront, as with the HTTP API. REST APIs cost more per request (below) and wait at most 29 s for the function.
Changing `api: 'http'` to `'rest'` deletes the HTTP API Arco made on the next deploy (its URL changes); going back from
`'rest'` to `'http'` leaves the REST API `<app>-<env>`, which you delete in the API Gateway console.
This is how many Laravel apps run on Lambda today; to move one deployed with Bref and the Serverless Framework, read
[Migrating from Bref](migrating-from-bref.md).

```php
->environment('production', fn (Environment $env) => $env
    ->web('event')                                       // classic Lambda + HTTP API
    ->domain('shop.example.com'))

->web('event', memory: 1024, warm: 5, requestsPerProcess: 250)
->web('function')                                        // the default: the Web Function
```

### When to use it

A Web Function instance is a 2 vCPU / 2 GB environment that handles many requests at once and is billed for its time
while it handles them. An event function handles one request at a time per instance and is billed per request, by API
Gateway and by Lambda, plus the milliseconds each request takes at `memory:`. With modest traffic of short requests the
event function can cost less; with heavy traffic, long requests or streamed responses the Web Function usually wins,
and it has none of the limits below. Compare both with your own traffic and request durations before switching, as
for [HTTP functions](#when-to-use-it).

Prices per million requests at the time of writing (us-east-1; check AWS's pricing pages for your region):

| Per million requests | |
|---|---|
| API Gateway HTTP API | US$1.00 (the first 300 million a month) |
| API Gateway REST API (`sa-west-1`, no HTTP APIs there) | about US$3.50 (the first 333 million a month; check the sa-west-1 price) |
| CloudFront HTTPS requests (with `domain()`) | about US$1.00 (US and Europe) |
| Lambda | requests plus GB-seconds at `memory:` |

Static files add S3 requests on CloudFront cache misses only (US$0.0004 per 1,000 GETs) and the storage of the build
output. The warm-up adds one invocation every `warm` minutes (8,640 a month at 5 minutes). All three are small next to
the rest.

What event mode does not have, in this release: streamed responses, responses over 6 MB, requests longer than
29 seconds, `auth('iam')`, `http(via: 'domain')` and process apps (see [Limits](#limits-of-event-web-mode)).
[Tenant domains](#tenant-domain-routing) work in event mode, with either API (see
[Tenant domains in event web mode](#tenant-domains-in-event-web-mode)).

### Options

| Option | Default | What it does |
|---|---|---|
| mode (first argument) | `'function'` | `'function'` (the Web Function) or `'event'`; anything else is `config.web_mode_invalid` |
| `memory:` | 1024 | MB, 128 to 10240 (`config.web_memory`); Lambda gives CPU in proportion. Event mode only |
| `warm:` | 5 | Minutes between warm-up pings, 1 to 60, or `false` for no ping (`config.web_warm`). Event mode only |
| `requestsPerProcess:` | none | After this many requests the process exits once its answer is sent, and Lambda starts a fresh one for the next request; at least 1 (`config.web_requests_per_process`). Bref calls it `BREF_LOOP_MAX`. Event mode only |

`web()` is set at app or environment level. Each option merges on its own: an environment's `web('event')` keeps an
app-level `memory:`, and an environment's `web('function')` turns event mode off there. A
[config layer](config-layer.md#settings) sets it as `settings.web`; `arco.json` has no `web` key.

The other settings in event mode:

- **`timeout()`** is the function's timeout. API Gateway waits at most 30 seconds for an answer, so event mode refuses
  more than 29 (`config.web_event_timeout`, `{timeout, max}`). Without `timeout()` it is 28, not 30.
- **`maxInstances()`** is the function's reserved concurrency, taken from the account's unreserved Lambda concurrency.
  Not setting it lifts any reserved concurrency the function has, as for `http()`'s `maxInstances:`.
- **`rateLimit()`** throttles the HTTP API's `$default` stage: the value is both the rate and the burst. API
  Gateway's account limits still apply above it: by default 10,000 requests per second with a bucket of 5,000
  across all the account's APIs in a region (2,500 and 1,250 in newer regions such as Milan, Jakarta and Zurich;
  AWS lists them in [Amazon API Gateway quotas](https://docs.aws.amazon.com/apigateway/latest/developerguide/limits.html)),
  and a higher rate can be requested from AWS. Removing `rateLimit()` deletes and recreates the stage, because API
  Gateway cannot reliably clear stage limits in place: the API answers 404 for a few seconds during that deploy.
- **`concurrency()`** has no meaning (one request at a time per instance): a validation warning says it is ignored
  (`config.web_event_ignored`, `{setting}`).
- **`auth('iam')`** is refused (`config.web_event_auth`); the web is public, or reachable only through CloudFront
  with `domain()` (see [Protecting the origin](#protecting-the-origin)).
- **`http()` with `via: 'domain'`** is refused (`config.web_event_http_via_domain`, `{name}`): the distribution's
  routes go to the API and the bucket. An `http()` function with `via: 'url'` works as usual.
- **`tenantDomains()`** works as in function mode, with a tenant distribution in front of the API (see
  [Tenant domains in event web mode](#tenant-domains-in-event-web-mode)). Before this release it was refused with
  `config.web_event_tenant_domains`.
- **`runtime()`**: the function runs the console package, so the PHP version, `phpIni()` and the extensions are those
  of the console function. Octane, FrankenPHP and their settings (`workers()`, `maxThreads()`, `threads()`) do not
  apply.
- **`vpc()`**: the function runs in the VPC as the console and workers do.
- **Process apps** (`arco.json` or `go.mod`) cannot use event mode (`config.web_event_requires_laravel`).
- **Names.** `<app>-<env>-web` must fit Lambda's 64 characters (`validation.function_name_length`). Classic functions
  and Web Functions share Lambda's names, so the validator refuses an environment `x` in event mode next to an
  environment `x-web` in the same file (`config.web_event_name_collision`), and the deploy refuses, even with
  `--force`, a `<app>-<env>-web` function tagged for another app or environment (`deploy.not_owned`) or a Web Function
  of that name (`deploy.web_name_taken`).
- **Packages.** Event mode needs `multiapi/arco-laravel` `^0.30`; the deploy stops
  before any change with `deploy.needs_packages` and the `composer require` line otherwise.

### What gets deployed

- **The function** `<app>-<env>-web`: a classic Lambda (arm64) running the Laravel app through
  `multiapi/arco-laravel`'s HTTP loop, with a `live` alias, the `arco:app` and `arco:environment` tags and the
  environment's execution role. It runs the console package (the web package is not uploaded), which must stay under
  Lambda's 250 MB limit for classic functions (`deploy.web_package_too_large`).
- **The HTTP API** `<app>-<env>` (API Gateway v2), tagged like the rest: one Lambda proxy integration on the `live`
  alias (payload format 2.0, timeout `timeout() + 1` seconds, at most 30), the route `$default`, the stage `$default`
  (auto-deploy, throttled by `rateLimit()`), and the statement `arco-web-gateway` on the function letting this API,
  and only this API, invoke it.
- **The warm-up rule** `arco-<app>-<env>-web-warm` (EventBridge, `rate(<warm> minutes)`), targeting the `live` alias,
  with the statement `arco-web-warm`.
- **With `domain()`**: the assets bucket `arco-web-assets-<app>-<env>-<account>` and the CloudFront distribution (below).
- **No Web Function** and no Web Function endpoint.

### How requests are served

The function answers, in this order: a warm-up ping; a request without the origin header, with `domain()` (403); the
reserved `/.arco-http-check` (404 with `x-arco-http: not-served`, used by the deploy's check); a file of `public/`
(see [Static files](#static-files-in-event-mode)); and everything else goes to Laravel. There is no route list: every
other path reaches the app.

- **Laravel stays booted.** Between requests the process keeps the application booted and runs each request through
  Octane's worker, exactly as an HTTP function does: read [A warm function keeps Laravel booted](#a-warm-function-keeps-laravel-booted)
  for what is reset and what is not. A broken provider or configuration fails the boot (`Arco.HttpInit` in the logs
  and in the deploy check). `requestsPerProcess:` restarts the process after that many requests, for apps that leak
  memory.
- **One request at a time.** An instance serves one request; concurrent requests start more instances, each with a
  cold start (Laravel boots once per instance).
- **Host and client IP.** Without `domain()` they are what API Gateway reports, and any incoming `X-Forwarded-*` or
  `Forwarded` header is dropped. With `domain()`, and only when the origin header is valid, the host is the viewer's
  (`X-Forwarded-Host`, which CloudFront's `ForwardHost` function writes) and the client IP is CloudFront's
  `CloudFront-Viewer-Address`, so `request()->ip()` is the viewer's address and cannot be chosen by the viewer.
- **The API Gateway request context** (`requestContext` of the event: request id, stage, ...) is the request attribute
  `arco.request_context`: `$request->attributes->get('arco.request_context')`.
- **Binary responses** are detected per response and sent base64-encoded: there is nothing to configure (Bref's
  `BREF_BINARY_RESPONSES` has no counterpart).
- **Compression.** Text bodies over 1 KB are gzip-compressed when the request accepts gzip and the response has no
  `Content-Encoding` (not for ranges, `206` or `Cache-Control: no-transform`; a strong `ETag` becomes weak, and `Vary`
  gains `Accept-Encoding`).
- **Timeout.** Lambda stops the function at `timeout()`; API Gateway then answers with an error. The runtime also
  sets PHP's time limit to `timeout()` for each request, but PHP counts CPU time on Linux, not the time spent waiting
  for a database or an HTTP call, so a request blocked on I/O is stopped by Lambda, not by PHP.
- **Logs** go to `/aws/lambda/<app>-<env>-web` (no `.local` copy): `arco logs --source web` reads it, and
  `logRetention()` applies to it. Headers over 9.5 KB log a warning (`{"arco":"warning","type":"headers_too_large"}`)
  with the request id, because API Gateway turns more than 10 KB of response headers into a 500.
- **Telemetry:** each request counts as a `web` invocation ([Telemetry](telemetry.md)); warm-up pings do not.

### Warm-up

Every `warm` minutes the rule invokes the `live` alias with `{"arco": "warm"}`. The function answers at once, without
running a Laravel request, logging it or counting it, so one instance stays booted between visits. Only one: when two
requests arrive together, the second starts its own instance. `warm: false` deletes the rule on the next deploy. If
the rule cannot be created or updated, the deploy warns (`deploy.web_warm_failed`, `{error}`) and stays live.

### Static files in event mode

There is no web server in front of PHP in event mode, so `public/` is served another way.

**With `domain()`**, from S3, as Lift does for Bref apps:

- The deploy uploads every file of `public/` to the assets bucket after the function's check and before the deploy
  commands, so new pages never point at files that are not there yet (`deploy.step_web_assets`, `{count}`). Unchanged
  files are skipped. Not uploaded: PHP files (`php`, `phtml`, `phar`, `inc`), any path with a segment starting with a dot
  (`.htaccess`, `.well-known/...`), at the top level the `storage` link and Vite's `hot` file, and a top-level name
  with a character CloudFront cannot take in a path pattern (anything but letters, digits and `_ - . $ ~ " ' @ : + &`:
  a space, `*`, `?`, `%`, parentheses...). The function serves the files that stay out of the bucket, up to about
  4.5 MB each (a larger one answers `500` with `x-arco-error: static-file-too-large`). Paths under `.well-known/`
  reach the app: serve them with a route if you need them. A request for a file that is not in the bucket answers
  `403` from S3, not `404`.
- `Content-Type` comes from the extension; `Cache-Control` is `public, max-age=31536000, immutable` under `build/`
  and `public, max-age=300` elsewhere, so a changed unhashed file may be served from a cache for up to 5 minutes.
- The bucket is private (public access blocked, encrypted) and only the environment's distribution may read it,
  through an S3 origin access control. It is tagged `arco:managed=web-assets` and holds build output, not data:
  `arco remove` empties and deletes it, the one exception to "user data stays".
- CloudFront gets one cached behavior per top-level entry of `public/` (a directory `d` gives `/d/*`, a file `f` gives
  `/f`), in front of the default behavior that goes to the API. CloudFront allows 75 behaviors per distribution by
  default (an adjustable quota; Arco checks the default): with more top-level entries, the deploy stops before any AWS
  change with `deploy.web_assets_too_many_paths` (`{count, max}`). Move top-level files into a directory, which takes
  one behavior.
- A file that leaves `public/` stays in the bucket until the next successful deploy after the one that removed it, so
  pages rendered by the previous version keep working during the switch. A file whose content changes under the same
  name is overwritten before the new version is verified: if the verification fails and traffic goes back, the
  previous version serves the new copy. Use hashed file names (Vite's `public/build/`) for anything that changes with
  the code. If the old files cannot be deleted, the deploy warns (`deploy.web_assets_prune_failed`, `{bucket, error}`).

**Without `domain()`** there is no bucket and no CloudFront: the function serves the files of `public/` itself, so the
API URL works for testing. Only existing files, never PHP, never a path with a dot segment, never a link that points
outside `public/` (so `public/storage` is not served: use [`storage()`](#storage) with public prefixes). Each file is
read whole and sent base64-encoded within Lambda's 6 MB, so a binary file over about 4.5 MB answers 500. There is no
`304 Not Modified`: every request sends the whole file. The same `Cache-Control` rules apply.

### Protecting the origin

API Gateway does not take CloudFront's origin access control, so with `domain()` Arco protects the origin with a
shared secret instead:

- CloudFront sends the header `x-arco-origin: <secret>` with every request to the API. The secret is random,
  generated on the first event-mode deploy with `domain()`, kept in the function's environment and read back from the
  function on later deploys, so both sides always hold the same value. Arco never prints it, nor writes it to steps,
  `--json` or error messages.
- A request without the right header answers `403` with `x-arco-web: origin-denied`, before Laravel runs. The API's
  `execute-api` URL is public DNS, so such requests still reach API Gateway and Lambda (and count as requests for
  both); `rateLimit()` applies to them too.
- Anyone who can read the function's configuration (`lambda:GetFunctionConfiguration`) can read the secret: treat
  that permission as access to the origin.
- Because the host and the client IP come from CloudFront only when the header is valid, the
  [known residual](#protecting-the-endpoint) of the Web Function (a viewer-chosen `X-Forwarded-For`) does not apply in
  event mode.

Without `domain()` there is no secret, and the `execute-api` URL is the public address of the web.

### Deploy, verify, rollback and remove

A deploy in event mode keeps the usual order, with the function's version in place of a Web Function revision:

1. Build and upload the console package.
2. **Prepare** (`deploy.step_web_function`, `{function}`): create or update `<app>-<env>-web` and publish a version.
   `live` does not move.
3. **Check**: Arco invokes that version with a synthetic HTTP API event for `GET /.arco-http-check` (with the origin
   header when there is one). It must answer `404` with `x-arco-http: not-served` and no function error, which proves
   that the process boots. Otherwise the deploy fails with `deploy.web_check_failed` (or `deploy.web_check_failed_first`
   on a first deploy), `{function, version, error}`, and nothing public changed.
4. **Static files** to the assets bucket (with `domain()`), then the deploy commands.
5. **Release** (`deploy.step_traffic`): `live` moves to the version, the HTTP API is created or updated
   (`deploy.step_web_gateway`, `{url}`) and the reserved concurrency is set. If this fails, `live` goes back (on a first
   deploy, the API is deleted); a failed undo is the warning `deploy.web_undo_failed` (`{function, error}`).
6. **Verify**: the preset's health path (`/up`) through the API URL, with the origin header if any, so the app itself
   is checked. On failure `live` goes back to the previous version. On a first deploy there is none: the API this
   deploy created and the `live` alias are deleted and the function stays without traffic (`deploy.web_api_removed`,
   `{function}`).
7. Then, as usual: console alias, scheduler, workers, HTTP functions and the domain stack (origin = the API, plus the
   bucket policy), the clean-up of a [mode switch](#switching-web-modes), the warm-up rule, and the clean-up of old
   function versions (the new and the previous one are kept) and old static files.
8. **Cold start**: the init duration of the version's first instance (usually the one step 3 started), read from the
   function's log group `/aws/lambda/<app>-<env>-web`: the earliest `REPORT … Init Duration: N ms` line in the
   version's streams (`<YYYY/MM/DD>/[<version>]…`). The function logs Lambda's plain-text format, so the filter is the
   text pattern `"REPORT RequestId" "Init Duration"`. As in function mode the lookup runs last and gives up after
   about 60 seconds (`Cold start: not available yet`); it never fails the deploy.

There is no `arco rollback` command: rolling back is the automatic step of a failed verification. `arco deploy` prints
the API URL (`deploy.success_web_event`, `{url}`); with `domain()` that URL answers only through CloudFront.
`arco deploy --json` has `web` in the result: `{mode, function, url}`, where `url` is the HTTP API's URL in event mode
and the Web Function's endpoint URL in function mode. `arco remove --json` and refused results carry `"web": null`.

`arco info` shows a `Web (event mode)` row with the function, the API URL and the warm-up interval. `arco info --json`
has `web`: `{mode, function, url, memory, timeout, warm, requestsPerProcess}` (`memory`, `warm` and
`requestsPerProcess` are `null` in function mode), and `endpoint_auth` is `NONE` in event mode. `arco info --resources`
lists the function, the API (type `apigateway:apis`), the warm-up rule and the assets bucket, and `--json` carries the
same `web`.

`arco remove` deletes, each after its ownership check (any foreign one refuses the remove before anything is deleted):
the warm-up rule, the HTTP API, the function and the assets bucket (emptied first; `remove.step_web`, `{name}`), then,
as usual, the CloudFront stack, the DNS records and the rest. Queues, buckets of `storage()` and tables stay. A bucket
named like the assets bucket but without the `arco:managed=web-assets` tag is not the assets bucket and is kept. The
bucket errors are `remove.web_assets_not_owned` and `remove.web_assets_remove_stuck` (`{bucket}`; an object lock or a
policy that denies deletes). When event mode left resources but `arco.php` now says `web('function')` and the function
is already gone (a remove that stopped half way), `remove` still finds the API, the rule and the bucket by their tags
and deletes them.

### Switching web modes

An existing environment can move between `web('function')` and `web('event')` with a deploy:

- **Function to event.** The deploy creates and checks the event function and the API as above. With `domain()` the
  same distribution moves its origin to the API: the deploy waits until the distribution is `Deployed`, then removes
  the Web Function's `ArcoCloudFront` statement and deletes the Web Function (`deploy.step_web_switch`, `{from, to}`),
  with no downtime. Without `domain()` the web address changes (`deploy.web_url_changed`, `{from, to}`).
- **Event to function.** The mirror: the Web Function is created and verified, the origin moves back (with the origin
  access control), then the warm-up rule, the API, the assets bucket and the event function are deleted.
- A failure before the origin moves leaves the old mode serving and deletes nothing. A failure of the clean-up after
  it is the warning `deploy.web_switch_failed` (`{error}`): the old resources get no traffic and the next deploy tries
  again.
- Do the switch with `domain()` still set. Function to event with `domain()` just removed, while its stack still
  exists, is refused before any change (`deploy.web_switch_domain_left`, `{stack, from, to}`); event to function in
  the same situation keeps the event resources with the warning `deploy.web_switch_kept` (`{from, to, stack}`).
- Other warnings of the switch: `deploy.web_switch_skipped` (`{function}`, a Web Function whose tags could not be read
  or written was not deleted), `deploy.web_switch_unchecked` (`{function, error}`, a function-mode deploy could not
  look for a left event function) and `deploy.web_switch_stack_unreadable` (`{stack, function, error}`).

Every verified function-mode deploy looks for a left `<app>-<env>-web` (`lambda:GetFunctionConfiguration`); a profile
without that permission simply skips the switch clean-up.

### Limits of event web mode

- **30 seconds.** API Gateway HTTP APIs wait at most 30 s for the function: `timeout()` is 29 at most (28 by default).
- **6 MB.** Requests and responses go through Lambda's 6 MB invoke payload. A larger response answers `500` with
  `x-arco-error: response-too-large` and logs `{"arco":"error","type":"response_too_large"}`; binary bodies are
  base64-encoded, so their limit is about 4.5 MB. Send large files from S3 ([`storage()`](#storage)) instead.
- **No streaming.** API Gateway HTTP APIs cannot stream: the answer is buffered and sent when the app has finished
  it, so `response()->stream()` and server-sent events arrive whole, in one piece, at the end.
  [Responses](#responses) describes the Web Function, which streams.
- **Work after the response.** `defer()` and terminate callbacks (`app()->terminating()`) run once the answer is sent,
  in the same execution environment, so they do not delay it. They still count towards `timeout()` and the function's
  duration, and the environment takes no other request until they finish.
- **10 KB of response headers**, or API Gateway answers 500 (the function logs a warning above 9.5 KB).
- No `auth('iam')`, no `tenantDomains()`, no process apps, no WebSockets, no API Gateway authorizers, usage plans or
  API keys, and no custom domain on API Gateway itself (`domain()` is on CloudFront). The app handles CORS.

### Permissions for event web mode

The deploy profile needs API Gateway, EventBridge, Lambda and (with `domain()`) S3 and CloudFront actions on top of
the minimal ones: [Permissions for event web mode](getting-started.md#permissions-for-event-web-mode). The execution
role only gains the function's log group.

## Lambda layers

`layers()` attaches your own [Lambda layers](https://docs.aws.amazon.com/lambda/latest/dg/chapter-layers.html) to the
classic functions Arco deploys, typically an observability extension:

```php
return App::make('shop')
    ->region('us-east-1')
    ->layers(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'])
    ->environment('staging', fn (Environment $e) => $e->layers([]))
    ->environment('production');
```

- **Which functions.** The console, every queue worker, every [HTTP function](#http-functions) and, in
  [event web mode](#event-web-mode), the web function `<app>-<env>-web`: the same list, in the same order, on each.
  The Web Function (the web in the default `function` mode) takes no layers, as AWS does not accept them there; the
  validator warns (`validation.layers_not_on_web_function`) and the web runs without them. Arco's own functions
  (the tenant domain mediator) never get them.
- **Inheritance.** A call replaces the list. An environment's list replaces the app's as a whole; `layers([])` in an
  environment clears the app's. Removing `layers()` takes the layers off the functions on the next deploy.
- **What a layer must be.** A layer *version* ARN, `arn:aws:lambda:<region>:<account>:layer:<name>:<version>`, in the
  app's region, one version per layer, at most 5 layers (Lambda's limit per function). Arco's functions run on
  `arm64`: a layer whose compatible architectures leave out `arm64` is refused, and one that lists none is deployed
  with a warning (`deploy.layer_no_architecture`), since Lambda does not check it.
- **Size.** Lambda allows 250 MB unzipped for a function's code and its layers together. AWS only reports a layer's
  zipped size, so the deploy refuses (`deploy.layers_too_large`) when the console package plus the layers' zipped
  sizes is already over 250 MB; below that, Lambda itself refuses a function that does not fit when its configuration
  is updated, before any traffic moves.
- **Checked before any change.** The deploy reads each layer version (`lambda:GetLayerVersion`) before it changes
  anything, and stops on a missing one (`deploy.layer_not_found`), one it may not read (`deploy.layer_denied`) or one
  built for other architectures (`deploy.layer_architecture`).
- **Rollback.** Each published version keeps the layers it was deployed with, so a rollback (a failed verification)
  puts back the previous version's layers too.
- **Another account's layer.** Public layers (Datadog, Sentry, ...) are readable by every account. For a private layer
  of another account, its owner grants your account (or organization) `lambda:GetLayerVersion` with
  `aws lambda add-layer-version-permission`. The deploy profile needs `lambda:GetLayerVersion` in any case
  ([Minimal IAM permissions](getting-started.md#minimal-iam-permissions)).

**Which layers work.** Arco runs its own PHP build, which is thread-safe (ZTS), on `arm64`. Bref's PHP extension
layers (`gd`, `imagick`, `redis`, ...) are built for Bref's non-thread-safe (NTS) PHP and do not load in Arco's PHP;
check which extensions the runtime build has, or bring your own with `binary()` ([Runtime options](#runtime-options)).
What works is what does not depend on the PHP build: Lambda extensions written in any language (the Datadog, Sentry,
New Relic or OpenTelemetry agents, AWS's Parameters and Secrets extension), and data or binaries built for `arm64`
(fonts, models, a static `ffmpeg`), which the layer puts under `/opt`. An extension that also instruments PHP needs a
PHP extension built for Arco's ZTS PHP, which such a layer does not provide.

## Responses

Lambda Web Functions forward HTTP to the web server inside the function (FrankenPHP for Laravel), and send its
response to the client as it is written. There is no invoke payload in between, so nothing needs configuring for:

- **Streamed output.** `response()->stream()`, `StreamedResponse`, `echo` + `flush()` and Octane all reach the client
  chunk by chunk, through CloudFront too, compressed or not.
- **Server-sent events.** `response()->eventStream()` (`text/event-stream`) works the same way.
- **Large responses.** There is no 6 MB limit: buffered (with `Content-Length`) and streamed bodies of 60 MB arrived
  whole.
- **Binary responses.** `download()`, `streamDownload()` and raw bytes arrive unchanged; there is no base64 step and
  no setting to list binary types.
- **Work after the response.** `defer()`, `app()->terminating()` and Octane's terminate callbacks run after the client
  has the response, in the same execution environment, and finish there.

Measured on 2026-11-14 with Arco 0.20.5 through CloudFront ([multi-api/arco-smoke](https://github.com/multi-api/arco-smoke),
`/stream/*`): one flushed line per second arrived one per second, first byte about 0.5 s; 20 server-sent events over
20 s arrived one per second, with and without gzip; a 10 MB body arrived in about 2 s and a 60 MB one in about 10 s
(about 6 MB/s), its SHA-256 intact; a `defer()` that slept 3 s left the response at 0.6 s and wrote its record 3 s
later.

**Limits:**

- **`timeout()` ends the response.** It covers the whole request, streaming included (30 s by default, up to 900).
  When it runs out, a streamed response just stops: the client sees the status already sent (200) and a normal end of
  the body, not a failure (a 45-second stream with `timeout(30)` delivered 30 lines and ended cleanly). A response
  that has not started gets a 504 with `lambda-web-error-type: Runtime.RequestTimeout` instead. Keep streams shorter
  than `timeout()`, raise it, or have the client reconnect (`EventSource` does, and sends `Last-Event-ID`).
- **PHP's `max_execution_time` follows `timeout()`.** PHP limits web requests on its own (30 s by default, on the
  wall clock under FrankenPHP); Arco sets it to `timeout()` so the two agree. `phpIni(['max_execution_time' => ...])`
  overrides it. A request that reaches it ends with "Maximum execution time exceeded" and its worker restarts. An
  [Arco Cloud extension](cloud-extensions.md#timeout-reserve) can ask for a few seconds less, so its shutdown work
  finishes before the function stops: with `timeout(30)` and a reserve of 2, PHP stops at 28 s.
- **Work after the response shares that limit.** Lambda's timeout no longer applies once the response has ended, but
  `max_execution_time` counts from the start of the request, deferred work included, and the work holds one of the
  function's request slots until it finishes. Use a queue for anything longer.
- **CloudFront waits at most 60 s between bytes.** With `domain()`, the origin read timeout is `timeout() + 2`
  seconds, at most 60: a stream that stays silent longer is cut. Send a comment line (`: ping`) or an event more
  often than that.
- **Browsers buffer `text/plain` they display.** A browser tab holds back the start of a `text/plain` (or untyped)
  body to sniff its type, so a stream opened directly in the tab shows up in batches although it arrives chunk by
  chunk. Send `X-Content-Type-Options: nosniff` with it. `fetch()` readers, `EventSource`, curl and other clients are
  not affected.

## Custom domains

Lambda Web Function endpoints only answer on their own `*.on.aws` domain. With `domain()`, `arco
deploy` puts the endpoint behind a CloudFront distribution with your hostnames:

```php
App::make('shop')
    ->region('us-east-1')
    ->environment('production', fn (Environment $env) => $env
        ->domain(['shop.example.com', 'api.example.com'])
        ->dns('dns-account'));           // optional, see below
```

You rarely need to write these lines yourself: `arco init` asks for the domains and where their DNS is,
and `arco domain:add` / `arco domain:remove` change them later (see
[Getting started](getting-started.md#custom-domains-in-init)).

After the function is deployed and verified, `deploy`:

1. **Certificate** (ACM, always `us-east-1`, deploy account). With `certificate(arn)` that
   certificate must be issued and cover every domain. Otherwise Arco reuses an issued certificate
   whose names cover all domains (an exact name, or a `*.parent` wildcard covering one label),
   preferring one it requested for this environment, then the one with fewest names. If there is
   none it requests one (DNS validation, tagged `arco:managed=true`) and validates it.
   Only certificates CloudFront accepts are used: Amazon-issued or imported (not private CA), with
   an RSA 2048 or ECDSA P-256 key; `certificate(arn)` with any other one stops the deploy.
2. **CloudFront** through the CloudFormation stack `arco-<app>-<env>` (in the app region): a
   distribution with your domains, HTTPS only, no caching except the preset's asset paths
   (`/build/*` for Laravel), and a viewer-request function that passes the original host to the
   app as `X-Forwarded-Host` and sends a `+` in the query string as `%20` (see
   [`+` in query strings](#-in-query-strings)). The first creation takes several minutes; later deploys only
   update the stack when something changed.
3. **DNS**: `A` and `AAAA` alias records to the distribution in Route 53, or a `CNAME` to it in Cloudflare.

The summary lists `https://<domain>` for every domain next to the endpoint URL.

In [event web mode](#event-web-mode) the same distribution has the HTTP API as its origin, protected by an origin
header instead of an origin access control (see [Protecting the origin](#protecting-the-origin)), and serves
`public/` from an S3 bucket ([Static files in event mode](#static-files-in-event-mode)); the preset's cached paths are
replaced by one behavior per top-level entry of `public/`.

### Tenant domain routing

`tenantDomains(target: 'routing.example.com')` declares the hostname your customers point their own domains at,
inherited from the app unless an environment replaces it. `domain()` stays what it is, the application's own
domains; the target is not a site served by itself. Customer domains are never written in `arco.php`: the app adds
and removes them at runtime (see [Managing tenant domains from the app](#managing-tenant-domains-from-the-app)), each
with a `CNAME` to the target, and the target points at the routing endpoint of a CloudFront connection group. Use a
lowercase hostname without a wildcard and choose a name absent from `domain()`; if it is listed there, remove it
before using it as a target.

**Experimental.** The feature was run on real AWS on 2026-11-17 and 2026-11-18 with a Route 53 target, a Laravel
app and customer subdomains: first with an administrator deploy profile, then through Arco Cloud with a limited deploy
role and a permissions boundary on both roles. It stays experimental until the rest is verified; try it on a staging
environment first.

Verified on real AWS:

- `arco deploy` and a redeploy with `tenantDomains()` (Route 53 target): the redeploy over existing tenants goes
  through the change set without replacing anything, and a tenant stack left in `ROLLBACK_COMPLETE` by a failed first
  creation is deleted and recreated by the next deploy.
- `add` creates the tenant and requests CloudFront's managed certificate (HTTP validation through the `CNAME`); it was
  issued within minutes for a customer subdomain pointing at the target, and a chain customer domain, target, routing
  endpoint is accepted.
- Activation: CloudFront does not activate the domain by itself. `status` (or a repeated `add`) applies the issued
  certificate and answers `pending` with the reason `activating`; about 5 minutes later `status` answered `active` and
  the domain served HTTPS. While the domain is inactive `status` answers `pending`, never `not_found`.
- Requests through a customer domain reach the app (see [What the app receives](#what-the-app-receives-through-a-customer-domain)).
- `list` returned every domain with `cursor: null` at the end; `remove` of an active domain succeeded on the first
  call.
- `arco info` shows the tenant distribution, the target and the number of customer domains.
- `arco remove` without `--force`, after the typed confirmation, disabled the mediator, waited 90 s, counted the
  customer domain, stopped and deleted nothing; `arco tenants:restore` enabled the mediator again.
- `arco remove --force`: the customer domain was disabled and deleted in 16 s, then the target record, the tenant
  stack (about 3 minutes), the mediator and its role, and the rest of the environment, with no leftover.
- A limited (non-administrator) deploy role and a permissions boundary on both the app's role and the mediator's
  role: a first deploy, `add`, requests through the customer domain, `remove`, `arco remove` without and with
  `--force`, and `arco tenants:restore` all ran without a denied call.

Not verified yet:

- A Cloudflare target and a manual-DNS target; a domain already used by another distribution or environment;
  account quotas (`quota`); `list` paging with a cursor; more than a few customer domains; the 15-minute delete
  limit of `arco remove --force`.
- `status` and `list` called on their own under a permissions boundary (the calls they make ran there through `add`,
  `remove` and `arco remove`), and apps in a VPC.
- Which ACM actions the mediator's role needs besides `acm:RequestCertificate` (see below).

**Limits of this version.**

- **Laravel apps only.** `tenantDomains()` exists only in `arco.php`, not in `arco.json`, so Go and other process
  apps cannot use it yet. The only supported client of the mediator is the `multiapi/arco-laravel` API below; the
  mediator's request and response format is internal and may change, so do not call the function directly.
- **One target per environment.** A second routing hostname, or a customer domain served by two targets, is not
  supported.
- **Customer subdomains only.** A customer's root (apex) domain such as `customer.com` is refused
  (`apex_not_supported`): the customer would have to point it at the target with a `CNAME`, and DNS does not allow a
  `CNAME` at a zone apex. Customers use a subdomain such as `shop.customer.com`.
- **Cloudflare must be DNS only** (proxy off) for the target and for every customer domain.
- **No Anycast static IPs.** Neither implemented nor provisioned: customers cannot point an `A` record at fixed
  addresses. They are left for v2. AWS's published list price for them was USD 0.005 per IP per hour at the time of
  writing ([CloudFront pay-as-you-go pricing](https://aws.amazon.com/cloudfront/pricing/pay-as-you-go/)); check the
  page, it is AWS's to change.
- **Quotas and prices are AWS's.** Per-account quotas on distribution tenants and a charge per tenant apply: see
  [CloudFront pricing](https://aws.amazon.com/cloudfront/pricing/) and
  [CloudFront quotas](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/cloudfront-limits.html).

`tenantDomains()` needs `domain()` in the same environment (`validation.tenant_domain_requires_domain`). The endpoint
is only locked to CloudFront through a `domain()` whose path Arco can check; tenant domains alone would be served by
an endpoint anyone can call with a forged host.

After the `domain()` steps, `deploy`:

1. Checks the target, before anything is created (see the table below).
2. Creates or updates the stack `arco-<app>-<env>-tenants`: a multi-tenant distribution (same origin access
   control, `/build/*` caching, managed origin request policy and viewer-request function as `domain()`, so the app
   reads the customer's host from `X-Forwarded-Host`; cached assets are keyed by customer host) with CloudFront's
   default certificate (`sni-only`, TLS 1.2) until each tenant gets its own, and a connection group. Distribution
   tenants are never part of the stack.
3. Adds a second statement (`ArcoCloudFrontTenant`) to the endpoint's policy so the tenant distribution may invoke
   it, keeping the `domain()` statement and any statement of yours.
4. Points the target at the connection group's routing endpoint with a `CNAME`.

In event web mode (`web('event')`, with an HTTP API or a REST API) step 2's distribution has the same origins as
`domain()`'s in that mode, and step 3 changes: see [Tenant domains in event web mode](#tenant-domains-in-event-web-mode).

| `dns()` | The target's `CNAME` |
|---|---|
| default, `dns('profile')` | Created in Route 53 (standard query charges apply; an alias is not possible for this name) |
| `dns('cloudflare')` | Created **DNS only** (proxy off) with the comment `managed by arco: <app>/<env>` |
| `dns(false)` | Printed (`<target> CNAME <endpoint>`); you create it, and the deploy only succeeds once public DNS serves exactly that record |

In every mode the target must be a subdomain of its DNS zone, not its apex (`domains.tenant_target_apex`), in a zone
Arco can find (`domains.tenant_target_zone_missing`), and free: any record already at the name that is not exactly
this environment's `CNAME` stops the deploy with `domains.tenant_target_occupied`, also with `--force-dns`. A record
is only taken as this environment's when it points at the routing endpoint of the environment's own stack. Arco never
overwrites or deletes a record at the target; an existing Cloudflare record with the proxy on stops with
`domains.tenant_target_proxied` instead of being changed. With `dns(false)` Arco reads public DNS (DNS over HTTPS at
`cloudflare-dns.com`): if it cannot tell whether the target is free, the deploy stops with
`domains.tenant_target_unverified`; while your record is missing or different it stops with
`domains.tenant_manual_cname_missing`, naming the record. Create it and deploy again: the stack and the policy
statement are kept and the deploy resumes at the check.

A deploy never replaces what tenant domains depend on. It is refused, before any change:

- when the target differs from the one the environment was deployed with while customer domains (distribution
  tenants) hang off the environment's distribution or connection group (`domains.tenant_target_changed`, whose
  `tenants` param is how many), or when Arco cannot count them completely
  (`domains.tenant_target_changed_listing_incomplete`: allow `cloudfront:ListDistributionTenants` and retry). Customer
  domains are `CNAME`s to the target, so moving a live target is outside this version;
- when the stack is not this environment's (`domains.stack_not_ours`), is being created or deleted, or lacks its
  outputs (`domains.tenant_stack_unusable`);
- when the update would replace or remove the distribution or the connection group (`domains.stack_replacement`), or
  its changes cannot be read completely (`domains.stack_changes_unreadable`). The stack is updated through a
  CloudFormation change set that is deleted without running in both cases;
- when `domain()` and `tenantDomains()` were both removed from `arco.php` while the tenant stack exists
  (`deploy.tenant_domains_left`): releasing the endpoint would leave tenant domains served by a public endpoint.

With no customer domain yet, a new target is accepted. The deploy checks the new name like a first deploy (it must
be free, or already exactly Arco's `CNAME` to the environment's routing endpoint), updates the stack's `Target`
output (and the comment of its CloudFront function, since CloudFormation applies no change made to outputs alone),
publishes the new record, and points the mediator at the new target. Then it counts the customer domains again and
deletes the old target's record only when it is exactly Arco's `CNAME` to the endpoint, as `arco remove` does: a
record that is anything else is left alone (`domains.tenant_target_old_kept`); with `dns(false)` the deploy names the
record for you to delete (`domains.tenant_target_old_manual`); if customer domains were added meanwhile, or cannot be
counted, the old record stays for them (`domains.tenant_target_old_in_use`, `domains.tenant_target_old_unverified`).
If the stack still reports the old target after its update, the deploy stops before any DNS change
(`domains.tenant_target_not_moved`); deploy again.

Removing only `tenantDomains()` leaves the stack, the policy statement, the target record and the mediator in place.

With Cloudflare, the proxy breaks HTTP validation of CloudFront-managed certificates, which is why both the target
and customer domains must be **DNS only** (see the limits above).

**Español:** El target puede usar Route 53, Cloudflare o DNS manual, y debe ser un subdominio de su zona, no el
apex. En Cloudflare, tanto el target como los dominios de clientes deben usar **solo DNS** (proxy desactivado):
el proxy impide la validación HTTP de los certificados administrados por CloudFront. Anycast queda para v2 (no se implementa ni se crea).
En esta versión `tenantDomains()` solo existe en `arco.php` (no en `arco.json`) y solo se admiten apps Laravel: el único
cliente soportado es la API de `multiapi/arco-laravel`; el formato de la función mediadora es interno. Hay un
target por entorno, los dominios de clientes deben ser subdominios (un `CNAME` no puede estar en el apex) y las cuotas
y precios por tenant son los de AWS.

#### Managing tenant domains from the app

**The mediator.** After the tenant infrastructure is routing, the deploy creates the Lambda function
`<app>-<env>-tenants` (Node.js, 256 MB, 30 s timeout, code sent inline, no version or alias) with its own role
`arco-<app>-<env>-tenants` (shortened with a hash when longer than 64 characters; it carries `permissionsBoundary()`
if set). The app never calls CloudFront: it invokes the mediator, which holds the feature's whole CloudFront surface
and uses it only on distribution tenants tagged `arco:app` and `arco:environment` for this environment. That is why
the app's role gets one statement, `ArcoTenantDomains`: `lambda:InvokeFunction` on exactly that function, and the
app gets `ARCO_TENANT_DOMAINS_FUNCTION` (the function name). The mediator uses the AWS SDK bundled in the Lambda
Node.js runtime; its code does not ship its own copy.

**With a permissions boundary.** `permissionsBoundary()` (or `--permissions-boundary`) is applied to both roles, and a
boundary only limits: it grants nothing. The effective permissions of each role are the intersection of its policy and
the boundary, so the boundary may allow more than the lists below, never less. One `permissionsBoundary()` applies to
both roles: a boundary written for the app's role alone (the usual case) lacks the mediator's statements. Checklist:

- **The app's role** `arco-<app>-<env>`: `lambda:InvokeFunction` on
  `arn:aws:lambda:<region>:<account>:function:<app>-<env>-tenants` (the statement `ArcoTenantDomains` Arco adds to the
  role). Without it the app's calls are denied and the Laravel API throws `TenantDomainsUnavailable`. *Verified on real
  AWS:* the app could not call the mediator until the boundary allowed it, then it could.
- **The mediator's role** `arco-<app>-<env>-tenants`: every statement of its inline policy, by `Sid` (the next list).
  *Not verified:* the run's mediator role had no boundary, so a boundary on it has never been exercised. Without one of
  these statements in the boundary the matching mediator call is denied and the add, status, list or remove that needs
  it fails with `failed`.

The mediator role's inline policy is exactly (`TenantMediator::policy()`; `<tenants>` is
`arn:aws:cloudfront::<account>:distribution-tenant/*`):

| `Sid` | Actions | Resource and condition |
|---|---|---|
| `ArcoTenantLogs` | `logs:CreateLogGroup`, `logs:CreateLogStream`, `logs:PutLogEvents` | `arn:aws:logs:<region>:<account>:log-group:/aws/lambda/<app>-<env>-tenants:*` |
| `ArcoTenantCreate` | `cloudfront:CreateDistributionTenant` | `*`, only with the request tags `arco:app` and `arco:environment` of the environment |
| `ArcoTenantTagOnCreate` | `cloudfront:TagResource` | `<tenants>`, same request tags |
| `ArcoTenantWrite` | `cloudfront:UpdateDistributionTenant`, `cloudfront:DeleteDistributionTenant` | `<tenants>`, only on tenants carrying the environment's tags |
| `ArcoTenantRead` | `cloudfront:GetDistributionTenant`, `cloudfront:GetDistributionTenantByDomain`, `cloudfront:GetManagedCertificateDetails`, `cloudfront:ListTagsForResource` | `<tenants>` |
| `ArcoTenantCertificates` | `acm:RequestCertificate`, `acm:DescribeCertificate`, `acm:AddTagsToCertificate` | `arn:aws:acm:us-east-1:<account>:certificate/*` |
| `ArcoTenantList` | `cloudfront:ListDistributionTenants` | `*` |

`ListTagsForResource` is there because CloudFront's tenant reads return no tags: ownership is read from the tenant's own
ARN. `ArcoTenantCertificates` exists because CloudFront requests each customer domain's managed certificate with the
mediator's permissions (`CreateDistributionTenant` is denied without them). Only `acm:RequestCertificate` was proven
necessary on real AWS; AWS does not document which ACM actions CloudFront uses for a tenant's managed certificate, so
`acm:DescribeCertificate` and `acm:AddTagsToCertificate` are an estimate. If a future AWS change needs another ACM
action, the failure names it and the policy is a one-line addition.

Before changing anything the deploy refuses, and `--force` overrides none of it (a mediator of another environment
would hand this environment's customer domains to that environment's CloudFront permissions):

| Error | Meaning and what to do |
|---|---|
| `deploy.tenant_mediator_runtime_missing` | The mediator code is missing from the Arco installation: reinstall Arco |
| `deploy.tenant_mediator_suffix_list_missing` | The public suffix list is missing from the installation: reinstall Arco |
| `deploy.tenant_mediator_not_owned` | The function or role exists with another app's or environment's tags: rename this app or environment |
| `deploy.tenant_mediator_untagged` | The function or role exists without Arco's tags: rename, or delete it if unused |
| `deploy.tenant_mediator_tags_unreadable` | The tags could not be read: allow the action the error names, deploy again |
| `deploy.tenant_mediator_draining` | The function's reserved concurrency is 0 (see below) |
| `deploy.tenant_mediator_failed`, `deploy.tenant_mediator_missing` | Lambda refused the create or update, or the function vanished mid-deploy |

The deploy step is `deploy.step_tenant_mediator`. Arco never sets or removes the function's reserved concurrency
by itself on a deploy. `arco remove` sets it to 0 to drain the function and never restores it (see
[Removing an environment with tenant domains](#removing-an-environment-with-tenant-domains)), and a deploy that finds
0 stops with `deploy.tenant_mediator_draining` instead of undoing that. If the function was drained and you want to
keep the environment, restore it with `arco tenants:restore --env=<env>` (see
[Restoring the mediator](#restoring-the-mediator)) and deploy again.

**The public suffix list.** The mediator ships `runtime/lib/tenants/public_suffix_list.dat` (from publicsuffix.org,
MPL 2.0), refreshed with Arco releases: a suffix added after the release you run is not known to it. Without the
file the deploy stops with `deploy.tenant_mediator_suffix_list_missing`.

**The Laravel API.** `multiapi/arco-laravel` binds `Multiapi\Arco\Laravel\Contracts\TenantDomains` (also the facade
`Multiapi\Arco\Laravel\Facades\TenantDomains`). It only works on Arco (`ARCO=1`) with `tenantDomains()` deployed;
anywhere else it throws `TenantDomainsUnavailable`.

```php
use Multiapi\Arco\Laravel\Facades\TenantDomains;

$status = TenantDomains::add('shop.customer.com');   // TenantDomainStatus: domain, state, reason
$status = TenantDomains::status('shop.customer.com');
$page = TenantDomains::list(cursor: null, limit: 50); // TenantDomainPage: domains, cursor
TenantDomains::remove('shop.customer.com');
```

- `add` answers `pending` for a new domain; adding it again (a retry) answers its current state and, like `status`,
  applies an issued certificate. `status` throws `TenantDomainNotFound` for a domain the environment does not have.
- States are `pending`, `active` and `failed`; `isPending()`, `isActive()` and `isFailed()` read them. `reason` is
  `null` unless one of these applies:

  | State | `reason` | Meaning |
  |---|---|---|
  | `pending` | `null` | The tenant exists, its domain is not active and nothing else is known: the certificate is being validated (typically minutes), or `list` found an issued certificate it does not apply |
  | `pending` | `activating` | The certificate is issued and applied to the tenant; CloudFront is activating the domain (about 5 minutes were seen) |
  | `pending` | `activation failed: <ErrorName>` | The certificate is issued but CloudFront refused to apply it (`<ErrorName>` is CloudFront's error name); the next `status` tries again |
  | `pending` | `removing` | The tenant is disabled and being removed |
  | `active` | `null` | The domain is active and its tenant carries the certificate: it serves HTTPS |
  | `failed` | `certificate failed`, `certificate validation-timed-out`, `certificate revoked`, `certificate expired` or `certificate inactive` | CloudFront's certificate status for the domain; look at the domain's DNS first |

- A new domain is not served the moment its certificate is issued: CloudFront keeps it inactive (and
  `GetDistributionTenantByDomain` does not find it) until the certificate is applied to its tenant. **Only `status` and a
  repeated `add` apply it; `list` never changes anything. So an app must poll `status` (every 30 seconds or so) until it
  answers `active`.** While the domain is inactive `status` answers `pending`, not `TenantDomainNotFound`. Times seen:
  the certificate issued within minutes; `active` about 5 minutes after the first `status` that applied it.
  CloudFront can also list the domain as active (DNS pointed to it) before any certificate is on the tenant, when
  HTTPS still fails the handshake: Arco answers `active` only once the tenant carries a certificate, and until then
  `status` applies the issued one as above.
- `list` takes a `limit` from 1 to 100 (default 50) and returns the page's `cursor`: pass it back to continue, and
  only a `null` cursor is the end (a page can be empty and still carry one). It is not a snapshot: under concurrent
  changes a domain can be missed or seen twice.
- `remove` is idempotent: an unknown domain succeeds. The domain stops being served at once (the tenant is
  disabled first); if CloudFront does not allow deleting it yet, `remove` throws `TenantDomainRemovalPending`: call
  it again later.

All exceptions extend `TenantDomainException`, whose `errorCode` string is listed below (the mediator's internal code,
kept for logs and support; handle the exception classes, not the strings):

| Exception | `errorCode` | When |
|---|---|---|
| `InvalidTenantDomain` | `invalid_domain`, `apex_not_supported`, `reserved_domain`, `invalid_request` | Not a plain hostname, a root domain or public suffix, the target or a `domain()` of the environment, a bad cursor or limit |
| `TenantDomainDnsIncorrect` | `dns_incorrect` | The domain does not lead to the target; `$expected` holds it |
| `TenantDomainTaken` | `domain_taken` | CloudFront has the domain on a tenant that is not this environment's |
| `TenantDomainQuotaExceeded` | `quota` | CloudFront refused the creation for a limit |
| `TenantDomainNotFound` | `not_found` | The environment has no such domain |
| `TenantDomainRemovalPending` | `removal_pending` | Disabled, but not deletable yet |
| `TenantDomainsUnavailable` | `unavailable` | Not on Arco, `tenantDomains()` not deployed, mediator not usable, or the app's role may not invoke it |
| `TenantDomainException` | `failed`, `conflict`, `ownership_unverified` | Anything else. `conflict`: the tenant changed during the call, so retry. `ownership_unverified`: the mediator could not prove the tenant is this environment's (its tags, domain or state could not be read), so it changed nothing; check the mediator's logs and its `cloudfront:ListTagsForResource` permission. `failed`: any other CloudFront or mediator error, with the AWS error name in the message |

In tests, `TenantDomains::fake()` swaps in an in-memory service (it works without `ARCO=1` and never touches AWS) and
returns it: `assertAdded($domain)`, `assertRemoved($domain)` and `assertNothingAdded()`, plus `activate($domain)` and
`fail($domain, $reason)` to move a domain's state.

##### Tenant domains in event web mode

With `web('event')` the tenant stack is the same `arco-<app>-<env>-tenants` stack, with its own multi-tenant
distribution and connection group: distribution tenants cannot be attached to the standard distribution `domain()`
creates. What changes is what the tenant distribution sends requests to:

- The default behavior goes to the environment's API (the HTTP API, or the REST API with its stage as the origin
  path), with the same `x-arco-origin` secret header as the `domain()` distribution. There is no origin access control
  and no `ArcoCloudFrontTenant` statement: the function answers only requests that carry the secret (see
  [Protecting the origin](#protecting-the-origin)).
- One cached behavior per top-level entry of `public/` goes to the assets bucket, as on `domain()`. These are the same
  for every customer, so they use CloudFront's managed `CachingOptimized` policy rather than one keyed by the
  customer's host, and the stack has no `AssetCachePolicy`. The bucket policy lets both distributions read the files.
  Storages served through the domain (`cdn`) stay on the `domain()` distribution only.
- The viewer-request function is the same, so the app reads the customer's host from `X-Forwarded-Host`.
- The mediator `<app>-<env>-tenants`, `ARCO_TENANT_DOMAINS_FUNCTION` and the app's permission to invoke it are the
  same as in function mode. So are the target, its DNS, the rule that it only moves while no customer domain exists,
  `arco info`, `arco tenants:restore` and `arco remove`.

`domain()` is still required. Not verified on real AWS yet: everything in this section, including switching an
environment with customer domains between `web('function')` and `web('event')`. Try it on a staging environment first.

##### What the app receives through a customer domain

A request to a customer domain goes through the tenant distribution, which signs it to the app's endpoint exactly as
`domain()` does. Observed on real AWS for a request to `https://shop.example.com/path?q=a+b&x=%2B`:

- `Host` is the Lambda endpoint's own host, not the customer's. The customer domain is in `X-Forwarded-Host` (set by
  the viewer-request function, as with `domain()`), which `multiapi/arco-laravel` trusts, so `$request->getHost()`
  answers the customer domain.
- The query string arrives as `q=a%20b&x=%2B`: a literal `+` is sent as `%20` and an encoded `+` (`%2B`) is kept, as
  [`+` in query strings](#-in-query-strings) describes for `domain()`.
- `X-Forwarded-For` holds the visitor's address followed by a CloudFront address, and a `CloudFront-Viewer-Address`
  header carries the visitor's `ip:port`.
- The viewer's `Authorization` header reaches the app exactly as the visitor sent it, on a customer domain as on
  `domain()`: the distribution signs its origin requests without replacing it, so `Authorization: Bearer <token>`
  authentication works unchanged.
- **The visitor's address:** read `$request->ip()`. It returns the visitor's address, the same on a customer domain as
  on `domain()`. Never read `REMOTE_ADDR`: on Lambda it is always `169.254.100.1`, a link-local address. Code that
  runs before Laravel's trusted proxies (a global middleware prepended ahead of them) still sees that link-local
  address.

Not verified: per-host caching of `/build/*` between two customer domains, and that the endpoint's own URL answers 403
to a direct call with a customer host (the endpoint protection of [Protecting the endpoint](#protecting-the-endpoint)
applies to the same endpoint).

**Rules for customer domains.** A domain must be a lowercase, multi-label hostname (no wildcard, underscore, IP
address or unicode: send punycode), a **subdomain** of a registrable domain according to the public suffix list
(both its ICANN and private sections, so `shop.github.io` is refused and a root domain like `customer.com` is
refused with `apex_not_supported`), and neither the tenant target nor a `domain()` of the environment. Its DNS must
already point at the target when you call `add`: a `CNAME` to the target, a `CNAME` chain (up to 8 hops) that reaches
the target or the routing endpoint, or, for a name that has no `CNAME`, addresses all contained in the routing
endpoint's. Otherwise `add` throws `TenantDomainDnsIncorrect`; a resolver error counts as incorrect. With Cloudflare
the customer's record must be **DNS only**.

**With `role()`.** Arco does not change a role you provide, so add this statement to it; without it the app gets
`TenantDomainsUnavailable`, whose message names `lambda:InvokeFunction` and the function:

```json
{
  "Effect": "Allow",
  "Action": "lambda:InvokeFunction",
  "Resource": "arn:aws:lambda:<region>:<account>:function:<app>-<env>-tenants"
}
```

The mediator's own role is always created by Arco, as the network operator role is.

**With `vpc()`.** The app calls the Lambda API, so it needs HTTPS egress to it: a NAT or a
`com.amazonaws.<region>.lambda` interface endpoint. Arco creates neither. The mediator itself is not in the VPC.

**Costs and quotas.** AWS charges per distribution tenant and has per-account quotas (see
[CloudFront pricing](https://aws.amazon.com/cloudfront/pricing/) and
[CloudFront quotas](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/cloudfront-limits.html));
reaching one makes `add` throw `TenantDomainQuotaExceeded`. The target's `CNAME` in Route 53 adds query charges. Anycast static IPs are not part of this version (see the limits above).

**Removing `tenantDomains()`** from `arco.php` deletes nothing: the stack, the mediator, its role and the DNS record
stay and tenants keep being served. The app loses `ARCO_TENANT_DOMAINS_FUNCTION` and its permission, so it can no
longer manage them. Only `arco remove` deletes them.

**Español:** Con `role()` Arco no modifica el rol: agrega `lambda:InvokeFunction` sobre
`arn:aws:lambda:<región>:<cuenta>:function:<app>-<env>-tenants`, o la app recibirá `TenantDomainsUnavailable`.
Con `vpc()` la app necesita salida HTTPS a la API de Lambda (NAT o endpoint `com.amazonaws.<región>.lambda`), que
Arco no crea. AWS cobra por cada tenant de distribución y tiene cuotas por cuenta (`TenantDomainQuotaExceeded`).
En Cloudflare, tanto el target como los dominios de clientes deben usar solo DNS. Errores principales:
`TenantDomainDnsIncorrect` (el DNS no apunta al target), `InvalidTenantDomain` (no es un subdominio válido o es
reservado), `TenantDomainTaken` y `TenantDomainRemovalPending` (volver a llamar más tarde). La función es
experimental: se probó en AWS real con un perfil de administrador y con un rol de deploy limitado bajo un
permissions boundary (ver la lista de lo verificado arriba). `arco remove` solo borra los dominios de clientes con `--force`
explícito (`--yes` no basta).

#### Removing an environment with tenant domains

Customer domains are distribution tenants created at runtime, so `arco remove` cannot delete the tenant distribution
until none is left, and it deletes a tenant only when you pass `--force` on the command line. `--yes` and the typed
confirmation never count: they confirm the removal, not the loss of your customers' sites. In order:

1. **Ownership, read-only.** The stack `arco-<app>-<env>-tenants`, the function `<app>-<env>-tenants` and its role
   must carry this environment's `arco:app` and `arco:environment` tags. Anything else, or anything unreadable,
   stops the remove with nothing changed. An environment without these resources goes straight on.
2. **The mediator is disabled.** Reserved concurrency 0, read back to confirm, so the app can add no more domains.
   Then Arco waits for the function's timeout plus 60 seconds (90 s with the deployed 30 s timeout) so invocations
   already running end.
3. **Full count.** The tenants of the distribution are listed in full. Operations in progress (a tenant being
   created, deployed or deleted) are waited for, up to 10 minutes, listing every 15 seconds. A tenant that is not
   this environment's (other tags, or another connection group) stops the remove: Arco never deletes the
   distribution under someone else's tenant.
4. **Customer domains.** With none, the remove goes on. With some and no `--force`, it stops with
   `remove.tenants_need_force` (the count is in the message): **nothing is deleted and the environment stays**.
   With `--force`, each tenant is read again (ownership checked before every change), disabled, and deleted as soon
   as CloudFront accepts it, up to 15 minutes per tenant. A final listing must be empty; tenants just deleted may
   still show for up to 5 minutes, anything else (a new or foreign tenant) stops the remove with
   `remove.tenant_recount`.
5. **The tenant infrastructure.** The target's DNS record (only when it is exactly the `CNAME` to the stack's routing
   endpoint; with `dns(false)` or a different record Arco leaves it and says so), the `ArcoCloudFrontTenant` policy
   statement on the endpoint, the stack (distribution and connection group), the function and its role.

The rest of the environment is removed as usual afterwards. A step that is already gone is skipped.

*Observed on real AWS (without `--force`):* after the typed confirmation, `arco remove` set the mediator's reserved
concurrency to 0, waited 90 s, counted the customer domain (1), stopped with `remove.tenants_need_force` and deleted
nothing; the app and the customer domain kept serving. `arco tenants:restore --env=<env>` then enabled the mediator
again and the app's `list` answered. `arco remove --force` has not been run on real AWS yet.

A tenant stack left in `ROLLBACK_COMPLETE` by a failed first creation needs no manual deletion: the next `arco deploy`
deletes and recreates it.

**The mediator stays disabled after any stop.** From step 2 on, reserved concurrency 0 is never restored by Arco, so
a refused, failed or cancelled remove leaves the app unable to add or remove customer domains. If you cancel the
removal and keep the environment, restore it with `arco tenants:restore --env=<env>` (see below). Every stop prints
this command. To go on instead, run `arco remove` again (with `--force` if customer domains
remain): it starts at the ownership checks and resumes where the last run stopped. Until then a deploy of the
environment stops with `deploy.tenant_mediator_draining`.

| Error | Cause and what to do |
|---|---|
| `remove.tenants_need_force` | Customer domains exist (`{count}`). Nothing was deleted. Deleting them takes those sites offline for good: run `arco remove --force` only when that is intended, or restore the mediator and keep the environment |
| `remove.tenant_foreign` | A tenant on the distribution is not this environment's. Remove or move it yourself, then run `arco remove` again |
| `remove.tenant_busy` | Tenants still had an operation in progress after 10 minutes. Run `arco remove` again later |
| `remove.tenant_delete_timeout` | A tenant did not become deletable within 15 minutes of being disabled. Run `arco remove --force` again |
| `remove.tenant_recount` | Tenants remained after the deletes (one was added meanwhile, or is not this environment's). Check CloudFront, then run `arco remove` again |
| `remove.tenant_unverified` | A tenant's ownership could not be checked. Allow `cloudfront:GetDistributionTenant`, `UpdateDistributionTenant` and `DeleteDistributionTenant`, run again |
| `remove.tenant_listing_incomplete` | The tenants could not be listed completely, so they cannot be counted. Allow `cloudfront:ListDistributionTenants`, run again |
| `remove.tenant_stack_unreadable` | The tenant stack could not be read and the function or role exists. Allow `cloudformation:DescribeStacks`, run again |
| `remove.tenant_untagged` | The function or role has no Arco tags. Delete it yourself if unused, then run again |
| `remove.not_owned`, `remove.tags_unreadable`, `domains.stack_not_ours`, `domains.tenant_stack_unusable` | The function, role or stack is another environment's, its tags cannot be read, or the stack lacks its outputs: see [Ownership and guards](agents.md#ownership-and-guards-nothing-was-changed) |
| `remove.tenant_drain_failed` | The mediator could not be disabled. Allow `lambda:PutFunctionConcurrency`, `GetFunctionConcurrency` and `GetFunctionConfiguration`, run again |
| `remove.tenant_drain_unconfirmed` | Reserved concurrency did not read back as 0. Run `arco remove` again |
| `remove.tenant_failed` | Any other AWS failure while removing tenant resources (`{error}` names the call). Fix the cause, run again |

`remove.tenant_stopped` is the note printed with every stop after step 2. In `--json`, the steps are
`remove.step_tenant_drain`, `remove.step_tenant_wait`, `remove.step_tenant_settle`, `remove.step_tenant_count`,
`remove.step_tenant_delete` (once per tenant), `remove.step_tenant_dns`, `remove.step_tenant_access`,
`remove.step_tenant_stack`, `remove.step_tenant_function` and `remove.step_tenant_role`; the notes
`remove.tenants_note`, `remove.tenant_dns_kept` and `remove.tenant_dns_manual` can appear too.

`remove --force` on an environment without `tenantDomains()` is still only the deprecated spelling of `--yes`, with a
warning. With `tenantDomains()` it prints no warning and, without customer domains, changes nothing. When
`tenantDomains()` is set and `--force` is absent, `remove` prints `remove.tenants_note` before it asks, because the
count is only made after the mediator is disabled.

**`--force` is the authorization, and nothing else is.** `--yes` and the typed confirmation never delete customer
domains. A non-interactive caller (`--json`, a CI job, an agent) authorizes the deletion only by passing `--force`
itself: Arco treats the flag on the command line as the explicit decision of whoever runs it and asks nothing more,
so a tool must pass it only when its user said so. The failure without it carries `error.params` `{count, function,
environment}` (`count`: the customer domains; `function`: the mediator; `environment`: for `arco tenants:restore`).

##### Restoring the mediator

```bash
arco tenants:restore --env=<env> [--profile=<profile>] [--json]
```

Re-enables the mediator after a stopped `arco remove`. Read-only checks come first: a function
`<app>-<env>-tenants` that exists must carry this app's and environment's `arco:app` and `arco:environment` tags and be
described as Arco's tenant domains function, or the command stops with nothing changed (`tenants.restore_not_mediator`, `deploy.tenant_mediator_not_owned`, `deploy.tenant_mediator_untagged`,
`deploy.tenant_mediator_tags_unreadable`); there is no `--force`. Then it reads the function's reserved concurrency:

| Reserved concurrency | What the command does | `outcome` |
|---|---|---|
| no function at all | Nothing: there is no mediator to restore (never deployed, or a remove finished); `tenants.nothing_to_restore` | `nothing_to_restore` |
| none | Nothing: the mediator is already enabled | `already_enabled` |
| `0` | Deletes it (`lambda:DeleteFunctionConcurrency`) and reads it back; a value still there is `tenants.restore_unconfirmed` | `restored` |
| any other number | Nothing: someone set that limit on purpose; it is reported | `limit_kept` |

All four succeed (exit code 0); an error exits 1. It does not need `tenantDomains()` in `arco.php`, only the
environment (and the layer, with `--config-layer`, as `deploy` takes it). It does not undo the rest of a removal:
a removal that went on past the mediator (the stack or the function already deleted) leaves nothing to restore
(`nothing_to_restore`, exit 0, no write). With `--json` the command never asks, writes one document on stdout and nothing else:

```json
{"schema": 1, "outcome": "restored", "app": "shop", "environment": "production", "function": "shop-production-tenants", "reservedConcurrency": null}
```

`reservedConcurrency` is the limit that was kept (`limit_kept`), else `null`. An error is `{"schema": 1, "outcome":
"refused" | "failed", "app", "environment", "function", "error": {"key", "message", "params"}}`: `refused` when a
check stopped it before AWS changed anything (config, credentials, ownership, a missing function, a refused read),
`failed` for an AWS error or an unconfirmed delete; `app`, `environment` and `function` are `null` when the
configuration did not load, and `params` is left out when the key has none.

An environment that never had tenant domains pays three extra read-only calls: CloudFormation `DescribeStacks` of
`arco-<app>-<env>-tenants`, Lambda `GetFunctionConfiguration` of `<app>-<env>-tenants` (and `ListTags` when it
exists) and IAM `GetRole` of the mediator's role. A denied read of them counts as "no tenant resources" when
`arco.php` has no `tenantDomains()` and there is no tenant stack, so a plain remove needs no new permission. Permissions: [Permissions for custom
domains](getting-started.md#permissions-for-custom-domains).

#### Seeing tenant domains in `arco info`

When the environment's tenant stack exists, `arco info` shows the tenant distribution and connection group, the
target with its routing endpoint, and the number of customer domains (the tenants tagged for this environment; a
tenant of someone else is not counted). `arco info --json` adds the key `tenantDomains` after `schedules`:
`{"distribution": "<id>", "connectionGroup": "<id>", "target": "routing.example.com", "endpoint": "<routing endpoint>", "tenants": 12}`.
`tenants` is `null` when the count could not be established (the listing was refused or incomplete; the text output
says why). A failure to read the stack is not an error of `info`: the key is absent, as when the environment has no
tenant stack. The lookup runs only for an environment with `domain()` or `tenantDomains()`; others make no extra call.
It needs `cloudformation:DescribeStacks` and `cloudfront:ListDistributionTenants`.

### Where the DNS records go

| Config | DNS |
|---|---|
| nothing | Route 53 of the deploy account. A domain with no public hosted zone there falls back to manual. |
| `dns('profile')` | Route 53 of the account behind that AWS profile (for example a shared DNS account). `--dns-profile=` on `deploy` and `remove` overrides it. |
| `dns('cloudflare')` | Cloudflare, through its API with your API token (see [Cloudflare](#cloudflare)). A domain with no Cloudflare zone stops the deploy. |
| `dns(false)` | Not in Route 53. Arco prints the certificate validation `CNAME`s and waits up to 30 minutes for the certificate, then prints `CNAME <domain> → <distribution>.cloudfront.net` for you to create. |

For each record Arco picks the longest public hosted zone that is a suffix of the name. It never
takes over a live record: if a domain already has an `A`, `AAAA` or `CNAME` record that does not
point at this environment's distribution, `deploy` stops before creating anything and names the
record. `deploy --force-dns` replaces such records.

If Route 53 does not return a change ID, Arco stops with `domains.dns_change_unconfirmed` rather than claiming the
change propagated. The change may already have been submitted: inspect the zone's records before retrying.
Cloudflare listings with incomplete pagination or malformed entries stop with `cloudflare.list_incomplete` rather
than treating a name as available.

At a zone apex (`example.com`), most DNS providers do not allow a `CNAME`; in manual mode use your
provider's ALIAS/ANAME record type.

### Cloudflare

With `->dns('cloudflare')` (or `--dns=cloudflare` / the "Cloudflare" choice in `arco init` and `arco domain:add`),
Arco writes the records in Cloudflare through its API v4:

```php
->environment('production', fn (Environment $env) => $env
    ->domain(['example.com', 'www.example.com'])
    ->dns('cloudflare'))
```

- **Token.** Arco reads a Cloudflare API token from `CLOUDFLARE_API_TOKEN`, or from `--cloudflare-token=<token>`
  on `deploy`, `remove`, `init` and `domain:add` (the flag wins). It never writes the token anywhere
  (`arco.php`, `.arco/local.php`, logs, `--json` output) and never creates one: create it in the Cloudflare
  dashboard with the permissions **Zone → DNS → Edit** and **Zone → Zone → Read** on the zones of your domains.
  A missing or refused token stops `deploy` right after loading `arco.php`, before any AWS change, with a message
  naming the variable and those permissions. `remove` checks it before it asks, when the environment has domain
  resources.
- **Zones.** For each domain Arco uses the longest active Cloudflare zone the token can see that is a suffix
  of the name, the same rule as Route 53. A domain without such a zone stops the deploy before any change: unlike
  Route 53 there is no fallback to manual records (use `dns(false)` for that).
- **Records.** The certificate validation `CNAME`s, then `CNAME <domain> → <distribution>.cloudfront.net` for
  each domain, always with **proxied off** (DNS only, the grey cloud): CloudFront terminates TLS. A domain at
  the zone apex works too, through Cloudflare's CNAME flattening.
- **Ownership.** Each record Arco writes for a domain carries the comment `managed by arco: <app>/<env>`, the
  Cloudflare counterpart of the `arco:*` tags. A live `A`, `AAAA` or `CNAME` record at a domain without that
  comment stops the deploy before creating anything and is named in the message; `deploy --force-dns` replaces it
  (deleting `A`/`AAAA` records just before creating the `CNAME` leaves a few seconds without an answer). Keep the
  comment when you edit a record by hand, or Arco will no longer recognise it.
- **Validation `CNAME`s** carry the comment `managed by arco`, without app or environment: one validation
  record serves every environment and certificate of that name. An identical record is left as it is; one with
  other content (or proxied, unless Arco wrote it) at the validation name is refused unless `--force-dns`. Arco
  only sees that conflict once ACM gives it the validation name, that is after it requested the certificate: the
  deploy then stops with the certificate requested, and the next deploy reuses it.
- **Remove.** `arco remove` deletes only the records carrying this environment's comment. The validation `CNAME`s
  are kept, as with Route 53 (see [Remove](#remove)).
- **Reserved name.** `'cloudflare'` in `dns()` always means Cloudflare: an AWS profile named `cloudflare` can no
  longer be used as a DNS profile through `dns()`. Rename the profile in `~/.aws/config` if you had one.
- A Cloudflare request answered with HTTP 429 or 5xx is tried up to 4 times in all (the first try and 3 retries,
  with backoff). If a change fails
  part-way, the message lists what was already changed; deploy again to finish, Arco recognises its own records.
- `--dns-profile` cannot be combined with `dns('cloudflare')`. `arco info` shows the provider in a `dns.provider`
  row (`cloudflare`, `route53 (<profile>)`, `route53 (deploy account)` or `manual`), and `--json` in the `dns` key
  (`null` without domains).

### Remove

`remove` deletes the alias records that point at this environment's distribution (Route 53 modes; in
Cloudflare, the `CNAME`s carrying this environment's comment), then the stack, then the certificate if Arco requested it for this environment. Certificates
you created are never deleted. Certificate validation `CNAME`s (`_….<domain>`) are always kept: they
are harmless, and ACM reuses the same record for any certificate of that name in any region of the
account. Delete them yourself if no certificate needs them.

With `tenantDomains()`, customer domains are counted and deleted (only with `--force`) before the stack goes: see
[Removing an environment with tenant domains](#removing-an-environment-with-tenant-domains).

### Protecting the endpoint

This section is about the Web Function. In event web mode the origin is protected differently: see
[Protecting the origin](#protecting-the-origin).

With `domain()`, only the environment's CloudFront distribution can call the Web Function endpoint (0.11.4). Arco:

- sets the endpoint to `IamAuth`, whatever `auth()` says (`auth('iam')` with `domain()` is allowed and means the same);
- gives the distribution an origin access control that signs each request to the origin (SigV4);
- adds one statement, `ArcoCloudFront`, to the Web Function's resource-based policy: `cloudfront.amazonaws.com` may call
  `lambda:InvokeWebFunctionEndpoint` on the endpoint when `aws:SourceArn` is this distribution. Statements you added
  to that policy are left alone.

A request sent directly to the `*.lambda-web.<region>.on.aws` URL has no valid signature and answers 403. That is why
`arco-laravel`'s `TrustProxies::at('*')` is safe for `X-Forwarded-Host` with `domain()`: the header can only come from
CloudFront, and the `ForwardHost` function overwrites whatever the viewer sent. Without `domain()` the endpoint is
public, so do not use `X-Forwarded-Host` for security decisions there.

On an existing environment the deploy adds the access control, then the policy, waits until the distribution is
`Deployed`, and only then switches the endpoint to `IamAuth`. Removing `domain()` from `arco.php` removes the statement
first and, with `auth('public')`, makes the endpoint public again. `arco info` shows the effective endpoint auth, and
`arco info --json` has the key `endpoint_auth`. The deploy needs extra permissions (see
[Permissions for custom domains](getting-started.md#permissions-for-custom-domains)).

### `+` in query strings

CloudFront's origin access control and the Web Function endpoint sign a literal `+` in the query string differently,
so without this a request like `/search?q=a+b` answered 403 ("You are not authorized to access this endpoint") without
reaching the app, while `/search?q=a%20b` worked. The `ForwardHost` function now rewrites every `+` in the query string
to `%20` before the request is signed. In a query string `+` means a space (`application/x-www-form-urlencoded`), so
`$request->query()`, `$_GET` and every form decoder see the same value; only the raw `QUERY_STRING` differs. A literal
plus is sent as `%2B` and passes unchanged, as does any query string without `+`. The path is not touched: a `+` there
is a plus and is signed alike on both sides.

Because an unsigned request gets 403, the post-deploy check probes `/up` with a request signed with the deploy
credentials (SigV4, service `lambda`), so the deploy profile needs `lambda:InvokeWebFunctionEndpoint` on the endpoint.
`auth('iam')` without `domain()` keeps using the platform init report.

**Known residual.** CloudFront appends the viewer's address to an `X-Forwarded-For` the viewer sent, and Laravel (with
every proxy trusted) takes the leftmost address as `request()->ip()`. A viewer can therefore still choose the IP your
app sees. Do not rely on `request()->ip()` for rate limiting, audit logs or allowlists in security-sensitive code.

### Limits

- The origin read timeout is `timeout() + 2` seconds, at most 60 (CloudFront's default limit).
- One distribution per environment; no WAF, no apex redirects.
- In event web mode, one cache behavior per top-level entry of `public/`, at most 75 (CloudFront's default quota,
  `deploy.web_assets_too_many_paths`).

## VPC

```php
->environment('staging', fn (Environment $env) => $env
    ->vpc(subnets: ['subnet-0abc1234'], securityGroups: ['sg-0abc1234']))
```

`vpc()` (0.12) puts every compute piece of the environment inside your VPC, so the app can reach private
resources such as RDS, ElastiCache or an internal API: the Web Function, the console (and so `deployCommands()`
and the scheduler) and the queue workers. It can be set on the app or on an environment; `->vpc(false)` on an
environment clears an app-level one. Arco does not create VPCs, subnets, NATs, endpoints or security groups.

- **The Web Function** gets a Lambda *network connector*, one per environment, named like the function
  (`<app>-<env>`), and its revision pins the connector version. The connector is managed by an operator role
  `arco-<app>-<env>-network` (at most 64 characters; see Ownership below) that Arco creates, tags and guards like the execution role.
  The role trusts `lambda.amazonaws.com`; its inline policy (the one AWS documents for operator roles) grants
  `ec2:CreateNetworkInterface`, `ec2:CreateTags` on network interfaces (only when `ec2:ManagedResourceOperator` is
  `network-connectors.lambda.amazonaws.com`), and
  `ec2:DeleteNetworkInterface`, `ec2:DescribeNetworkInterfaces`, `ec2:DescribeSubnets` and
  `ec2:DescribeSecurityGroups`. It carries `permissionsBoundary()` if set. With `role()` Arco still creates the
  operator role (it is not the execution role), without a boundary, because `permissionsBoundary()` stays
  refused together with `role()`.
- **The console and the workers** are classic Lambda functions: they get `VpcConfig` with the same subnets and
  security groups. The managed execution role gets the network interface statements (`ArcoVpcAccess`:
  `ec2:CreateNetworkInterface`, `ec2:DescribeNetworkInterfaces`, `ec2:DescribeSubnets`,
  `ec2:DeleteNetworkInterface`, `ec2:AssignPrivateIpAddresses`, `ec2:UnassignPrivateIpAddresses`). With `role()`
  you add them yourself (`AWSLambdaVPCAccessExecutionRole` has them).

### Limits

- At least 1 and at most 16 subnets; at least 1 and at most 5 security groups (5 is the classic Lambda
  `VpcConfig` limit, the stricter one).
- Subnet ids look like `subnet-...`, security group ids like `sg-...`; no duplicates. Arco does not check that
  the subnets share a VPC; Lambda rejects that and Arco shows its error.
- IPv4 unless `ipv6: true` (see [IPv6](#ipv6-dual-stack-subnets)). One network for the whole environment: the
  console cannot stay outside the VPC.
- **One subnet works** (checked on real AWS). Two subnets in different Availability Zones are recommended for
  production: with one, the environment loses VPC access while that zone is down.

### IPv6 (dual-stack subnets)

```php
->vpc(subnets: ['subnet-0abc1234', 'subnet-0def5678'], securityGroups: ['sg-0abc1234'], ipv6: true)
```

With `ipv6: true` (Unreleased) the functions may use IPv6 for outbound traffic: the console, the workers, the `http()`
functions and the event mode web function get `Ipv6AllowedForDualStack: true` in their `VpcConfig`, and the Web
Function's network connector is created or updated with `NetworkProtocol: DualStack` (`IPv4` otherwise). IPv4 keeps
working as before: dual-stack adds IPv6, it removes nothing.

- **Every subnet needs an IPv6 CIDR block.** Arco does not check it; Lambda rejects a dual-stack function or connector
  in an IPv4-only subnet and the deploy shows its error.
- **Routes and security groups are yours.** For IPv6 to reach the internet from a private subnet, its route table
  needs `::/0` to an egress-only internet gateway, and the security groups need IPv6 egress. Without it, IPv6
  connections time out; IPv4 still goes through the NAT.
- **Turning it on or off** is an update in place: the functions change their `VpcConfig` and the connector gets a new
  version (no replacement, no downtime). Without `ipv6:` Arco sends `Ipv6AllowedForDualStack: false`, so removing it
  turns IPv6 off again.
- An environment's `vpc()` replaces the app's as a whole: it is dual-stack only if its own call says `ipv6: true`.
- No extra IAM permissions: the network interface permissions above cover it.
- `arco vpc:set --ipv6` writes it; `arco resources` keeps it when it rewrites `vpc()`.

### The VPC needs a NAT

A function in a VPC has no internet access by itself, and that includes the AWS APIs. Without a NAT gateway or
NAT instance (or VPC endpoints), calls to public addresses time out. Arco cannot judge your routing, so it does
not check it. What an Arco app calls at runtime:

- **SSM Parameter Store** and **Secrets Manager**, for `arco-ssm:` and `arco-secret:` references (read at
  startup);
- **SQS**, to dispatch jobs;
- **S3** and **DynamoDB** (storage, cache, tables, failed jobs): a free *gateway endpoint* is enough, a NAT also
  works. `endpoints:` makes Arco take care of them (see [Gateway endpoints](#gateway-endpoints));
- **S3, for the runtime binary:** a console or worker whose zip has no `bin/php` downloads the FrankenPHP binary
  from the code bucket at cold start, so without S3 access (gateway endpoint or NAT) it cannot start.

Whatever else your app calls (payment APIs, mail) needs the NAT too. For S3 and DynamoDB alone you can skip the
NAT: `endpoints: ['s3', 'dynamodb']` ([Gateway endpoints](#gateway-endpoints)). To reach a database in another VPC
or account (peering, transit gateway), the routes and security groups are yours as well.

### Gateway endpoints

```php
Environment::make('staging')->vpc(
    subnets: ['subnet-0abc1234'],
    securityGroups: ['sg-0abc1234'],
    endpoints: ['s3', 'dynamodb'],
);

// Your own S3 endpoint; Arco may add the missing route tables to it:
->vpc([...], [...], endpoints: ['s3' => 'vpce-0abc1234def567890', 'dynamodb']);
```

`endpoints` (0.12.1) makes sure every route table of the environment's subnets sends S3 and/or DynamoDB through a
*gateway endpoint*. Gateway endpoints are free; a NAT is not. With them, an app in a VPC without a NAT still reaches
the code bucket (including the runtime binary a console or worker downloads at cold start), `storage()`, `cache()`,
`table()` and the failed-jobs table. Without `endpoints` nothing changes: no new calls, no new permissions.

- **A list that mixes two forms:** a service name (`'s3'`, `'dynamodb'`: "make sure it is routed") or
  `service => 'vpce-...'` ("route it through this endpoint of mine"; this also authorizes Arco to add the missing
  route tables to it). Only `s3` and `dynamodb`, each at most once. An environment's `vpc()` replaces the app's as a
  whole, as for the rest of `vpc()`.
- **Checked at deploy:** a named endpoint must exist, be a Gateway endpoint, be for that service in the deploy region
  and be in the VPC of the subnets. Otherwise the deploy stops before anything changes. The subnets must share one VPC.
- **Not supported:** interface endpoints (SSM, Secrets Manager, SQS...: they cost money, keep using your NAT) and
  endpoint policies. Arco creates endpoints with the default full-access policy and does not read or judge the policy
  of one of yours.

**What Arco does.** For each service, on every deploy, it reads the route table of each subnet (its explicit
association, or the VPC's main route table) and the gateway endpoints of that service in the VPC. A route table
that any gateway endpoint lists is covered, whoever owns the endpoint (a route table belongs to one gateway endpoint
per service). For the route tables left uncovered:

1. **You named an endpoint** in `endpoints`: Arco adds them to it.
2. **The VPC has an endpoint Arco created** for the service: Arco adds them to it.
3. **The VPC has no gateway endpoint for the service:** Arco creates one with all of them and waits until it is
   available (with the elapsed time).
4. **The VPC has only endpoints that are not Arco's** (yours): a decision is needed. In a terminal, Arco lists the
   endpoint(s) and the route tables and asks: add them to your endpoint (you pick one if there are several), go on
   without (the app will time out on that service from those subnets), or cancel. Either way it prints the
   `endpoints: ['s3' => 'vpce-...']` line that makes it automatic next time. **In CI, with `--json`, or with
   `--yes`, the deploy fails** with `deploy.endpoint_routes_missing`, naming the endpoint, the route tables, the
   `aws ec2 modify-vpc-endpoint --vpc-endpoint-id ... --add-route-table-ids ...` command and the `arco.php` line.
   `--yes` never answers this question: "yes to everything" must not change a resource of yours without you having
   written it down.

An endpoint that already exists is used, never deleted. Arco never changes one of yours unless you named it, or said
yes in the question, and never tags it. This happens before anything else changes (before the code bucket and the
upload), so cancelling or failing in CI leaves AWS untouched. The changes (create, add route tables, tag) run after
the execution role and before the network connector and the new revision, so the first cold start already reaches S3.

**Sharing.** An endpoint Arco creates carries the tag `arco:managed = gateway-endpoint` plus the usual `arco:app` and
`arco:environment` tags. Every environment that relies on it, of any app in the VPC, adds its own usage tag
`arco:uses:<app>/<env>`; the creator has no special rights. EC2 allows 50 tags per resource, so about 47
environments can share one; past that, the deploy fails with `deploy.endpoint_tag_limit`. The environment also keeps
the ids it uses in the tag `arco:gateway-endpoints` of its Web Function, which is how a later deploy or `arco remove`
knows what to release without searching AWS (without `endpoints` and without that tag there are no new calls).

**Leaving.** An environment stops using an Arco endpoint when the service leaves `endpoints`, `vpc()` is removed, the
subnets move to another VPC, or `arco remove` runs. Arco removes the environment's usage tag, and deletes the endpoint
once no usage tag is left (it reads the tags again right before deleting). On `deploy` this runs after the new
revision is verified; on `arco remove`, after the functions are deleted. **Route tables are never removed** from an
endpoint that stays, yours or Arco's: something else may rely on the route, and a route left behind only sends S3 or
DynamoDB traffic through a free endpoint. To remove one by hand:
`aws ec2 modify-vpc-endpoint --vpc-endpoint-id vpce-... --remove-route-table-ids rtb-...`.

**Limitations.**

- A failed release is a warning that prints the manual commands (`aws ec2 delete-tags`, `aws ec2 delete-vpc-endpoints`).
  On `deploy` the next deploy tries again; during `arco remove` it is **not** retried, because the record lived on
  the function that was just deleted.
- If a first deploy fails after Arco created and tagged an endpoint but before the Web Function exists, the usage tag
  is not recorded on it. The next successful deploy picks it up; but `arco remove` after only failed deploys leaves
  it. Remove the tag and, if no `arco:uses:` tag is left, the endpoint by hand:
  `aws ec2 delete-tags --resources vpce-... --tags Key=arco:uses:<app>/<env>` and
  `aws ec2 delete-vpc-endpoints --vpc-endpoint-ids vpce-...`.
- Two deploys in the same VPC at the same time have no lock. One that conflicts (a route table already belongs to
  another endpoint of the service) reads again and retries once; if it still conflicts, it fails with
  `deploy.endpoint_conflict` and succeeds when run again.
- Behind an emulator endpoint endpoints are skipped, like `vpc()` itself.

`arco info` shows an Endpoints line (`s3 vpce-... (yours) · dynamodb vpce-... (Arco, 2 environments)`, with
`missing rtb-...` for a service with uncovered route tables); `arco info --json` has `vpc.endpoints`, a list of
`{service, id, arco, environments, route_tables, missing_route_tables}`, `[]` without `endpoints` and `null` when it
cannot be read. `info` only reads and never asks.

### Changing and removing `vpc()`

Changing subnets or security groups creates a new connector version and new revisions, and traffic moves as in any
deploy, without downtime. Old connector versions are deleted after a successful deploy, except the latest one and
those the live and previous revisions pin (the automatic rollback needs them). A failure there is a warning.

A connector that ends `FAILED` fails the deploy before any revision exists, with the reason: a wrong subnet or
security group, no free IP addresses, or missing operator role permissions. Fix `vpc()` and deploy again: a failed
connector that no live revision uses is deleted and created again (with a warning). One the live revision uses is
left alone, and the message prints the `aws lambda-core delete-network-connector` command to delete it by hand. The
first connector takes about 4 minutes to become active.

**Ownership.** Lambda cannot tag a connector, so Arco recognizes its own by the operator role: a connector named
`<app>-<env>` whose operator role is Arco's `arco-<app>-<env>-network`. With `vpc()`, a connector with that name and
another operator role stops the deploy before any change, **even with `--force`** (Arco cannot take it over):
remove or rename it, or change the app or environment name. The operator role is checked like the execution role
(its tags, `--force` rules as usual) before the deploy writes its policy and before a deploy or `arco remove`
deletes it. A name longer than 64 characters is shortened and keeps a short hash of `<app>-<env>`, so two
environments never share an operator role.

Removing `vpc()` (or `vpc(false)`) deploys the environment out of the VPC first. Only after that deploy is
verified does Arco delete the connector and then the operator role. If the verification fails, the next deploy
finishes the removal. If the delete itself fails, the deploy still succeeds, the warning prints the
`aws lambda-core` and `aws iam` commands to run by hand, and later deploys do not try again. Before the connector,
the same cleanup deletes the console and worker versions still in the VPC (they are no rollback target any more).
Lambda then deletes their network interfaces in the background, usually within a few minutes and up to about 20,
and it needs the execution role's network interface statements to do it. The deploy does not wait: it tags the
execution role `arco:vpc-left` with the time and prints the note `deploy.vpc_interfaces_background`. For a day after
that, a deploy makes one `ec2:DescribeNetworkInterfaces` call for interfaces named after the console or a worker
(`AWS Lambda VPC ENI-<app>-<env>-console*`, `...-queue-*`). While one is left, or when the call fails, the role keeps
the statements (note `deploy.vpc_access_kept` or `deploy.vpc_access_unchecked`); once none is left, or a day later
without a call, the deploy removes them. The tag stays on the role (deploy profiles have no `iam:UntagRole`) and
matters only for that day. When the role cannot be tagged (no `iam:TagRole`), the deploy waits for the interfaces as
before: Lambda shares one interface among the functions of the account with the same subnets and security groups, so
one that another function (another environment or app) still uses is not waited for, and an interface still there
after 30 minutes is a warning: wait until it is gone before the next deploy. With `role()` Arco never edits the
role's policy, so nothing is tagged or waited for. Older revisions that pinned
the connector cannot serve traffic once it is gone; this matters only if you move traffic by hand.

`arco remove` deletes the Web Function, the console and the workers, then waits until the connector is gone, then
deletes the operator role (an operator role left after its connector went, after a timeout for example, is deleted
on its own by the next remove). When the console or a worker was in the VPC, it waits until Lambda has deleted their
network interfaces before it deletes the execution role (up to about 20 minutes): a role deleted earlier leaves
them in the VPC for good, where they block deleting its subnets and security groups. Where they ran is known from
`vpc()`, the console and worker versions still in the VPC and the connector. After a deploy that left the VPC less
than a day ago (the role's `arco:vpc-left` tag), none of those is left, so it waits for the interfaces named after
the console or a worker (`AWS Lambda VPC ENI-<app>-<env>-console*`, `...-queue-*`) instead. If they are still there
after 30 minutes, or cannot be read, the execution role is kept and the warning prints the commands that finish
the job; the remove then fails with `remove.leftovers` and running it again later deletes the role.
`arco remove --no-wait-interfaces` does not wait: while interfaces may be left (the environment ran in a VPC, or
interfaces named after the console or a worker still exist, which also covers a VPC that came only from a connector
already deleted) it keeps the execution role on purpose (note `remove.role_kept_for_interfaces`) and ends `removed`;
a later `arco remove` deletes it. A connector that Arco did not create (its operator role is not Arco's) is left
alone. The gateway endpoints the environment used are released after the functions; when the Web Function that
records them is already gone (a remove that stopped half way), they are found by the environment's usage tag. One
that cannot be released is a leftover too.
`arco info` shows the subnets, security groups, connector id, version and state; `arco info --json` has a `vpc`
object, or `null`.

Deploy permissions: see [Permissions for VPC](getting-started.md#permissions-for-vpc). Behind an emulator
endpoint the VPC is skipped with a note (see [Try your app locally with Floci](local-floci.md)).

## Runtime options

Set with `->runtime(fn (Runtime $r) => ...)`.

| Method | Default | Meaning |
|---|---|---|
| `php(string)` | `8.5` | PHP minor (`'8.5'`): the newest runtime build of that PHP version known to your Arco version. An unknown minor is a validation error that lists the known ones. `arco init` writes `->php('8.5')` |
| `frankenphp(string)` | unset | Only builds whose FrankenPHP version starts with this one (`'1.13'` or `'1.13.0'`); combines with `php()` |
| `build(string)` | unset | Exact runtime build id, such as `php8.5.11-fp1.13.0-r2`; cannot be combined with `php()` or `frankenphp()` |
| `binary(string $frankenphp, ?string $php = null)` | unset | Your own Linux arm64 FrankenPHP binary instead of a runtime build; with `php:`, a static PHP CLI (same PHP version and extensions) that the console function and the workers run as `bin/php` instead of downloading FrankenPHP at cold start. Both must exist and be arm64 ELF files |
| `workers(int)` | 4 | Octane worker count (>= 1). Each worker restarts after 1000 requests (Octane's default), which frees memory a leaky app holds; change it with `variables(['MAX_REQUESTS' => '500'])` |
| `maxThreads(int)` | 64 | FrankenPHP `max_threads`, the ceiling the thread pool grows to (>= `workers`) |
| `threads(int)` | 8 | FrankenPHP `num_threads` for non-worker requests (>= 1) |
| `phpIni(array)` | `[]` | `php.ini` overrides, merged by key; applied to web requests and to commands on the console function (`arco command`, deploy commands, tinker). Arco sets `session.upload_progress.enabled=0` and `fatal_error_backtraces=0` underneath (php.net's hardening for CVE-2026-109618/109619); `phpIni()` can override them |

The selectors resolve per level: an environment's `build()` or `binary()` replaces the app's `php()` and
`frankenphp()`, and an environment's `php()` or `frankenphp()` replaces the app's `build()`. Mixing
`build()` with `php()` or `frankenphp()` at one level is a validation error.

### Runtime builds

A runtime build is an immutable release of `multi-api/arco-runtime`: a FrankenPHP binary and, since
`php8.5.11-fp1.13.0-r2`, the static PHP CLI of the console function. Its id is `php<php>-fp<frankenphp>-r<n>`
(for example `php8.5.11-fp1.13.0-r2`: PHP 8.5.11, FrankenPHP 1.13.0, revision 2). The ids of Arco 0.8 and
earlier, `1.13.0-r1` and `1.13.0-r2`, stay valid as aliases of `php8.5.11-fp1.13.0-r1` and
`php8.5.11-fp1.13.0-r2`: `build('1.13.0-r2')` and packages built with it deploy the same binaries.

Each Arco release lists the builds it knows in a manifest, so a given Arco version and `arco.php` always
deploy the same bytes. Without `php()`, `build()` or `binary()` Arco deploys the newest build of its default
PHP minor (8.5 in this release). **Default-build policy:** a 1.x release may move that default to a newer PHP
**patch** or a newer build of the same minor (security fixes, a newer FrankenPHP), never to another PHP minor:
a new minor is opt-in with `php()`. Pin `build()` to take no change at all on an Arco upgrade. `arco info`
shows the build that will deploy (`runtime.build`) and where the choice came from.

Downloads are verified by size and SHA-256 and cached in `~/.arco/cache/runtime/<build>/`.

## Packaging globs

`exclude()` and `include()` take lists of glob patterns matched against paths relative to the
project root. Patterns from the preset and from `exclude()` are combined. Rules, as implemented:

- A leading `/` is ignored. Patterns are always anchored at the project root and must match
  the whole relative path: `*.log` matches only `x.log` at the root, `**/*.log` matches at any depth.
- `*` matches any characters except `/`.
- `?` matches exactly one character except `/`.
- `**/` matches zero or more directories; `**` elsewhere matches anything including `/`
  (`storage/logs/**` matches everything below `storage/logs/`).
- Every other character is literal; there are no `[...]` classes or `{a,b}` alternatives.
- A directory is tested as `name` and as `name/`; if it is excluded, its contents are not packaged.
- Symlinks are skipped.

Evaluation order for each path:

1. Never packaged: `.env` and `.env.*` in any directory (`**/.env`, `**/.env.*`). No `include`
   pattern can bring them back. Keep secrets in SSM or Secrets Manager.
2. If an `include` pattern matches, the path is packaged.
3. A directory that is the literal prefix of an `include` pattern (for example `storage/app` for
   `storage/app/keep/**`) is kept so the include can reach inside it.
4. Otherwise, if an `exclude` pattern matches (always-excluded, preset or yours), the path is skipped.

Always excluded (an `include` can override them): `.git/**`, `.arco/**`, `node_modules/**`,
`vendor/**`, editor and CI folders (`.idea`, `.vscode`, `.fleet`, `.zed`, `.github`), AI assistant config
(`.claude`, `.superpowers`, `.ai`, `.junie`, `.cursor`, `.windsurf`, `.gemini`, `.codex`, `.aider*`,
`.mcp.json`), `.DS_Store` files, `arco-*.zip` at the project root, `storage/framework/down` (Laravel's maintenance-mode flag; shipping it would put the
deployed app in maintenance mode). `vendor/` is rebuilt in the staging copy with
`composer install --no-dev --optimize-autoloader`. A root `auth.json` (Composer credentials for
private repositories) is copied so that install can use it, then deleted from the staging copy
before packaging. The unzipped package must be 512 MB or less;
otherwise Arco lists the largest directories.

`arco package` writes the zip to `.arco/build/arco-<app>-<env>.zip` by default (`.arco/` is
git-ignored and never packaged). An `--output` path inside the project is always left out of the
next package, so a previous zip never ends up inside a new one.

The zip also contains `arco-runtime.json` (the runtime options above, the `arcoVersion` that built it and, only
when [telemetry](telemetry.md) is off, `"telemetry": false`) and `arco-package.json`, a
manifest that identifies the package (app, environment, preset, runtime build, content hash, Arco
version, creation time) so `arco deploy --package=<zip>` can check it. Variables are not
packaged; `deploy --package` takes them from the current `arco.php`.

## Laravel preset

Detected when `artisan` exists and `composer.json` requires `laravel/framework`. Requires
`laravel/octane`; the worker script is copied from Octane's FrankenPHP stub.

- Build step: `php artisan event:cache`. There is no `route:cache` (a cached closure route such
  as `/up` would embed the build path) and no `config:cache` (secrets are resolved at runtime).
- Default variables (yours override them): `LARAVEL_STORAGE_PATH=/tmp/arco/storage`,
  `LOG_CHANNEL=stderr`, `SESSION_DRIVER=cookie`, `OCTANE_SERVER=frankenphp`.
- Default excludes: `storage/**` (storage lives in `/tmp` at runtime, so packaged files there
  would never be read; keep files your app needs in S3 or in the code tree),
  `bootstrap/cache/*.php`, `public/hot`, `public/frankenphp-worker.php`, `tests/**`.
- Health check used by `deploy`: `/up`.

Without a framework preset, the plain PHP preset serves `public/` with FrankenPHP and checks `/`.

## Process runtime (Go)

Besides PHP, Arco deploys a **process app**: a program of your own that serves HTTP on the port in `PORT`. Arco runs
it inside the same Node runtime it ships for PHP, behind a small proxy, and reaches the same program for queue and
schedule work over local HTTP. Go is the only language in this release. Your code needs no Arco or Lambda library:
the binary reads `PORT` and its environment variables, nothing else, and runs the same way on your laptop.

### Detection

What the project root holds decides the runtime:

| Files at the project root | Runtime and configuration |
|---|---|
| `arco.php` (with or without `go.mod`) | PHP, as always |
| `arco.php` and `arco.json` | error `config.both_files`: keep one |
| `arco.json` | process, with its `runtime`; without `runtime`, a `go.mod` makes it Go, else `config.json_runtime_missing` |
| no config file, a [config layer](config-layer.md) and a `go.mod` | process (Go), configured by the layer alone, unless `composer.json` requires both `multiapi/arco` and `multiapi/arco-laravel` (in `require` or `require-dev`): then it is a PHP app configured by the layer, as before |
| no config file, a layer, no `go.mod` | PHP, configured by the layer, as before |
| nothing | `config.not_found`, as always |

A Go repository that also has a Laravel app's `composer.json` and no config file stays PHP: add an `arco.json` to
deploy the Go app. Arco never runs your code to detect it.

### `arco.json`

`arco.json` is the JSON stand-in for `arco.php` in process apps. It is read with `json_decode` (no PHP runs) and takes
the same settings as `arco.php`, flat at the top level, with optional per-environment overrides:

```json
{
  "name": "orders",
  "region": "us-east-1",
  "runtime": { "kind": "process", "language": "go", "main": "./cmd/api", "healthPath": "/healthz" },
  "include": ["templates/**"],
  "settings": { "timeout": 30, "accessLog": true },
  "variables": { "LOG_LEVEL": "info" },
  "queues": { "emails": { "route": "/_arco/queues/emails", "tries": 3, "timeout": 30 } },
  "schedules": { "cleanup": { "every": "1h", "route": "/_arco/schedule/cleanup", "timeout": 60 } },
  "storage": { "uploads": {} },
  "tables": { "state": { "ttl": "expires_at" } },
  "environments": {
    "production": { "settings": { "maxInstances": 50 }, "domains": ["orders.example.com"] }
  }
}
```

| Key | Type | Notes |
|---|---|---|
| `schema` | integer | Optional; `1` when present |
| `name`, `region` | string | As `App::make()` and `region()`. Required unless the config layer sets them (`config.json_missing`, `{key}`) |
| `runtime` | object | App level only; see below |
| `include`, `exclude` | list of strings | Packaging globs; see [Build and package](#build-and-package) |
| `settings` | object | The [config layer's `settings`](config-layer.md#settings), except the PHP-only ones ([below](#what-process-apps-cannot-use)) |
| `variables`, `permissions`, `domains` | as in the config layer | `variables` values may be `arco-ssm:` / `arco-secret:` references |
| `queues`, `storage`, `tables` | object of name to options | The config layer's options (without `adopt`, which only a layer uses), plus `queues.<name>.route` |
| `schedules` | object of name to options | See [Schedules](#schedules) |
| `environments` | object of environment name to entry | Each entry takes `settings`, `variables`, `permissions`, `domains`, `queues`, `storage`, `tables` and `schedules` (no `http`: HTTP functions are `arco.php` or [config layer](config-layer.md#http-functions) only); a named entry set to `false` drops the top level's entry of that name in that environment |

Values resolve as for `arco.php`: Arco default < top level < environment entry, and the
[config layer](config-layer.md) merges over the result with the same conflict rules. Unknown keys, wrong types and
JSON that does not parse fail with `config.json_invalid` (`{pointer, reason}`), where `pointer` is a JSON pointer such
as `/queues/emails/tries` (`""` for the document); the reason never repeats a value.

Without `environments`, any `--env` names an environment (as a layer-added one does), and a command with neither
`--env` nor a layer fails with `config.env_required`.

**`runtime`**:

| Key | Default | What it does |
|---|---|---|
| `kind` | `process` | Only `process`: `"php"` is `config.json_php_runtime` (PHP apps use `arco.php`) |
| `language` | `go` with a `go.mod` | Only `go` in this release (`validation.process_language`) |
| `main` | detected | The Go package to build, such as `./cmd/api`. Not empty (`validation.process_main`) and not starting with `-` (`validation.process_main_flag`) |
| `command` | `["bin/app"]` | What the runtime starts, relative to `app/` in the package: a list of non-empty strings (`validation.process_command`), or a string split on whitespace (no quoting: use the list for arguments with spaces) |
| `healthPath` | `/` | The path `deploy` requests to verify a new revision; a [route path](#route-paths) (`validation.route`), not under `/_arco/` (`validation.health_path_internal`) |

### Build and package

`arco deploy` and `arco package` build one static `linux/arm64` binary with the `go` on `PATH`. Arco does not install
Go: with `GOTOOLCHAIN=auto` (Go's default) `go` fetches the toolchain `go.mod` asks for.

```bash
CGO_ENABLED=0 GOOS=linux GOARCH=arm64 go build -trimpath -ldflags='-s -w' -o <staging>/app/bin/app <main>
```

- It runs in the project directory, so the module and its `replace` paths work. `composer install` never runs, and
  Arco needs no `composer.json` or `vendor/` in the project (install it with `composer global require`).
- `<main>` is `runtime.main`; else `.` when a non-test `*.go` file at the root declares `package main`; else the only
  `cmd/<dir>` that declares `package main`; else the build fails with `runtime.main_required`. Files marked
  `//go:build ignore` do not count.
- No `go` on `PATH` is `build.go_missing`; a failing build is `build.command_failed` with the compiler's output.
- The code must build without cgo.
- `-s -w` leaves out the symbol table and the DWARF debug data, about a third of the binary. Panics and
  `runtime/debug` stack traces still name functions, files and lines; only debuggers such as Delve need the
  removed data.
- The binary is deflated at level 1 in the zip: about four times faster than the default level for a zip about 10%
  larger.

The package holds only the binary and what `include` names: `include` patterns are copied from the project into
`app/` (a wildcard such as `**/*.html` finds files at any depth), then `exclude` removes some of them. `.env` files
are never packaged, and unlike for PHP apps an `include` cannot bring back the always-excluded folders (`.git`,
`vendor`, `node_modules`, `.github`, editor and AI-assistant folders, ...; see [Packaging globs](#packaging-globs)).

The zip has the Node runtime (`index.js`, `lib/`, `worker.js`), `app/bin/app`, the included files,
`arco-runtime.json` (`{"kind": "process", "command": [...], "healthPath": "/", "arcoVersion": "..."}`,
plus `"accessLog": true` with `accessLog` and `"telemetry": false` with `telemetry(false)`) and the manifest,
whose `preset` is `go` and `runtime_build` `null`. There is no FrankenPHP and no PHP in it. The unzipped package may be 512 MB. With queues or schedules it may be 250 MB, because their functions are
classic Lambda functions running the same zip: above that the deploy stops before any AWS change with
`deploy.process_package_too_large` (`{size, max}`).

### The `PORT` contract

The web function starts `app/<command>` with the working directory `app/` and these variables added to yours:
`PORT=8000`, `HOST=127.0.0.1`, `ARCO=1` and `HOME=/tmp/arco`. Listen on `127.0.0.1:$PORT`, always: with an
[Arco Cloud front extension](cloud-extensions.md) `PORT` is `8001`. (An app that hard-codes `8000` still works, but
the front is then not started.)

```go
addr := "127.0.0.1:" + os.Getenv("PORT")
log.Fatal(http.ListenAndServe(addr, mux))
```

- Arco waits up to 10 seconds for the port to open, then sends every request through its proxy. If the process
  exits, the function instance ends and Lambda starts a new one.
- When Lambda spins an instance down, the process gets `SIGTERM` and one second to exit (then `SIGKILL`); handle the
  signal to close connections (`http.Server.Shutdown`). Either way the instance ends cleanly.
- The proxy passes a request id on: the first of `X-Request-ID`, `X-Amzn-RequestId`, `X-Amz-Request-Id` and
  `X-Amzn-Trace-Id`, else a new UUID it adds as `X-Request-ID`.
- With [`accessLog`](#access-log) the proxy writes the same `{"arco":"request",...}` line per request as for PHP.
- `deploy` verifies a new revision with a `GET` of `runtime.healthPath` (default `/`), which must answer `2xx`.
- Everything the process writes to standard output and standard error reaches CloudWatch (`arco logs`).
- `/tmp` is the only writable disk, and it belongs to one instance: keep files in [storage](#storage).
- Arco Cloud can ship a front process next to yours (`.arco-cloud/`): see [Arco Cloud extensions](cloud-extensions.md).

**`/_arco/` is private.** The proxy answers `404 Not Found` to any path that is `/_arco` or starts with `/_arco/`
(also percent-encoded, even more than once, with `//` or `..`, or in absolute form; a path that does not decode, or
is still changing after five decodes, counts as one) and never forwards it. Queue and schedule deliveries
reach the process on `127.0.0.1` without the proxy (through the [front](cloud-extensions.md) while it is up), so keep
their routes under `/_arco/`: a route elsewhere is public as well.
A `healthPath` under `/_arco/` (in any of those spellings) is refused with `validation.health_path_internal`. The
`X-Arco-*` headers identify a delivery but are not authentication.

#### Route paths

A queue or schedule `route` and `runtime.healthPath` are plain paths: they start with `/` and hold only letters,
digits, `-._~!$&'()*+,;=:@/` and `%XX` escapes (RFC 3986 path characters). Spaces, control characters, non-ASCII
characters (escape them as `%XX`), `?` and `#` are refused with `validation.route` (`{kind, name}`).

### Queues for process apps

Each `queues.<name>` gets an SQS queue (and dead-letter queue) as for PHP, and a worker function
`<app>-<env>-queue-<name>` on `nodejs24.x` that runs `worker.js` from the same zip. The worker starts the process once
per instance (with the same variables as the web function) and `POST`s each message, one at a time and in order, to
the queue's `route` (default `/_arco/queues/<name>`, a [route path](#route-paths)), with the raw message body and these headers:

| Header | Value |
|---|---|
| `Content-Type` | The message's `contentType` string attribute, else `application/octet-stream` |
| `X-Arco-Queue` | The queue's name |
| `X-Arco-Message-Id` | The SQS message id |
| `X-Arco-Receive-Count` | SQS's `ApproximateReceiveCount`, starting at 1 |

- A `2xx` response deletes the message. Any other status, a connection error or running out of time leaves it on the
  queue (a batch item failure) for another receive. After `tries` receives SQS moves it to the dead-letter queue: for
  process apps the redrive `maxReceiveCount` is exactly `tries` (PHP apps keep a few extra receives).
- `timeout` is the worker function's timeout for the whole batch (`batchSize` messages, delivered one after the other).
  Each `POST` may use the time left in the invocation minus 2 seconds; a message with less than half a second left is
  not sent and comes back later.
- A FIFO queue stops at the first failure: the rest of the batch is returned unsent, so the order holds.
- A process that sends messages back to its own queue every few seconds (polling, waiting for a slot) hits Lambda's
  recursive loop detection after about 16 hops: give that queue `"recursiveLoop": "allow"` (see
  [Jobs that re-queue themselves](#jobs-that-re-queue-themselves)).
- Delivery is at least once: make handlers idempotent.

Send messages with the AWS SDK. Each queue's URL is in `ARCO_QUEUE_<NAME>_URL` (the name in upper case, every
character that is not a letter or digit turned into `_`: `welcome-mail` is `ARCO_QUEUE_WELCOME_MAIL_URL`), and
`ARCO_QUEUES` is the JSON map `{"<name>": "<url>"}`. Two queue names that map to the same variable are
`validation.queue_variable_collision`. Give a message the attribute `contentType` to choose the `Content-Type` its
route receives. `route` is refused for PHP apps (`validation.queue_route_php`).

### Schedules

`schedules.<name>` calls a route of the app on a timetable:

| Option | Default | What it does |
|---|---|---|
| `every` | required | `<n>m` (1 to 59), `<n>h` (1 to 23), `1d`, or a standard 5-field cron expression (`minute hour day-of-month month day-of-week`, in UTC; day-of-month and day-of-week cannot both be set; `0` and `7` are Sunday) |
| `route` | `/_arco/schedule/<name>` | The path that receives the call; a [route path](#route-paths) |
| `timeout` | 60 | Seconds the call may take, 1 to 900 |

- Names are lowercase letters, digits and hyphens, starting with a letter or digit, at most 40 characters
  (`validation.schedule_name`). A bad `every` is `validation.schedule_every`, a bad `timeout`
  `validation.schedule_timeout`. `schedules` are refused for PHP apps (`validation.schedules_php`), which use
  [`scheduler()`](#scheduler).
- An `n` that divides the hour (or the day) is aligned to the UTC clock: `15m` runs at :00, :15, :30 and :45, `6h` at
  00:00, 06:00, ... Any other `n` (`7m`, `5h`) is an EventBridge `rate(...)`, counted from when the rule was created.
  `1d` runs at 00:00 UTC. Cron expressions are translated to EventBridge's 6-field form; `arco info` shows the result.
- With at least one schedule the environment gets a console function `<app>-<env>-console` on `nodejs24.x`, running
  `worker.js` from the same zip. Its timeout is the longest schedule `timeout` plus 12 seconds (at most 900), the
  margin for starting the process. When the last schedule goes, the next deploy deletes it.
- Each schedule is one EventBridge rule `arco-<app>-<env>-<name>-<hash>-scheduler`, where `<hash>` is the first 8 hex
  digits of `sha256("<app>/<env>/<name>")` (a long name is cut; the hash and `-scheduler` always stay). It is tagged
  `arco:app`, `arco:environment` and `arco:schedule=<name>`, and invokes the console's `live` alias with
  `{"arco":"schedule","name":"<name>"}`. Rules change only after the new revision is verified and the console alias
  moved. A rule whose schedule left the configuration is deleted; the Laravel scheduler's rule is never touched.
- On each run the console `POST`s to the route with an empty body and the header `X-Arco-Schedule: <name>`. A
  non-`2xx` response or a timeout logs `{"arco":"schedule_failed",...}` and fails the invocation; there is no retry.
- `arco scheduler:pause --env=<env>` disables every schedule rule of the environment at once and
  `arco scheduler:resume` enables them again (both accept `--config-layer`). They find the rules by tag, print one line
  per schedule (`scheduler.schedule_paused_now`, `scheduler.schedule_resumed_now`, `scheduler.schedule_already_paused`,
  `scheduler.schedule_already_active`) and fail with `scheduler.no_schedule_rules` when AWS has none.
  A schedule rule of the same name that another app or environment owns, or that has no tags, stops the deploy
  before anything changes (`deploy.not_owned`, `deploy.untagged_resource`). `deploy --force` takes it over, like any
  other resource (`deploy.ownership_forced`). A deploy keeps each rule's state, and a schedule added while the
  environment is paused starts paused.
- A deploy prints `deploy.schedule_created`, `deploy.schedule_updated` and `deploy.schedule_deleted`
  (`{schedule, rule}`) per rule, and `deploy.schedule_paused` (`{schedule}`) for a new rule that starts paused.
- `arco info` lists each schedule with its every, EventBridge expression, route, timeout and state (`paused` or
  `active`), and hides the PHP-only rows (`runtime.build`, `runtime.binary`, `runtime.workers`, `runtime.maxThreads`,
  `runtime.threads`, `runtime.mode`, `scheduler`, `consoleTimeout`, `deployCommands`). `--json` keeps every key and
  appends `runtime`, `schedules` (`paused` is `true` or `false` from the rule, `null` when it is not deployed or cannot
  be read) and `queues[].route`.

### Variables of process apps

The web, console and worker functions get your variables plus `ARCO`, `ARCO_APP`, `ARCO_ENV`, and, with the features
that need them, `ARCO_QUEUE_<NAME>_URL`, `ARCO_QUEUES`, `ARCO_STORAGE` (the JSON map
`{"<name>": {"bucket": "...", "url": "..."}}`) and `ARCO_TABLES` (`{"<name>": "<table>"}`). Arco sets no Laravel
variable (`QUEUE_CONNECTION`, `SQS_*`, `FILESYSTEM_DISK`, `AWS_BUCKET`, `AWS_URL`, `CACHE_STORE`, the cache and
failed-jobs variables) and no preset defaults. Secrets (`arco-ssm:`, `arco-secret:`) and
[`bundleVariables`](#bundled-variables) work as for PHP: the process only ever sees values. `ARCO_WORKER_QUEUE`,
`ARCO_QUEUE_ROUTE`, `ARCO_QUEUE_FIFO` and `ARCO_SCHEDULES` are internal to the runtime: do not read them. Names
starting with `ARCO` stay reserved.

### What process apps cannot use

- Settings: `console`, `scheduler`, `consoleTimeout`, `consoleMemory`, `cache`, `failedJobsTable` and
  `deployCommands`, and the PHP `runtime` options. From any source (the config layer too) they fail with
  `validation.process_unsupported` (`{key}`).
- Commands: these 30 refuse with `config.process_unsupported_command` (`{command}`): `cache:add`, `cache:remove`, `certificate:remove`, `certificate:set`, `command`, `console:add`, `console:remove`, `domain:add`, `domain:remove`, `failed-jobs:add`, `failed-jobs:remove`, `logs:retention`, `queue:add`, `queue:failed-table`, `queue:remove`, `queue:set`, `scheduler:remove`, `scheduler:set`, `set`, `storage:add`, `storage:cors`, `storage:expire`, `storage:public`, `storage:remove`, `table:add`, `table:remove`, `tinker`, `unset`, `vpc:remove` and `vpc:set`. Edit `arco.json`
  by hand. With both `arco.php` and `arco.json` they fail with `config.both_files` instead (the editors would
  otherwise change `arco.php` next to an `arco.json`). The refusal is text only: these commands have no `--json`. `deploy`,
  `package`, `info`, `logs`, `remove`, `resources`, `scheduler:pause`, `scheduler:resume`, `queue:list`, `queue:dlq`
  and `storage:list` work; `resources` prints the plain listing and never opens its picker, whose commands write
  `arco.php`. `arco init` writes `arco.php`, for PHP apps.
- An environment deployed as a PHP app cannot be redeployed as a process app, or the other way round: the deploy
  stops before any change with `deploy.runtime_kind_changed` (`{function, runtime}`) when the existing console or a
  worker runs the other kind's runtime. Run `arco remove --env=<env>` first (queues, buckets and tables stay).
- X-Ray, WebSockets, Laravel's failed-jobs table (queues have dead-letter queues instead) and cgo.
- [Event web mode](#event-web-mode): `web('event')` (from `arco.php` or a layer's `settings.web`) fails with
  `config.web_event_requires_laravel`, like `http()`.

`arco remove` also deletes the schedule rules (found by tag), with the console and the workers; queues, buckets and
tables stay, as for PHP. If the rules cannot be looked up, `remove` warns `remove.schedule_scan_failed` (`{error}`) and
carries on: any rule left keeps firing at the removed console function until you run `arco remove` again (with
`tag:GetResources` and `events:DescribeRule`) or delete it in the EventBridge console. The deploy profile needs no permission beyond the lists in
[Minimal IAM permissions](getting-started.md#minimal-iam-permissions).
