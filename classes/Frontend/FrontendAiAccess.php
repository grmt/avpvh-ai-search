<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

class FrontendAiAccess {
    public const OPTION_SHARE_GEMINI_CONFIG_WITH_FRONTEND = 'geweb_aisearch_share_gemini_config_with_frontend';

    public static function isSharedGeminiConfigEnabled(): bool {
        return UserScope::getWorkspaceConfigOption(self::OPTION_SHARE_GEMINI_CONFIG_WITH_FRONTEND, '0') === '1';
    }

    /** The workspace: search, chats and sources. Asking the AI also needs a key, see currentUserCanAskAi(). */
    public static function currentUserCanUseGeminiFrontend(): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        // Once workspaces exist, the workspace is for their members only.
        $workspacesDefined = !empty((new WorkspaceRegistry())->getWorkspaceDefinitions());
        return is_user_logged_in() && (!$workspacesDefined || UserScope::hasCurrentWorkspace());
    }

    /**
     * AI answers: with the user's own Gemini key, or with the site's key for
     * administrators and for workspaces where the site shares its key.
     */
    public static function currentUserCanAskAi(): bool {
        if (!self::currentUserCanUseGeminiFrontend()) {
            return false;
        }
        return (new KeyResolver())->resolve(get_current_user_id()) !== null
            || current_user_can('manage_options')
            || self::isSharedGeminiConfigEnabled();
    }

    /** Logged in (or a guest while guest access is on) and allowed to use the frontend AI. */
    public static function currentVisitorCanUseFrontend(): bool {
        return (is_user_logged_in() || GuestAccess::allowed()) && self::currentUserCanUseGeminiFrontend();
    }

    public static function getMissingKeyMessage(): string {
        return __('To ask the AI, choose a Gemini key under "Your Gemini key" in the workspace toolbar: your own, one your group makes available, or ask your group admin for one. Searching works without a key.', 'avpvh-ai-search');
    }

    public static function getFrontendDisabledMessage(): string {
        return __('The AI workspace is for members of a workspace. Ask an administrator to add you to one.', 'avpvh-ai-search');
    }
}
