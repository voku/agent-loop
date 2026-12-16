<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

/** Reads one URL from a tracker. */
interface TrackerHttp
{
    /**
     * Follows redirects only to URLs that start with one of `$allowedPrefixes`, and sends `$authorization` only to the
     * origin of `$url`. Error messages name no query string, because signed links carry their secret there.
     *
     * @param non-empty-list<string> $allowedPrefixes URL prefixes up to and including a `/`
     * @param string|null            $jsonBody        sent with POST when given
     *
     * @throws TrackerRequestFailed for any answer but 200, and for more than `$maxBytes`
     */
    public function read(string $url, array $allowedPrefixes, int $maxBytes, ?string $authorization = null, ?string $jsonBody = null): string;
}
