<?php declare(strict_types=1);

namespace Multiapi\Arco\Logs;

use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\Partition;

/** The log groups of an environment, by --source. */
final class LogGroups
{
    /**
     * @param string|null $queue the queue name for the `queue` source
     * @return list<string>
     */
    public static function for(AppConfig $config, string $source, ?string $queue = null): array
    {
        // Web Functions write every line to the in-Region "<group>.local" first, then centralize it into the group
        // (the .local copy stays). Both are read for the earlier .local copy; WebLogCopies drops the repeat.
        $web = '/aws/lambda/web/' . $config->functionName();
        // Event web mode: a classic function writes one group, with no .local copy.
        $webGroups = $config->web->isEvent() ? ['/aws/lambda/' . $config->webFunctionName()] : [$web, "$web.local"];
        $console = '/aws/lambda/' . $config->consoleFunctionName();
        $workers = array_map(fn ($q) => '/aws/lambda/' . $config->workerFunctionName($q->name), $config->queues);
        $http = array_map(fn ($h) => '/aws/lambda/' . $config->httpFunctionName($h->name), $config->http);
        return match ($source) {
            'web' => $webGroups,
            'console' => [$console],
            'queue' => [$queue !== null && in_array('/aws/lambda/' . $config->workerFunctionName($queue), $workers, true)
                ? '/aws/lambda/' . $config->workerFunctionName($queue)
                : throw new \InvalidArgumentException('Unknown queue ' . ($queue ?? '') . '.')],
            'queues' => $workers,
            'http' => $http,
            'all' => [...$webGroups, $console, ...$workers, ...$http],
            default => throw new \InvalidArgumentException("Unknown log source $source."),
        };
    }

    public static function arn(string $region, string $account, string $group): string
    {
        $partition = Partition::of($region);
        return "arn:$partition:logs:$region:$account:log-group:$group";
    }
}
