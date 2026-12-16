<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use Throwable;
use voku\AgentKanban\Cli\ArgvParser;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\ExternalIssue\ExternalIssuePersistencePolicy;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\ProjectLayout;

/**
 * The project's decision whether `agent-loop board` may keep what it read from a tracker (voku/agent-kanban#89):
 * `external_issues` in the project's init.json. Reading an issue never implies it. Whatever cannot be established
 * refuses, and a refusal names a remote by its name and host only, because its address may contain a credential.
 */
final class ProjectIssuePersistencePolicy implements ExternalIssuePersistencePolicy
{
    /** The file types agent-kanban keeps from a tracker. */
    private const array ATTACHMENT_TYPES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'doc', 'xls', 'ppt', 'msg', 'txt', 'log', 'csv', 'json', 'xml', 'md', 'yml', 'yaml', 'sql', 'diff', 'patch', 'eml'];

    private const string SETTING = 'external_issues.persistence in ' . ProjectLayout::CONFIG_RELATIVE;

    /** @var array{persistence: 'none'|'local'|'tracked', tracked_sources: list<string>, tracked_destinations: list<string>, invalid: ?string}|null */
    private ?array $settings = null;

    /** @var array<string, string|list<string>> board root => why nothing may be copied there, or its public GitHub repositories */
    private array $destinations = [];

    /** @var array<string, 'public'|'private'|null> null: could not be established */
    private array $visibilities = [];

    /** @param list<string> $boardArguments the board command's arguments; its --config names the card directories */
    public function __construct(
        private readonly string $rootPath,
        private readonly array $boardArguments = [],
        private readonly GitHubCli $gitHub = new GitHubCli(),
    ) {
    }

    public function localCopyRefusal(string $system, string $key, string $path): ?string
    {
        $persistence = $this->settings()['persistence'];
        if (GitWorkTree::staysUntracked(self::writtenPaths($path), outsideOnly: $persistence === 'none')) {
            return null;
        }

        return $persistence === 'none'
            ? sprintf('A file from %s may not be kept inside a Git work tree: %s. Write it outside every work tree to look at it, or allow ignored paths with "local".', $system, $this->current())
            : sprintf('A file from %s may only be kept where Git ignores it or outside every Git work tree, and that could not be confirmed for this path (%s).', $system, $this->current());
    }

    public function trackedCopyRefusal(string $system, string $key, string $boardRoot): ?string
    {
        $settings = $this->settings();
        if ($settings['persistence'] !== 'tracked') {
            return sprintf('Text from %s may not be copied into card files: %s, and only "tracked" allows it.', $system, $this->current());
        }
        $repository = IssueTransfer::gitHubRepository($system, $key);
        if (!IssueTransfer::sourceIsListed($system, $key, $settings['tracked_sources'])) {
            return sprintf('Text from %s may not be copied into card files: the source is not listed in external_issues.tracked_sources in %s.', $repository === null ? $system : 'github:' . $repository, ProjectLayout::CONFIG_RELATIVE);
        }

        $publicDestinations = $this->destinations[$boardRoot] ??= $this->inspectDestinations($boardRoot, $settings['tracked_destinations']);
        if (is_string($publicDestinations)) {
            return $publicDestinations;
        }
        if ($publicDestinations !== [] && ($repository === null || !$this->isPublicSource($repository))) {
            return sprintf('Text from %s may not be copied into card files: %s is public, and external_issues.tracked_destinations allows a public repository only for issues of a public GitHub repository.', $system, $publicDestinations[0]);
        }

        return null;
    }

    /**
     * Every address the board's repository can be fetched from or pushed to must be listed; github.com is also asked
     * who can read the repository.
     *
     * @param list<string> $listed
     *
     * @return string|list<string> why nothing may be copied there, or the destinations that are public
     */
    private function inspectDestinations(string $boardRoot, array $listed): string|array
    {
        $refusal = static fn (string $why): string => sprintf('Issue text may not be copied into card files: %s. external_issues.tracked_destinations in %s must list every remote of the board\'s repository as host/path.', $why, ProjectLayout::CONFIG_RELATIVE);

        $where = static fn (string $directory): string => InitConfigLoader::untrustedValue($directory);
        try {
            $repositories = $this->repositoryDirectories($boardRoot);
        } catch (Throwable) {
            return $refusal('the board configuration could not be read, so its card directories are unknown');
        }
        $remotes = [];
        foreach ($repositories as $directory) {
            $addresses = GitWorkTree::remoteAddresses($directory);
            if ($addresses === null || $addresses === []) {
                return $refusal($addresses === null ? 'Git did not describe the repository at "' . $where($directory) . '" (run "git remote -v" there; a direct address in a branch setting needs Git 2.31)' : 'the repository at "' . $where($directory) . '" has no remote, so its readers are unknown');
            }
            foreach ($addresses as $address) {
                $remotes[] = [...$address, 'directory' => $where($directory)];
            }
        }

        $listed = array_map(static fn (string $entry): string => IssueTransfer::destination('https://' . $entry) ?? $entry, $listed);
        $public = [];
        foreach ($remotes as $remote) {
            $name = InitConfigLoader::untrustedValue($remote['name']);
            $destination = IssueTransfer::destination($remote['address']);
            if ($destination === null) {
                return $refusal(sprintf('the address of remote "%s" of the repository at "%s" has no host/path form', $name, $remote['directory']));
            }
            if (!in_array($destination, $listed, true)) {
                return $refusal(sprintf('remote "%s" on %s is not listed (repository at "%s"; the path must match exactly)', $name, explode('/', $destination)[0], $remote['directory']));
            }
            $repository = IssueTransfer::gitHubDestination($destination);
            if ($repository === null) {
                continue;
            }
            $visibility = $this->visibility($repository, 'github.com');
            if ($visibility === null) {
                return $refusal(sprintf('GitHub did not say who can read remote "%s" (is "gh" installed and logged in?)', $name));
            }
            if ($visibility === 'public') {
                $public[] = $destination;
            }
        }

        return $public;
    }

    /**
     * The files one question is about. A card's private copies are asked about by the card's name; their text goes to
     * `<card>.json` and the attachments below `<card>/`, with names only the tracker knows. One name of each accepted
     * type shows whether an ignore rule makes an exception for it.
     *
     * @return non-empty-list<string>
     */
    private static function writtenPaths(string $path): array
    {
        if (CardId::tryFromString(basename($path)) === null) {
            return [$path];
        }

        return [$path, $path . '.json', $path . '/attachment', ...array_map(static fn (string $type): string => $path . '/attachment.' . $type, self::ATTACHMENT_TYPES)];
    }

    /**
     * The repositories that hold the board root and the card directories of every configured board.
     *
     * @return non-empty-list<string>
     */
    private function repositoryDirectories(string $boardRoot): array
    {
        $directories = [$boardRoot];
        $config = ArgvParser::stringOption(ArgvParser::parse($this->boardArguments), 'config');
        foreach ((new BoardContextResolver())->resolveAll($boardRoot, configOption: $config) as $context) {
            foreach ([$context->config->cardDirectory, $context->config->legacyCardDirectory, $context->repository->resolveCardDirectory()] as $cardDirectory) {
                // One that does not exist yet is created in the repository that holds its nearest parent.
                $directory = $boardRoot . '/' . ($cardDirectory ?? '');
                while (!file_exists($directory) && strlen($directory) > strlen($boardRoot)) {
                    $directory = dirname($directory);
                }
                $directories[] = $directory;
            }
        }

        return array_values(array_unique(array_map(static fn (string $directory): string => GitWorkTree::repositoryDirectory($directory) ?? $directory, $directories)));
    }

    /** The issue was read from gh's default server, which may be another one than github.com. */
    private function isPublicSource(string $repository): bool
    {
        return $this->visibility($repository, null) === 'public';
    }

    /** @return 'public'|'private'|null */
    private function visibility(string $repository, ?string $hostname): ?string
    {
        $cacheKey = ($hostname ?? '') . '/' . $repository;
        if (array_key_exists($cacheKey, $this->visibilities)) {
            return $this->visibilities[$cacheKey];
        }
        try {
            $answer = $this->gitHub->get('repos/' . $repository, $hostname);
            $onGitHub = str_starts_with($answer->text('html_url'), 'https://github.com/');
            $visibility = match (true) {
                !$onGitHub => null,
                $answer->text('visibility') === 'public' && !$answer->flag('private') => 'public',
                $answer->flag('private') => 'private',
                default => null,
            };
        } catch (TrackerRequestFailed) {
            $visibility = null;
        }

        return $this->visibilities[$cacheKey] = $visibility;
    }

    private function current(): string
    {
        $settings = $this->settings();

        return sprintf('%s is "%s"', self::SETTING, $settings['persistence'])
            . ($settings['invalid'] === null ? '' : ', because the configuration is invalid (' . $settings['invalid'] . ')');
    }

    /** @return array{persistence: 'none'|'local'|'tracked', tracked_sources: list<string>, tracked_destinations: list<string>, invalid: ?string} */
    private function settings(): array
    {
        if ($this->settings === null) {
            $config = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
            $invalid = array_filter($config['warnings'], static fn (string $warning): bool => InitConfigLoader::isUnreadableWarning($warning)
                || str_starts_with($warning, InitConfigLoader::EXTERNAL_ISSUES_WARNING_PREFIX));
            $this->settings = [...$config['external_issues'], 'invalid' => $invalid === [] ? null : str_replace('[WARN] setup config: ', '', implode('; ', $invalid))];
        }

        return $this->settings;
    }
}
