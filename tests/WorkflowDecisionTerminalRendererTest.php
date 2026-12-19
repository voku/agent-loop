<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowDecisionBrief;
use voku\AgentLoop\Workflow\WorkflowDecisionCard;
use voku\AgentLoop\Workflow\WorkflowDecisionTerminalRenderer;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;

/**
 * A pending decision written straight to a terminal is laid out for that terminal: the question first, labels in
 * their own column, each choice beside its command. Anything else that reads the text (a pipe, a file, a host)
 * gets the brief's own rows.
 *
 * @internal
 */
final class WorkflowDecisionTerminalRendererTest extends TestCase
{
    private const string APPROVE = 'agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor> --contract-sha256 sha256:75012796ce7be3538e5f6ce1c9fb88750d7f9c22be1a1f65ac3a98195b064c75';

    public function testTextThatDoesNotGoToATerminalKeepsTheBriefRowsAndTheCommandsBlock(): void
    {
        // PHPUnit buffers what a test prints, as a host does that captures the text: no terminal reads it.
        self::assertNull(WorkflowDecisionTerminalRenderer::detect());

        $plain = implode("\n", [
            'Decision: Approve Contract DEMO-1 revision 1?',
            'Goal: Add a bar() method to Foo.',
            '',
            'Choices: Approve · Pause',
            'Full card: agent-loop enter DEMO-1 --details',
            '',
            'Commands:',
            '  Approve: ' . self::APPROVE,
        ]) . "\n";
        self::assertSame($plain, WorkflowHumanDecisionTextRenderer::renderBrief(self::approval()));
        self::assertSame($plain, WorkflowHumanDecisionTextRenderer::renderBrief(self::approval(), true, false));
    }

    public function testFrom72ColumnsOnTheQuestionComesFirstAndEachLabelStandsBesideItsValue(): void
    {
        self::assertSame(<<<'TEXT'
            ? Approve Contract DEMO-1 revision 1?

              Goal            Add a bar() method to Foo.

              May change (2)  src/Foo.php
                              tests/FooTest.php
              Out of scope    No other class changes.

              Validation      php -l src/Foo.php
                              ⚠ Validation #1 proves no behavior.
              Proof           validation passed (2 commands) · review missing

              What approval authorizes: work only within the Contract scope.

            › Choices
              Approve         agent-loop workflow approve DEMO-1 --revision 1 \
                  --by <named-actor> --contract-sha256 \
                  sha256:75012796ce7be3538e5f6ce1c9fb88750d7f9c22be1a1f65ac3a98195b064c75
              Pause           Leave it open; nothing is recorded.

              Full card       agent-loop enter DEMO-1 --details

            TEXT, WorkflowHumanDecisionTextRenderer::renderBrief(self::approval(), true, new WorkflowDecisionTerminalRenderer(72, 40, false)));
    }

    public function testBelow72ColumnsEachLabelTakesARowOfItsOwn(): void
    {
        self::assertSame(<<<'TEXT'
            ? Approve Contract DEMO-1 revision 1?

            Goal
              Add a bar() method to Foo.

            May change (2)
              src/Foo.php
              tests/FooTest.php
            Out of scope
              No other class changes.

            Validation
              php -l src/Foo.php
              ⚠ Validation #1 proves no behavior.
            Proof
              validation passed (2 commands) · review missing

            What approval authorizes: work only within the Contract scope.

            › Choices
            Approve
              agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor> \
                --contract-sha256 \
                sha256:75012796ce7be3538e5f6ce1c9fb88750d7f9c22be1a1f65ac3a98195b064c75
            Pause
              Leave it open; nothing is recorded.

            Full card
              agent-loop enter DEMO-1 --details

            TEXT, WorkflowHumanDecisionTextRenderer::renderBrief(self::approval(), true, new WorkflowDecisionTerminalRenderer(71, 40, false)));
    }

    /** @return iterable<string, array{int, string}> */
    public static function widths(): iterable
    {
        foreach ([32, 46, 80, 100, 160] as $width) {
            foreach (['en', 'de'] as $language) {
                yield $width . ' columns, ' . $language => [$width, $language];
            }
        }
    }

