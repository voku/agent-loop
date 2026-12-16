<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use voku\AgentLoop\ExternalIssue\TrackerHttp;
use voku\AgentLoop\ExternalIssue\TrackerRequestFailed;

/** Answers from a list and records every request. */
final class RecordingTrackerHttp implements TrackerHttp
{
    /** @var list<array{url: string, allowed: list<string>, authorization: string|null, body: string|null}> */
    public array $requests = [];

    /** @param array<string, string|int> $answers URL => body, or an HTTP error status */
    public function __construct(private readonly array $answers)
    {
    }

    public function read(string $url, array $allowedPrefixes, int $maxBytes, ?string $authorization = null, ?string $jsonBody = null): string
    {
        $this->requests[] = ['url' => $url, 'allowed' => $allowedPrefixes, 'authorization' => $authorization, 'body' => $jsonBody];
        $answer = $this->answers[$url] ?? 404;

        return is_int($answer) ? throw new TrackerRequestFailed('HTTP ' . $answer, $answer) : $answer;
    }
}
