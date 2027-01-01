<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

use InvalidArgumentException;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\ProjectLayout;

/**
 * The analyzers of a project: the ones init.json names, else every tool the project has set up itself. A project usually
 * has several languages, so a tool of one never hides the tool of another.
 *
 * A tool counts as set up when its own configuration file is there. Its program comes from the project where the language
 * installs it there, and a missing one is reported, because "not installed" is not "no problems".
 */
final readonly class ProjectAnalyzers
{
    /**
     * One row per tool: the files that show it is set up, what a shared file must hold for it, the program with the
     * directories that may hold it, its arguments, and how its output reads. '' stands for the PATH.
     *
     * @var array<string, array{files: list<string>, holds?: string, in: list<string>, command: non-empty-list<string>, format: AnalyzerFormat}>
     */
    private const array TOOLS = [
        'eslint' => ['files' => ['eslint.config.js', 'eslint.config.mjs', 'eslint.config.cjs', 'eslint.config.ts', 'eslint.config.mts', 'eslint.config.cts', '.eslintrc', '.eslintrc.js', '.eslintrc.cjs', '.eslintrc.json', '.eslintrc.yml', '.eslintrc.yaml'], 'in' => self::NODE, 'command' => ['eslint', '.', '--format', 'json'], 'format' => AnalyzerFormat::EslintJson],
        'stylelint' => ['files' => ['stylelint.config.js', 'stylelint.config.mjs', 'stylelint.config.cjs', 'stylelint.config.ts', '.stylelintrc', '.stylelintrc.js', '.stylelintrc.mjs', '.stylelintrc.cjs', '.stylelintrc.json', '.stylelintrc.yml', '.stylelintrc.yaml'], 'in' => self::NODE, 'command' => ['stylelint', '**/*.{css,scss}', '--allow-empty-input', '--formatter', 'json'], 'format' => AnalyzerFormat::EslintJson],
        'html-validate' => ['files' => ['.htmlvalidate.json', '.htmlvalidate.js', '.htmlvalidate.cjs', '.htmlvalidate.mjs'], 'in' => self::NODE, 'command' => ['html-validate', '--formatter', 'json', '.'], 'format' => AnalyzerFormat::EslintJson],
        'ruff' => ['files' => ['ruff.toml', '.ruff.toml', 'pyproject.toml'], 'holds' => '~^\[tool\.ruff[\].]~m', 'in' => self::PYTHON, 'command' => ['ruff', 'check', '--no-fix', '--output-format=concise', '.'], 'format' => AnalyzerFormat::Lines],
        'mypy' => ['files' => ['mypy.ini', '.mypy.ini', 'pyproject.toml', 'setup.cfg'], 'holds' => '~^\[(?:tool\.)?mypy\]~m', 'in' => self::PYTHON, 'command' => ['mypy', '--no-pretty', '.'], 'format' => AnalyzerFormat::Lines],
        'go-vet' => ['files' => ['go.mod'], 'in' => [''], 'command' => ['go', 'vet', './...'], 'format' => AnalyzerFormat::Lines],
        'golangci-lint' => ['files' => ['.golangci.yml', '.golangci.yaml', '.golangci.toml', '.golangci.json'], 'in' => [''], 'command' => ['golangci-lint', 'run', '--fix=false'], 'format' => AnalyzerFormat::Lines],
        'cargo' => ['files' => ['Cargo.toml'], 'in' => [''], 'command' => ['cargo', 'check', '--all-targets', '--message-format=short'], 'format' => AnalyzerFormat::Lines],
        'blood' => ['files' => ['workspace.blood', 'package.blood'], 'in' => [''], 'command' => ['blood', 'check', '--all-errors', '--format=compact'], 'format' => AnalyzerFormat::Lines],
    ];
    private const array NODE = ['node_modules/.bin/'];
    private const array PYTHON = ['.venv/bin/', 'venv/bin/', ''];

    /** Directories that hold what others wrote or what a build made. */
    public const array NOT_OURS = ['vendor', 'node_modules', 'dist', 'build', 'target', 'var'];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param string $workspace the checkout whose files show the tools; the setting is the project's
     *
     * @return list<Analyzer>
     */
    public function in(string $workspace): array
    {
        $config = (new InitConfigLoader($this->rootPath))->load(ProjectLayout::CONFIG_RELATIVE);
        $configured = $config['analyzers'];
        $unreadable = array_filter($config['warnings'], static fn (string $warning): bool => InitConfigLoader::isUnreadableWarning($warning) || ($configured === null && str_contains($warning, 'analyzers')));
        if ($configured === null || $unreadable !== []) {
            throw new InvalidArgumentException(implode(' ', $unreadable));
        }

        return $configured === [] ? self::detected($workspace) : array_map(static fn (array $setting): Analyzer => new Analyzer(
            $setting['name'],
            $setting['command'],
            $setting['directory'] ?? '.',
            AnalyzerFormat::from($setting['format'] ?? AnalyzerFormat::Lines->value),
            Analyzer::CONFIGURED,
        ), $configured);
    }

    /** @return non-empty-list<string> where a project may have its tools: `.` and the directories right below it */
    public static function directories(string $workspace): array
    {
        $directories = ['.'];
        foreach (scandir($workspace) ?: [] as $name) {
            // A name that is not UTF-8 cannot stand in the JSON of a report.
            if ($name[0] !== '.' && preg_match('//u', $name) === 1 && !in_array($name, self::NOT_OURS, true) && is_dir($workspace . '/' . $name) && !is_link($workspace . '/' . $name)) {
                $directories[] = $name;
            }
        }

        return $directories;
    }

    /** @return list<Analyzer> */
    private static function detected(string $workspace): array
    {
        $directories = self::directories($workspace);
        $found = [];
        foreach (['phpstan', 'tsc', ...array_keys(self::TOOLS), 'slop-scan', 'slop-scan-php'] as $tool) {
            foreach ($directories as $directory) {
                $analyzer = self::detect($tool, $workspace, $directory);
                if ($analyzer === null) {
                    continue;
                }
                $found[] = $analyzer;
                // Set up for the whole project: its own configuration says what belongs to it. A Go module ends where the
                // next one begins.
                if ($directory === '.' && $tool !== 'go-vet') {
                    break;
                }
            }
        }

        return $found;
    }

    private static function detect(string $tool, string $workspace, string $directory): ?Analyzer
    {
        $path = $directory === '.' ? $workspace : $workspace . '/' . $directory;
        $name = $directory === '.' ? $tool : strtolower($directory) . '/' . $tool;
        if ($tool === 'phpstan') {
            return PhpStanCommand::detect($path, $name, $directory);
        }
        if ($tool === 'tsc') {
            return self::typeScript($workspace, $path, $name, $directory);
        }
        if ($tool === 'slop-scan' || $tool === 'slop-scan-php') {
            return self::slopScan($tool, $workspace, $path, $name, $directory);
        }
        $row = self::TOOLS[$tool];
        $files = array_filter($row['files'], static fn (string $file): bool => is_file($path . '/' . $file)
            && (!in_array($file, ['pyproject.toml', 'setup.cfg'], true) || !isset($row['holds']) || preg_match($row['holds'], (string) file_get_contents($path . '/' . $file)) === 1));

        if ($files === []) {
            return null;
        }
        $config = (string) file_get_contents($path . '/' . reset($files));
        $command = $row['command'];
        if ($tool === 'eslint' && str_starts_with(reset($files), '.eslintrc')) {
            array_push($command, '--ext', self::eslintExtensions($path, $config));
        }

        return new Analyzer($name, self::command($workspace, $path, $row['in'], $command), $directory, $row['format'], Analyzer::DETECTED, $tool === 'stylelint' && preg_match('~\bfix["\']?\s*:\s*true\b~', $config) === 1
            ? 'The Stylelint configuration has "fix", so a run would change files, and no option turns that off. Take it out, or name the command in "analyzers" of .agent-loop/init.json.'
            : null);
    }

    /** With an old configuration ESLint reads only `.js`, unless the call names more, as the scripts of the project do. */
    private static function eslintExtensions(string $path, string $config): string
    {
        $package = is_file($path . '/package.json') ? (string) file_get_contents($path . '/package.json') : '';
        if (preg_match('~\beslint\b[^"]*\s--ext[ =]([\w.,]+)~', $package, $match) === 1) {
            return $match[1];
        }

        return '.js,.cjs,.mjs,.jsx' . (str_contains($config, 'typescript') ? ',.ts,.cts,.mts,.tsx' : '') . (str_contains($config, 'vue') ? ',.vue' : '');
    }

    private static function typeScript(string $workspace, string $path, string $name, string $directory): ?Analyzer
    {
        if (!is_file($path . '/tsconfig.json')) {
            return null;
        }
        // With project references the file itself often names no source at all, and tsc finds nothing to say.
        $references = preg_match('~"references"\s*:~', (string) file_get_contents($path . '/tsconfig.json')) === 1;

        return new Analyzer($name, self::command($workspace, $path, self::NODE, ['tsc', '--noEmit', '--pretty', 'false']), $directory, AnalyzerFormat::Lines, Analyzer::DETECTED, $references
            ? 'tsconfig.json uses project references, so agent-loop cannot tell which call checks all files. Name the command in "analyzers" of .agent-loop/init.json.'
            : null);
    }

    /**
     * Two programs of one name: one reads PHP, one JavaScript and TypeScript. Both have a `slop-scan.config.json`, but do not
     * know each other's settings, so that file alone does not say whose it is.
     */
    private static function slopScan(string $tool, string $workspace, string $path, string $name, string $directory): ?Analyzer
    {
        $arguments = ['scan', '.', '--lint'];
        $json = is_file($path . '/slop-scan.config.json');
        $installed = array_filter(['tools/slop-scan/slop-scan.php', 'vendor/bin/slop-scan.php'], static fn (string $program): bool => $json && is_file($path . '/' . $program));
        if ($tool === 'slop-scan-php') {
            // Without the option it leaves its cache in the project. It renames a new file to the path it is given, which as
            // root replaces /dev/null itself; below a device there is no place for one.
            return $installed === [] ? null : new Analyzer($name, ['php', reset($installed), ...$arguments, '--cache-file=/dev/null/none'], $directory, AnalyzerFormat::Lines, Analyzer::DETECTED, onlyAdvises: true);
        }
        $own = array_filter(['ts', 'js', 'mjs', 'cjs'], static fn (string $end): bool => is_file($path . '/slop-scan.config.' . $end));
        $required = is_file($path . '/package.json') && str_contains((string) file_get_contents($path . '/package.json'), '"slop-scan"');

        return $own === [] && (!$json || $installed !== [] || !$required)
            ? null
            : new Analyzer($name, self::command($workspace, $path, self::NODE, ['slop-scan', ...$arguments]), $directory, AnalyzerFormat::Lines, Analyzer::DETECTED, onlyAdvises: true);
    }

    /**
     * @param list<string> $places
     * @param non-empty-list<string> $command
     *
     * @return non-empty-list<string>
     */
    private static function command(string $workspace, string $path, array $places, array $command): array
    {
        foreach ($places as $place) {
            if ($place !== '' && is_file($path . '/' . $place . $command[0])) {
                return [$place . $command[0], ...array_slice($command, 1)];
            }
            // The package manager of Node puts the programs of a workspace into the directory above.
            if ($places === self::NODE && $path !== $workspace && is_file($workspace . '/' . $place . $command[0])) {
                return ['../' . $place . $command[0], ...array_slice($command, 1)];
            }
        }

        return end($places) === '' ? $command : [$places[0] . $command[0], ...array_slice($command, 1)];
    }
}
