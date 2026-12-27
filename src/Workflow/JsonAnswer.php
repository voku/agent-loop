<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * The JSON answer of `enter`, `finish`, `quick`, `workflow plan` and `workflow status`: the next step, the problems,
 * the decision brief and one word per owner. An agent reads every answer, so the paths, digests and revisions behind
 * those words and the card behind the brief come only with `--details`, which adds them and takes nothing away.
 */
final class JsonAnswer
{
    public const string DETAILS = '--details';

    private const array OPEN_GATE = [
        'gate' => true,
        'reason' => true,
        'validation_failed' => true,
        'repair_action' => true,
        'recall_outcome_draft' => true,
        'host_work' => true,
        'learning_disposition' => true,
    ];

    /**
     * @param array<array-key, mixed> $payload the full answer
     * @param list<string> $args the command's own arguments
     * @return array<array-key, mixed>
     */
    public static function project(array $payload, array $args): array
    {
        $details = self::detailed($args);
        $manifest = $payload['manifest'] ?? null;
        $answer = [];
        foreach ($payload as $key => $value) {
            if ($key === 'manifest' && !$details) {
                continue;
            }
            if ($key === 'context' && !$details) {
                // As in text output: the context waits until the pending decision is answered.
                if (is_array($value) && ($payload['next_action_kind'] ?? null) !== 'decision_required') {
                    $answer[$key] = array_filter(
                        array_intersect_key($value, ['lines' => true, 'omitted' => true, 'skipped' => true]),
                        static fn (mixed $part): bool => $part !== [],
                    );
                }
                continue;
            }
            if ($key === 'human_decision' && !$details && is_array($value) && is_array($value['brief'] ?? null)) {
                // The brief is what the owner reads; its blocks and the card say the same again. A card that could not
                // be built stays visible as null.
                unset($value['brief']['blocks'], $value['brief']['human']['blocks'], $value['brief']['human']['lines']);
                if (is_array($value['card'] ?? null)) {
                    unset($value['card']);
                }
            }
            $answer[$key] = $value;
            if ($key === 'task_id' && is_array($manifest)) {
                $answer += self::summary($manifest);
            }
        }

        return $answer;
    }

    /** @param list<string> $args */
    public static function detailed(array $args): bool
    {
        return in_array(self::DETAILS, $args, true);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param list<string> $args
     */
    public static function encode(array $payload, array $args): string
    {
        return json_encode(
            self::project($payload, $args),
            (self::detailed($args) ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /**
     * @param array<array-key, mixed> $manifest
     * @return array<string, mixed>
     */
    private static function summary(array $manifest): array
    {
        $references = array_filter(is_array($manifest['references'] ?? null) ? $manifest['references'] : [], is_array(...));
        $summary = [
            'run_id' => $manifest['run_id'] ?? null,
            'state' => $manifest['state'] ?? null,
            'states' => array_map(static fn (array $reference): mixed => $reference['state'] ?? null, $references),
        ];
        $changeRequest = TaskContract::changeRequest($references['contract'] ?? []);
        if ($changeRequest !== null) {
            $summary['change_request'] = $changeRequest;
        }
        $verification = $references['verification'] ?? [];
        unset($references['verification']);
        // What the open close gate asks for: the review observations to decide on, the residue to fix, the prepared draft.
        $open = ($verification['state'] ?? null) === 'passed' ? [] : array_filter(
            array_intersect_key($verification, self::OPEN_GATE),
            static fn (mixed $fact): bool => $fact !== null && $fact !== false && $fact !== [],
        );
        if ($open !== []) {
            $summary['verification'] = $open;
        }
        $reasons = array_filter(array_map(static fn (array $reference): mixed => $reference['reason'] ?? null, $references), is_string(...));
        if ($reasons !== []) {
            $summary['reasons'] = $reasons;
        }
        if (is_array($manifest['disagreements'] ?? null) && $manifest['disagreements'] !== []) {
            $summary['disagreements'] = $manifest['disagreements'];
        }

        return $summary;
    }
}
