<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;

/**
 * A change of the project config that an approval without a human does not cover
 * ({@see ContractApprovalPolicy::unapprovedConfigChange()}), as facts for the human who decides about it.
 *
 * A commit and the working tree can hold different versions. Each of them has a view of its own, so that a harmless
 * edit never hides what a commit brought in.
 */
final readonly class ProjectConfigChange
{
    /** @var array<string, string> what a view says, by its `shows`; %s is its command or, for a link, the target */
    private const array SHOWS = [
        'change' => 'Show it: %s',
        'same_as_base' => 'The file is again as in the commit the task started from; at the approval it was different. It holds now: %s',
        'base_missing' => 'The commit the task started from is not available. The file holds now: %s',
        'same_as_commit' => 'The file is again as in the current commit; at the approval it was different. It holds now: %s',
        'deleted' => 'The file is deleted. The current commit holds: %s',
        'link' => 'The file is a link to %s: look at that file, too.',
        'not_in_commit' => 'Git cannot show it: the current commit does not have the file.',
    ];

    /**
     * @param string|null $checkout the worktree of an isolated Run or an observed workspace; null for the owner checkout
     * @param bool $newWorktree whether a new revision starts in another worktree than this one
     * @param bool $editedBefore whether the file already differed from the compared commit at the approval, so that a
     *        comparison can show more than the change
     * @param list<array{place: 'commit'|'working_tree', shows: key-of<self::SHOWS>, command: string|null, link: string|null}> $views
     */
    public function __construct(
        public bool $inWorkingTree,
        public bool $inCommit,
        public ?string $checkout,
        public bool $newWorktree,
        public bool $editedBefore,
        public array $views,
    ) {
    }

    /**
     * What HEAD holds, compared with the Contract base commit. $atBase and $committed are content digests, or null for
     * no file.
     *
     * @param string|null $checkout as in the constructor
     * @return array{place: 'commit', shows: key-of<self::SHOWS>, command: string|null, link: null}
     */
    public static function inCommit(string $rootPath, ?string $checkout, ?string $baseCommit, ?string $atBase, ?string $committed): array
    {
        $baseKnown = $baseCommit !== null && GitWorkTree::resolveCommit($checkout ?? $rootPath, $baseCommit) !== null;
        $shows = match (true) {
            $baseKnown && $committed !== $atBase => 'change',
            $committed === null => 'not_in_commit',
            $baseKnown => 'same_as_base',
            default => 'base_missing',
        };

        return ['place' => 'commit', 'shows' => $shows, 'command' => match ($shows) {
            'change' => self::git($checkout, 'diff --text ' . $baseCommit . ' HEAD -- ' . ProjectLayout::CONFIG_RELATIVE),
            'not_in_commit' => null,
            default => self::git($checkout, 'show HEAD:./' . ProjectLayout::CONFIG_RELATIVE),
        }, 'link' => null];
    }

    /**
     * What the working tree holds, compared with HEAD. The command reads the file itself, not what the index says: a
     * file that was removed from the index or marked as skipped would otherwise look deleted or unchanged.
     *
     * @param string|null $checkout as in the constructor
     * @param string|null $link the target when the file is a link; then the content behind it counts, not a diff of the link
     * @return array{place: 'working_tree', shows: key-of<self::SHOWS>, command: string|null, link: string|null}
     */
    public static function inWorkingTree(?string $checkout, ?string $link, ?string $onDisk, ?string $committed): array
    {
        $shows = match (true) {
            $link !== null => 'link',
            $committed === null => 'not_in_commit',
            $onDisk === null => 'deleted',
            $onDisk === $committed => 'same_as_commit',
            default => 'change',
        };

        return ['place' => 'working_tree', 'shows' => $shows, 'command' => match ($shows) {
            'change' => self::git($checkout, sprintf('diff --text HEAD:./%1$s %1$s', ProjectLayout::CONFIG_RELATIVE)),
            'deleted', 'same_as_commit' => self::git($checkout, 'show HEAD:./' . ProjectLayout::CONFIG_RELATIVE),
            default => null,
        }, 'link' => $link];
    }

    /** @return array{in_working_tree: bool, in_commit: bool, checkout: string|null, new_worktree: bool, edited_before: bool, views: list<array{place: string, shows: string, command: string|null, link: string|null}>} */
    public function toArray(): array
    {
        return [
            'in_working_tree' => $this->inWorkingTree,
            'in_commit' => $this->inCommit,
            'checkout' => $this->checkout,
            'new_worktree' => $this->newWorktree,
            'edited_before' => $this->editedBefore,
            'views' => $this->views,
        ];
    }

    /**
     * One line for each place, from what a decision subject carries ({@see self::toArray()}); none for anything else.
     *
     * @return list<string>
     */
    public static function lines(mixed $change, MessageCatalog $catalog): array
    {
        $change = is_array($change) ? $change : [];
        $views = array_values(array_filter(is_array($change['views'] ?? null) ? $change['views'] : [], is_array(...)));
        $lines = is_string($change['checkout'] ?? null) ? [sprintf($catalog->text('Checkout: %s'), $change['checkout'])] : [];
        foreach ($views as $view) {
            $value = $view['command'] ?? $view['link'] ?? '';
            $lines[] = $catalog->text(($view['place'] ?? null) === 'commit' ? 'Changed in a commit.' : 'Changed in the working tree.')
                . ' ' . sprintf($catalog->text(self::SHOWS[$view['shows'] ?? ''] ?? self::SHOWS['not_in_commit']), is_string($value) ? $value : '');
        }
        if (($change['edited_before'] ?? false) === true && in_array('change', array_column($views, 'shows'), true)) {
            $lines[] = $catalog->text('The comparison can also show what was changed before the approval.');
        }

        return $lines;
    }

    private static function git(?string $checkout, string $command): string
    {
        return 'git ' . ($checkout === null ? '' : '-C ' . escapeshellarg($checkout) . ' ') . $command;
    }
}
