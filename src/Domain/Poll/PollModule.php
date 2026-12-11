<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\Poll;

use Aiya\Core\Contracts\Module;

/**
 * Registers the poll tables through the schema migration runner (the
 * 1.2.0 clean-release CREATE) and purges a deleted article's poll
 * instances: before_delete_post, not delete_post, on the MediaModule
 * precedent — the hook must fire while the post context is still
 * resolvable, and the purge keys on the stored owner pair anyway.
 */
final class PollModule implements Module
{
    private const MIGRATION_VERSION = '1.2.0';

    public function register(): void
    {
        add_filter('aiya_core_schema_migrations', function (array $migrations): array {
            $migrations[] = ['version' => self::MIGRATION_VERSION, 'callback' => [PollTables::class, 'installTables']];

            return $migrations;
        });

        add_action('before_delete_post', static function (int $postId): void {
            (new PollService())->purgeForOwner('post', $postId);
        });
    }
}
