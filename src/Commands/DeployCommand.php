<?php declare(strict_types=1);

namespace Multiapi\Arco\Commands;

use Closure;
use GuzzleHttp\Client;
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Aws\Endpoint;
use Multiapi\Arco\Build\PresetRegistry;
use Multiapi\Arco\Cli\ArcoCommand;
use Multiapi\Arco\Cli\GlobalConfig;
use Multiapi\Arco\Cli\JsonStream;
use Multiapi\Arco\Cli\StepPrinter;
use Multiapi\Arco\Commands\Concerns\ResolvesTarget;
use Multiapi\Arco\Commands\Concerns\StreamsJson;
use Multiapi\Arco\Commands\Concerns\UsesCloudflare;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ArcoFileEditor;
use Multiapi\Arco\Config\ConfigLayer;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Config\PermissionsBoundary;
use Multiapi\Arco\Config\WebConfig;
use Multiapi\Arco\Console\CommandResult;
use Multiapi\Arco\Console\Console;
use Multiapi\Arco\Console\LambdaConsole;
use Multiapi\Arco\Deploy\AwsDeployer;
use Multiapi\Arco\Deploy\AwsVerifier;
use Multiapi\Arco\Deploy\EndpointPlan;
use Multiapi\Arco\Deploy\EndpointSigner;
use Multiapi\Arco\Deploy\RevisionFactory;
use Multiapi\Arco\Deploy\ChangeTrackingDeployer;
use Multiapi\Arco\Deploy\CommandPlan;
use Multiapi\Arco\Deploy\DeployCommandFailed;
use Multiapi\Arco\Deploy\DeployCommands;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\Deployer;
use Multiapi\Arco\Deploy\Domains\CloudflareDns;
use Multiapi\Arco\Deploy\Domains\DnsProvider;
use Multiapi\Arco\Deploy\DeployPipeline;
use Multiapi\Arco\Deploy\DeployResult;
use Multiapi\Arco\Deploy\Sleeper;
use Multiapi\Arco\Deploy\Verifier;
use Multiapi\Arco\Package\PackageReader;
use Multiapi\Arco\Secrets\SecretResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'deploy', description: 'Build and deploy the application to AWS Lambda Web Functions')]
final class DeployCommand extends ArcoCommand
{
    use ResolvesTarget;
    use StreamsJson;
    use UsesCloudflare;

    private DeployPipeline $pipeline;
    /** @var Closure(AwsClients, ?AwsClients, bool, bool, ?DnsProvider, ?Closure): Deployer */
    private Closure $deployerFactory;
    /** @var Closure(AwsClients): Verifier */
    private Closure $verifierFactory;
    private PresetRegistry $presets;
    /** @var Closure(AwsClients, AppConfig): Console */
    private Closure $consoleFactory;
    /** --json: the deployer of the running deploy, which knows whether AWS changed */
    private ?ChangeTrackingDeployer $tracked = null;
    /** @var (Closure(): void)|null the step printer's (or stream's) tick, called after each wait of the default deployer and verifier */
    private ?Closure $onSleep = null;

