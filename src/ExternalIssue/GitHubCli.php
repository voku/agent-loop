<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use RuntimeException;
use voku\AgentLoop\Process\CommandProcessRunner;

/**
 * One read through `gh api`. GitHub decides what the caller's own login may see; no token passes through here.
 *
 * @internal
 */
final readonly class GitHubCli
{
    private const int TIMEOUT_SECONDS = 60;

    /** @param non-empty-list<string> $command the GitHub CLI invocation; tests replace it */
    public function __construct(
        private array $command = ['gh'],
        private CommandProcessRunner $processes = new CommandProcessRunner(),
    ) {
    }

    /** @param string|null $hostname the server to ask, or null for the one gh uses by default */
    public function get(string $endpoint, ?string $hostname = null): TrackerFields
    {
        try {
            $result = @$this->processes->run(
                [...$this->command, 'api', ...($hostname === null ? [] : ['--hostname', $hostname]), '--method', 'GET', '-H', 'Accept: application/vnd.github.full+json', $endpoint],
                (string) getcwd(),
                self::TIMEOUT_SECONDS,
            );
        } catch (RuntimeException $exception) {
            throw new TrackerRequestFailed('Could not run the GitHub CLI "gh"; install it and log in with "gh auth login".', previous: $exception);
        }
        if ($result->exitCode !== 0) {
            $status = preg_match('/\(HTTP (\d{3})\)/', $result->stderr, $matches) === 1 ? (int) $matches[1] : null;

            throw new TrackerRequestFailed(sprintf('gh api %s failed: %s', $endpoint, trim(mb_strcut(mb_scrub($result->stderr, 'UTF-8'), 0, 300, 'UTF-8'))), $status);
        }

        return TrackerFields::fromJson($result->stdout, 'gh api ' . $endpoint);
    }
}
