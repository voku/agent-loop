<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Init\InitWizardInteractive;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;

/**
 * The step protocol and the terminal flow walk the same question contract one question
 * at a time. Loop decides every next question; input only answers it.
 *
 * @internal
 */
final class InitWizardInteractiveTest extends TestCase
{
    private const array ENVIRONMENT = ['AGENT_LOOP_HOST_SESSION_ID', 'CLAUDE_CODE_SESSION_ID', 'AGENT_LOOP_INTERACTION_DIR'];

    /** Line answers for the polyglot fixture up to the interaction questions, in contract order. */
    private const string CORE_SCRIPT = "php,typescript\n\ns\ntest\ncd svc && go test ./...\nde\n\ns\n4\ncorrectness, security, blindspot\nsecurity\nalways\nhtml\n";

    /** The git action answers: commit permitted, push kept (Enter), pull_request ask, merge kept (Enter); the policy answers through contract.approval. */
    private const string GIT_SCRIPT = "permitted\n\nask\n\ns\ns\ndirect\ninvest\nrequired\nisolated\n{\"checks\":[\"npm test\"]}\n3\n[\"docs/rules.md\"]\n[\"tests/*Test.php\"]\n{\"service\":\"app\"}\n{\"package_skills\":false}\ndelegated\n";

    private const string SCRIPT = self::CORE_SCRIPT . self::GIT_SCRIPT;

    /** The same answers as an answers document. */
    private const array EQUIVALENT = [
        'map.languages' => ['php', 'typescript'],
        'map.paths' => ['action' => 'recommended'],
        'checks.composer_scripts' => ['action' => 'skip'],
        'checks.package_scripts' => ['test'],
        'checks.project_checks' => ['cd svc && go test ./...'],
        'prompting.language' => 'de',
        'personal.language' => ['action' => 'keep'],
        'agent_skills.optional' => ['action' => 'skip'],
        'review.attention_every_changes_required' => 4,
        'review.reviewers' => ['correctness', 'security', 'blindspot'],
        'review.required_reviewers' => ['security'],
        'interaction.human_explanations' => 'always',
        'interaction.decision_presentation' => 'html',
        'git_actions.commit' => 'permitted',
        'git_actions.push' => ['action' => 'keep'],
        'git_actions.pull_request' => 'ask',
        'git_actions.merge' => ['action' => 'keep'],
        'planning.prose_review_profile' => ['action' => 'skip'],
        'planning.blindspot_policy' => ['action' => 'skip'],
        'prompting.blindspots.tone' => 'direct',
        'workflow.future_work.mode' => 'invest',
        'contract.interview' => 'required',
        'contract.workspace' => 'isolated',
        'contract.validation' => '{"checks":["npm test"]}',
        'workflow.future_work.max_follow_up_slices' => 3,
        'contract.interview_context' => ['docs/rules.md'],
        'contract.focused_test_paths' => ['tests/*Test.php'],
        'runtime.container' => '{"service":"app"}',
        'project.advanced' => '{"package_skills":false}',
        'contract.approval' => 'delegated',
    ];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-wizard-steps-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/svc');
        file_put_contents($this->root . '/svc/go.mod', "module svc\n");
        mkdir($this->root . '/lib', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/lib/index.js', "export const x = 1;\n");
        file_put_contents($this->root . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "scripts": {"test": "vendor/bin/phpunit"}}');
        file_put_contents($this->root . '/package.json', '{"scripts": {"test": "node --test", "lint": "eslint ."}}');
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '-preferences');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        foreach ([$this->root, $this->root . '-preferences'] as $path) {
            if (!is_dir($path)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($path);
        }
    }

    public function testEnterKeepsACurrentValueSkipsAnUnsetOptionalChangeAndOtherwiseTakesTheRecommendation(): void
    {
        $enter = new ReflectionMethod(InitWizardInteractive::class, 'enterAction');
        $question = static fn (array $effects): array => ['actions' => array_map(static fn (string $action, string $effect): array => ['action' => $action, 'effect' => $effect], array_keys($effects), $effects)];

        self::assertSame('keep', $enter->invoke(null, $question(['keep' => 'No change.', 'recommended' => 'Changes x.', 'skip' => 'No change.'])), 'A current value is kept.');
        self::assertSame('skip', $enter->invoke(null, $question(['recommended' => 'Changes x.', 'skip' => 'No change.'])), 'Nothing to keep and the recommendation would change something: an optional question is skipped.');
        self::assertSame('recommended', $enter->invoke(null, $question(['recommended' => 'No change.', 'skip' => 'No change.'])), 'A recommendation that changes nothing is taken.');
        self::assertSame('recommended', $enter->invoke(null, $question(['recommended' => 'Changes x.'])), 'A required question takes the recommendation.');
    }

