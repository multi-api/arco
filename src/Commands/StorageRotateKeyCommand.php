<?php declare(strict_types=1);

namespace Multiapi\Arco\Commands;

use Closure;
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Cli\ArcoCommand;
use Multiapi\Arco\Cli\UserError;
use Multiapi\Arco\Commands\Concerns\ResolvesTarget;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\StorageCdnKeys;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'storage:rotate-key', description: 'Issue a new CloudFront signing key for the storages served through cdn')]
final class StorageRotateKeyCommand extends ArcoCommand
{
    use ResolvesTarget;

    /** @param (Closure(?string, string): AwsClients)|null $awsFactory */
    public function __construct(?Closure $awsFactory = null)
    {
        $this->awsFactory = $awsFactory ?? fn (?string $profile, string $region) => new AwsClients($profile, $region);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('env', 'e', InputOption::VALUE_REQUIRED, 'Environment')
            ->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'AWS profile to use')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Revoke the old keys at once (a leaked key); run "arco deploy" right after')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        if ($json) {
            // No profile prompt or "profile saved" text in the JSON stream: it needs a profile that resolves.
            $input->setInteractive(false);
        }
        $io = new SymfonyStyle($input, $output);
        $quiet = $json ? new SymfonyStyle($input, new NullOutput()) : $io;
        $force = (bool) $input->getOption('force');
        try {
            $config = $this->loadTarget($input, $quiet);
            if ($config->cdnStorage() === []) {
                throw DeployException::make('storage.rotate_key_no_cdn', ['env' => $config->environment]);
            }
            $aws = $this->awsClients($config, $input, $quiet);
            $keys = new StorageCdnKeys($aws->cloudFront(), $aws->ssm());
            $result = $keys->rotate($config, $force, function (string $key, array $params) use ($quiet): void {
                $quiet->writeln($this->t($key, $params));
            });
            if ($json) {
                $output->writeln((string) json_encode(['schema' => 1, ...$result, 'forced' => $force], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } elseif ($force) {
                $io->warning($this->t('storage.rotate_key_forced_deploy', ['env' => $config->environment]));
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $message = $this->describeError($e) ?? throw $e;
            if ($json) {
                $output->writeln((string) json_encode([
                    'schema' => 1,
                    'error' => ['key' => $this->describeErrorKey($e), 'message' => $message]
                        + (($e instanceof UserError || $e instanceof DeployException) && $e->params !== [] ? ['params' => $e->params] : []),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $io->error($message);
            }
            return self::FAILURE;
        }
    }
}
