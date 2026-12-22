<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;

final class ProjectPlanningRecommendationsTest extends TestCase
{
    public function testTheNewProseChoiceDoesNotOfferManualWithACommittedRequiredReviewer(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            file_put_contents($root . '/.agent-loop/init.json', '{"review":{"required_reviewers":["correctness"],"documentation_paths":["docs/**"]}}');
            $git = 'git -C ' . escapeshellarg($root);
            exec($git . ' init -q && ' . $git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm initial', $output, $status);
            self::assertSame(0, $status);
            $commit = trim((string) shell_exec($git . ' rev-parse HEAD'));
            $policy = new InitReviewPolicySettings($root);
            self::assertSame(['correctness'], $policy->committedRequiredReviewers($commit));
            self::assertNotContains('manual', $policy->planningProseProfiles($commit));
            self::assertContains('surgical', $policy->planningProseProfiles($commit));
            $wizard = new InitWizardCommand($root);
            $question = array_column($wizard->inspect()['questions'], null, 'id')['planning.prose_review_profile'];
            self::assertNotContains('manual', $question['options']);
            try {
                $wizard->inspect(['planning.prose_review_profile' => 'manual']);
                self::fail('A new no-review recommendation must not be accepted with a required reviewer.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('planning.prose_review_profile', $exception->getMessage());
            }
            file_put_contents($root . '/.agent-loop/init.json', '{}');
            self::assertNotContains('manual', $policy->planningProseProfiles($commit), 'Uncommitted edits cannot remove a required reviewer.');
            exec($git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm no-reviewer', $output, $status);
            self::assertSame(0, $status);
            $withoutRequired = trim((string) shell_exec($git . ' rev-parse HEAD'));
            self::assertContains('manual', $policy->planningProseProfiles($withoutRequired));
            $question = array_column($wizard->inspect()['questions'], null, 'id')['planning.prose_review_profile'];
            self::assertContains('manual', $question['options']);
            self::assertNotContains('manual', $policy->planningProseProfiles(null), 'Unknown committed configuration cannot establish that no reviewer is required.');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testWizardPreviewAndApplyPreserveSiblingsAndRejectStaleOrForbiddenChoices(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            $path = $root . '/.agent-loop/init.json';
            $original = '{"version":1,"map":{"paths":["src"]}}';
            file_put_contents($path, $original);
            $git = 'git -C ' . escapeshellarg($root);
            exec($git . ' init -q && ' . $git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm initial', $output, $status);
            self::assertSame(0, $status);
            $wizard = new InitWizardCommand($root);
            $result = $wizard->inspect(['planning.prose_review_profile' => 'manual']);
            self::assertSame($original, file_get_contents($path), 'Preview never writes.');
            self::assertSame('supported', $result['changes'][0]['apply']['status']);
            self::assertStringContainsString('rerun the wizard', $result['changes'][0]['apply']['instruction']);
            self::assertStringContainsString('Commit .agent-loop/init.json after applying: enter reads only the committed values.', $result['changes'][0]['apply']['instruction']);
            $plan = (new \voku\AgentLoop\Init\InitPlanCommand($root))->inspectPlanning('prose_review_profile', 'manual');
            $args = ['--planning-key=prose_review_profile', '--planning-value=manual', '--evidence-sha256=' . $plan['evidence_sha256'], '--accept=planning'];
            $changed = '{"version":1,"map":{"paths":["lib"]}}';
            file_put_contents($path, $changed);
            self::assertSame(1, (new \voku\AgentLoop\Init\InitApplyCommand($root))->run([...$args, '--yes']), 'A stale preview must not authorize a write.');
            self::assertSame($changed, file_get_contents($path));
            file_put_contents($path, $original);
            ob_start();
            try {
                self::assertSame(0, (new \voku\AgentLoop\Init\InitApplyCommand($root))->run([...$args, '--dry-run']));
                self::assertSame($original, file_get_contents($path));
                self::assertSame(0, (new \voku\AgentLoop\Init\InitApplyCommand($root))->run([...$args, '--yes']));
            } finally {
                ob_end_clean();
            }
            $saved = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['paths' => ['src']], $saved['map']);
            self::assertSame('manual', $saved['planning']['prose_review_profile']);
            self::assertSame([], $wizard->inspect(['planning.prose_review_profile' => ['action' => 'keep']])['changes']);
            file_put_contents($path, '{"review":{"required_reviewers":["correctness"]}}');
            $this->expectException(\InvalidArgumentException::class);
            (new \voku\AgentLoop\Init\InitPlanCommand($root))->inspectPlanning('prose_review_profile', 'manual');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testBlindspotStageReceivesTheSpecificReasonAndFindingInTheContractGoal(): void
    {
        $goal = 'Check cross-component impact: earlier finding GH-1716 missed coupled config surfaces; does this candidate update all owners?';
        $contract = new \voku\AgentLoop\Workflow\TaskContract('PLAN-1', $goal, ['src/Foo.php'], [], ['make test'], 'approved', 1, '2026-01-01', '2026-01-01', '/contract.json', 'planner');
        $profile = \voku\AgentLoop\Execution\ExecutionProfile::firstParty(\voku\AgentLoop\Execution\ExecutionProfileName::STANDARD);
        $plan = \voku\AgentLoop\Execution\ExecutionPlan::resolve($profile, 'PLAN-1', 'run:PLAN-1:abc', 1, ['path' => '/contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)], str_repeat('b', 40), '2026-01-01');
        $stage = array_values(array_filter($plan->stages, static fn ($stage): bool => $stage->id === 'blindspot-review'))[0];
        $prompt = (new \ReflectionMethod(\voku\AgentLoop\Execution\ExecutionGateway::class, 'prompt'))->invoke(
            new \voku\AgentLoop\Execution\ExecutionGateway(sys_get_temp_dir()),
            $contract,
            $plan,
            $stage,
            1,
            [\voku\AgentLoop\Execution\StageOutcome::PASS],
            null,
            null,
            null,
            null,
            [],
            [],
            [],
            [],
            false,
            false,
        );
        self::assertStringContainsString($goal, $prompt);
        self::assertStringContainsString('GH-1716', $prompt);
    }

    public function testWizardReportsMalformedConfigAsAPrerequisiteForPlanningChanges(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            file_put_contents($root . '/.agent-loop/init.json', '{invalid');
            $wizard = new InitWizardCommand($root);
            $result = $wizard->inspect(['planning.blindspot_policy' => 'when_evidence']);
            self::assertSame('prerequisite_required', $result['changes'][0]['apply']['status']);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testBlindspotChoiceRefusesAnInvalidReviewPolicy(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            file_put_contents($root . '/.agent-loop/init.json', '{"review":{"required_reviewers":"correctness"}}');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('REVIEW_POLICY_INVALID');
            (new \voku\AgentLoop\Init\InitPlanCommand($root))->inspectPlanning('blindspot_policy', 'when_evidence');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testWizardRefusesNoReviewWhenTheSameAnswersAddARequiredReviewer(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            file_put_contents($root . '/.agent-loop/init.json', '{}');
            $git = 'git -C ' . escapeshellarg($root);
            exec($git . ' init -q && ' . $git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm initial', $output, $status);
            self::assertSame(0, $status);
            $wizard = new InitWizardCommand($root);
            $questions = array_column($wizard->inspect(['review.required_reviewers' => ['correctness']])['questions'], null, 'id');
            self::assertNotContains('manual', $questions['planning.prose_review_profile']['options']);
            $this->expectException(\InvalidArgumentException::class);
            $wizard->inspect(['planning.prose_review_profile' => 'manual', 'review.required_reviewers' => ['correctness']]);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testThePlanTemplateReceivesOnlyCommittedPlanningChoices(): void
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        try {
            file_put_contents($root . '/.agent-loop/init.json', '{"planning":{"prose_review_profile":"manual","blindspot_policy":"when_evidence"}}');
            $git = 'git -C ' . escapeshellarg($root);
            exec($git . ' init -q && ' . $git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm initial', $output, $status);
            self::assertSame(0, $status);
            file_put_contents($root . '/.agent-loop/init.json', '{"planning":{"prose_review_profile":"standard"}}');
            file_put_contents($root . '/.agent-loop/init.local.json', '{"planning":{"prose_review_profile":"standard"}}');

            ob_start();
            try {
                $exit = (new HostFrontDoorCommand($root))->run('enter', ['PLAN-1', '--format=json']);
                $output = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertSame(1, $exit);
            $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('command_template', $data['next_action_kind']);
            self::assertSame(['prose_review_profile' => 'manual', 'blindspot_policy' => 'when_evidence'], $data['references']['project_planning']['choices']);
            self::assertSame(1, substr_count($output, '"project_planning"'));
            self::assertStringContainsString('agent instructions are not automatically pure prose', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('if uncertain, keep the normal path', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('without concrete evidence propose the correctness review alone', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('with evidence add the blind-spot reviewer', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('a change to what a safeguard enforces keeps both reviews', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('Never remove a required reviewer', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('--reviewers replaces a configured review.reviewers list', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString("Under delegated approval select only prose_review_profile without the developer's word.", $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('project_default proposes nothing', $data['references']['project_planning']['instruction']);
            self::assertStringContainsString('workflow execution-profile <task-id> --profile <profile> [--reviewers <id,...>] --by <actor>', $data['references']['project_planning']['instruction']);

            ob_start();
            try {
                $planExit = (new \voku\AgentLoop\Workflow\WorkflowPlanCommand($root))->run(['PLAN-1', '--by', 'tester', '--file', '.agent-loop/init.json', '--goal', 'Inspect existing planning config', '--validation', 'true']);
                ob_clean();
                (new HostFrontDoorCommand($root))->run('enter', ['PLAN-1', '--format=json']);
                $decision = json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
            self::assertSame(0, $planExit);
            self::assertNotSame('command_template', $decision['next_action_kind']);
            self::assertArrayNotHasKey('project_planning', $decision['references'] ?? [], 'Planning guidance must not leak into unrelated decisions.');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testSetupReportsAMalformedPlanningSectionAndStaysSilentForAValidOne(): void
    {
        $warnings = static fn (string $config): array => (new InitConfigLoader(sys_get_temp_dir()))->load('init.json', $config)['warnings'];

        self::assertSame(['[WARN] setup config: planning must be an object'], $warnings('{"planning":["manual"]}'));
        self::assertSame(['[WARN] setup config: planning has unknown setting prose_review_profil; expected prose_review_profile, blindspot_policy'], $warnings('{"planning":{"prose_review_profil":"manual"}}'));
        self::assertSame(
            [
                '[WARN] setup config: planning.prose_review_profile must be project_default, manual, surgical or standard',
                '[WARN] setup config: planning.blindspot_policy must be project_default or when_evidence',
            ],
            $warnings('{"planning":{"prose_review_profile":true,"blindspot_policy":"never"}}'),
        );
        self::assertSame([], $warnings('{"planning":{"prose_review_profile":"manual","blindspot_policy":"when_evidence"}}'));
        self::assertSame([], $warnings('{}'));

        $root = $this->project('{"planning":{"blindspot_policy":"never"}}');
        try {
            [, $stdout, $stderr] = $this->cli($root, ['setup', 'status']);
            self::assertStringContainsString('[WARN] setup config: planning.blindspot_policy must be project_default or when_evidence', $stdout . $stderr);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testEnterNamesTheRequiredReviewerThatMakesManualUnavailableAndWarnsOnce(): void
    {
        $root = $this->project('{"planning":{"prose_review_profile":"manual"},"review":{"required_reviewers":["correctness"]}}');
        try {
            [, $stdout] = $this->cli($root, ['enter', 'PLAN-1', '--format=json']);
            $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('project_planning', $data['references']);
            $messages = array_column($data['warnings'], 'message', 'code');
            self::assertStringContainsString('manual is unavailable because review.required_reviewers is configured', $messages['enter.planning_unavailable']);

            [, $text] = $this->cli($root, ['enter', 'PLAN-1']);
            self::assertStringContainsString("\n[WARN] Committed planning recommendations are unavailable:", $text);
            self::assertStringNotContainsString('[WARN] [WARN]', $text);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testAGermanProjectReadsThePlanningChoicesAndTheAdviceInGerman(): void
    {
        $root = $this->project('{"prompting":{"language":"de"},"planning":{"blindspot_policy":"when_evidence"}}');
        try {
            [$exit, , $wizard] = $this->cli($root, ['setup', 'wizard', '--interactive'], str_repeat("\n", 40));
            self::assertSame(0, $exit, $wizard);
            foreach ([
                'Bestehende Review-Richtlinie für Projekt und Aufgabe beibehalten. (project_default)',
                'Keine Loop-Review-Runde, nur wenn kein verpflichtender Reviewer konfiguriert ist. (manual)',
                'Review-Stufen nach Anwendung der committeten Projektrichtlinie: review. (surgical)',
                'Review-Stufen nach Anwendung der committeten Projektrichtlinie: correctness-review, blindspot-review. (standard)',
                'Ohne konkreten Anlass nur das Correctness-Review vorschlagen; den Blind-Spot-Reviewer ergänzen, wenn',
            ] as $line) {
                self::assertStringContainsString($line, $wizard);
            }

            [, $text] = $this->cli($root, ['enter', 'PLAN-1']);
            self::assertMatchesRegularExpression('/^Planungsempfehlungen des Projekts \(nur Empfehlung; committet in [0-9a-f]{40}\):$/m', $text);
            self::assertStringContainsString('  Nur eine Empfehlung: Stufe die Aufgabe anhand der tatsächlichen Änderungen ein', $text);
            self::assertStringNotContainsString('Advisory only: classify', $text);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testEnterTellsThePlannerWhichChecksExternalCiRuns(): void
    {
        $root = $this->project('{"contract":{"validation":{"external_ci":{"composer ci":"composer.json","make all":"missing.yml"}}}}');
        try {
            [, $stdout] = $this->cli($root, ['enter', 'PLAN-1', '--format=json']);
            $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([['command' => 'composer ci', 'ci_file' => 'composer.json']], $data['references']['external_ci']['checks']);
            self::assertStringContainsString('Leave them out of --validation', $data['references']['external_ci']['instruction']);
            self::assertStringContainsString('missing.yml', array_column($data['warnings'], 'message', 'code')['enter.external_ci_invalid']);

            [, $text] = $this->cli($root, ['enter', 'PLAN-1']);
            self::assertStringContainsString("\nChecks the project leaves to external CI:\n  - composer ci (composer.json)\n  The project's external CI runs these checks", $text);
            self::assertStringNotContainsString('[WARN] [WARN]', $text);
            self::assertArrayNotHasKey('prepare', $data['references']['external_ci']);
            self::assertStringNotContainsString('prepare command', $data['references']['external_ci']['instruction'] . $text);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** #1974: a planner who lists the focused checks learns of the preparation before the plan warns about it. */
    public function testEnterNamesThePrepareCommandsWithTheExternalChecks(): void
    {
        $root = $this->project('{"contract":{"validation":{"prepare":["composer install"],"external_ci":{"composer ci":"composer.json"}}}}');
        try {
            [, $stdout] = $this->cli($root, ['enter', 'PLAN-1', '--format=json']);
            $reference = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['references']['external_ci'];
            self::assertSame(['composer install'], $reference['prepare']);
            self::assertStringEndsWith(" Before a command from a Git-ignored path such as vendor/bin, list the project's prepare command it needs.", $reference['instruction']);

            [, $text] = $this->cli($root, ['enter', 'PLAN-1']);
            self::assertStringContainsString("list the project's prepare command it needs.\n  - composer install\n", $text);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testEnterNamesNoExternalCiWithoutTheSetting(): void
    {
        $root = $this->project('{}');
        try {
            [, $stdout] = $this->cli($root, ['enter', 'PLAN-1', '--format=json']);
            self::assertArrayNotHasKey('external_ci', json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['references']);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** A committed one-class PHP project with this init.json. */
    private function project(string $config): string
    {
        $root = sys_get_temp_dir() . '/loop-planning-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        mkdir($root . '/src');
        file_put_contents($root . '/.agent-loop/init.json', $config);
        file_put_contents($root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $git = 'git -C ' . escapeshellarg($root);
        exec($git . ' init -q && ' . $git . ' add . && ' . $git . ' -c user.name=Tests -c user.email=tests@example.test commit -qm initial', $output, $status);
        self::assertSame(0, $status);

        return $root;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function cli(string $root, array $arguments, string $input = ''): array
    {
        $environment = array_diff_key(getenv(), array_flip(['AGENT_LOOP_HOST_SESSION_ID', 'CLAUDE_CODE_SESSION_ID']));
        $environment['AGENT_LOOP_INTERACTION_DIR'] = $root . '/.preferences';
        $errors = tempnam(sys_get_temp_dir(), 'loop-planning-');
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['file', $errors, 'w']], $pipes, $root, $environment);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $stderr = (string) file_get_contents($errors);
        unlink($errors);

        return [$exit, $stdout, $stderr];
    }
}
