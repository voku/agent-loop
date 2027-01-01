<?php

declare(strict_types=1);

/**
 * Repository self-dogfood: agent-loop governs and validates its own diff.
 *
 * Was Bash. The move is not about portability - Git for Windows ships bash -
 * but about testability: every decision this gate makes now lives in
 * src/Dogfood/ with unit tests, and the two defects it shipped this month were
 * both in decisions a shell script could not test.
 *
 * This file is deliberately orchestration only. It runs commands, writes
 * evidence and reports; anything it decides, it asks a tested class.
 */

use voku\AgentLearning\AppliedGuidanceMaintenanceInspector;
use voku\AgentLoop\Dogfood\SelfShapeMaintenanceApprovalGate;
use voku\AgentLoop\Dogfood\SelfShapeMaintenanceGitHubReader;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Dogfood\RecallOutcomeDraft;
use voku\AgentLoop\Dogfood\RunProjectionAssertion;
use voku\AgentLoop\Dogfood\SelfShapeEvidence;
use voku\AgentLoop\Dogfood\SelfShapeGitChangedPaths;
use voku\AgentLoop\Dogfood\SelfShapeMapScope;
use voku\AgentLoop\Dogfood\SelfShapeRunRecovery;
use voku\AgentLoop\ProjectLayout;
use voku\AgentSession\SessionStore;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

const TASK = 'SELF-SHAPE';
const PLANNER = 'agent-loop-self-shape';
// The observed validation this lifecycle records. Not `composer ci`: the CI
// `tests (8.3, …)` jobs already run that on the same exact head and PHP version in
// the same workflow run, and a second full run here added no evidence. This
// proves the observe-and-record mechanics, not the repository gate.
const VALIDATION = ['composer', 'validate', '--strict'];

$options = [
    'base-ref' => getenv('GITHUB_BASE_REF') ?: 'main',
    'goal' => getenv('SELF_SHAPE_GOAL') ?: 'Govern and validate the current agent-loop diff through agent-loop itself.',
    'approver' => getenv('SELF_SHAPE_APPROVER') ?: 'ci-self-shape-approval-fixture',
    'pr-number' => getenv('SELF_SHAPE_PR_NUMBER') ?: '',
];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(base-ref|goal|approver|pr-number)=(.*)$/', $argument, $matches) !== 1) {
        fwrite(STDERR, 'Unknown option: ' . $argument . "\n");
        exit(2);
    }
    $options[$matches[1]] = $matches[2];
}

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

if (preg_match('#^[A-Za-z0-9._/-]+$#', $options['base-ref']) !== 1 || str_contains($options['base-ref'], '..')) {
    $fail('Invalid --base-ref value: ' . $options['base-ref']);
}
if (trim($options['goal']) === '') {
    $fail('Self-shape requires a non-empty goal.');
}
if (trim($options['approver']) === '' || $options['approver'] === PLANNER) {
    $fail('Self-shape approval fixture must name an actor distinct from the planner.');
}
if ($options['pr-number'] !== '' && preg_match('/^\d+$/', $options['pr-number']) !== 1) {
    $fail('Invalid --pr-number value: ' . $options['pr-number']);
}

$runner = new ProcessRunner($root);
$git = static fn (array $arguments): string => trim($runner->mustRun(['git', ...array_values($arguments)])['stdout']);
// Deliberately without `-n`, unlike the repository's *validation* subprocesses.
// The hermeticity rule exists so a `php -l` check cannot be swayed by a
// machine-local php.ini; it does not follow that our own CLI should run
// without one. agent-loop needs mbstring, which `-n` removes, so applying the
// rule here replaced an ambient-configuration risk with a hard failure.
$loop = static fn (array $arguments): array => $runner->mustRun([PHP_BINARY, 'bin/agent-loop', ...array_values($arguments)]);