    #[DataProvider('widths')]
    public function testEveryRowOfTextFitsTheTerminalWithGermanLabelsAndWideCharacters(int $width, string $language): void
    {
        $goal = 'Die Entscheidungskarte bleibt lesbar: 決定カードは端末の幅に合わせて折り返され、ラベルは値の横に並びます。 Ein Wort ohne Leerzeichen wie ' . str_repeat('Überlänge', 12) . ' wird geteilt.';
        $criteria = ['Foo::bar() gibt den String bar zurück.', '大文字と小文字が混在する入力は小文字を返します。'];
        $card = new WorkflowDecisionCard(
            'contract_approval',
            $language,
            $language,
            'Contract approval',
            'What approval authorizes: work only within the Contract scope.',
            ['task_id' => 'DEMO-1', 'focused_test_paths' => ['patterns' => ['tests/**/*Test.php']]],
            ['kind' => 'supersedes_unapproved', 'summary' => 'Revision 2 replaces revision 1, which was never approved.', 'changes' => ['Goal changed', 'Scope: + src/Foo.php']],
            ['src/Foo.php'],
            ['Keine weitere Klasse ändert sich; 他のクラスは変更しません。'],
            ['validation' => ['state' => 'not_run', 'detail' => null, 'planned' => ['php -l src/Foo.php']], 'review' => ['state' => 'not_run', 'detail' => null]],
            [
                ['id' => 'approve', 'label' => 'Approve', 'effect' => 'Work may begin.', 'command' => self::APPROVE],
                ['id' => 'pause', 'label' => 'Pause', 'effect' => 'Leave it open; nothing is recorded. 何も記録されません。', 'command' => null],
            ],
            [],
            ['state' => 'proposed', 'behavior_anchors' => [], 'acceptance_criteria' => $criteria],
            'Approve Contract DEMO-1 revision 2?',
            $goal,
        );
        $decision = ['type' => 'contract_approval', 'task_id' => 'DEMO-1', 'subject' => ['contract_revision' => 2], 'card' => ['may_change' => $card->mayChange, 'proposed_outcomes' => $card->proposedOutcomes], 'brief' => WorkflowDecisionBrief::forCard($card, [])];

        // Three rows of terminal: the card is taller, so the decision repeats below the choices at every width.
        $rows = (new WorkflowDecisionTerminalRenderer($width, 3, false))->rows($decision);
        self::assertNotNull($rows);
        foreach ($rows as $row) {
            // A command or a path is never broken (it must stay copyable): only that may be wider than the terminal,
            // and from 80 columns on not even the 71 columns of a Contract digest are.
            if ($width >= 80 || !in_array(trim($row), ['agent-loop enter DEMO-1 --details', substr(self::APPROVE, -71)], true)) {
                self::assertLessThanOrEqual($width, mb_strwidth($row, 'UTF-8'), $row);
            }
        }
        $text = implode("\n", $rows);
        self::assertStringStartsWith('? ', $text);
        self::assertSame(2, substr_count($text, "\n" . str_repeat('─', $width) . "\n? ") + 1, 'the question once on top and once below the choices');
        self::assertSame($language === 'de', str_contains($text, 'Abnahmekriterien (2)'));
        self::assertSame($language === 'en', str_contains($text, 'Acceptance criteria (2)'));
        // This card names no earlier revision (the factory always does): its differences keep a neutral label.
        self::assertStringContainsString($language === 'de' ? 'Änderungen (2)' : 'Changes (2)', $text);
        self::assertStringContainsString($language === 'de' ? 'Aufgabe: DEMO-1 · Revision 2 ·' : 'Task: DEMO-1 · revision 2 ·', (string) preg_replace('/\n */', ' ', $text));
        // Nothing of the text is lost to the layout: without its row breaks every character is still there.
        $unbroken = static fn (string $value): string => (string) preg_replace('/\s+/u', '', $value);
        foreach ([$goal, $card->outOfScope[0], ...$criteria, $card->choices[1]['effect']] as $value) {
            self::assertStringContainsString($unbroken($value), $unbroken($text));
        }
    }

