<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Removes plugin data only after credentials have served remote cleanup. */
class UninstallCleanup {
    public static function run(): void {
        $preserve = get_option('geweb_aisearch_preserve_data_on_uninstall', '0') === '1';
        if (!$preserve) {
            self::deleteRemoteStores();
        }
        self::deleteSecrets();
        wp_unschedule_hook('geweb_aisearch_guest_cleanup');
        wp_unschedule_hook('geweb_aisearch_process_post');
        wp_unschedule_hook(PostIndexSyncHelper::CRON_HOOK_SYNC);
        if ($preserve) {
            return;
        }

        global $wpdb;
        foreach (['geweb_ai_post_document_refs', 'geweb_ai_documents', 'geweb_ai_markdown_cache', 'geweb_ai_document_markdown_cache', KeyUsageLedger::TABLE, KeyBrokerReplayStore::TABLE] as $table) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
        }
        foreach (self::getOptionNames('geweb_aisearch_') as $name) {
            delete_option($name);
        }
        delete_option('geweb_ai_workspace_definitions');
        self::deleteTransients('geweb_aisearch_');
        self::deleteTransients('geweb_ai_chat_job_');
        self::deleteMetadata();
    }

    private static function deleteRemoteStores(): void {
        foreach (self::getOptionNames('geweb_aisearch_gemini_store') as $name) {
            if (!preg_match('/^geweb_aisearch_gemini_store(__\w+)?$/D', $name, $matches)) {
                continue;
            }
            try {
                self::deleteRemoteStore((string) get_option($name, ''), (string) ($matches[1] ?? ''));
            } catch (\Throwable $error) {
                // Local cleanup must still finish if remote cleanup is unavailable.
                error_log('geweb-ai-search: remote store cleanup failed during uninstall.');
            }
        }
    }

    private static function deleteRemoteStore(string $storeName, string $suffix): void {
        if (!GeminiResourceName::isStoreName($storeName) || !StoreSiteBinding::isWritable($storeName)) {
            return;
        }
        $keySuffix = str_starts_with($suffix, '__workspacecfg_') ? $suffix : '';
        $encrypted = get_option('geweb_aisearch_api_key_encrypted' . $keySuffix, get_option('geweb_aisearch_api_key_encrypted', ''));
        $apiKey = Encryption::decrypt((string) $encrypted);
        if ($apiKey === '') {
            return;
        }
        wp_remote_request('https://generativelanguage.googleapis.com/v1beta/' . $storeName . '?force=true', [
            'method' => 'DELETE', 'timeout' => 15,
            'headers' => ['x-goog-api-key' => $apiKey],
        ]);
    }

    private static function deleteSecrets(): void {
        foreach (['geweb_aisearch_api_key_encrypted', 'geweb_aisearch_document_ai_service_account_json_encrypted', SharedKeyStore::OPTION_KEYS] as $prefix) {
            foreach (self::getOptionNames($prefix) as $name) {
                delete_option($name);
            }
        }
        delete_transient('geweb_aisearch_document_ai_access_token');
        delete_option('geweb_aisearch_encryption_key');
    }

    /** @return array<int,string> */
    private static function getOptionNames(string $prefix): array {
        global $wpdb;
        return $wpdb->get_col($wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s',
            $wpdb->options, $wpdb->esc_like($prefix) . '%'
        ));
    }

    private static function deleteTransients(string $prefix): void {
        foreach (self::getOptionNames('_transient_' . $prefix) as $name) {
            delete_transient(substr($name, strlen('_transient_')));
        }
        foreach (self::getOptionNames('_transient_timeout_' . $prefix) as $name) {
            delete_option($name);
        }
    }

    private static function deleteMetadata(): void {
        global $wpdb;
        $keys = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
            $wpdb->postmeta, $wpdb->esc_like('geweb_aisearch_') . '%'
        ));
        foreach ($keys as $key) {
            delete_post_meta_by_key($key);
        }
        delete_metadata('user', 0, 'geweb_ai_workspace_memberships', '', true);
        delete_metadata('user', 0, UserGeminiKey::META_KEY, '', true);
        delete_metadata('user', 0, KeyResolver::META_CHOICE, '', true);
    }
}
