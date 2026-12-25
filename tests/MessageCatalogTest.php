<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use voku\AgentLoop\Init\InitRecommendCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\Explanation\ExplanationWording;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowPresentationLanguage;

/**
 * Decision text is written in English and translated through per-language catalogs,
 * so a language is added as a file instead of as another if-else in the code.
 *
 * @internal
 */
final class MessageCatalogTest extends TestCase
{
    /** The decision-path files whose English text the German catalog translates. */
    private const array TRANSLATED_SOURCES = [
        'src/Workflow/WorkflowDecisionCardFactory.php',
        'src/Workflow/WorkflowDecisionBrief.php',
        'src/Workflow/WorkflowHumanDecisionTextRenderer.php',
        'src/Workflow/Explanation/DecisionCardSnapshot.php',
        'src/Workflow/HostFrontDoorApplication.php',
        'src/Workflow/HumanReviewHtmlRenderer.php',
        'src/Workflow/WorkflowHumanReviewCommand.php',
        'src/Workflow/ReviewResultSummary.php',
        'src/Workflow/RunHistoryDiagram.php',
        'src/Workflow/WorkflowReportHtmlRenderer.php',
        'src/Workflow/WorkflowHistoryCommand.php',
        'src/Presentation/HtmlPage.php',
        'src/Init/InitWizardInteractive.php',
        'src/Workflow/HostFrontDoorCommand.php',
        'src/Workflow/WorkflowStatusCommand.php',
        'src/Workflow/WorkflowReportCommand.php',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/agent-loop-catalog-' . bin2hex(random_bytes(5));
        mkdir($this->directory);
        file_put_contents($this->directory . '/de.php', "<?php\nreturn ['Goal' => 'Ziel', \"card\\x04Goal\" => 'Vorhaben'];\n");
        file_put_contents($this->directory . '/de-ch.php', "<?php\nreturn ['Goal' => 'Ziel (CH)'];\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTheExactTagWinsThenItsPrimarySubtagThenEnglish(): void
    {
        self::assertSame('de-ch', MessageCatalog::forLanguage('de-CH', $this->directory)->language);
        self::assertSame('Ziel (CH)', MessageCatalog::forLanguage('de-CH', $this->directory)->text('Goal'));
        self::assertSame('de', MessageCatalog::forLanguage('de-AT', $this->directory)->language);
        self::assertSame('Ziel', MessageCatalog::forLanguage('de-AT', $this->directory)->text('Goal'));
        self::assertSame('en', MessageCatalog::forLanguage('fr', $this->directory)->language);
        self::assertSame('Goal', MessageCatalog::forLanguage('fr', $this->directory)->text('Goal'));
        self::assertSame('en', MessageCatalog::forLanguage('en-GB', $this->directory)->language);
        // Only a language tag names a file.
        self::assertSame('en', MessageCatalog::forLanguage('../de', $this->directory)->language);
    }

    public function testAMissingMessageRendersItsEnglishSourceAndAContextKeepsItsOwnTranslation(): void
    {
        $german = MessageCatalog::forLanguage('de', $this->directory);

        self::assertSame('Blocked: ', $german->text('Blocked: '));
        self::assertSame('Vorhaben', $german->text('Goal', 'card'));
        self::assertSame('Goal', $german->text('Goal', 'other'), 'a context without its own entry is not translated as the plain text');
    }

    public function testAgentLoopShipsGermanForEveryDecisionText(): void
    {
        $catalog = require PackageResources::i18nRoot() . '/de.php';
        self::assertIsArray($catalog);
        self::assertSame('de', MessageCatalog::forLanguage('de-DE')->language);

        $english = array_values((new ReflectionClassConstant(ExplanationWording::class, 'TEXT'))->getValue());
        foreach (self::TRANSLATED_SOURCES as $source) {
            $code = (string) file_get_contents(dirname(__DIR__) . '/' . $source);
            preg_match_all("/(?:\\\$this->t|\\\$catalog->text)\\('((?:[^'\\\\]|\\\\.)*)'(?:, '((?:[^'\\\\]|\\\\.)*)')?\\)/", $code, $calls, PREG_SET_ORDER);
            self::assertNotSame([], $calls, $source);
            foreach ($calls as $call) {
                $text = stripcslashes($call[1]);
                $english[] = isset($call[2]) ? stripcslashes($call[2]) . "\x04" . $text : $text;
            }
        }
        $english[] = "Workspace: the Run's own worktree: ";
        // The card's validation policy source is an English label that the text renderer translates on display.
        $factory = (string) file_get_contents(dirname(__DIR__) . '/src/Workflow/WorkflowDecisionCardFactory.php');
        if (preg_match('/\$source = match \(true\) \{(.*?)\};/s', $factory, $policy) !== 1) {
            self::fail('The validation policy source match moved; update this test.');
        }
        self::assertSame(4, preg_match_all("/=> '([^']+)',/", $policy[1], $sources));
        array_push($english, WorkflowDecisionCardFactory::MATCHES_PROJECT, ...$sources[1]);
        // Contract-delta labels reach the catalog as a variable: the keys of the approval presentation's list comparison.
        $presentation = (string) file_get_contents(dirname(__DIR__) . '/src/Workflow/WorkflowContractApprovalPresentation.php');
        if (preg_match('/\$comparisons = \[(.*?)\n        \];/s', $presentation, $comparisons) !== 1) {
            self::fail('The Contract-delta list comparison moved; update this test.');
        }
        self::assertSame(11, preg_match_all("/^            '([^']+)' => \\[/m", $comparisons[1], $labels));
        array_push($english, ...$labels[1]);
        self::assertStringContainsString("\$changes['Operating prompt order']", $presentation);
        $english[] = 'Operating prompt order';
        // The workbench translates the diff collector's reasons on display.
        $collector = (string) file_get_contents(dirname(__DIR__) . '/src/Workflow/HumanReviewDiffCollector.php');
        self::assertSame(6, preg_match_all("/HumanReviewDiff::unavailable\(\s*[^,]+,\s*'([^']+)',?\s*\)/", $collector, $reasons));
        array_push($english, ...$reasons[1]);
        // The interactive setup wizard translates each question's prompt and effect on display: the prompts are the
        // wizard's question literals, the templates of the prompts that embed values, and the TypeScript variant.
        $prompts = [];
        foreach (['src/Init/InitWizardCommand.php', 'src/Init/InitInteractionSettings.php'] as $source) {
            preg_match_all("/'([A-Z](?:[^'\\\\]|\\\\.)*\\?(?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents(dirname(__DIR__) . '/' . $source), $questions);
            array_push($prompts, ...array_map('stripcslashes', $questions[1]));
        }
        self::assertCount(27, array_unique($prompts), 'The wizard question literals moved; update this test.');
        array_push($english, ...$prompts, ...array_values(InitWizardCommand::PROMPT_TEMPLATES));
        $english[] = 'Which languages should agent-map index? ' . InitRecommendCommand::TYPESCRIPT_TRUST;
        array_push($english, ...array_values((new ReflectionClassConstant(InitWizardCommand::class, 'CONSEQUENCES'))->getValue()));
        // The interactive wizard translates why it refused an answer: the template of each WizardAnswerRejected, and
        // the language-tag message it looks up whole.
        preg_match_all("/new WizardAnswerRejected\\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents(dirname(__DIR__) . '/src/Init/InitWizardCommand.php'), $rejections);
        self::assertCount(27, $rejections[1], 'The wizard rejections moved; update this test.');
        array_push($english, ...array_map('stripcslashes', $rejections[1]));
        try {
            WorkflowPresentationLanguage::normalize('not a tag');
            self::fail('An invalid language tag is refused.');
        } catch (InvalidArgumentException $exception) {
            $english[] = $exception->getMessage();
        }
        // Decision confirmations are English templates with values: JSON keeps the English sentence, text translates it.
        foreach (['src/Workflow/WorkflowApproveCommand.php' => 7, 'src/Workflow/WorkflowRejectCommand.php' => 2] as $source => $count) {
            preg_match_all('/(?:\$message = \[|\$notes\[\] = \[|\$catalog->text\()\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(dirname(__DIR__) . '/' . $source), $confirmations);
            self::assertCount($count, $confirmations[1], $source . ': the confirmations moved; update this test.');
            array_push($english, ...array_map('stripcslashes', $confirmations[1]));
        }

        foreach (array_unique($english) as $text) {
            self::assertArrayHasKey($text, $catalog, 'German is missing for: ' . $text);
        }
    }
}
