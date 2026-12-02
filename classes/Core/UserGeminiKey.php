<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * A user's own Gemini API key: their AI answers are billed to it, not to the
 * site. Stored encrypted in user meta and never sent back to the browser.
 */
class UserGeminiKey {
    public const META_KEY = 'geweb_aisearch_user_api_key_encrypted';
    private const MODELS_URL = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1';

    public static function get(int $userId): string {
        if ($userId <= 0) {
            return '';
        }
        $stored = get_user_meta($userId, self::META_KEY, true);
        return is_string($stored) && $stored !== '' ? Encryption::decrypt($stored) : '';
    }

    public static function has(int $userId): bool {
        return self::get($userId) !== '';
    }

    /** The last four characters, to recognise the key without showing it. */
    public static function hint(int $userId): string {
        $key = self::get($userId);
        return $key !== '' ? '…' . substr($key, -4) : '';
    }

    public static function save(int $userId, string $apiKey): void {
        update_user_meta($userId, self::META_KEY, Encryption::encrypt($apiKey));
    }

    public static function delete(int $userId): void {
        delete_user_meta($userId, self::META_KEY);
    }

    /** Trimmed key if it looks like one, else ''. */
    public static function normalize(string $apiKey): string {
        $apiKey = trim($apiKey);
        return preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $apiKey) === 1 ? $apiKey : '';
    }

    /** What a user sees when a request with their own key failed; the upstream text stays in the log. */
    public static function explainFailure(string $error): string {
        switch (GeminiModelRules::extractHttpCodeFromMessage($error)) {
            case 400:
            case 401:
            case 403:
                return __('Your Gemini key was rejected. Update it under "Your Gemini key".', 'avpvh-ai-search');
            case 429:
                return __('Your Gemini quota is used up. Try again later, or raise your limit in Google AI Studio.', 'avpvh-ai-search');
            default:
                return __('The AI request failed. Please try again.', 'avpvh-ai-search');
        }
    }

    /** Asks Google whether the key works; returns an error message, or '' when it does. */
    public static function validate(string $apiKey): string {
        $response = wp_remote_get(self::MODELS_URL, [
            'headers' => ['x-goog-api-key' => $apiKey],
            'timeout' => 15,
        ]);
        if (is_wp_error($response)) {
            return __('Google could not be reached to check the key. Please try again.', 'avpvh-ai-search');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 200) {
            return '';
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $message = is_array($body) ? trim((string) ($body['error']['message'] ?? '')) : '';
        return $message !== ''
            /* translators: %s: error message from Google */
            ? sprintf(__('Google rejected the key: %s', 'avpvh-ai-search'), $message)
            : __('Google rejected the key.', 'avpvh-ai-search');
    }
}
