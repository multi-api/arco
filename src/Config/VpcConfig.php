<?php declare(strict_types=1);

namespace Multiapi\Arco\Config;

/**
 * The subnets and security groups of vpc(): the functions run attached to them through one Lambda network connector.
 * `endpoints` are the gateway endpoints (s3, dynamodb) in declaration order, an existing endpoint id or null to let
 * Arco manage one; repeated services are kept so the validator can report them. `ipv6` lets the functions use IPv6
 * for outbound traffic: Ipv6AllowedForDualStack on the classic functions, a DualStack network connector for the Web
 * Function.
 */
final class VpcConfig
{
    /**
     * @param list<string> $subnets
     * @param list<string> $securityGroups
     * @param list<array{service: string, id: ?string}> $endpoints
     */
    public function __construct(
        public readonly array $subnets,
        public readonly array $securityGroups,
        public readonly array $endpoints = [],
        public readonly bool $ipv6 = false,
    ) {
    }

    /**
     * The VpcConfig of CreateFunction / UpdateFunctionConfiguration. Ipv6AllowedForDualStack is always sent, so a
     * vpc() that drops ipv6 turns it off again.
     *
     * @return array{SubnetIds: list<string>, SecurityGroupIds: list<string>, Ipv6AllowedForDualStack: bool}
     */
    public function lambda(): array
    {
        return ['SubnetIds' => $this->subnets, 'SecurityGroupIds' => $this->securityGroups, 'Ipv6AllowedForDualStack' => $this->ipv6];
    }

    /**
     * The network connector's NetworkProtocol.
     *
     * @return 'DualStack'|'IPv4'
     */
    public function networkProtocol(): string
    {
        return $this->ipv6 ? 'DualStack' : 'IPv4';
    }

    /**
     * The endpoints keyed by service; a repeated service keeps the last id.
     *
     * @return array<string, ?string>
     */
    public function endpointIds(): array
    {
        $ids = [];
        foreach ($this->endpoints as $endpoint) {
            $ids[$endpoint['service']] = $endpoint['id'];
        }
        return $ids;
    }
}
