<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

final readonly class AppStatus
{
    public function __construct(
        public string $functionName,
        public string $state,
        public ?string $domainName,
        public ?string $activeRevisionId,
        public ?string $distributionDomain = null,
        public ?string $distributionStatus = null,
        public ?string $consoleFunction = null,
        /** version the console's live alias points to; null when not deployed or unreadable (see consoleVersionError) */
        public ?string $consoleVersion = null,
        /** AWS error code when the live version could not be read (e.g. AccessDeniedException): unknown, not missing */
        public ?string $consoleVersionError = null,
        /** whether the scheduler rule is disabled (arco scheduler:pause); null without a scheduler, a rule, or EventBridge read access */
        public ?bool $schedulerPaused = null,
        /**
         * Per queue in arco.php: its URL (null when the account could not be read), the version its
         * worker's live alias points to (null when not deployed or unreadable) and the AWS error code
         * when the version could not be read.
         *
         * @var array<string, array{url: ?string, version: ?string, error: ?string}>
         */
        public array $queues = [],
        /** account the app runs in, read only when arco.php has none and a queue or created storage needs it for its URL or bucket */
        public ?string $account = null,
        /** @var array{connector: string, version: int, state: string}|null the network connector with vpc(); null without one or when unreadable */
        public ?array $vpc = null,
        /**
         * The gateway endpoint of each vpc() service, from GatewayEndpoints::plan(): [] when vpc() has no endpoints, null when unreadable.
         *
         * @var list<array{service: string, id: ?string, arco: bool, environments: ?int, route_tables: list<string>, missing_route_tables: list<string>}>|null
         */
        public ?array $endpoints = null,
        /**
         * A process app's schedule rules found by tag: schedule name => whether the rule is disabled
         * (arco scheduler:pause); [] for a PHP app, without rules, or without read access.
         *
         * @var array<string, bool>
         */
        public array $schedules = [],
        /**
         * Per http() entry: the Function URL of its live alias (null when the function or its URL does not exist) and the
         * AWS error code when it could not be read.
         *
         * @var array<string, array{url: ?string, error: ?string}>
         */
        public array $http = [],
    ) {
    }
}