$sessionToDrop = (new SelfShapeRunRecovery())->sessionToDrop(
    (new SessionStore())->all((new ProjectLayout($root))->sessionsRoot()),
    TASK,
    PLANNER,
);
if ($sessionToDrop !== null) {
    echo '[WARN] self-shape: dropping abandoned governed Session ' . $sessionToDrop . PHP_EOL;
    $loop(['session', 'close', $sessionToDrop, '--status', 'dropped']);
}

$base = $git(['merge-base', 'HEAD', 'origin/' . $options['base-ref']]);
$head = $git(['rev-parse', 'HEAD']);

$lines = static fn (string $output): array => array_values(array_filter(array_map('trim', explode("\n", $output))));
$changedFiles = (new SelfShapeGitChangedPaths($runner))->between($base, 'HEAD');
if ($changedFiles === []) {
    $fail('Self-shape requires at least one changed file between the merge-base and HEAD.');
}

try {
    $evidence = SelfShapeEvidence::fromRepository(
        $root,
        $lines($git(['diff', '--name-only', '--diff-filter=AR', $base, 'HEAD', '--', '.agent-loop/learning/findings'])),
        $runner->run(['git', 'diff', '--quiet', $base, 'HEAD', '--', 'MEMORY.md'])['exit_code'] !== 0,
    );
} catch (RuntimeException $exception) {
    $fail($exception->getMessage());
}
$verifiedMaintenance = false;
if ($runner->run(['git', 'diff', '--quiet', $base, 'HEAD', '--', 'MEMORY.md'])['exit_code'] !== 0
    && $evidence->recordedFindingIds() === []
    && $options['pr-number'] !== '') {
    $repository = getenv('GITHUB_REPOSITORY');
    $prHead = getenv('SELF_SHAPE_HEAD_SHA');
    if (!is_string($repository) || $repository === ''
        || !is_string($prHead) || preg_match('/\A[a-f0-9]{40}\z/', $prHead) !== 1) {
        $fail('MEMORY maintenance needs the trusted GitHub repository and PR-head context.');
    }

    // GitHub's pull_request checkout is normally a synthetic merge commit.
    // The review must bind to the real PR head, not that merge commit.
    $checkoutHead = $git(['rev-parse', 'HEAD']);
    $mergeSecondParent = $runner->run(['git', 'rev-parse', 'HEAD^2']);
    $secondParent = $mergeSecondParent['exit_code'] === 0 ? trim($mergeSecondParent['stdout']) : '';
    if ($prHead !== $checkoutHead && $prHead !== $secondParent) {
        $fail('PR-head review SHA is not the checked-out direct or merge parent commit.');
    }
    // The checkout may be GitHub's synthetic PR merge commit. Its merge-base
    // against origin/main is the current main tip, not the PR head's ancestor.
    // Bind the human review to the actual PR branch diff instead.
    $reviewBase = $git(['merge-base', $prHead, 'origin/' . $options['base-ref']]);

    $reviews = (new SelfShapeMaintenanceGitHubReader($runner))->findAll(
        $repository,
        (int) $options['pr-number'],
        $prHead,
    );
    if ($reviews !== []) {
        $temporary = sys_get_temp_dir() . '/agent-loop-memory-proof-' . bin2hex(random_bytes(8));
        if (!mkdir($temporary, 0o700)) {
            $fail('Unable to allocate independent Learning proof worktrees.');
        }
        $baseCheckout = $temporary . '/base';
        $headCheckout = $temporary . '/head';
        try {
            $runner->mustRun(['git', 'worktree', 'add', '--detach', $baseCheckout, $reviewBase]);
            $runner->mustRun(['git', 'worktree', 'add', '--detach', $headCheckout, $prHead]);
            $ownerProof = (new AppliedGuidanceMaintenanceInspector())->inspect(
                $baseCheckout . '/.agent-loop/learning',
                $headCheckout . '/.agent-loop/learning',
                'MEMORY.md',
            );
            $scope = (new SelfShapeGitChangedPaths($runner))->between($reviewBase, $prHead);
            $diffHash = hash('sha256', $runner->mustRun([
                'git', '-c', 'diff.noprefix=false', '-c', 'diff.mnemonicPrefix=false',
                'diff', '--no-ext-diff', '--no-textconv', '--no-color', '--no-renames',
                '--diff-algorithm=myers', '--binary', $reviewBase, $prHead, '--',
            ])['stdout']);
            $approvalGate = new SelfShapeMaintenanceApprovalGate();
            foreach ($reviews as $review) {
                if (!$approvalGate->matches($ownerProof, $review, $reviewBase, $prHead, $diffHash, $scope)) {
                    continue;
                }

                $verifiedMaintenance = true;
                echo '[OK] exact-diff existing-guidance maintenance attributed to GitHub review: '
                    . $review->commentUrl . PHP_EOL;
                break;
            }
        } finally {
            $runner->run(['git', 'worktree', 'remove', '--force', $headCheckout]);
            $runner->run(['git', 'worktree', 'remove', '--force', $baseCheckout]);
            rmdir($temporary);
        }
    }
}
$learningStatus = $evidence->learningStatus($verifiedMaintenance);

