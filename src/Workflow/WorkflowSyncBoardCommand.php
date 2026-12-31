<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\Run\CanonicalJson;

/**
 * `workflow sync-board`: shows what differs between the board and the workflow, for every task, and with `--apply` settles
 * what nobody has to decide ({@see BoardSync}).
 *
 * @phpstan-import-type SyncStep from BoardSync
 */
final readonly class WorkflowSyncBoardCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $json = false;
        foreach ($args as $i => $token) {
            $json = $json || ($token === '--format' && ($args[$i + 1] ?? null) === 'json');
        }
        try {
            $sha256 = $this->parse($args);
            $sync = new BoardSync($this->rootPath);
            $plan = $sync->plan();
            // Another card, lane or decision since the plan was shown makes another plan.
            if ($sha256 !== null && !hash_equals($plan['sha256'], $sha256)) {
                throw new RuntimeException('The board or a Run changed since this plan was shown; nothing was changed. Look at the plan again.');
            }
            $results = $sha256 === null ? null : $sync->apply($plan['steps']);
            $refused = $results !== null && in_array('refused', array_column($results, 'status'), true);
            if ($json) {
                echo CanonicalJson::pretty([
                    'schema_version' => '1.0',
                    'command' => 'workflow sync-board',
                    'status' => $results === null ? 'planned' : ($refused ? 'refused' : 'applied'),
                    'plan_sha256' => $plan['sha256'],
                    'steps' => $plan['steps'],
                    'conflicts' => $plan['conflicts'],
                    'results' => $results,
                ]);

                return $refused ? 1 : 0;
            }
            foreach ($plan['steps'] as $i => $step) {
                $result = $results[$i] ?? null;
                echo match ($result['status'] ?? null) {
                    'done' => '[OK] ',
                    'refused' => '[REFUSED] ',
                    'unchanged' => '[UNCHANGED] ',
                    default => '[PLAN] ',
                } . self::line($step) . (($result['message'] ?? null) === null ? '' : ': ' . $result['message']) . "\n";
            }
            foreach ($plan['conflicts'] as $conflict) {
                echo ($conflict['needs_decision'] ? '[DECISION] ' : '[LEFT] ') . $conflict['task_id'] . ': ' . $conflict['summary'] . "\n";
            }
            if ($plan['conflicts'] !== []) {
                echo "agent-loop leaves these to a person: agent-loop workflow status <task-id>\n";
            }
            if ($plan['steps'] === []) {
                echo $plan['conflicts'] === [] ? "[OK] The board and the workflow agree.\n" : "Nothing to do without a person.\n";
            } elseif ($results === null) {
                echo 'To do this: agent-loop workflow sync-board --apply ' . $plan['sha256'] . "\n";
            }

            return $refused ? 1 : 0;
        } catch (Throwable $exception) {
            if ($json) {
                echo CanonicalJson::pretty([
                    'schema_version' => '1.0', 'command' => 'workflow sync-board', 'status' => 'error', 'error' => $exception->getMessage(),
                ]);
            } else {
                fwrite(STDERR, '[FAIL] workflow sync-board: ' . $exception->getMessage() . "\n");
            }

            return 1;
        }
    }

    /** @param SyncStep $step */
    private static function line(array $step): string
    {
        return $step['task_id'] . match ($step['action']) {
            BoardSync::END_RUN => sprintf(': its Run ends as %s, because %s archived the card', $step['run_status'], $step['decided_by']),
            default => sprintf(' %s -> %s%s', $step['from'], $step['to'], $step['archives'] ? ' -> archive' : ''),
        };
    }

    /**
     * @param list<string> $args
     *
     * @return string|null the digest after `--apply`
     */
    private function parse(array $args): ?string
    {
        $sha256 = null;
        for ($i = 0, $count = count($args); $i < $count; $i += 2) {
            $value = $args[$i + 1] ?? '';
            if ($args[$i] === '--apply' && preg_match('/^[0-9a-f]{64}$/D', $value) === 1) {
                $sha256 = $value;
            } elseif ($args[$i] !== '--format' || !in_array($value, ['text', 'json'], true)) {
                throw new InvalidArgumentException('Usage: agent-loop workflow sync-board [--apply <plan-sha256>] [--format text|json]');
            }
        }

        return $sha256;
    }
}
