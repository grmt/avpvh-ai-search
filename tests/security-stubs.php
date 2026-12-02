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
function get_post($id = null): ?WP_Post { return $GLOBALS['security_posts'][(int) $id] ?? null; }
function get_post_type(int $id): string { return get_post($id)?->post_type ?? ''; }
function get_post_status(int $id): string { return get_post($id)?->post_status ?? ''; }
function get_post_meta(int $id, string $key, bool $single = false) { return $GLOBALS['security_post_meta'][$id][$key] ?? ''; }
function update_post_meta(int $id, string $key, $value): void { $GLOBALS['security_post_meta'][$id][$key] = $value; }
function get_user_meta(int $id, string $key, bool $single = false) { return $GLOBALS['security_user_meta'][$id][$key] ?? ''; }
function wp_parse_url(string $url, int $component = -1) { return parse_url($url, $component); }
function wp_http_validate_url(string $url) { return filter_var($url, FILTER_VALIDATE_URL); }
function wp_unslash($value) { return $value; }
function wp_hash(string $value, string $scheme = 'auth'): string { return hash_hmac('md5', $value, wp_salt($scheme)); }
function wp_salt(string $scheme): string { return 'security-test-site-secret-' . $scheme; }
function is_ssl(): bool { return true; }
function apply_filters(string $hook, $value, ...$args) { return $value; }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function get_bloginfo(string $show): string { return 'UTF-8'; }
function get_users(array $args): array { return $GLOBALS['security_users'] ?? []; }
function add_filter(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {}
function remove_filter(string $hook, $callback, int $priority = 10): void {}
function wp_json_encode($value) { return json_encode($value); }
function check_ajax_referer(string $action, string $name): void {}
function wp_send_json_error($data = null, int $status = 200): never { $GLOBALS['security_json_error'] = $data; throw new RuntimeException('JSON error', $status); }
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
function wp_remote_request(string $url, array $args) {
    $GLOBALS['security_http'][] = ['url' => $url, 'args' => $args, 'key_present' => get_option('geweb_aisearch_encryption_key') !== false];
    if (!empty($GLOBALS['security_http_responses'])) {
        return array_shift($GLOBALS['security_http_responses']);
    }
    return ['response' => ['code' => 200], 'body' => json_encode(['access_token' => 'issued-access-token', 'expires_in' => 3600])];
}
function wp_remote_post(string $url, array $args) { return wp_remote_request($url, $args); }
function wp_remote_retrieve_response_code(array $response): int { return $response['response']['code']; }
function wp_remote_retrieve_body(array $response): string { return $response['body']; }
function wp_update_post(array $payload, bool $error = false): int { return $payload['ID']; }
if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
        public function get_error_data(): array { return $this->data; }
        public function get_error_message(): string { return $this->message; }
    }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
if (!function_exists('esc_attr__')) { function esc_attr__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES); } }
if (!function_exists('selected')) {
    function selected($selected, $current = true, bool $display = true): string {
        $result = (string) $selected === (string) $current ? " selected='selected'" : '';
        if ($display) {
            echo $result;
        }
        return $result;
    }
}
function get_permalink($post = 0): string { return 'https://example.test/?p=' . (is_int($post) ? $post : $post->ID); }
function get_the_title($post = 0): string { return 'Page ' . (is_int($post) ? $post : $post->ID); }
function get_edit_post_link($id = 0, string $context = 'display'): string { return '/edit/' . (int) $id; }