    public function testAReviewerFocusIsShownUpToItsFirstSentence(): void
    {
        self::assertSame('Review e.g. retries in v1.2 code.', InitWizardInteractive::firstSentence('Review e.g. retries in v1.2 code. Record the rest as observations.'));
        self::assertSame('No period', InitWizardInteractive::firstSentence('No period'));
        self::assertSame('', InitWizardInteractive::firstSentence(''));
    }

    public function testInteractiveRunAsksInContractOrderAndMatchesTheEquivalentAnswersRun(): void
    {
        [$exit, $stdout, $stderr] = $this->wizard(['--interactive'], self::SCRIPT);

        self::assertSame(0, $exit, $stderr);
        preg_match_all('/^\[\d+\/\d+\] (\S+)$/m', $stderr, $asked);
        self::assertSame(InitWizardCommand::QUESTION_IDS, $asked[1], 'One question at a time, in the fixed contract order.');
        self::assertStringContainsString('current:     (none) (not_configured)', $stderr);
        self::assertStringContainsString('recommended: php, typescript', $stderr);
        self::assertStringContainsString('effect:      Changes prompting.language in .agent-loop/init.json through setup apply', $stderr);

        $interactive = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        $answers = (new InitWizardCommand($this->root))->inspect(self::EQUIVALENT);
        foreach (['answers', 'changes', 'validation_candidates', 'next_actions', 'evidence_sha256', 'questions', 'skipped'] as $key) {
            self::assertSame(InitWizardCommand::encode([$key => $answers[$key]]), InitWizardCommand::encode([$key => $interactive[$key]]), $key);
        }
        foreach ($interactive['changes'] as $change) {
            self::assertTrue($change['requires_confirmation'] ?? false, $change['id']);
        }
        self::assertStringContainsString('AGENT_MAP_TYPESCRIPT_PATH', $stderr);
        self::assertNull($interactive['step']);
        self::assertSame(['map.languages', 'map.paths', 'prompting.language', 'review.attention_every_changes_required', 'review.reviewers', 'review.required_reviewers', 'interaction.human_explanations', 'interaction.decision_presentation', 'git_actions.commit', 'git_actions.pull_request', 'prompting.blindspots.tone', 'workflow.future_work.mode', 'contract.interview', 'contract.workspace', 'contract.validation', 'workflow.future_work.max_follow_up_slices', 'contract.interview_context', 'contract.focused_test_paths', 'runtime.container', 'project.advanced', 'contract.approval'], array_column($interactive['changes'], 'id'));
        self::assertStringContainsString('recommended: 3 (agent-loop default)', $stderr);
        self::assertStringContainsString('preset standard review stages: correctness-review, blindspot-review', $stderr);
        self::assertStringContainsString("    simplicity: Review YAGNI, needless indirection, dead or duplicated logic.\n", $stderr, 'Each reviewer option shows its catalog focus.');
        self::assertStringContainsString('    simulated-user (advisory, never required): ', $stderr);
        self::assertStringContainsString('or type a value (comma-separated, in order, or preset).', $stderr);

        [$replayExit, $replayStdout] = $this->wizard(['--interactive'], self::SCRIPT);
        self::assertSame([0, $stdout], [$replayExit, $replayStdout], 'The same input gives byte-identical output.');

        $document = $this->root . '-answers.json';
        file_put_contents($document, json_encode($interactive['answers_document'], JSON_THROW_ON_ERROR));
        $reused = (new InitWizardCommand($this->root))->inspect(json_decode((string) file_get_contents($document), true, 512, JSON_THROW_ON_ERROR)['answers']);
        unlink($document);
        self::assertSame($interactive['changes'], $reused['changes'], 'The answers document reproduces the run.');
        self::assertFileDoesNotExist($this->root . '/.agent-loop/init.json', 'The wizard itself writes nothing.');
    }

