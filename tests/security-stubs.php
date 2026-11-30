<?php
declare(strict_types=1);

// Fixtures used by the security boundary regression tests.
foreach (['MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'YEAR_IN_SECONDS' => 31536000] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}
function get_current_user_id(): int { return $GLOBALS['security_user'] ?? 1; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_user_can(string $cap, ...$args): bool { return user_can(get_current_user_id(), $cap, ...$args); }
function user_can(int $user, string $cap, ...$args): bool { return !empty($GLOBALS['security_caps'][$user][$cap]); }
function get_post(int $id): ?WP_Post { return $GLOBALS['security_posts'][$id] ?? null; }
function get_post_type(int $id): string { return get_post($id)?->post_type ?? ''; }
function get_post_status(int $id): string { return get_post($id)?->post_status ?? ''; }
function get_post_meta(int $id, string $key, bool $single = false) { return $GLOBALS['security_post_meta'][$id][$key] ?? ''; }
function update_post_meta(int $id, string $key, $value): void { $GLOBALS['security_post_meta'][$id][$key] = $value; }
function get_user_meta(int $id, string $key, bool $single = false) { return $GLOBALS['security_user_meta'][$id][$key] ?? ''; }
function wp_parse_url(string $url) { return parse_url($url); }
function wp_http_validate_url(string $url) { return filter_var($url, FILTER_VALIDATE_URL); }
function wp_unslash($value) { return $value; }
function wp_hash(string $value, string $scheme = 'auth'): string { return hash_hmac('md5', $value, wp_salt($scheme)); }
function wp_salt(string $scheme): string { return 'security-test-site-secret-' . $scheme; }
function is_ssl(): bool { return true; }
function apply_filters(string $hook, $value) { return $value; }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function get_bloginfo(string $show): string { return 'UTF-8'; }
function get_users(array $args): array { return []; }
function add_filter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {}
function remove_filter(string $hook, $callback, int $priority = 10): void {}
function wp_json_encode($value) { return json_encode($value); }
function check_ajax_referer(string $action, string $name): void {}
function wp_send_json_error($data = null, int $status = 200): never { throw new RuntimeException('JSON error', $status); }
function set_transient(string $key, $value, int $ttl): bool {
    $GLOBALS['security_transients'][$key] = ['value' => $value, 'expires' => time() + $ttl];
    return true;
}
function get_transient(string $key) {
    $entry = $GLOBALS['security_transients'][$key] ?? [];
    return ($entry['expires'] ?? 0) > time() ? $entry['value'] : false;
}
function delete_transient(string $key): bool { unset($GLOBALS['security_transients'][$key]); return true; }
function add_option(string $key, $value, string $deprecated = '', bool $autoload = true): bool {
    if (array_key_exists($key, $GLOBALS['avpvh_test_options'])) { return false; }
    return update_option($key, $value, $autoload);
}
function wp_load_alloptions(): array { return $GLOBALS['avpvh_test_options']; }
function wp_unschedule_hook(string $hook): void { $GLOBALS['security_removed_hooks'][] = $hook; }
function delete_metadata(string $type, int $id, string $key, $value = '', bool $all = false): void {}
function delete_post_meta_by_key(string $key): void {}
function wp_remote_request(string $url, array $args): array {
    $GLOBALS['security_http'][] = ['url' => $url, 'args' => $args, 'key_present' => get_option('geweb_aisearch_encryption_key') !== false];
    return ['response' => ['code' => 200], 'body' => json_encode(['access_token' => 'issued-access-token', 'expires_in' => 3600])];
}
function wp_remote_post(string $url, array $args): array { return wp_remote_request($url, $args); }
function wp_remote_retrieve_response_code(array $response): int { return $response['response']['code']; }
function wp_remote_retrieve_body(array $response): string { return $response['body']; }
function wp_update_post(array $payload, bool $error = false): int { return $payload['ID']; }
function is_wp_error($value): bool { return false; }
function get_permalink($post): string { return 'https://example.test/?p=' . (is_int($post) ? $post : $post->ID); }
function get_the_title($post): string { return 'Page ' . (is_int($post) ? $post : $post->ID); }
function get_edit_post_link(int $id, string $context): string { return '/edit/' . $id; }

class WP_REST_Request {
    public function __construct(private array $params = []) {}
    public function get_param(string $name) { return $this->params[$name] ?? null; }
    public function has_param(string $name): bool { return array_key_exists($name, $this->params); }
}
class WP_REST_Response {
    public function __construct(public array $data, public int $status) {}
}
class SecurityTestWpdb extends AvpvhTestWpdb {
    public string $postmeta = 'wp_postmeta';
    public array $queries = [];
    public function prepare(string $query, ...$args): string {
        foreach ($args as $arg) {
            $query = preg_replace_callback('/%[isd]/', static fn(array $m): string => $m[0] === '%d' ? (string) (int) $arg : "'" . addslashes((string) $arg) . "'", $query, 1) ?? $query;
        }
        return $query;
    }
    public function get_col(string $query): array {
        if (!preg_match("/option_name LIKE '([^']+)'/", $query, $match)) { return []; }
        $prefix = str_replace(['\\_', '\\%'], ['_', '%'], rtrim(stripslashes($match[1]), '%'));
        return array_values(array_filter(array_keys($GLOBALS['avpvh_test_options']), static fn(string $name): bool => str_starts_with($name, $prefix)));
    }
    public function query(string $query): int {
        $this->queries[] = $query;
        if (!preg_match("/option_name = '([^']+)' AND CAST\\(option_value AS UNSIGNED\\) < (\\d+)/", $query, $match)) {
            return 0;
        }
        $count = (int) get_option($match[1], 0);
        if ($count >= (int) $match[2]) { return 0; }
        update_option($match[1], $count + 1, false);
        return 1;
    }
}
