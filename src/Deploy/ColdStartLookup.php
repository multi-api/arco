<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

/**
 * Where a deferred cold start can be read later (ARCO_DEFER_COLD_START): the revision's init report is in
 * $logGroup, in streams starting with one of $streamPrefixes, from $sinceMs on, and matches $filterPattern:
 * a Web Function's JSON `platform.initReport`, or in event mode the classic web function's text
 * `REPORT … Init Duration: N ms` line.
 */
final readonly class ColdStartLookup
{
    /** @param list<string> $streamPrefixes */
    public function __construct(
        public string $logGroup,
        public int $sinceMs,
        public array $streamPrefixes,
        public string $filterPattern = AwsVerifier::INIT_REPORT_JSON,
    ) {
    }

    /** @return array{log_group: string, since_ms: int, stream_prefixes: list<string>, filter_pattern: string} */
    public function toArray(): array
    {
        // filter_pattern is additive and last: readers before it assumed the JSON platform.initReport pattern.
        return ['log_group' => $this->logGroup, 'since_ms' => $this->sinceMs, 'stream_prefixes' => $this->streamPrefixes, 'filter_pattern' => $this->filterPattern];
    }
}
