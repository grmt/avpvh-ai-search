<?php
namespace Geweb\AISearch;

// Exception messages here are plain text for logs and JSON responses; they are
// escaped where they are shown (esc_html in PHP, .text() in JS), not at the throw.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/**
 * The site's Meilisearch server: its URL, its keys and the HTTP requests,
 * shared by the chat archive and the passage index. Searches use the
 * search-only key; the master key is used for indexing only, and only with a
 * pinned URL or a host on the internal network.
 */
class MeilisearchConnection {
    public const OPTION_OWN_SEARCH_KEY = 'geweb_aisearch_meili_search_key_encrypted';

    /**
     * @param mixed $payload
     * @return array<string,mixed>|null
     */
    public function request(string $method, string $path, $payload, bool $admin, bool $allowNotFound = false): ?array {
        $url = $this->getUrl();
        // The master key only goes to a pinned URL or a host on the internal network.
        if ($admin && !self::isPinnedUrl() && !self::isInternalHost((string) wp_parse_url($url, PHP_URL_HOST))) {
            throw new \UnexpectedValueException('Set GEWEB_MEILISEARCH_URL to use a public Meilisearch host for indexing.');
        }
        $key = $admin ? $this->getAdminKey() : $this->getSearchKey();
        $arguments = [
            'method' => $method,
            'timeout' => 180,
            // A redirect would resend the bearer key to another host.
            'redirection' => 0,
            'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
        ];
        if ($payload !== null) {
            $arguments['body'] = wp_json_encode($payload);
        }
        $response = wp_remote_request($url . $path, $arguments);
        if (is_wp_error($response)) {
            throw new MeilisearchException($response->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($allowNotFound && $status === 404) {
            return null;
        }
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new MeilisearchException('Meilisearch request failed with HTTP ' . $status . '.', $status);
        }
        return $decoded;
    }

    /**
     * Wait until Meilisearch has run a task. With $allowIndexNotFound a task
     * that failed because its index does not exist counts as done: deleting
     * an index that is not there yet is accepted first and fails later.
     */
    public function waitForTask(int $taskUid, bool $allowIndexNotFound = false): void {
        if ($taskUid <= 0) {
            throw new MeilisearchException('Meilisearch did not return a task identifier.');
        }
        for ($attempt = 0; $attempt < 120; ++$attempt) {
            $task = $this->request('GET', '/tasks/' . $taskUid, null, true);
            $status = (string) ($task['status'] ?? '');
            if ($status === 'succeeded') {
                return;
            }
            if ($allowIndexNotFound && $status === 'failed' && (string) ($task['error']['code'] ?? '') === 'index_not_found') {
                return;
            }
            if ($status === 'failed' || $status === 'canceled') {
                throw new MeilisearchException('Meilisearch task failed: ' . wp_json_encode($task['error'] ?? []));
            }
            usleep(250000);
        }
        throw new MeilisearchException('Timed out waiting for Meilisearch task ' . $taskUid . '.');
    }

    /** A URL is configured (constant, environment or the site options). */
    public static function isConfigured(): bool {
        return self::configuredUrl() !== '';
    }

    private function getUrl(): string {
        $url = self::configuredUrl();
        if ($url === '') {
            throw new MeilisearchException('Meilisearch URL is not configured.');
        }
        return self::validateUrl($url);
    }

    /** A constant or environment variable wins over the database options. */
    private static function configuredUrl(): string {
        $url = defined('GEWEB_MEILISEARCH_URL') ? (string) constant('GEWEB_MEILISEARCH_URL') : (string) getenv('GEWEB_MEILISEARCH_URL');
        if ($url === '') {
            $settings = get_option('fav_settings', []);
            $url = is_array($settings) ? (string) ($settings['meili_url'] ?? '') : '';
            $url = $url !== '' ? $url : (string) get_option('meili_search_url', '');
        }
        return $url;
    }

    private static function isPinnedUrl(): bool {
        return (defined('GEWEB_MEILISEARCH_URL') ? (string) constant('GEWEB_MEILISEARCH_URL') : (string) getenv('GEWEB_MEILISEARCH_URL')) !== '';
    }

    /** A loopback or private address, or a single-label name such as a Docker service. */
    public static function isInternalHost(string $host): bool {
        $host = trim($host, '[]');
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false && !str_contains($host, '.')) {
            return true;
        }
        // gethostbyname() returns the name itself when it cannot resolve it.
        $address = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : gethostbyname($host);
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Only a plain http(s) base URL: no credentials, query or fragment. */
    public static function validateUrl(string $url): string {
        $parts = wp_parse_url(trim($url));
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \UnexpectedValueException('Meilisearch URL must be a plain http(s) URL.');
        }
        return untrailingslashit(trim($url));
    }

    /**
     * The plugin's own search-only key (created from the Files tab) when there
     * is one, else the site's search key. Never the master key.
     */
    private function getSearchKey(): string {
        $ownKey = Encryption::decrypt((string) get_option(self::OPTION_OWN_SEARCH_KEY, ''));
        $key = $ownKey !== '' ? $ownKey : (string) get_option('meili_search_key', '');
        if ($key === '') {
            throw new \UnexpectedValueException('Meilisearch search key is not configured.');
        }
        return $key;
    }

    /**
     * Create a key that may only search the given indexes, and use it from now
     * on. The site's existing search key is left as it is.
     *
     * @param array<int,string> $indexes
     */
    public function createSearchKey(array $indexes): void {
        $created = $this->request('POST', '/keys', [
            'name' => 'AV-PvH AI Search (search only)',
            'description' => 'Created by AV-PvH AI Search to search ' . implode(', ', $indexes) . '.',
            'actions' => ['search'],
            'indexes' => array_values($indexes),
            'expiresAt' => null,
        ], true);
        $key = is_array($created) ? (string) ($created['key'] ?? '') : '';
        if ($key === '') {
            throw new MeilisearchException('Meilisearch did not return the new key.');
        }
        update_option(self::OPTION_OWN_SEARCH_KEY, Encryption::encrypt($key), false);
    }

    private function getAdminKey(): string {
        $secretPath = '/run/secrets/meilisearch_master_key';
        $key = is_readable($secretPath) ? trim((string) file_get_contents($secretPath)) : '';
        if ($key === '') {
            $key = (string) get_option('meili_admin_key', '');
        }
        if ($key === '') {
            throw new MeilisearchException('Meilisearch admin key is not configured.');
        }
        return $key;
    }
}
