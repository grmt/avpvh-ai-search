<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

class FrontendAiAccess {
    public const OPTION_SHARE_GEMINI_CONFIG_WITH_FRONTEND = 'geweb_aisearch_share_gemini_config_with_frontend';

    public static function isSharedGeminiConfigEnabled(): bool {
        return UserScope::getWorkspaceConfigOption(self::OPTION_SHARE_GEMINI_CONFIG_WITH_FRONTEND, '0') === '1';
    }

    public static function currentUserCanUseGeminiFrontend(): bool {
        return current_user_can('manage_options') || self::isSharedGeminiConfigEnabled();
    }

    /** Logged in (or a guest while guest access is on) and allowed to use the frontend AI. */
    public static function currentVisitorCanUseFrontend(): bool {
        return (is_user_logged_in() || GuestAccess::allowed()) && self::currentUserCanUseGeminiFrontend();
    }

    public static function getFrontendDisabledMessage(): string {
        return __('AI search is not enabled for this account. Ask an administrator to enable "Share Gemini search configuration with frontend users" in AV-PvH AI Search → General.', 'avpvh-ai-search');
    }
}