if (!is_dir($root . '/build') && !mkdir($root . '/build', 0o775, true) && !is_dir($root . '/build')) {
    $fail('Unable to create build/.');
}
$rawDiff = 'build/self-shape-raw.diff';
file_put_contents($root . '/' . $rawDiff, $runner->mustRun(['git', 'diff', '--no-ext-diff', '--binary', $base, 'HEAD', '--'])['stdout']);
if (filesize($root . '/' . $rawDiff) === 0) {
    $fail('Self-shape raw diff evidence is empty.');
}

$planGoal = $options['pr-number'] === ''
    ? $options['goal']
    : sprintf('PR #%s: %s', $options['pr-number'], $options['goal']);

$json = static function (string $path, array $data): void {
    file_put_contents(
        $path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
    );
};
$json($root . '/build/self-shape-input.json', [
    'task' => TASK,
    'planner' => PLANNER,
    'dogfood_mode' => 'deterministic_lifecycle',
    'capabilities' => [
        'map_built_before_recall_compile' => true,
        'recall_compile' => 'exercised',
        'recall_system_consumption_by_agent' => 'not_exercised',
        'host_skill_consumption' => 'not_exercised',
        'local_git_hooks' => 'not_exercised',
    ],
    'approval' => [
        'actor' => $options['approver'],
        'evidence_kind' => 'ci_pr_author_fixture',
        'independent_human_review' => false,
    ],
    'base' => $base,
    'head' => $head,
    'pr_number' => $options['pr-number'] === '' ? null : (int) $options['pr-number'],
    'goal' => $planGoal,
    'changed_files' => $changedFiles,
    'raw_diff' => $rawDiff,
]);

$loop(['learn', 'validate', '--root', '.agent-loop/learning']);
$runner->mustRun([
    PHP_BINARY,
    'vendor/bin/agent-learning',
    'lineage-rebuild',
    '--root=.agent-loop/learning',
    '--project-root=' . $root,
]);

// `enter` compiles Recall. Build both map layers first or the governed briefing
// cannot consume repository evidence that appears only after approval. Stable
// roots keep broad discovery useful while changed PHP outside those roots must
// be indexed explicitly so approval and the map observe the same governed scope.
$mapPaths = (new SelfShapeMapScope())->paths($changedFiles, $root);
$loop(['map', 'build', '--paths=' . implode(',', $mapPaths)]);
$loop(['map', 'search-index', 'build']);

