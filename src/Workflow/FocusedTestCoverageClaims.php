<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentRecallCompiler\Review\ReviewCoverageClaim;

/**
 * Coverage claims recorded with a carried focused-test revision (#1263): the implementing agent's assertion that
 * one added focused test covers one acceptance criterion, stored as the criterion's digest.
 *
 * A claim is unverified review input. It is never evidence, test-execution proof or approval; Recall owns its
 * rendering in the blind-spot review prompt, and Loop lists the same data in its review stage prompts.
 */
final class FocusedTestCoverageClaims
{
    /** The most claims one review accepts, as agent-recall-compiler (the owner) bounds review preparation. */
    public const int MAX_CLAIMS = ReviewCoverageClaim::MAX_PER_REVIEW;

    /** The digest a claim stores for an acceptance criterion: `sha256:` and the hex SHA-256 of its exact text. */
    public static function criterionDigest(string $criterion): string
    {
        return 'sha256:' . hash('sha256', $criterion);
    }

    /**
     * Resolve one `--add-scope-covers <test>=<criterion>` value, where `<criterion>` is a 1-based acceptance
     * criterion number or a `sha256:<64 hex>` criterion digest.
     *
     * @param list<string> $acceptanceCriteria
     *
     * @return array{path: string, criterion_sha256: string}
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $value, array $acceptanceCriteria): array
    {
        $separator = strrpos($value, '=');
        if ($separator === false || $separator === 0 || $separator === strlen($value) - 1) {
            throw new InvalidArgumentException('--add-scope-covers expects <test-path>=<criterion number or sha256:digest>, got: ' . InitConfigLoader::untrustedValue($value));
        }
        $path = TaskContractStore::normalizeScopePath(substr($value, 0, $separator));
        $reference = trim(substr($value, $separator + 1));
        if (preg_match('/\A[1-9][0-9]*\z/', $reference) === 1) {
            $criterion = $acceptanceCriteria[(int) $reference - 1]
                ?? throw new InvalidArgumentException(sprintf('--add-scope-covers names acceptance criterion %s, but the Contract has %d.', $reference, count($acceptanceCriteria)));

            return ['path' => $path, 'criterion_sha256' => self::criterionDigest($criterion)];
        }
        if (preg_match('/\Asha256:[a-f0-9]{64}\z/', $reference) !== 1) {
            throw new InvalidArgumentException('--add-scope-covers needs a criterion number or a sha256:<64 lowercase hex> digest, got: ' . InitConfigLoader::untrustedValue($reference));
        }
        if (self::criterionFor($reference, $acceptanceCriteria) === null) {
            throw new InvalidArgumentException('--add-scope-covers digest ' . $reference . ' matches no acceptance criterion of the Contract.');
        }

        return ['path' => $path, 'criterion_sha256' => $reference];
    }

    /**
     * Refuse claims that name a path outside the carried focused tests, a digest no acceptance criterion has, a
     * criterion the review prompt cannot quote, or the same (path, digest) pair twice, and more claims in total
     * than one review accepts.
     *
     * @param list<array{path: string, criterion_sha256: string}> $claims
     * @param list<string> $focusedPaths
     * @param list<string> $acceptanceCriteria
     *
     * @throws InvalidArgumentException
     */
    public static function assertValid(array $claims, array $focusedPaths, array $acceptanceCriteria): void
    {
        if (count($claims) > self::MAX_CLAIMS) {
            throw new InvalidArgumentException(sprintf('A Contract can hold at most %d coverage claims, the most one review accepts; this one would hold %d.', self::MAX_CLAIMS, count($claims)));
        }
        $seen = [];
        foreach ($claims as $claim) {
            if (!in_array($claim['path'], $focusedPaths, true)) {
                throw new InvalidArgumentException('Coverage claim path ' . InitConfigLoader::untrustedValue($claim['path']) . ' is not a carried focused test file.');
            }
            $criterion = self::criterionFor($claim['criterion_sha256'], $acceptanceCriteria)
                ?? throw new InvalidArgumentException('Coverage claim digest ' . InitConfigLoader::untrustedValue($claim['criterion_sha256']) . ' matches no acceptance criterion.');
            $key = $claim['path'] . "\0" . $claim['criterion_sha256'];
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Coverage claim for ' . InitConfigLoader::untrustedValue($claim['path']) . ' names the same acceptance criterion twice.');
            }
            $seen[$key] = true;
            // Recall's claim type bounds what a review prompt can quote; refuse here rather than at review time.
            ReviewCoverageClaim::withDigest($claim['path'], $criterion, $claim['criterion_sha256']);
        }
    }

    /**
     * The Contract's claims as Recall review input, each with the quoted criterion text it names.
     *
     * @return list<ReviewCoverageClaim>
     */
    public static function forContract(TaskContract $contract): array
    {
        $claims = [];
        foreach ($contract->coverageClaims() as $claim) {
            $criterion = self::criterionFor($claim['criterion_sha256'], $contract->acceptanceCriteria);
            if ($criterion !== null) {
                $claims[] = ReviewCoverageClaim::withDigest($claim['path'], $criterion, $claim['criterion_sha256']);
            }
        }

        return $claims;
    }

    /** @param list<string> $acceptanceCriteria */
    private static function criterionFor(string $digest, array $acceptanceCriteria): ?string
    {
        foreach ($acceptanceCriteria as $criterion) {
            if (hash_equals(self::criterionDigest($criterion), $digest)) {
                return $criterion;
            }
        }

        return null;
    }
}
