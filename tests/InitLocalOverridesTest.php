<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitStatusCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Init\InitWizardInteractive;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\WorkflowPresentationLanguage;

/**
 * `.agent-loop/init.local.json` (#1845, #1868 decision 10): a developer's git-ignored overrides of presentation
 * settings. Only the allowlisted keys apply; anything else is ignored with a warning.
 */
final class InitLocalOverridesTest extends TestCase
{
    private string $root = '';

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-local-config-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting":{"language":"en","blindspots":{"tone":"measured"}},"contract":{"approval":"human"}}');
        foreach ([HostSessionBinding::DIRECTORY_VARIABLE, 'AGENT_LOOP_HOST_SESSION_ID', 'CLAUDE_CODE_SESSION_ID'] as $variable) {
            $this->environment[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $variable => $value) {
            putenv($value === false ? $variable : $variable . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testWithoutALocalFileTheProjectValuesApply(): void
    {
        $loader = new InitConfigLoader($this->root);

        self::assertSame(['language' => 'en', 'blindspots' => ['tone' => 'measured']], $loader->effectivePrompting());
        self::assertFalse($loader->localOverrides($loader->effectivePrompting())['present']);
    }

    public function testTheLocalFileOverridesOnlyLanguageAndTone(): void
    {
        $this->writeLocal('{"prompting":{"language":"de","blindspots":{"tone":"direct"}},"contract":{"approval":"delegated"},"git_actions":{"push":"permitted"},"external_issues":{"persistence":"tracked"}}');
        $loader = new InitConfigLoader($this->root);
        $project = $loader->load($this->root . '/.agent-loop/init.json');
        $local = $loader->localOverrides($project['prompting']);

        self::assertSame(['language' => 'de', 'blindspots' => ['tone' => 'direct']], $loader->effectivePrompting());
        self::assertSame(['prompting.language' => 'de', 'prompting.blindspots.tone' => 'direct'], $local['overridden']);
        self::assertCount(3, $local['warnings']);
        self::assertStringContainsString('contract.approval cannot be overridden locally', $local['warnings'][0]);
        self::assertStringContainsString('git_actions.push cannot be overridden locally', $local['warnings'][1]);
        self::assertStringContainsString('external_issues.persistence cannot be overridden locally', $local['warnings'][2]);
        self::assertSame('none', $project['external_issues']['persistence']);
        self::assertSame([], $project['git_actions'], 'The project file stays the only source of everything else.');
    }

    public function testAnInvalidLocalValueKeepsTheProjectValueAndSaysSo(): void
    {
        $this->writeLocal('{"prompting":{"language":"not a tag"}}');
        $loader = new InitConfigLoader($this->root);
        $local = $loader->localOverrides($loader->load($this->root . '/.agent-loop/init.json')['prompting']);

        self::assertSame('en', $local['prompting']['language']);
        self::assertSame([], $local['overridden']);
        self::assertSame(['[WARN] local config: prompting.language must be a BCP 47 language tag; the project value applies'], $local['warnings']);

        $this->writeLocal('[]');
        self::assertStringContainsString('must be a JSON object', $loader->localOverrides($local['prompting'])['warnings'][0]);
    }

    public function testTheLocalLanguageIsMoreSpecificThanTheUserDefaultButNotTheSession(): void
    {
        $preferences = $this->root . '/preferences';
        mkdir($preferences);
        $store = new InteractionPreferenceStore($preferences);
        $store->setDefault('test-session', 'collaborative');
        $store->setDefaultLanguage('fr');
        putenv(HostSessionBinding::DIRECTORY_VARIABLE . '=' . $preferences);

        $resolved = WorkflowPresentationLanguage::resolve($this->root);
        self::assertSame(['fr', WorkflowPresentationLanguage::SOURCE_USER_DEFAULT], [$resolved->language, $resolved->source]);

        $this->writeLocal('{"prompting":{"language":"de"}}');
        $resolved = WorkflowPresentationLanguage::resolve($this->root);
        self::assertSame(['de', WorkflowPresentationLanguage::SOURCE_LOCAL], [$resolved->language, $resolved->source]);
    }

    public function testInitStatusShowsWhereEachOverrideComesFrom(): void
    {
        $this->writeLocal('{"prompting":{"language":"de"},"review":{"reviewers":["security"]}}');
        ob_start();
        try {
            (new InitStatusCommand($this->root))->run([]);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertStringContainsString('prompting.language = de from .agent-loop/init.local.json (project: en)', $output);
        self::assertStringContainsString('review.reviewers cannot be overridden locally', $output);
    }

    public function testInitStatusWarnsWhenGitWouldCommitTheLocalFile(): void
    {
        $this->writeLocal('{"prompting":{"language":"de"}}');
        exec('git -C ' . escapeshellarg($this->root) . ' init -q 2>&1', $ignored, $code);
        self::assertSame(0, $code);
        $status = function (): string {
            ob_start();
            try {
                (new InitStatusCommand($this->root))->run([]);
            } finally {
                $output = (string) ob_get_clean();
            }

            return $output;
        };

        self::assertStringContainsString('init.local.json is not ignored by Git', $status());
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        self::assertStringNotContainsString('is not ignored by Git', $status());
    }

    public function testTheWizardShowsTheLocalValueBesideTheProjectQuestionAndProposesNothingForIt(): void
    {
        $this->writeLocal('{"prompting":{"language":"de","blindspots":{"tone":"direct"}}}');
        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');

        self::assertSame(['en', 'de'], [$questions['prompting.language']['current'], $questions['prompting.language']['local_override']]);
        self::assertSame(['measured', 'direct'], [$questions['prompting.blindspots.tone']['current'], $questions['prompting.blindspots.tone']['local_override']]);
        self::assertArrayNotHasKey('local_override', $questions['personal.language'], 'Only the overridden project questions carry it.');

        $kept = (new InitWizardCommand($this->root))->inspect(['prompting.language' => ['action' => 'keep'], 'prompting.blindspots.tone' => ['action' => 'keep']]);
        self::assertArrayHasKey('changes', $kept);
        self::assertSame([], array_values(array_filter($kept['changes'], static fn (array $change): bool => str_starts_with((string) $change['id'], 'prompting.'))), 'Keeping the project value proposes no change, whatever the local file says.');
    }

    public function testTheInteractiveWizardSaysTheLocalValueAppliesOnlyToTheDeveloper(): void
    {
        $this->writeLocal('{"prompting":{"language":"de"}}');
        $wizard = new InitWizardCommand($this->root);
        $render = new ReflectionMethod(InitWizardInteractive::class, 'render');
        $printed = [];
        $interactive = new InitWizardInteractive($wizard, static fn (): ?string => null, static function (string $text) use (&$printed): void {
            $printed[] = $text;
        }, MessageCatalog::forLanguage('de'));
        $question = array_column($wizard->inspect()['questions'], null, 'id')['prompting.language'];
        $step = [...$question, 'actions' => [['action' => 'keep', 'effect' => 'No change.']], 'consequence' => 'No change.'];

        self::assertStringContainsString('deine .agent-loop/init.local.json überschreibt es nur für dich mit: de', $render->invoke($interactive, $step, ['position' => 1, 'total' => 1]));
        self::assertSame([], $printed, 'render() returns the question; only run() prints it.');
    }

    private function writeLocal(string $content): void
    {
        file_put_contents($this->root . '/.agent-loop/init.local.json', $content);
    }
}
