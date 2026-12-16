<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

/**
 * Names the two ends of a copy from a tracker into a repository in one comparable form.
 *
 * @internal
 */
final readonly class IssueTransfer
{
    /** A whole system, or one GitHub repository. */
    public const string SOURCE_PATTERN = '~^(?:[a-z][a-z0-9_-]*|github:(?!\.{1,2}/)[\w.-]+/(?!\.{1,2}$)[\w.-]+)$~D';

    /** `host/path` or `host:port/path`, without a scheme, user, query or `.git`. */
    public const string DESTINATION_PATTERN = '~^[a-z0-9.-]+(?::\d+)?(?:/(?!\.{1,2}(?:/|$))[^\s/?#@:\\\\]+)+(?<!\.git)$~D';

    private const array DEFAULT_PORTS = ['http' => '80', 'https' => '443', 'ssh' => '22', 'git' => '9418'];

    /** The repository a GitHub issue key belongs to, as `owner/repo` in lower case, or null for another key. */
    public static function gitHubRepository(string $system, string $key): ?string
    {
        return $system === 'github' && preg_match('~^([\w.-]+/[\w.-]+)#\d+$~D', $key, $matches) === 1 ? strtolower($matches[1]) : null;
    }

    /** @param list<string> $listed */
    public static function sourceIsListed(string $system, string $key, array $listed): bool
    {
        if (in_array($system, $listed, true)) {
            return true;
        }
        $repository = self::gitHubRepository($system, $key);

        return $repository !== null && in_array('github:' . $repository, array_map(strtolower(...), $listed), true);
    }

    /**
     * A Git remote address as `host/path`, or null when it has no such form (a local path, another transport). Without
     * user, password, default port and `.git`. GitHub's other names and upper case are folded, so each way to write a
     * github.com address reads as github.com.
     */
    public static function destination(string $address): ?string
    {
        if (preg_match('~^(https?|ssh|git)://(?:[^/]*@)?([^/@:]+)(?::(\d+))?/(.+)$~Di', $address, $matches) === 1) {
            [, $scheme, $host, $port, $path] = $matches;
            $port = $port === self::DEFAULT_PORTS[strtolower($scheme)] ? '' : $port;
        } elseif (!str_contains($address, '://') && preg_match('~^(?:[^/:]*@)?([^/@:]+):(?!:)(.+)$~D', $address, $matches) === 1) {
            [$host, $port, $path] = [$matches[1], '', $matches[2]];
        } else {
            return null;
        }
        $host = rtrim(strtolower($host), '.');
        if (in_array($host, ['github.com', 'www.github.com', 'ssh.github.com'], true)) {
            [$host, $port, $path] = ['github.com', '', strtolower($path)];
        }
        $path = trim($path, '/');
        $path = str_ends_with($path, '.git') ? substr($path, 0, -4) : $path;
        $destination = $host . ($port === '' ? '' : ':' . $port) . '/' . $path;

        return preg_match(self::DESTINATION_PATTERN, $destination) === 1 ? $destination : null;
    }

    /** The `owner/repo` of a destination on github.com, or null for another host. */
    public static function gitHubDestination(string $destination): ?string
    {
        return str_starts_with($destination, 'github.com/') ? substr($destination, strlen('github.com/')) : null;
    }
}
