<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Closure;
use Multiapi\Arco\Deploy\Domains\Aws;

/**
 * layers(), read-only, before the first AWS change of a deploy: each layer version must exist, be readable by the
 * deploy profile (lambda:GetLayerVersion, which attaching it needs too) and be built for arm64 or for any
 * architecture, and the classic package plus the layers must not be provably over Lambda's 250 MB.
 */
final class LayerCheck
{
    public function __construct(private readonly LambdaClient $lambda)
    {
    }

    /**
     * Lambda counts the function's code and its layers unzipped; GetLayerVersion only gives a layer's zipped size, a
     * lower bound of the unzipped one. So the deploy is refused when $packageBytes plus the zipped sizes is already
     * over the limit; under it, Lambda itself refuses an oversized function when its configuration is updated
     * (prepare(), before any alias or traffic moves).
     *
     * @param list<string> $arns layer version ARNs, as the validator accepted them
     * @param int $packageBytes the unzipped size of the largest package a classic function runs (the console zip)
     * @param Closure(string, array<string, string|int>): void $onStep
     * @throws DeployException deploy.layer_not_found, deploy.layer_denied, deploy.layer_architecture, deploy.layers_too_large
     */
    public function check(array $arns, int $packageBytes, Closure $onStep): void
    {
        $layerBytes = 0;
        foreach ($arns as $arn) {
            $version = $this->read($arn);
            $architectures = array_values(array_filter(
                is_array($version['CompatibleArchitectures'] ?? null) ? $version['CompatibleArchitectures'] : [],
                'is_string',
            ));
            if ($architectures === []) {
                // Data, scripts or a layer published without the field: it may work, Lambda does not check it.
                $onStep('deploy.layer_no_architecture', ['layer' => $arn]);
            } elseif (! in_array('arm64', $architectures, true)) {
                throw DeployException::make('deploy.layer_architecture', ['layer' => $arn, 'architectures' => implode(', ', $architectures)]);
            }
            $content = Aws::map($version['Content'] ?? null);
            $layerBytes += is_int($content['CodeSize'] ?? null) ? $content['CodeSize'] : 0;
        }
        if ($packageBytes + $layerBytes > ConsoleFunction::MAX_UNZIPPED_BYTES) {
            throw DeployException::make('deploy.layers_too_large', [
                'size' => (int) round($packageBytes / 1048576),
                'layers' => (int) round($layerBytes / 1048576),
                'max' => (int) round(ConsoleFunction::MAX_UNZIPPED_BYTES / 1048576),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function read(string $arn): array
    {
        try {
            return Aws::call($this->lambda, 'GetLayerVersionByArn', ['Arn' => $arn]);
        } catch (LambdaException $e) {
            throw match ($e->getAwsErrorCode()) {
                'ResourceNotFoundException' => DeployException::make('deploy.layer_not_found', ['layer' => $arn], $e),
                // The layer's account: another one's layer needs its owner's grant (AddLayerVersionPermission).
                'AccessDeniedException' => DeployException::make('deploy.layer_denied', ['layer' => $arn, 'account' => explode(':', $arn)[4] ?? ''], $e),
                default => $e,
            };
        }
    }
}
