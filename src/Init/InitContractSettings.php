<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\FocusedTestPathPattern;

/**
 * The `contract` section of init config.
 *
 * `focused_test_paths` lists the globs whose matching files may join an approved
 * Contract through `workflow plan --supersede --add-scope` without a new human
 * approval. It is empty by default: nothing qualifies until a project opts in.
 *
 * The patterns that decide a carried approval are read from the config as
 * committed at the approved Contract's base commit (`committedFocusedTestPatterns()`),
 * never from the working tree, so an agent cannot widen its own approval by editing
 * `.agent-loop/init.json` during the Run.
 */
final readonly class InitContractSettings
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param mixed $shape the decoded `contract` value, objects kept as objects
     * @param list<string> $warnings
     *
     * @return array{focused_test_paths: list<string>}
     */
    public function read(mixed $shape, array &$warnings): array
    {
        if (!$shape instanceof stdClass) {
            $warnings[] = '[WARN] init config: contract must be an object';

            return ['focused_test_paths' => []];
        }
        if (!property_exists($shape, 'focused_test_paths')) {
            return ['focused_test_paths' => []];
        }

        // A JSON array decodes to a PHP list even in object mode; a JSON object stays a
        // stdClass, which listFromConfig() refuses as not a list.
        return ['focused_test_paths' => array_map(
            static fn (FocusedTestPathPattern $pattern): string => $pattern->pattern,
            FocusedTestPathPattern::listFromConfig($shape->focused_test_paths, $warnings),
        )];
    }

    /**
     * The focused-test globs declared in `.agent-loop/init.json` as committed at $commit.
     *
     * Empty when the commit is unknown, the file is not committed there, or it
     * declares none. Returns the config warnings for that committed file too.
     *
     * @return array{patterns: list<FocusedTestPathPattern>, warnings: list<string>}
     */
    public function committedFocusedTestPatterns(?string $commit): array
    {
        if ($commit === null) {
            return ['patterns' => [], 'warnings' => []];
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null || $content === '') {
            return ['patterns' => [], 'warnings' => []];
        }

        $config = (new InitConfigLoader($this->rootPath))->load(ProjectLayout::CONFIG_RELATIVE, $content);
        $warnings = [];

        return [
            'patterns' => FocusedTestPathPattern::listFromConfig($config['contract']['focused_test_paths'], $warnings),
            'warnings' => $config['warnings'],
        ];
    }
}
