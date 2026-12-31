<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Reviewable setup candidates derived only from bounded read-only evidence.
 *
 * A candidate is not an approved command, and this command never writes files.
 */
final readonly class InitPlanCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        try {
            $language = $this->requestedLanguage($tokens);
            echo json_encode($this->inspect($language), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        } catch (InvalidArgumentException | JsonException | RuntimeException $exception) {
            fwrite(\STDERR, '[FAIL] setup plan: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @return array{
     *   schema_version: 1,
     *   mode: 'read_only',
     *   evidence_sha256: string,
     *   proposals: list<array{
     *     id: string,
     *     kind: 'map_command'|'composer_script'|'package_script'|'project_check',
     *     owner: 'agent-map'|'composer'|'package.json'|'project',
     *     source: string|null,
     *     confidence: 'literal_config'|'declared_config'|'directory_presence'|'unverified_script_name'|'manifest_presence',
     *     current: null,
     *     proposed: string,
     *     requires_confirmation: true,
     *     execution: 'not_authorized',
     *     prerequisites: list<string>
     *   }>,
     *   file_changes: list<array{path: string, before: string|null, after: string|null}>,
     *   review_diffs: list<array{owner: 'agent-loop', target: '.agent-loop/init.json', pointer: '/prompting/language', before: string|null, before_source: string, after: string, requires_confirmation: true, execution: 'not_authorized'}>,
     *   review: array{required: true, applied: false, reason: string},
     *   warnings: list<string>
     * }
     */
    public function inspect(?string $requestedLanguage = null): array
    {
        $evidence = (new InitRecommendCommand($this->rootPath))->inspect();
        // A reviewed language diff is not interchangeable with a different request.
        // Keep the original evidence-only hash stable for plans without a language.
        $normalizedLanguage = $requestedLanguage === null ? null : $this->normalizeLanguage($requestedLanguage);
        // The first file of a language comes and goes with ordinary work and proposes nothing, and the questions only
        // restate the rest, so neither makes a reviewed plan outdated.
        $reviewed = $evidence;
        unset($reviewed['languages'], $reviewed['questions']);
        $reviewed['quality']['project_checks'] = array_column($evidence['quality']['project_checks'], 'source', 'command');
        $digestInput = $normalizedLanguage === null
            ? $reviewed
            : ['evidence' => $reviewed, 'requested_language' => $normalizedLanguage];
        $encoded = json_encode($digestInput, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $proposals = [];
        $mapProposal = $this->mapProposal($evidence['map']['command'], $evidence['map']['source']);
        if ($mapProposal !== null) {
            $proposals[] = $mapProposal;
        }

        array_push($proposals, ...$this->composerProposals(
            $evidence['quality']['composer_scripts'],
            $evidence['quality']['source'],
        ));
        array_push($proposals, ...$this->packageProposals(
            $evidence['quality']['package_scripts'] ?? [],
            $evidence['quality']['package_source'] ?? null,
        ));
        foreach ($evidence['quality']['project_checks'] as $check) {
            $proposals[] = [
                'id' => 'project.check.' . $check['command'],
                'kind' => 'project_check',
                'owner' => 'project',
                'source' => $check['source'],
                'confidence' => 'manifest_presence',
                'current' => null,
                'proposed' => $check['command'],
                'requires_confirmation' => true,
                'execution' => 'not_authorized',
                'prerequisites' => [
                    'Read what the command runs in this project and what it needs installed.',
                    'Authorize the exact execution command separately.',
                ],
            ];
        }

        return [
            'schema_version' => 1,
            'mode' => 'read_only',
            'evidence_sha256' => hash('sha256', $encoded),
            'proposals' => $proposals,
            'file_changes' => [],
            'review_diffs' => $this->languageDiff(
                $requestedLanguage,
                $evidence['prompting']['language'],
                $evidence['prompting']['source'],
                $evidence['warnings'],
            ),
            'review' => [
                'required' => true,
                'applied' => false,
                'reason' => 'No configuration diff or command execution is authorized by setup evidence. Existing project-owned values, exclusions, and the review budget are unchanged.',
            ],
            'warnings' => $evidence['warnings'],
        ];
    }

    /**
     * Preview one typed planning setting against the exact working config and committed review policy.
     *
     * @return array{evidence_sha256: string, before: mixed, after: string}
     */
    public function inspectPlanning(string $key, string $value): array
    {
        if (!in_array($key, InitReviewPolicySettings::PLANNING_KEYS, true)) {
            throw new InvalidArgumentException('Unknown planning setting.');
        }
        $head = \voku\AgentLoop\GitWorkTree::headCommit($this->rootPath);
        $review = new InitReviewPolicySettings($this->rootPath);
        $allowed = $key === 'prose_review_profile'
            ? ['project_default', ...$review->planningProseProfiles($head)]
            : InitReviewPolicySettings::PLANNING_VALUES[$key];
        $path = $this->rootPath . '/.agent-loop/init.json';
        if (is_link($path) || !is_file($path) || filesize($path) > 1048576) {
            throw new RuntimeException('An existing regular bounded init.json is required.');
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new RuntimeException('Cannot read init.json.');
        }
        $workingReview = InitReviewPolicySettings::workingTreePolicyFromContent($raw);
        if ($key === 'prose_review_profile' && $workingReview['required_reviewers'] !== null) {
            $allowed = array_values(array_diff($allowed, ['manual']));
        }
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('Planning choice is invalid or prohibited by the review policy.');
        }
        $root = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        if (!$root instanceof \stdClass || (isset($root->planning) && !$root->planning instanceof \stdClass)) {
            throw new RuntimeException('Project config or planning section is not an object.');
        }
        $before = $root->planning->{$key} ?? null;
        return [
            'evidence_sha256' => hash('sha256', json_encode([$head, $raw, $key, $value], JSON_THROW_ON_ERROR)),
            'before' => $before,
            'after' => $value,
        ];
    }

    /**
     * @return array{
     *   id: 'map.scope',
     *   kind: 'map_command',
     *   owner: 'agent-map',
     *   source: string|null,
     *   confidence: 'literal_config'|'declared_config'|'directory_presence',
     *   current: null,
     *   proposed: string,
     *   requires_confirmation: true,
     *   execution: 'not_authorized',
     *   prerequisites: list<string>
     * }|null
     */
    private function mapProposal(?string $command, ?string $source): ?array
    {
        if ($command === null) {
            return null;
        }

        $confidence = match ($source) {
            'directory-presence' => 'directory_presence',
            'composer.json' => 'declared_config',
            'composer.json:autoload-dev' => 'declared_config',
            default => 'literal_config',
        };

        return [
            'id' => 'map.scope',
            'kind' => 'map_command',
            'owner' => 'agent-map',
            'source' => $source,
            'confidence' => $confidence,
            'current' => null,
            'proposed' => $command,
            'requires_confirmation' => true,
            'execution' => 'not_authorized',
            'prerequisites' => [
                'Confirm the proposed repository scope and index cost.',
                'Run the command only after explicit approval.',
            ],
        ];
    }

    /**
     * @param list<string> $scriptNames
     * @return list<array{
     *   id: string,
     *   kind: 'composer_script',
     *   owner: 'composer',
     *   source: string|null,
     *   confidence: 'unverified_script_name',
     *   current: null,
     *   proposed: string,
     *   requires_confirmation: true,
     *   execution: 'not_authorized',
     *   prerequisites: list<string>
     * }>
     */
    private function composerProposals(array $scriptNames, ?string $source): array
    {
        $proposals = [];

        foreach ($scriptNames as $scriptName) {
            $proposals[] = [
                'id' => 'composer.script.' . $scriptName,
                'kind' => 'composer_script',
                'owner' => 'composer',
                'source' => $source,
                'confidence' => 'unverified_script_name',
                'current' => null,
                'proposed' => $scriptName,
                'requires_confirmation' => true,
                'execution' => 'not_authorized',
                'prerequisites' => [
                    'Inspect the complete Composer script body and CI dependencies.',
                    'Authorize the exact execution command separately.',
                ],
            ];
        }

        return $proposals;
    }

    /**
     * package.json script names, in the shape Composer quality scripts are proposed.
     *
     * @param list<string> $scriptNames
     * @return list<array{
     *   id: string,
     *   kind: 'package_script',
     *   owner: 'package.json',
     *   source: string|null,
     *   confidence: 'unverified_script_name',
     *   current: null,
     *   proposed: string,
     *   requires_confirmation: true,
     *   execution: 'not_authorized',
     *   prerequisites: list<string>
     * }>
     */
    private function packageProposals(array $scriptNames, ?string $source): array
    {
        $proposals = [];

        foreach ($scriptNames as $scriptName) {
            $proposals[] = [
                'id' => 'package.script.' . $scriptName,
                'kind' => 'package_script',
                'owner' => 'package.json',
                'source' => $source,
                'confidence' => 'unverified_script_name',
                'current' => null,
                'proposed' => $scriptName,
                'requires_confirmation' => true,
                'execution' => 'not_authorized',
                'prerequisites' => [
                    'Inspect the complete package.json script body and its dependencies.',
                    'Authorize the exact execution command separately.',
                ],
            ];
        }

        return $proposals;
    }

    /**
     * @param list<string> $tokens
     */
    private function requestedLanguage(array $tokens): ?string
    {
        $language = null;
        $seenFormat = false;

        foreach ($tokens as $token) {
            if ($token === '--format=json' && !$seenFormat) {
                $seenFormat = true;

                continue;
            }

            if (str_starts_with($token, '--language=') && $language === null) {
                $language = $this->normalizeLanguage(substr($token, strlen('--language=')));

                continue;
            }

            throw new InvalidArgumentException('supported options are --format=json and --language=<BCP47>, each at most once.');
        }

        return $language;
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<array{owner: 'agent-loop', target: '.agent-loop/init.json', pointer: '/prompting/language', before: string|null, before_source: string, after: string, requires_confirmation: true, execution: 'not_authorized'}>
     */
    private function languageDiff(?string $requestedLanguage, string $currentLanguage, string $source, array $warnings): array
    {
        if ($requestedLanguage === null) {
            return [];
        }

        $language = $this->normalizeLanguage($requestedLanguage);
        foreach ($warnings as $warning) {
            if (str_contains($warning, 'setup config:')) {
                throw new RuntimeException('Cannot propose a language change while setup config validation has warnings.');
            }
        }

        if ($language === $currentLanguage) {
            return [];
        }

        return [[
            'owner' => 'agent-loop',
            'target' => '.agent-loop/init.json',
            'pointer' => '/prompting/language',
            'before' => $source === 'default' ? null : $currentLanguage,
            'before_source' => $source,
            'after' => $language,
            'requires_confirmation' => true,
            'execution' => 'not_authorized',
        ]];
    }

    private function normalizeLanguage(string $language): string
    {
        if (strlen($language) > 35 || preg_match('/\\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\\z/', $language) !== 1) {
            throw new InvalidArgumentException('language must be a BCP 47 language tag accepted by setup config.');
        }

        return strtolower($language);
    }
}
