<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitHooks\CheckCommandFactory;
use voku\AgentLoop\GitHooks\CommitMessageExamples;
use voku\AgentLoop\GitHooks\CommitMessageValidator;
use voku\AgentLoop\GitHooks\GitHooksCli;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\GitHooks\HookConfigTrustStore;
use voku\AgentLoop\GitHooks\PreCommitRunner;

/**
 * @internal
 */
final class GitHooksRunnerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-githooks-runner-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/vendor/acme', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        exec('rm -rf ' . escapeshellarg($this->root . '-trust'));
        exec('rm -rf ' . escapeshellarg($this->root . '-xdg'));
    }

    public function testStagedFilesAreFilteredByPatternExclusionAndExistence(): void
    {
        file_put_contents($this->root . '/src/Kept.php', "<?php\n");
        file_put_contents($this->root . '/vendor/acme/Skipped.php', "<?php\n");
        file_put_contents($this->root . '/README.md', "docs\n");

        $runner = new PreCommitRunner($this->root, GitHookConfig::fromArray([
            'pre_commit' => ['file_patterns' => ['*.php'], 'exclude_paths' => ['/vendor/']],
        ]));

        $files = $runner->stagedFiles($this->stubRunner([
            'src/Kept.php',
            'vendor/acme/Skipped.php',
            'README.md',
            'src/Deleted.php',
        ]));

        self::assertSame(['src/Kept.php'], $files);
    }

    public function testWithoutConfiguredChecksTheHookIsANoOp(): void
    {
        $runner = new PreCommitRunner($this->root, GitHookConfig::fromArray([]));

        ob_start();
        $exit = $runner->run($this->stubRunner(['src/Kept.php']));
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('No pre-commit checks configured.', $output);
    }

    public function testNoHookPreCommitDoesNotRequireHomeOrXdgConfigHome(): void
    {
        $originalHome = getenv('HOME');
        $originalXdgConfigHome = getenv('XDG_CONFIG_HOME');
        putenv('HOME');
        putenv('XDG_CONFIG_HOME');

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root))->run(['pre-commit']);
        } finally {
            ob_end_clean();
            $this->restoreEnv('HOME', $originalHome);
            $this->restoreEnv('XDG_CONFIG_HOME', $originalXdgConfigHome);
        }

        self::assertSame(0, $exit);
    }

    public function testShellHookFailsClosedWhenNoTrustStoreLocationIsAvailable(): void
    {
        mkdir($this->root . '/.agent-loop');
        $marker = $this->root . '/must-not-run.marker';
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode([
            'pre_commit' => ['checks' => [[
                'name' => 'marker',
                'command' => 'touch ' . escapeshellarg($marker),
            ]]],
        ], JSON_THROW_ON_ERROR));
        $originalHome = getenv('HOME');
        $originalXdgConfigHome = getenv('XDG_CONFIG_HOME');
        putenv('HOME');
        putenv('XDG_CONFIG_HOME');

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root))->run(['pre-commit']);
        } finally {
            ob_end_clean();
            $this->restoreEnv('HOME', $originalHome);
            $this->restoreEnv('XDG_CONFIG_HOME', $originalXdgConfigHome);
        }

        self::assertSame(1, $exit);
        self::assertFileDoesNotExist($marker);
    }

    public function testPreCommitCommandDoesNotInheritAmbientSecretsByDefault(): void
    {
        file_put_contents($this->root . '/src/Kept.php', "<?php\n");
        $outputPath = $this->root . '/secret.out';
        $command = 'set -- {files}; printf "%s|%s|%s|%s|%s|%s" "${AGENT_LOOP_BIN:-unset}" "${AGENT_LOOP_TEST_TOKEN:-unset}" "${AGENT_LOOP_DEPLOY_KEY:-unset}" "${AGENT_LOOP_JWT:-unset}" "${PHP_AUTHORIZATION:-unset}" "${AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS:-unset}" > ' . escapeshellarg($outputPath);
        $runner = new PreCommitRunner($this->root, GitHookConfig::fromArray([
            'pre_commit' => ['checks' => [['name' => 'env-probe', 'command' => $command]]],
        ]));

        $originalBin = getenv('AGENT_LOOP_BIN');
        $originalSecret = getenv('AGENT_LOOP_TEST_TOKEN');
        $originalDeployKey = getenv('AGENT_LOOP_DEPLOY_KEY');
        $originalJwt = getenv('AGENT_LOOP_JWT');
        $originalAuthorization = getenv('PHP_AUTHORIZATION');
        $originalPassthrough = getenv('AGENT_LOOP_HOOK_ENV_PASSTHROUGH');
        $oldTrustedPaths = getenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS');
        $envTrustedPaths = $_ENV['AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS'] ?? null;
        unset($_ENV['AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS']);
        putenv('AGENT_LOOP_BIN=agent-loop-test-bin');
        putenv('AGENT_LOOP_TEST_TOKEN=ambient-secret-value');
        putenv('AGENT_LOOP_DEPLOY_KEY=ambient-deploy-key');
        putenv('AGENT_LOOP_JWT=ambient-jwt');
        putenv('PHP_AUTHORIZATION=ambient-auth-header');
        putenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS=["/tmp/approved-state"]');
        putenv('AGENT_LOOP_HOOK_ENV_PASSTHROUGH');
        try {
            $exit = $runner->run($this->stubRunner(['src/Kept.php']));
            self::assertSame('agent-loop-test-bin', getenv('AGENT_LOOP_BIN'));
            self::assertSame('ambient-secret-value', getenv('AGENT_LOOP_TEST_TOKEN'));
            self::assertSame('ambient-deploy-key', getenv('AGENT_LOOP_DEPLOY_KEY'));
            self::assertSame('ambient-jwt', getenv('AGENT_LOOP_JWT'));
            self::assertSame('ambient-auth-header', getenv('PHP_AUTHORIZATION'));
        } finally {
            $this->restoreEnv('AGENT_LOOP_BIN', $originalBin);
            $this->restoreEnv('AGENT_LOOP_TEST_TOKEN', $originalSecret);
            $this->restoreEnv('AGENT_LOOP_DEPLOY_KEY', $originalDeployKey);
            $this->restoreEnv('AGENT_LOOP_JWT', $originalJwt);
            $this->restoreEnv('PHP_AUTHORIZATION', $originalAuthorization);
            $this->restoreEnv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS', $oldTrustedPaths);
            $this->restoreEnv('AGENT_LOOP_HOOK_ENV_PASSTHROUGH', $originalPassthrough);
            if (is_string($envTrustedPaths)) {
                $_ENV['AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS'] = $envTrustedPaths;
            } else {
                unset($_ENV['AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS']);
            }
        }

        self::assertSame(0, $exit);
        self::assertSame('agent-loop-test-bin|unset|unset|unset|unset|["/tmp/approved-state"]', file_get_contents($outputPath));
    }

    public function testTrustedPreCommitCheckUsesGitTemporaryIndex(): void
    {
        $gitIndexFile = getenv('GIT_INDEX_FILE');
        $gitIndexFromEnvironment = $_ENV['GIT_INDEX_FILE'] ?? null;
        unset($_ENV['GIT_INDEX_FILE']);
        putenv('GIT_INDEX_FILE');

        try {
            mkdir($this->root . '/.agent-loop');
            file_put_contents($this->root . '/src/Base.php', "<?php\n");
            file_put_contents($this->root . '/src/CommitOnly.php', "<?php\n");
            exec('git -C ' . escapeshellarg($this->root) . ' init --quiet -b main', $output, $exitCode);
            if ($exitCode !== 0) {
                self::markTestSkipped('git init is not available.');
            }
            exec('git -C ' . escapeshellarg($this->root) . ' add src/Base.php', $output, $exitCode);
            self::assertSame(0, $exitCode);
            exec('git -C ' . escapeshellarg($this->root) . ' -c user.name=Test -c user.email=test@example.invalid commit --quiet -m base', $output, $exitCode);
            self::assertSame(0, $exitCode);

            $temporaryIndex = $this->root . '/.git/commit-only.index';
            $readTree = 'GIT_INDEX_FILE=' . escapeshellarg($temporaryIndex)
                . ' git -C ' . escapeshellarg($this->root) . ' read-tree HEAD';
            exec($readTree, $output, $exitCode);
            self::assertSame(0, $exitCode);
            $stageCommitOnly = 'GIT_INDEX_FILE=' . escapeshellarg($temporaryIndex)
                . ' git -C ' . escapeshellarg($this->root) . ' add -- src/CommitOnly.php';
            exec($stageCommitOnly, $output, $exitCode);
            self::assertSame(0, $exitCode);

            $outputPath = $this->root . '/checked-index.txt';
            file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode([
                'pre_commit' => ['checks' => [[
                    'name' => 'read-commit-index',
                    'command' => 'git -C ' . escapeshellarg($this->root)
                        . ' diff --cached --name-only > ' . escapeshellarg($outputPath) . ' # {files}',
                ]]],
            ], JSON_THROW_ON_ERROR));

            putenv('GIT_INDEX_FILE=' . $temporaryIndex);
            $_ENV['GIT_INDEX_FILE'] = $temporaryIndex;
            $store = new HookConfigTrustStore($this->root . '-trust/hook-trust.json');
            $cli = new GitHooksCli($this->root, $store);
            ob_start();
            try {
                self::assertSame(0, $cli->run(['trust']));
                self::assertSame(0, $cli->run(['pre-commit']));
            } finally {
                ob_end_clean();
            }

            self::assertSame($temporaryIndex, getenv('GIT_INDEX_FILE'));
            self::assertSame($temporaryIndex, $_ENV['GIT_INDEX_FILE']);
            self::assertSame("src/CommitOnly.php\n", file_get_contents($outputPath));
        } finally {
            if ($gitIndexFile === false) {
                putenv('GIT_INDEX_FILE');
            } else {
                putenv('GIT_INDEX_FILE=' . $gitIndexFile);
            }
            if ($gitIndexFromEnvironment === null) {
                unset($_ENV['GIT_INDEX_FILE']);
            } else {
                $_ENV['GIT_INDEX_FILE'] = $gitIndexFromEnvironment;
            }
        }
    }

    public function testPreCommitRefusesUntrustedShellConfigBeforeRunningChecks(): void
    {
        $marker = $this->root . '/untrusted.marker';
        mkdir($this->root . '/.agent-loop');
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode([
            'pre_commit' => ['checks' => [[
                'name' => 'marker',
                'command' => 'touch ' . escapeshellarg($marker) . ' {files}',
            ]]],
        ], JSON_THROW_ON_ERROR));
        $store = new HookConfigTrustStore($this->root . '-trust/hook-trust.json');

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root, $store))->run(['pre-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit);
        self::assertFileDoesNotExist($marker);
    }

    public function testExplicitTrustCommandRecordsCurrentConfigAndAllowsPreCommit(): void
    {
        mkdir($this->root . '/.agent-loop');
        file_put_contents($this->root . '/src/Kept.php', "<?php\n");
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet -b main', $output, $exitCode);
        if ($exitCode !== 0) {
            self::markTestSkipped('git init is not available.');
        }
        exec('git -C ' . escapeshellarg($this->root) . ' add src/Kept.php', $output, $exitCode);
        self::assertSame(0, $exitCode);
        $marker = $this->root . '/trusted.marker';
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode([
            'pre_commit' => ['checks' => [['name' => 'marker', 'command' => 'true {files} && touch ' . escapeshellarg($marker)]]],
        ], JSON_THROW_ON_ERROR));
        $store = new HookConfigTrustStore($this->root . '-trust/hook-trust.json');
        $cli = new GitHooksCli($this->root, $store);

        ob_start();
        try {
            self::assertSame(0, $cli->run(['trust']));
            self::assertSame(0, $cli->run(['pre-commit']));
        } finally {
            ob_end_clean();
        }

        self::assertFileExists($this->root . '-trust/hook-trust.json');
        self::assertFileExists($marker);
    }

    public function testChangedPreCommitConfigIsRefusedAfterTrust(): void
    {
        $marker = $this->root . '/changed.marker';
        mkdir($this->root . '/.agent-loop');
        $configPath = $this->root . '/.agent-loop/githooks.json';
        file_put_contents($configPath, json_encode([
            'pre_commit' => ['checks' => [['name' => 'noop', 'command' => 'true {files}']]],
        ], JSON_THROW_ON_ERROR));
        $store = new HookConfigTrustStore($this->root . '-trust/hook-trust.json');
        $cli = new GitHooksCli($this->root, $store);
        ob_start();
        try {
            self::assertSame(0, $cli->run(['trust']));
            file_put_contents($configPath, json_encode([
                'pre_commit' => ['checks' => [[
                    'name' => 'changed',
                    'command' => 'touch ' . escapeshellarg($marker) . ' {files}',
                ]]],
            ], JSON_THROW_ON_ERROR));
            $exit = $cli->run(['pre-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit);
        self::assertFileDoesNotExist($marker);
    }

    public function testTrustWithAnExpectedDigestRecordsOnlyTheReviewedBytes(): void
    {
        mkdir($this->root . '/.agent-loop');
        $content = json_encode(['pre_commit' => ['checks' => [['name' => 'noop', 'command' => 'true {files}']]]], JSON_THROW_ON_ERROR);
        file_put_contents($this->root . '/.agent-loop/githooks.json', $content);
        $storePath = $this->root . '-trust/hook-trust.json';
        $cli = new GitHooksCli($this->root, new HookConfigTrustStore($storePath));

        ob_start();
        try {
            $refused = $cli->run(['trust', '--expect-sha256=sha256:' . hash('sha256', 'reviewed elsewhere')]);
            $empty = $cli->run(['trust', '--expect-sha256=']);
            $bare = $cli->run(['trust', '--expect-sha256']);
            $repeated = $cli->run(['trust', '--expect-sha256=' . hash('sha256', $content), '--expect-sha256=' . hash('sha256', 'other')]);
            $untrustedAfterRefusals = !is_file($storePath);
            $trusted = $cli->run(['trust', '--expect-sha256=' . hash('sha256', $content)]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $refused);
        self::assertSame(1, $empty, 'An empty --expect-sha256 must not fall back to an unchecked trust.');
        self::assertSame(1, $bare, 'A bare --expect-sha256 must not fall back to an unchecked trust.');
        self::assertSame(1, $repeated, 'A repeated --expect-sha256 must not silently use one of the values.');
        self::assertTrue($untrustedAfterRefusals, 'Refused trust attempts must record nothing.');
        self::assertSame(0, $trusted);
        self::assertStringContainsString('(sha256:' . hash('sha256', $content) . ')', $output);
        self::assertFileExists($storePath);
    }

    public function testTrustRefusesUnknownArgumentsAndAnyRepeatedOption(): void
    {
        mkdir($this->root . '/.agent-loop');
        $content = json_encode(['pre_commit' => ['checks' => [['name' => 'noop', 'command' => 'true {files}']]]], JSON_THROW_ON_ERROR);
        file_put_contents($this->root . '/.agent-loop/githooks.json', $content);
        $storePath = $this->root . '-trust/hook-trust.json';
        $cli = new GitHooksCli($this->root, new HookConfigTrustStore($storePath));
        $digest = hash('sha256', $content);

        ob_start();
        try {
            $refusals = [
                'misspelled option' => $cli->run(['trust', '--expected-sha256=' . $digest]),
                'positional argument' => $cli->run(['trust', $digest]),
                'empty then real' => $cli->run(['trust', '--expect-sha256=', '--expect-sha256=' . $digest]),
                'real then bare' => $cli->run(['trust', '--expect-sha256=' . $digest, '--expect-sha256']),
                'second config' => $cli->run(['trust', '--config=other.json', '--config=.agent-loop/githooks.json']),
            ];
            $untrustedAfterRefusals = !is_file($storePath);
            $spaceSeparated = $cli->run(['trust', '--config', '.agent-loop/githooks.json', '--expect-sha256', $digest]);
        } finally {
            ob_end_clean();
        }

        foreach ($refusals as $case => $exit) {
            self::assertSame(1, $exit, $case . ' must be refused.');
        }
        self::assertTrue($untrustedAfterRefusals, 'Refused trust attempts must record nothing.');
        self::assertSame(0, $spaceSeparated, 'The space-separated --config and --expect-sha256 forms still work.');
    }

    public function testTrustRefusalsNameTheOffendingArgumentAndAnEmptyConfigNeverFallsBackToTheDefault(): void
    {
        mkdir($this->root . '/.agent-loop');
        file_put_contents($this->root . '/.agent-loop/githooks.json', '{"pre_commit":{"checks":[]}}');
        $configHome = $this->root . '-xdg';
        $digest = hash('sha256', '{"pre_commit":{"checks":[]}}');
        $cases = [
            'misspelled option' => [['--expected-sha256=' . $digest], '--expected-sha256='],
            'positional argument' => [[$digest], $digest],
            'repeated config' => [['--config=a.json', '--config=b.json'], '--config may be given once'],
            'bare config' => [['--config'], '--config needs a path'],
            'empty config' => [['--config='], '--config needs a path'],
            'config followed by an option' => [['--config', '--expect-sha256=' . $digest], '--config needs a path'],
            'space-separated empty config' => [['--config', ''], '--config needs a path'],
            'space-separated empty digest' => [['--expect-sha256', ''], '--expect-sha256 needs the reviewed digest'],
        ];

        foreach ($cases as $case => [$arguments, $named]) {
            [$exit, $stderr] = $this->runTrustBinary($configHome, $arguments);
            self::assertSame(1, $exit, $case . ' must be refused.');
            self::assertStringContainsString($named, $stderr, $case . ' must name the offending argument.');
            self::assertStringContainsString('trust was not recorded', $stderr, $case);
            self::assertFileDoesNotExist($configHome . '/agent-loop/hook-trust.json', $case . ' must record nothing.');
        }

        [$exit] = $this->runTrustBinary($configHome, []);
        self::assertSame(0, $exit, 'Without --config, trust still records the default config.');
        self::assertFileExists($configHome . '/agent-loop/hook-trust.json');
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runTrustBinary(string $configHome, array $arguments): array
    {
        if (!is_dir($configHome)) {
            mkdir($configHome, 0o700, true);
        }
        $environment = getenv();
        $environment['XDG_CONFIG_HOME'] = $configHome;
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'githooks', 'trust', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $environment,
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stderr];
    }

    public function testMergeCommitSkipsEveryCheck(): void
    {
        $runner = new PreCommitRunner($this->root, GitHookConfig::fromArray([
            'pre_commit' => ['checks' => [['name' => 'never', 'command' => 'exit 1']]],
        ]));

        ob_start();
        $exit = $runner->run(static function (string $command): array {
            if (str_contains($command, 'MERGE_HEAD')) {
                return ['output' => ['abc123'], 'exit' => 0];
            }

            return ['output' => [], 'exit' => 0];
        });
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Merge commit detected', $output);
    }

    public function testCommitMessageValidatorAcceptsAConformingMessage(): void
    {
        $violations = (new CommitMessageValidator($this->commitConfig()))->validate(
            "[+]: \"agent-loop\" -> add claude hook sync\n\nWHY:\n- the settings key was unmanaged and got clobbered on every sync\n",
        );

        self::assertSame([], $violations);
    }

    public function testCommitMessageValidatorRejectsHeaderPlaceholderAndMissingSection(): void
    {
        $validator = new CommitMessageValidator($this->commitConfig());

        self::assertStringContainsString('Invalid commit header', $validator->validate("just some text\n")[0]);
        self::assertStringContainsString(
            'placeholder',
            $validator->validate("[+]: \"scope\" -> subject\n\nWHY: [FILL]\n")[0],
        );
        self::assertStringContainsString(
            'No WHY section found',
            $validator->validate("[+]: \"scope\" -> subject\n\nsome body without the section\n")[0],
        );
    }

    public function testTrivialCommitsSkipTheRequiredSection(): void
    {
        $violations = (new CommitMessageValidator($this->commitConfig()))->validate("[*]: \"styles\" -> reformat\n");

        self::assertSame([], $violations);
    }

    public function testShortAndVagueSectionIsRejectedWhileConcreteShortTextPasses(): void
    {
        $validator = new CommitMessageValidator($this->commitConfig());

        $vague = $validator->validate("[+]: \"scope\" -> subject\n\nWHY:\n- cleanup\n");
        self::assertNotSame([], $vague);
        self::assertStringContainsString('vague', $vague[0]);

        self::assertSame([], $validator->validate("[+]: \"scope\" -> subject\n\nWHY:\n- TICKET-42 blocked the nightly sync\n"));
    }

    public function testWhySectionEndsOnlyAtADeclaredOrBareHeaderAndNeedsMoreThanReferences(): void
    {
        $validator = new CommitMessageValidator($this->commitConfig());
        $message = static fn (string $body): string => "[+]: \"scope\" -> subject\n\n" . $body;

        // An all-caps "Key: value" line inside WHY is a reason, not a new section (#1201).
        self::assertSame([], $validator->validate($message("WHY:\nCI: failed on main because the tokenizer crashed.\n")));
        // A prose reason that starts with a trailer key is still a reason.
        self::assertSame([], $validator->validate($message("WHY:\nFixes: the tokenizer crash on empty input.\n")));
        // A later WHY that carries a reason counts.
        self::assertSame([], $validator->validate($message("WHY:\nRefs: #1184\n\nWHY: Empty input crashed the tokenizer.\n")));
        self::assertSame([], $validator->validate($message("WHY:\n- TICKET-42 blocked the nightly sync\n")));
        // An address inside a sentence is not an identity trailer, and a mixed-case key is not a header.
        self::assertSame([], $validator->validate($message("WHY: Addresses like <user@example.com> crashed the address parser.\n")));
        self::assertSame([], $validator->validate($message("WHY:\nEvidence: logs show the parser crashed on empty input.\n")));
        // A keyed single plain word is not an id; it is left to the vague-phrase rule.
        self::assertSame([], $validator->validate($message("WHY:\nCause: overflow.\n")));
        self::assertSame([], $validator->validate($message("WHY: Refs #1184 because empty input crashed the tokenizer.\n")));
        self::assertSame([], $validator->validate($message("WHY: The bug 42 report showed the tokenizer crashing on empty input.\n")));
        // A message in another encoding is never misread as "only references".
        self::assertSame([], $validator->validate($message("WHY: Der Parser st\xFCrzt bei leerer Eingabe ab.\n")));
        // Reasons the removed config regex accepted stay accepted (#1201 review 5).
        foreach (["WHY:\nCause: off-by-one.\n", "WHY:\nRoot-cause: race-condition\n", "WHY:\nReason: use-after-free\n", "WHY: Fix UTF-8\n", "WHY: Fix CVE-2024-1234\n", "WHY:\nRegression: v0.20.108\n", "WHY:\nError: E_WARNING\n"] as $body) {
            self::assertSame([], $validator->validate($message($body)), $body);
        }

        // The template's EVIDENCE header ends WHY inline or alone; so does any bare all-caps header.
        foreach (["WHY:\nEVIDENCE: A check ran.\n", "WHY:\n\nEVIDENCE:\n- tests ran\n", "WHY:\nNOTES:\n- later\n"] as $body) {
            self::assertStringContainsString('section is empty', $validator->validate($message($body))[0], $body);
        }

        foreach ([
            "WHY: Refs: #1184\n",
            "WHY:\n- Refs: #1184\n",
            "WHY:\n  Refs: #1184\n",
            "WHY:\nRefs:#1184\n",
            "WHY:\nBug: #1184\n",
            "WHY: #1184\n",
            "WHY: Fixes #1184\n",
            "WHY: see voku/agent-loop#1184 and GH-1190\n",
            "WHY:\nSee-also: https://example.invalid/issues/1184\n",
            "WHY:\nReverts: 0123456789abcdef\n",
            "WHY: https://github.com/voku/agent-loop/issues/1184\n",
            "WHY:\n- https://github.com/voku/agent-loop/issues/1184\n",
            "WHY:\nReported-by: Jane Doe\n",
            "WHY:\nSigned-off-by: dev@example.com\n",
            "WHY:\nCo-authored-by: A <a@x.io>, B <b@x.io>\n",
            "WHY:\nChange-Id: I8473b95934b5732ac55d26311a706c9c2bde9940\n",
            "WHY:\nClaude-Session: f47ac10b-58cc-4372-a567-0e02b2c3d479\n",
            "WHY:\nRefs: gh-1184\n",
            "WHY:\nRefs: issue 1184\n",
            "WHY:\nFixes: PR 77\n",
            "WHY:\nResolves: ticket 9\n",
            "WHY:\nSee-also: commit 0123abcd\n",
            "WHY: issue 1184\n",
            "WHY:\nSee-also: CommitMessageValidator\n",
            "WHY:\nRefs: GitHookConfig\n",
            "WHY:\nRefs: RFC 7231\n",
            "WHY:\nRefs: #1184 (follow-up)\n",
            "WHY:\nRefs: the issue\n",
            "WHY: TICKET-42\n",
            "WHY:\nFixes: 1184\n",
            "WHY:\nCloses: 42\n",
            "WHY:\nResolves: !12\n",
            "WHY:\nCloses: voku/agent-loop!12\n",
            "WHY:\nFixes: abc123\n",
            "WHY:\nFixes: 0123456789ab (\"fix(parser): reject empty input\")\n",
            "WHY:\nCo-authored-by: Example Agent <agent@example.invalid>\nFixes: 42\n",
            "WHY:\n\nCo-Authored-By: Example Agent <agent@example.invalid>\nSigned-off-by: Example Dev <dev@example.invalid>\n",
        ] as $body) {
            $violations = $validator->validate($message($body));
            self::assertNotSame([], $violations, $body);
            self::assertStringContainsString('only references or trailers', $violations[0], $body);
        }
    }

    public function testSectionHeadersAreConfigurable(): void
    {
        $config = GitHookConfig::fromArray(['commit_msg' => ['required_section' => 'WHY', 'section_headers' => ['RISK']]]);
        $validator = new CommitMessageValidator($config);

        self::assertSame(['RISK'], $config->sectionHeaders);
        self::assertSame(['EVIDENCE'], GitHookConfig::fromArray([])->sectionHeaders);
        self::assertStringContainsString('section is empty', $validator->validate("Subject\n\nWHY:\nRISK: none known.\n")[0]);
        self::assertSame([], $validator->validate("Subject\n\nWHY:\nEVIDENCE: is a reason here, not a header.\n"));
    }

    public function testRepositoryCommitPolicyDeclaresWorkingExamples(): void
    {
        $config = GitHookConfig::load(dirname(__DIR__));
        $examples = new CommitMessageExamples($config);

        self::assertSame('WHY', $config->requiredSection);
        self::assertTrue($examples->declared());
        self::assertGreaterThan(0, $examples->passCount());
        self::assertGreaterThan(0, $examples->failCount());
        self::assertSame([], $examples->problems());

        // A structurally valid claim is not evidence that the claimed motivation is true.
        $validator = new CommitMessageValidator($config);
        self::assertSame([], $validator->validate("fix(parser): prevent a security vulnerability\n\nWHY: An attacker could trigger a crash.\n"));
    }

    public function testRejectedCommitMessageRequestsClarificationInsteadOfHookBypass(): void
    {
        mkdir($this->root . '/.agent-loop');
        self::assertTrue(copy(
            dirname(__DIR__) . '/.agent-loop/githooks.json',
            $this->root . '/.agent-loop/githooks.json',
        ));
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet', $output, $exitCode);
        self::assertSame(0, $exitCode);
        exec('git -C ' . escapeshellarg($this->root) . ' config commit.cleanup strip', $output, $exitCode);
        self::assertSame(0, $exitCode);

        $message = $this->root . '/message.txt';
        file_put_contents($message, "fix(parser): reject empty input\n");

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root))->run(['commit-msg', $message]);
        } finally {
            $result = (string) ob_get_clean();
        }

        self::assertSame(1, $exit);
        self::assertStringContainsString('stop and ask the developer', $result);
        self::assertStringNotContainsString('--no-verify', $result);

        file_put_contents($message, "fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n");
        self::assertSame(0, (new GitHooksCli($this->root))->run(['commit-msg', $message]));
    }

    public function testRealGitCommitRejectsATrailerOnlyWhyAndKeepsAReasonFollowedByTrailers(): void
    {
        mkdir($this->root . '/.agent-loop');
        self::assertTrue(copy(
            dirname(__DIR__) . '/.agent-loop/githooks.json',
            $this->root . '/.agent-loop/githooks.json',
        ));
        mkdir($this->root . '/.githooks');
        file_put_contents(
            $this->root . '/.githooks/commit-msg',
            "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/agent-loop')
            . " githooks commit-msg \"\$1\"\n",
        );
        chmod($this->root . '/.githooks/commit-msg', 0o775);

        $git = 'git -C ' . escapeshellarg($this->root)
            . ' -c user.name=Test -c user.email=test@example.invalid -c commit.gpgsign=false ';
        foreach (['init --quiet', 'config core.hooksPath .githooks', 'config commit.cleanup strip'] as $setup) {
            exec($git . $setup, $output, $exitCode);
            self::assertSame(0, $exitCode, $setup);
        }

        $commit = function (string $message) use ($git): int {
            file_put_contents($this->root . '/tracked.txt', bin2hex(random_bytes(4)) . "\n");
            exec($git . 'add tracked.txt', $output, $exitCode);
            self::assertSame(0, $exitCode);
            file_put_contents($this->root . '/message.txt', $message);
            exec($git . 'commit --quiet -F message.txt 2>&1', $output, $exitCode);

            return $exitCode;
        };

        $trailers = "Refs: #1184\nCo-Authored-By: Example Agent <agent@example.invalid>\n";
        self::assertNotSame(0, $commit("fix(parser): reject empty input\n\nWHY:\n\n" . $trailers));
        self::assertNotSame(0, $commit("fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n"));
        self::assertSame(0, $commit("fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n\n" . $trailers));
        self::assertSame(0, $commit("fixup! fix(parser): reject empty input\n"));
        // A reason that merely looks like "Key: value" is a reason, not a trailer.
        self::assertSame(0, $commit("fix(parser): reject empty input\n\nWHY:\nPHPStan: reported an undefined method on main.\n"));
        // Trailers followed by another section still leave WHY empty.
        self::assertNotSame(0, $commit("fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n\nEVIDENCE:\n- tests ran\n"));
        // An all-caps key that starts a sentence is a reason (#1201) ...
        self::assertSame(0, $commit("fix(parser): reject empty input\n\nWHY:\nCI: failed on main because the tokenizer crashed.\n"));
        // ... while an inline or keyless bare reference is not.
        self::assertNotSame(0, $commit("fix(parser): reject empty input\n\nWHY: Refs: #1184\n"));
        self::assertNotSame(0, $commit("fix(parser): reject empty input\n\nWHY:\nBug: #1184\n"));

        exec($git . 'rev-list --count HEAD', $count);
        self::assertSame(['4'], $count, 'only the four accepted messages were stored');

        // A conflicted revert finishes with Git's own "Revert ..." message, which has no WHY.
        $target = trim((string) shell_exec($git . 'rev-parse HEAD~1'));
        file_put_contents($this->root . '/tracked.txt', "diverged\n");
        exec($git . 'commit --quiet -am ' . escapeshellarg("Diverge tracked file\n\nWHY: Force a revert conflict.") . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode);
        exec($git . 'revert --no-edit ' . escapeshellarg($target) . ' 2>&1', $output, $exitCode);
        self::assertNotSame(0, $exitCode, 'the revert must conflict for this check to mean anything');
        file_put_contents($this->root . '/tracked.txt', "resolved\n");
        exec($git . 'add tracked.txt', $output, $exitCode);
        exec('GIT_EDITOR=true ' . $git . 'revert --continue 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        // Reverting that revert makes Git 2.43+ title the message `Reapply "..."`, again without a WHY;
        // older Git writes `Revert "Revert ..."`, which the Revert exemption already covers. A clean
        // `revert --no-edit` skips the commit-msg hook, so the reapply must conflict and finish with
        // `revert --continue`, which runs it.
        $revert = trim((string) shell_exec($git . 'rev-parse HEAD'));
        file_put_contents($this->root . '/tracked.txt', "diverged again\n");
        exec($git . 'commit --quiet -am ' . escapeshellarg("Diverge tracked file again\n\nWHY: Force a reapply conflict.") . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode);
        exec($git . 'revert --no-edit ' . escapeshellarg($revert) . ' 2>&1', $output, $exitCode);
        self::assertNotSame(0, $exitCode, 'the reapply must conflict for this check to mean anything');
        file_put_contents($this->root . '/tracked.txt', "resolved again\n");
        exec($git . 'add tracked.txt', $output, $exitCode);
        exec('GIT_EDITOR=true ' . $git . 'revert --continue 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
        preg_match('/(\d+\.\d+)/', (string) shell_exec('git --version'), $gitVersion);
        if (version_compare($gitVersion[1] ?? '0', '2.43', '>=')) {
            self::assertStringStartsWith('Reapply "', trim((string) shell_exec($git . 'log -1 --format=%s')));
        }
    }

    public function testBuiltInCheckTypesRenderTheStandardToolCommands(): void
    {
        $config = GitHookConfig::fromArray(['pre_commit' => ['checks' => [
            ['name' => 'lint', 'type' => 'php-lint'],
            ['name' => 'sniffer', 'type' => 'phpcs', 'standard' => 'build/phpcs.xml'],
            ['name' => 'fixer', 'type' => 'php-cs-fixer', 'config' => 'build/.php-cs-fixer.php'],
            ['name' => 'static analysis', 'type' => 'phpstan', 'config' => 'phpstan.neon', 'level' => 8, 'memory_limit' => '2G'],
        ]]]);

        self::assertSame('php -l', $config->checks[0]['command']);
        self::assertTrue($config->checks[0]['per_file']);

        self::assertSame("vendor/bin/phpcs --standard='build/phpcs.xml'", $config->checks[1]['command']);
        self::assertFalse($config->checks[1]['per_file']);

        // Without "fix" the fixer must not rewrite files behind the committer's back.
        self::assertStringContainsString('--dry-run --diff', $config->checks[2]['command']);

        self::assertSame(
            "vendor/bin/phpstan analyse --no-progress --configuration='phpstan.neon' --level=8 --memory-limit='2G'",
            $config->checks[3]['command'],
        );
    }

    public function testFixModeDropsTheDryRunFlag(): void
    {
        $config = GitHookConfig::fromArray(['pre_commit' => ['checks' => [
            ['name' => 'fixer', 'type' => 'php-cs-fixer', 'config' => 'build/.php-cs-fixer.php', 'fix' => true],
        ]]]);

        self::assertStringNotContainsString('--dry-run', $config->checks[0]['command']);
    }

    public function testUnknownCheckTypeIsRejectedWithTheKnownList(): void
    {
        $this->expectExceptionMessageMatches('/Unknown pre-commit check type: psalm/');

        GitHookConfig::fromArray(['pre_commit' => ['checks' => [['name' => 'x', 'type' => 'psalm']]]]);
    }

    public function testCommandTypeStaysTheEscapeHatch(): void
    {
        $config = GitHookConfig::fromArray(['pre_commit' => ['checks' => [
            ['name' => 'custom', 'command' => 'tools/custom-check.sh {files}'],
        ]]]);

        self::assertSame('tools/custom-check.sh {files}', $config->checks[0]['command']);
        self::assertContains('command', CheckCommandFactory::BUILT_IN_TYPES);
    }

    private function commitConfig(): GitHookConfig
    {
        return GitHookConfig::fromArray([
            'commit_msg' => [
                'header_pattern' => '/^\[(\+|~|!|\*|!!!)\]:\s+[^ ].*\s+->\s+.+$/',
                'header_hint' => '[SYMBOL]: "scope" -> <subject>',
                'trivial_header_pattern' => '/^\[\*\]:/',
                'forbidden_patterns' => [
                    ['pattern' => '/WHY:\s*\[FILL\]/i', 'message' => 'Commit template placeholder found (WHY: [FILL]).'],
                ],
                'required_section' => 'WHY',
                'vague_phrases' => ['cleanup', 'minor fixes', 'various changes'],
                'vague_word_threshold' => 8,
            ],
        ]);
    }

    private function restoreEnv(string $name, string|false $originalValue): void
    {
        if ($originalValue === false) {
            putenv($name);

            return;
        }

        putenv($name . '=' . $originalValue);
    }

    /**
     * @param list<string> $stagedFiles
     * @return callable(string): array{output: list<string>, exit: int}
     */
    private function stubRunner(array $stagedFiles): callable
    {
        return static function (string $command) use ($stagedFiles): array {
            if (str_contains($command, 'MERGE_HEAD')) {
                return ['output' => [], 'exit' => 1];
            }

            // The runner asks Git for `-z` output, so the stub answers in that shape:
            // one NUL-terminated record per path, which `exec()` reports as one line
            // because it contains no newline.
            return ['output' => [implode("\0", $stagedFiles) . "\0"], 'exit' => 0];
        };
    }
}
