<?php
namespace Geweb\AISearch;

// Exception messages are escaped where the UI presents them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/**
 * Resolves the currently configured AI provider.
 */
class ProviderFactory {
    public const OPTION_PROVIDER = 'geweb_aisearch_provider';
    public const PROVIDER_GEMINI = 'gemini';
    public const PROVIDER_CHATGPT = 'chatgpt';

    /**
     * @return AIProviderInterface
     */
    public static function make(): AIProviderInterface {
        return new Gemini();
    }

    /** Which key the last makeForCurrentUser() chose: 'own', a shared key id, or '' for the site's key. */
    private static string $lastKeyId = '';

    /**
     * The provider for the current user's AI answers: with the key they use
     * (their own or a shared one) over the shared passage index, else the
     * site's key and store.
     */
    public static function makeForCurrentUser(string $kind = 'chat'): AIProviderInterface {
        $resolved = (new KeyResolver())->resolve(get_current_user_id(), $kind);
        self::$lastKeyId = $resolved['key_id'] ?? '';
        if (isset($resolved['transport'])) {
            return new Gemini('', new PassageContext(), $resolved['transport']);
        }
        if ($resolved === null && KeyTenantConfig::current()->present()) {
            throw new ConfigurationException(__('Choose an available Gemini key under "Your Gemini key".', 'avpvh-ai-search'));
        }
        return $resolved !== null ? new Gemini($resolved['api_key'], new PassageContext()) : new Gemini();
    }

    public static function lastKeyId(): string {
        return self::$lastKeyId;
    }

    /**
     * @return string
     */
    public static function getConfiguredProviderKey(): string {
        $provider = (string) get_option(self::OPTION_PROVIDER, self::PROVIDER_GEMINI);

        if (!in_array($provider, [self::PROVIDER_GEMINI], true)) {
            return self::PROVIDER_GEMINI;
        }

        return $provider;
    }

    /**
     * @return array<string,string>
     */
    public static function getAvailableProviders(): array {
        return [
            self::PROVIDER_GEMINI => 'Google Gemini',
        ];
    }
}
