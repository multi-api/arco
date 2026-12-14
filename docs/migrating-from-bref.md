# Migrating from Bref

This guide moves a Laravel app deployed with [Bref](https://bref.sh) and the Serverless Framework (often with the
Lift plugin) to Arco, keeping its data and its domain. It is written for the common setup: a web function that API
Gateway's HTTP API invokes, kept warm by a scheduled ping, with CloudFront and your domain in front, plus an `artisan`
function, a queue, a bucket and DynamoDB tables.

Arco's [event web mode](configuration.md#event-web-mode) serves the web the same way: a classic Lambda function
behind an HTTP API, warmed by a ping, with CloudFront in front. It is **experimental** and has not yet been run end to
end on real AWS: migrate a staging stage first.

Arco creates its own function, API, distribution and bucket for static files; it does not adopt the Serverless
stack's API, distribution or Lift constructs. Your data (bucket, tables, the queue if you want) stays where it is and
Arco points at it with `existing:`. The steps:

1. [Map `serverless.yml` to `arco.php`](#1-map-serverlessyml-to-arcophp).
2. [Keep the data](#2-keep-the-data) when the Bref stack goes, before anything else.
3. [Deploy Arco without the domain](#3-deploy-arco-without-the-domain) and test it.
4. [Move the domain](#4-move-the-domain), with a short downtime or, by hand, without one.
5. [Remove the Bref stack](#5-remove-the-bref-stack).

[Differences to expect](#differences-to-expect) lists what behaves differently once the app runs on Arco.

Do you need event mode at all? Arco's default, the Lambda Web Function, streams responses, has no 6 MB or 30-second
limit and needs no API Gateway. Event mode is for teams that want to keep paying per request, as they did with Bref:
compare both with your traffic ([When to use it](configuration.md#when-to-use-it-1)).

## Before you start

- Install Arco and run `arco init` as in [Getting started](getting-started.md). The Laravel preset needs
  `laravel/octane` and `multiapi/arco-laravel` in `require`; event mode needs `multiapi/arco-laravel` `^0.30`.
- Do the Arco work on a branch without Bref's packages (`composer remove bref/bref bref/laravel-bridge`, and the
  extra layers' packages), so the Bref bridge's service provider is not part of the Arco deploy. Run the Serverless
  deploys of the steps below from the branch you deploy Bref from today, which still has them.
- Give the deploy profile the permissions of [Minimal IAM permissions](getting-started.md#minimal-iam-permissions),
  [event web mode](getting-started.md#permissions-for-event-web-mode) and the features you use (queues, storage,
  custom domains).

## 1. Map `serverless.yml` to `arco.php`

A typical `serverless.yml` of this kind, shortened:

```yaml
service: shop
provider:
  name: aws
  region: us-east-1
  stage: prod
  environment:
    APP_ENV: production
    APP_KEY: bref-ssm:/shop/prod/app-key
    SESSION_DRIVER: database

functions:
  web:
    handler: Bref\LaravelBridge\Http\OctaneHandler
    runtime: php-85
    memorySize: 1024
    timeout: 28
    environment:
      BREF_LOOP_MAX: 250
      BREF_BINARY_RESPONSES: 1
      OCTANE_PERSIST_DATABASE_SESSIONS: 1
    events:
      - httpApi: '*'
      - schedule: { rate: rate(5 minutes), input: { warmer: true } }
  artisan:
    handler: artisan
    runtime: php-85-console
    timeout: 720
    events:
      - schedule: { rate: rate(1 minute), input: '"schedule:run"' }

constructs:
  website:
    type: server-side-website
    domain: [shop.example.com, www.shop.example.com]
    certificate: arn:aws:acm:us-east-1:111111111111:certificate/abcd-1234
    assets:
      '/build/*': public/build
      '/favicon.ico': public/favicon.ico
  jobs:
    type: queue
    worker:
      handler: Bref\LaravelBridge\Queue\QueueHandler
      runtime: php-85
      timeout: 120

resources:
  Resources:
    Files: { Type: AWS::S3::Bucket }
    Cache: { Type: AWS::DynamoDB::Table }
```

The same app in `arco.php`:

```php
<?php

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\Runtime;

return App::make('shop')
    ->region('us-east-1')
    ->runtime(fn (Runtime $r) => $r->php('8.5'))
    ->environment('production', fn (Environment $env) => $env
        ->web('event', memory: 1024, warm: 5, requestsPerProcess: 250)
        ->timeout(28)
        ->console(timeout: 720)
        ->queue('jobs', timeout: 120)                       // or existing: '<the Lift queue name>'
        ->storage('files', existing: 'shop-prod-files-1a2b3c4d')
        ->cache(existing: 'shop-prod-cache-5e6f7a8b')
        ->variables([
            'APP_ENV' => 'production',
            'APP_KEY' => 'arco-ssm:/shop/prod/app-key',
            'SESSION_DRIVER' => 'database',
        ]));
```

`domain()` and `scheduler()` are added later, at the cutover (steps 3 and 4). Setting by setting:

| `serverless.yml` | `arco.php` |
|---|---|
| `service` and `stage` | `App::make('<app>')` and `environment('<env>')`. Arco's names are `<app>-<env>-...` and its resources are new |
| `provider.region` | `region()` (one region per app) |
| A web function with `events: - httpApi` (the Octane handler, or PHP-FPM with `public/index.php`) | `web('event')` |
| `timeout` of the web function | `timeout()`, at most 29 (28 when not set) |
| `memorySize` of the web function | `web('event', memory: ...)` |
| `BREF_LOOP_MAX` | `web('event', requestsPerProcess: ...)` |
| The warmer `schedule` (`input: {warmer: true}`) or a warm-up plugin | `web('event', warm: <minutes>)`, 5 by default; `warm: false` for none. Arco's ping is its own (`{"arco": "warm"}`) |
| `reservedConcurrency` of the web function | `maxInstances()` |
| The `artisan` function | `console(timeout: ..., memory: ...)`; `arco command "<command>"` replaces `serverless bref:cli` |
| A `schedule:run` schedule | `scheduler(1)` (every N minutes, aligned to the UTC clock) |
| A Lift `queue` and its worker | `queue('<name>', timeout: ...)`, or `existing: '<queue name>'` to keep the queue (see [step 2](#2-keep-the-data)). Arco sets `QUEUE_CONNECTION` and `SQS_*` |
| A DynamoDB cache table | `cache(existing: '<table>')`: Arco sets `CACHE_STORE` and `DYNAMODB_CACHE_TABLE`; the attribute names in `config/cache.php` must match the table (Bref's docs use `id` and `ttl`, Laravel's default is `key` and `expires_at`) |
| A DynamoDB failed-jobs table | `failedJobsTable(existing: '<table>')`, which needs Laravel's layout (`application` + `uuid`) |
| An S3 bucket | `storage('<name>', existing: '<bucket>')`. Arco sets `FILESYSTEM_DISK` and `AWS_BUCKET` and never changes an existing bucket: its CORS and lifecycle rules stay as they are |
| `bref-ssm:/path` or `${ssm:/path}` in a variable | `arco-ssm:/path`, the same parameter, read when the function starts ([Secrets](getting-started.md#secrets)) |
| Other `provider.environment` values | `variables()`. Drop the ones Arco sets for you (queue, cache, storage variables) |
| `BREF_BINARY_RESPONSES`, `OCTANE_PERSIST_DATABASE_SESSIONS`, `LOG_STDERR_FORMATTER` and other `BREF_*` variables | Drop them: binary responses are detected per response, the database connection stays open between requests (`releaseDatabaseConnections()` closes it after each one), and logs already go to CloudWatch |
| Lift `server-side-website` `domain` and `certificate` | `domain([...])` and `certificate('<arn>')` ([step 4](#4-move-the-domain)) |
| Lift `assets` | Nothing: with `domain()` Arco uploads all of `public/` to its own bucket behind the same distribution |
| Extra layers (`gd`, `imagick`, ...) | Bref's PHP extension layers are built for Bref's NTS PHP and do not load in Arco's ZTS PHP. The runtime build has a fixed set of extensions; check yours with `arco tinker --execute="dump(extension_loaded('gd'))"` after the first deploy, and use `binary()` with your own build for one it lacks ([Runtime options](configuration.md#runtime-options)) |
| Other layers (`layers:` in `serverless.yml`: Datadog, Sentry, ...) | `->layers([...])` in `arco.php`, for layers that do not depend on the PHP build (Lambda extensions, `arm64` files); on the console, workers, HTTP functions and the event mode web function, not on the Web Function ([Lambda layers](configuration.md#lambda-layers)) |
| `vpc` (`subnetIds`, `securityGroupIds`) | `vpc(subnets: [...], securityGroups: [...])` |
| `iam.role.statements` | `permissions([...])` |
| `package.patterns` | `exclude([...])` / `include([...])` |
| `logRetentionInDays` | `logRetention()` |

`arco resources --env=production` lists the buckets, queues, tables and certificates the account already has, and
can write the `existing:` lines for you ([Using resources you already have](configuration.md#using-resources-you-already-have)).

## 2. Keep the data

Removing a Serverless stack deletes every resource CloudFormation created in it, data included, unless the resource
says otherwise. Before anything else, set `DeletionPolicy: Retain` (and `UpdateReplacePolicy: Retain`) on the bucket,
the tables, and the queue if you keep it, in `serverless.yml`, and run `serverless deploy`:

```yaml
resources:
  Resources:
    Files:
      Type: AWS::S3::Bucket
      DeletionPolicy: Retain
      UpdateReplacePolicy: Retain
    Cache:
      Type: AWS::DynamoDB::Table
      DeletionPolicy: Retain
      UpdateReplacePolicy: Retain
```

For a resource the Serverless Framework generates itself, `resources.extensions` accepts `DeletionPolicy` and
`UpdateReplacePolicy` on the resource's logical id (`serverless package` writes the ids to
`.serverless/cloudformation-template-update-stack.json`). Packaging stops with an error if the id does not exist.
A resource that a plugin such as Lift adds to the template may not be reachable that way: whichever way you set the
policies, check the deployed template (`aws cloudformation get-template --stack-name shop-prod`) before going on.
A certificate the stack created is a resource too: retain it if Arco is to use it.

A queue holds work in flight, not data, so it is often simpler to let Arco create its own (`queue('jobs')`) and
remove the Bref stack once the old queue and its dead-letter queue are empty. To keep the old queue, retain it and use
`queue('jobs', existing: '<name>')`: its visibility timeout must be at least the worker's `timeout`, and Arco gives it
no dead-letter queue of its own (see [Existing queues](configuration.md#existing-queues)).

## 3. Deploy Arco without the domain

Deploy without `domain()` first, and test the app through the API URL:

```bash
vendor/bin/arco deploy --env=production --yes
vendor/bin/arco info --env=production          # the web row shows the function and the API URL
```

The `execute-api` URL serves the app and its `public/` files. While both deployments run, they share the database,
the bucket, the cache and maybe the queue, so:

- Use the same `APP_KEY` (the same parameter, as above): sessions, encrypted values and signed URLs depend on it.
- Leave `scheduler()` out until the cutover, or the scheduled tasks run twice (once per deployment).
- A worker on a kept queue shares the jobs with Bref's worker (the deploy warns); add `existing:` at the cutover if
  the two code bases differ.
- `deployCommands(['migrate --force'])` migrates the shared database: deploy the same code on both sides while it does.

To test the CloudFront part too (static files from S3, the viewer's host and IP), use a test hostname for now,
`->domain('next.shop.example.com')`, and change the list at the cutover.

## 4. Move the domain

A hostname can belong to only one CloudFront distribution at a time, so the Lift distribution must let go of it
before Arco's can take it.

### With a short downtime

1. If your DNS records are not Route 53 aliases, lower their TTL a day before.
2. Remove the domains from the `server-side-website` construct and run `serverless deploy`. From here the domain
   answers with a CloudFront error until step 3 finishes.
3. Add `->domain(['shop.example.com', 'www.shop.example.com'])` to `arco.php`, with
   `->certificate('<the certificate ARN Lift used>')` to skip a new validation, add `->scheduler(1)`, and deploy.
   The DNS records still point at the Lift distribution, so the deploy stops and names them; once you have checked
   that they are the old ones, deploy with `--force-dns` to replace them:

   ```bash
   vendor/bin/arco deploy --env=production --force-dns
   ```

   Creating the distribution takes several minutes: that is most of the downtime. With a test hostname from step 3,
   the distribution already exists and only its names change.

### Without downtime (manual)

CloudFront can move an alternate domain name from one distribution to another in the same account. Arco does not do
this for you and the steps below were not run by Arco's tests: follow AWS's guide,
[Move an alternate domain name](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/alternate-domain-names-move.html)
(its "Migrate a live domain without downtime" section). In outline:

1. Deploy Arco with a test hostname (step 3) and a `certificate()` that covers the real domains too: the distribution
   that receives a name must have a certificate for it.
2. For each domain, move the name to Arco's distribution. AWS recommends `update-domain-association`, which only
   moves a name if the target's certificate covers it and, within one account, needs no DNS record:

   ```bash
   aws cloudfront get-distribution --id <id>      # its ETag
   aws cloudfront update-domain-association --domain shop.example.com \
     --target-resource DistributionId=<id> --if-match <ETag>
   ```

   The distribution id is in the CloudFormation stack `arco-shop-production`. The older `associate-alias` also
   works for standard distributions, but needs a TXT record (`_shop.example.com` with the Arco distribution's
   `*.cloudfront.net` name) even within one account. Once the change reaches the edge locations, CloudFront serves the
   name from Arco's distribution, whatever the DNS still points at; moving it back is the same command with the old
   distribution as the target. The Arco distribution's aliases now include a name its stack does not list: deploy
   only after step 3, or the deploy removes it.
3. Add the real domains to `domain()` and deploy with `--force-dns`: Arco makes them part of its stack and points
   the DNS records at its distribution.
4. Remove the domains from `serverless.yml`, so a later `serverless deploy` does not try to take them back.

## 5. Remove the Bref stack

When Arco serves the domain and the old queue is empty (if Arco has its own), remove the Bref stack from the branch
that still has Bref:

```bash
serverless remove --stage prod
```

The retained bucket, tables and queue stay, and Arco keeps using them. The stack's log groups go with it: export what
you need first. Then delete `serverless.yml` and Bref's packages from the main branch.

## Differences to expect

- **State between requests.** The app stays booted between requests and each request runs through Octane's worker,
  as with Bref's Octane handler, so Octane's listeners reset Laravel's state and Arco rolls back open database
  transactions, but not your own global state: read [A warm function keeps Laravel booted](configuration.md#a-warm-function-keeps-laravel-booted).
  An app that ran on PHP-FPM (a fresh process per request) should check its static properties and singletons.
- **Limits.** 29 seconds per request, 6 MB per request and response (about 4.5 MB for binary bodies), 10 KB of
  response headers, and no streaming yet ([Limits](configuration.md#limits-of-event-web-mode)).
- **Host and client IP.** Behind `domain()`, `request()->ip()` is the viewer's address from CloudFront and the host is
  the viewer's; incoming `X-Forwarded-*` and `Forwarded` headers are dropped. The app's trusted-proxy setting no
  longer matters for these.
- **The API Gateway request context** is `$request->attributes->get('arco.request_context')` instead of a
  `$_SERVER` variable.
- **The origin is closed.** With `domain()` the `execute-api` URL answers 403 to direct requests: call the app through
  the domain.
- **Static files.** All of `public/` is served from S3 behind `domain()`, with long-lived caching under `build/`
  only; `public/storage` is not served (use `storage()` with public prefixes), nor are paths under `.well-known/`
  (serve them with a route). See [Static files in event mode](configuration.md#static-files-in-event-mode).
- **Operations.** `arco logs` reads the function's logs (`/aws/lambda/<app>-<env>-web`), `arco command` and
  `arco tinker` run on the console function, and `arco info` shows what is deployed.
- **Telemetry.** Arco's runtime sends anonymous invocation counts; `telemetry(false)` turns them off
  ([Telemetry](telemetry.md)).
