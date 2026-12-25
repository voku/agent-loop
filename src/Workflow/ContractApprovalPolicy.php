<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;

/**
 * Whether the acting agent may record a candidate Contract's approval under the delegated policy.
 *
 * The policy is `contract.approval` in `.agent-loop/init.json` as committed at the Contract base commit and at HEAD
 * ({@see InitContractSettings::committedApproval()}): a working-tree edit, or a commit inside the candidate, enables
 * nothing, and switching back at HEAD withdraws delegation from every unapproved candidate. When the base does not say
 * `delegated`, the result is the plain human policy and nothing new is shown anywhere.
 *
 * Under a delegated base a named human still approves when HEAD does not agree, the task already holds a recorded
 * approval or rejection (only a task's first decision is delegated), an interview question is open or the interview
 * record cannot be read, the Contract carries the `fast_path` tag, its scope covers the project config, or the
 * Contract history cannot be read. `TaskContractStore::approve()` asks this under the Contract mutation lock.
 *
 * The config decides who approves, so an approval without a human never reaches it: `--delegated` or a fast-path task.
 * It covers the file under no name that the scope may use ({@see self::coversProjectConfig()}), and its Run does not
 * close once the file changed ({@see self::unapprovedConfigChange()}).
 *
 * A workflow preference, not a security boundary: Loop does not authenticate who committed the setting or who ran
 * the approve command.
 */
