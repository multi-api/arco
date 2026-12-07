<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;

/**
 * Adds a resource-policy statement to a function alias and keeps it right: a statement that already exists for the
 * same SourceArn is left alone, one for another SourceArn is replaced, and a conflict with no such statement
 * (Lambda busy updating the function) is raised.
 */
final class LambdaPermission
{
    /**
     * @param array{FunctionName: string, Qualifier: string, StatementId: string, Action: string, Principal: string, SourceArn: string} $permission
     */
    public static function ensure(LambdaClient $lambda, array $permission): void
    {
        try {
            $lambda->addPermission($permission);
            return;
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceConflictException') {
                throw $e;
            }
            $current = self::sourceArn($lambda, $permission['FunctionName'], $permission['Qualifier'], $permission['StatementId']);
            if ($current === null) {
                throw $e;
            }
            if ($current === $permission['SourceArn']) {
                return;
            }
        }
        $lambda->removePermission(['FunctionName' => $permission['FunctionName'], 'Qualifier' => $permission['Qualifier'], 'StatementId' => $permission['StatementId']]);
        $lambda->addPermission($permission);
    }

    /** The SourceArn of the statement, '' when it has none, or null when the statement (or the policy) is missing. */
    private static function sourceArn(LambdaClient $lambda, string $function, string $qualifier, string $statementId): ?string
    {
        try {
            $policy = $lambda->getPolicy(['FunctionName' => $function, 'Qualifier' => $qualifier])['Policy'] ?? null;
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() === 'ResourceNotFoundException') {
                return null;
            }
            throw $e;
        }
        $document = is_string($policy) ? json_decode($policy, true) : null;
        $statements = is_array($document) ? ($document['Statement'] ?? []) : [];
        foreach (is_array($statements) ? $statements : [] as $statement) {
            if (! is_array($statement) || ($statement['Sid'] ?? null) !== $statementId) {
                continue;
            }
            $condition = $statement['Condition'] ?? [];
            $arn = is_array($condition) && is_array($condition['ArnLike'] ?? null) ? ($condition['ArnLike']['AWS:SourceArn'] ?? null) : null;
            return is_string($arn) ? $arn : '';
        }
        return null;
    }
}
