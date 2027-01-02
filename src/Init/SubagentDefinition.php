<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;

final readonly class SubagentDefinition
{
    /** @var list<string> */
    private const array LOCAL_PATH_PATTERNS = [
        '/\/home\/[^\/\s]+\/\.codex\//',
        '/\/home\/[^\/\s]+\/\.gemini\//',
        '/\/home\/[^\/\s]+\/\.claude\//',
        '/\/home\/[^\/\s]+\/\.opencode\//',
        '/\/home\/[^\/\s]+\/\.config\/opencode\//',
        '/\/home\/[^\/\s]+\/\.agents\//',
        '/\/home\/[^\/\s]+\/\.cursor\//',
        '/\/Users\/[^\/\s]+\/\.codex\//',
        '/\/Users\/[^\/\s]+\/\.gemini\//',
        '/\/Users\/[^\/\s]+\/\.claude\//',
        '/\/Users\/[^\/\s]+\/\.opencode\//',
        '/\/Users\/[^\/\s]+\/\.config\/opencode\//',
        '/\/Users\/[^\/\s]+\/\.agents\//',
        '/\/Users\/[^\/\s]+\/\.cursor\//',
        '/~\/\.codex\//',
        '/~\/\.gemini\//',
        '/~\/\.claude\//',
        '/~\/\.opencode\//',
        '/~\/\.config\/opencode\//',
        '/~\/\.agents\//',
        '/~\/\.cursor\//',
    ];

    private const string MUTATION_READ_ONLY = 'read-only';

    private const string MUTATION_WRITE = 'write';

    /**
     * The tools a read-only role has on Claude Code: reading, searching, a shell for reproduction and
     * agent-loop commands, and skills. It selects tools and so keeps every other tool schema out of the
     * role's context. Bash stays, so it is no read-only guarantee.
     *
     * @var list<string>
     */
    private const array CLAUDE_READ_ONLY_TOOLS = ['Read', 'Grep', 'Glob', 'Bash', 'Skill'];

    private function __construct(
        private string $name,
        private string $description,
        private string $body,
        private ?string $mutation,
    ) {
    }

    public static function fromCanonicalFile(string $filePath): self
    {
        $content = self::readFile($filePath);
        $parsed = self::parseContent($filePath, $content);

        return new self(
            $parsed['frontmatter']['name'],
            $parsed['frontmatter']['description'],
            $parsed['body'],
            $parsed['frontmatter']['mutation'] ?? null,
        );
    }

    public function description(): string
    {
        return $this->description;
    }

    /** @return list<string> */
    public static function validationErrors(string $filePath): array
    {
        $errors = [];
        if (!is_file($filePath)) {
            return ['Subagent file not found'];
        }

        if (!is_readable($filePath)) {
            return ['Subagent file is not readable'];
        }

        $content = file_get_contents($filePath);
        if (!is_string($content) || trim($content) === '') {
            return ['Subagent file is empty'];
        }

        try {
            $parsed = self::parseContent($filePath, $content);
        } catch (InvalidArgumentException $exception) {
            return [$exception->getMessage()];
        }

        foreach (preg_split('/(*BSR_ANYCRLF)\R/', $content) ?: [] as $index => $line) {
            foreach (self::LOCAL_PATH_PATTERNS as $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $errors[] = 'local client path reference found on line ' . ($index + 1) . '; use repo-relative paths instead';

                    break;
                }
            }
        }

        if (trim($parsed['body']) === '') {
            $errors[] = 'Subagent body is empty';
        }

        return $errors;
    }

    public function renderForClient(string $client): string
    {
        if ($client === 'codex') {
            $lines = [
                'name = ' . self::tomlString($this->name),
                'description = ' . self::tomlString($this->description),
            ];
            if ($this->mutation === self::MUTATION_READ_ONLY) {
                $lines[] = 'sandbox_mode = "read-only"';
            }
            $lines[] = 'developer_instructions = ' . self::tomlString(ltrim($this->body));

            return implode("\n", $lines);
        }

        $frontmatter = $client === 'opencode'
            ? ['description' => $this->description, 'mode' => 'subagent']
            : ['name' => $this->name, 'description' => $this->description];

        $cursorReadOnly = false;
        $claudeToolList = false;
        if (in_array($client, ['gemini', 'antigravity'], true)) {
            $frontmatter['kind'] = 'local';
            $frontmatter['max_turns'] = '12';
            $frontmatter['temperature'] = '0.2';
        } elseif ($client === 'cursor') {
            $cursorReadOnly = $this->mutation === self::MUTATION_READ_ONLY;
        } elseif ($client === 'claude') {
            $claudeToolList = $this->mutation === self::MUTATION_READ_ONLY;
        } elseif (!in_array($client, ['opencode', 'copilot'], true)) {
            throw new InvalidArgumentException('Unsupported subagent sync target: ' . $client);
        }

        $lines = ['---'];
        foreach ($frontmatter as $key => $value) {
            if (is_numeric($value)) {
                $lines[] = $key . ': ' . $value;

                continue;
            }

            $escaped = str_replace('"', '\"', $value);
            $lines[] = $key . ': "' . $escaped . '"';
        }
        if ($cursorReadOnly) {
            $lines[] = 'readonly: true';
        }
        if ($claudeToolList) {
            $lines[] = 'tools: ' . implode(', ', self::CLAUDE_READ_ONLY_TOOLS);
        }
        $lines[] = '---';
        $lines[] = '';
        $lines[] = ltrim($this->body);

        return implode("\n", $lines);
    }

    private static function tomlString(string $value): string
    {
        return json_encode(
            $value,
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
        );
    }

    private static function readFile(string $filePath): string
    {
        if (!is_readable($filePath)) {
            throw new InvalidArgumentException('Subagent file is not readable: ' . $filePath);
        }

        $content = file_get_contents($filePath);
        if (!is_string($content) || trim($content) === '') {
            throw new InvalidArgumentException('Subagent file is empty: ' . $filePath);
        }

        return $content;
    }

    /**
     * @return array{frontmatter: array{name: string, description: string, mutation?: 'read-only'|'write'}, body: string}
     */
    private static function parseContent(string $filePath, string $content): array
    {
        $normalizedContent = str_replace(["\r\n", "\r"], "\n", $content);
        if (!str_starts_with($normalizedContent, "---\n")) {
            throw new InvalidArgumentException('No YAML frontmatter found');
        }

        if (preg_match('/^---\n(.*?)\n---\n?(.*)$/s', $normalizedContent, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid frontmatter format');
        }

        $frontmatter = self::parseFrontmatter($matches[1]);
        $name = $frontmatter['name'] ?? null;
        $description = $frontmatter['description'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new InvalidArgumentException("Missing or invalid 'name' in frontmatter");
        }

        $expectedName = basename($filePath);
        if (str_ends_with($expectedName, '.agent.md')) {
            $expectedName = substr($expectedName, 0, -strlen('.agent.md'));
        } elseif (str_ends_with($expectedName, '.md')) {
            $expectedName = substr($expectedName, 0, -strlen('.md'));
        }

        if ($name !== $expectedName) {
            throw new InvalidArgumentException("Subagent name '{$name}' must match filename stem '{$expectedName}'");
        }

        if (!is_string($description) || trim($description) === '') {
            throw new InvalidArgumentException("Missing or invalid 'description' in frontmatter");
        }

        $mutation = $frontmatter['mutation'] ?? null;
        if ($mutation !== null && !in_array($mutation, [self::MUTATION_READ_ONLY, self::MUTATION_WRITE], true)) {
            throw new InvalidArgumentException("Invalid 'mutation' in frontmatter; expected read-only or write");
        }

        $parsedFrontmatter = [
            'name' => $name,
            'description' => $description,
        ];
        if ($mutation !== null) {
            $parsedFrontmatter['mutation'] = $mutation;
        }

        return [
            'frontmatter' => $parsedFrontmatter,
            'body' => $matches[2],
        ];
    }

    /** @return array<string, string> */
    private static function parseFrontmatter(string $frontmatterBlock): array
    {
        $parsed = [];
        foreach (preg_split('/(*BSR_ANYCRLF)\R/', $frontmatterBlock) ?: [] as $line) {
            $trimmedLine = trim($line);
            if ($trimmedLine === '') {
                continue;
            }

            $parts = explode(':', $trimmedLine, 2);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException('Invalid YAML in frontmatter');
            }

            $key = trim($parts[0]);
            $value = trim($parts[1]);
            if ($key === '') {
                throw new InvalidArgumentException('Invalid YAML in frontmatter');
            }

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            $parsed[$key] = str_replace('\"', '"', $value);
        }

        return $parsed;
    }
}
