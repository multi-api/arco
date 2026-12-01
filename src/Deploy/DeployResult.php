<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Multiapi\Arco\Aws\Endpoint;

final readonly class DeployResult
{
    /** @param list<string> $domains custom domains now serving the endpoint */
    public function __construct(
        public string $domainName,
        public string $revisionId,
        public ?string $previousRevisionId,
        public string $bucket,
        public string $key,
        public array $domains = [],
        /** console version published by this deploy; null when the console function was skipped */
        public ?string $consoleVersion = null,
        /** version the console's live alias pointed to before this deploy */
        public ?string $previousConsoleVersion = null,
        /** @var array<string, array{version: string, previous: ?string}> worker versions published by this deploy, by queue */
        public array $workerVersions = [],
        /** @var array<string, array{version: string, previous: ?string}> HTTP function versions published by this deploy, by http() name */
        public array $httpVersions = [],
        /** @var array<string, array{function: string, url: string}> the HTTP functions that passed this deploy's check, by http() name (syncHttp()) */
        public array $http = [],
    ) {
    }

    /** @param list<string> $domains */
    public function withDomains(array $domains): self
    {
        return new self($this->domainName, $this->revisionId, $this->previousRevisionId, $this->bucket, $this->key, $domains, $this->consoleVersion, $this->previousConsoleVersion, $this->workerVersions, $this->httpVersions, $this->http);
    }

    /** @param array<string, array{function: string, url: string}> $http */
    public function withHttp(array $http): self
    {
        return new self($this->domainName, $this->revisionId, $this->previousRevisionId, $this->bucket, $this->key, $this->domains, $this->consoleVersion, $this->previousConsoleVersion, $this->workerVersions, $this->httpVersions, $http);
    }

    public function url(): string
    {
        return Endpoint::scheme() . '://' . $this->domainName;
    }
}
