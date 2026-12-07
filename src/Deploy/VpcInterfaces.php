<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Ec2\Ec2Client;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Deploy\Domains\Aws;

/**
 * The VPC network interfaces Lambda creates for the console and the workers (classic VpcConfig). Lambda deletes
 * one only after no function version uses it, up to about 20 minutes later, and it needs the function's execution
 * role to do it: the role must outlive the interfaces, or they stay in the VPC for good (and block deleting its
 * subnets and security groups).
 */
final class VpcInterfaces
{
    private const TIMEOUT = 1800;
    private const POLL = 15;

    public function __construct(
        private readonly Ec2Client $ec2,
        private readonly LambdaClient $lambda,
        private readonly Sleeper $sleeper,
    ) {
    }

    /** The environment's console, workers and HTTP functions (and event mode's web function), as the summary of a step or warning. */
    public static function functions(AppConfig $config): string
    {
        return $config->consoleFunctionName() . ', ' . $config->functionName() . '-queue-*, ' . $config->httpFunctionPrefix() . '*'
            . ($config->web->isEvent() ? ', ' . $config->webFunctionName() : '');
    }

    /**
     * Waits until Lambda has deleted the interfaces the environment's console, workers and HTTP functions used: Lambda's interfaces
     * ("AWS Lambda VPC ENI-...") in one of $networks, the subnets and security groups they ran with. Lambda shares
     * one interface among the functions of the account with the same subnets and security groups (it keeps the name
     * of the one that made it), so one that a function of another environment or app still uses (any version) is
     * not waited for: it stays, and so does that function's role.
     *
     * @param list<array{subnets: list<string>, groups: list<string>}> $networks groups sorted
     * @return list<string> the interface ids still there at the deadline; [] once they are gone
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function waitGone(AppConfig $config, array $networks): array
    {
        if ($networks === []) {
            return [];
        }
        $deadline = $this->sleeper->now() + self::TIMEOUT;
        $shared = null;
        while (true) {
            $left = $this->find($networks);
            if ($left !== []) {
                $shared ??= $this->othersInVpc($config);
                $left = array_keys(array_filter($left, fn (array $interface) => ! self::usedByAny($interface, $shared)));
            }
            if ($left === [] || $this->sleeper->now() >= $deadline) {
                return $left;
            }
            $this->sleeper->sleep(self::POLL);
        }
    }

    /**
     * The interfaces Lambda named after the environment's console or workers ("AWS Lambda VPC ENI-<function>..."), in
     * any subnet: what the deploys after one that left the VPC look for (they no longer know its subnets). One call
     * (more only with a NextToken). An interface another function now shares keeps the name it was created with, so it
     * may be listed too: the ENI statements then stay a little longer, never shorter.
     *
     * @return list<string> interface ids, sorted
     * @throws \Aws\Exception\AwsException a refused or failed lookup
     */
    public function named(AppConfig $config): array
    {
        $ids = [];
        $token = null;
        do {
            $page = $this->ec2->describeNetworkInterfaces([
                'Filters' => [['Name' => 'description', 'Values' => [
                    'AWS Lambda VPC ENI-' . $config->consoleFunctionName() . '*',
                    'AWS Lambda VPC ENI-' . $config->functionName() . '-queue-*',
                    'AWS Lambda VPC ENI-' . $config->httpFunctionPrefix() . '*',
                    // Event web mode: the web function is a classic function in the VPC too.
                    ...($config->web->isEvent() ? ['AWS Lambda VPC ENI-' . $config->webFunctionName() . '*'] : []),
                ]]],
                ...($token === null ? [] : ['NextToken' => $token]),
            ]);
            foreach (Aws::maps($page['NetworkInterfaces'] ?? []) as $interface) {
                $id = Aws::string($interface['NetworkInterfaceId'] ?? null);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
            $token = Aws::string($page['NextToken'] ?? null);
            $token = $token === '' ? null : $token;
        } while ($token !== null);
        sort($ids);
        return $ids;
    }

    /**
     * @param list<array{subnets: list<string>, groups: list<string>}> $networks
     * @return array<string, array{subnet: string, groups: list<string>}> by interface id
     */
    private function find(array $networks): array
    {
        $subnets = array_values(array_unique(array_merge(...array_map(fn (array $network) => $network['subnets'], $networks))));
        $found = [];
        $token = null;
        do {
            $page = $this->ec2->describeNetworkInterfaces([
                'Filters' => [['Name' => 'description', 'Values' => ['AWS Lambda VPC ENI-*']], ['Name' => 'subnet-id', 'Values' => $subnets]],
                ...($token === null ? [] : ['NextToken' => $token]),
            ]);
            foreach (Aws::maps($page['NetworkInterfaces'] ?? []) as $interface) {
                $id = Aws::string($interface['NetworkInterfaceId'] ?? null);
                if ($id === null) {
                    continue;
                }
                $groups = [];
                foreach (Aws::maps($interface['Groups'] ?? []) as $group) {
                    $groupId = Aws::string($group['GroupId'] ?? null);
                    if ($groupId !== null) {
                        $groups[] = $groupId;
                    }
                }
                sort($groups);
                $candidate = ['subnet' => (string) Aws::string($interface['SubnetId'] ?? null), 'groups' => $groups];
                if (self::usedByAny($candidate, $networks)) {
                    $found[$id] = $candidate;
                }
            }
            $token = Aws::string($page['NextToken'] ?? null);
            $token = $token === '' ? null : $token;
        } while ($token !== null);
        ksort($found);
        return $found;
    }

    /**
     * The VPC settings of every function version in the region that is not this environment's console, worker, HTTP function or event mode web function.
     *
     * @return list<array{subnets: list<string>, groups: list<string>}>
     */
    private function othersInVpc(AppConfig $config): array
    {
        $console = $config->consoleFunctionName();
        $workers = $config->functionName() . '-queue-';
        $http = $config->httpFunctionPrefix();
        $web = $config->web->isEvent() ? $config->webFunctionName() : null;
        $others = [];
        $marker = null;
        do {
            $page = $this->lambda->listFunctions(['FunctionVersion' => 'ALL', ...($marker === null ? [] : ['Marker' => $marker])]);
            foreach (Aws::maps($page['Functions'] ?? []) as $function) {
                $name = (string) Aws::string($function['FunctionName'] ?? null);
                if ($name === $console || str_starts_with($name, $workers) || str_starts_with($name, $http) || $name === $web) {
                    continue;
                }
                $vpc = is_array($function['VpcConfig'] ?? null) ? $function['VpcConfig'] : [];
                $subnets = array_values(array_filter(is_array($vpc['SubnetIds'] ?? null) ? $vpc['SubnetIds'] : [], 'is_string'));
                if ($subnets === []) {
                    continue;
                }
                $groups = array_values(array_filter(is_array($vpc['SecurityGroupIds'] ?? null) ? $vpc['SecurityGroupIds'] : [], 'is_string'));
                sort($groups);
                $others[] = ['subnets' => $subnets, 'groups' => $groups];
            }
            $marker = Aws::string($page['NextMarker'] ?? null);
            $marker = $marker === '' ? null : $marker;
        } while ($marker !== null);
        return $others;
    }

    /**
     * @param array{subnet: string, groups: list<string>} $interface
     * @param list<array{subnets: list<string>, groups: list<string>}> $functions their subnets and sorted groups
     */
    private static function usedByAny(array $interface, array $functions): bool
    {
        foreach ($functions as $function) {
            if (in_array($interface['subnet'], $function['subnets'], true) && $function['groups'] === $interface['groups']) {
                return true;
            }
        }
        return false;
    }
}
