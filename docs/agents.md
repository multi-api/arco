# Arco for coding agents

This page is for a coding agent (Claude Code, Codex, Cursor, ...) working in a PHP or Laravel project that deploys
with Arco, or in a Go project that deploys with `arco.json` (see [Go apps](#go-apps-arcojson)). It says how to drive the `arco` CLI safely without a human at the keyboard, what each command and
`arco.php` method does, and how to fix the errors you will meet. The human-facing docs have every detail; this page
links to them instead of repeating them:

- [Getting started](getting-started.md): install, `init`, profiles, secrets, deploys, CI, IAM permissions
- [Configuration reference](configuration.md): every `arco.php` method, its default and merge rules
- [Try your app locally with Floci](local-floci.md)
- [Upgrading](upgrading.md): breaking changes per version and the 1.x promise

In a user's project these files are in `vendor/multiapi/arco/docs/`. Read the one you need before changing an
unfamiliar setting: the reference is authoritative, this page is a map.

Working on Arco itself (the monorepo) instead? Read `AGENTS.md` at the root of the monorepo.

## Ground rules

Arco creates, changes and deletes real AWS resources that cost money and serve real users. Follow these rules
unless the user explicitly says otherwise for the case at hand.

1. **Ask before anything that touches AWS.** `deploy`, `remove`, `command`, `tinker`, `secret:set`,
   `queue:dlq --redrive`, `tenants:restore`, `scheduler:pause`/`resume` and `scheduler:set`/`scheduler:remove --apply` change AWS or run
   code against real data. Run them only when the user asked for that action on that environment. Commands that only
   edit `arco.php` (`set`, `queue:add`, `storage:add`, ...) and read-only commands (`info`, `logs`, `queue:list`,
   `storage:list`, `profile`) are safe.
2. **Know the account.** Before the first AWS call of a session, find out which AWS profile the user wants
   (`vendor/bin/arco profile --json`, `arco.php`'s `profile()`/`account()`, or ask). Never guess a profile, and
   never fall back to `default`: Arco does not either.
3. **Never handle secret values.** Do not write secrets into `arco.php`, `variables()`, `.env` committed files,
   command arguments or chat. Store them with `arco secret:set` (the user types or pipes the value) and reference
   them as `arco-ssm:/<app>/<env>/<name>`. See [Secrets](#secrets).
4. **Never pass `--force` or `--force-dns` on your own.** `deploy --force` takes over a resource tagged for another
   app or environment; `--force-dns` replaces live DNS records. Both are for a human who has checked that the
   resource is theirs.
5. **Validate before deploying.** After editing `arco.php`, run `vendor/bin/arco info --env=<env> --json -n`: it
   loads and validates the file without changing anything (see [Validate without AWS](#validate-without-aws)).
6. **Parse `--json` and exit codes, never the message texts.** Messages change between releases and are
   translated (`--lang=es`, `ARCO_LANG=es`).
7. **Prefer the editing commands over hand edits** of `arco.php` for the settings they cover. They check the value
   with the same rules as validation, lint the result and restore the file if anything else changed. Hand edits
   are fine for the rest (`variables()`, `permissions()`, `runtime()`, `vpc()`, `deployCommands()`, `exclude()`).
8. **Removed data stays.** Removing a queue, storage or table from `arco.php` and `arco remove` never delete SQS
   queues, buckets, DynamoDB tables, SSM parameters or log groups (the one exception: the storage CDN signing key Arco
   created, `/arco/<app>/<env>/cdn-key` and its key group, goes once no deployed version uses it). Do not delete them
   yourself; tell the user what was kept (the command output lists it).

## Mental model

- **One `arco.php`** at the project root returns `App::make('<app>')` with environments
  (`->environment('production', fn (Environment $env) => $env->...)`). Every setting resolves as Arco default <
  app level < environment level. `arco info --env=<env>` shows each resolved value and where it came from.
- **One environment = one Lambda Web Function** `<app>-<env>` in the app's single region, plus, when configured:
  a console function `<app>-<env>-console` (commands, tinker, migrations, scheduler), one worker function
  `<app>-<env>-queue-<name>` per queue, SQS queues, S3 buckets, DynamoDB tables, a CloudFront distribution for
  custom domains, a Lambda network connector for `vpc()`, and an execution role `arco-<app>-<env>`. With
  `web('event')` the web is a classic function `<app>-<env>-web` behind an API Gateway HTTP API instead (below).
- **Ownership by tags.** Everything Arco creates carries `arco:app` and `arco:environment` tags. Before changing or
  deleting a resource Arco checks those tags and refuses (before any change) when they name another app or
  environment.
- **A deploy** builds a staging copy (`composer install --no-dev`, the preset's build commands), zips it, uploads it
  to the code bucket `arco-<account>-<region>`, updates the resources stack (queues, buckets, tables) first, creates
  a revision, runs deploy commands on the new console version, moves traffic, checks the health route (`/up` for
  Laravel, `/` for plain PHP) and rolls traffic back if it fails. Workers, scheduler and domains follow once the
  revision is verified.
- **Never packaged:** `.env` and `.env.*` (anywhere), `vendor/` (rebuilt), `node_modules/`, `.git/`, `.arco/`, editor
  and AI-assistant folders (`.claude`, `.cursor`, `.codex`, ...). The Laravel preset also excludes `storage/**` and
  `tests/**`.
- **Go apps** have `arco.json` instead of `arco.php` (both at once is an error) and run a binary that listens on
  `PORT`. Queues and schedules POST to routes of the app under `/_arco/`, which the public endpoint never serves.
  See [Go apps](#go-apps-arcojson).
- **HTTP functions:** `http('reports', routes: ['/api/v1/usage'], timeout:, memory:, maxInstances:, via:)` (Laravel apps
  only; `arco.php` or a [config layer](config-layer.md#http-functions)'s `http`, not `arco.json`) deploys `<app>-<env>-http-<name>` behind a public Function URL on the
  `live` alias that serves only the listed routes (other paths answer 404 with `x-arco-http: not-served`); the user
  must authenticate in the app. Config errors: `config.http_requires_laravel`, `config.http_name_invalid`,
  `config.http_name_too_long`, `config.http_routes_missing`, `config.http_route_invalid` (a route that is not a string, or has `%` or other characters that are not valid in a decoded path), `config.http_timeout_invalid`,
  `config.http_memory_invalid`, `config.http_max_instances_invalid`. `via: 'domain'` (0.29; needs `domain()` and `multiapi/arco-laravel` `^0.29`) serves the function only through the environment's domain (its Function URL becomes `AWS_IAM`, CloudFront invokes it); routes then follow CloudFront path-pattern rules and share its 75 cache behaviors (CloudFront's default quota): `config.http_via_invalid`, `config.http_via_domain_needs_domain`, `config.http_via_domain_too_many_routes`, `config.http_route_taken`, `config.http_route_cached`. POST/PUT through the domain need an `x-amz-content-sha256` header, so webhook receivers keep `via: 'url'` ([details](configuration.md#serving-through-the-domain)). `deploy --json` and `remove --json` results always
  carry `"http"` (`{}` when none): name to `{function, url, via}`, only for functions that passed this deploy's check.
  `deploy.http_failed` also covers the pre-check: a new version is invoked itself with a `GET /.arco-http-check` event before the alias moves, and a version that fails it never takes the alias and a new function never gets its URL. `info --json` and `info --resources --json` (0.28) have `http`: name to `{function, url (or null), routes, memory, timeout, maxInstances, via, served}` (`served`: the URLs through the domain, `[]` for `via` `url`), and an entry may
  carry an `error` code when the URL could not be read (`info.http_denied` names `lambda:GetFunctionUrlConfig`). In the `arco info` text, a `via: 'domain'` function shows `info.http_status_domain`, or `info.http_served_domain_denied` / `info.http_served_domain_unknown` (the served URLs, when the Function URL could not be read).
  Steps and warnings: `deploy.step_http`, `deploy.http_ready` (`{name, function, version, url}`), `deploy.http_failed`
  (`{name, function, error}`: a failed check, an AWS error while activating, or a missing URL; the previous version
  stays live, a new function loses its URL), `deploy.http_cleanup_failed` (`{name, function, error}`: the URL may still
  be public, fix the permission and deploy again), `deploy.http_cleanup_and_rollback_failed` (`{name, function, previous, cleanup, rollback}`: the clean-up and putting the alias back both failed; check the URL and the alias in AWS), `deploy.http_concurrency_failed`
  (`{name, function, error}`: warning; the function is live and its URL works but its reserved concurrency could not be
  set or lifted, check `lambda:*FunctionConcurrency`), `deploy.http_removed` (`{name, function}`),
  `deploy.http_remove_failed` (`{name, function, error}`), `deploy.http_missing` (`{function}`),
  `deploy.http_update_failed` (`{function, reason}`), `deploy.success_http` (`{name, url}`), `deploy.success_http_domain` (`{name, url}`, one line per served URL), `deploy.http_linked` and `deploy.http_unlinked` (`{name, function}`, emitted once the CloudFront statements were added or removed), `deploy.http_link_failed` (`{name, function, error}`: warning; the CloudFront statements could not be updated, allow `lambda:GetPolicy`, `lambda:AddPermission`, `lambda:RemovePermission` and deploy again), `deploy.http_url_unreadable` (`{name, function, error}`: warning; the function is not routed through the domain in this deploy), `deploy.http_scan_failed` and `deploy.http_sync_failed` (`{error}`),
  `deploy.http_package_too_large` (`{max}`), `deploy.http_url_missing` (`{function}`), `remove.step_http` and
  `remove.http_scan_failed`. The URL needs `lambda:*FunctionUrlConfig`, `lambda:AddPermission`, `lambda:GetPolicy` and
  `lambda:RemovePermission`, `lambda:InvokeFunction` (the pre-check of a new version), `lambda:InvokeFunctionUrl` (the signed check of a `via: 'domain'` function) plus `lambda:GetFunctionConcurrency` and `lambda:DeleteFunctionConcurrency` on every deploy (`lambda:PutFunctionConcurrency` with `maxInstances:`) ([permissions](getting-started.md#permissions-for-http-functions)).
- **Event web mode (experimental):** `web('event', memory:, warm:, requestsPerProcess:)` (Laravel apps only;
  `arco.php` or a layer's `settings.web`, not `arco.json`) serves the environment's web from the classic Lambda
  `<app>-<env>-web` (alias `live`) behind the API Gateway HTTP API `<app>-<env>` (stage `$default`), warmed by the
  EventBridge rule `arco-<app>-<env>-web-warm` (`{"arco":"warm"}` every `warm` minutes, default 5; `false` = none).
  There is no Web Function. `web('function')` is the default. It was not yet run on real AWS: prefer staging and tell
  the user. Needs `multiapi/arco-laravel` `^0.30`. In event mode `timeout()` is 3 to 29
  (default 28), `maxInstances()` is reserved concurrency, `rateLimit()` throttles the stage, `concurrency()` is
  ignored with a warning. With `domain()`, CloudFront's origin is the API, protected by a secret `x-arco-origin`
  header (a request without it answers 403 `x-arco-web: origin-denied`; never read or print the secret), and
  `public/` is uploaded to the bucket `arco-web-assets-<app>-<env>-<account>` (tag `arco:managed=web-assets`; `arco remove`
  deletes it: build output, not data); one CloudFront behavior per top-level entry of `public/`, at most 75. Limits:
  29 s, 6 MB request/response (`x-arco-error: response-too-large`), no streaming, 10 KB of response headers. A deploy
  invokes the new version with `GET /.arco-http-check` before `live` moves, verifies `/up` through the API URL and moves
  `live` back on failure (first deploy: API and alias deleted). Switching modes is a deploy; keep `domain()` set while
  switching (no downtime then; without it the URL changes, `deploy.web_url_changed`).
  Config errors: `config.web_mode_invalid`, `config.web_memory`, `config.web_warm`, `config.web_requests_per_process`,
  `config.web_event_timeout` (`{timeout, max}`), `config.web_event_auth`,
  `config.web_event_http_via_domain` (`{name}`), `config.web_event_requires_laravel`, `config.web_event_name_collision` (`{function, environment}`), and the warning
  `config.web_event_ignored` (`{setting}`). Steps: `deploy.step_web_function` (`{function}`), `deploy.step_web_assets`
  (`{count}`), `deploy.step_web_gateway` (`{url}`), `deploy.step_web_warm` (`{minutes}`), `deploy.step_web_switch`
  (`{from, to}`), `deploy.success_web_event` (`{url}`), `remove.step_web` (`{name}`). Warnings (the deploy is live):
  `deploy.web_warm_failed` (`{error}`), `deploy.web_api_removed` (`{function}`), `deploy.web_undo_failed`
  (`{function, error}`), `deploy.web_assets_prune_failed` (`{bucket, error}`), `deploy.web_url_changed` (`{from, to}`),
  `deploy.web_switch_failed` (`{error}`), `deploy.web_switch_kept` (`{from, to, stack}`), `deploy.web_switch_skipped`
  (`{function}`), `deploy.web_switch_unchecked` (`{function, error}`), `deploy.web_switch_stack_unreadable`
  (`{stack, function, error}`). Errors are in [Deploy](#deploy) below. `deploy --json` results carry `web`:
  `{mode, function, url}` (`url` is the API URL in event mode, the endpoint URL in function mode); `remove --json` and
  refused results carry `"web": null`. `info --json` and `info --resources --json` have `web`: `{mode, function, url,
  memory, timeout, warm, requestsPerProcess}` (the three event options `null` in function mode); `endpoint_auth` is
  `NONE` in event mode; `info --resources` lists the API as type `apigateway:apis`. `arco logs --source web` reads
  `/aws/lambda/<app>-<env>-web`. Permissions: [event web mode](getting-started.md#permissions-for-event-web-mode).
  Full reference: [Event web mode](configuration.md#event-web-mode); moving from Bref:
  [Migrating from Bref](migrating-from-bref.md).
- **Tenant domain targets:** `tenantDomains(target: ...)` validates a hostname distinct from `domain()` and needs
  `domain()` in the same environment (`validation.tenant_domain_requires_domain`). It deploys and is experimental: it was
  run on real AWS once, with an administrator profile and a Route 53 target (deploy, add, activation, requests,
  `remove` without `--force`, `tenants:restore`), but not `remove --force`, Cloudflare or manual-DNS targets, quotas,
  a limited deploy profile or a boundary on the mediator's role (the list is in the configuration reference), so
  prefer staging and tell the user. A deploy refuses before any change:
  a target at a zone apex, without a zone, occupied or unverifiable (`domains.tenant_target_apex`,
  `domains.tenant_target_zone_missing`, `domains.tenant_target_occupied`, `domains.tenant_target_unverified`,
  `domains.tenant_target_proxied`), a changed target while customer domains exist or cannot be counted
  (`domains.tenant_target_changed`, `domains.tenant_target_changed_listing_incomplete`; with none, the target moves),
  a stack it cannot trust
  (`domains.tenant_stack_unusable`) and an update that would replace the distribution or connection group
  (`domains.stack_replacement`, `domains.stack_changes_unreadable`). None of these has an override flag; do not
  retry with `--force` or `--force-dns`. With `dns(false)`, `domains.tenant_manual_cname_missing` names the `CNAME`
  the user must create; deploy again afterwards. See [Tenant domain routing](configuration.md#tenant-domain-routing).
  Limits of v1 to tell the user: `tenantDomains()` exists only in `arco.php` (not `arco.json`, so Go and process apps
  cannot use it) and the only supported client is the `multiapi/arco-laravel` API; the mediator's JSON format is
  internal, so never invoke the function yourself. One target per environment, customer subdomains only (a root
  domain is refused: a `CNAME` cannot sit at an apex), Cloudflare records DNS only, no Anycast static IPs (v2),
  AWS quotas and per-tenant charges apply (links in the configuration reference).
  The deploy also creates the mediator function `<app>-<env>-tenants` and refuses before any change with
  `deploy.tenant_mediator_runtime_missing` or `deploy.tenant_mediator_suffix_list_missing` (the Arco installation is
  incomplete: reinstall it), `deploy.tenant_mediator_not_owned` or
  `deploy.tenant_mediator_untagged` (the function or its role exists for another environment or without Arco's
  tags: tell the user to rename the app or environment, never delete it yourself), `deploy.tenant_mediator_tags_unreadable`
  (the profile lacks the permission the error names) and `deploy.tenant_mediator_draining` (reserved concurrency 0:
  ask the user before running `arco tenants:restore --env=<env>`, the command the error prints).
  `deploy.tenant_mediator_failed` and `deploy.tenant_mediator_missing` are Lambda errors during the update. None has
  an override flag. The app gets `ARCO_TENANT_DOMAINS_FUNCTION` (the mediator's name); the Laravel API
  (`TenantDomains::add`, `status`, `list`, `remove`, `fake()`), its exceptions and the manual `lambda:InvokeFunction`
  statement `role()` needs are in
  [Managing tenant domains from the app](configuration.md#managing-tenant-domains-from-the-app).
  A new customer domain is activated only when the app calls `status` (or `add` again) after the certificate is issued
  (minutes; `active` about 5 minutes later): `pending` with a `reason` (`activating`, `removing`,
  `activation failed: <ErrorName>`) is not an error, and an app that never polls `status` never activates the domain.
  The visitor's address is `$request->ip()`, never `REMOTE_ADDR` (always the link-local `169.254.100.1` on Lambda).
  The viewer's `Authorization` header reaches the app as sent, on customer domains as on `domain()`.
  `remove` disables the mediator first, counts the customer domains and stops with `remove.tenants_need_force` when
  any exist: nothing is deleted. **Never add `--force` on your own to get past `remove.tenants_need_force`:** it
  deletes the user's customers' domains and takes their sites offline for good. Report the `{count}` to the user and
  let them decide; only they may say to run `remove --force`. `--yes` does not authorize it. After any stop of that
  removal the mediator stays disabled (reserved concurrency 0): the message prints the
  `arco tenants:restore --env=<env>` command that restores it, to run only if the user cancels the removal (see
  below); running `remove` again resumes. The other `remove.tenant_*` keys (`foreign`,
  `busy`, `recount`, `delete_timeout`, `unverified`, `listing_incomplete`, `stack_unreadable`, `untagged`,
  `drain_failed`, `drain_unconfirmed`, `failed`) are listed in
  [Removing an environment with tenant domains](configuration.md#removing-an-environment-with-tenant-domains).
  `info --json` and `info --resources --json` have `tenantDomains` (`{distribution, connectionGroup, target, endpoint,
  tenants}`; `tenants` is the number of customer domains, `null` when it could not be established; the key is absent
  without a tenant stack), and `info --resources --json` has a `config` item of kind `tenantDomains` with its `source`
  and `options` `{target}` whenever `tenantDomains()` is configured. A [config layer](config-layer.md) can set the
  target with `settings.tenantDomainTarget` (same merge and conflict rules as any setting; refused in `arco.json`).
  **`arco tenants:restore --env=<env>`** enables the mediator again after a stopped `remove` (ask the user first: it
  changes AWS). It checks, read-only, that `<app>-<env>-tenants`, when it exists, carries this environment's tags and is Arco's
  mediator (`tenants.restore_not_mediator`, `deploy.tenant_mediator_not_owned`,
  `deploy.tenant_mediator_untagged`, `deploy.tenant_mediator_tags_unreadable`: nothing is changed, no `--force`), then
  deletes a reserved concurrency of 0 and reads it back (`tenants.restore_unconfirmed` if it is still there). No
  reserved concurrency is `already_enabled` and any other value `limit_kept` (left alone); no function at all is `nothing_to_restore` (a note, no write); all four exit 0. Options:
  `--env`, `--profile`, `--config-layer=<path>`, `--json` (never asks). `--json` prints one document:
  `{"schema": 1, "outcome": "restored"|"already_enabled"|"limit_kept"|"nothing_to_restore", "app", "environment", "function",
  "reservedConcurrency"}` (`reservedConcurrency` is the limit kept, else `null`), or on a failure (exit 1)
  `{"schema": 1, "outcome": "refused"|"failed", "app", "environment", "function", "error": {"key", "message",
  "params"}}` (`refused`: nothing changed; `failed`: an AWS error or an unconfirmed delete; the three fields are `null`
  when the configuration did not load). It is not a way to cancel a remove that already deleted the function
  (`nothing_to_restore`).
  **Error params you may rely on** (`error.params` in `--json`, only ever added to):
  `domains.tenant_manual_cname_missing` has `{target, endpoint}` (the `CNAME` to create: `<target>` to `<endpoint>`),
  `domains.tenant_target_changed` has `{target, current, tenants}` (the configured target, the one the environment was
  deployed with, and how many customer domains point at it) and `remove.tenants_need_force` has `{count, function, environment}` (the customer domains, the
  mediator, and the environment for `arco tenants:restore --env=`). `deploy.tenant_mediator_draining` and the
  `remove.tenant_*` stops that leave the mediator disabled (`foreign`, `busy`, `recount`, `delete_timeout`,
  `unverified`, `listing_incomplete`, `drain_failed`, `drain_unconfirmed`, `failed`) carry `function` and `environment`
  too. **`remove --force` from a non-interactive caller (`--json`, CI, an agent) is the
  explicit authorization to delete the customer domains:** nothing asks again, so pass it only when the user said so
  for this environment.
- **DNS safety:** `domains.record_read_incomplete` and `domains.zones_read_incomplete` mean Route 53 returned
  incomplete or malformed records or hosted zones. Arco stops instead of making DNS decisions from partial data.
  `domains.dns_change_unconfirmed` means a change may have been submitted but its propagation could not be verified;
  inspect the zone's records before retrying.
  `cloudflare.list_incomplete` means Cloudflare returned an incomplete or malformed listing; Arco stops rather than
  assuming a name is available.
- **`.arco/`** (git-ignored) holds the remembered profile per environment (`.arco/local.php`) and built zips
  (`.arco/build/`).

## Running Arco non-interactively

An agent's shell has no terminal, so Arco treats it as non-interactive (stdin is not a TTY). Pass `-n`
(`--no-interaction`) anyway, so the behaviour does not depend on how the shell is wired. Without a terminal, every
question either takes its default, is answered by a flag, or stops the command:

| Situation | Without a terminal | Flag that answers it |
|---|---|---|
| Several environments in `arco.php` and no `--env` | error `config.choose_environment` | `--env=<env>` (always pass it) |
| No AWS profile resolved | error `aws.no_profile_non_interactive` | `--profile=<name>`, `AWS_PROFILE`, `profile()` in `arco.php`, or `arco profile --env=<env> --set=<name>` |
| First deploy of an environment (function does not exist) | error `deploy.confirm_required` | `--yes` |
| `remove` (typed confirmation) | error `remove.yes_required` | `--yes` |
| `command`, `tinker`, `queue:dlq --redrive` on a protected environment (`production` by default, or `protected()`) | error `protected.needs_yes` | `--yes` |
| Offer to lock the environment to the account after the first deploy | skipped | add `->account('<id>')` by hand |
| `scheduler:set` / `scheduler:remove`: "apply now in AWS?" | only `arco.php` is edited | `--apply` (with `--env`) |
| `init` questions (console, migrations, scheduler, queues, ...) | only what the flags say; prints the `arco ...:add` lines for what it left out | `--console`, `--migrate`, `--scheduler=N`, `--queue=<name>`, ... |
| `domain:add`: where is the DNS? | error naming the flag to pass when the configured place lacks a zone | `--dns-profile=<p>`, `--dns=cloudflare`, `--dns=manual` |
| `storage:rotate-key` | none | runs without a prompt; with `--force` it revokes the old keys at once |
| `secret:set` value | read from stdin | pipe the value in |
| `tenants:restore` | never asks; `--json` writes one document | `--env=<env>`, `--profile=<name>` (as every AWS command) |
| `remove` on an environment with customer domains | `--yes` stops with `remove.tenants_need_force`; `--force` on the command line (also with `--json`) is the explicit authorization and nothing asks again | `--force`, only when the user said so |
| `tinker` shell | not usable | `--execute="<code>"` |

`--yes` answers confirmations only; it never overrides a safety check (that is `--force`), and it never authorizes deleting customer domains (`remove.tenants_need_force`). `--json` on `deploy` and
`remove` implies `--no-interaction`, so a missing `--yes` makes the run end with `outcome: refused`.

Pass `--yes` only when the user asked for that exact action on that environment: it is the confirmation the user
would otherwise give.

## Output, JSON and exit codes

- **Exit codes:** `0` success, `1` failure. Two exceptions: `arco command` exits with the remote command's own exit
  code, and a deploy stopped by a failing deploy command exits with that command's code.
- **`--json`** exists on `info`, `info --resources`, `logs`, `queue:list`, `storage:list`, `storage:rotate-key`, `profile`, `tenants:restore`,
  `deploy` and `remove`. Every document (every line, for the NDJSON ones) starts with `"schema": 1`; within a schema keys are only
  added, never renamed or removed.
  - `info`, `queue:list`, `storage:list`, `profile`, `tenants:restore` print one JSON document (`tenants:restore` puts the
    error in `error.key`/`error.message`/`error.params` next to an `outcome`). On failure `queue:list`, `storage:list`
    and `profile` print `{"schema": 1, "error": "..."}` (`storage:rotate-key` puts `{key, message, params}` in `error`); `info` adds an `error` key when AWS could not be read.
  - `logs --json` prints raw events, one per line.
  - `deploy --json` and `remove --json` print NDJSON on stdout: `step` lines (`key`, `status`: `started`, `done`,
    `warning` or `note`, `params`, `message`), `progress` lines (`key`, `percent`), and exactly one final
    `result` line: `outcome` (`deployed`, `removed`, `refused`, `failed`), `app`, `environment`, `revision`, `url`,
    `domains`, `rolled_back`, `cold_start_ms`, `cold_start_deferred`, `error` (`null` or `{"key", "message"}`),
    `http` (name to `{function, url}`) and `web` (`{mode, function, url}`, `null` for `remove` and `refused`).
    Human text, a failing deploy command's output and PHP warnings go to stderr.
  - `ARCO_DEFER_COLD_START=1` in the shell running `arco deploy` skips the up to 60 s wait for the cold start at
    the end of the deploy: `cold_start_ms` is then `null` and a successful result has `cold_start_deferred`
    (`{"log_group", "since_ms", "stream_prefixes", "filter_pattern"}`) saying where to read it later: in event web
    mode the pattern finds the text `REPORT … Init Duration: N ms` line, otherwise the JSON `platform.initReport`.
    Otherwise it is `null`.
  - `refused` means nothing changed in AWS: fix the cause and run again. `failed` means AWS may have changed: read
    `rolled_back` and check the state (`arco info`) before retrying.
  - A non-zero exit **without** a `result` line is a CLI usage error (unknown option, missing value); stderr says
    which.
  - Full format: [Deploy and remove with `--json`](getting-started.md#deploy-and-remove-with---json).
- Secret values Arco resolved, the Cloudflare token and AWS secret keys are replaced with `[redacted]` in `--json`
  output.

### Validate without AWS

`arco info --env=<env> --json -n` loads `arco.php` in a separate PHP process, validates it, and prints the resolved
settings. Without resolvable AWS credentials it still succeeds and simply has no live status (`url`, `revision` are
`null`); with credentials it also reads the deployed state. An invalid file exits 1 with the validation message
(`{"schema": 1, "error": "..."}`). Deprecations print a warning naming the replacement.

## Commands

Run every command as `vendor/bin/arco <command>` from the project root (where `arco.php` lives). Global options:
`-n` (no interaction), `--lang=en|es`, `-v`/`-vv`/`-vvv`, `-q`, `--no-ansi`.

Flags shared by many commands:

- `-e, --env=<env>`: the environment. Optional only when `arco.php` has exactly one environment.
- `-p, --profile=<profile>`: the AWS profile for this run. Credential order: `--profile` > credentials or
  `AWS_PROFILE` in the process environment > `profile()` in `arco.php` > `.arco/local.php` > (interactive only)
  a prompt. `default` is never used implicitly.
- `--app`: on the `arco.php`-editing commands, change the app level (all environments) instead of `--env`. Pass
  exactly one of `--env` and `--app`.

### Deploy, inspect, remove

| Command | What it does | Options |
|---|---|---|
| `deploy` | Build, upload, run deploy commands, deploy, verify (rollback on failure), then workers, scheduler, domains | `--env`, `--profile`, `-y/--yes` (create a new environment), `--json`, `--package=<zip>` (deploy a prebuilt zip), `--migrate` (add `migrate --force` to this deploy's deploy commands; Laravel only), `--no-deploy-commands` (not with `--migrate`), `--dns-profile=<p>`, `--cloudflare-token=<t>`, `--permissions-boundary=<arn>`, `--config-layer=<path>`, `--force` (dangerous, see ground rules), `--force-dns` (dangerous) |
| `package` | Build the zip only (`.arco/build/arco-<app>-<env>.zip`) | `--env`, `-o/--output=<path>`, `--config-layer=<path>` |
| `info` | Resolved settings with their source, URL, live revision; validation | `--env`, `--profile`, `--json` (with a tenant stack it adds `tenantDomains`; always `http` and `web`; each `storage` entry has `cdn`: `{path, url}` for a storage with `cdn`, `null` otherwise; the text shows `info.storage_cdn`; never key material), `--resources` (every AWS resource tagged for the environment, each with `source` and `options`, plus `variables`, `config` (kinds include `http`), `schedules`, `scheduler` (`{every, paused}` or `null`), `http` and `web`; `tag:GetResources`), `--permissions-boundary=<arn>`, `--config-layer=<path>` |
| `remove` | Delete the web function, endpoint, console, workers, execution role, scheduler rule, network connector and the domain stack, DNS aliases and an Arco-requested certificate (in event web mode also the HTTP API, the warm-up rule and the assets bucket). With `tenantDomains()` it disables the mediator, counts customer domains and deletes them only with `--force`. Keeps queues, buckets, tables, SSM parameters, log groups and the code bucket, except the storage CDN signing key: it deletes the SSM parameter `/arco/<app>/<env>/cdn-key` and the key group `arco-<app>-<env>-cdn` (and its public keys), which Arco created. Fails with `remove.leftovers` when anything else is left; run again to finish | `--env`, `--profile`, `-y/--yes`, `--json`, `--no-wait-interfaces` (keep the execution role instead of waiting for VPC network interfaces), `--dns-profile`, `--cloudflare-token`, `--config-layer=<path>`, `--force` (with `tenantDomains()`, the only way to delete customer domains; otherwise a deprecated spelling of `--yes`; never add it on your own) |
| `logs` | Web, console, worker and HTTP function logs merged | `--env`, `--profile`, `-f/--follow`, `--since=10m` (`30s`, `10m`, `2h`, `1d` or a date; bare numbers are rejected), `--until` (not with `--follow`), `--level=debug\|info\|warning\|error`, `--request=<id>`, `--filter=<text>`, `--source=all\|web\|console\|queues\|http`, `--console`, `--queue=<name>`, `--platform`, `--config-layer=<path>`, `--json` |
| `tenants:restore` | Enable the tenant domains mediator `<app>-<env>-tenants` again after a stopped `remove` (deletes its reserved concurrency of 0 after the ownership checks; AWS) | `--env`, `--profile`, `--config-layer=<path>`, `--json` |
| `profile` | Show or change the remembered profile per environment (`.arco/local.php`) | `--env`, `--set=<profile>`, `--json` (not with `--set`) |

`--follow` never ends by itself: do not run it in a foreground tool call. Use `--since`/`--until` to read a window.

#### Config layer

`--config-layer=<path>` (or `ARCO_CONFIG_LAYER`, the flag wins; empty or blank means the other one) on `deploy`,
`package`, `info`, `remove`, `logs`, `scheduler:pause`, `scheduler:resume` and `tenants:restore` merges a JSON file over `arco.php`, or replaces a missing `arco.php`. It adds queues,
buckets, tables, HTTP functions, variables, domains and settings and never overrides `arco.php`: a different value is
`config.layer_conflict` before any AWS call. Every other command ignores the flag and the variable, so do not expect
`queue:list` or the editing commands to see layer entries. A layer queue, storage or table with `adopt: true` imports
a retained resource of this app and environment. A layer `http` (name to `{routes, timeout, memory, maxInstances, adopt}`; Laravel apps, never `arco.json`) declares an HTTP function; a name `arco.php` declares is a `config.layer_conflict` of kind `http` unless `adopt: true`. `--json` errors carry `error.params` when the key has params
(`config.layer_conflict`: `{kind, name, file}`). Format, merge rules and adoption: [Config layer](config-layer.md).

### Go apps (`arco.json`)

A project with `arco.json` (or, with a config layer and no config file, a `go.mod`) is a
[process app](configuration.md#process-runtime-go). Arco is installed globally (`composer global require
multiapi/arco`), so run `arco`, not `vendor/bin/arco`, and Go must be on `PATH`.

- `deploy`, `package`, `info`, `logs`, `remove`, `resources`, `scheduler:pause`, `scheduler:resume`, `queue:list`,
  `queue:dlq` and `storage:list` work as for PHP, except that `resources` never opens its picker (it prints the plain
  listing, as with `-n`). `info --json` adds `runtime`, `schedules`
  (`[{name, every, expression, route, timeout, rule, paused}]`) and `queues[].route`.
- These 30 commands refuse with `config.process_unsupported_command` (`{command}`) and change nothing: `cache:add`, `cache:remove`, `certificate:remove`, `certificate:set`, `command`, `console:add`, `console:remove`, `domain:add`, `domain:remove`, `failed-jobs:add`, `failed-jobs:remove`, `logs:retention`, `queue:add`, `queue:failed-table`, `queue:remove`, `queue:set`, `scheduler:remove`, `scheduler:set`, `set`, `storage:add`, `storage:cors`, `storage:expire`, `storage:public`, `storage:remove`, `table:add`, `table:remove`, `tinker`, `unset`, `vpc:remove` and `vpc:set`.
  The refusal is text only (exit 1, no `--json` document, because none of them has `--json`); do not parse it. With
  both `arco.php` and `arco.json` the editing commands fail with `config.both_files` instead. Edit `arco.json` by
  hand, then validate with `arco info --env=<env> --json -n`.
- `scheduler:pause` / `scheduler:resume` (both take `--config-layer`) pause or resume all the environment's schedules at
  once (ask first: they change AWS) and print one line per schedule: `scheduler.schedule_paused_now`,
  `scheduler.schedule_resumed_now`, `scheduler.schedule_already_paused` or `scheduler.schedule_already_active`
  (`{schedule, rule}`), then `scheduler.schedules_paused_now` / `scheduler.schedules_resumed_now` (`{environment}`).
  Without schedule rules in AWS: `scheduler.no_schedule_rules` (`{environment}`), exit 1, nothing changed. A deploy
  keeps the paused state.
- Without `environments` in `arco.json`, always pass `--env` (else `config.env_required`).
- Deploy steps for schedules: `deploy.schedule_created`, `deploy.schedule_updated`, `deploy.schedule_deleted`
  (`{schedule, rule}`) and `deploy.schedule_paused` (`{schedule}`, a new schedule that starts paused). The warning
  `deploy.schedules_failed` (`{error}`) means the deploy is live and verified but the rules were not updated: fix the
  permissions and deploy again. A same-named schedule rule of another app or environment, or one without tags, is
  refused with `deploy.not_owned` / `deploy.untagged_resource` before the deploy changes anything; only the user may
  decide to take it over with `deploy --force`.
- `info` (the table) hides the PHP-only rows (`runtime.build`, `runtime.binary`, `runtime.workers`,
  `runtime.maxThreads`, `runtime.threads`, `runtime.mode`, `scheduler`, `consoleTimeout`, `deployCommands`); `--json`
  keeps every key and appends `runtime`, `schedules` and `queues[].route`. `schedules[].paused` is `true` or `false`
  from the rule in AWS, `null` when the rule is not deployed or cannot be read.
- `remove` also deletes the schedule rules (`remove.step_schedule`, `{schedule, rule}`). If the tag scan fails it warns
  `remove.schedule_scan_failed` (`{error}`) and continues: leftover rules keep firing at the removed console function
  until `remove` is run again or they are deleted in EventBridge.

`arco.json` reference: [Process runtime (Go)](configuration.md#arcojson). Keys: `name`, `region`, `runtime`
(`kind`, `language`, `main`, `command`, `healthPath`), `include`, `exclude`, `settings`, `variables`, `permissions`,
`domains`, `queues` (with `route`), `storage`, `tables`, `schedules` (`every`, `route`, `timeout`) and
`environments`. Never put `console`, `scheduler`, `consoleTimeout`, `consoleMemory`, `cache`, `failedJobsTable` or
`deployCommands` in it (`validation.process_unsupported`), nor `tenantDomainTarget` (in `arco.json` itself it is
`config.json_invalid`; from a layer over a Go app it is `validation.process_unsupported`).

### Run code on the console function

Needs `->console()` in `arco.php` and a deploy that created the console function.

| Command | What it does | Options |
|---|---|---|
| `command "<args>"` | Run an artisan command (Laravel) or a PHP script with arguments (plain PHP: `"bin/console app:sync"`) on Lambda. The whole command is **one quoted string**, split without a shell (no pipes or redirects). Prints the output and exits with its exit code | `--env`, `--profile`, `-y/--yes` (protected environments), `--async` (start and return; follow with `logs --source=console`), `--timeout=<s>` (up to `console(timeout:)`, 900 by default) |
| `tinker` | PsySH on your machine, each statement run in Lambda (Laravel only; needs `laravel/tinker` in `require`) | `--env`, `--profile`, `--execute="<code>"` (one statement; exit 1 if it throws), `-y/--yes`, `--force` (deprecated spelling of `--yes`) |

Every command line and tinker statement is written to the console function's log as an audit trail. Do not pass
secrets as arguments.

### Edit `arco.php`

These commands only edit `arco.php` (except where noted) and make no AWS call. Each takes `--env=<env>` or `--app`,
checks the value with the validation rules, lints the result with `php -l` and restores the file if the reload
shows any other change. When a call has a shape it cannot edit safely (values built from variables, the call
written twice, an app built over several statements) it changes nothing, prints the line to write by hand and exits
1. Apply the change with `arco deploy --env=<env>`.

| Command | Writes | Notes |
|---|---|---|
| `init` | a new `arco.php`, `.arco/` in `.gitignore` | `--name`, `--region`, `-e/--env` (repeatable; default `production`), `--force` (overwrite `arco.php`), `--domain` (repeatable), `--dns-profile`, `--dns=manual\|cloudflare`, `--cloudflare-token`, `--console`/`--no-console`, `--migrate`/`--no-migrate`, `--scheduler=N`, `--log-retention=<days>`, `--queue=<name>` (repeatable), `--failed-jobs-table`, `--storage=<name>`, `--cache`. Writes `arco-ssm:` references for secret-like `.env` keys and prints the `secret:set` commands to run |
| `set <key> <value>` / `unset <key>` | `concurrency`, `max-instances`, `rate-limit`, `timeout`, `log-level`, `console-timeout`, `console-memory` | `unset` removes the call so the inherited value applies |
| `console:add` / `console:remove` | `->console()` / `->console(false)` | `console:remove` refuses while a scheduler runs |
| `scheduler:set [N]` / `scheduler:remove` | `->scheduler(N)` (and `->console()`) / scheduler off | N in 1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30, 60; without N it suggests one from the app's schedule. `--apply` (with `--env`, `--profile`) also changes the EventBridge rule in AWS without a deploy |
| `scheduler:pause` / `scheduler:resume` | nothing: **AWS only** | Disable or enable the EventBridge rule now (`--env`, `--profile`, `--config-layer=<path>`); deploys keep a paused rule paused |
| `logs:retention <days\|never>` | `->logRetention(days\|false)` | `--remove` goes back to the 30-day default |
| `queue:add <name>` | `->queue('<name>', ...)` | `--timeout`, `--memory`, `--max-instances`, `--batch-size`, `--tries`, `--no-dlq`, `--fifo`, `--existing=<name\|URL\|ARN>`, `--default` (`--concurrency` is deprecated) |
| `queue:set <name> <option> <value>` | one queue option | `timeout`, `memory`, `max-instances` (`none` clears), `batch-size`, `tries`, `dlq` (`on`/`off`), `default` (`on`/`off`). `fifo` and `existing` cannot change |
| `queue:remove <name>` | drops the queue | The SQS queue and its messages stay in AWS |
| `failed-jobs:add` / `failed-jobs:remove` | `->failedJobsTable()` | `--existing=<table>`; `queue:failed-table` is the deprecated spelling |
| `storage:add <name>` / `storage:remove <name>` | `->storage('<name>', ...)` | `--existing=<bucket>`, `--default`. The bucket and its files stay in AWS |
| `storage:public <name> <prefix>` | public read prefix (`avatars/`) | `--remove` |
| `storage:expire <name> <prefix> <days>` | expiry rule | `--remove` (no days) |
| `storage:cors <name> <origin>...` | CORS origins | `--remove` |
| `cache:add` / `cache:remove` | `->cache()` | `--existing=<table>` |
| `table:add <name>` / `table:remove <name>` | `->table('<name>', ...)` | `--ttl=<attribute>`, `--existing=<name\|ARN>`; `cache` and `failed-jobs` are reserved names |
| `vpc:set` / `vpc:remove` | `->vpc(subnets:, securityGroups:, endpoints:, ipv6:)` / removes it | `--subnet=<id>`, `--security-group=<id>`, `--endpoint=s3\|dynamodb\|s3=vpce-...` (each repeatable), `--ipv6` (outbound IPv6 in dual-stack subnets; leaving it out writes the call without it). **`vpc:set` writes the whole list: it does not merge with the current `vpc()`.** With credentials it checks the subnets with EC2 (not found, more than one VPC) and prints egress warnings; without them it stays offline |
| `certificate:set <arn>` / `certificate:remove` | `->certificate('<arn>')` / removes it | The ARN of an ACM certificate in `us-east-1`. With credentials it warns when the certificate is not issued, expiring, not covering the domains or not found |
| `domain:add <host>...` / `domain:remove <host>...` | `->domain([...])` and `->dns(...)` | `--env` only (no `--app`); `domain:add` takes `--profile`, `--dns-profile`, `--dns=manual\|cloudflare`, `--cloudflare-token` and checks the zone in the place you name |

There is no command for `variables()`, `permissions()`, `runtime()`, `deployCommands()`, `role()`,
`permissionsBoundary()`, `account()` or `exclude()`/`include()`: edit `arco.php` for those, then validate.

### AWS state of queues and storage

| Command | What it does | Options |
|---|---|---|
| `queue:list` | Each queue from AWS: URL, messages waiting and in flight, dead-letter queue and count, worker version | `--env`, `--profile`, `--json` |
| `queue:dlq <name>` | Count and a sample (up to 10) of the dead-letter queue | `--env`, `--profile`, `--redrive` (move the messages back: **changes AWS**), `-y/--yes` |
| `storage:list` | Each storage's bucket, URL and options, and retained buckets no longer in `arco.php` | `--env`, `--profile`, `--json` |
| `storage:rotate-key` | **Changes AWS** (ask first). Issues a new CloudFront signing key for the environment's `cdn` storages: the key group trusts the current and the new key, the SSM parameter `/arco/<app>/<env>/cdn-key` holds the new one, older keys are deleted. Refused for 8 days after the last rotation. `--force` (leaked key): revokes the old keys at once, so warm functions sign broken URLs until they recycle; run `arco deploy --env=<env>` right after (the command warns, in text only: an agent must run `arco deploy` whenever `forced` is `true` in the JSON). No prompt, so it runs without a terminal. `--json` prints `{"schema": 1, "keyPairId", "removed": [key ids], "forced": bool}`; on failure `{"schema": 1, "error": {"key", "message", "params"?}}` | `--env`, `--profile`, `--force`, `--json` |

Failed jobs are the app's, not AWS's: read them with `vendor/bin/arco command "arco:failed-jobs --json" --env=<env> -n`
(`--yes` on a protected environment; one JSON line, `{store, total, queues, jobs}`, the 200 newest with their
exception), and forget them with
`arco:failed-jobs --flush [--queue=<url>]`, which works on DynamoDB where `queue:flush` throws
([Queues](configuration.md#how-it-works)).

### Existing AWS resources

| Command | What it does | Options |
|---|---|---|
| `resources` | Lists the existing subnets, security groups, gateway endpoints, buckets, queues, tables, certificates and Route 53 zones, each with the command that adds it to `arco.php`. Read-only (`List*`, `Describe*`, `Get*`); in a terminal it is a picker, so always pass `--json` | `--env`, `--profile`, `--region`, `--dns-profile`, `--type=<type>` (repeatable: `subnet`, `security-group`, `endpoint`, `bucket`, `queue`, `table`, `certificate`, `zone`), `--all`, `--json`, `--config-layer=<path>` |

`resources --json` prints `{"schema": 1, "account", "region", "environment", "vpc", "types": {...}, "warnings": [...]}`.
`vpc` is the environment's resolved `vpc()`: `{"subnets": [...], "securityGroups": [...], "endpoints": [{"service":
"s3", "id": null}, {"service": "dynamodb", "id": "vpce-..."}], "source": "arco.php"|"cloud"}`, `false` for
`vpc(false)`, or `null` when there is none. An endpoint with `"id": null` is one Arco manages: no item lists it.
Each type is `{"ok": true, "items": [...]}` or `{"ok": false, "error": {"key", "params", "message"}}`: a missing
permission (`resources.permission_denied`, `params.action`) degrades only that type and the exit code stays 0. A
fatal error (no credentials, bad environment) is `{"schema": 1, "error": "<message>"}` with exit 1. The top-level
`warnings` (`[{key, params, message}]`) holds problems that do not stop the listing (`resources.dns_profile_failed`: the DNS profile's zones could not be read). Each item has:

- `id`, `name`, `tags`, `stack`, `arco` (Arco's own marks), `unnamed`, and the fields of its type (`vpc`, `az`, `cidr`,
  `egress`, `service`, `region`, `fifo`, `keys`, `status`, ...).
- `inUse`: `null`, or `{"source": "arco.php"}` (or `"cloud"` for the config layer) when the environment's configuration already uses it.
- `hidden`: shown only with `--all` in the terminal, always present in JSON with `hidden: true`. Hidden are Arco's
  own resources for this app and environment, the gateway endpoints Arco created (tag `arco:managed`; their `apply` is
  `null`: never name one by id, use the service name), Arco's code bucket, `cdk-*` and `aws-sam-cli-*` buckets, buckets
  in other regions and, when other VPCs exist, the default VPC's subnets, security groups and endpoints.
- `warnings`: `[{key, params}]`, e.g. `resources.warning.subnet_no_egress`, `certificate_not_issued`,
  `bucket_region_unknown` (`s3:GetBucketLocation` was refused: the bucket may be in another region), `table_schema`
  (one per use the table's keys do not fit; `params.use` is `generic`, `cache` or `failedJobs`).
  The subnet check treats a `0.0.0.0/0` route to a Transit Gateway or a peering connection as no egress, and
  `endpoint_missing_routes` is only computed when subnets are listed in the same run (not with `--type=endpoint`
  alone).
- `apply`: `{"command": "vpc:set", "args": ["--subnet=subnet-0abc", "--env=staging"]}`, an argv: run it as
  `vendor/bin/arco <command> <args...>` without a shell. `null` for zones (use `domain:add`). A table has one per use,
  keyed `generic` (`table:add`), `cache` (`cache:add`) and `failedJobs` (`failed-jobs:add`); pick the one the user wants
  and read `warnings` (`table_schema`) first. A FIFO queue's `apply` carries `--fifo`.

**One `vpc:set` per environment.** `vpc:set` sets the full list of subnets, security groups and endpoints: it does
not merge with what `arco.php` has. Do not run the `apply` of each subnet, group and endpoint one after the other (the
last would win). Build **one** call per environment from the top-level `vpc` plus the user's picks: every subnet and
security group of `vpc` (`--subnet=<id>`, `--security-group=<id>`), every endpoint of `vpc` (`--endpoint=<service>`
when its `id` is `null`, the endpoint Arco manages, which no item lists; `--endpoint=<service>=<id>` otherwise), then
the `--subnet`, `--security-group` and `--endpoint` args of the picks. Drop something already in use only when the
user asked to. A pick of a service `vpc` already has replaces that endpoint. The same holds for `certificate:set` (it replaces the one certificate). Buckets, queues and
tables are separate entries, so each `apply` can run on its own.

The terminal picker (for the user, not for you) confirms the account, profile and region first and never writes with a
`--region` different from the environment's. Unticking an in-use subnet, security group or endpoint removes it from
`vpc()` (in-use ids it did not list are kept); unticking an in-use bucket, queue, table or certificate writes nothing.
Listing is sequential, one type after another, so a large account takes a moment.

### Secrets

| Command | What it does |
|---|---|
| `secret:set <name>` | Store a value as an SSM SecureString at `/<app>/<env>/<name>` and print the reference to use. Without a terminal the value is read from stdin (trailing newline stripped). `--env`, `--profile` |

```bash
# The user runs this, or you pipe a value that never appears in the transcript:
php artisan key:generate --show | vendor/bin/arco secret:set app-key --env=production -n
```

Then reference it: `->variables(['APP_KEY' => 'arco-ssm:/<app>/production/app-key'])`. Other forms:
`arco-secret:<secret-id>` (Secrets Manager string) and `arco-secret:<secret-id>#<json-key>`. The deploy checks that
every reference exists and is readable before it builds (`deploy.secrets_missing`) and grants the execution role
read access to exactly those. Plain-text values of variables named `*_KEY`, `*_SECRET`, `*_PASSWORD`, `*_TOKEN`
produce the warning `validation.plaintext_secret`: treat it as a bug to fix.

## `arco.php` reference

```php
<?php

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\Runtime;

return App::make('shop')                                    // app name; functions are shop-<env>
    ->region('us-east-1')
    ->runtime(fn (Runtime $r) => $r->php('8.5'))
    ->console()
    ->queue('default')
    ->storage('files')
    ->environment('staging', fn (Environment $env) => $env
        ->variables(['APP_ENV' => 'staging', 'APP_KEY' => 'arco-ssm:/shop/staging/app-key']))
    ->environment('production', fn (Environment $env) => $env
        ->account('123456789012')
        ->domain('shop.example.com')
        ->deployCommands(['migrate --force'])
        ->variables(['APP_ENV' => 'production', 'APP_KEY' => 'arco-ssm:/shop/production/app-key']));
```

Environments are configured inside the `environment()` closure; there is no `Environment::make()`. The file is
loaded in its own PHP process and must `return` the `App`.

**Merge rules.** Scalar settings are replaced level by level. `variables()` and `phpIni()` merge by key.
`permissions()` statements are combined (app first). `domain()` and `deployCommands()` at environment level
replace the app's list. `queue()`, `storage()` and `table()` merge by name (`queue('x', false)` drops an app-level
one on an environment). `cache()`, `failedJobsTable()` and `vpc()` are single settings (`false` turns them off on
an environment).

**Named arguments.** Use named arguments for the options of `queue()`, `storage()`, `table()`, `cache()`,
`failedJobsTable()`, `console()` and `Runtime::workers()`/`binary()` (the 1.x promise covers those names), and write
`vpc(subnets: [...], securityGroups: [...])` as the docs do. Use the positional form for every other method
(`->maxInstances(10)`).

### App level only

| Method | Notes |
|---|---|
| `App::make(string $name)` | Lowercase letters, digits, hyphens, starting with a letter; `<app>-<env>` at most 56 characters; must not end in `-console`, `-resources`, `-scheduler`, `-host` or contain `-queue-`, nor give `<app>-<env>` a `-http-` after a hyphen (`shop-prod-http-x`) |
| `region(string)` | Required. One of `us-east-1`, `us-east-2`, `us-west-2`, `ap-northeast-1`, `eu-west-1`, or `sa-west-1` with `web('event')` (no Lambda Web Functions there). Cannot change for a deployed environment (`deploy.region_changed`): use a new environment name instead |
| `environment(string $name, ?callable $configure)` | Environment names follow the app name rules |
| `exclude(array)` / `include(array)` | Packaging globs anchored at the project root (`docs/**`, `**/*.log`); `.env*` can never be included |

### Environment level only

| Method | Notes |
|---|---|
| `account(string $id)` | 12-digit account lock: every command refuses a profile of another account (`aws.account_mismatch`) |

### App or environment level

| Method | Default | Notes |
|---|---|---|
| `concurrency(int)` | AWS (64) | 1 to 128 requests per instance |
| `timeout(int)` | 30 | Request timeout, 3 to 900 s |
| `maxInstances(int)` | unset | 2 to 10000 running instances |
| `rateLimit(int)` | unset | 100 to 1000 in steps of 100, or 2000 to 10000 in steps of 1000 requests/s |
| `web(string $mode, ?int $memory, int\|false\|null $warm, ?int $requestsPerProcess)` | `'function'` | `'event'`: classic Lambda `<app>-<env>-web` behind an HTTP API (experimental, Laravel only); `memory:` 128 to 10240 (1024), `warm:` 1 to 60 minutes or `false` (5), `requestsPerProcess:` at least 1 (none). Options merge per key. In event mode `timeout()` is 3 to 29 (28), no `auth('iam')`; `tenantDomains()` works (tenant distribution in front of the API, [details](configuration.md#tenant-domains-in-event-web-mode)), with an HTTP API or a REST API. See [Event web mode](configuration.md#event-web-mode) |
| `auth('public'\|'iam')` | `public` | With `domain()` the endpoint is always `IamAuth` (only CloudFront may call it) |
| `logLevel(string)` | `info` | trace, debug, info, warn, error, fatal |
| `variables(array)` | preset defaults | Names starting with `ARCO` (except `ARCO_TELEMETRY_DISABLE`) and Lambda's reserved names are refused. Values may be `arco-ssm:`/`arco-secret:` references |
| `permissions(array)` | `[]` | Extra IAM statements (`Effect`, `Action`/`NotAction`, `Resource`/`NotResource`, optional `Sid` not starting with `Arco`, `Condition`) for the managed execution role; ignored with `role()` |
| `role(string $arn)` | managed role | Your own execution role; then you add every permission Arco would have added |
| `permissionsBoundary(string\|false $arn)` | unset | Boundary on the managed role; overridden by `--permissions-boundary` > `ARCO_PERMISSIONS_BOUNDARY`; not with `role()` |
| `kmsKey(string $arn)` | unset | KMS key for the revision |
| `layers(array $arns)` | none | Lambda layer version ARNs (`arn:aws:lambda:<region>:<account>:layer:<name>:<version>`) on the console, workers, HTTP functions and event mode web function, not on the Web Function; at most 5, app's region, arm64. A call replaces the list; an environment's replaces the app's, `layers([])` clears it. Bref's PHP extension layers do not work (NTS); use language-agnostic extensions. No CLI command and not in the config layer: edit `arco.php`. See [Lambda layers](configuration.md#lambda-layers) |
| `profile(string)` | unset | AWS profile for the environment (else `.arco/local.php`) |
| `console(bool $enabled = true, ?int $timeout = null, ?int $memory = null)` | off | Console function; `timeout:` 3 to 900 (900), `memory:` 128 to 10240 MB (2048). `console(false)` deletes it on the next deploy |
| `deployCommands(array)` | `[]` | Artisan command lines (Laravel: `'migrate --force'`, never `'php artisan migrate'`) or script lines (plain PHP), run on the new console version before traffic moves; needs the console |
| `scheduler(int\|false)` | off | `schedule:run` every N minutes (1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30, 60), UTC clock-aligned; turns the console on |
| `logRetention(int\|false)` | 30 days | Days CloudWatch accepts; `false` = never expire |
| `protected(bool = true)` | on for `production` | Confirmation before `command`, `tinker`, `remove`, `queue:dlq --redrive` (`--yes` answers) |
| `bundleVariables(bool = true)` | off | Variables in one S3 object instead of the Lambda environment (4 KB cap); the fix for a deploy failing with `InvalidParameterValueException` on the environment's size. See [Bundled variables](configuration.md#bundled-variables) |
| `accessLog(bool = true)` | off | One `{"arco":"request","status","method","path","ms","requestId"}` line per HTTP request in the web log, written by the runtime (requests that never reach Laravel included); costs CloudWatch ingest and Logs Insights scanning. See [Access log](configuration.md#access-log) |
| `releaseDatabaseConnections(bool = true)` | off | Sets `ARCO_RELEASE_DB_CONNECTIONS=1`: arco-laravel closes the DB connections after every web request and every queue batch, so Aurora Serverless v2 at 0 ACU can pause while functions stay warm; one connect per request that uses the DB. See [Releasing database connections](configuration.md#releasing-database-connections) |
| `telemetry(bool = true)` | on | Anonymous invocation counts (kind, Arco version, region, count; nothing identifying). `telemetry(false)`, `ARCO_TELEMETRY_DISABLE=1` in the shell running `arco deploy` (CI), or `'ARCO_TELEMETRY_DISABLE' => '1'` in `variables()` turns them off. See [Telemetry](telemetry.md) |
| `queue(string $name, ...)` | none | Named options `timeout` (60; 10 to 900), `memory` (1024), `maxInstances`, `batchSize` (1), `tries` (3), `dlq` (true), `fifo` (false), `existing` (name, URL or ARN), `default`, `recursiveLoop` (`'allow'` for jobs that `release()` or re-dispatch themselves; `'terminate'`; unset leaves AWS's setting), `maintenance` (`'run'` keeps the worker running during `artisan down`; default `'wait'`). `queue('x', false)` drops it |
| `storage(string $name, ...)` | none | Named options `public` (prefixes ending in `/`), `expire` (`['tmp/' => 1]`), `cors` (origins), `existing` (bucket name), `default`. Names `s3`, `public`, `local` are refused |
| `table(string $name, ...)` | none | DynamoDB `PK`/`SK` strings, on demand; named options `ttl` (attribute), `existing`. Read the names from `ARCO_TABLES` |
| `cache(bool = true, ?string $existing = null)` | off | DynamoDB cache table `<app>-<env>-cache`, `CACHE_STORE=dynamodb` |
| `failedJobsTable(bool = true, ?string $existing = null)` | off | DynamoDB failed-jobs table (items expire after about a week) |
| `domain(string\|array)` | none | Up to 10 lowercase hostnames, no wildcards; CloudFront + ACM (us-east-1) + DNS |
| `dns(string\|false)` | Route 53 of the deploy account | `'<profile>'` (Route 53 in another account), `'cloudflare'` (token in `CLOUDFLARE_API_TOKEN`), `false` (Arco prints the records) |
| `certificate(string $arn)` | looked up or requested | Issued ACM certificate in us-east-1 covering every domain |
| `vpc(array\|false $subnets, array $securityGroups = [], array $endpoints = [])` | none | `vpc(subnets: ['subnet-...'], securityGroups: ['sg-...'])`: 1 to 16 subnets, 1 to 5 security groups; `endpoints: ['s3', 'dynamodb']` (or `'s3' => 'vpce-...'` for the user's own endpoint) routes S3/DynamoDB through free gateway endpoints; `vpc(false)` clears an app-level one. See [VPC](#add-a-vpc) |
| `runtime(callable)` | PHP 8.5 | See below |

### Runtime (`->runtime(fn (Runtime $r) => $r->...)`)

| Method | Default | Notes |
|---|---|---|
| `php(string $minor)` | `8.5` | PHP minor; an Arco upgrade never changes the minor |
| `frankenphp(string)` | unset | Restrict to a FrankenPHP version prefix |
| `build(string $id)` | unset | Exact runtime build (`php8.5.11-fp1.13.0-r2`); not with `php()`/`frankenphp()` at the same level |
| `binary(string $frankenphp, ?string $php = null)` | unset | Your own Linux arm64 FrankenPHP binary (and static PHP CLI) |
| `workers(int)` | 4 | Octane workers |
| `maxThreads(int)` | 64 | FrankenPHP `max_threads` (>= workers) |
| `threads(int)` | 8 | FrankenPHP `num_threads` |
| `phpIni(array)` | `[]` | `php.ini` overrides (merged by key) |

### Variables the app sees

Arco sets `ARCO=1`, `ARCO_APP`, `ARCO_ENV` on every function, `ARCO_BUILD=1` during the build, `ARCO_TABLES` with
`table()`, and the Laravel variables of each feature (`QUEUE_CONNECTION=sqs`, `SQS_PREFIX`, `SQS_QUEUE`,
`FILESYSTEM_DISK=s3`, `AWS_BUCKET`, `AWS_URL`, `CACHE_STORE=dynamodb`, `DYNAMODB_CACHE_TABLE`,
`QUEUE_FAILED_DRIVER=dynamodb`) plus the Laravel preset's defaults (`LOG_CHANNEL=stderr`, `SESSION_DRIVER=cookie`,
`LARAVEL_STORAGE_PATH=/tmp/arco/storage`). Your `variables()` win over Arco's, with a note in the deploy output.
Details: [Variables Arco sets](configuration.md#variables-arco-sets).

### What the app needs in `composer.json`

The deploy checks the built package and stops before any change (`deploy.needs_packages`, `build.needs_packages`)
naming the `composer require` to run. In `require`, not `require-dev` (the build runs `composer install --no-dev`):

| Feature | Packages |
|---|---|
| Laravel at all | `laravel/octane`, `multiapi/arco-laravel` (same minor as `multiapi/arco`) |
| `queue()` | `aws/aws-sdk-php`, `multiapi/arco-laravel` 0.5+ |
| `storage()` | `league/flysystem-aws-s3-v3:^3.0`, `aws/aws-sdk-php`, `multiapi/arco-laravel` 0.6+ |
| `cache()`, `table()` | `aws/aws-sdk-php` |
| `failedJobsTable()` | `aws/aws-sdk-php`, `multiapi/arco-laravel` 0.6+ |
| `arco tinker` | `laravel/tinker`, `multiapi/arco-laravel` |
| `web('event')` | `multiapi/arco-laravel:^0.30` |

`multiapi/arco` itself goes in `require-dev`.

## Workflows

### First deploy of a Laravel app

1. Install: `composer require multiapi/arco-laravel laravel/octane` and `composer require --dev multiapi/arco`.
2. Write `arco.php` without questions:
   ```bash
   vendor/bin/arco init -n --name=shop --region=us-east-1 --env=staging --env=production --console --migrate
   ```
   Add `--queue=<name>`, `--storage=<name>`, `--cache`, `--failed-jobs-table`, `--scheduler=N` for what the app uses.
   `init` prints the `arco ...:add` lines for detected features it did not add, the `composer require` line for
   missing packages, and the `secret:set` commands for the `arco-ssm:` references it wrote.
3. Install the packages it names. Validate: `vendor/bin/arco info --env=staging --json -n`.
4. Ask the user which AWS profile deploys each environment; save it with
   `vendor/bin/arco profile --env=staging --set=<profile>` (or pass `--profile`).
5. Have the user store each secret (`vendor/bin/arco secret:set app-key --env=staging`), or pipe generated values as
   in [Secrets](#secrets).
6. With the user's go-ahead, deploy: `vendor/bin/arco deploy --env=staging --yes --json -n`. Read the `result` line;
   `url` is the endpoint. Then production the same way.
7. Suggest locking the environment to its account: `->account('<id>')` (the id is in the `deploy.target` step's
   params).

### First deploy of a Go app

1. Check that `go` and a global `arco` are on `PATH` (`composer global require multiapi/arco`).
2. Write `arco.json` with `name`, `region` and `environments`; add `runtime.main` when the root is not
   `package main` and `cmd/` has several commands, `include` for files the binary reads at run time, and `queues` /
   `schedules` with routes under `/_arco/` that the app serves (`POST`, `2xx` = done).
3. Validate: `arco info --env=staging --json -n`. Build only: `arco package --env=staging`.
4. Profile and secrets as for Laravel (steps 4 and 5 above; `arco secret:set` works the same).
5. With the user's go-ahead: `arco deploy --env=staging --yes --json -n`. The health check is a `GET` of
   `runtime.healthPath` (default `/`), which must answer `2xx`.

### Change a setting or add a feature

```bash
vendor/bin/arco set max-instances 20 --env=production -n
vendor/bin/arco queue:add emails --env=production --timeout=120 -n
vendor/bin/arco storage:add uploads --env=production -n
vendor/bin/arco info --env=production --json -n      # validate
vendor/bin/arco deploy --env=production --json -n    # only when the user asked
```

A new queue, storage or table may need packages (see above) and deploy permissions (see
[AWS permissions](#aws-permissions)).

### Run migrations

- Every deploy: `->deployCommands(['migrate --force'])` (needs `->console()`). One deploy only:
  `arco deploy --migrate`. Deploy commands run before traffic moves; a failure stops the deploy with the previous
  revision still serving and exits with the command's code.
- Arco never rolls migrations back. If verification fails after migrations ran, traffic returns to the old revision
  but the schema stays: write migrations both versions accept (expand, then contract).
- Once, by hand: `vendor/bin/arco command "migrate --force" --env=<env> -n` (add `--yes` on a protected
  environment, only with the user's go-ahead).

### Add a VPC

For an app that must reach RDS, ElastiCache or another private resource:

1. Get from the user the subnet ids (two Availability Zones for production) and a security group allowing the
   egress the app needs (database port, 443). If they do not know them, run `vendor/bin/arco resources --env=<env>
   --type=subnet --type=security-group --type=endpoint --json -n` (confirm the profile first), show the candidates with
   their `warnings` and let the user choose.
2. Make sure the subnets have a **NAT gateway** (or VPC endpoints): a function in a VPC has no internet, and the app
   calls SSM and Secrets Manager (secret references), SQS, S3 and DynamoDB at runtime. For S3 and DynamoDB add
   `endpoints: ['s3', 'dynamodb']`: Arco creates or reuses free gateway endpoints (never deletes one it did not
   create). SSM, Secrets Manager and SQS still need a NAT or interface endpoints the user creates. Arco does not check
   that routing; a missing NAT shows up as timeouts.
3. Make sure the deploy profile has the [VPC permissions](getting-started.md#permissions-for-vpc)
   (`lambda:*NetworkConnector*`, `lambda:PassNetworkConnector`, `iam:PassRole` on `arco-<app>-*-network`,
   `ec2:Describe*` for subnets, security groups, VPCs and network interfaces, `lambda:ListFunctions`; with
   `endpoints`, also `ec2:DescribeRouteTables`, `ec2:DescribeVpcEndpoints`, `ec2:CreateVpcEndpoint`,
   `ec2:ModifyVpcEndpoint`, `ec2:DeleteVpcEndpoints`, `ec2:CreateTags`, `ec2:DeleteTags`).
4. Set `vpc()` with one command (it writes the whole list; include everything, also what is already there), or
   edit `arco.php`:
   ```bash
   vendor/bin/arco vpc:set --env=production --subnet=subnet-0abc1234 --subnet=subnet-0def5678 \
     --security-group=sg-0abc1234 --endpoint=s3 --endpoint=dynamodb -n
   ```
   ```php
   ->environment('production', fn (Environment $env) => $env
       ->vpc(subnets: ['subnet-0abc1234', 'subnet-0def5678'], securityGroups: ['sg-0abc1234'],
           endpoints: ['s3', 'dynamodb']))
   ```
5. Validate, then deploy. The first deploy creates the network connector and waits about 4 minutes. `arco info`
   shows the connector id and state, and the gateway endpoints (`vpc` and `vpc.endpoints` in `--json`).
   If the VPC only has the user's own endpoint and it misses some route tables, a deploy without a terminal (`-n`,
   `--json`, `--yes`) fails with `deploy.endpoint_routes_missing`; the message gives the `aws ec2 modify-vpc-endpoint`
   command and the `endpoints: ['s3' => 'vpce-...']` line. Ask the user which one; never pick for them.
6. To leave the VPC run `vpc:remove` (or remove `vpc()`, or `->vpc(false)` on the environment) and deploy: Arco deletes the connector
   and its operator role after the deploy is verified. It does not wait for Lambda to delete the network interfaces
   (note `deploy.vpc_interfaces_background`, up to about 20 minutes in the background); the next deploys keep the
   execution role's network permissions while one is left (notes `deploy.vpc_access_kept`,
   `deploy.vpc_access_unchecked`). Without `iam:TagRole` the deploy waits for them instead. Arco's gateway endpoints are shared by the environments of the VPC and deleted when the last
   one leaves; route tables are never removed.

With `role()`, the user must add the network interface permissions (`AWSLambdaVPCAccessExecutionRole`) to that
role. Floci skips `vpc()` with the note `deploy.vpc_unsupported_emulator`. Details: [VPC](configuration.md#vpc),
[Gateway endpoints](configuration.md#gateway-endpoints).

### Add a custom domain

```bash
vendor/bin/arco domain:add shop.example.com --env=production -n                   # zone in the deploy account
vendor/bin/arco domain:add shop.example.com --env=production --dns-profile=dns -n  # Route 53 in another account
vendor/bin/arco domain:add shop.example.com --env=production --dns=cloudflare -n   # needs CLOUDFLARE_API_TOKEN
vendor/bin/arco domain:add shop.example.com --env=production --dns=manual -n       # Arco prints the records
```

The deploy then requests or reuses an ACM certificate in us-east-1, creates the CloudFront distribution (several
minutes the first time) and writes the DNS records. It never takes over a live DNS record that points elsewhere: it
stops before creating anything and names it. Replacing it needs `--force-dns`, which is the user's call. Extra
deploy permissions: [Permissions for custom domains](getting-started.md#permissions-for-custom-domains).

### Remove an environment

1. Confirm with the user the environment and the account. `vendor/bin/arco info --env=<env> --resources --json -n`
   lists what is tagged for it.
2. `vendor/bin/arco remove --env=<env> --yes --json -n`.
3. Report what was kept from the `remove.resource_kept` notes: SQS queues (with messages), buckets (with files),
   DynamoDB tables (with items), SSM parameters, log groups and the shared code bucket. Delete those only if the user
   asks, outside Arco.
4. If the result is `failed` with `remove.leftovers`, the warnings before it say why (`error.params.resources` lists
   what is left): fix the cause and run the same command again; it deletes what is left. `--no-wait-interfaces` keeps
   the execution role of a VPC environment instead of waiting up to 20 minutes for its network interfaces (note
   `remove.role_kept_for_interfaces`); run `remove` again later to delete it.
5. Remove the `environment('<env>')` block from `arco.php` if the environment is gone for good.

### Debug a failed deploy

1. Read the `result` line: `error.key` names the cause (see [Errors](#errors-and-how-to-fix-them)); `rolled_back:
   true` means the previous revision serves again.
2. Verification failures print the recent logs. Read more with
   `vendor/bin/arco logs --env=<env> --since=15m --level=error -n` (add `-v` for context and stack traces,
   `--platform` for Lambda's own events, `--source=console` for deploy commands).
3. Typical causes of a failed health check: `APP_KEY` or another secret missing, a database the function cannot
   reach (VPC, security group), a route `/up` that is not 2xx, code that writes into the read-only `/var/task`
   (`config:cache`, `route:cache`, `storage:link`).

### CI

Credentials come from the environment (`aws-actions/configure-aws-credentials`); every command gets `-n`, and
`--yes` where a confirmation is expected:

```bash
vendor/bin/arco deploy --env=production --yes --json -n > deploy.ndjson
vendor/bin/arco command "migrate:status" --env=production --yes -n
```

Build once, deploy later: `arco package --env=production --output=.arco/build/app.zip`, then
`arco deploy --env=production --package=.arco/build/app.zip`. Variables are not in the zip; they come from
`arco.php` at deploy time.

## AWS permissions

Two different identities matter:

- **The deploy profile** (the human's or CI's credentials). The full lists are in
  [Minimal IAM permissions](getting-started.md#minimal-iam-permissions), with additions per feature:
  [queues](getting-started.md#permissions-for-queues),
  [storage and tables](getting-started.md#permissions-for-storage-and-tables),
  [custom domains](getting-started.md#permissions-for-custom-domains), [VPC](getting-started.md#permissions-for-vpc),
  [event web mode](getting-started.md#permissions-for-event-web-mode),
  `lambda:GetLayerVersion` for [`layers()`](configuration.md#lambda-layers)
  and [enforcing a permissions boundary](getting-started.md#enforcing-a-permissions-boundary). In short: Lambda Web
  Function actions, IAM role actions on `role/arco-*`, S3 on `arco-*`, SSM on `parameter/<app>/*`, CloudWatch Logs,
  `sts:GetCallerIdentity`, the console/worker Lambda actions, EventBridge for the scheduler, `tag:GetResources`,
  and CloudFormation on `stack/arco-*` for resources and domains.
- **The execution role** `arco-<app>-<env>` (what the app may do at runtime). Arco writes its policy: logs, the
  queues, buckets and tables in `arco.php`, the referenced secrets, and the VPC network interfaces. Anything else the
  app calls (SES, a bucket not in `arco.php`) goes in `permissions()`.

- **`arco resources`, `vpc:set` and `certificate:set`** use read-only permissions the deploy does not need
  ([Permissions for `arco resources`](getting-started.md#permissions-for-arco-resources)): `ec2:Describe*`
  (subnets, route tables, security groups, VPC endpoints, VPCs), `s3:ListAllMyBuckets`, `s3:GetBucketLocation`,
  `s3:GetBucketTagging`, SQS and DynamoDB list/describe/tag reads, `acm:ListCertificates`,
  `acm:DescribeCertificate`, `route53:ListHostedZones`. They are optional: without one, that type is reported as
  `ok: false` and the rest is listed.

When AWS denies a call, Arco names the operation (`aws.access_denied`). Tell the user which permission to add to
which identity; do not try to work around it.

## Local testing with Floci

Floci is a local AWS emulator. With `AWS_ENDPOINT_URL` set, `deploy`, `info`, `logs`, `command` and `remove` go to it
instead of AWS:

```bash
docker run --rm -d --name floci -p 4566:4566 -e FLOCI_BASE_URL=http://localhost:4566 \
  -v /var/run/docker.sock:/var/run/docker.sock floci/floci:2.7.0
export AWS_ENDPOINT_URL=http://localhost:4566 AWS_ACCESS_KEY_ID=test AWS_SECRET_ACCESS_KEY=test \
  AWS_REGION=us-east-1 AWS_CONFIG_FILE=/dev/null AWS_SHARED_CREDENTIALS_FILE=/dev/null
vendor/bin/arco deploy --env=local --yes -n
```

- Use a dedicated environment without `account()` (Floci's account is `000000000000`), with literal test values
  instead of `arco-ssm:` references.
- `AWS_CONFIG_FILE=/dev/null` and `AWS_SHARED_CREDENTIALS_FILE=/dev/null` keep real profiles out of reach; do not set
  `AWS_PROFILE`. The deploy prints `deploy.endpoint_override` naming the endpoint: if you see it in a shell meant
  for real AWS, stop and unset `AWS_ENDPOINT_URL`.
- Floci does not enforce IAM like AWS, has no VPC, no CloudFront endpoint protection, no `auth('iam')` verification,
  no Cloudflare and no real DNS or TLS. A deploy that works there can still fail on AWS.
- `arco info` prints the local URL (`http://<id>.001.lambda-web.<region>.localhost:4566`).

Details: [Try your app locally with Floci](local-floci.md).

## Errors and how to fix them

`error.key` in `--json` (and the message without it) names the problem. Keys are stable within 1.x; messages are
not. The most common ones:

### Configuration and validation

| Key | Cause | Fix |
|---|---|---|
| `config.not_found` | No `arco.php` in the current directory | Run from the project root, or `arco init` |
| `config.failed`, `config.invalid_return` | `arco.php` threw, or does not return the `App` | Fix the PHP error shown; end the file with `return App::make(...)...;` |
| `config.choose_environment` | Several environments and no `--env` | Pass `--env=<env>` |
| `config.unknown_environment` | `--env` names no environment | Use one of the names listed |
| `config.layer_not_found` | `--config-layer` or `ARCO_CONFIG_LAYER` points to a file that is not there | Fix the path |
| `config.layer_schema`, `config.layer_invalid` | The layer has no `schema: 1`, or an unknown key, a wrong type or bad JSON (`path` is a JSON pointer) | Fix the layer at `path` ([Config layer](config-layer.md)) |
| `config.layer_missing` | No `arco.php` and the layer lacks `name` or `region` | Add the key to the layer |
| `config.layer_environment` | `--env` is not the layer's environment | Drop `--env` or use the layer's |
| `config.layer_conflict` | The layer sets differently something `arco.php` or `arco.json` sets (`kind`: `name`, `region`, `setting`, `variable`, `queue`, `storage`, `table`, `schedule`, `http`) | Remove it from one of them; every conflict is listed |
| `config.both_files` | `arco.php` and `arco.json` at the project root | Keep one: `arco.php` for PHP apps, `arco.json` for Go apps. Ask the user which |
| `config.json_invalid` | `arco.json` has bad JSON, an unknown key or a wrong type (`pointer` is a JSON pointer) | Fix `arco.json` at `pointer` ([`arco.json`](configuration.md#arcojson)) |
| `config.json_missing` | Neither `arco.json` nor the layer sets `name` or `region` | Add the key to `arco.json` |
| `config.json_runtime_missing`, `config.json_php_runtime` | `arco.json` without `runtime` and no `go.mod`; or `runtime.kind: "php"` | Add `"runtime": {"language": "go"}` (and a `go.mod`); PHP apps use `arco.php` |
| `config.env_required` | `arco.json` declares no environments and there is no `--env` | Pass `--env=<env>` |
| `validation.process_unsupported` | A PHP-only setting (`console`, `scheduler`, `cache`, `failedJobsTable`, `deployCommands`, ...) in a Go app, `key` names it | Remove it from `arco.json` or the layer |
| `validation.process_main_flag`, `validation.process_main`, `validation.process_command`, `validation.process_language`, `validation.route`, `validation.health_path_internal` | Bad `runtime` value, a route or `healthPath` that is not a plain path (see [Route paths](configuration.md#route-paths)), or a `healthPath` under `/_arco/` | Fix the value the message names |
| `validation.schedule_name`, `validation.schedule_every`, `validation.schedule_timeout` | Bad schedule name, `every` (`5m`, `1h`, `1d` or 5-field cron in UTC) or `timeout` (1 to 900) | Fix the schedule |
| `validation.queue_variable_collision` | Two queue names give the same `ARCO_QUEUE_<NAME>_URL` | Rename one queue |
| `validation.queue_route_php`, `validation.schedules_php` | A queue `route` or `schedules` in a PHP app | Remove them; PHP apps use `scheduler()` |
| `config.layer_adopt_waiting` (note) | A layer `adopt: true` entry waits because `arco.php` or `arco.json` (`file`) still declares the name | Remove the name from that file |
| `config.removed_*`, `config.changed_*` | API removed or renamed in 0.9 | Apply the replacement the message gives ([Upgrading](upgrading.md)) |
| `validation.region_http` | `http()` functions in `sa-west-1`, which has no Lambda function URLs | Remove the `http()` functions (their routes go back to the web) or pick another region |
| `validation.region_http_api` | `web('event')` with the default HTTP API in `sa-west-1`, which has no API Gateway HTTP APIs | Use `->web('event', api: 'rest')` |
| `config.web_api_invalid` | `web(api:)` is not `'http'` or `'rest'` | Use one of the two |
| `validation.region_event_only` | `region('sa-west-1')` (no Lambda Web Functions there) with the web in `function` mode | Add `->web('event')` (Laravel apps only), or pick a Web Functions region |
| `validation.*` | A value out of range or a bad name (`validation.region`, `validation.timeout`, `validation.queue_name`, `validation.bucket_name_length`, `validation.vpc_id`, ...) | The message names the rule; fix the value in `arco.php`. Name length errors need a shorter app, environment or resource name |
| `validation.reserved_arco_variable` | A variable named `ARCO*` (other than `ARCO_TELEMETRY_DISABLE`) | Rename it |
| `validation.plaintext_secret` (warning) | A secret-looking variable holds plain text | Move it to `arco secret:set` and an `arco-ssm:` reference |
| `validation.scheduler_needs_console` | `scheduler()` with `console(false)` | Remove one of them |
| `validation.layer_arn`, `validation.layer_region`, `validation.layer_duplicate`, `validation.layers_too_many` | A `layers()` entry that is not a layer version ARN (version missing), is in another region, a second version of one layer, or more than 5 | Fix the list; use the layer's ARN published in the app's region |
| `validation.layers_not_on_web_function` (warning) | `layers()` with the web in `function` mode: the Web Function takes no layers | Nothing to do if the console, workers and HTTP functions are what needs them; ask the user before switching to `web('event')` |
| `validation.boundary_with_custom_role` | `permissionsBoundary()` (or the flag/variable) with `role()` | Drop one; put the boundary on the custom role in IAM |
| `config.web_mode_invalid`, `config.web_memory`, `config.web_warm`, `config.web_requests_per_process` | A `web()` value out of range | Fix the value the message names |
| `config.web_event_timeout`, `config.web_event_auth`, `config.web_event_http_via_domain`, `config.web_event_requires_laravel` | `web('event')` with `timeout()` over 29, `auth('iam')`, an `http(via: 'domain')` function, or in a process app (`config.web_event_tenant_domains` is no longer raised: `tenantDomains()` works in event mode) | Lower the timeout, drop the setting, or keep `web('function')` |
| `config.web_event_name_collision` | Event mode's `<app>-<env>-web` would be the function of another environment named `<env>-web` | Rename that environment or keep `web('function')`; ask the user |
| `config.web_event_ignored` (warning) | `concurrency()` in event mode | Nothing to do, or remove it |
| `binary.unknown_php`, `binary.unknown_build`, `binary.build_and_version` | Runtime selection this Arco version does not know, or `build()` mixed with `php()` | Use a PHP minor or build the message lists; upgrade Arco for newer ones |

### Credentials and accounts

| Key | Cause | Fix |
|---|---|---|
| `aws.no_profile_non_interactive` | No profile resolved without a terminal | Ask the user; pass `--profile` or run `arco profile --env=<env> --set=<p>` |
| `aws.credentials_expired`, `aws.credentials_expired_generic` | Expired SSO or keys | The message gives the command (`aws sso login --profile <p>`): the user must run it |
| `aws.account_mismatch` | The profile points to another account than `account()` | Wrong profile: ask the user. Never edit `account()` to make it pass |
| `aws.access_denied` | The deploy profile lacks an action | Report the operation named to the user; see [AWS permissions](#aws-permissions) |

### Confirmations

| Key | Fix |
|---|---|
| `deploy.confirm_required` | First deploy of the environment: re-run with `--yes` once the user confirmed creating it |
| `remove.yes_required` | Re-run with `--yes` once the user confirmed the removal |
| `protected.needs_yes` | Protected environment: `--yes` once the user confirmed that action there |

### Ownership and guards (nothing was changed)

| Key | Cause | Fix |
|---|---|---|
| `deploy.not_owned`, `ownership.not_owned`, `remove.not_owned` | A resource with Arco's name is tagged for another app or environment (`shop-eu`/`prod` and `shop`/`eu-prod` share names) | Rename the app or environment. Only the user may decide to use `--force` |
| `deploy.untagged_resource`, `ownership.untagged_resource`, `remove.untagged_resource` | A resource with Arco's name but no Arco tags | Same: rename, or the user confirms it is theirs and deploys with `--force` |
| `deploy.tags_unreadable`, `ownership.tags_unreadable`, `remove.tags_unreadable` | The profile cannot read tags | Allow the action named (`lambda:ListTags`, `events:ListTagsForResource`, ...) |
| `deploy.region_changed` | `region()` changed for a deployed environment | Restore the region, or deploy under a new environment name |
| `stack.not_ours` | A CloudFormation stack with Arco's name not tagged for this environment | Rename or remove that stack, or change the app/environment name |
| `remove.tenants_need_force` | `remove` found customer domains (tenants) of `tenantDomains()`; nothing was deleted and the mediator stays disabled | Ask the user. Only with their explicit go-ahead, `remove --force`; never on your own. To keep the environment instead: `arco tenants:restore --env=<env>` |
| `deploy.web_name_taken` | A Web Function named `<app>-<env>-web` (not another environment's) blocks event mode's function; refused even with `--force` | Ask the user to delete it if unused, or rename the app or environment |
| `deploy.web_assets_not_owned`, `remove.web_assets_not_owned` | The assets bucket name exists without this environment's `arco:managed=web-assets` tags, or in another account | Rename the app or environment, or the user removes that bucket. Never delete it yourself |
| `deploy.web_switch_domain_left` | Switching to event mode while `domain()` left `arco.php` but its stack still serves the Web Function | Deploy the switch with `domain()` still set, or keep `web('function')` until `arco remove` deletes the stack |
| `deploy.network_foreign` | A network connector named `<app>-<env>` with another operator role (refused even with `--force`) | Remove or rename it, or change the app/environment name |

### Build and package

| Key | Cause | Fix |
|---|---|---|
| `build.needs_packages`, `laravel.octane_missing` | The preset needs packages `composer.json` does not require | Run the `composer require` given |
| `deploy.needs_packages` | Features in `arco.php` need packages missing from the built package | Run the `composer require` given (in `require`, not `require-dev`) |
| `build.command_failed` | `composer install --no-dev` or a preset build command failed | Read the output; reproduce locally (`composer install --no-dev`, `php artisan event:cache`) |
| `build.go_missing` | No `go` on `PATH` | Install Go, or ask the user to |
| `runtime.main_required` | Arco cannot tell which Go package to build | Set `runtime.main` in `arco.json` (`"./cmd/api"`) |
| `deploy.process_package_too_large` | A Go app with queues or schedules unzips to more than 250 MB | Fewer `include` files or a smaller binary |
| `package.too_large` | Unzipped package over 512 MB | `->exclude([...])` what the app does not need at runtime (the message lists the largest directories) |
| `deploy.workers_package_too_large`, `deploy.console_skipped_size` (warning) | Console/worker package over Lambda's 250 MB | `->exclude([...])` large folders |
| `package.not_arco`, `package.wrong_target`, `package.wrong_preset`, `package.corrupt` | `--package` zip unusable for this target | Rebuild with `arco package --env=<env>` |

### Deploy

| Key | Cause | Fix |
|---|---|---|
| `deploy.secrets_missing` | An `arco-ssm:`/`arco-secret:` reference does not exist or is unreadable | Have the user run `arco secret:set <name> --env=<env>`, or fix the reference |
| `deploy.command_failed` | A deploy command exited non-zero; traffic did not move | Read its output (stderr), fix, deploy again |
| `deploy.layer_not_found`, `deploy.layer_denied`, `deploy.layer_architecture`, `deploy.layers_too_large` | A `layers()` version does not exist, the profile may not read it (`lambda:GetLayerVersion`; another account's layer also needs its owner's grant, `account` names it), it is not built for arm64, or the console package plus the layers' zipped size is over 250 MB. Nothing was changed | Fix the ARN or version, add the permission (ask the user), use the arm64 build, or drop a layer |
| `deploy.layer_no_architecture` (warning step) | A layer that does not list its architectures | Make sure it is built for arm64 or holds no binaries |
| `deploy.migrate_conflict`, `deploy.migrate_laravel_only` | `--migrate` with `--no-deploy-commands`, or not Laravel | Drop one flag; use `deployCommands()` for other apps |
| `console.disabled` | `command`, `tinker` or deploy commands with the console off | `arco console:add --env=<env>`, then deploy |
| `console.not_deployed` | Console on but not deployed yet | `arco deploy --env=<env>` first |
| `deploy.verify_failed` (`rolled_back: true`) | The new revision failed its health check | See [Debug a failed deploy](#debug-a-failed-deploy) |
| `deploy.verify_iam_no_report` | `auth('iam')` without a domain: no init report in time | Check the logs; Floci never writes it |
| `deploy.verify_signed_forbidden` | With `domain()`, the signed `/up` probe got 403 | Allow `lambda:InvokeWebFunctionEndpoint` in the deploy profile |
| `deploy.runtime_kind_changed` | The environment was deployed as the other kind of app (PHP or Go): `function` runs `runtime` | Nothing changed. Only with the user's go-ahead: `arco remove --env=<env>`, then deploy (queues, buckets and tables stay) |
| `deploy.queue_retained`, `deploy.queue_dlq_retained`, `deploy.storage_retained`, `deploy.table_retained`, `deploy.generic_table_retained` | A kept queue, bucket or table already has the name | Attach it with the `existing:` line the message prints, or choose another name. Do not delete the kept resource without the user |
| `deploy.import_failed` | CloudFormation could not import a retained resource adopted with a layer's `adopt: true`; it rolled the import back and the resource is untouched | Read the reason, fix it, deploy again. Reason `cloudformation:GetTemplate`: refused before any change because the running template cannot be read; allow it. Steps `deploy.step_import` (`deploy.step_import_one` for one resource), `deploy.queue_adopted`, `deploy.queue_dlq_adopted` (an imported dead-letter queue, after its queue's step), `deploy.storage_adopted` and `deploy.generic_table_adopted` are the import's progress, not errors |
| `deploy.queue_replaced`, `deploy.resource_replaced` | A change CloudFormation would do by replacement (FIFO on/off, ...) | Undo it; add a new queue or resource under another name |
| `deploy.bucket_taken` | S3 bucket name taken in another account or region (or missing `s3:ListBucket`) | Shorter/other storage name, or allow `s3:ListBucket` |
| `deploy.public_blocked`, `deploy.public_policy_denied` | Account-level S3 Block Public Access refuses public prefixes | The user turns off `BlockPublicPolicy` for the account, or drop `public:` |
| `deploy.lookup_denied` | Cannot check whether a resource exists | Allow the permission named |
| `stack.failed`, `stack.not_updatable`, `domains.stack_failed`, `domains.stack_not_updatable` | CloudFormation stack failed or stuck (`UPDATE_ROLLBACK_FAILED`) | Read the reason; a stuck stack needs "Continue update rollback" in the console (the user's call) |
| `domains.certificate_*` | `certificate()` missing, not issued, unsupported, or validation failed | Fix the ARN, or check validation and CAA records |
| `cloudflare.token_missing`, `cloudflare.token_rejected`, `cloudflare.zone_missing` | `dns('cloudflare')` without a usable token or zone | The user sets `CLOUDFLARE_API_TOKEN` (Zone → DNS → Edit, Zone → Zone → Read) |
| `deploy.network_failed` | The VPC connector ended `FAILED` (bad subnet or security group, no free IPs) | Fix `vpc()` and deploy again |
| `deploy.network_timeout` | The connector was not ready in time | Deploy again once it settles |
| `deploy.endpoint_routes_missing` | Only the user's own S3/DynamoDB gateway endpoint exists and it misses route tables; no terminal to ask | Show the user both fixes from the message (the `aws ec2 modify-vpc-endpoint` command, or naming the endpoint in `vpc()`); let them choose |
| `deploy.endpoint_not_found`, `_wrong_type`, `_wrong_service`, `_wrong_vpc`, `_vpc_mixed` | A `vpce-...` in `endpoints` is not a gateway endpoint for that service in the subnets' VPC, or the subnets span VPCs | Fix the id (or use the service name to let Arco manage it), or use subnets of one VPC |
| `deploy.endpoint_conflict`, `deploy.endpoint_timeout` | Another deploy changed the endpoint at the same time, or it was not available in time | Deploy again |
| `deploy.endpoint_tag_limit` | About 47 environments already share the endpoint (EC2's 50-tag limit) | Remove stale `arco:uses:*` tags, or name another endpoint |
| `deploy.web_check_failed`, `deploy.web_check_failed_first` | Event mode: the new version of `<app>-<env>-web` did not answer the boot check; nothing public changed | `arco logs --source web`, fix the app, deploy again |
| `deploy.web_package_too_large` | Event mode runs the console package, over Lambda's 250 MB | `->exclude([...])` large folders, or `web('function')` |
| `deploy.web_assets_too_many_paths` | More top-level entries in `public/` than CloudFront behaviors (`{count, max}`, 75; an `http(via: 'domain')` overflow is `config.http_via_domain_too_many_routes`) | Move top-level files of `public/` into a directory |
| `deploy.web_assets_remove_stuck`, `remove.web_assets_remove_stuck` | The assets bucket could not be emptied (object lock or a deny policy) | The user checks the bucket; run again |
| `deploy.web_missing`, `deploy.web_update_failed` | The event function disappeared or Lambda refused the update (`{function, reason}`) | Read the reason; deploy again |
| `deploy.boundary_denied` | IAM denied a role write under a permissions boundary | The boundary passed must be exactly the one the account requires; ask the account owner |

Warnings whose message starts with "The deploy is live and verified" (`deploy.scheduler_failed`,
`deploy.worker_failed`, `deploy.log_retention_failed`, ...) mean the web revision is fine but a follow-up step
failed, usually for a missing permission the message names.

### Other commands

| Key | Fix |
|---|---|
| `command.empty`, `command.invalid` | Give the command as one quoted string with balanced quotes |
| `command.invalid_timeout` | `--timeout` from 1 to the console timeout |
| `tinker.laravel_only`, `tinker.psysh_missing` | Tinker needs Laravel with `laravel/tinker` in `require` |
| `logs.invalid_time`, `logs.until_with_follow`, `logs.invalid_source`, `logs.source_conflict`, `logs.invalid_level` | Use `30s`/`10m`/`2h`/`1d` or a date; no `--until` with `--follow`; one of `--source`, `--console`, `--queue` |
| `queue.unknown`, `queue.option_fixed`, `queue.unknown_option` | Use a queue name from `arco.php`; `fifo` and `existing` cannot change |
| `queue.dlq_missing` | Deploy first |
| `scheduler.no_schedule_rules` | `scheduler:pause`/`resume` in a Go app found no schedule rule for the environment: add `schedules` to `arco.json` and deploy |
| `tenants.restore_not_mediator`, `tenants.restore_unconfirmed` | `tenants:restore`: the function is tagged for the environment but is not Arco's mediator; or the delete did not take effect (run again) |
| `scheduler.no_rule`, `scheduler.apply_needs_env`, `scheduler.apply_needs_deploy` | `scheduler:set` and deploy first; `--apply` needs `--env` |
| `editor.lint_failed`, `editor.verify_failed` | The edit was refused and `arco.php` restored: make the change by hand with the line printed |
| `config.process_unsupported_command` | The command (`command`) is PHP-only or edits `arco.php`, and this is a Go app: edit `arco.json` by hand. Text only, no `--json` |
| `remove.nothing` | Nothing `remove` deletes is left for the environment; nothing to do |
| `remove.leftovers` | `remove` finished but `{resources}` are still in AWS (the warnings before it say why) | Fix the cause, then run `arco remove` again: it finishes the job |
| `error.unexpected` | An unexpected exception (`message` has it); report it with the command and Arco version (`vendor/bin/arco --version`) |

## Using this page as a Claude Code skill

Arco ships a skill that points Claude Code at this page. Copy it into the project:

```bash
mkdir -p .claude/skills && cp -R vendor/multiapi/arco/skills/arco .claude/skills/
```

`.claude/` is never packaged into the deploy. Other agents can read `vendor/multiapi/arco/llms.txt`, which links to
these docs.

