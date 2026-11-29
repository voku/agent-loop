<?php

declare(strict_types=1);

namespace voku\AgentLoop\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Companion to the direct shape detector. Recognizes a local assignment
 * followed, in the same statement list, by a direct return/condition, in the
 * function body and in every nested block. It does not infer variable
 * provenance across intervening statements, sibling blocks or control flow,
 * and it leaves nested functions and closures to their own rule call.
 *
 * @implements Rule<FunctionLike>
 */
final class NoGitDirectoryShapeAliasRule implements Rule
{
    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    /** @return list<RuleError> */
    public function processNode(Node $node, Scope $scope): array
    {
        $namespace = $scope->getNamespace();
        if ($namespace !== null && str_starts_with($namespace, 'voku\\AgentLoop\\Tests')) {
            return [];
        }

        $errors = [];
        $this->scanStatementList($node->getStmts() ?? [], $errors);

        return $errors;
    }

    /**
     * @param array<Stmt> $statements
     * @param list<RuleError> $errors
     */
    private function scanStatementList(array $statements, array &$errors): void
    {
        $statements = array_values($statements);
        foreach ($statements as $index => $statement) {
            $this->scanNestedStatementLists($statement, $errors);
            $call = $this->aliasedIsDirCall($statement, $statements[$index + 1] ?? null);
            if ($call !== null) {
                $errors[] = RuleErrorBuilder::message(
                    'Do not infer Git repository state from is_dir(.git); a linked worktree stores .git as a file. Ask Git through GitWorkTree instead.',
                )->identifier('agentLoop.git.metadataShape')->line($call->getStartLine())->build();
            }
        }
    }

    /** @param list<RuleError> $errors */
    private function scanNestedStatementLists(Stmt $statement, array &$errors): void
    {
        if ($statement instanceof FunctionLike || $statement instanceof ClassLike) {
            return;
        }

        foreach ($statement->getSubNodeNames() as $name) {
            $child = $statement->{$name};
            if ($child instanceof Stmt) {
                $this->scanNestedStatementLists($child, $errors);
            } elseif (is_array($child) && $child !== [] && array_filter($child, static fn (mixed $item): bool => !$item instanceof Stmt) === []) {
                /** @var array<Stmt> $child */
                $this->scanStatementList($child, $errors);
            }
        }
    }

    private function aliasedIsDirCall(Stmt $statement, ?Stmt $next): ?FuncCall
    {
        if (!$statement instanceof Expression || !$statement->expr instanceof Assign) {
            return null;
        }
        $assignment = $statement->expr;
        if (
            !$assignment->var instanceof Variable
            || !is_string($assignment->var->name)
            || !NoGitDirectoryShapeAssumptionRule::namesGitMetadata($assignment->expr)
        ) {
            return null;
        }

        $call = match (true) {
            $next instanceof Return_ => $next->expr,
            $next instanceof If_ => $next->cond,
            default => null,
        };
        if ($call instanceof BooleanNot) {
            $call = $call->expr;
        }
        if (!$call instanceof FuncCall || !$call->name instanceof Name || strtolower($call->name->toString()) !== 'is_dir') {
            return null;
        }
        $argument = $call->getArgs()[0]->value ?? null;

        return $argument instanceof Variable && $argument->name === $assignment->var->name ? $call : null;
    }
}
