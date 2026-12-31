<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use JsonException;
use RuntimeException;
use stdClass;

/**
 * Narrow, locked, atomic writer for explicitly accepted settings of `.agent-loop/init.json`.
 * Never writes to unrelated project files or executes project-owned code.
 */
final readonly class InitLanguageConfigWriter
{
    private const int MAX_CONFIG_BYTES = 1048576;

    public function __construct(private string $rootPath)
    {
    }

    /** @return 'applied'|'unchanged' */
    public function apply(string $language, string $expectedEvidenceSha256): string
    {
        return $this->locked(fn (string $root, string $directory): string => $this->applyLocked($root, $directory, $language, $expectedEvidenceSha256));
    }

    /** @return 'applied'|'unchanged' */
    public function applyPlanning(string $key, string $value, string $expectedEvidenceSha256): string
    {
        return $this->locked(function (string $root, string $directory) use ($key, $value, $expectedEvidenceSha256): string {
            $plan = (new InitPlanCommand($root))->inspectPlanning($key, $value);
            if (!hash_equals($plan['evidence_sha256'], $expectedEvidenceSha256)) {
                throw new RuntimeException('Setup evidence changed before write; refresh the reviewed plan.');
            }
            if ($plan['before'] === $value) {
                return 'unchanged';
            }
            $target = $directory . '/init.json';
            $original = $this->readTarget($target);
            $head = \voku\AgentLoop\GitWorkTree::headCommit($root);
            $actual = hash('sha256', json_encode([$head, $original, $key, $value], JSON_THROW_ON_ERROR));
            if (!hash_equals($expectedEvidenceSha256, $actual)) {
                throw new RuntimeException('Setup config changed before write; refresh the reviewed plan.');
            }
            $object = $this->decode($original);
            $object->planning ??= new stdClass();
            if (!$object->planning instanceof stdClass) {
                throw new RuntimeException('Existing planning config is not an object.');
            }
            $object->planning->{$key} = $value;
            $updated = $this->encode($object, $original);
            $this->publishAtomic($directory, $target, $original, $updated);
            return 'applied';
        });
    }

    /**
     * Publishes the reviewed result of a wizard's answers, or refuses when the file or that result changed since.
     *
     * @return 'applied'|'unchanged'
     */
    public function applyAnswers(string $answersFile, string $expectedEvidenceSha256): string
    {
        return $this->locked(function (string $root, string $directory) use ($answersFile, $expectedEvidenceSha256): string {
            $plan = (new InitAnswersPlan($root))->inspect($answersFile);
            if (!hash_equals($plan['evidence_sha256'], $expectedEvidenceSha256)) {
                throw new RuntimeException('The setup config, the answers or the result changed since review; run the preview again.');
            }
            if ($plan['updated'] === null || $plan['updated'] === $plan['original']) {
                return 'unchanged';
            }
            $this->publishAtomic($directory, $directory . '/init.json', $plan['original'], $plan['updated']);

            return 'applied';
        });
    }

    /** The current bytes of the project's init.json, or null without one. Refuses what no setup command may replace. */
    public function read(): ?string
    {
        $root = realpath($this->rootPath);
        $directory = $root . '/.agent-loop';
        $this->assertSafeDirectory($directory);

        return $this->readTarget($directory . '/init.json');
    }

    /** @param callable(string, string): ('applied'|'unchanged') $action
     * @return 'applied'|'unchanged'
     */
    private function locked(callable $action): string
    {
        $root = realpath($this->rootPath);
        if ($root === false || !is_dir($root)) {
            throw new RuntimeException('Repository root is not an existing directory.');
        }

        $directory = $root . '/.agent-loop';
        $this->assertSafeDirectory($directory);
        $lockPath = $directory . '/.init-language.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('Init language lock is not a regular file.');
        }

        $handle = fopen($lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open init language mutation lock.');
        }

        try {
            if (!$this->isSameFile($handle, $lockPath)) {
                throw new RuntimeException('Init language lock changed during acquisition.');
            }
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire init language mutation lock.');
            }

            if (!$this->isSameFile($handle, $lockPath)) {
                throw new RuntimeException('Init language lock changed while waiting for the lock.');
            }

            return $action($root, $directory);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return 'applied'|'unchanged' */
    private function applyLocked(string $root, string $directory, string $language, string $expectedEvidenceSha256): string
    {
        $this->assertSafeDirectory($directory);
        $plan = (new InitPlanCommand($root))->inspect($language);
        if (!hash_equals($plan['evidence_sha256'], $expectedEvidenceSha256)) {
            throw new RuntimeException('Setup evidence changed before write; refresh the reviewed plan.');
        }

        if ($plan['review_diffs'] === []) {
            return 'unchanged';
        }

        $target = $directory . '/init.json';
        $original = $this->readTarget($target);
        $updated = $this->withLanguage($original, $language);
        $this->publishAtomic($directory, $target, $original, $updated);

        return 'applied';
    }

    private function withLanguage(?string $original, string $language): string
    {
        $object = $this->decode($original);
        if (!property_exists($object, 'prompting')) {
            $object->prompting = new stdClass();
        }
        if (!$object->prompting instanceof stdClass) {
            throw new RuntimeException('Existing prompting config is not a JSON object.');
        }
        $object->prompting->language = strtolower($language);

        return $this->encode($object, $original);
    }

    private function publishAtomic(string $directory, string $target, ?string $original, string $updated): void
    {
        $temporary = tempnam($directory, '.init-language-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to create temporary setup config.');
        }

        try {
            if (dirname($temporary) !== $directory) {
                throw new RuntimeException('Temporary setup config escaped the project directory.');
            }
            if (file_put_contents($temporary, $updated, LOCK_EX) !== strlen($updated)) {
                throw new RuntimeException('Unable to write complete temporary setup config.');
            }
            $permissions = $original === null ? 0o600 : fileperms($target);
            if ($permissions === false || !chmod($temporary, $permissions & 0o777)) {
                throw new RuntimeException('Unable to preserve setup config permissions.');
            }

            $this->assertSafeDirectory($directory);
            if ($this->readTarget($target) !== $original) {
                throw new RuntimeException('Init config changed during write; refusing to overwrite it.');
            }
            if (!rename($temporary, $target)) {
                throw new RuntimeException('Unable to atomically replace setup config.');
            }
        } finally {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Unable to remove abandoned temporary setup config.');
            }
        }
    }

    private function assertSafeDirectory(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory) {
            throw new RuntimeException('Expected an existing, non-symlinked .agent-loop directory; run setup scaffold first.');
        }
    }

    /** @param resource $handle */
    private function isSameFile($handle, string $path): bool
    {
        $opened = fstat($handle);
        $visible = lstat($path);

        return is_array($opened) && is_array($visible)
            && ($visible['mode'] & 0o170000) === 0o100000
            && $opened['dev'] === $visible['dev'] && $opened['ino'] === $visible['ino'];
    }

    private function readTarget(string $target): ?string
    {
        if (is_link($target) || (file_exists($target) && !is_file($target))) {
            throw new RuntimeException('Init config target must be a regular file, not a symlink.');
        }
        if (!file_exists($target)) {
            return null;
        }
        $size = filesize($target);
        if ($size === false || $size > self::MAX_CONFIG_BYTES) {
            throw new RuntimeException('Init config is unreadable or exceeds the bounded input limit.');
        }
        $content = file_get_contents($target);
        if (!is_string($content) || strlen($content) > self::MAX_CONFIG_BYTES) {
            throw new RuntimeException('Unable to read bounded setup config.');
        }

        return $content;
    }

    /** Keeps the indentation and the characters of the file, so that a commit shows only the changed settings. */
    public function encode(stdClass $config, ?string $original): string
    {
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        if ($original === null || preg_match('/\A\{\r?\n( {2}|\t)"/', $original, $match) !== 1) {
            return $json;
        }

        return (string) preg_replace_callback(
            '/^(?: {4})+/m',
            static fn (array $spaces): string => str_repeat($match[1], intdiv(strlen($spaces[0]), 4)),
            $json,
        );
    }

    public function decode(?string $raw): stdClass
    {
        if ($raw === null) {
            return (object) ['version' => 1];
        }
        try {
            $decoded = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Existing setup config is malformed JSON.', 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new RuntimeException('Existing setup config must be a JSON object.');
        }

        return $decoded;
    }
}
