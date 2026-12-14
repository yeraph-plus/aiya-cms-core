<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\Poll;

use Aiya\Core\Api\Contract\PollResult;
use Aiya\Core\Runtime\TableInstaller;
use WP_Error;

/**
 * The poll domain's single store (0.139.0): lazily created poll instances
 * anchored to their owner article or community thread, per-option ballots
 * with change-vote semantics, and the read projection.
 *
 * The domain constructs its wire DTO directly on the projection
 * convention's edge (the ContentBlocks precedent), but it never imports
 * the Api layer: the GMT→ISO date projection arrives as a `$wireDate`
 * closure from the composition root (Api\Presenter\WireDates there,
 * 0.139.2 — the one direct Api\Presenter import the audit caught).
 *
 * Instance identity: the (owner_type, owner_id, attr_hash) unique key,
 * where attr_hash covers the option list and the single/multiple mode —
 * the poll's structural shape. Editing the question or the deadline
 * updates the existing instance in place (votes survive a wording fix);
 * restructuring the options starts a fresh instance (the old one rides
 * unrendered until the owner is purged) — the accepted trade for not
 * diffing option rows by label.
 *
 * Votes: one ballot row per chosen option (multi-select), change-vote is
 * a delete-plus-reinsert inside one transaction with the materialized
 * per-option counters stepped by the same transaction (the discussion
 * like service's single-writer stance). A single-choice poll is a
 * service rule: exactly one option per ballot. The deadline is checked
 * in code against the stored GMT stamp; a closed poll refuses new
 * ballots, like a closed thread refuses new likes.
 *
 * Render-time creation: the poll shortcode renders through ensure()
 * while a PollRenderScope is open — a write only when the instance does
 * not exist yet, memoized per request so a detail read at most probes
 * the unique key.
 */
final class PollService
{
    /** A poll carries at most ten options; the shortcode renderer slices. */
    public const MAX_OPTIONS = 10;

    public const TYPE_POST = 'post';
    public const TYPE_THREAD = 'thread';

    /** @var array<string, int> per-request ensure memo keyed (owner, hash) */
    private array $ensured = [];

    /**
     * @param \Closure|null $wireDate the GMT→wire-ISO date projection,
     *                                injected from the composition root
     *                                (Api\Presenter\WireDates::fromGmt there;
     *                                the domain imports no Api class). Null —
     *                                the purge-only companions' default —
     *                                passes GMT through untouched; every
     *                                projection site injects the real one.
     */
    public function __construct(private readonly ?\Closure $wireDate = null)
    {
    }