$plan = ['workflow', 'plan', TASK, '--by', PLANNER, '--base-commit', $base];
foreach ($changedFiles as $file) {
    $plan = [...$plan, '--file', $file];
}
$loop([
    ...$plan,
    '--goal', $planGoal,
    '--non-goal', 'Do not mutate the PR checkout, move package ownership, auto-promote findings to durable memory, or represent the CI approval fixture as independent human review.',
    '--validation', implode(' ', VALIDATION),
    '--behavior-anchor', 'real pull-request diff -> durable Contract -> governed Run -> bounded context -> observed validation -> review -> durable Learning decision -> Verification receipt -> pruneable Session',
]);
$contractPath = $root . '/.agent-loop/contracts/' . TASK . '/contract.json';
$contractContents = file_get_contents($contractPath);
if (!is_string($contractContents)) {
    $fail('Self-shape could not read the planned Contract.');
}
$contract = json_decode($contractContents, true, 512, JSON_THROW_ON_ERROR);
if (!is_array($contract) || !is_int($contract['revision'] ?? null) || $contract['revision'] < 1) {
    $fail('Self-shape planned Contract has no valid revision.');
}
$loop(['workflow', 'approve', TASK, '--revision', (string) $contract['revision'], '--by', $options['approver']]);
// This lifecycle harness has no separate host-agent reviewer process. Select
// manual explicitly so prompt generation cannot masquerade as semantic review;
// the standard-profile reviewer path is exercised by governed execution-contract
// dogfood and remains the default for ordinary Runs.
$loop(['workflow', 'execution-profile', TASK, '--profile', 'manual', '--by', PLANNER]);
// Approval records the Contract authority. The governed Run, Session and Recall
// output that every projection below reads are prepared by `enter`.
$loop(['enter', TASK]);

$decode = static function (string $raw) use ($fail): array {
    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $fail('Expected JSON from agent-loop: ' . $exception->getMessage());
    }

    if (!is_array($decoded)) {
        $fail('Expected a JSON object from agent-loop.');
    }

    return $decoded;
};

$report = $decode($loop(['workflow', 'report', TASK, '--format', 'json'])['stdout']);
$metaPath = $report['recall']['meta_path'] ?? null;
if (!is_string($metaPath) || $metaPath === '') {
    $fail('Unable to resolve the Recall output root from agent-loop.');
}
$recallRoot = dirname($metaPath, 2);

$statusBefore = $decode($loop(['workflow', 'status', TASK, '--details', '--format', 'json'])['stdout']);
$runId = $statusBefore['manifest']['run_id'] ?? null;
if (!is_string($runId) || !str_starts_with($runId, 'run:')) {
    $fail('Unable to resolve the governed Run id.');
}
// Asked, not assumed. This was pinned to 1, which is right on a fresh CI
// checkout and wrong the moment a Contract is revised: the observation then
// attaches to a superseded revision and `workflow close` reports the validation
// evidence as missing, with nothing pointing at the revision as the cause.
$contractRevision = $statusBefore['manifest']['references']['contract']['revision'] ?? null;
if (!is_int($contractRevision) || $contractRevision < 1) {
    $fail('Unable to resolve the approved Contract revision.');
}

$loop([
    'session', 'checkpoint', TASK,
    '--title', 'CI approval fixture boundary',
    '--body', sprintf(
        "The approval transition was exercised with '%s'. This proves gate mechanics only; it is not independent human review evidence for the pull request.",
        $options['approver'],
    ),
]);
file_put_contents($root . '/build/self-shape-context.json', $loop(['workflow', 'context', TASK, '--format', 'json'])['stdout']);

$startedMs = (int) round(microtime(true) * 1000);
$validation = $runner->run([...VALIDATION, '--no-ansi']);
$durationMs = (int) round(microtime(true) * 1000) - $startedMs;
echo $validation['stdout'], $validation['stderr'];
if ($validation['exit_code'] !== 0) {
    $fail(implode(' ', VALIDATION) . ' failed with exit ' . $validation['exit_code'] . '.');
}

$loop([
    'session', 'validation', 'record', TASK,
    '--contract-revision', (string) $contractRevision,
    '--command', implode(' ', VALIDATION),
    '--status', 'passed',
    '--exit-code', '0',
    '--duration-ms', (string) $durationMs,
    '--by', PLANNER,
]);

