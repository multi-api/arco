<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\EventBridge\EventBridgeClient;
use Aws\EventBridge\Exception\EventBridgeException;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Config\AppConfig;

/**
 * The warm-up of event web mode: an EventBridge rule that invokes the web function's live alias with
 * {"arco":"warm"} every N minutes. The loop answers it without booting a request.
 */
final class WarmRule
{
    public const TARGET_ID = 'arco-web';
    public const STATEMENT_ID = 'arco-web-warm';
    public const INPUT = '{"arco":"warm"}';
    /** The rule's description: how the ownership guard recognises it. */
    public const MARKER = 'Arco: web warm-up';

    public function __construct(private readonly EventBridgeClient $events, private readonly LambdaClient $lambda)
    {
    }

    /** EventBridge rule names are unique per account and region, and at most 64 characters. */
    public static function name(AppConfig $config): string
    {
        $name = 'arco-' . $config->functionName() . '-web-warm';
        return strlen($name) <= 64 ? $name : substr($name, 0, 55) . '-' . substr(md5($name), 0, 8);
    }

    /**
     * Creates or updates the rule, points it at the web function's live alias and lets EventBridge invoke it.
     *
     * @param array<string, string> $tags
     */
    public function put(AppConfig $config, string $aliasArn, int $minutes, array $tags): void
    {
        $name = self::name($config);
        $rule = $this->events->putRule([
            'Name' => $name,
            'Description' => self::MARKER,
            'ScheduleExpression' => $minutes === 1 ? 'rate(1 minute)' : "rate($minutes minutes)",
            'State' => 'ENABLED',
            'Tags' => array_map(static fn (string $key, string $value): array => ['Key' => $key, 'Value' => $value], array_keys($tags), array_values($tags)),
        ]);
        $ruleArn = $rule['RuleArn'] ?? null;
        if (! is_string($ruleArn) || $ruleArn === '') {
            throw new \UnexpectedValueException('EventBridge returned no rule ARN.');
        }

        $targets = $this->events->putTargets([
            'Rule' => $name,
            'Targets' => [['Id' => self::TARGET_ID, 'Arn' => $aliasArn, 'Input' => self::INPUT]],
        ]);
        $failed = $targets['FailedEntries'] ?? [];
        if (is_array($failed) && $failed !== []) {
            $entry = is_array($failed[0] ?? null) ? $failed[0] : [];
            $message = $entry['ErrorMessage'] ?? $entry['ErrorCode'] ?? 'unknown error';
            throw new \RuntimeException('EventBridge refused the warm-up target: ' . (is_string($message) ? $message : 'unknown error'));
        }

        LambdaPermission::ensure($this->lambda, [
            'FunctionName' => $config->webFunctionName(),
            'Qualifier' => LambdaFunction::ALIAS,
            'StatementId' => self::STATEMENT_ID,
            'Action' => 'lambda:InvokeFunction',
            'Principal' => 'events.amazonaws.com',
            'SourceArn' => $ruleArn,
        ]);
    }

    /** Removes the target, the rule and the invoke permission; pieces already gone are fine. */
    public function delete(AppConfig $config): void
    {
        $name = self::name($config);
        self::ignoreMissing(fn () => $this->events->removeTargets(['Rule' => $name, 'Ids' => [self::TARGET_ID]]));
        self::ignoreMissing(fn () => $this->events->deleteRule(['Name' => $name]));
        self::ignoreMissing(fn () => $this->lambda->removePermission([
            'FunctionName' => $config->webFunctionName(),
            'Qualifier' => LambdaFunction::ALIAS,
            'StatementId' => self::STATEMENT_ID,
        ]));
    }

    /** @return array{arn: string, tags: array<string, string>}|null the rule's ARN and tags, or null when there is no rule */
    public function find(AppConfig $config): ?array
    {
        try {
            $arn = $this->events->describeRule(['Name' => self::name($config)])['Arn'] ?? null;
        } catch (EventBridgeException $e) {
            if ($e->getAwsErrorCode() === 'ResourceNotFoundException') {
                return null;
            }
            throw $e;
        }
        if (! is_string($arn) || $arn === '') {
            return null;
        }
        $tags = [];
        $listed = $this->events->listTagsForResource(['ResourceARN' => $arn])['Tags'] ?? [];
        foreach (is_array($listed) ? $listed : [] as $tag) {
            if (is_array($tag) && is_string($tag['Key'] ?? null) && is_string($tag['Value'] ?? null)) {
                $tags[$tag['Key']] = $tag['Value'];
            }
        }
        return ['arn' => $arn, 'tags' => $tags];
    }

    /** @param callable(): mixed $call */
    private static function ignoreMissing(callable $call): void
    {
        try {
            $call();
        } catch (EventBridgeException | LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }
}