// Stubs for the audit hardening tests.
if (!function_exists('is_post_type_viewable')) { function is_post_type_viewable($type): bool { return !in_array($type, $GLOBALS['security_hidden_types'] ?? [], true); } }
if (!function_exists('post_password_required')) { function post_password_required($post = null): bool { return (get_post((int) $post)?->post_password ?? '') !== ''; } }
if (!function_exists('wp_get_post_parent_id')) { function wp_get_post_parent_id($post): int { return get_post((int) $post)?->post_parent ?? 0; } }
if (!function_exists('wp_is_uuid')) { function wp_is_uuid($uuid, $version = null): bool { return is_string($uuid) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid) === 1; } }
if (!function_exists('is_serialized')) { function is_serialized($data): bool { return is_string($data) && preg_match('/^([adObis]:|N;)/', trim($data)) === 1; } }
if (!function_exists('wp_cache_delete')) { function wp_cache_delete($key, $group = ''): bool { return true; } }
if (!function_exists('sanitize_textarea_field')) { function sanitize_textarea_field($value): string { return trim(strip_tags((string) $value)); } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($value): string { return trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)) ?? ''); } }
if (!function_exists('esc_url_raw')) { function esc_url_raw($url): string { return (string) $url; } }
if (!function_exists('get_post_field')) { function get_post_field(string $field, $post) { return get_post((int) $post)?->$field ?? ''; } }
if (!function_exists('get_the_excerpt')) { function get_the_excerpt($post = null): string { return ''; } }
if (!function_exists('wp_trim_words')) { function wp_trim_words(string $text, int $words = 55): string { return implode(' ', array_slice(explode(' ', $text), 0, $words)); } }
if (!function_exists('wp_send_json_success')) { function wp_send_json_success($data = null, int $status = 200): never { $GLOBALS['security_json'] = $data; throw new RuntimeException('JSON success', $status); } }

if (!class_exists('WP_User')) {
    class WP_User {
        public string $user_email = '';
        public function __construct(public int $ID = 0, public string $display_name = '') {}
    }
}
if (!function_exists('get_userdata')) { function get_userdata(int $id) {
    if ($id <= 0) { return false; }
    $user = new WP_User($id, 'User ' . $id);
    $user->user_email = $GLOBALS['security_user_emails'][$id] ?? '';
    return $user;
} }
if (!function_exists('get_locale')) { function get_locale(): string { return $GLOBALS['security_locale'] ?? 'en_US'; } }
if (!function_exists('is_singular')) { function is_singular($types = ''): bool { return ($GLOBALS['security_the_id'] ?? 0) > 0 || ($GLOBALS['security_queried'] ?? 0) > 0; } }
if (!function_exists('do_action')) { function do_action(string $hook, ...$args): void { $GLOBALS['security_actions_done'][] = [$hook, $args]; } }
if (!function_exists('add_action')) { function add_action(string $hook, $callback, int $priority = 10, int $args = 1): void { $GLOBALS['security_actions'][$hook] = $callback; $GLOBALS['security_action_callbacks'][$hook][] = $callback; } }
class WP_REST_Request {
    private string $method = 'GET';
    private string $route = '';
    private string $body = '';
    private array $headers = [];
    public function __construct(private array $params = []) {}
    public function set_method(string $method): void { $this->method = $method; }
    public function get_method(): string { return $this->method; }
    public function set_route(string $route): void { $this->route = $route; }
    public function get_route(): string { return $this->route; }
    public function set_body(string $body): void { $this->body = $body; }
    public function get_body(): string { return $this->body; }
    public function set_header(string $name, string $value): void { $this->headers[strtolower($name)] = $value; }
    public function get_header(string $name): string { return $this->headers[strtolower($name)] ?? ''; }
    public function get_param(string $name) { return $this->params[$name] ?? null; }
    public function has_param(string $name): bool { return array_key_exists($name, $this->params); }
}
class WP_REST_Response {
    public function __construct(public array $data, public int $status = 200) {}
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
        if (preg_match("/SET option_value = CAST\\(option_value AS UNSIGNED\\) - 1 WHERE option_name = '([^']+)'/", $query, $release)) {
            $count = (int) get_option($release[1], 0);
            if ($count <= 0) { return 0; }
            update_option($release[1], $count - 1, false);
            return 1;
        }
        if (!preg_match("/option_name = '([^']+)' AND CAST\\(option_value AS UNSIGNED\\) < (\\d+)/", $query, $match)) {
            return 0;
        }
        $count = (int) get_option($match[1], 0);
        if ($count >= (int) $match[2]) { return 0; }
        update_option($match[1], $count + 1, false);
        return 1;
    }
}

if (!function_exists('dbDelta')) {
    function dbDelta(string $sql): array { $GLOBALS['security_schema_queries'][] = $sql; $GLOBALS['wpdb']->queries[] = 'dbDelta ' . $sql; return []; }
}

if (!function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args, bool $override = false): bool {
        $GLOBALS['security_rest_routes'][$namespace . $route] = $args;
        return true;
    }
}