// `review blindspots` exits 1 on a fail status; before close-out evidence
// exists a warn is expected, so the first pass is informational.
$runner->run([PHP_BINARY, 'bin/agent-loop', 'review', 'blindspots', TASK]);
$outcomeDraft = $recallRoot . '/' . TASK . '/recall-log.draft.json';
$withheldCount = RecallOutcomeDraft::withholdInFile(
    $outcomeDraft,
    'The self-shape runner compiles Recall to exercise the governed lifecycle and never reads system.md, so it has no evidence about whether the selected guidance helped.',
);
echo '[OK] self-shape: withheld ' . $withheldCount . ' compiled guidance judgement(s); selection is still recorded.' . "\n";
$loop([
    'recall', 'log-outcome',
    '--root', '.agent-loop/learning',
    '--draft', $outcomeDraft,
    '--by', PLANNER,
    '--commit', $head,
]);
$loop([
    'session', 'checkpoint', TASK,
    '--title', 'Review close-out',
    '--body', 'Recall outcomes were logged and the deterministic blind-spot report was inspected against ' . $base . '.',
]);
$runner->run([PHP_BINARY, 'bin/agent-loop', 'review', 'blindspots', TASK]);
$loop(['review', 'code', TASK]);

$reviewBeforeHumanRender = $decode($loop(['workflow', 'report', TASK, '--format', 'json'])['stdout'])['review'] ?? null;
if (!is_array($reviewBeforeHumanRender)) {
    $fail('Unable to read review identity before human review rendering.');
}
$loop(['workflow', 'review', TASK]);
$humanReview = $recallRoot . '/' . TASK . '/reviews/' . TASK . '.human.html';
$humanReviewHtml = is_file($humanReview) ? file_get_contents($humanReview) : false;
if (!is_string($humanReviewHtml) || $humanReviewHtml === '') {
    $fail('Missing human review workbench: ' . $humanReview);
}
if (!str_contains($humanReviewHtml, 'Human review workbench.') || !str_contains($humanReviewHtml, 'Full scoped diff')) {
    $fail('Human review workbench is missing its review identity or diff sections.');
}
$reviewAfterHumanRender = $decode($loop(['workflow', 'report', TASK, '--format', 'json'])['stdout'])['review'] ?? null;
if ($reviewBeforeHumanRender !== $reviewAfterHumanRender) {
    $fail('Human review rendering changed authoritative review state.');
}

$codeReviewPrompt = $recallRoot . '/' . TASK . '/reviews/' . TASK . '.code.prompt.md';
if (!is_file($codeReviewPrompt) || filesize($codeReviewPrompt) === 0) {
    $fail('Missing code-review prompt: ' . $codeReviewPrompt);
}
$blindSpotReport = $recallRoot . '/' . TASK . '/reviews/' . TASK . '.blindspots.json';
if (!is_file($blindSpotReport)) {
    $fail('Missing blind-spot report: ' . $blindSpotReport);
}

// The status is read, not inferred from the exit code: `finish` owns the gate
// that refuses a missing, invalid or fail report, so the harness records the
// residual result instead of asserting a second copy of it.
$blindSpots = $decode((string) file_get_contents($blindSpotReport));
$blindSpotStatus = $blindSpots['status'] ?? null;
if (!is_string($blindSpotStatus)) {
    $fail('Blind-spot report has no machine-readable status.');
}
$residual = [];
foreach (is_array($blindSpots['findings'] ?? null) ? $blindSpots['findings'] : [] as $finding) {
    $id = is_array($finding) ? ($finding['id'] ?? null) : null;
    if (is_string($id)) {
        $residual[] = $id;
    }
}
$json($root . '/build/self-shape-review-evidence.json', [
    'raw_diff' => ['path' => $rawDiff, 'sha256' => hash_file('sha256', $root . '/' . $rawDiff), 'complete' => true],
    'code_review_prompt' => ['path' => $codeReviewPrompt, 'sha256' => hash_file('sha256', $codeReviewPrompt)],
    'blindspot_review' => ['path' => $blindSpotReport, 'status' => $blindSpotStatus, 'residual_findings' => $residual],
    'human_review' => ['path' => $humanReview, 'sha256' => hash_file('sha256', $humanReview), 'authority_changed' => false],
    'correctness_review' => [
        'status' => 'external_required',
        'note' => 'CI preserves the complete raw diff and bounded review input; it does not claim independent human/model correctness review occurred.',
    ],
]);

