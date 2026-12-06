<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatusLookup;

/**
 * The answer-once wrapper for a provider that also answers status lookups (#1479): each key is asked at most
 * once per command, and its answer or failure is replayed afterwards.
 *
 * @internal
 */
final class AnswerOnceExternalIssueStatusProvider extends AnswerOnceExternalIssueProvider implements ExternalIssueStatusLookup
{
    /** @var array<string, ExternalIssueStatus|Throwable> */
    private array $statuses = [];

    public function issueStatus(string $key): ExternalIssueStatus
    {
        if (!array_key_exists($key, $this->statuses)) {
            try {
                /** @var ExternalIssueStatusLookup $lookup checked by AnswerOnceExternalIssueProvider::wrap() */
                $lookup = $this->provider;
                $this->statuses[$key] = $lookup->issueStatus($key);
            } catch (Throwable $exception) {
                $this->statuses[$key] = $exception;
            }
        }
        $answer = $this->statuses[$key];
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
