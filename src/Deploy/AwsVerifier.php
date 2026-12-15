<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\Exception\AwsException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use Multiapi\Arco\Config\AppConfig;

final class AwsVerifier implements Verifier
{
    /** Pages of a log search (the failure tail, or one stream prefix of the cold-start lookup). */
    private const MAX_PAGES = 50;
    private const POLL_SECONDS = 4;
    /** Seconds a last attempt may run past the deadline. */
    private const GRACE_SECONDS = 5;
    /** A deploy that starts this soon after midnight UTC also searches the previous day's streams. */
    private const MIDNIGHT_MARGIN_SECONDS = 300;
    /** A Web Function's init report: its platform events are JSON. */
    public const INIT_REPORT_JSON = '{ $.type = "platform.initReport" }';
    /** Event mode: the classic web function logs text, and only the REPORT line of an invoke that paid an init has an Init Duration. */
    public const INIT_REPORT_TEXT = '"REPORT RequestId" "Init Duration"';

    /** CloudWatch Logs calls made by the current cold-start lookup, and its deadline. */
    private int $calls = 0;
    private float $deadline = 0.0;

    /**
     * @param int $coldStartSeconds public endpoints: seconds the end-of-deploy lookup keeps looking for the cold start
     * @param int $iamReportSeconds auth('iam'): seconds to wait for the init report, the only health signal
     * @param int $callBudget CloudWatch Logs calls one lookup may make (FilterLogEvents has a low TPS quota)
     */
    public function __construct(
        private readonly CloudWatchLogsClient $logs,
        private readonly ClientInterface $http,
        private readonly Sleeper $sleeper,
        private readonly int $attempts = 5,
        private readonly int $coldStartSeconds = 60,
        private readonly int $iamReportSeconds = 75,
        private readonly int $callBudget = 40,
        private readonly ?EndpointSigner $signer = null,
    ) {
    }

    public function verify(AppConfig $config, DeployResult $result, string $healthPath, int $sinceMs, ?callable $onStep = null): VerificationResult
    {
        $reason = null;
        $reasonParams = [];
        if ($config->web->isEvent()) {
            // Event mode: the API Gateway URL, with the origin secret the web function asks for behind a domain. There
            // is no Web Function init report: the version's boot was already proven by the deploy's pre-check.
            // A just-created HTTP API may answer 404 or 403 from the gateway for a few seconds: those are tried again.
            [$status, $error] = $this->probe($result->url() . $healthPath, null, $result->originSecret === null ? [] : [EventWebFunction::ORIGIN_HEADER => $result->originSecret], [403, 404]);
            $ok = $status !== null && $status >= 200 && $status < 300;
            return new VerificationResult($ok, $status, $error, null, null, null, $ok ? [] : $this->tail($this->group($config), null, $sinceMs));
        }
        if ($config->auth === 'iam' && ! RevisionFactory::protectsEndpoint($config)) {
            // An unsigned probe always gets 403 from an IAM-authenticated endpoint, so the
            // platform init report is the only signal: it must exist and say success.
            [$status, $error] = [null, null];
            if ($onStep !== null) {
                $onStep('deploy.cold_start_lookup', ['seconds' => $this->iamReportSeconds]);
            }
            [$report, $logsError] = $this->initReport($config, $result->revisionId, $sinceMs, $this->sleeper->now() + $this->iamReportSeconds);
            $ok = $report !== null && $report['status'] === 'success';
            if ($report === null) {
                [$reason, $reasonParams] = $logsError !== null
                    ? ['deploy.verify_iam_logs_unreadable', ['error' => $logsError]]
                    : ['deploy.verify_iam_no_report', []];
            }
        } else {
            // The probe alone decides: the cold start is read at the end of the deploy (coldStart()),
            // since platform events reach CloudWatch Logs up to ~40 s late.
            // With domain() only CloudFront may invoke the endpoint (IamAuth), so the probe is signed with the
            // deploy credentials (lambda:InvokeWebFunctionEndpoint). Signing an endpoint that is still public
            // during an upgrade changes nothing for it.
            $signed = RevisionFactory::protectsEndpoint($config);
            [$status, $error] = $this->probe($result->url() . $healthPath, $signed ? (string) $config->region : null);
            $ok = $status !== null && $status >= 200 && $status < 300;
            if ($signed && $status === 403) {
                [$reason, $reasonParams] = ['deploy.verify_signed_forbidden', ['function' => $config->functionName()]];
            }
            $report = null;
            if (! $ok) {
                // One look, without waiting, for an init error to explain the failure.
                [$report] = $this->initReport($config, $result->revisionId, $sinceMs, $this->sleeper->now());
            }
        }

        return new VerificationResult(
            $ok,
            $status,
            $error,
            $report['status'] ?? null,
            $report['errorType'] ?? null,
            $report['durationMs'] ?? null,
            $ok ? [] : $this->tail($this->group($config), $report['stream'] ?? null, $sinceMs),
            $reason,
            $reasonParams,
        );
    }

