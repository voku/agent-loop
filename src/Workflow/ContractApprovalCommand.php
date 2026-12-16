<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * The one shape of a generated `workflow approve` command. Every generator (lifecycle next action, `workflow plan`,
 * decision card, delegated refusal) builds it here, so CLI, web and chat hosts bind an approval to the same content:
 * `--contract-sha256` carries TaskContract::contentSha256() of the Contract that was shown. It is left out only when the
 * caller does not know that content, and the approval then binds the revision number alone.
 */
final class ContractApprovalCommand
{
    /** @return list<string> The arguments after the `agent-loop` executable. */
    public static function arguments(string $taskId, string $revision, ?string $contractSha256, bool $delegated = false): array
    {
        return [
            'workflow',
            'approve',
            $taskId,
            '--revision',
            $revision,
            ...($delegated ? ['--delegated', '--by', '<actor>'] : ['--by', '<named-actor>']),
            ...($contractSha256 === null ? [] : ['--contract-sha256', $contractSha256]),
        ];
    }

    public static function render(string $taskId, string $revision, ?string $contractSha256, bool $delegated = false): string
    {
        return 'agent-loop ' . implode(' ', self::arguments($taskId, $revision, $contractSha256, $delegated));
    }

    /** The digest a lifecycle Contract reference carries, or null when it carries none or a malformed one. */
    public static function contractSha256(mixed $digest): ?string
    {
        return is_string($digest) && preg_match('/\Asha256:[a-f0-9]{64}\z/D', $digest) === 1 ? $digest : null;
    }
}
