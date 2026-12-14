<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

/**
 * A deploy whose code is in place (web revision without traffic, console version published). In event web mode
 * $revisionId is the web function's published version and $previousRevisionId the one its live alias served.
 */
final readonly class PreparedDeploy
{
    public function __construct(
        public string $revisionId,
        public ?string $previousRevisionId,
        public string $bucket,
        public string $key,
        /** console version published for this deploy; null when the console function was skipped */
        public ?string $consoleVersion,
        /** version the live alias pointed to before this deploy */
        public ?string $previousConsoleVersion,
        /** S3 key of the console zip, kept by the prune */
        public ?string $consoleKey = null,
        /** runtime binary the console version of this deploy downloads; never pruned by this deploy */
        public ?string $binaryKey = null,
        /** @var array<string, array{version: string, previous: ?string}> worker version published for each queue, and the one its live alias pointed to before */
        public array $workerVersions = [],
        /** the live revision pins Arco's network connector, and vpc() is not set: prune() removes the connector */
        public bool $leftoverConnector = false,
        /** @var list<string> connector version ARNs prune() keeps: the one the live revision pinned (the rollback target) and this deploy's */
        public array $keepConnectorVersions = [],
        /** the live revision pinned a connector and vpc() is not set: this deploy took the console and the workers out of the VPC */
        public bool $leftVpc = false,
        /** @var list<string> Arco gateway endpoints the Web Function's record lists that this deploy no longer uses: prune() releases them */
        public array $releaseEndpoints = [],
        /** @var list<string> Arco gateway endpoints this deploy relies on: the record prune() writes once the others are released */
        public array $keepEndpoints = [],
        /** bundleVariables(): S3 key of the variable bundle this deploy's functions point to, kept by the prune */
        public ?string $variablesKey = null,
        /** @var array<string, array{version: string, previous: ?string}> HTTP function version published for each http() entry, and the one its live alias pointed to before */
        public array $httpVersions = [],
        /** event mode with domain(): the origin secret the web function checks. Never printed. */
        public ?string $originSecret = null,
        /** no storage has cdn, yet the storage CDN key's parameter is still there: the role keeps its grant, prune() may delete it */
        public bool $cdnKeyLeft = false,
        /** a live alias (console, worker, HTTP function) may still serve a version from before this deploy: prune() keeps what it may use */
        public bool $aliasesBehind = false,
    ) {
    }

    /** This deploy, with a live alias that may still serve an earlier version. */
    public function withAliasesBehind(): self
    {
        return new self($this->revisionId, $this->previousRevisionId, $this->bucket, $this->key, $this->consoleVersion, $this->previousConsoleVersion,
            $this->consoleKey, $this->binaryKey, $this->workerVersions, $this->leftoverConnector, $this->keepConnectorVersions, $this->leftVpc,
            $this->releaseEndpoints, $this->keepEndpoints, $this->variablesKey, $this->httpVersions, $this->originSecret, $this->cdnKeyLeft, true);
    }

    /** @return array<string, mixed> the properties, with the origin secret masked */
    public function __debugInfo(): array
    {
        /** @var array<string, mixed> $properties */
        $properties = get_object_vars($this);
        if ($this->originSecret !== null) {
            $properties['originSecret'] = '(hidden)';
        }
        return $properties;
    }
}
