<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowDecisionBrief;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;

/**
 * `human_decision.brief` is the owner's short form of a decision card: the lines a host relays unchanged instead of
 * retelling the card. It leaves out identifiers, default policy and repeats, never what an answer authorizes.
 *
 * @internal
 */
final class WorkflowDecisionBriefTest extends TestCase
{
    /** A real Contract goal of this repository, 346 characters. */
    private const string GOAL = 'Human review report: when the task has a valid explanation document, render its diagram blocks under Change overview (opt-in, same validation and Mermaid renderer as decisions, report stays valid and deterministic without one); add one reviewed review example; point decision explanations and review summaries at the developer-communication skill';

    private const array SCOPE = [
        'src/Workflow/HumanReviewHtmlRenderer.php',
        'src/Workflow/WorkflowHumanReviewCommand.php',
        'tests/HumanReviewHtmlRendererTest.php',
        'tests/WorkflowHumanReviewCommandTest.php',
        'resources/skills/agent-loop-workflow/SKILL.md',
        'resources/skills/agent-loop-code-review/SKILL.md',
        'resources/skills/agent-loop-review-close/SKILL.md',
        'resources/skills/agent-loop-workflow/examples/review-status-all-followups.json',
        'tests/Workflow/Explanation/DecisionExplanationExamplesTest.php',
        'CHANGELOG.md',
    ];

    private const array CRITERIA = [
        'A report without an explanation document has the same bytes as today.',
        'A diagram block that fails validation is left out and named in the report.',
        'The reviewed example passes DecisionExplanationExamplesTest.',
    ];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host session language must not leak into the English assertions.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-brief-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAFirstRevisionApprovalIsDecidableFromItsBriefAndTheCardIsUnchanged(): void
    {
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--non-goal', 'No other class changes.', '--acceptance', 'Foo::bar() returns the string bar.', '--validation', 'php -l src/Foo.php']);
        $decision = $this->enter('DEMO-1')['human_decision'];

        self::assertSame(['schema_version', 'type', 'authority', 'task_id', 'action', 'subject', 'card', 'brief'], array_keys($decision));
        self::assertSame('1.0', $decision['card']['schema_version']);
        self::assertArrayNotHasKey('standing_unknown', $decision['card'], 'the marking the brief reads is no card field');
        self::assertCount(3, $decision['card']['unknown']);
        self::assertSame(['language' => 'en', 'translate_to' => null, 'width' => 92], array_diff_key($decision['brief'], ['lines' => true]));
        self::assertSame(self::rows(<<<'TEXT'
            Decision: Approve Contract DEMO-1 revision 1?
            Goal: Add a bar() method to Foo.
            May change: src/Foo.php
            Out of scope: No other class changes.
            Acceptance criteria: Foo::bar() returns the string bar.
            Validation: php -l src/Foo.php
            Blocked: All work on DEMO-1: nothing is edited until a revision is approved.
            Unknown: agent-loop has no record of what triggered this plan, why the change is wanted, or
              the current behavior; the goal and the behavior anchors are what the Contract claims.
            What approval authorizes: work only within the Contract scope. It does not approve the
              implementation, validation results, or Learning.
            Choices:
              Approve: Work may begin within the described scope. The review profile is standard unless
                another is selected before the first enter.
              Request changes: Describe what must change. The Contract remains unapproved until a
                revised version is presented and explicitly approved.
              Reject: Record a rejection and reason. The task stays blocked; only a human may decide to
                re-plan it.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT), $decision['brief']['lines']);
    }