final readonly class ContractApprovalPolicy
{
    public const string AVAILABLE = 'available';
    public const string NEEDS_HUMAN = 'needs_human';

    public const string NOT_COMMITTED_AT_HEAD = 'not_committed_at_head';
    public const string EARLIER_DECISION = 'earlier_decision';
    public const string OPEN_QUESTION = 'open_question';
    public const string FAST_PATH_TAG = 'fast_path_tag';
    public const string CONFIG_IN_SCOPE = 'config_in_scope';
    public const string CONFIG_CHANGED_SINCE_BASE = 'config_changed_since_base';
    public const string STATE_UNREADABLE = 'state_unreadable';
    /** Only in a refusal: the base commit does not say `delegated`. */
    public const string NOT_DELEGATED = 'not_delegated';

    public function __construct(private string $rootPath)
    {
    }

    /** The agent command that records a delegated approval of `$revision` with the content `$contractSha256`. */
    public static function command(string $taskId, string $revision, ?string $contractSha256 = null): string
    {
        return ContractApprovalCommand::render($taskId, $revision, $contractSha256, true);
    }

    /** Why a named human approves, for `$reason` of evaluate() or NOT_DELEGATED. */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::NOT_DELEGATED => 'contract.approval is not "delegated" in ' . ProjectLayout::CONFIG_RELATIVE . ' as committed at the Contract base commit',
            self::NOT_COMMITTED_AT_HEAD => 'contract.approval is not "delegated" in ' . ProjectLayout::CONFIG_RELATIVE . ' as committed at HEAD',
            self::EARLIER_DECISION => 'the task already holds a recorded Contract approval or rejection, and only its first decision may be delegated',
            self::OPEN_QUESTION => 'an interview question is open, or the interview record cannot be read',
            self::FAST_PATH_TAG => 'the Contract carries the fast_path tag',
            self::CONFIG_IN_SCOPE => 'the Contract scope covers ' . ProjectLayout::CONFIG_RELATIVE,
            self::CONFIG_CHANGED_SINCE_BASE => ProjectLayout::CONFIG_RELATIVE . ' as committed at HEAD is not the one at the Contract base commit',
            default => 'the Contract history cannot be read',
        };
    }

    /** The refusal of a `--delegated` approval; the code prefix lets `workflow approve` route it to the human. */
    public static function refusal(TaskContract $contract, string $reason): string
    {
        return sprintf(
            'DELEGATED_APPROVAL_REFUSED (%s): a named human approves Contract revision %d of %s because %s. Nothing was recorded; the human approves with %s.',
            $reason,
            $contract->revision,
            $contract->taskId,
            self::explain($reason),
            ContractApprovalCommand::render($contract->taskId, (string) $contract->revision, $contract->contentSha256()),
        );
    }

    /**
     * `delegated` is true only when the agent may approve; `reason` names why a human approves under a delegated base,
     * and is null under the plain human policy.
     *
     * @return array{delegated: bool, reason: ?string, warnings: list<string>}
     */
    public function evaluate(TaskContract $contract): array
    {
        $settings = new InitContractSettings($this->rootPath);
        $base = $settings->committedApproval($contract->baseCommit);
        if ($base['mode'] !== InitContractSettings::APPROVAL_DELEGATED) {
            return ['delegated' => false, 'reason' => null, 'warnings' => $base['warnings']];
        }
        $head = $settings->committedApproval(GitWorkTree::headCommit($this->rootPath));
        $reason = $head['mode'] === InitContractSettings::APPROVAL_DELEGATED
            ? $this->humanReason($contract)
            : self::NOT_COMMITTED_AT_HEAD;

        return ['delegated' => $reason === null, 'reason' => $reason, 'warnings' => $head['warnings']];
    }

    /**
     * The keys a candidate's projections gain: none under the plain human policy.
     *
     * @param array{delegated: bool, reason: ?string, warnings: list<string>} $evaluation
     *
     * @return array{}|array{delegated_approval: string}|array{delegated_approval: string, delegated_approval_reason: string}
     */
    public static function fields(array $evaluation): array
    {
        if ($evaluation['delegated']) {
            return ['delegated_approval' => self::AVAILABLE];
        }

        return $evaluation['reason'] === null ? [] : ['delegated_approval' => self::NEEDS_HUMAN, 'delegated_approval_reason' => $evaluation['reason']];
    }

    /**
     * Whether a scope entry is the project config or a directory that holds it. Compared by file, not by name: a
     * symbolic link, a hard link or another spelling on a case-insensitive file system reaches the same file.
     *
     * @param list<string> $scope
     */
    public function coversProjectConfig(array $scope): bool
    {
        if (ApprovedScope::fromEntries($scope)->contains(ProjectLayout::CONFIG_RELATIVE)) {
            return true;
        }
        $root = realpath($this->rootPath);
        $config = $root === false ? false : realpath($root . '/' . ProjectLayout::CONFIG_RELATIVE);
        if ($root === false || $config === false) {
            return false;
        }
        $holders = [];
        for ($path = $config; !isset($holders[$path]); $path = $path === $root ? $path : dirname($path)) {
            $holders[$path] = self::fileIdentity($path);
        }
        foreach ($scope as $entry) {
            $identity = self::fileIdentity(PathResolver::join($root, $entry));
            if ($identity !== null && in_array($identity, $holders, true)) {
                return true;
            }
        }

        return false;
    }

    /** Why a fast-path Contract is refused when its scope covers the project config. */
    public static function fastPathRefusal(string $taskId): string
    {
        return sprintf(
            'FAST_PATH_CONFIG_REFUSED: %1$s decides who approves a Contract, and a fast-path task closes without a human review, so it cannot cover that file. Nothing was approved. Plan it as a standard Contract, which a named human approves: agent-loop workflow plan %2$s --by <actor> --goal <goal> --file %1$s --validation <command>.',
            ProjectLayout::CONFIG_RELATIVE,
            $taskId,
        );
    }

    /**
     * What the project config holds now, in the working tree and as committed at HEAD. An approval without a human
     * records it, so that a later change is seen whoever made it and however.
     *
     * @return array{working_tree: ?string, committed: ?string}
     */
    public function projectConfig(): array
    {
        return [
            'working_tree' => self::configOnDisk($this->rootPath),
            'committed' => self::configInCommit($this->rootPath, GitWorkTree::headCommit($this->rootPath)),
        ];
    }

    /**
     * Why this Contract's Run cannot close: its approval was no human one, and the project config is not the one that was
     * recorded with it. Null when nothing changed, and for an approval that recorded no config.
     *
     * It compares content, in the working tree and at HEAD, so a rename, a link or a commit that was put back in the
     * working tree is seen too. An isolated Run answers for its own worktree; every other Run answers for the owner
     * checkout, also when `finish --workspace` observes another one.
     */
    public function unapprovedConfigChange(TaskContract $contract): ?string
    {
        $change = $this->configChange($contract);

        return $change === null ? null : sprintf(
            '%1$s changed after Contract revision %2$d was approved (%3$s%4$s). That file decides who approves a Contract, and this approval does not cover it. Undo the change. Or keep it, for example when a merge brought it in, and let a named human approve a revision with that file: agent-loop workflow plan %5$s --supersede --add-scope %1$s --by <actor>.%6$s',
            ProjectLayout::CONFIG_RELATIVE,
            $contract->approvalCarriedFromRevision ?? $contract->revision,
            $change['in_working_tree'] ? 'in the working tree' : 'in a commit',
            $change['checkout'] === null ? '' : ' of ' . $change['checkout'],
            $contract->taskId,
            $change['new_worktree'] ? ' That revision starts in a new worktree; take your changes there.' : '',
        );
    }

    /**
     * Whether a human decides about that change before anything else about the Run: the RunManifest reports it as the
     * verification gate. Until then neither a review acknowledgement nor a Learning decision would let the Run close.
     *
     * @param array<string, array<string, mixed>> $references RunManifest::$references
     */
    public static function waitsForConfigDecision(array $references): bool
    {
        return ($references['verification']['state'] ?? null) === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'approval_authority';
    }

    /**
     * The same change as facts, for the card of the human who decides about it. `checkout` is null for the owner
     * checkout. `view` prints the difference to the Contract base commit. `view_shows` says what that is: the change,
     * the change together with an edit from before the approval, or nothing (then `view` is null), because the file is
     * back to its content at the base commit or because Git has no version of it.
     *
     * @return array{in_working_tree: bool, in_commit: bool, checkout: ?string, new_worktree: bool, view: ?string, view_shows: 'change'|'change_and_earlier_edit'|'same_as_base'|'not_in_git'}|null
     */
    public function configChange(TaskContract $contract): ?array
    {
        $approved = $contract->approvedProjectConfig;
        if ($approved === null) {
            return null;
        }
        $known = [$approved['working_tree'], $approved['committed']];
        $own = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($contract->taskId) ?? $this->rootPath;
        foreach (array_unique([$own, ObservedWorkspace::bound($this->rootPath) ?? $own]) as $checkout) {
            // `enter` creates a missing worktree of an isolated Run again; until then there is nothing to compare.
            if (!is_dir($checkout)) {
                continue;
            }
            $isOwner = realpath($checkout) === realpath($this->rootPath);
            $onDisk = self::configOnDisk($checkout);
            $committed = self::configInCommit($checkout, GitWorkTree::headCommit($checkout));
            $inWorkingTree = !in_array($onDisk, $isOwner ? [$approved['working_tree']] : $known, true);
            $inCommit = !in_array($committed, $known, true);
            if ($inWorkingTree || $inCommit) {
                $base = $contract->baseCommit;
                $atBase = self::configInCommit($checkout, $base);
                $shows = match (true) {
                    // `git diff` says nothing about a file that neither commit has.
                    $base === null || ($committed === null && $atBase === null) => 'not_in_git',
                    ($inWorkingTree ? $onDisk : $committed) === $atBase => 'same_as_base',
                    $isOwner && $approved[$inWorkingTree ? 'working_tree' : 'committed'] !== $atBase => 'change_and_earlier_edit',
                    default => 'change',
                };

                return [
                    'in_working_tree' => $inWorkingTree,
                    'in_commit' => $inCommit,
                    'checkout' => $isOwner ? null : $checkout,
                    'new_worktree' => !$isOwner && $checkout === $own,
                    'view' => in_array($shows, ['not_in_git', 'same_as_base'], true) ? null : sprintf(
                        'git %sdiff %s %s-- %s',
                        $isOwner ? '' : '-C ' . escapeshellarg($checkout) . ' ',
                        $base,
                        $inWorkingTree ? '' : 'HEAD ',
                        ProjectLayout::CONFIG_RELATIVE,
                    ),
                    'view_shows' => $shows,
                ];
            }
        }

        return null;
    }

    /** The content of the project config in a checkout, and whether the path is a link; null when there is no file. */
    private static function configOnDisk(string $checkout): ?string
    {
        $path = $checkout . '/' . ProjectLayout::CONFIG_RELATIVE;
        clearstatcache(true, $path);
        $link = is_link($path) ? 'link to ' . readlink($path) . "\n" : '';
        if ($link === '' && !file_exists($path)) {
            return null;
        }

        return self::configDigest($link . (is_file($path) ? file_get_contents($path) : ''));
    }

    private static function configInCommit(string $checkout, ?string $commit): ?string
    {
        $content = $commit === null ? null : GitWorkTree::fileAt($checkout, $commit, ProjectLayout::CONFIG_RELATIVE);

        return $content === null ? null : self::configDigest($content);
    }

    /** Git may convert line ends at checkout, and GitWorkTree trims what it reads; neither changes a JSON file. */
    private static function configDigest(string $content): string
    {
        return 'sha256:' . hash('sha256', trim(str_replace("\r\n", "\n", $content)));
    }

    /** @return array{int, int}|null device and inode of the file that $path leads to; null when there is none */
    private static function fileIdentity(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = file_exists($path) ? stat($path) : false;

        return $stat === false || $stat['ino'] === 0 ? null : [$stat['dev'], $stat['ino']];
    }

    private function humanReason(TaskContract $contract): ?string
    {
        try {
            foreach ((new TaskContractStore($this->rootPath))->supersededRevisions($contract->taskId) as $earlier) {
                // Any recorded decision: human, delegated, quick or carried approvals, rejections and change requests.
                if ($earlier->approvedBy !== null || $earlier->rejectedBy !== null) {
                    return self::EARLIER_DECISION;
                }
            }
        } catch (Throwable) {
            return self::STATE_UNREADABLE;
        }
        // Whatever contract.interview says: an agent could otherwise record a question and approve past it.
        $interview = (new ContractInterviewGate($this->rootPath))->evaluate($contract);
        if ($interview['state'] === ContractInterviewGate::UNREADABLE
            || $interview['open_question_ids'] !== []
            || $interview['open_developer_question_ids'] !== []) {
            return self::OPEN_QUESTION;
        }

        return match (true) {
            in_array('fast_path', $contract->tags, true) => self::FAST_PATH_TAG,
            $this->coversProjectConfig($contract->scope) => self::CONFIG_IN_SCOPE,
            // Else the Run could end with the rules of the base commit, and nobody would have asked for them.
            $this->projectConfig()['committed'] !== self::configInCommit($this->rootPath, $contract->baseCommit) => self::CONFIG_CHANGED_SINCE_BASE,
            default => null,
        };
    }
}
