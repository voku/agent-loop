<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;

final readonly class WorkflowCli
{
    /** These read `--name=value` themselves; `interaction` reads nothing else. */
    private const array READS_BOTH_FORMS = ['quick', 'repair', 'pipeline', 'interaction'];

    /**
     * Their value is a sentence, a command or a reference that somebody wrote. After one of them, a token such as
     * `--format=json was wrong` is that text and stays whole.
     */
    private const array TAKES_FREE_TEXT = [
        '--accept-risk', '--acceptance', '--affected-constraint', '--ask-agent', '--behavior-anchor', '--context',
        '--evidence', '--follow-up', '--goal', '--minimum-change', '--non-goal', '--pre-review-validation', '--reason',
        '--response', '--text', '--validation', '--why',
    ];

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);
        // A task id never starts with a hyphen, so `workflow <command> --help` asks for help. Without this every
        // command without its own help read it as a task id ("Invalid workflow task id").
        if (in_array($rest[0] ?? null, ['--help', '-h'], true) && !in_array($command, ['quick', 'repair', 'pipeline'], true)) {
            return $this->printHelp($command);
        }

        if (!in_array($command, self::READS_BOTH_FORMS, true)) {
            $rest = self::separateValues($rest);
        }

        return match ($command) {
            'help', '--help', '-h', '' => $this->printHelp(),
            'quick' => (new HostFrontDoorApplication($this->rootPath))->run('quick', $rest),
            'repair' => (new WorkflowRepairCommand($this->rootPath))->run($rest),
            'pipeline' => (new WorkflowPipelineCommand($this->rootPath))->run($rest),
            'plan' => self::isHelpRequest($rest) ? $this->printHelp('plan') : (new WorkflowPlanCommand($this->rootPath))->run($rest),
            'propose' => (new WorkflowProposeCommand($this->rootPath))->run($rest),
            'scope' => (new WorkflowScopeCommand($this->rootPath))->run($rest),
            'approve' => (new WorkflowApproveCommand($this->rootPath))->run($rest),
            'interview' => (new WorkflowInterviewCommand($this->rootPath))->run($rest),
            'interaction' => (new WorkflowInteractionCommand())->run($rest),
            'reject' => (new WorkflowRejectCommand($this->rootPath))->run($rest),
            'request-changes' => (new WorkflowRejectCommand($this->rootPath, TaskContract::CHANGE_REQUEST))->run($rest),
            'execution-profile' => (new WorkflowExecutionProfileCommand($this->rootPath))->run($rest),
            'attention' => (new WorkflowAttentionCommand($this->rootPath))->run($rest),
            'contract' => (new WorkflowContractCommand($this->rootPath))->run($rest),
            'status' => (new WorkflowStatusCommand($this->rootPath))->run($rest),
            'sync-board' => (new WorkflowSyncBoardCommand($this->rootPath))->run($rest),
            'manifest' => (new WorkflowManifestCommand($this->rootPath))->run($rest),
            'context' => (new WorkflowContextCommand($this->rootPath))->run($rest),
            'report' => (new WorkflowReportCommand($this->rootPath))->run($rest),
            'review' => (new WorkflowHumanReviewCommand($this->rootPath))->run($rest),
            'process-review' => (new ProcessReviewCommand($this->rootPath))->run($rest),
            'history' => (new WorkflowHistoryCommand($this->rootPath))->run($rest),
            'explain' => (new WorkflowExplainCommand($this->rootPath))->run($rest),
            'reflect' => (new WorkflowReflectCommand($this->rootPath))->run($rest),
            'handoff' => (new WorkflowHandoffCommand($this->rootPath))->run($rest),
            'learn' => (new WorkflowLearningCommand($this->rootPath))->run($rest),
            'close' => (new WorkflowCloseCommand($this->rootPath))->run($rest),
            'retire' => (new WorkflowRetireCommand($this->rootPath))->run($rest),
            default => $this->unknown($command),
        };
    }

    /**
     * Turns `--by=me` into `--by me`, the only form that every workflow command reads.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    private static function separateValues(array $tokens): array
    {
        $separated = [];
        $option = null;
        foreach ($tokens as $token) {
            $isText = in_array($option, self::TAKES_FREE_TEXT, true);
            $option = $isText ? null : $token;
            if (!$isText && preg_match('/^(--[a-z][a-z0-9-]*)=(.*)$/sD', $token, $match) === 1) {
                array_push($separated, $match[1], $match[2]);
            } else {
                $separated[] = $token;
            }
        }

        return $separated;
    }

    /** The help of one command, or the whole help without a command that it knows. */
    private function printHelp(string $command = ''): int
    {
        $help = <<<'TXT'
Usage:
  agent-loop workflow help
  agent-loop workflow plan <task-id> --by <actor> --file <path> [--file <path> ...] --goal <text> [--scope <path> ...] [--non-goal <text> ...] [--acceptance <text> ...] [--acceptance-observation <json> ...] --validation <command> [--validation <command> ...] [--tag <label> ...] [--surface <kind> ... | --clear-surfaces] [--behavior-anchor <text> ...] [--operating-prompt-manifest <path> --operating-prompt <json> ...] [--base-commit <sha>] [--supersede] [--replan-rejected <rejected-revision>] [--details] [--format text|json]
  agent-loop workflow plan <task-id> --by <actor> --supersede --add-scope <path> [--add-scope <path> ...] [--add-scope-covers <test-path>=<criterion number|sha256:digest> ...] [--replan-rejected <rejected-revision>] [--details] [--format=json]
  agent-loop workflow propose <task-id> --replaces <shown-revision>|none --by <named-actor> --goal <text> --scope <path> [--scope <path> ...] --validation <command> [--validation <command> ...] [--non-goal <text> ...] [--acceptance <text> ...] [--replan-rejected <rejected-revision>] [--format text|json]
  agent-loop workflow propose <task-id> --draft [--format text|json]
  agent-loop workflow scope <task-id> [--format text|json]
  agent-loop workflow approve <task-id> --revision <current-revision> --by <actor> [--contract-sha256 <reviewed-content-digest>] [--head <reviewed-commit>] [--recorded-by <actor>] [--continue-autonomously <host-session-id>]
  agent-loop workflow approve <task-id> --revision <current-revision> --delegated --by <agent> [--contract-sha256 <reviewed-content-digest>] [--head <reviewed-commit>] [--continue-autonomously <host-session-id>]
  agent-loop workflow interview <task-id> [--format text|json]
  agent-loop workflow interview <task-id> --questions-file <path> --by <actor> [--format text|json]
  agent-loop workflow interview <task-id> --answer <question-id> --text <answer> --by <named-actor> [--recorded-by <actor>] [--format text|json]
  agent-loop workflow interview <task-id> --waive <question-id|all> --reason <reason> --by <named-actor> [--recorded-by <actor>] [--format text|json]
  agent-loop workflow interview <task-id> --ask-agent <question> [--why <why>] --by <named-actor> [--format text|json]
  agent-loop workflow interview <task-id> --respond <question-id> --text <response> --evidence <ref|unknown> [--evidence <ref> ...] --by <actor> [--format text|json]
  agent-loop workflow interaction <host-session-id> [<collaborative|autonomous> [task-id]] [--language=<BCP47>|--language=inherit] [--default-language=<BCP47>|--default-language=inherit]
  agent-loop workflow interaction --default-language=<BCP47>|--default-language=inherit
  agent-loop workflow reject <task-id> --revision <current-revision> --by <actor> --reason <text> [--head <reviewed-commit>] [--recorded-by <actor>]
  agent-loop workflow request-changes <task-id> --revision <current-revision> --by <actor> --reason <text> [--head <reviewed-commit>] [--recorded-by <actor>]
  agent-loop workflow execution-profile <task-id> [--profile manual|surgical|standard|hardened [--reviewers <id,...>] --by <actor>]
  agent-loop workflow attention <task-id> --resolve <attention-id> --by <actor> [--response <text>] [--repair [--workspace <path>]] [--format text|json]
  agent-loop workflow contract <task-id> --status ready --from <l1.md> --by <actor>
  agent-loop workflow contract <task-id> --status blocked|rejected --reason <text> --evidence <text> [--evidence <text> ...] --minimum-change <text> [--affected-constraint <text>] --by <actor>
  agent-loop workflow status <task-id> [--details] [--format text|json|toon] [--expect blocked|experiment|incomplete|ready_to_close|complete|retired]
  agent-loop workflow status --all [--details] [--format text|json]
  agent-loop workflow sync-board [--apply <plan-sha256>] [--format text|json]
  agent-loop workflow manifest <task-id> [--write] [--format text|json]
  agent-loop workflow context <task-id> [--max-lines N] [--max-bytes N] [--format text|json]
  agent-loop workflow context <task-id> --explain [--format text|json]
  agent-loop workflow report <task-id> [--format text|json|html|card] [--changed-file <path> ...]
  agent-loop workflow review <task-id>
  agent-loop workflow history <task-id> [--format text|json|html|bundle]
  agent-loop workflow history --verify <bundle-file>
  agent-loop workflow process-review <task-id> [--format json]
  agent-loop workflow history --file <path> | --symbol <Class::method> | --commit <hash>
  agent-loop workflow explain <task-id> --card [--format html|text|json]
  agent-loop workflow explain <task-id> --template
  agent-loop workflow explain <task-id> --saved [--format html|text|json]
  agent-loop workflow explain <task-id> --from <file|-> [--save] [--format html|text|json] [--width N] [--diagrams auto|text]
  agent-loop workflow reflect <task-id> [--scope project|task]
  agent-loop workflow handoff <task-id> (--context <text> | --context-file <path>)
  agent-loop workflow learn <task-id> --by <actor> (--status no_durable_learning | --finding <id> [--finding <id> ...] | --follow-up <ref>) [--reason <text>]
  agent-loop workflow close <task-id> --status done [--accept-risk <reason> --accept-risk-by <name>]
  agent-loop workflow retire <task-id> --status superseded|abandoned|board_completed --reason <text> --by <actor> [--run <run-id>]
  agent-loop workflow retire <task-id> --revision <candidate-or-rejected-revision> --status abandoned --reason <text> --by <actor> [--recorded-by <actor>]

Commands:
  plan               Create or revise a durable candidate Contract, including explicit required acceptance outcomes when supplied. PLAN creates no Session and no Run. After a rejection (not a change request) a revision needs --replan-rejected with that exact revision: a human's decision to re-plan. The text output shows the pending decision as its brief and each choice's command; --details adds the full decision card. JSON is the same with and without it.
  propose            A person writes the Contract in a form: the first one (--replaces none) or the next revision. Every list is given whole, so one that is left out is empty; all other fields are kept. Refused when --replaces is not the current revision. --draft prints what the form starts with and writes nothing. An agent uses plan.
  scope              Show which files outside the scope of the current Contract can notice a change inside it, as the project map knows them. An observation, not a verdict.
  approve            Approve the exact Contract revision only; deterministic Run/Session/Recall preparation belongs to `agent-loop enter`. --delegated records the acting agent's approval of a task's first revision under its own name, only where contract.approval is "delegated" as committed at the Contract base and at HEAD; the record says approval_policy: delegated, never a human approval.
  interview          The developer interview round of a candidate Contract (opt-in: contract.interview = required). Shows the evidence pack (Contract gaps, rule-document passages, Map/Search leads); --questions-file records the agent's evidence-grounded questions; --answer/--waive record a named human's answer or waiver. While required, approve waits until every question is answered or waived. Both ways: --ask-agent records a developer's question to the agent, --respond the agent's evidence-backed response; approve waits for every response.
  interaction        Record a host session's collaborative/autonomous preference and presentation language. The preference grants no authority.
  execution-profile  Select an execution topology before Run creation; standard independent review is the default, manual is opt-in.
  attention          Resolve pending human-owned execution Attention through an explicit actor-owned workflow transition; runner-facing APIs cannot manufacture this authority.
  contract           Persist the project-specific L1 execution contract, or an explicit BLOCKED/REJECTED result.
  status             Show the read-only cross-package Run projection and one next action; --expect makes an exact state CI-assertable.
  sync-board         Show, for every task, where the board and the workflow differ: the steps agent-loop can take itself and the conflicts that need a person. Writes nothing without --apply, which runs exactly the plan with that digest and never touches a conflict.
  manifest           Inspect or atomically persist the cross-package Run projection.
  context            Render bounded read-only context from the durable Contract and current owner artifacts. --explain says instead why the agent got it: which guidance Recall took or left out and for which reason, and what could not be read or had no room.
  report             Show an auditable task/Run completion report; --format card is its short form to pick a task up again: goal, current state, latest check and review results, open findings.
  review             Write a self-contained human review workbench from the existing audit projection. The HTML is non-authoritative and cannot acknowledge a review.
  history            Show the durable task history, verify a history bundle, or look up file, symbol, or commit history.
  process-review     Show the process-review projection for a task.
  explain            Present an agent-written explanation of the pending human decision as offline HTML (default), terminal text or JSON, checked against the decision pending now. --template prints a document to fill in; --save keeps it as the task's current explanation for a host such as agent-ui. Presentation only: it authorizes nothing and changes no workflow state, and a stale or unlinked explanation is marked and its preference withheld.
  reflect            Emit a context-light future-work prompt; task scope requires ready_to_close or complete, project scope requires complete; never mutates workflow state.
  handoff            Compile a self-contained TODO/card handoff prompt from explicit bounded current-session notes plus the governed Session identity, durable Contract evidence, and current board-card projection when available. The acting agent still updates the existing task owner.
  learn              Record the durable Run Learning close-out through agent-learning.
  retire             Give a governed Run up on the record (superseded or abandoned) when it can no longer pass its close gates, or close it as board_completed, unverified, when its card is archived as completed; it is not a successful close and changes no Contract, code or board card. With --revision it instead retires that rejected (not change-requested) Contract revision as abandoned, with or without a Run, and retires a Run still open for an older revision too; the task then reports retired and cannot be re-planned.
  close              Close the governed Run through safety gates and preserve durable close evidence.

Built-in L1 control prompts:
  Source checkout manifest: `resources/prompts/operating-prompts.json`.
  Composer consumer manifest: `vendor/voku/agent-loop/resources/prompts/operating-prompts.json`.
  `checkpoint-autonomy` requires `{"anchor_point":"..."}` and self-checks bounded steps without fabricating human approval.
  `momentum` reuses still-valid fresh context while revalidating authority/freshness instead of restarting discovery.
  Select either or both through the normal `--operating-prompt-manifest` + `--operating-prompt` Contract policy.
  They are context-independent L1 controls and do not create an L2 execution-contract construction pass.

Governed flow:
  PLAN -> APPROVE -> EXECUTION PROFILE (optional; default standard) -> ENTER/PREPARE -> CONTRACT -> IMPLEMENT -> VALIDATE -> REVIEW -> LEARN -> CLOSE

Ownership:
  Contract/approval, execution topology, Attention resolution, and Run lifecycle are durable agent-loop state.
  Session is pruneable working memory and raw run-local observations; the current governed Run supplies the exact Session identity used by handoff.
  Recall owns deterministic briefing/verification-plan artifacts and the bundled `todo-card-handoff` L2 recipe.
  agent-learning owns durable Learning close-out and guidance evolution.
  The repository's task/board owner owns durable handoff text; `workflow handoff` only compiles the prompt used to update it.

`workflow review` is a disposable human-facing projection over existing Contract, validation, blind-spot and implementation evidence. It may use Git to orient the reviewer when the approved Contract has a base commit, but Git/browser state never becomes lifecycle authority.

`workflow handoff` intentionally does not persist or copy an opaque chat transcript. The acting host supplies a bounded summary of the useful current-session context through `--context` or `--context-file`; Recall tells the next agent to re-ground material claims before persisting them.

For ungoverned experiments use `agent-loop session start --ephemeral`; there is no workflow shortcut that can masquerade as governed work.

TXT;
        $name = preg_quote($command, '/');
        if (preg_match_all('/^  agent-loop workflow ' . $name . ' .*\n/m', $help, $usage) > 0) {
            $about = preg_match('/^  ' . $name . ' {2,}.*\n/m', $help, $match) === 1 ? "\n" . $match[0] : '';
            $help = "Usage:\n" . implode('', $usage[0]) . $about . "\nAll commands: agent-loop workflow help\n";
        }
        echo $help;

        return 0;
    }

    /** @param list<string> $args */
    private static function isHelpRequest(array $args): bool
    {
        return count($args) === 1 && in_array($args[0], ['help', '--help', '-h'], true);
    }

    private function unknown(string $command): int
    {
        fwrite(STDERR, "Unknown workflow command: {$command}\n\n");
        $this->printHelp();

        return 1;
    }
}
