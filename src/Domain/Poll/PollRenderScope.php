<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\Poll;

/**
 * The poll short code's render context: which owner (article post or
 * community thread) the current `do_shortcode` pass belongs to. The
 * shortcode's renderer reads this to know where a lazily created poll
 * instance attaches; without a scope (excerpt generation, list reads,
 * ref-card summaries) the poll part renders nothing, so a `[poll]` block
 * can never create an ownerless poll row or leak into plain-text output.
 *
 * The scope nests safely: every run() restores the previous context, so a
 * poll pass that trips another the_content chain (it cannot today — the
 * card part renders summaries, not the_content — but the contract holds
 * anyway) leaves the outer context intact.
 */
final class PollRenderScope
{
    /** @var array{type: string, id: int}|null */
    private static ?array $current = null;

    /**
     * Runs the callback with the given owner as the poll render context.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(string $ownerType, int $ownerId, callable $callback): mixed
    {
        $previous = self::$current;
        self::$current = ['type' => $ownerType, 'id' => $ownerId];

        try {
            return $callback();
        } finally {
            self::$current = $previous;
        }
    }

    /** @return array{type: string, id: int}|null */
    public static function current(): ?array
    {
        return self::$current;
    }
}
