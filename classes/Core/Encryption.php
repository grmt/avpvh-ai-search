<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Encryption service for sensitive data
 *
 * Uses libsodium for secure encryption/decryption
 */
class Encryption {
    /**
     * Option key for encryption key storage
     */
    private const OPTION_KEY = 'geweb_aisearch_encryption_key';

    private const API_KEY = 'geweb_aisearch_api_key_encrypted';

    /**
     * Encrypt data using libsodium
     *
     * @param string $data Data to encrypt
     * @return string Base64 encoded encrypted data
     */
    public static function encrypt(string $data): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        /** @psalm-suppress TaintedHardcodedSecret -- GEWEB_AISEARCH_ENCRYPTION_KEY is an operator-configured wp-config.php constant or env var, not hardcoded in plugin source. */
        $encrypted = sodium_crypto_secretbox($data, $nonce, self::getHashKey());
        return base64_encode($nonce . $encrypted);
    }

    /**
     * Decrypt data using libsodium
     *
     * @param string $encrypted Base64 encoded encrypted data
     * @return string Decrypted data or empty string on failure
     */
    public static function decrypt(string $encrypted): string {
        if(empty($encrypted)){
            return '';
        }

        $decoded = base64_decode($encrypted, true);
        if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }

        $nonce = mb_substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit');
        $ciphertext = mb_substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit');

        /** @psalm-suppress TaintedHardcodedSecret -- GEWEB_AISEARCH_ENCRYPTION_KEY is an operator-configured wp-config.php constant or env var, not hardcoded in plugin source. */
        $decrypted = sodium_crypto_secretbox_open($ciphertext, $nonce, self::getHashKey());
        return $decrypted !== false ? $decrypted : '';
    }

    /**
     * Get or generate encryption key
     *
     * @return string Binary encryption key
     */
    private static function getHashKey(): string {
        $configured = defined('GEWEB_AISEARCH_ENCRYPTION_KEY')
            ? constant('GEWEB_AISEARCH_ENCRYPTION_KEY')
            : getenv('GEWEB_AISEARCH_ENCRYPTION_KEY');
        if ($configured !== false && $configured !== '') {
            return self::decodeKey((string) $configured);
        }

        $key = get_option(self::OPTION_KEY);
        if (!$key) {
            // add_option() fails when a parallel request created the key first:
            // then use that one, so no secret is encrypted with a lost key.
            $generated = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
            if (!add_option(self::OPTION_KEY, $generated, '', false)) {
                wp_cache_delete(self::OPTION_KEY, 'options');
                $existing = (string) get_option(self::OPTION_KEY, '');
                if ($existing !== '') {
                    $generated = $existing;
                } else {
                    // An empty stored value is no key: replace it.
                    update_option(self::OPTION_KEY, $generated, false);
                }
            }
            $key = $generated;
        }
        return self::decodeKey((string) $key);
    }

    private static function decodeKey(string $encoded): string {
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text configuration error, escaped by its caller.
            throw new \UnexpectedValueException('GEWEB_AISEARCH_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        }
        return $key;
    }

    /**
     * Save encrypted API key to options
     *
     * @param string $apiKey Plain API key
     * @return bool Success status
     */
    public function saveApiKey(string $apiKey): bool {
        $apiKey = trim($apiKey);
        return empty($apiKey) ? false : UserScope::updateWorkspaceConfigOption(self::API_KEY, $this->encrypt($apiKey));
    }

    /**
     * Get decrypted API key from options
     *
     * @return string|null Decrypted API key or null if not found
     */
    public function getApiKey(): string {
        $encryptedApiKey = UserScope::getWorkspaceConfigOption(self::API_KEY, '');
        return is_string($encryptedApiKey) ? $this->decrypt($encryptedApiKey) : '';
    }
}