    public function testALiteralValueStaysWholeOnOneRowSoItCanBeCopied(): void
    {
        $path = 'src/Workflow/A/Path/That/Is/Much/Longer/Than/The/Terminal/Is/Wide.php';
        $decision = self::approval();
        $decision['brief']['blocks'][1][0]['values'] = [$path, 'src/a b.php'];

        $rows = (new WorkflowDecisionTerminalRenderer(32, 99, false))->rows($decision);

        self::assertNotNull($rows);
        self::assertContains('  ' . $path, $rows);
        self::assertContains('  src/a b.php', $rows);
    }

    public function testColourMarksTheQuestionLabelsLiteralsAndWarningsAndNoColorKeepsTheLayout(): void
    {
        $plain = (new WorkflowDecisionTerminalRenderer(100, 40, false))->rows(self::approval());
        $coloured = (new WorkflowDecisionTerminalRenderer(100, 40, true))->rows(self::approval());
        self::assertNotNull($plain);
        self::assertNotNull($coloured);

        self::assertStringNotContainsString("\033", implode("\n", $plain));
        self::assertSame($plain, preg_replace('/\033\[\d+m/', '', $coloured), 'the same rows with and without colour');
        self::assertSame("\033[1m? Approve Contract DEMO-1 revision 1?\033[0m", $coloured[0]);
        self::assertContains("  \033[2mGoal\033[0m            Add a bar() method to Foo.", $coloured);
        self::assertContains("  \033[2mMay change (2)\033[0m  \033[36msrc/Foo.php\033[0m", $coloured);
        self::assertContains("                  \033[33m⚠ Validation #1 proves no behavior.\033[0m", $coloured);
        self::assertContains("\033[1m› Choices\033[0m", $coloured);
        self::assertContains("  \033[1mPause\033[0m           Leave it open; nothing is recorded.", $coloured);
    }

    public function testNoColorAndTheTerminalSizeComeFromTheEnvironmentThenFromStty(): void
    {
        $default = WorkflowDecisionTerminalRenderer::forEnvironment([], null);
        self::assertSame([92, 24, true], [$default->width, $default->height, $default->colour]);

        $measured = WorkflowDecisionTerminalRenderer::forEnvironment(['NO_COLOR' => ''], "50 132\n");
        self::assertSame([132, 50, true], [$measured->width, $measured->height, $measured->colour]);

        $stated = WorkflowDecisionTerminalRenderer::forEnvironment(['COLUMNS' => '46', 'LINES' => '30', 'NO_COLOR' => '1'], '50 132');
        self::assertSame([46, 30, false], [$stated->width, $stated->height, $stated->colour]);

        $unusable = WorkflowDecisionTerminalRenderer::forEnvironment(['COLUMNS' => 'wide', 'LINES' => '0', 'TERM' => 'dumb'], 'stty: not a tty');
        self::assertSame([92, 24, false], [$unusable->width, $unusable->height, $unusable->colour]);
    }

    public function testEachChoicePrintsOnceAndALongCommandPastesAsTheSameCommand(): void
    {
        $decision = self::approval();
        $quoted = 'agent-loop workflow request-changes DEMO-1 --revision 1 --by <actor> --reason "the goal names two different outcomes and must name one"';
        $decision['brief']['choices'][] = ['id' => 'request_changes', 'label' => 'Request changes', 'effect' => 'Describe what must change.', 'command' => $quoted];
        // A workspace path with an apostrophe and a space, as the shell quotes it: '\'' does not end the argument.
        $workspace = 'agent-loop finish DEMO-1 --workspace ' . escapeshellarg(str_repeat('a', 48) . "O'Brien Smith/work") . ' --format=json';
        $decision['brief']['choices'][] = ['id' => 'finish', 'label' => 'Finish', 'effect' => 'Close the task.', 'command' => $workspace];

        foreach ([40, 72, 100] as $width) {
            $text = implode("\n", (new WorkflowDecisionTerminalRenderer($width, 99, false))->rows($decision) ?? []);

            // What a shell reads: a backslash before a line break joins the rows, and the indent is one separator.
            $pasted = (string) preg_replace('/ \\\\\n +/', ' ', $text);
            self::assertStringContainsString(self::APPROVE, $pasted);
            self::assertStringContainsString($quoted, $pasted);
            self::assertStringContainsString($workspace, $pasted);
            self::assertSame(1, substr_count($pasted, 'agent-loop workflow approve '));
            foreach (explode("\n", $text) as $row) {
                // Inside quotes the shell keeps a backslash and a line break as they are, so joining proves nothing there.
                self::assertSame(0, substr_count($row, '"') % 2, 'no row ends inside a quoted argument: ' . $row);
                self::assertSame(0, substr_count(str_replace("'\\''", '', $row), "'") % 2, 'no row ends inside a quoted argument: ' . $row);
            }
            // The choice without a command shows what it does instead.
            self::assertSame(1, preg_match('/Pause\s+Leave it open; nothing is recorded\./', $text));
            self::assertStringNotContainsString('Describe what must change.', $text, 'an approval states its effects in the full card');
        }
    }