    /**
     * Returns the poll instance id for the owner+shape pair, creating it
     * (with its option rows) when absent. `$endsAtGmt` is a GMT
     * 'Y-m-d H:i:s' stamp or null for an open-ended poll. Null on a
     * database failure — the shortcode then renders nothing rather than
     * a marker pointing nowhere.
     *
     * @param list<string> $options the normalized, non-empty option labels
     */
    public function ensure(string $ownerType, int $ownerId, string $question, array $options, bool $multiple, ?string $endsAtGmt): ?int
    {
        $hash = $this->shapeHash($options, $multiple);
        // The memo rides the full attribute set, not just the structural
        // hash: a same-shape call with a changed question or deadline must
        // re-probe so the in-place presentation update lands.
        $memoKey = $ownerType . ':' . $ownerId . ':' . $hash . ':' . md5($question . '|' . (string) ($endsAtGmt ?? ''));
        if (isset($this->ensured[$memoKey])) {
            return $this->ensured[$memoKey];
        }

        global $wpdb;
        /** @var \wpdb $wpdb */

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, question, multiple, ends_at FROM %i WHERE owner_type = %s AND owner_id = %d AND attr_hash = %s',
            $this->pollsTable(),
            $ownerType,
            $ownerId,
            $hash
        ));
        if ($row !== null) {
            $id = (int) $row->id;
            // The instance's mutable presentation fields follow the latest
            // shortcode attributes; the structural shape (the hash) did not
            // move, so the ballots stay valid.
            $nextQuestion = mb_substr($question, 0, 190);
            if ((string) $row->question !== $nextQuestion
                || (int) $row->multiple !== ($multiple ? 1 : 0)
                || (string) ($row->ends_at ?? '') !== (string) ($endsAtGmt ?? '')
            ) {
                $wpdb->update(
                    $this->pollsTable(),
                    ['question' => $nextQuestion, 'multiple' => $multiple ? 1 : 0, 'ends_at' => $endsAtGmt],
                    ['id' => $id],
                    ['%s', '%d', '%s'],
                    ['%d']
                );
            }
            $this->ensured[$memoKey] = $id;

            return $id;
        }

        $wpdb->query('START TRANSACTION');
        $inserted = $wpdb->insert($this->pollsTable(), [
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'attr_hash' => $hash,
            'question' => mb_substr($question, 0, 190),
            'multiple' => $multiple ? 1 : 0,
            'ends_at' => $endsAtGmt,
            'created_at' => current_time('mysql', true),
        ], ['%s', '%d', '%s', '%s', '%d', '%s', '%s']);
        if ($inserted === false) {
            // The unique instance key raced a concurrent first render: the
            // winner owns the row, re-read it instead of failing the render.
            $wpdb->query('ROLLBACK');
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT id FROM %i WHERE owner_type = %s AND owner_id = %d AND attr_hash = %s',
                $this->pollsTable(),
                $ownerType,
                $ownerId,
                $hash
            ));
            if ($row === null) {
                return null;
            }
            $this->ensured[$memoKey] = (int) $row->id;

            return (int) $row->id;
        }
        $pollId = (int) $wpdb->insert_id;
        foreach (array_slice(array_values($options), 0, self::MAX_OPTIONS) as $sort => $label) {
            $added = $wpdb->insert($this->optionsTable(), [
                'poll_id' => $pollId,
                'label' => mb_substr($label, 0, 190),
                'sort' => $sort,
                'vote_count' => 0,
            ], ['%d', '%s', '%d', '%d']);
            if ($added === false) {
                $wpdb->query('ROLLBACK');

                return null;
            }
        }
        $wpdb->query('COMMIT');

        $this->ensured[$memoKey] = $pollId;

        return $pollId;
    }

    /**
     * Records (or replaces) the viewer's ballot. An empty option list on a
     * multi-select poll withdraws every vote; a single-choice poll demands
     * exactly one. Closed polls (deadline passed) refuse ballots — the
     * change path included, matching the closed-thread like rule.
     *
     * @param list<int> $optionIds
     * @return PollResult|WP_Error
     */
    public function vote(int $pollId, int $userId, array $optionIds): PollResult|WP_Error
    {
        if ($userId <= 0) {
            return new WP_Error('aiya_not_logged_in', __('Authentication required.', 'aiya-core'), ['status' => 401]);
        }

        $poll = $this->pollRow($pollId);
        if ($poll === null) {
            return new WP_Error('aiya_not_found', __('This poll does not exist.', 'aiya-core'), ['status' => 404]);
        }
        if ($this->isClosed($poll)) {
            return new WP_Error('aiya_poll_closed', __('This poll has closed; ballots are no longer accepted.', 'aiya-core'), ['status' => 409]);
        }

        $options = $this->optionRows($pollId);
        $known = array_map(static fn (object $row): int => (int) $row->id, $options);
        $requested = array_values(array_unique(array_filter(array_map('intval', $optionIds), static fn (int $id): bool => $id > 0)));
        foreach ($requested as $optionId) {
            if (!in_array($optionId, $known, true)) {
                return new WP_Error('aiya_invalid_param', __('The chosen option does not belong to this poll.', 'aiya-core'), ['status' => 400]);
            }
        }
        if (!$this->isMultiple($poll)) {
            if (count($requested) !== 1) {
                return new WP_Error('aiya_invalid_param', __('This poll accepts exactly one choice.', 'aiya-core'), ['status' => 400]);
            }
        }

        global $wpdb;
        /** @var \wpdb $wpdb */
        $votes = $this->votesTable();

        $wpdb->query('START TRANSACTION');
        $current = $this->viewerOptions($pollId, $userId);
        $removed = array_values(array_diff($current, $requested));
        $added = array_values(array_diff($requested, $current));

        // Change-vote as delete-all + reinsert: two ballots can never drift
        // apart, and the affected counters are the symmetric difference of
        // the two sets. A row that vanishes between the read above and the
        // delete costs nothing (the counter steps stay consistent — every
        // inserted row is counted once).
        if ($current !== []) {
            $dropped = $wpdb->delete($votes, ['poll_id' => $pollId, 'user_id' => $userId], ['%d', '%d']);
            if ($dropped === false) {
                $wpdb->query('ROLLBACK');

                return new WP_Error('aiya_db_error', __('The vote could not be stored.', 'aiya-core'));
            }
        }
        foreach ($added as $optionId) {
            $wpdb->suppress_errors(true);
            $inserted = $wpdb->insert($votes, [
                'poll_id' => $pollId,
                'option_id' => $optionId,
                'user_id' => $userId,
                'created_at' => current_time('mysql', true),
            ], ['%d', '%d', '%d', '%s']);
            $wpdb->suppress_errors(false);
            if ($inserted === false) {
                // A duplicate ballot row is the concurrent-vote race, not an
                // error — the unique key keeps the count honest either way.
                if (!in_array($optionId, $this->viewerOptions($pollId, $userId), true)) {
                    $wpdb->query('ROLLBACK');

                    return new WP_Error('aiya_db_error', __('The vote could not be stored.', 'aiya-core'));
                }
            }
        }
        foreach ($removed as $optionId) {
            if (!$this->stepCount((int) $optionId, -1)) {
                $wpdb->query('ROLLBACK');

                return new WP_Error('aiya_db_error', __('The vote could not be stored.', 'aiya-core'));
            }
        }
        foreach ($added as $optionId) {
            if (!$this->stepCount((int) $optionId, 1)) {
                $wpdb->query('ROLLBACK');

                return new WP_Error('aiya_db_error', __('The vote could not be stored.', 'aiya-core'));
            }
        }
        $wpdb->query('COMMIT');

        $result = $this->results($pollId, $userId);

        return $result ?? new WP_Error('aiya_db_error', __('The vote could not be stored.', 'aiya-core'));
    }

    /**
     * The read projection: options in stored order, the distinct voter
     * total, and the viewer's own ballot (empty for guests and missing
     * polls). Guests read — the viewer state simply stays empty.
     */
    public function results(int $pollId, int $viewerId): ?PollResult
    {
        $poll = $this->pollRow($pollId);
        if ($poll === null) {
            return null;
        }

        global $wpdb;
        /** @var \wpdb $wpdb */
        $voterCount = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT user_id) FROM %i WHERE poll_id = %d',
            $this->votesTable(),
            $pollId
        ));

        $viewerOptions = $viewerId > 0 ? $this->viewerOptions($pollId, $viewerId) : [];

        return new PollResult(
            $pollId,
            (string) $poll->question,
            $this->isMultiple($poll),
            ($this->wireDate ?? static fn (string $gmt): string => $gmt)((string) ($poll->ends_at ?? '')),
            $this->isClosed($poll),
            $voterCount,
            array_map(
                static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'label' => (string) $row->label,
                    'votes' => (int) $row->vote_count,
                ],
                $this->optionRows($pollId)
            ),
            $viewerOptions,
        );
    }

    /**
     * Drops every poll instance (ballots and options included) anchored to
     * one owner — the article/thread-delete companion, on the like purge's
     * "no orphaned rows" promise.
     */
    public function purgeForOwner(string $ownerType, int $ownerId): bool
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id FROM %i WHERE owner_type = %s AND owner_id = %d',
            $this->pollsTable(),
            $ownerType,
            $ownerId
        ), ARRAY_A);
        if (!is_array($rows)) {
            return false;
        }

        foreach ($rows as $row) {
            $pollId = (int) ($row['id'] ?? 0);
            if ($wpdb->delete($this->votesTable(), ['poll_id' => $pollId], ['%d']) === false) {
                return false;
            }
            if ($wpdb->delete($this->optionsTable(), ['poll_id' => $pollId], ['%d']) === false) {
                return false;
            }
        }
        if ($wpdb->delete($this->pollsTable(), ['owner_type' => $ownerType, 'owner_id' => $ownerId], ['%s', '%d']) === false) {
            return false;
        }

        return true;
    }

    /**
     * Account-deletion cleanup (Plugin's executor list): the holder's
     * ballot rows die, every touched option's counter is recounted from
     * the surviving rows — the discussion-likes recount pattern.
     */
    public function deleteAccountData(int $userId): bool
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        $votes = $this->votesTable();
        $options = $this->optionsTable();

        $touched = $wpdb->get_results($wpdb->prepare('SELECT DISTINCT option_id FROM %i WHERE user_id = %d', $votes, $userId), ARRAY_A);
        if (!is_array($touched) || $wpdb->delete($votes, ['user_id' => $userId], ['%d']) === false) {
            return false;
        }
        foreach ($touched as $row) {
            $optionId = (int) ($row['option_id'] ?? 0);
            $recount = $wpdb->prepare(
                'UPDATE %i SET vote_count = (SELECT COUNT(*) FROM %i WHERE option_id = %d) WHERE id = %d',
                $options,
                $votes,
                $optionId,
                $optionId
            );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared one line above
            if (!is_string($recount) || $wpdb->query($recount) === false) {
                return false;
            }
        }

        return true;
    }

    /** @return object{id:int, question:string, multiple:int, ends_at:?string}|null */
    private function pollRow(int $pollId): ?object
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, question, multiple, ends_at FROM %i WHERE id = %d',
            $this->pollsTable(),
            $pollId
        ), ARRAY_A);
        $row = is_array($rows) && $rows !== [] ? $rows[0] : null;
        if ($row === null) {
            return null;
        }

        $endsAt = $row['ends_at'] ?? null;

        return (object) [
            'id' => (int) ($row['id'] ?? 0),
            'question' => (string) ($row['question'] ?? ''),
            'multiple' => (int) ($row['multiple'] ?? 0),
            'ends_at' => is_string($endsAt) && $endsAt !== '' ? $endsAt : null,
        ];
    }

    /** @return list<object{id:int, label:string, sort:int, vote_count:int}> */
    private function optionRows(int $pollId): array
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, label, sort, vote_count FROM %i WHERE poll_id = %d',
            $this->optionsTable(),
            $pollId
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = (object) [
                'id' => (int) ($row['id'] ?? 0),
                'label' => (string) ($row['label'] ?? ''),
                'sort' => (int) ($row['sort'] ?? 0),
                'vote_count' => (int) ($row['vote_count'] ?? 0),
            ];
        }
        usort($out, static fn (object $a, object $b): int =>
            [(int) $a->sort, (int) $a->id] <=> [(int) $b->sort, (int) $b->id]);

        return $out;
    }

    /** @return list<int> the viewer's chosen option ids */
    private function viewerOptions(int $pollId, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;
        /** @var \wpdb $wpdb */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT option_id FROM %i WHERE poll_id = %d AND user_id = %d',
            $this->votesTable(),
            $pollId,
            $userId
        ), ARRAY_A);

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = (int) ($row['option_id'] ?? 0);
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * One materialized counter step inside the caller's transaction; a
     * missing option row (purged mid-flight) fails the vote rather than
     * committing a ballot pointing at nothing.
     *
     * The down-step carries `vote_count > 0` in the WHERE: a counter that
     * already sits at zero (the concurrent same-user withdraw race — the
     * other transaction's step landed first) reads as changed-rows 0, and
     * the fallback probe tells the two zero-affected cases apart. A
     * counter at zero with the row alive is an accepted no-op; the row
     * gone is a failure (0.139.1 — the bare UPDATE turned the no-op into
     * a spurious aiya_db_error rollback).
     */
    private function stepCount(int $optionId, int $delta): bool
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        if ($delta >= 0) {
            $sql = $wpdb->prepare('UPDATE %i SET vote_count = vote_count + %d WHERE id = %d', $this->optionsTable(), $delta, $optionId);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- statement prepared above
            return is_string($sql) && (int) $wpdb->query($sql) >= 1;
        }

        $sql = $wpdb->prepare('UPDATE %i SET vote_count = vote_count - %d WHERE id = %d AND vote_count > 0', $this->optionsTable(), -$delta, $optionId);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- statement prepared above
        if (!is_string($sql)) {
            return false;
        }
        if ((int) $wpdb->query($sql) >= 1) {
            return true;
        }

        // Affected 0: the counter sat at 0 (accept) or the row is gone (fail).
        $row = $wpdb->get_row($wpdb->prepare('SELECT id FROM %i WHERE id = %d', $this->optionsTable(), $optionId));

        return $row !== null;
    }

    /** @param object{id:int, question:string, multiple:int, ends_at:?string} $poll */
    private function isClosed(object $poll): bool
    {
        $endsAt = (string) ($poll->ends_at ?? '');

        return $endsAt !== '' && $endsAt <= current_time('mysql', true);
    }

    /** @param object{id:int, question:string, multiple:int, ends_at:?string} $poll */
    private function isMultiple(object $poll): bool
    {
        return (int) $poll->multiple === 1;
    }

    /**
     * The structural-shape digest behind the instance unique key: the
     * normalized option labels plus the mode. The question and deadline
     * are presentation, deliberately outside — editing either keeps the
     * ballots.
     *
     * @param list<string> $options
     */
    private function shapeHash(array $options, bool $multiple): string
    {
        return substr(hash('sha256', implode("\n", $options) . '|' . ($multiple ? 'multi' : 'single')), 0, 16);
    }

    private function pollsTable(): string
    {
        return TableInstaller::table('aiya_polls');
    }

    private function optionsTable(): string
    {
        return TableInstaller::table('aiya_poll_options');
    }

    private function votesTable(): string
    {
        return TableInstaller::table('aiya_poll_votes');
    }
}
