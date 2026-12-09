<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\FileServe;

use Aiya\Core\Domain\Credit\LedgerService;
use WP_Error;

/**
 * Handing a file over: resolve the row the viewer named, charge the list's
 * rate through the credit ledger, and answer the link — once the charge
 * stands.
 *
 * The ledger only bookkeeps (it knows amounts, never prices); this domain owns
 * the price, which is the group's own "credits per file". A free list comes
 * through here too, so one path serves every delivery and the download meter
 * sees all of them alike. Whether a staff holder's spend is waived to zero is
 * the ledger's own call (CreditSettings' waiver level) — this service neither
 * exempts nor meters conditionally: every answered claim charges through
 * spend() and counts exactly once.
 *
 * A repeat claim for the same row inside the configured window is read as
 * one purchase: the first charged claim mints a one-shot dedupe key and
 * parks it in a transient that lives as long as the window (the Backend
 * page's retention section holds the hours, 6 by default), and every
 * repeat inside the window re-presents that same key — the ledger answers
 * "already recorded" for the repeat, and the link is handed over again
 * with the holder's current balance. No second charge. It is a rolling
 * window, not a fixed slice: the window starts at the first charged
 * claim, so no boundary falls between two clicks that belong together.
 * The ledger's unique (dedupe, holder) key stays the source of truth —
 * the transient only carries the key across requests; losing it (cache
 * eviction, TTL end) opens a new window, and the next claim pays again.
 */
final class DownloadService
{
    /** The window's default length in hours, when nothing is configured. */
    public const DEFAULT_DEDUPE_HOURS = 6;

    /** Upper bound of the configurable window, in hours (30 days). */
    public const MAX_DEDUPE_HOURS = 720;

    /** The transient prefix the minted dedupe keys park under. */
    private const DEDUPE_CACHE_PREFIX = 'aiya_dl_claim_';

    public function __construct(
        private FileService $files,
        private LedgerService $ledger,
    ) {
    }

    /**
     * @return array{url: string, code: ?string, price: int, balance: ?int}|WP_Error
     */
    public function claim(int $postId, string $id, string $ref, int $viewerId): array|WP_Error
    {
        if ($this->files->readablePost($postId, $viewerId) === null) {
            return $this->notFound();
        }

        $group = $this->files->resolve($postId, $id);
        if ($group === null) {
            return $this->notFound();
        }

        // The row is whatever the group's own listing holds: the ref is
        // re-derived here, so it can only ever name a row that is really in it.
        $entry = null;
        foreach ($group['entries'] as $candidate) {
            if (!$candidate->isDir() && hash_equals(FileService::ref($candidate), $ref)) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null || $entry->url === null) {
            return $this->notFound();
        }

        $price = $group['price'];
        $balance = null;

        if ($price > 0) {
            $spend = $this->ledger->spend(
                $viewerId,
                $price,
                LedgerService::SOURCE_SPEND_DOWNLOAD,
                sprintf('%d:%s:%s', $postId, $id, $ref),
                $this->dedupeKey($viewerId, $postId, $id, $ref)
            );
            if ($spend instanceof WP_Error) {
                if ($spend->get_error_code() !== 'aiya_credit_duplicate') {
                    return $spend;
                }
                // The window's repeat: the charge already stands, so answer
                // the balance the ledger actually holds, not a placeholder.
                $balance = $this->ledger->balance($viewerId);
            } else {
                $balance = (int) ($spend['balance'] ?? 0);
            }
        }

        // One metering point per delivery, charged, waived or free: the
        // statistics domain listens here, and nothing else counts a download.
        do_action('aiya_core_download_served', $viewerId, $postId, $ref);

        return [
            'url' => $entry->url,
            'code' => $entry->code,
            'price' => $price,
            'balance' => $balance,
        ];
    }

    /** A row this viewer may not have answers like a post that is not there. */
    private function notFound(): WP_Error
    {
        return new WP_Error('aiya_not_found', __('Content not found.', 'aiya-core'), ['status' => 404]);
    }

    /**
     * The one-shot key this holder's window rides. The first charged
     * claim of a holder mints a fresh random key and parks it in a
     * per-holder transient sized to the configured hours; every repeat
     * re-presents the parked key, so the ledger's unique constraint —
     * not this cache — is what rejects the second charge. Windows are
     * per holder: each viewer's window starts at their own first claim.
     */
    private function dedupeKey(int $viewerId, int $postId, string $id, string $ref): string
    {
        $cacheKey = self::DEDUPE_CACHE_PREFIX . md5(sprintf('%d:%d:%s:%s', $viewerId, $postId, $id, $ref));
        $dedupe = get_transient($cacheKey);
        if (is_string($dedupe) && $dedupe !== '') {
            return $dedupe;
        }

        $dedupe = sprintf('download:%d:%s:%s:%s', $postId, $id, $ref, bin2hex(random_bytes(6)));
        set_transient($cacheKey, $dedupe, $this->windowSeconds());

        return $dedupe;
    }

    /** The configured window in seconds; unconfigured or absurd values fall back to the default. */
    private function windowSeconds(): int
    {
        $hours = absint((string) aiya_core_opt('backend', 'download_dedupe_hours', self::DEFAULT_DEDUPE_HOURS));

        return max(1, min($hours, self::MAX_DEDUPE_HOURS)) * HOUR_IN_SECONDS;
    }
}
