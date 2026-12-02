<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Tokens and estimated costs of every AI request made with a shared key,
 * for the overview group admins see. Requests with a user's own key are
 * not recorded: they are that user's business.
 */
class KeyUsageLedger {
    public const TABLE = 'geweb_ai_key_usage';
    public const SCHEMA_OPTION = 'geweb_aisearch_key_usage_schema';

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function install(): void {
        global $wpdb;
        $sql = 'CREATE TABLE ' . self::table() . " (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            key_id VARCHAR(32) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            site VARCHAR(64) NOT NULL DEFAULT '',
            subject VARCHAR(191) NOT NULL DEFAULT '',
            kind VARCHAR(20) NOT NULL,
            model VARCHAR(100) NOT NULL,
            input_tokens BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            output_tokens BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            cost_usd DECIMAL(12,6) NOT NULL DEFAULT 0,
            created_at BIGINT(20) UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            KEY key_time (key_id, created_at)
        ) " . $wpdb->get_charset_collate() . ';';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        update_option(self::SCHEMA_OPTION, '2', false);
    }

    private static function ensureSchema(): void {
        if (get_option(self::SCHEMA_OPTION) !== '2') {
            self::install();
        }
    }

    /**
     * Record one answer made with a shared key; own keys are skipped.
     *
     * @param array<string,mixed> $meta The answer's meta: model, usage, estimated_cost_usd.
     */
    public static function record(string $keyId, int $userId, string $kind, array $meta, string $site = '', string $subject = ''): void {
        if ($keyId === '' || $keyId === KeyResolver::OWN || str_starts_with($keyId, 'b:')) {
            return;
        }
        self::ensureSchema();
        global $wpdb;
        $usage = is_array($meta['usage'] ?? null) ? $meta['usage'] : [];
        $wpdb->insert(self::table(), [
            'key_id' => $keyId,
            'user_id' => $userId,
            'site' => mb_substr($site, 0, 64),
            'subject' => mb_substr($subject, 0, 191),
            'kind' => $kind,
            'model' => mb_substr((string) ($meta['model'] ?? ''), 0, 100),
            // Thinking tokens are billed as output.
            'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
            'output_tokens' => (int) ($usage['output_tokens'] ?? 0) + (int) ($usage['thought_tokens'] ?? 0),
            'cost_usd' => (float) ($meta['estimated_cost_usd'] ?? 0),
            'created_at' => time(),
        ], ['%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%f', '%d']);
    }

    /**
     * Totals per key and user since a moment.
     *
     * @param array<int,string> $keyIds
     * @return array<int,array{key_id:string,user_id:int,requests:int,input_tokens:int,output_tokens:int,cost_usd:float}>
     */
    public static function totals(array $keyIds, int $since): array {
        if ($keyIds === []) {
            return [];
        }
        self::ensureSchema();
        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($keyIds), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholder list is built from count($keyIds)
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT key_id, user_id, site, subject, COUNT(*) AS requests, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(cost_usd) AS cost_usd
             FROM %i WHERE created_at >= %d AND key_id IN ($placeholders) GROUP BY key_id, user_id, site, subject ORDER BY key_id, cost_usd DESC",
            array_merge([self::table(), $since], array_values($keyIds))
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return array_map(static fn(array $row): array => [
            'key_id' => (string) $row['key_id'],
            'user_id' => (int) $row['user_id'],
            'site' => (string) ($row['site'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'requests' => (int) $row['requests'],
            'input_tokens' => (int) $row['input_tokens'],
            'output_tokens' => (int) $row['output_tokens'],
            'cost_usd' => (float) $row['cost_usd'],
        ], is_array($rows) ? $rows : []);
    }
}
