<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Analyzer\Analyzer;
use voku\AgentLoop\Analyzer\ProjectAnalyzers;
use voku\AgentLoop\GitWorkTree;
use voku\AgentMap\Language\Languages;

/**
 * The languages a project is written in and the checks its own files declare for them, in the root and one directory
 * below it. Read-only evidence: nothing is executed, and a named check is a candidate, never a verified command.
 *
 * Git's file list says which languages there are, because it leaves out what is ignored; without Git none are named.
 */
final readonly class InitProjectLanguages
{
    /** What people call a language, and its file extensions. */
    private const array LANGUAGES = [
        'php' => ['PHP', ['php', 'phtml']],
        'typescript' => ['TypeScript/JavaScript', ['ts', 'tsx', 'mts', 'cts', 'js', 'jsx', 'mjs', 'cjs', 'vue', 'svelte']],
        'html' => ['HTML', ['html', 'htm', 'xhtml']],
        'css' => ['CSS', ['css', 'scss', 'sass', 'less']],
        'python' => ['Python', ['py', 'pyi']],
        'go' => ['Go', ['go']],
        'rust' => ['Rust', ['rs']],
        'java' => ['Java', ['java']],
        'kotlin' => ['Kotlin', ['kt', 'kts']],
        'blood' => ['Blood', ['blood']],
    ];

    /**
     * One row per way to test: the files that show it, what one of them must hold, the command, the wrapper a project
     * may bring for it, and its languages. `whole` stands for one that also tests the projects below it.
     *
     * @var list<array{files: list<string>, holds?: string, command: string, wrapper?: string, whole?: true, languages: list<string>}>
     */
    private const array TESTS = [
        ['files' => ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'], 'command' => 'vendor/bin/phpunit', 'languages' => ['php']],
        ['files' => ['pytest.ini', 'pyproject.toml', 'setup.cfg', 'tox.ini'], 'holds' => '~^\[(?:tool\.pytest|tool:pytest|pytest\])~m', 'command' => 'pytest', 'languages' => ['python']],
        ['files' => ['go.mod'], 'command' => 'go test ./...', 'languages' => ['go']],
        ['files' => ['Cargo.toml'], 'command' => 'cargo test --workspace', 'whole' => true, 'languages' => ['rust']],
        ['files' => ['pom.xml'], 'command' => 'mvn test', 'wrapper' => 'mvnw', 'whole' => true, 'languages' => ['java', 'kotlin']],
        ['files' => ['build.gradle', 'build.gradle.kts', 'settings.gradle', 'settings.gradle.kts'], 'command' => 'gradle check', 'wrapper' => 'gradlew', 'whole' => true, 'languages' => ['java', 'kotlin']],
        ['files' => ['workspace.blood', 'package.blood'], 'command' => 'blood test', 'whole' => true, 'languages' => ['blood']],
    ];

    /** How a script or a command calls a tool, and the language that tool checks. */
    private const array CALLS = [
        'phpstan' => 'php', 'phpunit|paratest|pest|artisan test' => 'php',
        'tsc|vue-tsc' => 'typescript', 'eslint' => 'typescript', 'stylelint' => 'css', 'html-validate' => 'html',
        'ruff' => 'python', 'mypy' => 'python', 'pytest' => 'python', 'go vet' => 'go', 'go test' => 'go',
        'cargo (?:check|clippy)' => 'rust', 'cargo test' => 'rust', 'blood check' => 'blood', 'blood test' => 'blood',
    ];

    /** Arguments that only make an analyzer's output readable for agent-loop. */
    private const string FOR_AGENT_LOOP = '~\A(?:--format|--formatter|--pretty|json|false|--no-pretty|--no-progress|--(?:error-|output-|message-)?format=\S+)\z~';

    /** The package manager a lock file belongs to. */
    private const array NODE_LOCKS = ['pnpm-lock.yaml' => 'pnpm', 'yarn.lock' => 'yarn', 'bun.lock' => 'bun', 'bun.lockb' => 'bun', 'package-lock.json' => 'npm'];
    private const array PYTHON_LOCKS = ['uv.lock' => 'uv run ', 'poetry.lock' => 'poetry run ', 'Pipfile.lock' => 'pipenv run '];

    /** How a package manager runs a program that the project has installed. */
    private const array NODE_PROGRAMS = ['npm' => 'npx --no-install ', 'pnpm' => 'pnpm exec ', 'yarn' => 'yarn run ', 'bun' => 'bunx --no-install '];

    private const int MAX_MANIFEST_BYTES = 1048576;

    /** @param ?Languages $known what a map of this project can have; the files of a language that only the project knows count as well */
    public function __construct(private string $rootPath, private ?Languages $known = null)
    {
    }

    public static function title(string $language): string
    {
        return self::LANGUAGES[$language][0] ?? $language;
    }

    /**
     * Why there is nothing to ask about the map, or null: agent-map reads one of the languages, or Git lists none.
     *
     * @param list<array{language: string, directories: list<string>}> $languages
     * @param array<string, string> $missing language of the map => what it needs and this computer does not have
     */
    public static function withoutMap(array $languages, Languages $known, array $missing): ?string
    {
        $found = array_column($languages, 'language');
        if ($found === [] || array_diff(array_intersect($found, $known->names()), array_keys($missing)) !== []) {
            return null;
        }

        return ($missing === []
            ? 'agent-map does not read ' . implode(', ', array_map(self::title(...), $found))
            : self::needs($missing)) . ', so this project has no map';
    }

    /** @param non-empty-array<string, string> $missing language of the map => what it needs */
    public static function needs(array $missing): string
    {
        $sentences = [];
        foreach (array_unique($missing) as $tool) {
            $sentences[] = 'agent-map needs ' . $tool . ' to read ' . implode(', ', array_map(self::title(...), array_keys($missing, $tool, true)));
        }

        return implode(', and ', $sentences);
    }

    /**
     * @return array{languages: list<array{language: string, directories: list<string>}>, checks: list<array{command: string, source: string, languages: list<string>}>, unchecked: list<string>} `unchecked` are the languages for which the project declares no check
     */
    public function inspect(): array
    {
        $files = GitWorkTree::files($this->rootPath);
        $found = $this->byLanguage($files ?? []);
        $directories = ProjectAnalyzers::directories($this->rootPath);
        if ($files !== null) {
            // What Git ignores is not the project's, for example another checkout.
            $own = array_fill_keys(array_map(static fn (string $file): string => strstr($file, '/', true) ?: '.', $files), true);
            $directories = array_values(array_filter($directories, static fn (string $directory): bool => $directory === '.' || isset($own[$directory])));
        }
        $scripts = [];
        foreach ($directories as $directory) {
            $scripts[$directory] = $this->scripts($directory);
        }
        $checks = $this->checks($directories, $scripts, $files ?? []);
        // Java and Kotlin share their build, so only the files tell which of them it checks.
        if ($files !== null) {
            $checks = array_map(static fn (array $check): array => [...$check, 'languages' => array_values(array_intersect($check['languages'], array_keys($found)))], $checks);
        }
        $languages = [];
        foreach ($found as $language => $places) {
            $names = array_map(strval(...), array_keys($places));
            sort($names, SORT_STRING);
            $languages[] = ['language' => $language, 'directories' => $names];
        }
        $checked = array_merge(...array_column($checks, 'languages'), ...array_column($scripts['.'], 'languages'));

        return ['languages' => $languages, 'checks' => $checks, 'unchecked' => array_values(array_diff(array_keys($found), $checked))];
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, array<string, true>> language => the directories in the root that hold it
     */
    private function byLanguage(array $files): array
    {
        $byExtension = [];
        foreach (self::LANGUAGES as $language => [, $extensions]) {
            $byExtension += array_fill_keys($extensions, $language);
        }
        $found = array_fill_keys(array_keys(self::LANGUAGES), []);
        $manifests = array_merge(...array_column(self::TESTS, 'files'));
        foreach ($files as $file) {
            $parts = explode('/', $file);
            $language = $byExtension[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? $this->known?->ofPath($file)?->name();
            // A name that is not UTF-8 cannot stand in the JSON of the report.
            if ($language === null || in_array(end($parts), $manifests, true) || str_ends_with($file, '.gradle.kts') || preg_match('//u', $file) !== 1 || preg_grep('~\A\.~', $parts) !== [] || array_intersect($parts, ProjectAnalyzers::NOT_OURS) !== []) {
                continue;
            }
            $found[$language][count($parts) === 1 ? '.' : $parts[0]] = true;
        }

        return array_filter($found, static fn (array $directories): bool => $directories !== []);
    }

    /**
     * @param list<string> $directories
     * @param array<array-key, list<array{command: string, source: string, languages: list<string>, calls: string}>> $scripts
     * @param list<string> $files
     *
     * @return list<array{command: string, source: string, languages: list<string>}>
     */
    private function checks(array $directories, array $scripts, array $files): array
    {
        $checks = [];
        foreach ($directories as $directory) {
            foreach ($directory === '.' ? [] : $scripts[$directory] as $script) {
                // The scripts of the root have questions of their own.
                $checks[] = $this->check($directory, $script['command'], $script['source'], $script['languages']);
            }
        }
        foreach (self::TESTS as $row) {
            foreach ($directories as $directory) {
                $manifest = $this->manifest($directory, $row['files'], $row['holds'] ?? null);
                if ($manifest === null) {
                    continue;
                }
                $command = $this->testCommand($directory, $row['command'], $row['wrapper'] ?? null, $manifest, $files);
                if (!self::isCalled($command, $scripts[$directory])) {
                    $checks[] = $this->check($directory, $command, $manifest, $row['languages']);
                }
                if ($directory === '.' && isset($row['whole'])) {
                    break;
                }
            }
        }
        try {
            $analyzers = (new ProjectAnalyzers($this->rootPath))->in($this->rootPath);
        } catch (InvalidArgumentException) {
            // The invalid setting is reported among the warnings of the config.
            $analyzers = [];
        }
        foreach ($analyzers as $analyzer) {
            $command = $this->commandLine($analyzer);
            $detected = $analyzer->source === Analyzer::DETECTED;
            // The project calls the tool itself, so its script is the better check.
            if ($analyzer->problem !== null || $analyzer->onlyAdvises || ($detected && (!isset($scripts[$analyzer->directory]) || self::isCalled($command, $scripts[$analyzer->directory])))) {
                continue;
            }
            $checks[] = $this->check($analyzer->directory, $command, 'analyzer ' . $analyzer->name, array_values(array_unique(self::calls($command))));
        }

        return array_values(array_column($checks, null, 'command'));
    }

    /** @param list<string> $files */
    private function testCommand(string $directory, string $command, ?string $wrapper, string $manifest, array $files): string
    {
        if ($command === 'vendor/bin/phpunit') {
            return match (true) {
                $this->has($directory, 'tests/Pest.php') => 'vendor/bin/pest',
                $this->has($directory, 'bin/phpunit') => 'php bin/phpunit',
                default => $command,
            };
        }
        if ($command === 'pytest') {
            return $this->pythonPrefix($directory) . $command;
        }
        if ($manifest === 'workspace.blood' && $directory === '.') {
            // A workspace may hold copies of packages that Git ignores, and their tests are not the project's.
            $packages = array_map(dirname(...), array_values(preg_grep('~(?:\A|/)package\.blood\z~', $files) ?: []));

            return $command . (in_array('.', $packages, true) ? '' : implode('', array_map(static fn (string $package): string => ' ' . self::argument($package), $packages)));
        }
        if ($wrapper !== null && $this->has($directory, $wrapper)) {
            return (is_executable($this->path($directory, $wrapper)) ? './' : 'sh ./') . $wrapper . strstr($command, ' ');
        }

        return $command;
    }

    /**
     * The scripts of a directory that check something, with everything they call.
     *
     * @return list<array{command: string, source: string, languages: list<string>, calls: string}>
     */
    private function scripts(string $directory): array
    {
        $checks = [];
        $composer = $this->json($directory, 'composer.json');
        $package = $this->json($directory, 'package.json');
        foreach ([
            ['composer.json', $composer, (new InitComposerQualityEvidence())->scriptNames($composer), 'composer run-script ', 'php'],
            ['package.json', $package, (new InitNodeProjectEvidence())->scriptNames($package), $this->nodeManager($directory) . ' run ', 'typescript'],
        ] as [$source, $manifest, $names, $run, $language]) {
            $bodies = is_array($manifest['scripts'] ?? null) ? $manifest['scripts'] : [];
            foreach ($names as $name) {
                $calls = self::body($bodies, $name, []);
                // One that changes files or never ends is no check.
                if (preg_match('~(?:\A|[:._-])(?:fix|write|update|watch|dev|serve)(?:[:._-]|\z)~i', $name) === 1 || preg_match('~\s--(?:fix|write|watch)(?![\w-])~', $calls) === 1) {
                    continue;
                }
                $languages = array_values(array_unique(self::calls($calls)));
                $checks[] = ['command' => $run . $name, 'source' => $source, 'languages' => $languages === [] ? [$language] : $languages, 'calls' => $calls];
            }
        }

        return $checks;
    }

    /**
     * What a script runs, with the scripts it calls by name.
     *
     * @param array<array-key, mixed> $scripts
     * @param list<string> $seen
     */
    private static function body(array $scripts, string $name, array $seen): string
    {
        $body = implode("\n", array_filter((array) ($scripts[$name] ?? []), is_string(...)));
        if (in_array($name, $seen, true)) {
            return '';
        }
        preg_match_all('~(?:\A|[\s&;|])(?:@|(?:npm|pnpm|yarn|bun)\s+(?:run\s+)?)([\w:.-]+)~', $body, $called);
        foreach (array_unique($called[1]) as $other) {
            $body .= "\n" . self::body($scripts, $other, [...$seen, $name]);
        }

        return $body;
    }

    /** @return array<string, string> the tools a text calls, as in CALLS */
    private static function calls(string $text): array
    {
        return array_filter(self::CALLS, static fn (string $tool): bool => preg_match('~(?<![\w-])(?:' . $tool . ')(?![\w-])~', $text) === 1, ARRAY_FILTER_USE_KEY);
    }

    /** @param list<array{command: string, source: string, languages: list<string>, calls: string}> $scripts */
    private static function isCalled(string $command, array $scripts): bool
    {
        return array_intersect_key(self::calls($command), self::calls(implode("\n", array_column($scripts, 'calls')))) !== [];
    }

    private function nodeManager(string $directory): string
    {
        foreach (array_unique([$directory, '.']) as $place) {
            $named = $this->json($place, 'package.json')['packageManager'] ?? null;
            if (is_string($named) && preg_match('~\A(npm|pnpm|yarn|bun)@~', $named, $match) === 1) {
                return $match[1];
            }
            // Where several stand side by side, npm's is the one that belongs to no other tool.
            foreach (array_reverse(self::NODE_LOCKS) as $lock => $manager) {
                if ($this->has($place, $lock)) {
                    return $manager;
                }
            }
        }

        return 'npm';
    }

    private function pythonPrefix(string $directory): string
    {
        foreach (array_unique([$directory, '.']) as $place) {
            foreach (self::PYTHON_LOCKS as $lock => $prefix) {
                if ($this->has($place, $lock)) {
                    return $prefix;
                }
            }
        }

        return '';
    }

    /**
     * @param list<string> $languages
     *
     * @return array{command: string, source: string, languages: list<string>}
     */
    private function check(string $directory, string $command, string $source, array $languages): array
    {
        return [
            'command' => ($directory === '.' ? '' : 'cd ' . self::argument((str_starts_with($directory, '-') ? './' : '') . $directory) . ' && ') . $command,
            'source' => $directory === '.' || str_starts_with($source, 'analyzer ') ? $source : $directory . '/' . $source,
            'languages' => $languages,
        ];
    }

    /**
     * The analyzer's call as a person would type it. Where its program is installed differs between checkouts, so the
     * package manager finds it.
     */
    private function commandLine(Analyzer $analyzer): string
    {
        $command = $analyzer->command;
        $prefix = '';
        if ($analyzer->source === Analyzer::DETECTED) {
            $command = array_values(preg_grep(self::FOR_AGENT_LOOP, $command, PREG_GREP_INVERT) ?: []);
            $program = basename($command[0]);
            $prefix = match (true) {
                str_contains($command[0], 'node_modules/') => self::NODE_PROGRAMS[$this->nodeManager($analyzer->directory)],
                in_array($program, ['ruff', 'mypy'], true) => $this->pythonPrefix($analyzer->directory),
                default => null,
            };
            $command[0] = $prefix === null ? $command[0] : $program;
        }

        return $prefix . implode(' ', array_map(self::argument(...), $command));
    }

    private static function argument(string $argument): string
    {
        return preg_match('~\A[\w./=:,@%+-]+\z~', $argument) === 1 ? $argument : "'" . str_replace("'", "'\\''", $argument) . "'";
    }

    /** @param list<string> $files */
    private function manifest(string $directory, array $files, ?string $holds): ?string
    {
        foreach ($files as $file) {
            if ($this->has($directory, $file) && ($holds === null || $file === 'pytest.ini' || preg_match($holds, $this->read($directory, $file)) === 1)) {
                return $file;
            }
        }

        return null;
    }

    /** @return array<string, mixed> empty for a file that is missing or holds something else */
    private function json(string $directory, string $file): array
    {
        $decoded = $this->has($directory, $file) ? json_decode($this->read($directory, $file), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function read(string $directory, string $file): string
    {
        return (string) file_get_contents($this->path($directory, $file), false, null, 0, self::MAX_MANIFEST_BYTES);
    }

    /** A link may leave the project, and what stands there is not its declaration. */
    private function has(string $directory, string $file): bool
    {
        return is_file($this->path($directory, $file)) && !is_link($this->path($directory, $file));
    }

    private function path(string $directory, string $file): string
    {
        return rtrim($this->rootPath, '/') . ($directory === '.' ? '' : '/' . $directory) . '/' . $file;
    }
}
