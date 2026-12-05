<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/**
 * Asks a host's external issue provider at most once and replays its answer, or its failure, afterwards (#1478).
 * One command that runs several finish steps (finish with existing Finding ids) asks the provider once.
 *
 * @internal
 */
final class AnswerOnceExternalIssueProvider implements ExternalIssueProvider
{
    private string|Throwable|null $systemName = null;

    /** @var array<string, list<ExternalIssueRecord>|Throwable> */
    private array $answers = [];

    public function __construct(private readonly ExternalIssueProvider $provider)
    {
    }

    /** The host's provider class, which failure messages name instead of this wrapper. */
    public function providerClass(): string
    {
        return $this->provider::class;
    }

    public function systemName(): string
    {
        if ($this->systemName === null) {
            try {
                $this->systemName = $this->provider->systemName();
            } catch (Throwable $exception) {
                $this->systemName = $exception;
            }
        }
        if ($this->systemName instanceof Throwable) {
            throw $this->systemName;
        }

        return $this->systemName;
    }

    public function fetchActiveIssues(string $query): array
    {
        if (!array_key_exists($query, $this->answers)) {
            try {
                $this->answers[$query] = $this->provider->fetchActiveIssues($query);
            } catch (Throwable $exception) {
                $this->answers[$query] = $exception;
            }
        }
        $answer = $this->answers[$query];
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
