<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Database-backed counters stay atomic across PHP workers and cookie rotation. */
class GuestRateLimiter {
    private const CLEANUP_HOOK = 'geweb_aisearch_guest_cleanup';

    public static function registerHooks(): void {
        add_action(self::CLEANUP_HOOK, [self::class, 'cleanup']);
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }

    public static function enforce(string $action): void {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        // Never trust client-supplied forwarding headers or scope cookies.
        $identity = hash_hmac('sha256', $ip, wp_salt('auth'));
        // Per-IP buckets first: one address cannot drain the site-wide budgets.
        $allowed = self::consume('requests_' . $identity, 120, MINUTE_IN_SECONDS)
            && self::consume('requests_day_' . $identity, 1000, DAY_IN_SECONDS)
            && self::consume('site_requests', 10000, DAY_IN_SECONDS);
        if ($allowed && $action === 'geweb_ai_chat') {
            $allowed = self::consume('chat_burst_' . $identity, 5, MINUTE_IN_SECONDS)
                && self::consume('chat_' . $identity, 20, DAY_IN_SECONDS)
                && self::consume('site_chat', 100, DAY_IN_SECONDS);
        }
        if (!$allowed) {
            self::reject();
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

    public static function consume(string $key, int $limit, int $windowSeconds): bool {
        global $wpdb;
        $bucket = (int) floor(time() / $windowSeconds);
        $transient = 'geweb_aisearch_guest_rate_' . hash('sha256', $key . ':' . $bucket);
        $option = '_transient_' . $transient;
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
