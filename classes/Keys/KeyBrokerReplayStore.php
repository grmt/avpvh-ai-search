<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Atomic nonce claims shared by PHP workers; no read-then-write race. */
class KeyBrokerReplayStore {
    public const TABLE = 'geweb_ai_broker_nonces';
    public const SCHEMA_OPTION = 'geweb_aisearch_broker_schema';
    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . $wpdb->prefix . self::TABLE . " (
            nonce_hash CHAR(64) NOT NULL,
            expires_at BIGINT(20) UNSIGNED NOT NULL,
            PRIMARY KEY (nonce_hash),
            KEY expiry (expires_at)
        ) " . $wpdb->get_charset_collate() . ';');
        update_option(self::SCHEMA_OPTION, '1', false);
    }
    public static function claim(string $site, string $nonce, int $now): bool {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== '1') {
            self::install();
        }
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires_at < %d', $table, $now));
        // INSERT IGNORE returns zero on an existing unique hash, including concurrent claims.
        $result = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (nonce_hash, expires_at) VALUES (%s, %d)', $table, hash('sha256', $site . ':' . $nonce), $now + 600));
        return $result === 1;
    }
}
