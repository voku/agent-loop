<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Cli\OptionTokens;

/**
 * Entry point the installed `pre-commit` and `commit-msg` hooks call.
 */
final readonly class GitHooksCli
{
    private HookConfigTrustStore $trustStore;

    public function __construct(private string $rootPath, ?HookConfigTrustStore $trustStore = null)
    {
        $this->trustStore = $trustStore ?? new HookConfigTrustStore();
    }

    /**
     * @param list<string> $tokens
     */
    public function run(array $tokens): int
    {
        $command = $tokens[0] ?? 'help';
        $rest = array_slice($tokens, 1);

        try {
            return match ($command) {
                'pre-commit' => $this->runPreCommit($rest),
                'commit-msg' => $this->runCommitMessage($rest),
                'post-commit' => $this->runPostCommit($rest),
                'verify' => $this->runVerify($rest),
                'trust' => $this->runTrust($rest),
                'help', '--help', '-h', '' => $this->printUsage(0),
                default => $this->printUsage(1, $command),
            };
        } catch (InvalidArgumentException | RuntimeException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function runPreCommit(array $tokens): int
    {
        $configPath = $this->resolveConfigPath(OptionTokens::value($tokens, 'config'));
        $config = $this->loadTrustedConfig($configPath, postCommit: false);

        return (new PreCommitRunner($this->rootPath, $config))->run();
    }

    /**
     * @param list<string> $tokens
     */
    private function runPostCommit(array $tokens): int
    {
        $configPath = $this->resolveConfigPath(OptionTokens::value($tokens, 'config'));
        $config = $this->loadTrustedConfig($configPath, postCommit: true);

        return (new PostCommitRunner($config))->run();
    }

    /**
     * Explicitly trust the current bytes of a hook config after the operator has reviewed them.
     *
     * @param list<string> $tokens
     */
    private function runTrust(array $tokens): int
    {
        $this->assertOnlyTrustOptions($tokens);
        $configMentions = count(preg_grep('/^--config(?:=|$)/D', $tokens) ?: []);
        if ($configMentions > 1) {
            throw new InvalidArgumentException('--config may be given once; trust was not recorded.');
        }
        // The space-separated form keeps an empty value (`--config "$UNSET"`); treat it as missing.
        $config = OptionTokens::value($tokens, 'config');
        $config = $config === '' ? null : $config;
        // A --config without a value (an unset shell variable) must not fall back to the default
        // file: that would trust bytes the caller never named.
        if ($config === null && $configMentions === 1) {
            throw new InvalidArgumentException('--config needs a path; trust was not recorded.');
        }
        $configPath = $this->resolveConfigPath($config);
        // Count every occurrence, not only non-empty values: OptionTokens drops an empty value, so
        // `--expect-sha256= --expect-sha256=<hex>` or a bare option would otherwise slip through.
        $mentions = count(preg_grep('/^--expect-sha256(?:=|$)/D', $tokens) ?: []);
        if ($mentions > 1) {
            throw new InvalidArgumentException('--expect-sha256 may be given once; trust was not recorded.');
        }
        $expected = OptionTokens::value($tokens, 'expect-sha256');
        $expected = $expected === '' ? null : $expected;
        if ($expected === null && $mentions === 1) {
            throw new InvalidArgumentException('--expect-sha256 needs the reviewed digest; trust was not recorded.');
        }
        $digest = $this->trustStore->trust($this->rootPath, $configPath, $expected);
        echo 'Hook configuration trusted: ' . $configPath . ' (sha256:' . $digest . ")\n";

        return 0;
    }

    /**
     * Trust records shell-command authority, so an option it does not know (a misspelled
     * `--expected-sha256`) must not be ignored and leave the check silently off.
     *
     * @param list<string> $tokens
     */
    private function assertOnlyTrustOptions(array $tokens): void
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (preg_match('/^--(?:config|expect-sha256)=/', $token) === 1) {
                continue;
            }
            if ($token === '--config' || $token === '--expect-sha256') {
                // The space-separated form consumes the next token when it is a value.
                if (isset($tokens[$i + 1]) && !str_starts_with($tokens[$i + 1], '--')) {
                    ++$i;
                }
                continue;
            }
            throw new InvalidArgumentException(sprintf(
                'Unknown githooks trust argument: %s (known: --config, --expect-sha256); trust was not recorded.',
                $token,
            ));
        }
    }

    private function loadTrustedConfig(string $configPath, bool $postCommit): GitHookConfig
    {
        if (!is_file($configPath)) {
            return GitHookConfig::fromArray([]);
        }

        $content = file_get_contents($configPath);
        if (!is_string($content)) {
            throw new InvalidArgumentException('Unable to read git hook configuration: ' . $configPath);
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Git hook configuration is not valid JSON: ' . $configPath);
        }

        $config = GitHookConfig::fromArray($decoded);
        // The checks this hook runs are shell commands, so their bytes must have been reviewed and trusted.
        // A hook that runs none of them (pre-commit with only post_commit checks) needs no trust.
        if (($postCommit ? $config->postCommitChecks : $config->checks) !== []) {
            $this->trustStore->assertTrusted($this->rootPath, $configPath, $content);
        }

        return $config;
    }

    private function resolveConfigPath(?string $configPath): string
    {
        $path = $configPath ?? GitHookConfig::DEFAULT_PATH;

        return str_starts_with($path, '/') ? $path : rtrim($this->rootPath, '/') . '/' . $path;
    }

    /**
     * @param list<string> $tokens
     */
    private function runCommitMessage(array $tokens): int
    {
        $messageFile = null;
        foreach ($tokens as $token) {
            if (!str_starts_with($token, '--')) {
                $messageFile = $token;

                break;
            }
        }

        if ($messageFile === null) {
            fwrite(\STDERR, "Missing commit message file argument.\n");

            return 1;
        }
        if (!is_file($messageFile)) {
            fwrite(\STDERR, 'Commit message file not found: ' . $messageFile . "\n");

            return 1;
        }

        $config = GitHookConfig::load($this->rootPath, OptionTokens::value($tokens, 'config'));

        if ($config->skipMergeCommits) {
            $output = [];
            $exitCode = 0;
            exec('git -C ' . escapeshellarg($this->rootPath) . ' rev-parse -q --verify MERGE_HEAD 2>/dev/null', $output, $exitCode);
            if ($exitCode === 0 && $output !== []) {
                return 0;
            }
        }

        $message = file_get_contents($messageFile);
        if (!is_string($message)) {
            fwrite(\STDERR, 'Unable to read commit message file: ' . $messageFile . "\n");

            return 1;
        }

        $cleanup = GitCommitCleanup::fromRepository($this->rootPath);
        $violations = (new CommitMessageValidator($config, $cleanup))->validate($message);
        if ($violations === []) {
            return 0;
        }

        echo "Commit blocked:\n";
        foreach ($violations as $violation) {
            echo '  - ' . $violation . "\n";
        }
        echo "Describe the actual staged change and its grounded reason.\n";
        echo "If the reason or intended outcome is unclear, ask whoever requested the change; do not invent it.\n";
        echo "A coding agent must stop and ask the developer instead of bypassing this hook.\n";

        return 1;
    }

    /**
     * @param list<string> $tokens
     */
    private function runVerify(array $tokens): int
    {
        $config = GitHookConfig::load($this->rootPath, OptionTokens::value($tokens, 'config'));
        $examples = new CommitMessageExamples($config);

        if (!$examples->declared()) {
            echo "No commit_msg.examples declared; nothing to verify.\n";

            return 0;
        }

        $problems = $examples->problems();
        if ($problems === []) {
            echo 'Commit message examples verified: ' . $examples->passCount() . ' pass, ' . $examples->failCount() . " fail.\n";

            return 0;
        }

        echo "Commit message examples do not behave as declared:\n";
        foreach ($problems as $problem) {
            echo '  - ' . $problem . "\n";
        }

        return 1;
    }

    private function printUsage(int $exitCode, string $unknownCommand = ''): int
    {
        $usage = <<<'TXT'
        agent-loop githooks - run the package-owned Git hook logic.

        Usage:
          agent-loop githooks trust [--config=PATH] [--expect-sha256=HEX]
          agent-loop githooks pre-commit [--config=PATH]
          agent-loop githooks commit-msg <message-file> [--config=PATH]
          agent-loop githooks post-commit [--config=PATH]
          agent-loop githooks verify [--config=PATH]

        All read their rules from .agent-loop/githooks.json: the staged-file
        filters and check commands for pre-commit, the commit convention for
        commit-msg, and the post_commit checks. Without that file the hooks are a no-op.
        post-commit runs each post_commit check once and only reports a failure:
        the commit is already recorded, so it always exits 0.

        verify runs the commit_msg.examples (messages that must pass and must fail)
        through the same validator and exits non-zero when one behaves differently.
        trust records the current hook config digest outside the checkout. Review the config before running it.
        --expect-sha256 records trust only when the file has exactly the reviewed bytes; a refusal names the current digest and records nothing.
        trust refuses, recording nothing, an unknown option, a positional argument, a repeated option,
        and a --config or --expect-sha256 without a value.
        TXT;

        if ($unknownCommand === '') {
            echo $usage . "\n";

            return $exitCode;
        }

        fwrite(\STDERR, 'Unknown githooks command: ' . $unknownCommand . "\n" . $usage . "\n");

        return $exitCode;
    }
}
