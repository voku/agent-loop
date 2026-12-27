<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * The one source of the review-triage and solution-premise guidance (#345, restored after #680 removed it from the
 * always-on discipline). Stage prompts render these lines. For a review outside a stage, both review skills quote REVIEW
 * verbatim in references/triage.md, so one review reads the rule once; ReviewTriageGuidanceTest keeps the copies identical.
 *
 * Nothing here is a phase, a questionnaire or a record: a reviewer triages a finding before deciding whether it
 * blocks, and a repair stage checks its solution premise once review findings repeat.
 */
final class ReviewTriageGuidance
{
    /** How a reviewer decides whether a finding blocks. Free of outcome tokens, so skills can quote it unchanged. */
    public const array REVIEW = [
        'A finding is not an implementation order. Triage each finding against the approved Contract before you decide whether it blocks.',
        'A finding blocks only when the candidate misses an approved goal or acceptance criterion, breaks a binding project or security rule, or when this diff introduces or worsens the defect. Name which one, with path:line evidence. A risk that existed before this diff still blocks when it breaks a binding requirement or security rule.',
        'Every other finding is a non-blocking observation: for example a pre-existing risk, one outside the approved goal, or one no change here can fully remove (a form already open in a browser, a change made outside the system). Say what is known about how often it occurs and its impact, whether a change here can remove it, and the simplest local alternative.',
        'Missing evidence is unknown, not a pass. When a fact that decides whether a finding blocks (how often it occurs, its business impact, the intended behaviour) is missing and the Contract does not settle it, ask the developer that one question instead of guessing.',
        'Your analysis may cross module boundaries; a change you ask for must fit the approved change scope.',
    ];

    /** How REVIEW maps to the outcomes of a governed review stage. */
    public const string REVIEW_STAGE_OUTCOMES = 'In this stage, a blocking finding is changes_required, a non-blocking observation is an entry of observations with pass (next to a blocking finding: an INFO or WARN entry of findings), and a question for the developer is needs_clarification.';

    /** The Contract boundary is identical for review- and validation-routed repair. */
    public const string REPAIR_CONTRACT_BOUNDARY = 'Check each proposed repair path against the approved scope. If it is covered and the approved Contract intent is unchanged, continue this Run without superseding the Contract. If the repair needs a scope or other approval-relevant Contract change, stop and use the existing Contract decision path before making that change.';

    /** Every repair stage that a review finding routed. */
    public const string REPAIR = 'A review finding is not an implementation order. If it is not a defect against the approved Contract, dispute it: submit completed with a --summary rebuttal and at least one --artifact <current candidate file>, and a fresh review judges it. When concrete evidence already shows that a fix needs new infrastructure or more scope, or cannot remove the cause, check the solution premise below before you change the candidate. Before you submit, check the repaired code and every functional or technical statement this repair adds or changes (docs, CHANGELOG, comments, messages) against concrete evidence (the code, a test or a probe), also when a reviewer worded the statement.';

    /** The same repair stages, for what the reviews reported without blocking (observations, INFO and WARN findings). */
    public const string REPAIR_REMARKS = 'A remark is an entry of observations, or an INFO or WARN finding that is not the only reason for changes_required. It does not block. Decide on each one in this repair: fix it when this diff causes the problem and a small change inside the approved scope removes it, and leave every other one. If you only dispute blocking findings, change nothing and fix no remark now: a fresh review gets your rebuttal only for the unchanged candidate. In your summary, name each remark you leave with one short reason. Learning gets every remark either way.';

    /**
     * Every other mutating agent stage: a first build, and a repair that no review finding routed. REPAIR ends with
     * the same request in the words of a repair, so a stage prompt carries one of the two, never both.
     */
    public const string BUILD_EVIDENCE = 'Before you submit, check every functional or technical statement this change adds or changes (docs, CHANGELOG, comments, messages) against concrete evidence (the code, a test or a probe).';

    /** A mutating stage that its plan follows with a validation of the candidate; %1$s names the list that runs there. */
    public const string CHECKED_AFTER_SUBMIT = 'Right after you submit completed, agent-loop runs the %1$s validation on your candidate. A failure comes back to this stage with its output; repeated failures stop for a person. Before you submit, run the checks that cover your change, and in a repair also the part that failed. Leave a long command to that run, instead of waiting for it here, only when it is in the %1$s validation list.';

    /** The same stage, when the plan accepts with commands that this run does not have. */
    public const string NOT_CHECKED_AFTER_SUBMIT = 'That run does not cover an acceptance command that is missing from the pre-review list: verify runs it only after the reviews, and a failure there stops for a person. Run such a command yourself before you submit when your change can affect it.';

    /** A read-only stage whose summary the next build receives. */
    public const string INVESTIGATION_NOTES = 'When you submit completed, the build stage gets your summary and may run in another context, which knows nothing else of your work. Write for it: the entry points and callers as path:line, what is still open, and what you ruled out and why. Mark what you did not check. Keep it short, the most important first: a long text is cut at its end.';

    /** A mutating stage whose summary every later mutating stage receives. */
    public const string BUILD_NOTES = 'When you submit completed, each later stage that changes the code, such as a repair, gets your summary and may run in another context. Name each decision that the diff does not explain, with its reason, and what you tried and dropped. Keep it short, the most important first: a long text is cut at its end.';

    /** The same stages, when they stop instead: the report comes back with the answer of a person. */
    public const string STOP_NOTES = 'When you stop with a question or a blocker instead, name in the summary what you ask, what is already done and what you tried: the next attempt gets it with the answer and may run in another context.';

    /** Lead of the premise check for the first review round of a Run. */
    public const string PREMISE_CHECK_FIRST_ROUND = 'This repair answers the first review round of this Run. Check the premise now only when concrete evidence calls for it; from the second round on it is required.';

    /** Lead of the premise check from PREMISE_CHECK_FROM_ROUND on; %d is the round. */
    public const string PREMISE_CHECK_REPEATED_ROUND = 'This repair answers review round %d of this Run. Repeated review findings are evidence that the approach itself may be the problem: check its premise before you change the candidate again.';

    /** The premise check of a repair stage that a review finding routed (#345). */
    public const array PREMISE_CHECK = [
        '1. Which approved outcome does the Contract require?',
        '2. Which assumption of the current approach makes each new fix necessary?',
        '3. Does the evidence (how often the problem occurs, its impact, whether a change here can remove it) still support that assumption?',
        '4. Is there a materially simpler route to the same approved outcome within the approved scope?',
        'Then choose one: continue fixing; use the simpler route within this Run and the approved scope and remove what it no longer needs; dispute a finding that is not a defect against the Contract, as above; or return needs_clarification when the better route would change the goal, the acceptance criteria or the scope.',
        'Do not widen the scope or add infrastructure only to keep the current approach viable. This check is not a new phase and needs no separate record: state your choice and its reason in your summary.',
    ];

    /** The review round of a Run from which a repair stage always gets the premise check. */
    public const int PREMISE_CHECK_FROM_ROUND = 2;

    /** Bytes of a review summary's first line shown per round in the review history; never an LLM summary. */
    public const int HISTORY_EXCERPT_BYTES = 240;

    /** Most recent review rounds shown in the review history. */
    public const int HISTORY_MAX_ROUNDS = 10;

    private function __construct()
    {
    }
}