    public function testAGermanSessionAsksEveryQuestionInGermanWhileItsAnswersStayEnglish(): void
    {
        [$exit, $englishOut, $english] = $this->wizard(['--interactive'], self::SCRIPT);
        self::assertSame(0, $exit, $english);
        putenv('AGENT_LOOP_HOST_SESSION_ID=wizard-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['wizard-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['wizard-de', '--language=de']);
        ob_end_clean();

        [$exit, $germanOut, $german] = $this->wizard(['--interactive'], self::SCRIPT);

        self::assertSame(0, $exit, $german);
        $questions = static function (string $stderr): array {
            $parts = preg_split('/^\[\d+\/\d+\] (\S+)$/m', $stderr, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $questions = [];
            for ($i = 1; $i < count($parts); $i += 2) {
                $lines = explode("\n", trim($parts[$i + 1], "\n"));
                $questions[$parts[$i]] = ['prompt' => $lines[0], 'effect' => preg_grep('/^  (?:effect|Wirkung):/', $lines), 'hint' => $lines[count($lines) - 2]];
            }

            return $questions;
        };
        $englishQuestions = $questions($english);
        $germanQuestions = $questions($german);
        self::assertSame(InitWizardCommand::QUESTION_IDS, array_keys($germanQuestions), 'The same questions in the same order.');
        foreach ($germanQuestions as $id => $question) {
            foreach ($question as $part => $text) {
                self::assertNotSame($englishQuestions[$id][$part], $text, $id . ' ' . $part . ' reads German.');
            }
        }
        self::assertStringContainsString("  Welche in package.json deklarierten Skripte sollen als Kandidaten für die Contract-Validierung angeboten werden?\n", $german, 'A prompt that embeds a value keeps the value.');
        self::assertStringContainsString("  aktuell:     (keine) (not_configured)\n", $german, 'Values and sources stay as they are.');
        self::assertStringContainsString("  diese Session überschreibt es derzeit mit: de\n", $german);
        self::assertStringContainsString("  Review-Stufen des Presets standard: correctness-review, blindspot-review\n", $german);
        self::assertStringContainsString('    simulated-user (beratend, nie verpflichtend): ', $german);
        self::assertStringContainsString('Enter = Empfehlung, r = Empfehlung oder einen Wert eingeben (1 bis 10). Pflichtangabe.', $german);
        self::assertSame(
            json_decode($englishOut, true, 512, JSON_THROW_ON_ERROR)['answers_document'],
            json_decode($germanOut, true, 512, JSON_THROW_ON_ERROR)['answers_document'],
            'The English answer tokens work and the answers document stays the same.',
        );
    }

    /** #1974: both sentences share their text after the file names, so the longer one must not match the shorter template. */
    public function testAGermanSessionReadsTheNumberOfFurtherCiFilesInGerman(): void
    {
        mkdir($this->root . '/.github/workflows', 0o775, true);
        foreach (['ci', 'docs', 'lint', 'zzz'] as $name) {
            file_put_contents($this->root . '/.github/workflows/' . $name . '.yml', "on: push\n");
        }
        $git = 'git -C ' . escapeshellarg($this->root);
        exec($git . ' init -q && ' . $git . ' add .github && ' . $git . ' -c user.name=t -c user.email=t@example.invalid commit -qm ci 2>&1', $output, $committed);
        self::assertSame(0, $committed, implode("\n", $output));
        putenv('AGENT_LOOP_HOST_SESSION_ID=wizard-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['wizard-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['wizard-de', '--language=de']);
        ob_end_clean();

        [, , $german] = $this->wizard(['--interactive'], self::SCRIPT);

        self::assertStringContainsString('  Externe CI: Dieses Projekt enthält .github/workflows/ci.yml, .github/workflows/docs.yml, .github/workflows/lint.yml und 1 weitere. Empfehlung: ', $german);
    }

    public function testInvalidInputIsAskedAgainAndEndOfInputFailsWithoutBlocking(): void
    {
        [$exit, , $stderr] = $this->wizard(['--interactive'], "cobol\nk\nphp\n" . substr(self::SCRIPT, strlen("php,typescript\n")));
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('map.languages accepts only: php, typescript, blood, go, python, rust, java, kotlin.', $stderr);
        self::assertStringContainsString('map.languages has no current value to keep (not_configured).', $stderr);

        [$required, , $requiredErr] = $this->wizard(['--interactive'], "php\ns\nsrc\n");
        self::assertSame(1, $required);
        self::assertStringContainsString('map.paths is required and cannot be skipped.', $requiredErr);

        [$ended, $endedOut, $endedErr] = $this->wizard(['--interactive'], "php\n");
        self::assertSame(1, $ended);
        self::assertSame('', $endedOut);
        self::assertStringContainsString('input ended before the wizard finished; nothing was changed.', $endedErr);
    }

    public function testAGermanSessionExplainsARefusedAnswerInGermanWhileValuesAndTheAnswersRunStayEnglish(): void
    {
        putenv('AGENT_LOOP_HOST_SESSION_ID=wizard-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['wizard-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['wizard-de', '--language=de']);
        ob_end_clean();

        [$exit, , $stderr] = $this->wizard(['--interactive'], "cobol\nk\nphp\n" . substr(self::SCRIPT, strlen("php,typescript\n")));
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString("  map.languages akzeptiert nur: php, typescript, blood, go, python, rust, java, kotlin.\n> ", $stderr);
        self::assertStringContainsString("  map.languages hat keinen aktuellen Wert, der behalten werden kann (not_configured).\n> ", $stderr);

        [$required, , $requiredErr] = $this->wizard(['--interactive'], "php\ns\nsrc\n");
        self::assertSame(1, $required);
        self::assertStringContainsString("  map.paths ist erforderlich und kann nicht übersprungen werden.\n> ", $requiredErr);

        // Only the interactive re-ask line is translated: an answers run fails with the English message.
        [$failed, $failedOut, $failedErr] = $this->wizard(['--answers=' . $this->answersFile(['map.languages' => ['cobol']]), '--format=json'], '');
        self::assertSame(1, $failed);
        self::assertStringContainsString('map.languages accepts only: php, typescript, blood, go, python, rust, java, kotlin.', $failedOut . $failedErr);
    }

    public function testAnOptionThatHoldsACommaIsTypedAsItIsShown(): void
    {
        $split = new ReflectionMethod(InitWizardInteractive::class, 'split');

        self::assertSame(
            ['go test ./...', 'ruff check --select E,F .', 'x', 'y'],
            $split->invoke(null, 'go test ./..., ruff check --select E,F ., x,,y', ['ruff check --select E,F .', 'go test ./...']),
        );
    }

    public function testReviewAnswersAreTypedAsANumberPresetOrNone(): void
    {
        $earlier = substr(self::CORE_SCRIPT, 0, -strlen("4\ncorrectness, security, blindspot\nsecurity\nalways\nhtml\n"));
        [$exit, $stdout, $stderr] = $this->wizard(['--interactive'], $earlier . "three\n12\n5\npreset\nnone\n\n\n" . self::GIT_SCRIPT);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('review.attention_every_changes_required is invalid: REVIEW_POLICY_INVALID: review.attention_every_changes_required must be an integer from 1 to 10', $stderr);
        self::assertSame(2, substr_count($stderr, 'must be an integer from 1 to 10'), 'A word and an out-of-range number are both asked again.');
        self::assertStringContainsString('or type a value (comma-separated, or none).', $stderr);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([5, 'preset', []], [$result['answers']['review.attention_every_changes_required'], $result['answers']['review.reviewers'], $result['answers']['review.required_reviewers']]);
        self::assertSame(['review' => ['attention_every_changes_required' => 5]], array_column($result['changes'], 'apply', 'id')['review.attention_every_changes_required']['fragment']);
        self::assertSame(['review.attention_every_changes_required'], array_values(array_filter(array_column($result['changes'], 'id'), static fn (string $id): bool => str_starts_with($id, 'review.'))), 'preset and none match the unconfigured project.');
    }

    public function testEnterDoesNotAnswerARequiredReviewerQuestionOfAnInvalidSection(): void
    {
        $config = json_encode(['review' => ['attention_every_changes_required' => 42, 'required_reviewers' => ['security']]], JSON_THROW_ON_ERROR);
        file_put_contents($this->root . '/.agent-loop/init.json', $config);
        $earlier = substr(self::CORE_SCRIPT, 0, -strlen("4\ncorrectness, security, blindspot\nsecurity\nalways\nhtml\n"));

        [$exit, $stdout, $stderr] = $this->wizard(['--interactive'], $earlier . "\n\n\n\nsecurity\n\n\n" . self::GIT_SCRIPT);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('Type a value (comma-separated, or none). Required.', $stderr);
        self::assertSame(2, substr_count($stderr, 'review.required_reviewers has no recommendation to take; give a value.'), 'Each empty line is asked again.');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['security'], $result['answers']['review.required_reviewers']);
        // #1531: the replacement of an invalid section states the budget it writes, the default included.
        self::assertSame(['review' => ['attention_every_changes_required' => 3, 'required_reviewers' => ['security']]], array_slice(array_values(array_filter($result['changes'], static fn (array $change): bool => str_starts_with($change['id'], 'review.'))), -1)[0]['apply']['fragment']);
        self::assertSame($config, file_get_contents($this->root . '/.agent-loop/init.json'));
    }

