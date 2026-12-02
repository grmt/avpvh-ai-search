<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Validated, server-owned directory and broker configuration. */
class KeyTenantConfig {
    private array $data = [];
    private bool $present;
    private string $error = '';

    public function __construct(array $data = [], bool $present = true) {
        $this->present = $present;
        if (!$present) {
            return;
        }
        try {
            $this->validate($data);
            $this->data = $data;
        } catch (\Throwable $error) {
            $this->error = 'AI directory configuration is invalid. Check the tenant configuration file and secret mounts.';
        }
    }

    public static function current(): self {
        $path = (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content') . '/avpvh-ai-tenants.php';
        if (!is_file($path)) {
            return new self([], false);
        }
        try {
            $data = (static function (string $file) {
                // This fixed, server-owned file returns data on every load.
                // require_once returns true on subsequent reads instead of the array.
                return require $file; // NOSONAR -- repeated configuration reads need the returned value.
            })($path);
            return new self(is_array($data) ? $data : []);
        } catch (\Throwable $error) {
            return new self();
        }
    }

    private function validate(array $data): void {
        if (empty($data['tenants']) || !is_array($data['tenants']) || !isset($data['tenants'][$data['site_tenant'] ?? ''])) {
            throw new \UnexpectedValueException();
        }
        foreach ($data['tenants'] as $id => $tenant) {
            $this->validateTenant($id, $tenant, $data['tenants']);
        }
        if (isset($data['directory'])) {
            $this->validateDirectory($data['directory']);
        }
        if (isset($data['broker'])) {
            $this->validateBroker($data['broker'], $data['site_tenant']);
        }
        if (isset($data['broker_sites']) && !is_array($data['broker_sites'])) {
            throw new \UnexpectedValueException();
        }
        foreach ($data['broker_sites'] ?? [] as $id => $site) {
            if (!isset($data['tenants'][$id])) {
                throw new \UnexpectedValueException();
            }
            if (strlen(self::readSecret($site['secret_file'] ?? '')) < 32) {
                throw new \UnexpectedValueException();
            }
        }
    }

    private function validateTenant(string $id, array $tenant, array $tenants): void {
        if (!preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/D', $id) || strlen($id) > 64) {
            throw new \UnexpectedValueException();
        }
        foreach (['admin_group', 'member_group'] as $field) {
            if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $tenant[$field] ?? '')) {
                throw new \UnexpectedValueException();
            }
        }
        $this->assertHttps($tenant['site'] ?? '');
        if (!is_string($tenant['label'] ?? null) || trim($tenant['label']) === '') {
            throw new \UnexpectedValueException();
        }
        $seen = [];
        $current = $id;
        while ($current !== '') {
            if (isset($seen[$current]) || !isset($tenants[$current]) || !is_string($tenants[$current]['parent'] ?? null)) {
                throw new \UnexpectedValueException();
            }
            $seen[$current] = true;
            $current = $tenants[$current]['parent'];
        }
    }

    private function validateDirectory(array $directory): void {
        $url = wp_parse_url($directory['url'] ?? '');
        if (!in_array($url['scheme'] ?? '', ['ldap', 'ldaps'], true) || empty($url['host']) || empty($directory['bind_dn']) || empty($directory['base_dn'])) {
            throw new \UnexpectedValueException();
        }
        self::readSecret($directory['bind_password_file'] ?? '');
    }

    private function validateBroker(array $broker, string $site): void {
        $this->assertHttps($broker['url'] ?? '');
        if (($broker['site'] ?? '') !== $site || !str_ends_with($broker['url'], '/wp-json/avpvh-ai/v1/broker')) {
            throw new \UnexpectedValueException();
        }
        if (strlen(self::readSecret($broker['secret_file'] ?? '')) < 32) {
            throw new \UnexpectedValueException();
        }
    }

    private function assertHttps(string $url): void {
        $parts = wp_parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \UnexpectedValueException();
        }
    }

    /** Read secrets only from fixed, validated configuration, never request input. */
    public static function readSecret(string $path): string {
        $secret = is_readable($path) && is_file($path) ? file_get_contents($path) : false;
        if ($secret === false || trim($secret) === '') {
            throw new \UnexpectedValueException();
        }
        return rtrim($secret, "\r\n");
    }

    public function present(): bool { return $this->present; }
    public function valid(): bool { return $this->present && $this->error === ''; }
    public function error(): string { return $this->error; }
    public function get(string $name, $default = null) { return $this->data[$name] ?? $default; }
    public function fingerprint(): string { return hash('sha256', serialize($this->data)); }

    public static function adminNotice(): void {
        $error = self::current()->error();
        if ($error !== '' && current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }
    }
}
