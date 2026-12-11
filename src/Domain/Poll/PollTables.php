<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\Poll;

use Aiya\Core\Runtime\TableInstaller;

/**
 * The poll domain's table chain, split out of PollService on the
 * DiscussionTables model: the clean-release migration callback, a pure
 * CREATE with no index or column changes riding along.
 *
 * Three tables: the poll instance (anchored to its owner article or
 * thread by a unique owner+structure key), its options (counts
 * materialized on the row by the service's single-writer transactions),
 * and the actor ballots (one row per chosen option per voter — the
 * multi-select shape; a single-choice poll is a service-level rule
 * limiting a ballot to one row).
 */
final class PollTables
{
    public static function installTables(): void
    {
        global $wpdb;
        /** @var \wpdb $wpdb */
        $polls = TableInstaller::table('aiya_polls');
        TableInstaller::install(
            "CREATE TABLE $polls (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                owner_type VARCHAR(10) NOT NULL DEFAULT 'post',
                owner_id BIGINT UNSIGNED NOT NULL,
                attr_hash CHAR(16) NOT NULL,
                question VARCHAR(191) NOT NULL DEFAULT '',
                multiple TINYINT(1) NOT NULL DEFAULT 0,
                ends_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY instance (owner_type, owner_id, attr_hash),
                KEY owner (owner_type, owner_id)
            )"
        );

        $options = TableInstaller::table('aiya_poll_options');
        TableInstaller::install(
            "CREATE TABLE $options (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                poll_id BIGINT UNSIGNED NOT NULL,
                label VARCHAR(191) NOT NULL,
                sort INT NOT NULL DEFAULT 0,
                vote_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY poll (poll_id, sort)
            )"
        );

        $votes = TableInstaller::table('aiya_poll_votes');
        TableInstaller::install(
            "CREATE TABLE $votes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                poll_id BIGINT UNSIGNED NOT NULL,
                option_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY ballot (poll_id, option_id, user_id),
                KEY poll_user (poll_id, user_id)
            )"
        );

        foreach ([$polls, $options, $votes] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                throw new \RuntimeException(sprintf('Table %s was not created.', $table));
            }
        }
    }
}