// A Finding this change adds belongs to the governed task that recorded it,
// never to the SELF-SHAPE lineage, so it is named in the reason, not cited (#1576).
$loop(['workflow', 'learn', TASK, '--status', $learningStatus, '--by', PLANNER, '--reason', $evidence->learningReason()]);

$memoryReview = $loop(['memory', 'review', '--file=MEMORY.md'])['stdout'];
echo $memoryReview;
if (!str_contains($memoryReview, 'Rows still needing promotion review: 0')) {
    $fail('MEMORY still has rows needing promotion review.');
}

file_put_contents($root . '/build/self-shape-manifest-before-close.json', $loop(['workflow', 'manifest', TASK, '--write', '--format', 'json'])['stdout']);
$loop(['verify', '--task-id=' . TASK]);

$reportArgs = ['workflow', 'report', TASK, '--format', 'json'];
foreach ($changedFiles as $file) {
    $reportArgs = [...$reportArgs, '--changed-file', $file];
}
file_put_contents($root . '/build/self-shape-report.json', $loop($reportArgs)['stdout']);

// Close-out is owned by `finish`. The first call reconciles deterministic
// validation and review evidence and then reports the exact persisted
// review-report identity it requires; acknowledging that identity is the
// authority-bearing decision that lets the same command close the Run.
$pendingClose = $runner->run([PHP_BINARY, 'bin/agent-loop', 'finish', TASK, '--details', '--format', 'json']);
$reviewDigest = $decode($pendingClose['stdout'])['manifest']['references']['review']['source']['sha256'] ?? null;
if (!is_string($reviewDigest) || !str_starts_with($reviewDigest, 'sha256:')) {
    $fail('finish did not expose the exact review-report identity it requires to close.');
}
$loop(['finish', TASK, '--reviewed-report-sha256', $reviewDigest, '--by', PLANNER]);

$assertion = new RunProjectionAssertion();
$statusRaw = $loop(['workflow', 'status', TASK, '--details', '--format', 'json'])['stdout'];
file_put_contents($root . '/build/self-shape-status.json', $statusRaw);
$problems = $assertion->beforePrune($decode($statusRaw), $runId, $learningStatus);
if ($problems !== []) {
    $fail("Final workflow projection is not complete and owner-consistent:\n- " . implode("\n- ", $problems));
}

$loop(['session', 'prune', '--keep-days', '0', '--status', 'done']);
$postPruneRaw = $loop(['workflow', 'status', TASK, '--details', '--format', 'json'])['stdout'];
file_put_contents($root . '/build/self-shape-status-post-prune.json', $postPruneRaw);
$problems = $assertion->afterPrune($decode($postPruneRaw), $runId);
if ($problems !== []) {
    $fail("Pruning Session working memory changed durable Run semantics:\n- " . implode("\n- ", $problems));
}

$postPruneReport = $loop([...$reportArgs])['stdout'];
file_put_contents($root . '/build/self-shape-report-post-prune.json', $postPruneReport);
if (!str_contains($postPruneReport, '"source": "verification_receipt"')) {
    $fail('The post-prune report no longer explains itself from the verification receipt.');
}

printf(
    "Self-shape dogfood: PASSED\nMode: deterministic_lifecycle\nBase: %s\nHead: %s\nRun: %s\nChanged files: %d\nGoal: %s\nApproval fixture: %s\nValidation duration: %d ms\nLearning decision: %s\nSession prune replay: passed\n",
    $base,
    $head,
    $runId,
    count($changedFiles),
    $planGoal,
    $options['approver'],
    $durationMs,
    $learningStatus,
);
