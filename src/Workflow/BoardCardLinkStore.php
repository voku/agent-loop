<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Repository\BoardContext;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;

/**
 * What a task had on the board: `.agent-loop/contracts/<task>/board-link.json`.
 *
 * A card that is not on its board means two things: it was deleted, which a human decides, or the task began before
 * the project had a board, which is no question. The board as it is now cannot tell them apart, so Loop records what
 * it saw:
 *
 * - {@see self::NO_BOARD}: the first Contract of the task was planned while no configured board took its card id;
 * - {@see self::LINKED}: Loop saw the card with the task's id, on the board or in its archive. It is final: nothing
 *   turns it back;
 * - {@see self::UNKNOWN}: at the first Contract the board had no such card, or could not be read. A task planned by
 *   an older version has no record, which means the same.
 *
 * Only {@see self::NO_BOARD} answers the question of a missing card, so every doubt still asks. The record is no part
 * of the Contract: it changes no digest, approval or Run. It is written only by commands that write anyway.
 */
final readonly class BoardCardLinkStore
{
    public const string LINKED = 'linked';
    public const string NO_BOARD = 'no_board';
    public const string UNKNOWN = 'unknown';

    private const string SCHEMA_VERSION = '1.0';

    public function __construct(private string $rootPath)
    {
    }

    /** What was recorded, {@see self::UNKNOWN} without a record. A damaged record throws, so the caller fails closed. */
    public function state(string $taskId): string
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return self::UNKNOWN;
        }
        $contents = file_get_contents($path);
        try {
            $link = json_decode(is_string($contents) ? $contents : '', true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid board link record in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        $state = is_array($link) && ($link['schema_version'] ?? null) === self::SCHEMA_VERSION && ($link['task_id'] ?? null) === $taskId
            ? $link['state'] ?? null
            : null;
        if (!in_array($state, [self::LINKED, self::NO_BOARD, self::UNKNOWN], true)) {
            throw new RuntimeException('Invalid board link record in ' . $path . '.');
        }

        return $state;
    }

    /** Records what the board holds when the first Contract of the task is planned. */
    public function recordStart(string $taskId): void
    {
        if (CardId::tryFromString($taskId) === null) {
            return;
        }
        try {
            if ($this->state($taskId) === self::LINKED) {
                return;
            }
            $state = self::observed($this->rootPath, $taskId);
        } catch (Throwable) {
            // The gates report a board that cannot be read; here it only proves nothing.
            $state = self::UNKNOWN;
        }
        $this->write($taskId, $state);
    }

    /** Records the card once Loop sees it. Anything else leaves the record as it is. */
    public function recordCard(string $taskId): void
    {
        if (CardId::tryFromString($taskId) === null) {
            return;
        }
        try {
            $seen = $this->state($taskId) !== self::LINKED && self::observed($this->rootPath, $taskId) === self::LINKED;
        } catch (Throwable) {
            // A board or a record that cannot be read is reported by the gates, which refuse; it proves no card.
            return;
        }
        if ($seen) {
            $this->write($taskId, self::LINKED);
        }
    }

    /** What the board shows now: the card, a board without it ({@see self::UNKNOWN}), or no board for its id. */
    private static function observed(string $rootPath, string $taskId): string
    {
        $cardId = CardId::tryFromString($taskId);
        $board = $cardId === null ? null : self::boardOf((new ProjectLayout($rootPath))->boardRoot(), $cardId);
        if ($cardId === null || $board === null) {
            return self::NO_BOARD;
        }

        return $board->repository->exists($cardId) || $board->repository->findArchived($cardId) !== null ? self::LINKED : self::UNKNOWN;
    }

    /** The configured board that takes this card id, or null when there is none. */
    private static function boardOf(string $boardRoot, CardId $cardId): ?BoardContext
    {
        $resolver = new BoardContextResolver();
        if ($resolver->resolveOptional($boardRoot) === null) {
            return null;
        }
        foreach ($resolver->resolveAll($boardRoot) as $context) {
            if ($context->config->projectPrefix === $cardId->prefix) {
                return $context;
            }
        }

        return null;
    }

    private function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->boardCardLinkPath($taskId);
    }

    private function write(string $taskId, string $state): void
    {
        $path = $this->path($taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create Contract directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        $contents = CanonicalJson::pretty(['schema_version' => self::SCHEMA_VERSION, 'kind' => 'board_card_link', 'task_id' => $taskId, 'state' => $state]);
        if (file_put_contents($tmp, $contents) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write board link record: ' . $path);
        }
    }
}
