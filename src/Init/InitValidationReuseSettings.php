<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;

/**
 * The `validation.reuse` section of init config.
 *
 * `git_independent_commands` lists exact declared validation commands that a human declares independent of Git
 * metadata: they read neither HEAD, the index nor the refs (for example `composer ci` in a project whose checks only
 * read files). `finish` may then reuse such a command's in-place candidate-validation pass after the reviewed
 * candidate is committed (see docs/execution-runner-boundary.md). Nothing is inferred from a command's text, and the
 * list is empty by default.
 *
 * The list is read only from the config as committed at the approved Contract's base commit, never from the working
 * tree, so a Run cannot declare its own commands Git-independent. No commit, no committed file, or a file without a
 * `validation` section yields no command and no warning. Invalid JSON, or a section that is not exactly
 * `{"reuse": {"git_independent_commands": [<non-empty one-line strings>]}}`, yields no command at all (fail closed)
 * with a one-line warning. The section is not read by `InitConfigLoader`, so it can never become a configuration
 * warning that blocks a Run.
 */
final readonly class InitValidationReuseSettings
{
    public const string KEY = 'validation.reuse.git_independent_commands';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The trimmed commands declared Git-metadata-independent in `.agent-loop/init.json` as committed at $commit.
     *
     * @return array{commands: list<string>, warnings: list<string>}
     */
    public function committedGitIndependentCommands(?string $commit): array
    {
        $none = ['commands' => [], 'warnings' => []];
        if ($commit === null) {
            return $none;
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null || $content === '') {
            return $none;
        }
        return self::fromContent($content);
    }

    /** @return array{commands: list<string>, warnings: list<string>} */
    public static function fromContent(string $content): array
    {
        $none = ['commands' => [], 'warnings' => []];
        $shape = json_decode($content);
        if (!$shape instanceof stdClass) {
            return self::invalid('init config is not a JSON object');
        }
        if (!property_exists($shape, 'validation')) {
            return $none;
        }
        $validation = $shape->validation;
        if (!$validation instanceof stdClass || array_keys(get_object_vars($validation)) !== ['reuse']) {
            return self::invalid('validation must be an object with only reuse');
        }
        $reuse = $validation->reuse;
        if (!$reuse instanceof stdClass || array_keys(get_object_vars($reuse)) !== ['git_independent_commands']) {
            return self::invalid('validation.reuse must be an object with only git_independent_commands');
        }
        $values = $reuse->git_independent_commands;
        if (!is_array($values)) {
            return self::invalid(self::KEY . ' must be a list of commands');
        }
        $commands = [];
        foreach ($values as $value) {
            $command = is_string($value) ? trim($value) : '';
            if ($command === '' || preg_match('/[\x00-\x1F\x7F]/', $command) === 1) {
                return self::invalid(self::KEY . ' entries must be non-empty one-line commands');
            }
            $commands[] = $command;
        }

        return ['commands' => array_values(array_unique($commands)), 'warnings' => []];
    }

    /** @return array{commands: list<string>, warnings: list<string>} */
    private static function invalid(string $reason): array
    {
        return ['commands' => [], 'warnings' => [InitConfigLoader::oneLine('[WARN] init config: ' . $reason . '; no command is declared Git-independent')]];
    }
}
