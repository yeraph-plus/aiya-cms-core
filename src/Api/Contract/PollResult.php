<?php

declare(strict_types=1);

namespace Aiya\Core\Api\Contract;

/**
 * The poll projection the front end's island renders and every vote write
 * answers: the stored question and mode, the deadline wire stamp (empty
 * string when open-ended, the Discussion date convention), whether the
 * deadline has passed, the per-option tally, the voter total, and the
 * viewer's own ballot (an empty list for guests — they read, never vote).
 *
 * Options travel as plain rows (id/label/votes) — a poll's option list is
 * opaque to the front end beyond display and selection. The DTO is the
 * poll service's own natural product (no WP-object mapping), so the
 * domain constructs it directly on the projection convention's edge.
 */
final class PollResult
{
    /**
     * @param list<array{id: int, label: string, votes: int}> $options
     * @param list<int> $viewerOptions
     */
    public function __construct(
        public readonly int $id,
        public readonly string $question,
        public readonly bool $multiple,
        public readonly string $endsAt,
        public readonly bool $closed,
        public readonly int $voterCount,
        public readonly array $options,
        public readonly array $viewerOptions,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'question' => $this->question,
            'multiple' => $this->multiple,
            'endsAt' => $this->endsAt,
            'closed' => $this->closed,
            'voterCount' => $this->voterCount,
            'options' => $this->options,
            'viewerOptions' => $this->viewerOptions,
        ];
    }
}
