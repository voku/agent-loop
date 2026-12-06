<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\ExternalIssue\DriftKind;
use voku\AgentKanban\ExternalIssue\ExternalIssueComparator;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;

/**
 * Task validity against an external tracker (#1478), only when the embedding host hands `enter`/`finish`
 * an agent-kanban {@see ExternalIssueProvider}. agent-kanban stores no provider configuration and has no
 * network dependency, so without an injected provider this check never runs and nothing is fetched.
 *
 * The comparison is agent-kanban's own: {@see ExternalIssueComparator} decides whether the linked active
 * card's issue is {@see DriftKind::NoLongerActiveRemotely}. Loop only turns that owner fact into a
 * disagreement that routes to a human decision.
 */
final readonly class RemoteTaskIssueCheck
{
    public function __construct(
        private string $rootPath,
        private ExternalIssueProvider $provider,
        private string $query = '',
    ) {
    }

    /**
     * @return array{code: string, owner: string, message: string}|null
     */
    public function disagreement(RunManifest $manifest): ?array
    {
        // Only an active linked card of a task Loop still governs; a closed or retired task is not asked again.
        if (($manifest->references['board']['state'] ?? null) !== 'linked'
            || ($manifest->references['contract']['state'] ?? 'missing') === 'missing'
            || in_array($manifest->state, ['complete', 'retired'], true)) {
            return null;
        }

        try {
            $cardId = CardId::fromString($manifest->taskId);
            $card = null;
            $config = null;
            foreach ((new BoardContextResolver())->resolveAll((new ProjectLayout($this->rootPath))->boardRoot()) as $context) {
                if ($context->config->projectPrefix === $cardId->prefix && $context->repository->exists($cardId)) {
                    $card = $context->repository->load($cardId);
                    $config = $context->config;
                    break;
                }
            }
            if ($card === null || $config === null) {
                return null;
            }
            $drift = (new ExternalIssueComparator())->compare(
                CardCollection::fromArray([$card]),
                $this->provider->fetchActiveIssues($this->query),
                $config,
                $this->provider->systemName(),
            );
        } catch (Throwable $exception) {
            // Fail closed: a provider the host configured but that cannot answer is no evidence the issue is active.
            return [
                'code' => 'board.external_issue_unavailable',
                'owner' => 'agent-kanban',
                'message' => sprintf(
                    'The external issue provider could not confirm that the issue of card %s is still active: %s',
                    $manifest->taskId,
                    $exception->getMessage(),
                ),
            ];
        }

        foreach ($drift->entries as $entry) {
            if ($entry->kind === DriftKind::NoLongerActiveRemotely && $entry->cardId === $card->id->toString()) {
                return [
                    'code' => RunManifestProjector::TASK_ISSUE_INACTIVE_REMOTELY,
                    'owner' => 'agent-kanban',
                    'message' => sprintf(
                        'The %s issue %s of board card %s is no longer active remotely, while agent-loop still holds a '
                        . 'Contract or open Run for it. Loop does not continue it silently. A human decides whether the '
                        . 'work is still wanted: continue once the issue is active again, or give the work up on the record '
                        . '(agent-loop workflow retire %s).',
                        $this->provider->systemName(),
                        $entry->externalKey,
                        $manifest->taskId,
                        $manifest->taskId,
                    ),
                ];
            }
        }

        return null;
    }
}