    public function testADecisionWhoseEffectsDifferShowsEachEffectUnderItsCommand(): void
    {
        $decision = [
            'type' => 'execution_attention',
            'task_id' => 'DEMO-1',
            'brief' => [
                'language' => 'en',
                'blocks' => [
                    [['kind' => 'field', 'label' => 'Decision', 'values' => ['Resolve the stop?'], 'literal' => false]],
                    [['kind' => 'field', 'label' => 'Choices', 'values' => ['Retry: The stage runs again.', 'Keep it blocked: Nothing changes.'], 'literal' => false]],
                ],
                'choices' => [
                    ['id' => 'retry', 'label' => 'Retry', 'effect' => 'The stage runs again.', 'command' => 'agent-loop pipeline resolve DEMO-1 --by <named-actor>'],
                    ['id' => 'keep', 'label' => 'Keep it blocked', 'effect' => 'Nothing changes.', 'command' => null],
                ],
            ],
        ];

        self::assertSame([
            '? Resolve the stop?',
            '',
            '› Choices',
            '  Retry            agent-loop pipeline resolve DEMO-1 --by <named-actor>',
            '                   The stage runs again.',
            '  Keep it blocked  Nothing changes.',
        ], (new WorkflowDecisionTerminalRenderer(80, 24, false))->rows($decision));
    }

    public function testAnEffectTheBriefStatesUnderAChoiceLabelPrintsOnceWithThatChoice(): void
    {
        $decision = self::approval();
        $effect = 'Approve, then continue without further questions. Later Contracts still need a human approval (committed policy: human).';
        array_splice($decision['brief']['choices'], 1, 0, [['id' => 'approve_and_continue', 'label' => 'Approve and continue autonomously', 'effect' => $effect, 'command' => self::APPROVE . ' --continue-autonomously session-1']]);
        $decision['brief']['blocks'][4][0]['values'] = ['Approve · Approve and continue autonomously · Pause'];
        array_splice($decision['brief']['blocks'][4], 1, 0, [['kind' => 'field', 'label' => 'Approve and continue autonomously', 'values' => [$effect], 'literal' => false]]);

        $rows = (new WorkflowDecisionTerminalRenderer(100, 99, false))->rows($decision);

        self::assertNotNull($rows);
        self::assertSame([
            '› Choices',
            '  Approve         agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor> \\',
            '      --contract-sha256 sha256:75012796ce7be3538e5f6ce1c9fb88750d7f9c22be1a1f65ac3a98195b064c75',
            // A label wider than the label column takes a row of its own; its command and effect follow below it.
            '  Approve and continue autonomously',
            '    agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor> \\',
            '      --contract-sha256 sha256:75012796ce7be3538e5f6ce1c9fb88750d7f9c22be1a1f65ac3a98195b064c75 \\',
            '      --continue-autonomously session-1',
            '    Approve, then continue without further questions. Later Contracts still need a human approval',
            '    (committed policy: human).',
            '  Pause           Leave it open; nothing is recorded.',
            '',
            '  Full card       agent-loop enter DEMO-1 --details',
        ], array_slice($rows, (int) array_search('› Choices', $rows, true)));
        // With the full card below, the choices carry no commands and the entry prints as the brief states it.
        self::assertSame(1, substr_count(implode("\n", (new WorkflowDecisionTerminalRenderer(100, 99, false))->rows($decision, false) ?? []), 'Approve, then continue without'));
    }

