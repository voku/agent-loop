<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation;

use UnexpectedValueException;
use voku\AgentLoop\PackageResources;

/**
 * Human-facing text in one language. A catalog is a file <language>.php that returns
 * an array from English source text to its translation; English is the source
 * language and has no file. A message missing from a catalog renders in English.
 * Presentation only: decisions, commands and machine-readable tokens are never translated.
 */
final readonly class MessageCatalog
{
    public const string SOURCE_LANGUAGE = 'en';

    /**
     * @param string $language the language this catalog renders
     * @param array<string, string> $messages
     */
    private function __construct(public string $language, private array $messages)
    {
    }

    /**
     * The catalog for the exact tag, else for its primary subtag, else English.
     *
     * @param string|null $directory a host's own catalog directory; null for agent-loop's
     */
    public static function forLanguage(string $tag, ?string $directory = null): self
    {
        $directory ??= PackageResources::i18nRoot();
        $tag = strtolower($tag);
        foreach (array_unique([$tag, explode('-', $tag)[0]]) as $candidate) {
            if ($candidate === self::SOURCE_LANGUAGE) {
                break;
            }
            // Only a language tag names a file; anything else falls back to English.
            if (preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/', $candidate) !== 1) {
                continue;
            }
            $file = $directory . '/' . $candidate . '.php';
            if (is_file($file)) {
                return new self($candidate, self::load($file));
            }
        }

        return new self(self::SOURCE_LANGUAGE, []);
    }

    /**
     * The translation of an English source text, or that text when the catalog has none.
     * A context tells apart one English text that needs two translations; its catalog key
     * is the context, "\x04" and the text, as in gettext.
     */
    public function text(string $english, ?string $context = null): string
    {
        return $this->messages[$context === null ? $english : $context . "\x04" . $english] ?? $english;
    }

    /** @return array<string, string> */
    private static function load(string $file): array
    {
        $messages = require $file;
        if (!is_array($messages)) {
            throw new UnexpectedValueException('Message catalog ' . $file . ' must return an array.');
        }
        $catalog = [];
        foreach ($messages as $english => $translation) {
            if (!is_string($english) || !is_string($translation)) {
                throw new UnexpectedValueException('Message catalog ' . $file . ' must map English text to translated text.');
            }
            $catalog[$english] = $translation;
        }

        return $catalog;
    }
}
