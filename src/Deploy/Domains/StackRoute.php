<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy\Domains;

/** One extra cache behavior of a domain stack's distribution, placed before the app's cached paths and the default. */
final readonly class StackRoute
{
    public function __construct(
        public string $pathPattern,
        public string $originId,
        /** true: GET, HEAD, OPTIONS, PUT, PATCH, POST and DELETE; false: GET and HEAD */
        public bool $allMethods,
        /** true: the optimized cache policy; false: caching disabled, every viewer header except Host forwarded */
        public bool $cached,
        /** the CloudFront key group whose signed URLs the behavior requires; null: unsigned */
        public ?string $keyGroupId = null,
        /** a storage behavior: the StorageRequest function, and the storage cache or origin request policy */
        public bool $storage = false,
    ) {
    }
}