    public function testACardTallerThanTheTerminalEndsWithTheDecisionItsChoicesAndTheFullCardAndAShortOneDoesNot(): void
    {
        $decision = self::approval();
        $decision['brief']['blocks'][0][1]['values'] = ['Add a bar() method to Foo that returns the lowercase domain of an e-mail address, and keep every other method of the class as it is today, including the constructor.'];
        $fits = (new WorkflowDecisionTerminalRenderer(72, 24, false))->rows($decision);
        $tall = (new WorkflowDecisionTerminalRenderer(72, 23, false))->rows($decision);
        self::assertNotNull($fits);
        self::assertNotNull($tall);

        self::assertCount(24, $fits);
        self::assertSame(1, count(array_keys($fits, '? Approve Contract DEMO-1 revision 1?', true)));
        self::assertSame(['', '  Full card       agent-loop enter DEMO-1 --details'], array_slice($fits, -2));
        // The last rows on screen, below the choices and their commands, where the output stops: what is decided,
        // the goal, the choices without their commands, and where the full card is.
        self::assertSame([
            '  Pause           Leave it open; nothing is recorded.',
            str_repeat('─', 72),
            '? Approve Contract DEMO-1 revision 1?',
            '  Goal            Add a bar() method to Foo that returns the lowercase',
            '                  domain of an e-mail address, and keep every other …',
            '  Task: DEMO-1 · revision 1 · May change: 2 · Acceptance criteria: 3 ·',
            '    Warnings: 1',
            '  Choices         Approve · Pause',
            '  Full card       agent-loop enter DEMO-1 --details',
        ], array_slice($tall, -9));
        self::assertNotSame(str_repeat('─', 72), $tall[(int) array_search('› Choices', $tall, true) - 1], 'nothing is repeated above the choices');
        self::assertCount(1, array_keys($tall, '  Full card       agent-loop enter DEMO-1 --details', true), 'the full-card command prints once, as the last row');
        // Nothing else changes: above its last rows the tall card is the card that fits.
        self::assertSame(array_slice($fits, 0, -2), array_slice($tall, 0, -8));

        // A decision that is not a Contract approval has no files or criteria to count, and its revision stands in
        // the card's subject, as the projection of an Attention or a rejection carries it. Its brief ends with
        // who answers and the full-card command, which moves to the last rows too.
        $other = ['type' => 'execution_attention', 'task_id' => 'DEMO-1', 'subject' => ['stage' => 'verify'], 'card' => ['subject' => ['contract_revision' => 3]], 'brief' => $decision['brief']];
        $other['brief']['blocks'][4][1]['label'] = 'Next: a human answers. Full card';
        unset($other['brief']['blocks'][2][1]);
        $rows = (new WorkflowDecisionTerminalRenderer(72, 5, false))->rows($other) ?? [];
        self::assertSame([
            '  Task: DEMO-1 · revision 3',
            '  Choices         Approve · Pause',
            '  Next: a human answers. Full card',
            '                  agent-loop enter DEMO-1 --details',
        ], array_slice($rows, -4), 'a card without a warning counts none');

        // The task line is in the brief's language.
        $german = $decision;
        $german['brief']['language'] = 'de';
        $german['brief']['blocks'][2][1]['label'] = 'Warnung';
        $german['brief']['blocks'][4][0]['label'] = 'Auswahl';
        self::assertContains('    Warnungen: 1', (new WorkflowDecisionTerminalRenderer(72, 5, false))->rows($german) ?? []);

        // A row of the choices ends between two labels, never inside one.
        $many = $decision;
        $labels = ['Approve', 'Approve and continue autonomously', 'Request changes', 'Pause', 'Reject', 'Abandon'];
        $many['brief']['choices'] = array_map(static fn (string $label): array => ['id' => strtolower($label), 'label' => $label, 'effect' => 'An effect.', 'command' => null], $labels);
        foreach ([120, 80, 60, 46] as $width) {
            $rows = (new WorkflowDecisionTerminalRenderer($width, 5, false))->rows($many) ?? [];
            $from = (int) array_search(str_repeat('─', $width), $rows, true);
            $listed = [];
            foreach (array_slice($rows, $from) as $row) {
                if (preg_match('/^\s+(?:Choices\s+)?((?:' . implode('|', array_reverse($labels)) . ')(?: · (?:' . implode('|', array_reverse($labels)) . '))*)(?: ·)?$/', $row, $match) === 1) {
                    array_push($listed, ...explode(' · ', $match[1]));
                }
            }
            self::assertSame($labels, $listed, 'at ' . $width . ' columns');
        }
        // The widest label and its separator fill the 44 columns a 46-column terminal leaves, and stay whole.
        $many['brief']['choices'][1]['label'] = 'Freigeben und selbstständig weiterarbeiten';
        self::assertContains('  Freigeben und selbstständig weiterarbeiten ·', (new WorkflowDecisionTerminalRenderer(46, 5, false))->rows($many) ?? []);
        // A count stays with its label: at 115 columns "Warnings:" alone would still fit the first row.
        $counted = $decision;
        $counted['task_id'] = 'DEMO-1-with-a-task-id-that-fills-the-row';
        self::assertContains('    Warnings: 1', (new WorkflowDecisionTerminalRenderer(115, 5, false))->rows($counted) ?? []);
    }

