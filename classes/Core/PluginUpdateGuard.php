<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

class PluginUpdateGuard {
    private const OPTION_VERSION = 'geweb_aisearch_runtime_version';
    private const OPTION_GUARD_UNTIL = 'geweb_aisearch_update_guard_until';
    private const DEFAULT_GUARD_SECONDS = 90;
    public const CLIENT_SCRIPT_HANDLE = 'geweb-ai-search-update-pause';

    public static function boot(): void {
        $currentVersion = defined('AVPVH_SRCH_VERSION') ? (string) AVPVH_SRCH_VERSION : '';
        if ($currentVersion === '') {
            return;
        }

        $storedVersion = (string) get_option(self::OPTION_VERSION, '');
        if ($storedVersion === $currentVersion) {
            return;
        }

        update_option(self::OPTION_VERSION, $currentVersion, false);
        update_option(self::OPTION_GUARD_UNTIL, time() + self::getGuardSeconds(), false);
    }

    public static function isActive(): bool {
        return self::getGuardUntil() > time();
    }

    public static function getGuardUntil(): int {
        return (int) get_option(self::OPTION_GUARD_UNTIL, 0);
    }

    public static function getRetryAfterSeconds(): int {
        return max(1, self::getGuardUntil() - time());
    }

    public static function getNoticeMessage(): string {
        return 'AV-PvH AI Search is updating. Expensive syncs and write actions are temporarily paused while the new version settles.';
    }

    /**
     * @return array<string,mixed>
     */
    public static function buildJsonErrorPayload(?string $message = null): array {
        return [
            'message' => $message !== null && trim($message) !== '' ? trim($message) : self::getNoticeMessage(),
            'plugin_updating' => true,
            'retry_after' => self::getRetryAfterSeconds(),
        ];
    }

    /**
     * Settings for assets/js/update-pause.js, which explains the pause on the page.
     *
     * @return array<string,mixed>
     */
    public static function buildClientConfig(bool $autoReload = false): array {
        $active = self::isActive();

        return [
            'active' => $active,
            'autoReload' => $autoReload,
            'message' => self::getNoticeMessage(),
            'retryAfter' => $active ? self::getRetryAfterSeconds() : 0,
            'i18n' => [
                'message' => __('AV-PvH AI Search is updating.', 'avpvh-ai-search'),
                /* translators: %d: number of seconds until the update pause ends. */
                'countdown' => __('Try again in %d s.', 'avpvh-ai-search'),
                'ready' => __('The update is done. Reload the page, or try again.', 'avpvh-ai-search'),
                'reloading' => __('The update is done. Reloading the page…', 'avpvh-ai-search'),
                'reload' => __('Reload page', 'avpvh-ai-search'),
            ],
        ];
    }

    /**
     * Load assets/js/update-pause.js with its settings; returns the script handle.
     */
    public static function enqueueClientScript(bool $autoReload = false): string {
        wp_enqueue_script(
            self::CLIENT_SCRIPT_HANDLE,
            AVPVH_SRCH_URL . 'assets/js/update-pause.js',
            ['jquery'],
            AssetVersion::forRelativePath('assets/js/update-pause.js'),
            true
        );
        wp_localize_script(self::CLIENT_SCRIPT_HANDLE, 'gewebAisearchUpdatePause', self::buildClientConfig($autoReload));

        return self::CLIENT_SCRIPT_HANDLE;
    }

    private static function getGuardSeconds(): int {
        $seconds = (int) apply_filters('geweb_aisearch_update_guard_seconds', self::DEFAULT_GUARD_SECONDS);
        return max(15, $seconds);
    }
}
