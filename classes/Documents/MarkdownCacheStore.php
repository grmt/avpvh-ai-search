<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Stores generated Markdown snapshots for indexed posts.
 */
class MarkdownCacheStore {
    private static $table;
    private static bool $schemaEnsured = false;
    private string $ownerKey;

    public function __construct() {
        $this->ownerKey = UserScope::getCurrentGroupScopeKey();
    }

    public static function init(): void {
        global $wpdb;
        self::$table = $wpdb->prefix . 'geweb_ai_markdown_cache';
        self::ensureSchema();
    }

    public static function install(): void {
        self::init();
        global $wpdb;
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE " . self::$table . " (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            owner_key VARCHAR(191) NOT NULL,
            post_id BIGINT(20) UNSIGNED NOT NULL,
            markdown LONGTEXT NOT NULL,
            content_hash VARCHAR(64) NOT NULL,
            updated_at BIGINT(20) UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY owner_post (owner_key, post_id),
            KEY owner_key (owner_key),
            KEY post_id (post_id)
        ) $charsetCollate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function ensureSchema(): void {
        if (self::$schemaEnsured) {
            return;
        }

        self::$schemaEnsured = true;
        global $wpdb;
        $tableName = $wpdb->prefix . 'geweb_ai_markdown_cache';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tableName));
        if ($exists === $tableName) {
            return;
        }

        self::install();
    }

    public function saveMarkdown(int $postId, string $markdown, bool $notify = true): void {
        self::init();
        if ($postId <= 0 || trim($markdown) === '') {
            return;
        }

        global $wpdb;
        $wpdb->replace(
            self::$table,
            [
                'owner_key' => $this->ownerKey,
                'post_id' => $postId,
                'markdown' => $markdown,
                'content_hash' => hash('sha256', $markdown),
                'updated_at' => time(),
            ],
            ['%s', '%d', '%s', '%s', '%d']
        );
        if ($notify) {
            do_action('geweb_aisearch_post_markdown_saved', $postId);
        }
    }

    public function getMarkdown(int $postId): string {
        self::init();
        if ($postId <= 0) {
            return '';
        }

        global $wpdb;
        $markdown = $wpdb->get_var($wpdb->prepare(
            'SELECT markdown FROM %i WHERE owner_key = %s AND post_id = %d',
            self::$table,
            $this->ownerKey,
            $postId
        ));

        return is_string($markdown) ? $markdown : '';
    }

    public function getMarkdownBytes(int $postId): int {
        self::init();
        if ($postId <= 0) {
            return 0;
        }

        global $wpdb;
        $bytes = $wpdb->get_var($wpdb->prepare(
            'SELECT LENGTH(markdown) FROM %i WHERE owner_key = %s AND post_id = %d',
            self::$table,
            $this->ownerKey,
            $postId
        ));

        return $bytes !== null ? (int) $bytes : 0;
    }

    public function hasMarkdown(int $postId): bool {
        return $this->getMarkdown($postId) !== '';
    }

    public function deleteMarkdown(int $postId): void {
        self::init();
        if ($postId <= 0) {
            return;
        }

        global $wpdb;
        $wpdb->delete(
            self::$table,
            [
                'owner_key' => $this->ownerKey,
                'post_id' => $postId,
            ],
            ['%s', '%d']
        );
        do_action('geweb_aisearch_post_markdown_deleted', $postId);
    }

    /** The newest Markdown of a post, whichever group's indexing wrote it. */
    public static function findLatestMarkdown(int $postId): string {
        self::init();
        global $wpdb;
        $markdown = $wpdb->get_var($wpdb->prepare(
            'SELECT markdown FROM %i WHERE post_id = %d ORDER BY updated_at DESC LIMIT 1',
            self::$table,
            $postId
        ));
        return is_string($markdown) ? $markdown : '';
    }

    /** Timestamp of the newest cached Markdown snapshot for a post, or 0 if absent. */
    public static function findLatestUpdatedAt(int $postId): int {
        self::init();
        global $wpdb;
        $updatedAt = $wpdb->get_var($wpdb->prepare(
            'SELECT updated_at FROM %i WHERE post_id = %d ORDER BY updated_at DESC LIMIT 1',
            self::$table,
            $postId
        ));
        return is_numeric($updatedAt) ? (int) $updatedAt : 0;
    }

    /**
     * Post ids with Markdown, in id order, for rebuilding the search index.
     *
     * @return array<int,int>
     */
    public static function listPostIds(int $afterId, int $limit): array {
        self::init();
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT post_id FROM %i WHERE post_id > %d ORDER BY post_id ASC LIMIT %d',
            self::$table,
            $afterId,
            $limit
        ));
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    public static function deleteAllMarkdown(): void {
        self::init();
        global $wpdb;
        // Only this group's cache: other groups keep theirs.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE owner_key = %s', self::$table, UserScope::getCurrentGroupScopeKey()));
    }

    /**
     * @return array{count:int,total_bytes:int}
     */
    public function getCacheStats(): array {
        self::init();
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS item_count, COALESCE(SUM(CHAR_LENGTH(markdown)), 0) AS total_bytes FROM %i WHERE owner_key = %s',
                self::$table,
                $this->ownerKey
            ),
            ARRAY_A
        );

        return [
            'count' => isset($row['item_count']) ? (int) $row['item_count'] : 0,
            'total_bytes' => isset($row['total_bytes']) ? (int) $row['total_bytes'] : 0,
        ];
    }
}
