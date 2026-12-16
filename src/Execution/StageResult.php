<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use voku\AgentRecallCompiler\Review\ReviewSeverity;

final readonly class StageResult
{
    public const int MAX_OBSERVATIONS = 32;
    public const int MAX_OBSERVATION_BYTES = 2000;
    public const int MAX_FINDINGS = 32;
    public const int MAX_FINDING_EVIDENCE = 16;
    public const int MAX_FINDING_EVIDENCE_BYTES = 500;

    /** The one shape of a typed review finding: Recall's BlindSpotFinding, as JSON. */
    public const string FINDING_FORMAT = '{"id":"<id>","severity":"INFO|WARN|FAIL","message":"<problem and fix>","evidence":["<path>:<line>"]}';

    public string $submissionId;
    public string $taskId;
    public string $runId;
    public string $executionPlanDigest;
    public string $stageId;
    public string $candidateRevision;

    /** @var list<non-empty-string> */
    public array $artifactReferences;

    /** @var list<non-empty-string> */
    public array $validationReferences;

    /** @var list<non-empty-string> */
    public array $consistencyReferences;

    public string $summary;
    public ?string $contextId;

    /**
     * Non-blocking findings a passing review stage reported. They are records,
     * not prose: finish routes them to Learning instead of letting a PASS
     * summary absorb them.
     *
     * @var list<non-empty-string>
     */
    public array $observations;

    /**
     * Typed findings of a review stage, in Recall's BlindSpotFinding shape. On a
     * PASS they are non-blocking (INFO or WARN); a FAIL finding belongs to
     * CHANGES_REQUIRED. The owner authority enforces where they may stand.
     *
     * @var list<BlindSpotFinding>
     */
    public array $findings;

    /**
     * @param list<non-empty-string> $artifactReferences
     * @param list<non-empty-string> $validationReferences
     * @param list<non-empty-string> $consistencyReferences
     * @param list<string> $observations
     * @param list<BlindSpotFinding> $findings
     */
    public function __construct(
        string $submissionId,
        string $taskId,
        string $runId,
        public int $contractRevision,
        string $executionPlanDigest,
        string $stageId,
        public int $attempt,
        public StageOutcome $outcome,
        string $candidateRevision,
        array $artifactReferences,
        array $validationReferences,
        string $summary,
        ?string $contextId = null,
        array $consistencyReferences = [],
        array $observations = [],
        array $findings = [],
    ) {
        $this->submissionId = trim($submissionId);
        $this->taskId = trim($taskId);
        $this->runId = trim($runId);
        $this->executionPlanDigest = trim($executionPlanDigest);
        $this->stageId = trim($stageId);
        $this->candidateRevision = trim($candidateRevision);
        $this->artifactReferences = self::normalizeReferences($artifactReferences, 'artifact');
        $this->validationReferences = self::normalizeReferences($validationReferences, 'validation');
        $this->consistencyReferences = self::normalizeReferences($consistencyReferences, 'consistency');
        $this->summary = trim($summary);
        $this->contextId = $contextId === null ? null : trim($contextId);
        $this->observations = self::normalizeObservations($observations);
        $this->findings = self::normalizeFindings($findings);

        if ($this->submissionId === '' || $this->taskId === '' || $this->runId === '') {
            throw new InvalidArgumentException('Stage result requires submission, task, and Run ids.');
        }
        if ($this->contractRevision < 1 || $this->attempt < 1) {
            throw new InvalidArgumentException('Stage result requires positive Contract revision and attempt.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $this->executionPlanDigest) !== 1) {
            throw new InvalidArgumentException('Stage result requires an execution-plan sha256 digest.');
        }
        if ($this->stageId === '' || $this->candidateRevision === '') {
            throw new InvalidArgumentException('Stage result requires stage and candidate revision.');
        }
        if ($this->contextId !== null
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:@\/-]{0,255}$/D', $this->contextId) !== 1) {
            throw new InvalidArgumentException('Stage result context id must be a bounded opaque identifier.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $payload = [
            'submission_id' => $this->submissionId,
            'task_id' => $this->taskId,
            'run_id' => $this->runId,
            'contract_revision' => $this->contractRevision,
            'execution_plan_digest' => $this->executionPlanDigest,
            'stage_id' => $this->stageId,
            'attempt' => $this->attempt,
            'outcome' => $this->outcome->value,
            'candidate_revision' => $this->candidateRevision,
            'artifact_references' => $this->artifactReferences,
            'validation_references' => $this->validationReferences,
            'summary' => $this->summary,
        ];

        if ($this->contextId !== null) {
            $payload['context_id'] = $this->contextId;
        }
        if ($this->consistencyReferences !== []) {
            $payload['consistency_references'] = $this->consistencyReferences;
        }
        if ($this->observations !== []) {
            $payload['observations'] = $this->observations;
        }
        if ($this->findings !== []) {
            $payload['findings'] = array_map(static fn (BlindSpotFinding $finding): array => $finding->toArray(), $this->findings);
        }

        return $payload;
    }

    /**
     * Decodes one typed finding from its JSON array shape, strictly: exactly the
     * keys id, severity, message and evidence, a known severity and string
     * evidence. Shared by the CLI and the state store, so a malformed finding is
     * refused the same way at every boundary instead of being stored half-read.
     */
    public static function findingFromArray(mixed $data): BlindSpotFinding
    {
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException('A review finding must be a JSON object: ' . self::FINDING_FORMAT);
        }
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== ['evidence', 'id', 'message', 'severity']) {
            throw new InvalidArgumentException('A review finding has exactly the keys id, severity, message and evidence: ' . self::FINDING_FORMAT);
        }
        $severity = is_string($data['severity']) ? ReviewSeverity::tryFrom($data['severity']) : null;
        if (!$severity instanceof ReviewSeverity) {
            throw new InvalidArgumentException('A review finding severity is one of INFO, WARN or FAIL.');
        }
        if (!is_string($data['id']) || !is_string($data['message'])) {
            throw new InvalidArgumentException('A review finding id and message are strings.');
        }
        $evidence = $data['evidence'];
        if (!is_array($evidence) || !array_is_list($evidence)) {
            throw new InvalidArgumentException('A review finding evidence is a list of strings, for example ["src/A.php:12"].');
        }
        foreach ($evidence as $entry) {
            if (!is_string($entry)) {
                throw new InvalidArgumentException('A review finding evidence is a list of strings, for example ["src/A.php:12"].');
            }
        }

        return self::normalizeFinding(new BlindSpotFinding($data['id'], $severity, $data['message'], $evidence));
    }

    /**
     * @param list<BlindSpotFinding> $findings
     * @return list<BlindSpotFinding>
     */
    private static function normalizeFindings(array $findings): array
    {
        $normalized = [];
        $ids = [];
        foreach ($findings as $finding) {
            $finding = self::normalizeFinding($finding);
            if (isset($ids[$finding->id])) {
                throw new InvalidArgumentException('Stage result review finding id ' . $finding->id . ' is not unique.');
            }
            $ids[$finding->id] = true;
            $normalized[] = $finding;
        }
        if (count($normalized) > self::MAX_FINDINGS) {
            throw new InvalidArgumentException('Stage result carries more than ' . self::MAX_FINDINGS . ' review findings.');
        }

        return $normalized;
    }

    private static function normalizeFinding(BlindSpotFinding $finding): BlindSpotFinding
    {
        $id = trim($finding->id);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $id) !== 1) {
            throw new InvalidArgumentException('A review finding id is 1 to 64 characters of letters, digits, ".", "_", ":" or "-", starting with a letter or digit.');
        }
        $message = trim($finding->message);
        if ($message === '') {
            throw new InvalidArgumentException('A review finding message must be non-empty.');
        }
        if (strlen($message) > self::MAX_OBSERVATION_BYTES) {
            throw new InvalidArgumentException('A review finding message exceeds ' . self::MAX_OBSERVATION_BYTES . ' bytes.');
        }
        $evidence = [];
        foreach ($finding->evidence as $entry) {
            $entry = trim($entry);
            if ($entry === '' || strlen($entry) > self::MAX_FINDING_EVIDENCE_BYTES) {
                throw new InvalidArgumentException('A review finding evidence entry must be non-empty and at most ' . self::MAX_FINDING_EVIDENCE_BYTES . ' bytes.');
            }
            $evidence[] = $entry;
        }
        if (count($evidence) > self::MAX_FINDING_EVIDENCE) {
            throw new InvalidArgumentException('A review finding carries more than ' . self::MAX_FINDING_EVIDENCE . ' evidence entries.');
        }

        return new BlindSpotFinding($id, $finding->severity, $message, $evidence);
    }

    /**
     * One line for a typed finding where a plain observation is expected, such
     * as the Learning gate: `[<id>] <SEVERITY> <message> (evidence: a, b)`.
     *
     * @return non-empty-string
     */
    public static function findingLine(BlindSpotFinding $finding): string
    {
        return '[' . $finding->id . '] ' . $finding->severity->value . ' ' . $finding->message
            . ($finding->evidence === [] ? '' : ' (evidence: ' . implode(', ', $finding->evidence) . ')');
    }

    /**
     * @param list<string> $observations
     * @return list<non-empty-string>
     */
    private static function normalizeObservations(array $observations): array
    {
        $normalized = [];
        foreach ($observations as $observation) {
            $observation = trim($observation);
            if ($observation === '') {
                throw new InvalidArgumentException('Stage result observations must be non-empty strings.');
            }
            if (strlen($observation) > self::MAX_OBSERVATION_BYTES) {
                throw new InvalidArgumentException('Stage result observation exceeds ' . self::MAX_OBSERVATION_BYTES . ' bytes.');
            }
            $normalized[] = $observation;
        }
        if (count($normalized) > self::MAX_OBSERVATIONS) {
            throw new InvalidArgumentException('Stage result carries more than ' . self::MAX_OBSERVATIONS . ' observations.');
        }

        return $normalized;
    }

    /**
     * @param list<non-empty-string> $references
     * @return list<non-empty-string>
     */
    private static function normalizeReferences(array $references, string $kind): array
    {
        $normalized = [];
        foreach ($references as $reference) {
            $reference = trim($reference);
            if ($reference === '') {
                throw new InvalidArgumentException('Stage result ' . $kind . ' references must be non-empty strings.');
            }
            $normalized[] = $reference;
        }

        return $normalized;
    }
}
