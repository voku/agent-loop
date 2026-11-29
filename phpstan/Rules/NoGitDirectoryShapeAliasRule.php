<?php

declare(strict_types=1);

namespace voku\AgentLoop\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Companion to the direct shape detector. Recognizes an adjacent local
 * assignment followed by a direct return/condition; does not infer
 * variable provenance across intervening statements or control flow.
 *
 * @implements Rule<FunctionLike>
 */
final class NoGitDirectoryShapeAliasRule implements Rule
{
    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    /** @return list<\PHPStan\Rules\RuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $namespace = $scope->getNamespace();
        if ($namespace !== null && str_starts_with($namespace, 'voku\\AgentLoop\\Tests')) {
            return [];
        }

        $statements = $node->getStmts() ?? [];
        $errors = [];
        foreach ($statements as $index => $statement) {
            if (!$statement instanceof Expression || !$statement->expr instanceof Assign) {
                continue;
            }
            $assignment = $statement->expr;
            if (
                !$assignment->var instanceof Variable
                || !is_string($assignment->var->name)
                || !NoGitDirectoryShapeAssumptionRule::namesGitMetadata($assignment->expr)
            ) {
                continue;
            }

            $next = $statements[$index + 1] ?? null;
            $call = match (true) {
                $next instanceof Return_ => $next->expr,
                $next instanceof If_ => $next->cond,
                default => null,
            };
            if (!$call instanceof FuncCall || !$call->name instanceof Name || strtolower($call->name->toString()) !== 'is_dir') {
                continue;
            }
            $argument = $call->getArgs()[0]->value ?? null;
            if (!$argument instanceof Variable || $argument->name !== $assignment->var->name) {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(
                'Do not infer Git repository state from is_dir(.git); a linked worktree stores .git as a file. Ask Git through GitWorkTree instead.',
            )->identifier('agentLoop.git.metadataShape')->line($call->getStartLine())->build();
        }

        return $errors;
    }
}
