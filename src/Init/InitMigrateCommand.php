<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use Throwable;

/** `setup migrate`: brings the saved files of this project to the current format, or with --check only says what would change. */
final readonly class InitMigrateCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $json = false;
        $check = false;
        $applied = false;
        try {
            foreach ($tokens as $token) {
                match ($token) {
                    '--check' => $check = true,
                    '--format=json' => $json = true,
                    '--format=text' => $json = false,
                    default => throw new InvalidArgumentException('supported options are --check and --format=text|json, got ' . $token . '.'),
                };
            }
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, '[FAIL] setup migrate: ' . $exception->getMessage() . "\n");

            return 1;
        }

        try {
            $migration = new ProjectMigration($this->rootPath);
            $plan = $migration->plan();
            if (!$check && $plan->steps !== [] && $plan->conflicts === []) {
                $plan = $migration->apply();
                $applied = true;
            }
        } catch (Throwable $exception) {
            if (!$json) {
                fwrite(\STDERR, '[FAIL] setup migrate: ' . $exception->getMessage() . "\n");

                return 1;
            }
            $plan = new ProjectMigrationPlan([], [['owner' => 'agent-loop', 'reason' => $exception->getMessage()]]);
        }

        if ($json) {
            echo json_encode([
                'schema_version' => '1.0',
                'type' => 'project-migration',
                'needed' => $plan->isNeeded(),
                'applied' => $applied,
                'steps' => $plan->steps,
                'conflicts' => $plan->conflicts,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } else {
            $this->render($plan, $applied);
        }

        return $applied || !$plan->isNeeded() ? 0 : 1;
    }

    private function render(ProjectMigrationPlan $plan, bool $applied): void
    {
        if (!$plan->isNeeded()) {
            echo "[OK] setup migrate: nothing to migrate\n";

            return;
        }
        foreach ($plan->conflicts as $conflict) {
            echo '[FAIL] ' . $conflict['owner'] . ': ' . InitConfigLoader::oneLine($conflict['reason']) . "\n";
        }
        foreach ($plan->steps as $step) {
            echo ($applied ? '[OK] ' : '[WARN] ') . $step['owner'] . ' ' . $step['kind'] . ': ' . InitConfigLoader::oneLine($step['path'])
                . ($step['to'] === null ? '' : ' -> ' . InitConfigLoader::oneLine($step['to']))
                . ' (' . InitConfigLoader::oneLine($step['reason']) . ")\n";
        }
        echo match (true) {
            $applied => count($plan->steps) . " change(s) made. Review them and commit them on their own.\n",
            $plan->conflicts !== [] => "Nothing was changed. Resolve what is marked [FAIL], then run " . ProjectMigration::COMMAND . " again.\n",
            default => 'Nothing was changed. Run ' . ProjectMigration::COMMAND . " to make these changes.\n",
        };
    }
}