    public function testEachPromptAndTheResultAppearBeforeMoreInputIsTyped(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'wizard', '--interactive'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the wizard.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        try {
            self::assertTrue($this->waitFor($pipes[2], $stderr, '[1/30] map.languages'));
            foreach (explode("\n", substr(self::SCRIPT, 0, -1)) as $index => $line) {
                // stdin stays open: the wizard must not need the next line to show the next question.
                fwrite($pipes[0], $line . "\n");
                fflush($pipes[0]);
                if ($index < count(InitWizardCommand::QUESTION_IDS) - 1) {
                    self::assertTrue($this->waitFor($pipes[2], $stderr, sprintf('[%d/30] %s', $index + 2, InitWizardCommand::QUESTION_IDS[$index + 1])), 'Prompt ' . ($index + 2) . ' did not appear: ' . $stderr);
                }
            }
            self::assertTrue($this->waitFor($pipes[1], $stdout, '"answers_document"'), 'The result must not wait for the end of input.');
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    public function testNextReturnsTheFirstOpenQuestionThenTheFullResult(): void
    {
        $wizard = new InitWizardCommand($this->root);

        $first = $wizard->next([]);
        self::assertSame('map.languages', $first['step']['id']);
        self::assertSame(['position' => 1, 'total' => 30, 'answered' => []], $first['progress']);
        self::assertSame(['recommended', 'change'], array_column($first['step']['actions'], 'action'), 'Nothing to keep yet, and a required question cannot be skipped.');

        $partial = ['map.languages' => ['php'], 'map.paths' => ['src']];
        $third = $wizard->next($partial);
        self::assertSame('checks.composer_scripts', $third['step']['id']);
        self::assertSame(['recommended', 'change', 'skip'], array_column($third['step']['actions'], 'action'));
        self::assertSame(InitWizardCommand::encode($third), InitWizardCommand::encode($wizard->next($partial)), 'A replay gives byte-identical output.');

        $done = $wizard->next(self::EQUIVALENT);
        self::assertNull($done['step']);
        $full = $wizard->inspect(self::EQUIVALENT);
        foreach ($full as $key => $value) {
            self::assertSame(InitWizardCommand::encode([$key => $value]), InitWizardCommand::encode([$key => $done[$key]]), $key);
        }

        [$exit, $stdout, $stderr] = $this->wizard(['--next', '--answers=' . $this->answersFile(['map.languages' => ['cobol']])], '');
        self::assertSame([1, ''], [$exit, $stdout]);
        self::assertStringContainsString('map.languages accepts only', $stderr);
    }

    public function testTheRecommendedEffectSaysNoChangeWhenTheRecommendationProposesNothing(): void
    {
        // A PHP-only project: the recommended php equals what an unconfigured map build already indexes.
        unlink($this->root . '/package.json');
        unlink($this->root . '/lib/index.js');
        $wizard = new InitWizardCommand($this->root);

        $languages = array_column($wizard->next([])['step']['actions'], null, 'action')['recommended'];
        self::assertSame(['php'], $languages['value']);
        self::assertSame('No change.', $languages['effect'], 'Unconfigured map.languages already resolves to php, so php proposes nothing.');

        $paths = array_column($wizard->next(['map.languages' => ['php']])['step']['actions'], null, 'action')['recommended'];
        self::assertNotSame('No change.', $paths['effect'], 'Recommended paths propose a map build command.');
    }

    public function testARecommendationTheValidatorRefusesStillShowsTheStep(): void
    {
        // PHPStan evidence can propose `.`, which map.paths refuses as a project-relative directory.
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    paths:\n        - .\n");
        $wizard = new InitWizardCommand($this->root);

        $step = $wizard->next(['map.languages' => ['php']])['step'];

        self::assertSame('map.paths', $step['id']);
        self::assertContains('.', $step['default']);
        self::assertNotSame('No change.', array_column($step['actions'], null, 'action')['recommended']['effect']);
        self::assertSame('checks.composer_scripts', $wizard->next(['map.languages' => ['php'], 'map.paths' => ['src']])['step']['id'], 'A valid answer moves past the question.');
    }

    public function testAnswerActionsResolveAsSpecified(): void
    {
        $wizard = new InitWizardCommand($this->root);
        $result = $wizard->inspect([
            'map.languages' => ['action' => 'recommended'],
            'map.paths' => ['action' => 'change', 'value' => ['src']],
            'prompting.language' => ['action' => 'keep'],
            'personal.language' => ['action' => 'skip'],
        ]);

        self::assertSame([
            'map.languages' => ['php', 'typescript'],
            'map.paths' => ['src'],
            'prompting.language' => 'en',
            'personal.language' => ['action' => 'skip'],
        ], $result['answers']);
        self::assertSame(['map.languages', 'map.paths'], array_column($result['changes'], 'id'), 'keep and skip propose nothing.');

        foreach ([
            ['map.languages' => ['action' => 'keep']],
            ['prompting.language' => ['action' => 'skip']],
            ['map.paths' => ['action' => 'change']],
            ['map.paths' => ['action' => 'later']],
            ['map.paths' => ['action' => 'keep', 'value' => ['src']]],
        ] as $answers) {
            [$exit, , $stderr] = $this->wizard(['--answers=' . $this->answersFile($answers)], '');
            self::assertSame(1, $exit, json_encode($answers, JSON_THROW_ON_ERROR));
            self::assertStringStartsWith('[FAIL] setup wizard: ', $stderr);
        }

        [$versionOne] = $this->wizard(['--answers=' . $this->answersFile(['prompting.language' => 'en'], 1)], '');
        self::assertSame(0, $versionOne, 'A version 1 answers document is still read.');
        [$combined] = $this->wizard(['--interactive', '--next'], '');
        self::assertSame(1, $combined);
    }

    public function testInteractionQuestionsShareValidationAcrossNextAndInteractiveModes(): void
    {
        $earlier = substr(self::CORE_SCRIPT, 0, -strlen("always\nhtml\n"));
        [$exit, $stdout, $stderr] = $this->wizard(['--interactive'], $earlier . "sometimes\nnever\npdf\nhtml\n" . self::GIT_SCRIPT);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('interaction.human_explanations accepts only: ask, always, never.', $stderr);
        self::assertStringContainsString('interaction.decision_presentation accepts only: cli, html.', $stderr);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('never', $result['answers']['interaction.human_explanations']);
        self::assertSame('html', $result['answers']['interaction.decision_presentation']);

        [$nextExit, $nextStdout, $nextStderr] = $this->wizard([
            '--next',
            '--answers=' . $this->answersFile(['interaction.human_explanations' => 'sometimes']),
        ], '');
        self::assertSame([1, ''], [$nextExit, $nextStdout]);
        self::assertStringContainsString('interaction.human_explanations accepts only: ask, always, never.', $nextStderr);
    }

    /** @param resource $stream */
    private function waitFor($stream, string &$buffer, string $needle): bool
    {
        $deadline = microtime(true) + 20.0;
        while (!str_contains($buffer, $needle) && microtime(true) < $deadline) {
            $read = [$stream];
            $write = null;
            $except = null;
            if (stream_select($read, $write, $except, 0, 200000) > 0) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && feof($stream))) {
                    break;
                }
                $buffer .= $chunk;
            }
        }

        return str_contains($buffer, $needle);
    }

    /** @param array<string, mixed> $answers */
    private function answersFile(array $answers, int $version = InitWizardCommand::VERSION): string
    {
        $path = $this->root . '/.answers-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode(['version' => $version, 'answers' => $answers], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Runs the real CLI in the fixture with scripted standard input.
     *
     * @param list<string> $arguments
     * @return array{0: int, 1: string, 2: string}
     */
    private function wizard(array $arguments, string $input): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'wizard', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the wizard.');
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
