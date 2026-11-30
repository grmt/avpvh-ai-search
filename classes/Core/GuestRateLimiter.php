<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Database-backed counters stay atomic across PHP workers. Visitors cannot use
 * the front end; the daily cleanup still removes storage from the guest era. */
class GuestRateLimiter {
    private const CLEANUP_HOOK = 'geweb_aisearch_guest_cleanup';
    private const CHAT_SLOT_WINDOW = 600;

    public static function registerHooks(): void {
        add_action(self::CLEANUP_HOOK, [self::class, 'cleanup']);
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }

    /** AI chat limits for signed-in users other than administrators. */
    public static function enforceForUser(int $userId): void {
        if ($userId <= 0 || user_can($userId, 'manage_options')) {
            return;
        }
        $allowed = self::consume('user_chat_burst_' . $userId, 5, MINUTE_IN_SECONDS)
            && self::consume('user_chat_' . $userId, 60, HOUR_IN_SECONDS);
        if (!$allowed) {
            self::reject();
        }
    }

    private static function reject(): void {
        wp_send_json_error(['message' => __('Request limit reached. Please try again later.', 'avpvh-ai-search')], 429);
    }

    /** General request limit for signed-in users other than administrators. */
    public static function enforceRequestsForUser(int $userId): void {
        if ($userId > 0 && !user_can($userId, 'manage_options')
            && !self::consume('user_requests_' . $userId, 120, MINUTE_IN_SECONDS)) {
            self::reject();
        }
    }

    /**
     * At most two AI chats per user run at once. A slot left behind by a worker
     * that died frees itself when its ten-minute window ends.
     */
    public static function acquireChatSlot(int $userId): bool {
        return $userId <= 0 || user_can($userId, 'manage_options')
            || self::consume('user_active_chats_' . $userId, 2, self::CHAT_SLOT_WINDOW);
    }

    public static function releaseChatSlot(int $userId): void {
        if ($userId <= 0 || user_can($userId, 'manage_options')) {
            return;
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET option_value = CAST(option_value AS UNSIGNED) - 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) > 0',
            $wpdb->options, self::bucketOptionName('user_active_chats_' . $userId, self::CHAT_SLOT_WINDOW)
        ));
    }

    private static function bucketOptionName(string $key, int $windowSeconds): string {
        return '_transient_geweb_aisearch_guest_rate_' . hash('sha256', $key . ':' . (int) floor(time() / $windowSeconds));
    }

    public static function consume(string $key, int $limit, int $windowSeconds): bool {
        global $wpdb;
        $bucket = (int) floor(time() / $windowSeconds);
        $option = self::bucketOptionName($key, $windowSeconds);
        $transient = substr($option, strlen('_transient_'));
        // Use the database even with an external object cache: UPDATE provides
        // a conditional atomic increment instead of a read/write race.
        if (add_option($option, '0', '', false)) {
            add_option('_transient_timeout_' . $transient, ($bucket + 1) * $windowSeconds, '', false);
        }
        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d',
            $wpdb->options, $option, $limit
        )) === 1;
    }

    public static function cleanup(): void {
        global $wpdb;
        // Force database transient cleanup when a persistent object cache is used.
        delete_expired_transients(true);
        // Legacy unsigned guest scopes are no longer trusted or read.
        $names = $wpdb->get_col($wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s LIMIT 1000',
            $wpdb->options, $wpdb->esc_like('geweb_aisearch_') . '%' . $wpdb->esc_like('__guest_') . '%'
        ));
        foreach ($names as $name) {
            delete_option($name);
        }
    }
}
