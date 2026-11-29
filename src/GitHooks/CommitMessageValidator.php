<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * Validates a commit message against the repository's convention.
 *
 * The rules are always the same shape - a header that matches a pattern, no
 * unreplaced template markers, a required section that actually says something,
 * and a nudge when that section is short and vague. The pattern, the section name,
 * and the wording come from `.agent-loop/githooks.json`, so a project changes its
 * convention without touching a hook script.
 *
 * Every rule reads the message Git will *store*, never the file the hook is handed.
 * At `commit-msg` time that file still carries Git's own comment block, the
 * `commit.template` this package installs, and whatever blank lines the editor left.
 * Judging the raw file made the template's own `WHY: [FILL]` guide line trip the
 * rule that guide exists to explain - an unfixable commit, because the offending
 * text is not something the committer typed - and made a message that merely started
 * one blank line too low report an empty header.
 *
 * What Git will store is not something this class is allowed to guess: whether
 * commentary survives, and what commentary even is, come from `commit.cleanup` and
 * `core.commentString`. {@see GitCommitCleanup} owns that question.
 */
final readonly class CommitMessageValidator
{
    private GitCommitCleanup $cleanup;

    public function __construct(private GitHookConfig $config, ?GitCommitCleanup $cleanup = null)
    {
        $this->cleanup = $cleanup ?? GitCommitCleanup::forMode('strip');
    }

    /**
     * @return list<string> violations, empty when the message is acceptable
     */
    public function validate(string $message): array
    {
        return $this->verdict($message)->violations;
    }

    /**
     * The same rules as {@see validate()}, with the rule that refused the message as a typed kind.
     *
     * Only the required-section rules yield {@see CommitMessageVerdictKind::REASON_MISSING}; the header
     * and forbidden-pattern rules yield {@see CommitMessageVerdictKind::OTHER_REJECTION}.
     */
    public function verdict(string $message): CommitMessageVerdict
    {
        $section = $this->config->requiredSection;
        $lines = $this->cleanup->committedLines($message);
        $header = trim((string) ($lines[0] ?? ''));

        if ($header === '') {
            return CommitMessageVerdict::otherRejection($section, $this->withHint('Empty commit header.'));
        }

        if ($this->config->headerPattern !== '' && preg_match($this->config->headerPattern, $header) !== 1) {
            return CommitMessageVerdict::otherRejection($section, $this->withHint('Invalid commit header: ' . $header));
        }

        $committedMessage = implode("\n", $lines);
        $violations = [];
        foreach ($this->config->forbiddenPatterns as $forbidden) {
            if (preg_match($forbidden['pattern'], $committedMessage) === 1) {
                $violations[] = $forbidden['message'];
            }
        }
        if ($violations !== []) {
            return CommitMessageVerdict::otherRejection($section, $violations);
        }

        if ($section === null || $this->isTrivial($header)) {
            return CommitMessageVerdict::accepted($section);
        }

        $body = $this->bodyLines($lines);
        if ($body === []) {
            return CommitMessageVerdict::reasonMissing($section, ['Missing commit body: a non-trivial commit needs a ' . $section . ' section.']);
        }

        $sectionContent = $this->sectionContent($body, $section);
        if ($sectionContent === null) {
            return CommitMessageVerdict::reasonMissing($section, [
                'No ' . $section . ' section found.',
                'Add what broke, which constraint forced this, the problem behind the ticket, the trade-off, or the revert impact.',
            ]);
        }

        if ($sectionContent === []) {
            return CommitMessageVerdict::reasonMissing($section, [$section . ' section is empty: add at least one concrete reason.']);
        }

        $reasons = array_values(array_filter(
            $sectionContent,
            fn (string $line): bool => !$this->isReferenceOnly($line),
        ));
        if ($reasons === []) {
            return CommitMessageVerdict::reasonMissing($section, [
                $section . ' section holds only references or trailers (Refs: #1184, Co-Authored-By: ..., a ticket or a link).',
                'A bare ticket is not a reason: state what broke or why the change was wanted, or ask the developer.',
            ]);
        }

        $vague = $this->vagueSectionViolations($reasons, $section);

        return $vague === []
            ? CommitMessageVerdict::accepted($section)
            : CommitMessageVerdict::reasonMissing($section, $vague);
    }

    private function isTrivial(string $header): bool
    {
        $trivialPattern = $this->config->trivialHeaderPattern;

        return $trivialPattern !== null && preg_match($trivialPattern, $header) === 1;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function bodyLines(array $lines): array
    {
        $body = [];
        foreach (array_slice($lines, 1) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $body[] = $trimmed;
        }

        return $body;
    }

    /**
     * Every line of every occurrence of the section, so a later `WHY:` with a reason still counts.
     *
     * The section ends at a declared header of the commit template (`section_headers`, `EVIDENCE` by
     * default) or at a bare all-caps `KEY:` line. Any other `Key: value` line is part of the reason:
     * `CI: failed on main because ...` explains a change, it does not open a section.
     *
     * @param list<string> $body
     * @return list<string>|null null when the section is absent, otherwise its content lines
     */
    private function sectionContent(array $body, string $section): ?array
    {
        $sectionPattern = '/^' . preg_quote($section, '/') . ':/i';
        $content = [];
        $found = false;
        $insideSection = false;

        foreach ($body as $line) {
            if (preg_match($sectionPattern, $line) === 1) {
                $found = true;
                $insideSection = true;
                $inline = trim((string) preg_replace($sectionPattern, '', $line));
                if ($inline !== '') {
                    $content[] = $inline;
                }

                continue;
            }

            if ($this->isSectionHeader($line)) {
                $insideSection = false;

                continue;
            }

            if ($insideSection) {
                $content[] = $line;
            }
        }

        if (!$found) {
            return null;
        }

        return array_values(array_filter(
            $content,
            static fn (string $line): bool => trim(str_replace(['-', '*', '•'], '', $line)) !== '',
        ));
    }

    private function isSectionHeader(string $line): bool
    {
        if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*):(.*)$/', $line, $match) !== 1) {
            return false;
        }

        foreach ($this->config->sectionHeaders as $header) {
            // Case-sensitive: `EVIDENCE:` is a header, `Evidence: logs show ...` is a sentence.
            if ($header === $match[1]) {
                return true;
            }
        }

        // `NOTES:` alone on its line is a header; `CI: failed ...` is a sentence.
        return trim($match[2]) === '' && preg_match('/^[A-Z][A-Z0-9_-]*$/', $match[1]) === 1;
    }

    /**
     * A line that only points somewhere - a Git trailer, a ticket, a link, a commit id, an identity -
     * and gives no reason of its own. Purely structural: it cannot tell a true reason from an invented one.
     */
    private function isReferenceOnly(string $line): bool
    {
        // Only a UTF-8 line can be judged by the patterns below; any other line is the committer's own words.
        if (preg_match('//u', $line) !== 1) {
            return false;
        }

        $value = trim((string) preg_replace('/^[-*•]\s*/u', '', trim($line)));
        // A trailer key, but not the scheme of a bare link (`https://...`).
        $key = preg_match('~^([A-Za-z][A-Za-z0-9-]*):(?!//)~', $value, $keyMatch) === 1 ? $keyMatch[1] : null;
        if ($key !== null) {
            $value = trim(substr($value, strlen($key) + 1));
        }
        if ($value === '') {
            return true;
        }

        // An identity trailer names a person, never a reason: `Signed-off-by: ...`, `Reported-by: Jane Doe`,
        // `Co-Authored-By: A <a@x>, B <b@x>`. Without a key, only a value shaped like `Name <mail>` is one.
        if ($key !== null && preg_match('/-by$/i', $key) === 1) {
            return true;
        }
        if (preg_match('/^[^<>:]*<[^<>\s]+@[^<>\s]+>$/', $value) === 1) {
            return true;
        }

        // Keys that only point somewhere or carry an id never hold a reason, whatever follows them:
        // `Refs: GitHookConfig`, `See-also: ...`, `Change-Id: I8473b9...`, `Claude-Session: <uuid>`.
        // Other keys keep their value as a possible reason (`Fixes: the tokenizer crash ...`).
        if ($key !== null && preg_match('/^(?:refs?|references?|see-also|change-id|claude-session)$/i', $key) === 1) {
            return true;
        }

        // Strong references: `issue 1184`, `PR 77`, `commit 0123abcd`, links, `#1184`, `owner/repo#12`,
        // `GH-1184` and commit ids. Only next to one of them are words like `Fixes` or `see` filler.
        $remaining = (string) preg_replace([
            '~\b(?:issues?|pr|pull\s+requests?|tickets?|bugs?)\s+#?\d+\b~i',
            '~\bcommits?\s+(?=[0-9a-f]*\d)[0-9a-f]{7,40}\b~i',
            '~\b[a-z][a-z0-9+.-]*://\S+~i',
            '~(?:[\w.-]+/[\w.-]+)?#\d+\b~',
            '~\bgh-\d+\b~i',
            '~\b(?=[0-9a-f]*\d)[0-9a-f]{7,40}\b~i',
        ], ' ', $value, -1, $strongReferences);
        if ($key !== null && preg_match('/^(?:fix(?:es|ed)?|close[sd]?|resolve[sd]?)$/i', $key) === 1) {
            // After a reference verb, a bare number, a merge request (`!12`), a short commit id and the
            // kernel-style quoted subject (`0123abcd ("fix: ...")`) are references too.
            $remaining = (string) preg_replace(
                ['~\("[^"]*"\)~', '~(?:[\w.-]+/[\w.-]+)?!\d+\b~', '~\b(?=[0-9a-f]*\d)[0-9a-f]{4,6}\b~i', '~\b\d+\b~'],
                ' ',
                $remaining,
                -1,
                $verbReferences,
            );
            $strongReferences += $verbReferences;
        }
        if ($strongReferences > 0) {
            $remaining = (string) preg_replace(
                '/\b(?:refs?|references?|fix(?:es|ed)?|close[sd]?|resolve[sd]?|see|also|related|to|part|of|issue|ticket|pr|pull|request|commit|and)\b/i',
                ' ',
                $remaining,
            );
        }

        // A ticket-shaped token (`TICKET-42`) is a reference when nothing else is left, but it is
        // not strong enough to turn `Fix UTF-8` or `Fix CVE-2024-1234` into filler.
        $remaining = (string) preg_replace('~\b[A-Z][A-Z0-9]*-\d+\b~', ' ', $remaining, -1, $ticketReferences);
        if ($strongReferences + $ticketReferences === 0) {
            return false; // nothing reference-shaped: `Regression: v0.20.108` is the committer's own words
        }

        return preg_match('/\p{L}{2,}/u', $remaining) !== 1;
    }

    /**
     * @param list<string> $sectionContent
     * @return list<string>
     */
    private function vagueSectionViolations(array $sectionContent, string $section): array
    {
        if ($this->config->vaguePhrases === []) {
            return [];
        }

        $text = strtolower(implode("\n", $sectionContent));
        if (str_word_count($text) >= $this->config->vagueWordThreshold) {
            return [];
        }

        foreach ($this->config->vaguePhrases as $phrase) {
            if (preg_match('/\b' . preg_quote(strtolower($phrase), '/') . '\b/', $text) === 1) {
                return [
                    $section . ' section is brief and vague ("' . $phrase . '").',
                    'Name the metric, the failure, the problem behind the ticket, or the risk instead.',
                ];
            }
        }

        return [];
    }

    /**
     * @return non-empty-list<string>
     */
    private function withHint(string $violation): array
    {
        $violations = [$violation];
        if ($this->config->headerHint !== '') {
            $violations[] = 'Required header: ' . $this->config->headerHint;
        }

        return $violations;
    }
}