    public function testARealSizeSupersedingApprovalKeepsEveryEntryWithinTheWidthInEnglishAndGerman(): void
    {
        $this->planRealSizeRevisionTwo();
        $english = $this->enter('DEMO-1')['human_decision'];
        $this->sessionLanguage('de');
        $german = $this->enter('DEMO-1')['human_decision'];

        self::assertSame(346, mb_strlen(self::GOAL));
        self::assertSame('en', $english['brief']['language']);
        self::assertSame('de', $german['brief']['language']);
        foreach ([$english, $german] as $decision) {
            $card = $decision['card'];
            $lines = $decision['brief']['lines'];
            self::assertNotSame([], $card['why_now']['changes']);
            foreach ($lines as $line) {
                self::assertLessThanOrEqual(92, mb_strlen($line), $line);
            }
            foreach ($card['may_change'] as $path) {
                self::assertContains('  ' . $path, $lines);
            }
            // A wrapped entry continues on the next row; joined again, every entry is there whole.
            $joined = (string) preg_replace('/\n +/', ' ', implode("\n", $lines));
            foreach ([$card['goal'], ...$card['why_now']['changes'], ...$card['out_of_scope'], ...$card['proposed_outcomes']['acceptance_criteria'], ...$card['proof']['validation']['planned'], $card['authorizes']] as $entry) {
                self::assertStringContainsString($entry, $joined);
            }
            foreach ($card['choices'] as $choice) {
                self::assertStringContainsString(' ' . $choice['label'] . ': ' . $choice['effect'], $joined);
                self::assertStringNotContainsString((string) $choice['command'], $joined, 'the brief carries no command');
            }
        }

        self::assertSame(self::rows(<<<'TEXT'
            Decision: Approve Contract DEMO-1 revision 2?
            Why now: Revision 2 answers the change request lars made on revision 1: Drop the docs page
              and add the changelog. Say what happens to a diagram that fails validation.
            Changes in this revision (7):
              Goal changed (was: Render diagram blocks in the human review report.)
              Scope: + CHANGELOG.md
              Scope: - docs/review.md
              Non-goals: + No new dependency.
              Acceptance criteria: + A diagram block that fails validation is left out and named in the
                report.
              Acceptance criteria: + The reviewed example passes DecisionExplanationExamplesTest.
              Acceptance criteria: - docs/review.md shows a report with a diagram.
            Goal: Human review report: when the task has a valid explanation document, render its
              diagram blocks under Change overview (opt-in, same validation and Mermaid renderer as
              decisions, report stays valid and deterministic without one); add one reviewed review
              example; point decision explanations and review summaries at the developer-communication
              skill
            May change (10):
              src/Workflow/HumanReviewHtmlRenderer.php
              src/Workflow/WorkflowHumanReviewCommand.php
              tests/HumanReviewHtmlRendererTest.php
              tests/WorkflowHumanReviewCommandTest.php
              resources/skills/agent-loop-workflow/SKILL.md
              resources/skills/agent-loop-code-review/SKILL.md
              resources/skills/agent-loop-review-close/SKILL.md
              resources/skills/agent-loop-workflow/examples/review-status-all-followups.json
              tests/Workflow/Explanation/DecisionExplanationExamplesTest.php
              CHANGELOG.md
            Out of scope (2):
              No new renderer.
              No new dependency.
            Acceptance criteria (3):
              A report without an explanation document has the same bytes as today.
              A diagram block that fails validation is left out and named in the report.
              The reviewed example passes DecisionExplanationExamplesTest.
            Validation (2):
              php -l src/Workflow/HumanReviewHtmlRenderer.php
              vendor/bin/phpunit tests/HumanReviewHtmlRendererTest.php
            Warning: Validation #2 does not start with a runnable command (vendor/bin/phpunit):
              vendor/bin/phpunit tests/HumanReviewHtmlRendererTest.php
            Blocked: All work on DEMO-1: nothing is edited until a revision is approved.
            Unknown: agent-loop has no record of what triggered this plan, why the change is wanted, or
              the current behavior; the goal and the behavior anchors are what the Contract claims.
            What approval authorizes: work only within the Contract scope. It does not approve the
              implementation, validation results, or Learning.
            Choices:
              Approve: Work may begin within the described scope. The review profile is standard unless
                another is selected before the first enter.
              Request changes: Describe what must change. The Contract remains unapproved until a
                revised version is presented and explicitly approved.
              Reject: Record a rejection and reason. The task stays blocked; only a human may decide to
                re-plan it.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT), $english['brief']['lines']);
        self::assertSame(self::rows(<<<'TEXT'
            Entscheidung: Contract DEMO-1 Revision 2 freigeben?
            Warum jetzt: Revision 2 beantwortet die Änderungsanforderung von lars an Revision 1: Drop
              the docs page and add the changelog. Say what happens to a diagram that fails validation.
            Änderungen in dieser Revision (7):
              Ziel geändert (vorher: Render diagram blocks in the human review report.)
              Scope: + CHANGELOG.md
              Scope: - docs/review.md
              Ausgeschlossen: + No new dependency.
              Abnahmekriterien: + A diagram block that fails validation is left out and named in the
                report.
              Abnahmekriterien: + The reviewed example passes DecisionExplanationExamplesTest.
              Abnahmekriterien: - docs/review.md shows a report with a diagram.
            Ziel: Human review report: when the task has a valid explanation document, render its
              diagram blocks under Change overview (opt-in, same validation and Mermaid renderer as
              decisions, report stays valid and deterministic without one); add one reviewed review
              example; point decision explanations and review summaries at the developer-communication
              skill
            Darf ändern (10):
              src/Workflow/HumanReviewHtmlRenderer.php
              src/Workflow/WorkflowHumanReviewCommand.php
              tests/HumanReviewHtmlRendererTest.php
              tests/WorkflowHumanReviewCommandTest.php
              resources/skills/agent-loop-workflow/SKILL.md
              resources/skills/agent-loop-code-review/SKILL.md
              resources/skills/agent-loop-review-close/SKILL.md
              resources/skills/agent-loop-workflow/examples/review-status-all-followups.json
              tests/Workflow/Explanation/DecisionExplanationExamplesTest.php
              CHANGELOG.md
            Nicht enthalten (2):
              No new renderer.
              No new dependency.
            Abnahmekriterien (3):
              A report without an explanation document has the same bytes as today.
              A diagram block that fails validation is left out and named in the report.
              The reviewed example passes DecisionExplanationExamplesTest.
            Validierung (2):
              php -l src/Workflow/HumanReviewHtmlRenderer.php
              vendor/bin/phpunit tests/HumanReviewHtmlRendererTest.php
            Warnung: Validierung #2 beginnt nicht mit einem ausführbaren Befehl (vendor/bin/phpunit):
              vendor/bin/phpunit tests/HumanReviewHtmlRendererTest.php
            Blockiert: Alle Arbeit an DEMO-1: nichts wird bearbeitet, bevor eine Revision freigegeben
              ist.
            Unbekannt: agent-loop hat nicht festgehalten, was diesen Plan ausgelöst hat, warum die
              Änderung gewünscht ist und wie das aktuelle Verhalten ist; Ziel und Verhaltensanker sind
              Angaben des Contracts.
            Was die Freigabe erlaubt: Arbeit ausschließlich innerhalb des im Contract festgelegten
              Scope. Sie genehmigt weder die Implementierung noch Validierungsergebnisse oder Learning.
            Auswahl:
              Freigeben: Die Arbeit darf innerhalb des beschriebenen Scope beginnen. Das Review-Profil
                ist standard, sofern vor dem ersten enter kein anderes gewählt wird.
              Änderungen anfordern: Beschreibe die nötigen Änderungen. Der Contract bleibt nicht
                freigegeben, bis eine neue Revision vorgelegt und ausdrücklich freigegeben wird.
              Ablehnen: Die Ablehnung mit Begründung festhalten. Die Aufgabe bleibt blockiert; nur ein
                Mensch darf entscheiden, sie neu zu planen.
            Nächster Schritt: Ein Mensch antwortet. Vollständige Karte: agent-loop enter DEMO-1
            TEXT), $german['brief']['lines']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string}> */
    public static function decisions(): iterable
    {
        $attention = ['attention_id' => 'attention:1', 'stage_id' => 'correctness-review', 'resumes_stage_id' => 'build', 'run_id' => 'run:DEMO-1:1', 'created_at' => '2026-12-14T16:40:00+00:00'];

        yield 'review acknowledgement' => ['review_acknowledgement', 'agent-loop finish DEMO-1', ['review_sha256' => 'sha256:' . str_repeat('a', 64), 'report_status' => 'warn', 'findings' => [['id' => 'F-1']]], <<<'TEXT'
            Decision: Acknowledge the review report for DEMO-1?
            Goal: Add a bar() method to Foo.
            Why now: The review report (status warn, 1 finding(s)) must be acknowledged before Learning
              and close.
            Out of scope (2):
              Approving the implementation.
              The Learning disposition.
            Proof: validation pending_close · review warn (1 finding(s) in the report)
            Blocked: Closing DEMO-1 waits for the acknowledgement.
            Acknowledging records that you read this exact report. It does not approve the
              implementation or Learning.
            Choices:
              Acknowledge: Bind the acknowledgement to this report digest.
              Inspect first: Open the report presentation; no decision is recorded.
              Resolve the reported gate: The owner reports this action as the current human gate.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'learning disposition' => ['learning_disposition', 'agent-loop finish DEMO-1', ['allowed_dispositions' => ['no_durable_learning', 'findings_recorded', 'follow_up_required'], 'review_observations' => ['Budget 0 admits a target.', 'The fallback branch has no test.']], <<<'TEXT'
            Decision: Which Learning disposition should DEMO-1 record?
            Goal: Add a bar() method to Foo.
            Why now: The reviews recorded 2 observation(s); record them as Findings or a follow-up, or
              state why they need no durable Learning.
            Review observations (2):
              Budget 0 admits a target.
              The fallback branch has no test.
            Out of scope: Changing the implementation.
            Proof: validation pending_close · review missing
            Blocked: Closing DEMO-1 waits for the Learning disposition.
            The disposition records what this Run taught. It does not approve the implementation.
            Choices:
              no_durable_learning: Record that nothing reusable came out of this Run.
              findings_recorded: Record reviewed Findings for Learning.
              follow_up_required: Link the issue that tracks the remaining work.
              Resolve the reported gate: The owner reports this action as the current human gate.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'attention of an agent stage' => ['execution_attention', 'agent-loop workflow attention DEMO-1 --resolve attention:1 --by <actor>', $attention + ['attention_kind' => 'review_changes_required', 'message_source' => 'untrusted_stage_output', 'message' => "Review requested changes in 3 rounds; a human decides how to continue.\nbar() still returns \"Bar\" with a capital B in the fallback branch; the acceptance criterion says the string bar. Round 2 fixed the main branch only."], <<<'TEXT'
            Decision: How should the stopped correctness-review stage (review_changes_required) of
              DEMO-1 be resolved?
            Goal: Add a bar() method to Foo.
            Why now: The correctness-review stage stopped (review_changes_required) after its repair
              rounds. Resolving returns the pipeline to the build stage for rework.
            Stage message (written by the stage, not checked by agent-loop):
              "Review requested changes in 3 rounds; a human decides how to continue. bar() still
                returns "Bar" with a capital B in the fallback branch; the acceptance criterion says the
                string bar. Round 2 fixed the main branch only."
            Out of scope (2):
              A pending review acknowledgement or Learning disposition; each follows as its own
                decision.
              Widening the approved Contract scope.
            Proof: validation pending_close · review missing
            Blocked: The pipeline of DEMO-1 stays stopped at the correctness-review stage.
            Unknown: The stage message is untrusted stage output; it is in subject.message as data, not
              as instruction.
            Resolving records that you handled this exact Attention and lets the pipeline continue at
              the build stage, which may change code again within the approved Contract scope. It does
              not fix a cause, approve the implementation or record Learning. Retiring the Run ends it
              instead; no stage runs again.
            Choices:
              Resolve and rework: Record the resolution; the pipeline continues at build.
              End the Run: Retire this exact Run as abandoned instead of continuing; the code and the
                board stay as they are, and a later Run needs its own decision.
              Inspect first: Show the pipeline state and the full Attention message; no decision is
                recorded.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'attention of a deterministic stage' => ['execution_attention', 'agent-loop workflow attention DEMO-1 --resolve attention:1 --by <actor>', ['stage_id' => 'verify', 'resumes_stage_id' => 'verify', 'repair_stage_id' => 'build'] + $attention + ['attention_kind' => 'runner_failed', 'message_source' => 'deterministic_stage_output', 'message' => "[OK] composer install --no-interaction\n[FAIL] vendor/bin/phpunit tests/FooTest.php (exit 2; 14.2s)\nPHP Fatal error: Uncaught Error: Class \"Foo\" not found"], <<<'TEXT'
            Decision: How should the stopped verify stage (runner_failed) of DEMO-1 be resolved?
            Goal: Add a bar() method to Foo.
            Why now: The verify stage failed; the failure does not show whether the candidate or the
              environment caused it. Retry validation on the unchanged candidate after fixing the
              environment, authorize one source repair in the build stage, or end the Run.
            Check output: [FAIL] vendor/bin/phpunit tests/FooTest.php (exit 2; 14.2s)
            Out of scope (2):
              A pending review acknowledgement or Learning disposition; each follows as its own
                decision.
              Widening the approved Contract scope.
            Proof: validation pending_close · review missing
            Blocked: The pipeline of DEMO-1 stays stopped at the verify stage.
            Retrying records that you handled this exact Attention and runs the verify stage again on
              the unchanged candidate; it changes no code. Authorizing repair permits exactly one
              source-repair transition to the build stage for this failed attempt, within the approved
              Contract scope. Neither fixes a cause, approves the implementation or records Learning.
              Retiring the Run ends it instead; no stage runs again.
            Choices:
              Fix the environment, then retry validation: Record the resolution; the verify stage runs
                again on the unchanged candidate and changes no code.
              Retry with exact-candidate CI: For a host that cannot run the checks: record the
                resolution as a retry, without --repair, then, instead of running the commands of the
                verify stage here, attach a passed CI run of exactly this candidate:
                agent-loop pipeline remote-validation DEMO-1 --run <exact-candidate-ci-run-url> --by <named-human>.
                The named human attests that the run covers the stage's commands; that step is refused
                while this Attention is pending.
              Authorize one source repair: Record that the candidate caused the failure; the pipeline
                continues once at build with the failure evidence and the candidate passes review again.
              End the Run: Retire this exact Run as abandoned instead of continuing; the code and the
                board stay as they are, and a later Run needs its own decision.
              Inspect first: Show the pipeline state and the full Attention message; no decision is
                recorded.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'risk acceptance' => ['risk_acceptance', 'agent-loop workflow close DEMO-1 --status done --accept-risk validation --accept-risk-by <actor>', ['blockers' => [['code' => 'verification.validation', 'owner' => 'agent-loop', 'message' => 'A required validation remains failed.']]], <<<'TEXT'
            Decision: Accept the named risk and close DEMO-1 despite the blocker?
            Goal: Add a bar() method to Foo.
            Why now: Close is blocked; the owner allows it only with an explicitly accepted risk.
            Blockers: A required validation remains failed.
            Out of scope: Fixing the blocker.
            Proof: validation pending_close · review missing
            Blocked: Closing DEMO-1 stays blocked.
            Accepting records your name and reason for closing despite the blocker.
            Choices:
              Accept risk: Close with the named risk recorded.
              Fix the blocker: Leave the task open and repair the blocker first.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'developer interview' => ['contract_interview', 'agent-loop workflow interview DEMO-1 --answer q2 --text <answer> --by <named-actor>', ['question_id' => 'q2', 'question' => 'When the user has no display name, should bar() fall back to the login or to plain "bar"?', 'why' => 'Baz passes the login, Qux an empty string; docs/foo.md names neither.', 'evidence' => ['src/Baz.php:41', 'src/Qux.php:17'], 'open_question_ids' => ['q2', 'q3']], <<<'TEXT'
            Decision: Developer interview for DEMO-1 (q2): When the user has no display name, should
              bar() fall back to the login or to plain "bar"?
            Goal: Add a bar() method to Foo.
            Why now: The project requires a developer interview before Contract approval: the agent
              asked about business rules the code and the documents do not settle.
            Why it is asked: Baz passes the login, Qux an empty string; docs/foo.md names neither.
            Evidence: src/Baz.php:41
            Evidence: src/Qux.php:17
            Also open: q3
            May change: src/Foo.php
            Out of scope (2):
              Approving the Contract: an answer binds only where the approved Contract states it, and
                approval stays a separate decision.
              Any implementation.
            Proof: validation pending_close · review missing
            Blocked: Approval of DEMO-1 revision 1 waits until every interview question is answered or
              waived.
            Your answer is recorded with the Contract and shown on the approval card; the agent may turn
              it into acceptance criteria in a revised revision you approve. It approves nothing.
            Choices:
              Answer: State the rule in your own words; the agent must not answer for you.
              Ask the agent first: Ask the agent what you need to know before you answer; it responds
                with the evidence it read, or unknown. Approval also waits for that response.
              Waive: Record why this question needs no answer; the waiver and its reason stay on the
                record.
              Request changes: The question shows the Contract itself is wrong; ask for a revised
                revision instead of answering.
              Reject: Record a rejection and reason. The task stays blocked; only a human may decide to
                re-plan it.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'contract rejection' => ['contract_rejection', 'agent-loop workflow plan DEMO-1 --supersede --replan-rejected 1 --by <named-human>', ['rejected_revision' => 1, 'rejected_by' => 'lars', 'rejection_reason' => 'Wrong class: the method belongs in Bar, not Foo.', 'contract_retirable' => true, 'governed_run_retirable' => true], <<<'TEXT'
            Decision: Contract DEMO-1 was rejected: how should the task continue?
            Goal: Add a bar() method to Foo.
            Why now: lars rejected revision 1: Wrong class: the method belongs in Bar, not Foo.
            Out of scope (2):
              Any implementation: the rejected revision authorizes no work.
              Approving a new revision: re-planning only creates a candidate.
            Proof: validation pending_close · review missing
            Blocked: All work on DEMO-1 stays blocked until a human decides.
            Re-planning records that a human chose to continue after the rejection; it creates an
              unapproved candidate revision that still needs its own approval.
            Choices:
              Re-plan: Plan a new candidate revision bound to the rejected revision; nothing is
                approved.
              Keep it blocked: Record nothing; the task stays blocked and no agent continues it.
              Retire the task: Retire the rejected revision as abandoned; the task ends here and cannot
                be re-planned. The open governed Run is retired too.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'contract supersession' => ['contract_supersession', 'agent-loop workflow plan DEMO-1 --supersede --by <actor>', ['reason' => 'Foo is final and generated; the method must live in Bar.', 'minimum_contract_change' => 'Add src/Bar.php to the scope.', 'scope' => ['src/Foo.php'], 'blockers' => []], <<<'TEXT'
            Decision: Revise the Contract of DEMO-1, or stop?
            Goal: Add a bar() method to Foo.
            Why now: Foo is final and generated; the method must live in Bar.
            Needed: Add src/Bar.php to the scope.
            May change: src/Foo.php
            Proof: validation pending_close · review missing
            Blocked: Work on DEMO-1 beyond the current Contract scope.
            Superseding creates a new candidate revision that still needs explicit approval.
            Choices:
              Revise: Plan a new revision; nothing is approved yet.
              Stop: Keep the current revision and stop work.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
        yield 'human authority' => ['human_authority', 'revise the approved Contract before continuing', ['blockers' => [['code' => 'x', 'owner' => 'agent-loop', 'message' => 'Governed Run Contract digest does not match the current Contract artifact.']]], <<<'TEXT'
            Decision: Which of the choices below should DEMO-1 take?
            Goal: Add a bar() method to Foo.
            Why now: The owner reports blockers that only a human may resolve.
            Blockers: Governed Run Contract digest does not match the current Contract artifact.
            Proof: validation pending_close · review missing
            Blocked: Further work on DEMO-1 waits for this decision.
            Unknown (2):
              The owner provides no typed subject for this gate.
              A runnable command for: revise the approved Contract before continuing
            Only the action below; nothing else is approved.
            Choices:
              Perform the action: Run the owner action as written.
            Next: a human answers. Full card: agent-loop enter DEMO-1
            TEXT];
    }

    /** @param array<string, mixed> $subject */
    #[DataProvider('decisions')]
    public function testEveryOtherDecisionTypeHasItsBrief(string $type, string $action, array $subject, string $expected): void
    {
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'php -l src/Foo.php']);
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision($type, 'DEMO-1', $action, $subject);

        $brief = WorkflowDecisionBrief::forCard($card, $subject);

        self::assertSame(self::rows($expected), $brief['lines']);
        foreach ($brief['lines'] as $line) {
            // A command is never broken, so the one row that may exceed the width is a command on its own.
            self::assertTrue(mb_strlen($line) <= WorkflowDecisionBrief::WIDTH || str_starts_with(ltrim($line), 'agent-loop '), $line);
        }
    }

    public function testTheGoalOfALaterDecisionAndAStageMessageAreTheOnlyCutsAndEachIsMarked(): void
    {
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', self::GOAL, '--validation', 'php -l src/Foo.php']);
        $message = str_repeat('The fallback branch of bar() still returns the capitalised form. ', 9) . 'End of the review.';
        $subject = ['attention_id' => 'attention:1', 'stage_id' => 'correctness-review', 'resumes_stage_id' => 'build', 'run_id' => 'run:DEMO-1:1', 'attention_kind' => 'review_changes_required', 'message_source' => 'untrusted_stage_output', 'message' => $message];
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('execution_attention', 'DEMO-1', 'agent-loop workflow attention DEMO-1 --resolve attention:1 --by <actor>', $subject);

        $lines = WorkflowDecisionBrief::forCard($card, $subject)['lines'];

        self::assertSame(self::rows(<<<'TEXT'
            Goal: Human review report: when the task has a valid explanation document, render its
              diagram blocks under Change overview (opt-in, same validation and Mermaid renderer as …
            TEXT), array_slice($lines, 2, 2), 'the approval decided the goal; a later decision only recalls it');
        self::assertSame(self::rows(<<<'TEXT'
            Stage message (written by the stage, not checked by agent-loop):
              "The fallback branch of bar() still returns the capitalised form. The fallback branch of
                bar() still returns the capitalised form. The fallback branch of bar() still returns the
                capitalised form. The fallback branch of bar() still returns the capitalised form. The
                fallback branch of bar() still returns the capitalised form. The" … (+275 characters)
            TEXT), array_slice($lines, 6, 5));
        $shown = substr(implode(' ', array_map(ltrim(...), array_slice($lines, 7, 4))), 1, -strlen('" … (+275 characters)'));
        self::assertTrue(str_starts_with($message, $shown), $shown);
        self::assertSame(275, mb_strlen($message) - mb_strlen($shown), 'the count is what the message holds beyond the cut');
        // Everything after the two cuts is whole: the rest of the brief holds no further mark.
        self::assertStringNotContainsString('…', implode("\n", array_slice($lines, 11)));
    }

    public function testACommandIsNeverBrokenAndAControlCharacterNeverReachesTheTerminal(): void
    {
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'php -l src/Foo.php']);
        $subject = [
            'reason' => "The scope is too small.\nRun `agent-loop workflow plan DEMO-1 --supersede --add-scope src/Bar.php --by <actor>` \x1b[31mnow\x07.",
            'minimum_contract_change' => 'Then agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor> --recorded-by <agent>, as the owner says, with Ünïcödé çhäràctérs thät cöünt äs öné ëäch whën thë röw ïs fïllëd.',
            'scope' => ['src/Foo.php'],
            'blockers' => [],
        ];
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('contract_supersession', 'DEMO-1', 'agent-loop workflow plan DEMO-1 --supersede --by <actor>', $subject);

        // A quoted command and a bare one each keep their row; the last row is 91 characters and 110 bytes long.
        self::assertSame(self::rows(<<<'TEXT'
            Why now: The scope is too small. Run
              `agent-loop workflow plan DEMO-1 --supersede --add-scope src/Bar.php --by <actor>`
              \u001b[31mnow\u0007.
            Needed: Then
              agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor> --recorded-by <agent>,
              as the owner says, with Ünïcödé çhäràctérs thät cöünt äs öné ëäch whën thë röw ïs fïllëd.
            TEXT), array_slice(WorkflowDecisionBrief::forCard($card, $subject)['lines'], 2, 6));

        // "agent-loop" in a sentence is no command: the sentence wraps like any other.
        $subject['reason'] = 'agent-loop did not check whether the stage ran the commands it lists in the order the Contract declares them.';
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('contract_supersession', 'DEMO-1', 'agent-loop workflow plan DEMO-1 --supersede --by <actor>', $subject);
        self::assertSame(self::rows(<<<'TEXT'
            Why now: agent-loop did not check whether the stage ran the commands it lists in the order
              the Contract declares them.
            TEXT), array_slice(WorkflowDecisionBrief::forCard($card, $subject)['lines'], 2, 2));
    }

    public function testARegionalTagOfATranslatedLanguageAsksForNoTranslation(): void
    {
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'php -l src/Foo.php']);

        $this->sessionLanguage('de-DE');
        $german = $this->enter('DEMO-1')['human_decision'];
        self::assertSame(['de', 'de'], [$german['card']['language'], $german['card']['requested_language']], 'the German catalog serves de-DE');
        self::assertCount(3, $german['card']['unknown'], 'so the card states no translation gap');
        self::assertSame(['language' => 'de', 'translate_to' => null, 'width' => 92], array_diff_key($german['brief'], ['lines' => true]));
        self::assertSame('Entscheidung: Contract DEMO-1 Revision 1 freigeben?', $german['brief']['lines'][0]);

        $this->sessionLanguage('fr-FR');
        $french = $this->enter('DEMO-1')['human_decision'];
        self::assertSame(['en', 'fr-fr'], [$french['card']['language'], $french['card']['requested_language']]);
        self::assertSame(['language' => 'en', 'translate_to' => 'fr-fr', 'width' => 92], array_diff_key($french['brief'], ['lines' => true]));
        self::assertStringContainsString('fr-fr was requested', $french['card']['unknown'][3]);
        // translate_to carries the gap, so the lines are those of the English brief.
        $this->sessionLanguage('en');
        self::assertSame($this->enter('DEMO-1')['human_decision']['brief']['lines'], $french['brief']['lines']);
    }

    public function testEveryCommandCarriesTheSameBrief(): void
    {
        $plan = json_decode($this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'php -l src/Foo.php', '--json']), true, 512, JSON_THROW_ON_ERROR);
        $brief = $plan['human_decision']['brief'];
        self::assertSame('Decision: Approve Contract DEMO-1 revision 1?', $brief['lines'][0]);

        self::assertSame($brief, $this->enter('DEMO-1')['human_decision']['brief'], 'enter');
        self::assertSame($brief, $this->enter('DEMO-1', 'finish')['human_decision']['brief'], 'finish');
        $view = json_decode($this->cli(['status', '--all', '--format=json']), true, 512, JSON_THROW_ON_ERROR);
        $entries = array_column(array_merge(...array_values($view['groups'])), null, 'task_id');
        // This view writes its JSON with sorted keys: the same values, the rows in the same order.
        self::assertEquals($brief, $entries['DEMO-1']['human_decision']['brief'], 'workflow status --all');
        self::assertSame($brief['lines'], $entries['DEMO-1']['human_decision']['brief']['lines']);
    }

    public function testADecisionWhoseCardCouldNotBeBuiltStillNamesTheGate(): void
    {
        self::assertSame([
            'language' => 'en',
            'translate_to' => null,
            'width' => 92,
            'lines' => ['Decision: DEMO-1: human decision required', 'Next: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>'],
        ], WorkflowDecisionBrief::withoutCard('DEMO-1', "agent-loop workflow approve DEMO-1\n--revision 1 --by <named-actor>"));
    }

    private function planRealSizeRevisionTwo(): void
    {
        $files = static fn (array $paths): array => array_merge(...array_map(static fn (string $path): array => ['--file', $path], $paths));
        $validation = ['--validation', 'php -l src/Workflow/HumanReviewHtmlRenderer.php', '--validation', 'vendor/bin/phpunit tests/HumanReviewHtmlRendererTest.php'];
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', ...$files([...array_slice(self::SCOPE, 0, 9), 'docs/review.md']), '--goal', 'Render diagram blocks in the human review report.', '--non-goal', 'No new renderer.', '--acceptance', self::CRITERIA[0], '--acceptance', 'docs/review.md shows a report with a diagram.', ...$validation]);
        $this->cli(['request-changes', 'DEMO-1', '--revision', '1', '--by', 'lars', '--reason', 'Drop the docs page and add the changelog. Say what happens to a diagram that fails validation.']);
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--supersede', ...$files(self::SCOPE), '--goal', self::GOAL, '--non-goal', 'No new renderer.', '--non-goal', 'No new dependency.', ...array_merge(...array_map(static fn (string $criterion): array => ['--acceptance', $criterion], self::CRITERIA)), ...$validation]);
    }

    private function sessionLanguage(string $tag): void
    {
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=session-' . $tag);
        ob_start();
        $exits = [
            (new WorkflowInteractionCommand())->run(['session-' . $tag, 'collaborative']),
            (new WorkflowInteractionCommand())->run(['session-' . $tag, '--language=' . $tag]),
        ];
        $output = (string) ob_get_clean();
        self::assertSame([0, 0], $exits, $output);
    }

    /** @param list<string> $arguments */
    private function cli(array $arguments): string
    {
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run($arguments);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @return array<string, mixed> */
    private function enter(string $taskId, string $command = 'enter'): array
    {
        ob_start();
        try {
            (new HostFrontDoorApplication($this->root))->run($command, [$taskId, '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The lines of an indented heredoc.
     *
     * @return list<string>
     */
    private static function rows(string $text): array
    {
        return explode("\n", $text);
    }
}