    public function __construct(
        ?Closure $awsFactory = null,
        ?DeployPipeline $pipeline = null,
        ?Closure $deployerFactory = null,
        ?Closure $verifierFactory = null,
        ?PresetRegistry $presets = null,
        ?Closure $consoleFactory = null,
        ?Closure $cloudflareFactory = null,
        ?Closure $clock = null,
    ) {
        $this->awsFactory = $awsFactory ?? fn (?string $profile, string $region) => new AwsClients($profile, $region);
        $this->pipeline = $pipeline ?? DeployPipeline::default();
        $this->deployerFactory = $deployerFactory ?? fn (AwsClients $aws, ?AwsClients $dns = null, bool $forceDns = false, bool $force = false, ?DnsProvider $dnsProvider = null, ?Closure $endpointDecider = null) => new AwsDeployer($aws, new Sleeper(function (): void { $this->onSleep?->__invoke(); }), $dns, $forceDns, $force, $dnsProvider, endpointDecider: $endpointDecider);
        $this->verifierFactory = $verifierFactory ?? fn (AwsClients $aws) => new AwsVerifier($aws->logs(), new Client(), new Sleeper(function (): void { $this->onSleep?->__invoke(); }), signer: EndpointSigner::for($aws));
        $this->presets = $presets ?? PresetRegistry::default();
        $this->consoleFactory = $consoleFactory ?? fn (AwsClients $aws, AppConfig $config) => new LambdaConsole($aws->lambda(LambdaConsole::clientOptions($config)));
        $this->cloudflareFactory = $cloudflareFactory;
        $this->clock = $clock ?? fn (): float => microtime(true);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('env', 'e', InputOption::VALUE_REQUIRED, 'Environment to deploy')
            ->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'AWS profile to use')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Answer yes to every confirmation')
            ->addOption('dns-profile', null, InputOption::VALUE_REQUIRED, 'AWS profile whose Route 53 holds the DNS zones of the custom domains')
            ->addOption('force-dns', null, InputOption::VALUE_NONE, 'Replace existing DNS records of the custom domains that point elsewhere')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Dangerous: deploy over a function, role or scheduler rule tagged for another app or environment, or carrying no Arco tags, and tag it for this one. Only when you are sure it is yours')
            ->addOption('package', null, InputOption::VALUE_REQUIRED, 'Deploy a zip written by "arco package" instead of building')
            ->addOption('migrate', null, InputOption::VALUE_NONE, 'Run "migrate --force" before traffic moves (added to the deploy commands)')
            ->addOption('no-deploy-commands', null, InputOption::VALUE_NONE, 'Skip the deploy commands of arco.php')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print NDJSON step events and a final result line on stdout (never asks: implies --no-interaction)')
            ->addOption(PermissionsBoundary::OPTION, null, InputOption::VALUE_REQUIRED, 'IAM policy ARN for the execution role\'s permissions boundary (overrides ARCO_PERMISSIONS_BOUNDARY and arco.php)')
            ->addOption(ConfigLayer::OPTION, null, InputOption::VALUE_REQUIRED, ConfigLayer::DESCRIPTION);
        $this->addCloudflareTokenOption();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->tracked = null;
        if (! $input->getOption('json')) {
            return $this->deploy($input, $output, new SymfonyStyle($input, $output), null);
        }
        // Deploy command output goes to stderr with the other diagnostics.
        return $this->runJson($input, $output, fn (OutputInterface $stderr, JsonStream $stream): int => $this->deploy($input, $stderr, new SymfonyStyle($input, new NullOutput()), $stream));
    }

    protected function jsonChanged(): bool
    {
        return $this->tracked?->changed() === true;
    }

    protected function jsonRolledBack(): bool
    {
        return $this->tracked?->rolledBack() === true;
    }

    protected function jsonSucceeded(): string
    {
        return 'deployed';
    }

    /**
     * The deploy. With --json, $stream gets the steps and the result, $io writes nowhere and $output
     * (deploy command output) is stderr.
     */
    private function deploy(InputInterface $input, OutputInterface $output, SymfonyStyle $io, ?JsonStream $stream): int
    {
        $steps = $stream ?? new StepPrinter($io, $this->t(...), $input->isInteractive() && $output->isDecorated());
        $this->onSleep = $steps->tick(...);
        /** @var list<string> $ran deploy commands that ran, for the messages of a later failure */
        $ran = [];
        $config = null;
        try {
            $config = $this->loadTarget($input, $io, $stream === null ? null : $stream->warning(...));
            $this->jsonTarget($stream, $config);
            $preset = $this->presets->forConfig($config, $this->projectDir());

            $migrate = (bool) $input->getOption('migrate');
            $skipCommands = (bool) $input->getOption('no-deploy-commands');
            if ($migrate && $skipCommands) {
                throw $this->userError('deploy.migrate_conflict');
            }
            if ($migrate && $preset->name() !== 'laravel') {
                throw $this->userError('deploy.migrate_laravel_only');
            }
            $commands = DeployCommands::resolve($config->deployCommands, $migrate, $skipCommands);
            // Before any AWS call: deploy commands run on the console function (the pipeline checks it too).
            if ($commands !== [] && ! $config->consoleEnabled()) {
                throw DeployException::make('deploy.commands_need_console', ['environment' => $config->environment]);
            }

            // A prebuilt package is checked before any AWS call, so a wrong file fails fast.
            $package = null;
            $packagePath = $input->getOption('package');
            if (is_string($packagePath)) {
                $package = PackageReader::open($packagePath);
                foreach (PackageReader::check($package, $config, $preset, $this->pipeline->runtimeBuild($config), $this->pipeline->canonicalBuild(...)) as [$key, $params]) {
                    $io->warning($this->t($key, $params));
                    $stream?->warning($key, $params);
                }
            }

            // Before the client setup, so the note shows even when the profile or STS fails.
            if (($endpoint = Endpoint::override()) !== null) {
                $io->writeln($this->t('deploy.endpoint_override', ['endpoint' => $endpoint]));
                $stream?->note('deploy.endpoint_override', ['endpoint' => $endpoint]);
            } elseif (($raw = Endpoint::unrecognised()) !== null) {
                $io->warning($this->t('deploy.endpoint_unrecognised', ['value' => $raw]));
                $stream?->warning('deploy.endpoint_unrecognised', ['value' => $raw]);
            }

            // Before any AWS call: dns('cloudflare') without a token fails here, and never falls back to Route 53.
            $cloudflare = $this->cloudflareDns($config, $input);

            $aws = $this->awsClients($config, $input, $io);

            $params = [
                'app' => $config->app,
                'environment' => $config->environment,
                'account' => $aws->accountId(),
                'profile' => $aws->profile ?? 'environment',
                'region' => (string) $config->region,
            ];
            $io->writeln($this->t('deploy.target', $params));
            $stream?->note('deploy.target', $params);

            $dns = $config->domains === [] || $cloudflare !== null ? null : $this->dnsClients($config, $input);
            if ($dns !== null) {
                $params = ['account' => $this->checkDnsCredentials($dns), 'profile' => (string) $dns->profile];
                $io->writeln($this->t('deploy.dns_target', $params));
                $stream?->note('deploy.dns_target', $params);
            }
            if ($cloudflare !== null) {
                // Token, permissions and zones, before anything in AWS changes.
                $params = ['zones' => implode(', ', $cloudflare->verify($config->domains))];
                $io->writeln($this->t('deploy.dns_cloudflare', $params));
                $stream?->note('deploy.dns_cloudflare', $params);
            }

            $deployer = ($this->deployerFactory)($aws, $dns, (bool) $input->getOption('force-dns'), (bool) $input->getOption('force'), $cloudflare,
                // --yes never answers it, and --json or no terminal never asks: the deploy then stops with the way out.
                $steps instanceof StepPrinter && $input->isInteractive() && ! $input->getOption('yes') ? $this->endpointDecider($io, $steps) : null);
            if ($stream !== null) {
                $deployer = $this->tracked = new ChangeTrackingDeployer($deployer);
            }
            if ($deployer->describe($config) === null && ! $input->getOption('yes')) {
                if (! $input->isInteractive()) {
                    throw $this->userError('deploy.confirm_required');
                }
                if (! $io->confirm($this->t('deploy.confirm_create', ['function' => $config->functionName()]), false)) {
                    $io->writeln($this->t('common.aborted'));
                    return self::FAILURE;
                }
            }

            $variables = DeployPipeline::variables($config, $preset);
            // Arco's own references (the storage cdn key) are created by the deploy itself and never read here:
            // the first deploy would find them missing, and the private key is never decrypted by the deployer.
            $userVariables = array_diff_key($variables, array_flip(DeployPipeline::MANAGED_SECRETS));
            ['resolved' => $resolved, 'missing' => $missing] = (new SecretResolver($aws->ssm(), $aws->secretsManager()))->resolve($userVariables);
            $stream?->redact(...array_values($resolved));
            if ($missing !== []) {
                throw $this->userError('deploy.secrets_missing', ['references' => implode(', ', $missing)]);
            }

            $verifier = ($this->verifierFactory)($aws);
            $plan = $commands === [] ? null : new CommandPlan($commands, ($this->consoleFactory)($aws, $config), function (string $command, CommandResult $result) use ($output, $steps, $stream, &$ran): void {
                $ran[] = $command;
                $steps->finish();
                $output->write($stream === null ? $result->output : $stream->scrubbed($result->output), false, OutputInterface::OUTPUT_RAW);
                if ($result->output !== '' && ! str_ends_with($result->output, "\n")) {
                    $output->writeln('');
                }
            });
            // Queue URLs carry the account: when arco.php does not lock one, the credentials' account is it.
            $target = $config->account === null ? $config->withAccount($aws->accountId()) : $config;
            if ($package?->manifest !== null) {
                $steps('deploy.using_package', [
                    'path' => $package->path,
                    'created' => $package->manifest->createdAt,
                    'hash' => substr($package->hash, 0, 12),
                ]);
                $outcome = $this->pipeline->deployPackage($target, $preset, $package, $deployer, $verifier, $steps, $plan, $this->projectDir());
            } else {
                $outcome = $this->pipeline->deploy($target, $preset, $this->projectDir(), $deployer, $verifier, $steps, $plan);
            }

            if (! $outcome->verification->ok) {
                $v = $outcome->verification;
                $failed = $this->t('deploy.verify_failed', [
                    'status' => $v->httpStatus ?? ($v->httpError ?? '-'),
                    'init' => $v->initStatus === null ? '-' : $v->initStatus . ($v->initErrorType !== null ? " ($v->initErrorType)" : ''),
                ]);
                $io->error($failed);
                $stream?->result('failed', $config->app, $config->environment, $outcome->result->revisionId, $outcome->result->url(),
                    $outcome->result->domains, $outcome->rolledBack, $v->initDurationMs, 'deploy.verify_failed', $failed, http: self::httpWithVia($config, $outcome->result->http), web: self::web($config, $outcome->result));
                if ($v->reason !== null) {
                    $io->writeln($this->t($v->reason, $v->reasonParams));
                }
                foreach ($v->logTail as $line) {
                    $io->writeln("  $line");
                }
                $io->writeln($outcome->rolledBack
                    ? $this->t('deploy.rolled_back', ['revision' => (string) $outcome->result->previousRevisionId])
                    : $this->t('deploy.not_rolled_back'));
                $this->commandsNotUndone($io, $outcome->commandsRan, $config);
                return self::FAILURE;
            }

            $success = $this->t('deploy.success', [
                // With domain() only CloudFront may invoke the endpoint: its URL is shown as such, the domains follow.
                'url' => $outcome->result->url() . (RevisionFactory::protectsEndpoint($config) ? ' ' . $this->t('deploy.endpoint_cloudfront_only') : ''),
                'revision' => $outcome->result->revisionId,
                'cold_start' => match (true) {
                    $outcome->verification->initDurationMs !== null => $this->t('deploy.cold_start', ['ms' => $outcome->verification->initDurationMs]),
                    // ARCO_DEFER_COLD_START skipped the lookup: the caller (Arco Cloud) reads it later.
                    $outcome->coldStartLookup !== null => $this->t('deploy.cold_start_deferred'),
                    default => $this->t('deploy.cold_start_unknown'),
                },
            ]);
            if ($outcome->result->domains !== []) {
                $success .= "\n" . $this->t('deploy.success_domains', ['urls' => implode("\n", array_map(fn (string $d) => "https://$d", $outcome->result->domains))]);
            }
            $io->success($success);
            if ($config->web->isEvent()) {
                $io->writeln($this->t('deploy.success_web_event', ['url' => self::web($config, $outcome->result)['url']]));
            }
            $httpJson = self::httpWithVia($config, $outcome->result->http);
            foreach ($outcome->result->http as $name => $http) {
                $entry = self::httpEntry($config, $name);
                if ($entry?->viaDomain() === true) {
                    // Its Function URL is IAM-only: print where it is served instead.
                    foreach ($entry->servedUrls($config->domains) as $url) {
                        $io->writeln($this->t('deploy.success_http_domain', ['name' => $name, 'url' => $url]));
                    }
                    continue;
                }
                $io->writeln($this->t('deploy.success_http', ['name' => $name, 'url' => $http['url']]));
            }
            $stream?->result('deployed', $config->app, $config->environment, $outcome->result->revisionId, $outcome->result->url(),
                $outcome->result->domains, false, $outcome->verification->initDurationMs, coldStartDeferred: $outcome->coldStartLookup?->toArray(), http: $httpJson, web: self::web($config, $outcome->result));
            $this->telemetryNotice($config, $output);

            // Behind an endpoint override the account is the emulator's (Floci: 000000000000), not one to lock;
            // without arco.php (a config layer alone) there is no file to lock it in.
            if ($config->account === null && $config->hasArcoPhp && $input->isInteractive() && Endpoint::override() === null
                && $io->confirm($this->t('aws.add_account_lock', ['environment' => $config->environment, 'account' => $aws->accountId()]), true)) {
                $params = ['environment' => $config->environment, 'account' => $aws->accountId()];
                ArcoFileEditor::addAccount($this->projectDir() . '/arco.php', $config->environment, $aws->accountId())
                    ? $io->writeln('<info>' . $this->t('aws.account_locked', $params) . '</info>')
                    : $io->warning($this->t('aws.account_lock_manual', $params));
            }
            return self::SUCCESS;
        } catch (DeployCommandFailed $e) {
            $steps->finish();
            $result = $e->result;
            if ($result === null) {
                // The invoke failed: the command may have partly run, so it is listed with the others.
                $previous = $e->getPrevious();
                $unknown = $this->t('deploy.command_unknown', [
                    'command' => $e->command,
                    'error' => $previous === null ? '' : ($this->describeError($previous) ?? $previous->getMessage()),
                ]);
                $io->error($unknown);
                if ($stream !== null) {
                    $this->jsonFailure($stream, $input, $e, 'deploy.command_unknown', $unknown);
                }
                $io->writeln($this->t('deploy.command_traffic_unchanged'));
                $this->commandsNotUndone($io, $e->ran, $config, 'deploy.commands_may_have_run');
                return self::FAILURE;
            }
            $key = $result->crashed() ? 'deploy.command_crashed' : 'deploy.command_failed';
            $message = $result->crashed()
                ? $this->t($key, ['command' => $e->command, 'type' => (string) $result->errorType, 'message' => (string) $result->errorMessage])
                : $this->t($key, ['command' => $e->command, 'code' => $result->exitCode]);
            $io->error($message);
            if ($stream !== null) {
                $this->jsonFailure($stream, $input, $e, $key, $message);
                // The command's log tail is a diagnostic: stderr with --json.
                foreach ($result->logTail as $line) {
                    $output->writeln($stream->scrubbed('  ' . $line), OutputInterface::OUTPUT_RAW);
                }
            }
            foreach ($result->logTail as $line) {
                $io->writeln('  ' . OutputFormatter::escape($line));
            }
            $io->writeln($this->t('deploy.command_traffic_unchanged'));
            // The failing command is reported above; a migrate that failed may have rolled itself back.
            $this->commandsNotUndone($io, array_slice($e->ran, 0, -1), $config);
            // R12: the command's own exit code; 1 when it has none (a Lambda error, or 0 on a crash).
            return ! $result->crashed() && $result->exitCode > 0 ? min($result->exitCode, 255) : self::FAILURE;
        } catch (Throwable $e) {
            $steps->finish();
            $message = $this->describeError($e);
            if ($message !== null) {
                $io->error($message);
                if ($stream !== null) {
                    $this->jsonFailure($stream, $input, $e, $this->describeErrorKey($e), $message);
                }
            }
            if ($config !== null) {
                $this->commandsNotUndone($io, $ran, $config);
            }
            return $message === null ? throw $e : self::FAILURE;
        }
    }

    private static function httpEntry(AppConfig $config, string $name): ?HttpConfig
    {
        foreach ($config->http as $http) {
            if ($http->name === $name) {
                return $http;
            }
        }
        return null;
    }

    /**
     * The result's http entries with `via` added (additive, 0.29).
     *
     * @param array<string, array{function: string, url: string}> $http
     * @return array<string, array{function: string, url: string, via: string}>
     */
    private static function httpWithVia(AppConfig $config, array $http): array
    {
        $withVia = [];
        foreach ($http as $name => $entry) {
            $configured = self::httpEntry($config, $name);
            $withVia[$name] = $entry + ['via' => $configured === null ? 'url' : $configured->via];
        }
        return $withVia;
    }

    /**
     * The `web` of the --json result: what the deploy filled in event mode (the web function and its HTTP API), else
     * the Web Function and its endpoint URL.
     *
     * @return array{mode: string, function: string, url: string}
     */
    private static function web(AppConfig $config, DeployResult $result): array
    {
        return [
            'mode' => $result->web['mode'] ?? WebConfig::FUNCTION,
            'function' => $result->web['function'] ?? $config->functionName(),
            'url' => $result->web['url'] ?? $result->url(),
        ];
    }

    /**
     * The one-line telemetry notice, the first time this machine deploys with telemetry on. $output is stdout, or stderr
     * with --json (whose stdout stays the NDJSON stream). It is recorded only after it was printed, and a home that cannot
     * be written never fails the deploy: the notice then shows again next time.
     */
    private function telemetryNotice(AppConfig $config, OutputInterface $output): void
    {
        if (! $config->telemetry || GlobalConfig::telemetryNoticeShown()) {
            return;
        }
        $output->writeln(['', OutputFormatter::escape($this->t('deploy.telemetry_notice'))]);
        GlobalConfig::markTelemetryNoticeShown();
    }

    /**
     * Asks what to do with the route tables of vpc() that only a gateway endpoint of the user lacks (the decider of
     * AwsDeployer): add them to one of the user's endpoints, go on without, or cancel before anything changed.
     *
     * @return Closure(EndpointPlan): EndpointPlan
     */
    private function endpointDecider(SymfonyStyle $io, StepPrinter $steps): Closure
    {
        return function (EndpointPlan $plan) use ($io, $steps): EndpointPlan {
            // Nothing of the deploy has run yet, but a redrawn line must not share the screen with the question.
            $steps->finish();
            $choices = [];
            foreach ($plan->userEndpoints as $endpoint) {
                $choices[$endpoint] = $this->t('deploy.endpoint_choice_associate', ['endpoint' => $endpoint]);
            }
            $choices['@skip'] = $this->t('deploy.endpoint_choice_skip');
            $choices['@cancel'] = $this->t('deploy.endpoint_choice_cancel');
            $answer = $io->askQuestion(new ChoiceQuestion($this->t('deploy.endpoint_ask', [
                'service' => $plan->service,
                'route_tables' => implode(', ', $plan->missing),
                'endpoints' => implode(', ', $plan->userEndpoints),
            ]), $choices, '@cancel'));
            $answer = is_string($answer) || is_int($answer) ? (string) $answer : '@cancel';
            $associated = in_array($answer, $plan->userEndpoints, true);
            // The line that makes the answer permanent: the chosen endpoint, or the first one to authorize next time.
            $line = $plan->withAssociate($associated ? $answer : ($plan->userEndpoints[0] ?? ''))->configLine();
            $decided = match (true) {
                $associated => $plan->withAssociate($answer),
                $answer === '@skip' => $plan->withSkip(),
                default => null,
            };
            $io->writeln($this->t('deploy.endpoint_config_hint', ['config' => $line]));
            return $decided ?? throw DeployException::make('deploy.endpoint_cancelled');
        };
    }

    /**
     * The Cloudflare provider of a dns('cloudflare') environment with domains; null otherwise.
     *
     * @throws DeployException cloudflare.token_missing
     */
    private function cloudflareDns(AppConfig $config, InputInterface $input): ?CloudflareDns
    {
        if (! $config->dnsCloudflare || $config->domains === []) {
            return null;
        }
        $profile = $input->getOption('dns-profile');
        if (is_string($profile) && $profile !== '') {
            throw $this->userError('cloudflare.dns_profile_conflict');
        }
        return new CloudflareDns($this->cloudflareApi($input), (bool) $input->getOption('force-dns'));
    }

    /**
     * After deploy commands ran and the deploy then failed: their changes stay (spec §5).
     *
     * @param list<string> $ran
     */
    private function commandsNotUndone(SymfonyStyle $io, array $ran, AppConfig $config, string $key = 'deploy.commands_not_undone'): void
    {
        if ($ran === []) {
            return;
        }
        $io->writeln($this->t($key, ['commands' => implode(', ', $ran)]));
        if (DeployCommands::hasMigrate($ran)) {
            $io->writeln($this->t('deploy.migrate_rollback_hint', ['environment' => $config->environment, 'yes' => $config->isProtected() ? ' --yes' : '']));
        }
    }
}
