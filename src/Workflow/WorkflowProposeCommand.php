<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\ProjectLayout;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * `workflow propose`: a person writes the Contract of a task, or its next revision, in a form.
 *
 * `workflow plan` is the command of an agent: it has every field, and a list that is left out is kept. A form shows whole
 * lists, so here a list that is left out is empty, and the fields a form does not have are kept by
 * TaskContractStore::reviseKeeping(). `--replaces` names the revision the form showed, so that it never overwrites a
 * newer one. The result waits for approval like any other candidate.
 */
final readonly class WorkflowProposeCommand
{
    private const array LISTS = ['--scope' => 'scope', '--validation' => 'validation', '--non-goal' => 'non_goals', '--acceptance' => 'acceptance_criteria'];

    private const array SINGLE = ['--replaces', '--by', '--goal', '--replan-rejected', '--format'];

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $last = array_search('--format', $args, true);
        $json = $last !== false && ($args[$last + 1] ?? null) === 'json';
        try {
            $task = (new WorkflowTaskId($args[0] ?? ''))->value;
            $draft = in_array(array_slice($args, 1), [['--draft'], ['--draft', '--format', 'json'], ['--draft', '--format', 'text']], true);
            $answer = $draft ? $this->draft($task) : $this->propose($task, self::parse(array_slice($args, 1)));
            echo $json ? WorkflowAnswer::json('workflow propose', $task, $answer) : self::text($task, $answer);

            return 0;
        } catch (Throwable $error) {
            return WorkflowAnswer::failed('workflow propose', $args[0] ?? null, $error, $json);
        }
    }

    /**
     * What a form starts with, and what the next revision would do. It writes nothing.
     *
     * @return array<string, mixed>
     */
    private function draft(string $task): array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($task);
        if ($contract === null) {
            $card = BoardRunSync::listedCard($this->rootPath, $task)['card'] ?? null;
            PrintedCommands::keep([$card->title ?? '']);

            return [
                'replaces' => null,
                'revision' => 1,
                'goal' => $card->title ?? '',
                'scope' => [],
                'validation' => [],
                'non_goals' => [],
                'acceptance_criteria' => [],
                'rejected' => null,
                'ends_session' => null,
            ];
        }
        if ($contract->isRetired()) {
            throw new RuntimeException('Contract revision ' . $contract->revision . ' of ' . $task . ' was retired. That is final: it cannot be planned again.');
        }
        $tags = TaskContract::tagsKeptOnRevision($contract->tags);

        return [
            'replaces' => $contract->revision,
            'revision' => $contract->revision + 1,
            'goal' => $contract->goal,
            'scope' => $contract->scope,
            'validation' => $contract->validation,
            'non_goals' => $contract->nonGoalsKeptOnRevision($tags),
            'acceptance_criteria' => $contract->acceptanceCriteriaKeptOnRevision($tags),
            // Set when a person said no to the work: the next revision needs their decision to plan it again.
            'rejected' => $contract->isRejection() ? ['revision' => $contract->revision, 'by' => $contract->rejectedBy, 'reason' => $contract->rejectionReason] : null,
            'ends_session' => $this->activeSession($task)?->id,
        ];
    }

    /**
     * @param array{replaces: int|null, by: string, goal: string, replan: int|null, scope: list<string>, validation: list<string>, non_goals: list<string>, acceptance_criteria: list<string>} $form
     *
     * @return array<string, mixed>
     */
    private function propose(string $task, array $form): array
    {
        $contracts = new TaskContractStore($this->rootPath);
        $warnings = [];
        if ($form['replaces'] === null) {
            if ($form['replan'] !== null) {
                throw new InvalidArgumentException('--replan-rejected needs the revision that --replaces names.');
            }
            // Refused by the store when somebody wrote a Contract meanwhile.
            $contract = $contracts->create(
                $task,
                $form['goal'],
                $form['scope'],
                $form['non_goals'],
                $form['validation'],
                $form['by'],
                GitWorkTree::headCommit($this->rootPath),
                acceptanceCriteria: $form['acceptance_criteria'],
            );
        } else {
            $session = $this->activeSession($task);
            $contract = $contracts->reviseKeeping(
                $task,
                $form['goal'],
                $form['scope'],
                $form['validation'],
                $form['by'],
                $form['non_goals'],
                $form['acceptance_criteria'],
                $form['replan'],
                $form['replaces'],
                $warnings,
            );
            if ($session !== null) {
                // After the Contract, as in `workflow plan`: if this fails, the candidate already stops the old work.
                (new SessionStore())->setStatus($session, SessionStatus::DROPPED);
            }
        }

        return [
            'action' => $form['replaces'] === null ? 'created' : 'revised',
            'revision' => $contract->revision,
            'status' => $contract->status,
            'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
            'warnings' => $warnings,
        ];
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{replaces: int|null, by: string, goal: string, replan: int|null, scope: list<string>, validation: list<string>, non_goals: list<string>, acceptance_criteria: list<string>}
     */
    private static function parse(array $tokens): array
    {
        $single = [];
        $lists = ['scope' => [], 'validation' => [], 'non_goals' => [], 'acceptance_criteria' => []];
        for ($i = 0, $count = count($tokens); $i < $count; $i += 2) {
            $option = $tokens[$i];
            $value = trim($tokens[$i + 1] ?? '');
            if (!isset(self::LISTS[$option]) && !in_array($option, self::SINGLE, true)) {
                throw new InvalidArgumentException('Unknown option: ' . $option);
            }
            if ($value === '') {
                throw new InvalidArgumentException($option . ' needs a value.');
            }
            if (isset(self::LISTS[$option])) {
                $lists[self::LISTS[$option]][] = $option === '--scope' ? TaskContractStore::normalizeScopePath($value) : $value;
            } elseif (isset($single[$option])) {
                throw new InvalidArgumentException($option . ' may be given only once.');
            } else {
                $single[$option] = $value;
            }
        }
        foreach (['--replaces', '--by', '--goal'] as $option) {
            if (!isset($single[$option])) {
                throw new InvalidArgumentException($option . ' is required.');
            }
        }
        foreach (['--scope' => 'scope', '--validation' => 'validation'] as $option => $list) {
            if ($lists[$list] === []) {
                throw new InvalidArgumentException($option . ' is required at least once.');
            }
        }
        if (!in_array($single['--format'] ?? 'text', ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format must be text or json.');
        }

        return [
            'replaces' => $single['--replaces'] === 'none' ? null : self::revision('--replaces', $single['--replaces'], ' or none'),
            'by' => $single['--by'],
            'goal' => $single['--goal'],
            'replan' => isset($single['--replan-rejected']) ? self::revision('--replan-rejected', $single['--replan-rejected']) : null,
            ...$lists,
        ];
    }

    private static function revision(string $option, string $value, string $or = ''): int
    {
        return preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1
            ? (int) $value
            : throw new InvalidArgumentException($option . ' needs a Contract revision' . $or . '.');
    }

    private function activeSession(string $task): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();

        return is_dir($root) ? (new SessionStore())->activeForTask($root, $task) : null;
    }

    /** @param array<string, mixed> $answer */
    private static function text(string $task, array $answer): string
    {
        $lines = [];
        foreach ($answer as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $key => $entry) {
                if (is_scalar($entry)) {
                    $lines[] = '  ' . str_replace('_', ' ', $name) . (is_string($key) ? ' ' . $key : '') . ': ' . TerminalText::line((string) $entry);
                }
            }
        }

        return TerminalText::line($task) . "\n" . implode("\n", $lines) . "\nNothing is approved by this. Read the decision: agent-loop workflow status " . $task . "\n";
    }
}
