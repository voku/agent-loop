<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\OwnerArtifactFixture;

use voku\AgentRecallCompiler\Output\CompiledRecallOutputPaths;

final class Paths
{
    public function reported(string $dir, string $task): void
    {
        $name = 'sys';
        $paths = [
            $dir . '/system.md',
            '/' . 'meta.json',
            "{$dir}/system.md",
            sprintf('%s/meta.json', $dir),
            '.agent-loop/recall/X/system.md',
            '.agent-loop/recall/' . $task . '/validation-plan.md',
            $dir . '/facts.json',
            $dir . '/recall.bundle.json',
            $dir . '/selection-report.json',
            $dir . '/feedback-assessment.draft.json',
            '/' . $name . 'tem.md',
            'build/' . $task . '/verification-key.json',
        ];
        unset($paths);
    }

    public function notReported(string $dir, string $dynamic, bool $flag, CompiledRecallOutputPaths $owner): void
    {
        $values = [
            'Recall writes system.md next to meta.json.',
            $dir . '/' . $dynamic,
            $dir . ($flag ? '/notes.md' : '/other.json'),
            $owner->briefing(),
            '.agent-loop/map/meta.json',
            'docs/' . 'system.md.dist',
            "{$dir}",
        ];
        unset($values);
    }
}
