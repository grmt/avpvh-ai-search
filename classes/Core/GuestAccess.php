<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The front end (search, AI chat, conversations, source references) is for
 * logged-in members only: every answer costs money and may draw on
 * members-only sources, and a visitor has no account to pay with.
 */
class GuestAccess {
    public static function allowed(): bool {
        return false;
    }

    /**
     * Registers a front-end AJAX action for logged-in users; visitors get a 401.
     */
    public static function registerFrontendAjax(string $action, callable $handler): void {
        add_action('wp_ajax_' . $action, $handler);
        add_action('wp_ajax_nopriv_' . $action, static function (): void {
            wp_send_json_error(['message' => __('Log in to use the search.', 'avpvh-ai-search')], 401);
        });
    }
}
