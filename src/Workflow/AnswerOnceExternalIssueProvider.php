<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatusLookup;

/**
 * Asks a host's external issue provider at most once and replays its answer, or its failure, afterwards (#1478).
 * One command that runs several finish steps (finish with existing Finding ids) asks the provider once.
 * Build it with {@see self::wrap()}, which keeps a provider's ExternalIssueStatusLookup capability (#1479).
 *
 * @internal
 */
class AnswerOnceExternalIssueProvider implements ExternalIssueProvider
{
    private string|Throwable|null $systemName = null;

    /** @var array<string, list<ExternalIssueRecord>|Throwable> */
    private array $answers = [];

    final protected function __construct(protected readonly ExternalIssueProvider $provider)
    {
    }

    public static function wrap(ExternalIssueProvider $provider): self
    {
        return $provider instanceof ExternalIssueStatusLookup
            ? new AnswerOnceExternalIssueStatusProvider($provider)
            : new self($provider);
    }

    /** The host's provider class, which failure messages name instead of this wrapper. */
    final public function providerClass(): string
    {
        return $this->provider::class;
    }

    final public function systemName(): string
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

    final public function fetchActiveIssues(string $query): array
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