    public function coldStart(AppConfig $config, DeployResult $result, int $sinceMs, VerificationResult $verification, ?callable $onStep = null): VerificationResult
    {
        if (! $verification->ok || $verification->initDurationMs !== null) {
            return $verification;
        }
        // The lookup has its own budget from now: a slow CloudFront update while attaching custom
        // domains must not leave it with no time (and so no CloudWatch call) at all.
        $deadline = $this->sleeper->now() + $this->coldStartSeconds;
        if ($onStep !== null) {
            $onStep('deploy.cold_start_lookup', ['seconds' => $this->coldStartSeconds]);
        }
        [$report] = $this->initReport($config, $result->revisionId, $sinceMs, $deadline);

        return $report === null || $report['status'] !== 'success'
            ? $verification
            : $verification->withInit($report['status'], $report['errorType'], $report['durationMs']);
    }

    public function coldStartLookup(AppConfig $config, DeployResult $result, int $sinceMs): ColdStartLookup
    {
        return new ColdStartLookup(
            $this->group($config),
            $sinceMs,
            $this->streamPrefixes($config, $result->revisionId, $sinceMs),
            $config->web->isEvent() ? self::INIT_REPORT_TEXT : self::INIT_REPORT_JSON,
        );
    }

    /**
     * @param string|null $signFor the endpoint's region when the request must be SigV4-signed
     * @param array<string, string> $headers sent with each attempt
     * @param list<int> $retryStatuses statuses below 500 that are tried again like a 5xx
     * @return array{0: ?int, 1: ?string}
     */
    private function probe(string $url, ?string $signFor = null, array $headers = [], array $retryStatuses = []): array
    {
        $options = ['http_errors' => false, 'allow_redirects' => false, 'timeout' => 30, 'version' => '1.1'];
        if ($headers !== []) {
            $options['headers'] = $headers;
        }
        $last = [null, null];
        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            try {
                if ($signFor === null) {
                    $status = $this->http->request('GET', $url, $options)->getStatusCode();
                } else {
                    // Signed again on each attempt: the signature carries its time.
                    $signer = $this->signer ?? throw new \LogicException('A domain() environment is verified with a signed probe: AwsVerifier needs an EndpointSigner.');
                    $status = $this->http->send($signer->sign(new Request('GET', $url), $signFor), $options)->getStatusCode();
                }
                if ($status < 500 && ! in_array($status, $retryStatuses, true)) {
                    return [$status, null];
                }
                $last = [$status, null];
            } catch (GuzzleException $e) {
                $last = [null, $e->getMessage()];
            }
            if ($attempt < $this->attempts) {
                $this->sleeper->sleep(3);
            }
        }
        return $last;
    }

    /**
     * The init report of the new revision's earliest instance (by event timestamp): the cold start
     * the first request paid. A failed init of any new instance wins.
     *
     * Lambda Web Functions name each instance's stream `<YYYY/MM/DD>/<function>[<revision>]<id>...`,
     * so a stream-name prefix finds exactly the new revision's streams in any busy group. In event mode
     * the classic web function names them `<YYYY/MM/DD>/[<version>]<id>` and logs text: the init is the
     * `Init Duration: N ms` of the earliest REPORT line of each instance (stream). Events
     * arrive with a lag (10 to 36 s seen), so this polls until $deadline within a call budget; once a
     * report shows up it looks once more, because an earlier init may be ingested later. CloudWatch
     * errors other than a missing log group end the lookup and are returned, never thrown.
     *
     * @return array{0: array{status: string, errorType: ?string, durationMs: ?int, stream: string}|null, 1: ?string}
     *     the report, or null, and the CloudWatch error that stopped the lookup
     */
    private function initReport(AppConfig $config, string $revisionId, int $sinceMs, float $deadline): array
    {
        $this->calls = 0;
        $this->deadline = $deadline;
        $group = $this->group($config);
        /** @var array<string, array{status: string, errorType: ?string, durationMs: ?int, stream: string, timestamp: int}> $reports instanceId => report */
        $reports = [];
        $confirming = false;
        while (true) {
            $lastAttempt = $this->sleeper->now() + self::POLL_SECONDS > $deadline;
            try {
                $event = $config->web->isEvent();
                foreach ($this->streamPrefixes($config, $revisionId, $sinceMs) as $prefix) {
                    foreach ($this->filterAll($group, $sinceMs, $event ? self::INIT_REPORT_TEXT : self::INIT_REPORT_JSON, null, $prefix, budgeted: true) as $row) {
                        $stream = self::text($row['logStreamName'] ?? null);
                        $report = $event ? self::textReport(self::text($row['message'] ?? null)) : self::jsonReport(self::text($row['message'] ?? null));
                        if ($report === null) {
                            continue;
                        }
                        // One stream per instance in a classic function; a Web Function's record names its instance.
                        $instance = $report['instance'] ?: $stream;
                        $timestamp = is_numeric($row['timestamp'] ?? null) ? (int) $row['timestamp'] : PHP_INT_MAX;
                        if (! isset($reports[$instance]) || $timestamp < $reports[$instance]['timestamp']) {
                            $reports[$instance] = [
                                'status' => $report['status'],
                                'errorType' => $report['errorType'],
                                'durationMs' => $report['durationMs'],
                                'stream' => $stream,
                                'timestamp' => $timestamp,
                            ];
                        }
                    }
                }
                foreach ($reports as $report) {
                    if ($report['status'] !== 'success') {
                        return [self::strip($report), null];
                    }
                }
                if ($reports !== [] && ($confirming || $lastAttempt)) {
                    return [self::earliest($reports), null];
                }
                $confirming = $reports !== [];
            } catch (AwsException $e) {
                if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                    return [$reports === [] ? null : self::earliest($reports), $e->getAwsErrorCode() ?? $e->getMessage()];
                }
            }
            if ($lastAttempt || $this->calls >= $this->callBudget) {
                break;
            }
            $this->sleeper->sleep(self::POLL_SECONDS);
        }

        return [$reports === [] ? null : self::earliest($reports), null];
    }

    /**
     * A Web Function's `platform.initReport` (JSON).
     *
     * @return array{instance: string, status: string, errorType: ?string, durationMs: ?int}
     */
    private static function jsonReport(string $message): array
    {
        $decoded = json_decode($message, true);
        $record = self::record(is_array($decoded) ? $decoded : []);
        return [
            'instance' => self::text($record['instanceId'] ?? null),
            'status' => self::text($record['status'] ?? null) ?: 'unknown',
            'errorType' => isset($record['errorType']) ? self::text($record['errorType']) : null,
            'durationMs' => is_numeric($duration = self::metrics($record)['totalDurationMs'] ?? null) ? (int) round((float) $duration) : null,
        ];
    }

    /**
     * A classic function's text REPORT line with an init: `REPORT RequestId: … Init Duration: 952.95 ms`,
     * with `Status: error  Error Type: …` when the init failed. Null for a line without an Init Duration.
     *
     * @return array{instance: string, status: string, errorType: ?string, durationMs: ?int}|null
     */
    private static function textReport(string $message): ?array
    {
        if (! str_starts_with(ltrim($message), 'REPORT ') || ! preg_match('/Init Duration: ([0-9.]+) ms/', $message, $duration)) {
            return null;
        }
        $failed = preg_match('/Status: (\S+)/', $message, $status) === 1 && $status[1] !== 'success';
        return [
            'instance' => '',
            'status' => $failed ? $status[1] : 'success',
            'errorType' => $failed && preg_match('/Error Type: (\S+)/', $message, $type) ? $type[1] : null,
            'durationMs' => (int) round((float) $duration[1]),
        ];
    }

    /**
     * Stream-name prefixes of the revision's instances: today's UTC date, plus the previous day
     * when the deploy started on another day or within a few minutes after midnight. A Web Function's
     * streams are `<date>/<function>[<revision>]…`; in event mode the classic web function's are
     * `<date>/[<version>]…`, the version the live alias points to.
     *
     * @return list<string>
     */
    private function streamPrefixes(AppConfig $config, string $revisionId, int $sinceMs): array
    {
        $name = $config->web->isEvent() ? '' : $config->functionName();
        $now = (int) floor($this->sleeper->now());
        $since = intdiv($sinceMs, 1000);
        $dates = [gmdate('Y/m/d', $now)];
        if (gmdate('Y/m/d', $since) !== $dates[0]) {
            $dates[] = gmdate('Y/m/d', $since);
        } elseif ($since % 86400 < self::MIDNIGHT_MARGIN_SECONDS) {
            $dates[] = gmdate('Y/m/d', $since - 86400);
        }
        return array_map(fn (string $date) => "$date/{$name}[{$revisionId}]", $dates);
    }

    /**
     * @param array<string, array{status: string, errorType: ?string, durationMs: ?int, stream: string, timestamp: int}> $reports
     * @return array{status: string, errorType: ?string, durationMs: ?int, stream: string}
     */
    private static function earliest(array $reports): array
    {
        uasort($reports, fn (array $a, array $b) => $a['timestamp'] <=> $b['timestamp']);
        return self::strip($reports[(string) array_key_first($reports)]);
    }

    /**
     * @param array{status: string, errorType: ?string, durationMs: ?int, stream: string, timestamp: int} $report
     * @return array{status: string, errorType: ?string, durationMs: ?int, stream: string}
     */
    private static function strip(array $report): array
    {
        unset($report['timestamp']);
        return $report;
    }

    private function group(AppConfig $config): string
    {
        // Event mode: the web function is a classic function with its classic group.
        if ($config->web->isEvent()) {
            return '/aws/lambda/' . $config->webFunctionName();
        }
        return '/aws/lambda/web/' . $config->functionName();
    }

    /** Counts a cold-start lookup call, or refuses it when the budget or the deadline is spent. */
    private function mayCall(): bool
    {
        if ($this->calls >= $this->callBudget || $this->sleeper->now() >= $this->deadline + self::GRACE_SECONDS) {
            return false;
        }
        $this->calls++;
        return true;
    }

    /**
     * Follows nextToken (bounded), since a page may be empty while matches remain: a search
     * walks the group's streams a batch at a time.
     *
     * @param list<string>|null $streams
     * @return list<array<string, mixed>>
     */
    private function filterAll(string $group, int $sinceMs, ?string $pattern, ?array $streams = null, ?string $streamPrefix = null, int $maxPages = self::MAX_PAGES, bool $budgeted = false): array
    {
        $rows = [];
        $token = null;
        for ($page = 0; $page < $maxPages; $page++) {
            if ($budgeted && ! $this->mayCall()) {
                break;
            }
            $params = ['logGroupName' => $group, 'startTime' => $sinceMs];
            if ($pattern !== null) {
                $params['filterPattern'] = $pattern;
            }
            if ($streams !== null) {
                $params['logStreamNames'] = $streams;
            }
            if ($streamPrefix !== null) {
                $params['logStreamNamePrefix'] = $streamPrefix;
            }
            if ($token !== null) {
                $params['nextToken'] = $token;
            }
            $result = $this->logs->filterLogEvents($params);
            array_push($rows, ...self::rows($result['events'] ?? []));
            $next = $result['nextToken'] ?? null;
            if (! is_string($next) || $next === '') {
                break;
            }
            $token = $next;
        }

        return $rows;
    }

    /** @return list<string> */
    private function tail(string $group, ?string $stream, int $sinceMs): array
    {
        try {
            $events = $stream !== null
                ? $this->logs->getLogEvents(['logGroupName' => $group, 'logStreamName' => $stream, 'limit' => 30, 'startFromHead' => false])['events'] ?? []
                : array_slice($this->filterAll($group, $sinceMs, null), -30);
        } catch (AwsException) {
            return [];
        }
        return array_map(fn (array $e) => rtrim(self::text($e['message'] ?? null)), self::rows($events));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function metrics(array $record): array
    {
        $metrics = $record['metrics'] ?? [];

        return is_array($metrics) ? self::stringKeyed($metrics) : [];
    }

    /**
     * @param array<mixed> $decoded
     * @return array<string, mixed>
     */
    private static function record(array $decoded): array
    {
        $record = $decoded['record'] ?? [];

        return is_array($record) ? self::stringKeyed($record) : [];
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $values): array
    {
        $keyed = [];
        foreach ($values as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $events): array
    {
        $rows = [];
        foreach (is_iterable($events) ? $events : [] as $event) {
            if (is_array($event)) {
                $rows[] = self::stringKeyed($event);
            }
        }

        return $rows;
    }
}
