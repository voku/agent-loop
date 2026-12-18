<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRequest;

/**
 * The Recall recipe for wording a Contract's acceptance criteria, offered where `enter` asks for a plan (#1868).
 *
 * Recall owns the recipe text. Loop names the recipe and renders it through the typed catalog, as
 * `workflow interview` does for `developer-interview`. The recipe guides wording and holds no authority.
 */
final class AcceptanceCriteriaPrompt
{
    public const string RECIPE = 'acceptance-criteria';

    /**
     * A request the catalog refuses is reported under `error` with no content.
     *
     * @return array{owner: string, recipe: string, authority: string, level: int|null, content: string|null, template_sha256: string|null, error: string|null}
     */
    public static function project(): array
    {
        // A bundled catalog that cannot load is a broken install; it fails the command like any other owner error.
        $preview = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest(self::RECIPE));

        return [
            'owner' => 'agent-recall-compiler',
            'recipe' => self::RECIPE,
            'authority' => 'none',
            'level' => $preview->level,
            'content' => $preview->content,
            'template_sha256' => $preview->templateSha256,
            'error' => $preview->validation->valid ? null : implode('; ', $preview->validation->errors),
        ];
    }
}