    public function testACommandInsideASentenceStaysOnOneRow(): void
    {
        $check = 'vendor/bin/phpunit --testsuite agent-loop --filter WorkflowDecisionBriefTest --stop-on-failure';
        $decision = self::approval();
        // What the card's subject says the warning is about, and the sentence the brief makes of it.
        $decision['card']['subject'] = ['validation_guidance' => ['findings' => [['code' => 'declared_check_missing', 'command' => $check]]]];
        $decision['brief']['blocks'][2][1]['values'] = ['The Contract omits the project check: ' . $check];
        $decision['brief']['blocks'][1][1]['values'] = ['Nothing but Foo changes; `git status --short --untracked-files=all` stays empty for every other path of the repository.'];
        $decision['brief']['choices'][1]['effect'] = 'Leave it open; nothing is recorded. agent-loop enter DEMO-1 shows it again later.';
        // The question of a developer interview may name commands too, and one warned command may start with another.
        $decision['brief']['blocks'][0][0]['values'] = ['Before each review, should the Run execute `composer ci --no-interaction --no-progress` or only agent-loop workflow status DEMO-1 --format=json?'];
        $longer = 'composer ci -- --filter "a b" `x y` --stop-on-failure';
        $decision['card']['subject']['validation_guidance']['findings'][] = ['code' => 'declared_check_missing', 'command' => 'composer ci'];
        $decision['card']['subject']['validation_guidance']['findings'][] = ['code' => 'declared_check_missing', 'command' => $longer];
        $decision['brief']['blocks'][2][] = ['kind' => 'field', 'label' => 'Warning', 'values' => ['The Contract omits the project check: ' . $longer], 'literal' => false];

        foreach ([60, 80, 100] as $width) {
            // Taller than the terminal: the question prints twice, on top and in the short form.
            $rows = (new WorkflowDecisionTerminalRenderer($width, 5, false))->rows($decision) ?? [];
            $whole = static fn (string $command): int => count(array_filter($rows, static fn (string $row): bool => str_contains($row, $command)));

            self::assertSame(1, $whole($check), 'the command a warning names, at ' . $width);
            self::assertSame(1, $whole($longer), 'a warned command that starts with another warned command, at ' . $width);
            self::assertSame(1, $whole('`git status --short --untracked-files=all`'), 'a command in backticks, at ' . $width);
            self::assertSame(1, $whole('agent-loop enter DEMO-1 shows it again later.'), 'an agent-loop command in running text, at ' . $width);
            self::assertSame(2, $whole('`composer ci --no-interaction --no-progress`'), 'a command in the question, at ' . $width);
            self::assertSame(2, $whole('agent-loop workflow status DEMO-1 --format=json?'), 'an agent-loop command in the question, at ' . $width);
        }
        // A command wider than the row takes a row of its own instead of being split: the text before it ends the
        // row above, and the terminal wraps what does not fit, which copies as one line.
        $rows = (new WorkflowDecisionTerminalRenderer(72, 99, false))->rows($decision) ?? [];
        $at = (int) array_search('                    ' . $check, $rows, true);
        self::assertSame('                  ⚠ The Contract omits the project check:', $rows[$at - 1] ?? null);

        // A stage's own message is model-written and not checked: as in the plain rows, no span of it is kept
        // whole, so text written inside one pair of backticks still wraps at the terminal's width.
        $decision['brief']['blocks'][2][] = ['kind' => 'field', 'label' => 'Stage message (written by the stage, not checked by agent-loop)', 'values' => ['"`' . str_repeat('every word of this answer stands inside one pair of backticks ', 6) . '`"'], 'literal' => false];
        foreach ((new WorkflowDecisionTerminalRenderer(72, 99, false))->rows($decision) ?? [] as $row) {
            self::assertFalse(str_contains($row, 'backticks') && mb_strwidth($row, 'UTF-8') > 72, $row);
        }
    }

