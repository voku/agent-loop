<?php

declare(strict_types=1);

namespace voku\AgentLoop\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Recall owns the filenames inside a compiled Recall output directory.
 *
 * Production code that appends one of them to a directory by hand silently
 * keeps working after Recall renames or reshapes the artifact, and tends to
 * re-implement reading policy (for example treating a corrupt plan as absent).
 * Ask the owner's typed path accessor or reader instead.
 *
 * A value is a path to such a file when it has no whitespace (prose that merely
 * mentions a file is left alone) and either is the filename, optionally with a
 * leading slash, or ends in `/<filename>`. The value comes from the literal
 * itself, from the trailing literal part of an interpolated string, or, for a
 * concatenation, from PHPStan's own constant-string inference; there is no
 * separate string evaluator, so a value PHPStan cannot resolve is not checked.
 * A concatenation is reported only when no operand already is such a path, so
 * one hand-built path gives one error. The generic names `meta.json` and
 * `system.md` in a literal multi-segment path count only below a `recall`
 * segment or after a variable directory (`%s/`, `{$dir}/`): another owner
 * may use the same name for its own file.
 *
 * @implements Rule<Expr>
 */
final class NoOwnerArtifactFilenameLiteralRule implements Rule
{
    /**
     * Every filename `CompiledRecallOutputPaths` owns.
     *
     * @var non-empty-list<non-empty-string>
     */
    private const array OWNER_ARTIFACTS = [
        'meta.json',
        'system.md',
        'validation-plan.md',
        'facts.json',
        'recall.bundle.json',
        'selection-report.json',
        'recall-log.draft.json',
        'feedback-assessment.draft.json',
        'verification-plan.json',
        'verification-key.json',
    ];

    /** @var non-empty-list<non-empty-string> */
    private const array GENERIC_ARTIFACTS = ['meta.json', 'system.md'];

    /** @var non-empty-list<non-empty-string> */
    private const array NON_PRODUCTION_NAMESPACES = [
        'voku\\AgentLoop\\Tests',
        'voku\\AgentLoop\\PHPStan',
        'voku\\AgentLoop\\Dogfood',
        'voku\\AgentLoop\\Context',
    ];

    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * @return list<\PHPStan\Rules\RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isProductionNamespace($scope->getNamespace())) {
            return [];
        }

        $filename = match (true) {
            $node instanceof String_ => $this->ownerArtifact($node->value),
            $node instanceof InterpolatedString => $this->interpolatedOwnerArtifact($node),
            $node instanceof Concat => $this->concatenatedOwnerArtifact($node, $scope),
            default => null,
        };
        if ($filename === null) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf(
            'Production code must not build Recall-owned artifact path %s by hand. Ask the agent-recall-compiler path accessor or reader instead.',
            $filename,
        ))->identifier('agentLoop.recall.ownerArtifactFilename')->build()];
    }

    private function isProductionNamespace(?string $namespace): bool
    {
        if ($namespace === null || !self::isWithin($namespace, 'voku\\AgentLoop')) {
            return false;
        }

        foreach (self::NON_PRODUCTION_NAMESPACES as $excluded) {
            if (self::isWithin($namespace, $excluded)) {
                return false;
            }
        }

        return true;
    }

    private static function isWithin(string $namespace, string $root): bool
    {
        return $namespace === $root || str_starts_with($namespace, $root . '\\');
    }

    private function interpolatedOwnerArtifact(InterpolatedString $node): ?string
    {
        $last = $node->parts[array_key_last($node->parts)] ?? null;
        if (!$last instanceof InterpolatedStringPart || count($node->parts) < 2) {
            return null;
        }

        // `"{$dir}/system.md"`: the directory before the literal tail is a variable.
        return $this->ownerArtifact($last->value, true);
    }

    private function concatenatedOwnerArtifact(Concat $node, Scope $scope): ?string
    {
        foreach ([$node->left, $node->right] as $operand) {
            foreach ($scope->getType($operand)->getConstantStrings() as $value) {
                if ($this->ownerArtifact($value->getValue()) !== null) {
                    return null; // the operand reports itself
                }
            }
        }

        foreach ($scope->getType($node)->getConstantStrings() as $value) {
            $filename = $this->ownerArtifact($value->getValue());
            if ($filename !== null) {
                return $filename;
            }
        }

        return null;
    }

    private function ownerArtifact(string $value, bool $variableDirectory = false): ?string
    {
        if ($value === '' || preg_match('/\s/', $value) === 1) {
            return null;
        }

        $path = ltrim($value, '/');
        if (in_array($path, self::OWNER_ARTIFACTS, true)) {
            return $path;
        }

        $separator = strrpos($path, '/');
        if ($separator === false) {
            return null;
        }

        $filename = substr($path, $separator + 1);
        if (!in_array($filename, self::OWNER_ARTIFACTS, true)) {
            return null;
        }
        if (!in_array($filename, self::GENERIC_ARTIFACTS, true)) {
            return $filename;
        }

        $directory = substr($path, 0, $separator);
        $variableDirectory = $variableDirectory || str_contains($directory, '%');

        return $variableDirectory || in_array('recall', explode('/', $directory), true) ? $filename : null;
    }
}
