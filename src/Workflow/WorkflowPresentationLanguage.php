<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;

/**
 * Language for human-facing decision text, from the most specific source: the host
 * session's language, the developer's `.agent-loop/init.local.json` for this project,
 * the user's default language for every project, then the project's prompting.language
 * (#1868, decision 10). The project setting, recorded decisions and machine-readable
 * tokens stay unchanged. Presentation only.
 */
final readonly class WorkflowPresentationLanguage
{
    public const string SOURCE_HOST_SESSION = 'host_session';
    public const string SOURCE_LOCAL = 'local_config';
    public const string SOURCE_USER_DEFAULT = 'user_default';
    public const string SOURCE_PROJECT = 'project';

    private function __construct(public string $language, public string $source)
    {
    }

    public static function resolve(string $rootPath): self
    {
        $binding = null;
        try {
            $binding = HostSessionBinding::fromEnvironment();
            $language = $binding->preference()?->language;
            if ($language !== null) {
                return new self($language, self::SOURCE_HOST_SESSION);
            }
        } catch (Throwable) {
            // An unreadable host preference cannot change presentation; the other sources apply.
        }

        $loader = new InitConfigLoader($rootPath);
        $project = $loader->load((new ProjectLayout($rootPath))->configPath())['prompting'];
        $local = $loader->localOverrides($project)['overridden']['prompting.language'] ?? null;
        if ($local !== null) {
            return new self($local, self::SOURCE_LOCAL);
        }

        try {
            // The user's own default follows them into every project; this project's local file still wins.
            $default = $binding?->directory === null ? null : (new InteractionPreferenceStore($binding->directory))->defaultLanguage();
            if ($default !== null) {
                return new self($default, self::SOURCE_USER_DEFAULT);
            }
        } catch (Throwable) {
            // An unreadable default cannot change presentation; the project setting applies.
        }

        return new self($project['language'], self::SOURCE_PROJECT);
    }

    /** Same tag grammar as init config's prompting.language, lower-cased. */
    public static function normalize(string $tag): string
    {
        if (strlen($tag) > 35 || preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $tag) !== 1) {
            throw new InvalidArgumentException('Language must be a BCP 47 language tag such as de-DE or en.');
        }

        return strtolower($tag);
    }

    /** Owner text in the requested language where a catalog exists for it, else in English. */
    public function catalog(): MessageCatalog
    {
        return MessageCatalog::forLanguage($this->language);
    }

    /** The language owner text is actually rendered in: the requested one, or English without a catalog for it. */
    public function rendered(): string
    {
        return $this->catalog()->language;
    }
}
