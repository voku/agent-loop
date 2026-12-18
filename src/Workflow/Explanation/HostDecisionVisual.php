<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use Throwable;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;

/** Project the exact decision already selected by enter/finish, without re-reading lifecycle state. */
final readonly class HostDecisionVisual
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param array<string, mixed> $decision
     * @return array{human_decision: array<string, mixed>, decision_visual: array<string, mixed>}
     */
    public function project(string $taskId, array $decision, bool $requested): array
    {
        $store = new DecisionExplanationStore($this->rootPath);
        $saved = $this->currentDocument($store, $taskId, $decision);
        $approval = ($decision['type'] ?? null) === 'contract_approval';
        $result = ['human_decision' => $decision, 'decision_visual' => ['status' => 'unavailable']];
        if ($saved !== null && $approval) {
            // Preserve the established current-document binding even if offline rendering is unavailable.
            $result['human_decision'] = self::referenced($decision, $saved, $saved->digest());
        }

        try {
            $config = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
            $policy = HumanExplanationPolicy::from($config['interaction']['human_explanations']);
            // Until the agent saved one, a Contract approval asks it for an explanation with a before/after diagram,
            // unless the project turned explanations off. Asking writes nothing and changes no choice.
            $missing = $approval && $saved === null && $policy !== HumanExplanationPolicy::NEVER ? ['agent_explanation' => [
                'status' => 'missing',
                'diagram' => 'before_after',
                'command' => ['agent-loop', 'workflow', 'explain', $taskId, '--template'],
            ]] : [];
            // A saved explanation of this exact decision is shown without being asked for: the agent wrote it for
            // this question, so the host gets its page to link instead of an offer to generate the card view.
            if (!$requested && $saved === null && $policy !== HumanExplanationPolicy::ALWAYS) {
                $result['decision_visual'] = [
                    'status' => 'not_generated',
                    'interactive' => $policy->interactiveBehavior(),
                    'unattended' => $policy->unattendedBehavior(),
                    'command' => ['agent-loop', 'workflow', 'explain', $taskId, '--card'],
                ] + $missing;

                return $result;
            }

            $document = $saved ?? DecisionExplanation::fromJson(DecisionCardSnapshot::document($taskId, $decision));
            $binding = DecisionBinding::resolve($document->decision, $decision);
            if (!$binding->isCurrent() || $binding->cardView() === null) {
                return $result;
            }
            $reference = $store->archive($taskId, $document);
            // A saved explanation stays the decision's reference when its archive copy cannot be written: the page
            // and the handoff keep the binding they had before the page was rendered.
            $digest = $reference->digest ?? $saved?->digest();
            $html = DecisionExplanationHtmlRenderer::fromPackageResources()->render(
                $taskId,
                $document,
                $binding->withReference($digest),
                null,
                $saved === null,
            );
            $path = $store->writePage($taskId, $html);
            $result['decision_visual'] = [
                'status' => 'ready',
                'source' => $saved === null ? 'card' : 'saved',
                'path' => PathResolver::relativeTo($this->rootPath, $path),
                'subject_digest' => $binding->pendingSubjectDigest(),
                'explanation_digest' => $document->digest(),
                'reference_status' => $reference->status,
            ] + $missing;
            $result['human_decision'] = self::referenced($decision, $document, $digest);
        } catch (Throwable) {
            // An optional view can never replace the decision, block a choice or change the exit status.
        }

        return $result;
    }

    /** @param array<string, mixed> $decision */
    private function currentDocument(DecisionExplanationStore $store, string $taskId, array $decision): ?DecisionExplanation
    {
        try {
            $saved = $store->find($taskId);
            if ($saved !== null && DecisionBinding::resolve($saved->decision, $decision)->isCurrent()) {
                return $saved;
            }
        } catch (Throwable) {
            // A damaged saved document cannot supply the basis of a new presentation.
        }

        return null;
    }

    /**
     * @param array<string, mixed> $decision
     * @return array<string, mixed>
     */
    private static function referenced(array $decision, DecisionExplanation $document, ?string $digest): array
    {
        if ($digest === null || ($decision['type'] ?? null) !== 'contract_approval') {
            return $decision;
        }
        $binding = DecisionBinding::resolve($document->decision, $decision);
        $result = $binding->withReference($digest)->pending ?? $decision;
        $result['explanation_digest'] = $digest;

        return $result;
    }
}
