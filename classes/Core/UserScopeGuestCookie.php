<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Resolves and persists the anonymous guest scope cookie.
 */
class UserScopeGuestCookie {
    public static function resolve(string $cookieName, int $ttlSeconds): string {
        $cookieValue = self::read($cookieName);
        if ($cookieValue !== '') {
            return $cookieValue;
        }

        $generated = bin2hex(random_bytes(16));
        $payload = $generated . '.' . (time() + $ttlSeconds);
        self::persist($cookieName, $payload . '.' . self::sign($cookieName, $payload), $ttlSeconds);

        return $generated;
    }

    private static function read(string $cookieName): string {
        $rawValue = isset($_COOKIE[$cookieName]) ? wp_unslash($_COOKIE[$cookieName]) : '';
        $value = is_string($rawValue) ? trim($rawValue) : '';
        if (!preg_match('/^([a-f0-9]{32})\.([0-9]{1,12})\.([a-f0-9]{64})$/D', $value, $matches)) {
            return '';
        }

        $payload = $matches[1] . '.' . $matches[2];
        if ((int) $matches[2] <= time() || !hash_equals(self::sign($cookieName, $payload), $matches[3])) {
            return '';
        }
        return $matches[1];
    }

    private static function sign(string $cookieName, string $payload): string {
        return hash_hmac('sha256', $cookieName . ':' . $payload, wp_salt('auth'));
    }

    private static function persist(string $cookieName, string $value, int $ttlSeconds): void {
        if ($value === '') {
            return;
        }

        $_COOKIE[$cookieName] = $value;

        if (headers_sent()) {
            return;
        }

        $expires = time() + $ttlSeconds;
        $path = defined('COOKIEPATH') && is_string(COOKIEPATH) && COOKIEPATH !== '' ? COOKIEPATH : '/';
        $domain = defined('COOKIE_DOMAIN') ? (string) COOKIE_DOMAIN : '';
        $secure = is_ssl();

        if (PHP_VERSION_ID >= 70300) {
            setcookie($cookieName, $value, [
                'expires' => $expires,
                'path' => $path,
                'domain' => $domain,
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            return;
        }

        setcookie($cookieName, $value, $expires, $path . '; samesite=Lax', $domain, $secure, true);
    }
}