    public function testWithTheFullCardBelowTheChoicesAreNamedWithoutTheirCommands(): void
    {
        $rows = (new WorkflowDecisionTerminalRenderer(72, 5, false))->rows(self::approval(), false);

        self::assertNotNull($rows);
        self::assertContains('  Choices         Approve · Pause', $rows);
        self::assertStringNotContainsString('agent-loop workflow approve', implode("\n", $rows));
        self::assertNotContains(str_repeat('─', 72), $rows);
    }

    public function testNoTextOfTheDecisionCanWriteATerminalEscapeSequence(): void
    {
        // Planner text through the brief: the card's own path to the terminal.
        $card = new WorkflowDecisionCard(
            'execution_attention',
            'en',
            'en',
            "Resolve \033[31mthe stop?",
            "Nothing \033[2Jis approved here.",
            [],
            ['kind' => 'first_revision', 'summary' => '', 'changes' => ["a check\033]0;title\007 failed"]],
            ["src/\033[1mFoo.php"],
            [],
            ['validation' => ['state' => 'failed', 'detail' => "exit\033[0m 1", 'planned' => []], 'review' => ['state' => 'not_run', 'detail' => null]],
            [['id' => 'retry', 'label' => "Retry\033[5m", 'effect' => "Runs\033[8m again", 'command' => "agent-loop pipeline resolve DEMO-1 --by \033[7m<named-actor>"]],
            [],
            null,
            null,
            "A goal \033[41mwith colour",
        );
        $built = ['type' => 'execution_attention', 'task_id' => "DEMO-1\033[1m", 'brief' => WorkflowDecisionBrief::forCard($card, [])];
        // And a brief that never went through the owner's cleaning: the renderer escapes on its own.
        $raw = self::approval();
        $raw['task_id'] = "DEMO-1\033[1m";
        $raw['brief']['blocks'][0][0]['values'] = ["Approve \033[31mthis?"];
        $raw['brief']['blocks'][0][1]['label'] = "Goal\033[0m";
        $raw['brief']['blocks'][1][0]['values'] = ["src/\033[1mFoo.php", "tests/\tFooTest.php"];
        $raw['brief']['choices'][0]['label'] = "Approve\033[5m";
        $raw['brief']['choices'][0]['command'] = "agent-loop \033[7mapprove\nrm -rf";
        $raw['brief']['choices'][1]['effect'] = "Leave\033[8m it";

        foreach ([$built, $raw] as $decision) {
            foreach ([32, 100] as $width) {
                $plain = implode("\n", (new WorkflowDecisionTerminalRenderer($width, 3, false))->rows($decision) ?? []);
                self::assertSame(0, preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $plain), 'no control character but the row breaks');
                self::assertStringContainsString('\u001b', $plain, 'the escape character prints as text');
                // With colour the only sequences are the renderer's own four styles and their reset.
                $coloured = implode("\n", (new WorkflowDecisionTerminalRenderer($width, 3, true))->rows($decision) ?? []);
                self::assertSame($plain, preg_replace('/\033\[(?:0|1|2|33|36)m/', '', $coloured));
            }
        }
    }

    public function testADecisionWithoutEntriesKeepsItsPlainRowsOnATerminalToo(): void
    {
        $decision = ['brief' => WorkflowDecisionBrief::withoutCard('DEMO-1', 'agent-loop workflow approve DEMO-1'), 'card' => ['choices' => []]];
        $terminal = new WorkflowDecisionTerminalRenderer(100, 40, true);

        self::assertNull($terminal->rows($decision));
        self::assertSame("Decision: DEMO-1: human decision required\nNext: agent-loop workflow approve DEMO-1\n", WorkflowHumanDecisionTextRenderer::renderBrief($decision, true, $terminal));
    }

    public function testATranslationGapIsNamedAboveTheTerminalCardAndBelowThePlainRows(): void
    {
        $decision = self::approval();
        $decision['brief']['translate_to'] = 'fr-fr';
        $note = 'Translate: this text is in en; fr-fr was requested. Translate the explanatory text for the human; keep commands and identifiers verbatim.';

        // On a terminal the decision's own rows are the last thing printed.
        $terminal = WorkflowHumanDecisionTextRenderer::renderBrief($decision, true, new WorkflowDecisionTerminalRenderer(100, 40, false));
        self::assertStringStartsWith($note . "\n\n? Approve Contract DEMO-1 revision 1?\n", $terminal);
        self::assertStringEndsWith("\n  Full card       agent-loop enter DEMO-1 --details\n", $terminal);
        self::assertStringEndsWith("\n\n" . $note . "\n", WorkflowHumanDecisionTextRenderer::renderBrief($decision, true, false));
        // Before the full card (--details) the note keeps its place below the brief.
        self::assertStringEndsWith("\n\n" . $note . "\n", WorkflowHumanDecisionTextRenderer::renderBrief($decision, false, new WorkflowDecisionTerminalRenderer(100, 40, false)));
    }

    /**
     * A projected Contract approval: the brief's rows, its entries and its choices.
     *
     * @return array<string, mixed>
     */
    private static function approval(): array
    {
        $choices = [
            ['id' => 'approve', 'label' => 'Approve', 'effect' => 'Work may begin within the described scope.', 'command' => self::APPROVE],
            ['id' => 'pause', 'label' => 'Pause', 'effect' => 'Leave it open; nothing is recorded.', 'command' => null],
        ];

        return [
            'type' => 'contract_approval',
            'task_id' => 'DEMO-1',
            'subject' => ['contract_revision' => 1],
            'card' => [
                'may_change' => ['src/Foo.php', 'tests/FooTest.php'],
                'proposed_outcomes' => ['acceptance_criteria' => ['one', 'two', 'three']],
                'choices' => $choices,
            ],
            'brief' => [
                'language' => 'en',
                'translate_to' => null,
                'lines' => [
                    'Decision: Approve Contract DEMO-1 revision 1?',
                    'Goal: Add a bar() method to Foo.',
                    '',
                    'Choices: Approve · Pause',
                    'Full card: agent-loop enter DEMO-1 --details',
                ],
                'blocks' => [
                    [
                        ['kind' => 'field', 'label' => 'Decision', 'values' => ['Approve Contract DEMO-1 revision 1?'], 'literal' => false],
                        ['kind' => 'field', 'label' => 'Goal', 'values' => ['Add a bar() method to Foo.'], 'literal' => false],
                    ],
                    [
                        ['kind' => 'field', 'label' => 'May change', 'values' => ['src/Foo.php', 'tests/FooTest.php'], 'literal' => true],
                        ['kind' => 'field', 'label' => 'Out of scope', 'values' => ['No other class changes.'], 'literal' => false],
                    ],
                    [
                        ['kind' => 'field', 'label' => 'Validation', 'values' => ['php -l src/Foo.php'], 'literal' => true],
                        ['kind' => 'field', 'label' => 'Warning', 'values' => ['Validation #1 proves no behavior.'], 'literal' => false],
                        ['kind' => 'proof', 'label' => 'Proof', 'values' => ['passed (2 commands)', 'missing'], 'literal' => false],
                    ],
                    [
                        ['kind' => 'text', 'label' => null, 'values' => ['What approval authorizes: work only within the Contract scope.'], 'literal' => false],
                    ],
                    [
                        ['kind' => 'field', 'label' => 'Choices', 'values' => ['Approve · Pause'], 'literal' => false],
                        ['kind' => 'field', 'label' => 'Full card', 'values' => ['agent-loop enter DEMO-1 --details'], 'literal' => true],
                    ],
                ],
                'choices' => $choices,
            ],
        ];
    }
}
