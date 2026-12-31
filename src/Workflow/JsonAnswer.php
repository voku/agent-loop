<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * The JSON answer of `enter`, `finish`, `quick`, `workflow plan` and `workflow status`: the next step, the problems,
 * the decision and one word per owner. An agent pays for every byte it reads, so an answer says nothing twice: the
 * paths, digests and revisions behind those words, the decision card and the brief's other renderings come only with
 * `--details`.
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
            if ($key === 'human_decision' && !$details && is_array($value)) {
                $value = self::decision($value);
            }
            $answer[$key] = $value;
            if ($key === 'task_id' && is_array($manifest)) {
                $answer += self::summary($manifest);
            }
        }

        return $answer;
    }

    /**
     * The decision with its brief as one text: the one a person reads where the brief has such a text. A card that
     * could not be built stays visible as null, and its brief then has only the lines.
     *
     * @param array<array-key, mixed> $decision
     * @return array<array-key, mixed>
     */
    private static function decision(array $decision): array
    {
        $brief = $decision['brief'] ?? null;
        if (!is_array($brief)) {
            return $decision;
        }
        $human = $brief['human'] ?? null;
        if (is_array($human) && is_string($human['markdown'] ?? null)) {
            $brief['markdown'] = $human['markdown'];
        }
        unset($brief['blocks'], $brief['human'], $brief['render'], $brief['width']);
        if (is_string($brief['markdown'] ?? null)) {
            unset($brief['lines']);
        }
        $decision['brief'] = $brief;
        if (is_array($decision['card'] ?? null)) {
            unset($decision['card']);
        }

        return $decision;
    }

    /**
     * `workflow status --all` lists every task, so a pending decision is only its question there. It is not enough to
     * ask from: `workflow status <task-id>` has the rest.
     *
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    public static function overview(array $view): array
    {
        $groups = is_array($view['groups'] ?? null) ? $view['groups'] : [];
        foreach ($groups as $group => $entries) {
            foreach (is_array($entries) ? $entries : [] as $index => $entry) {
                $decision = is_array($entry) ? $entry['human_decision'] ?? null : null;
                if (is_array($decision)) {
                    $brief = is_array($decision['brief'] ?? null) ? $decision['brief'] : [];
                    $entry['human_decision'] = [
                        'type' => $decision['type'] ?? null,
                        'brief' => ['question' => $brief['question'] ?? null],
                    ];
                    $groups[$group][$index] = $entry;
                }
            }
        }

        return ['groups' => $groups] + $view;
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
