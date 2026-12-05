<?php
declare(strict_types=1);

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!function_exists('update_user_meta')) { function update_user_meta(int $id, string $key, $value): bool { $GLOBALS['security_user_meta'][$id][$key] = $value; return true; } }
if (!function_exists('delete_user_meta')) { function delete_user_meta(int $id, string $key): bool { unset($GLOBALS['security_user_meta'][$id][$key]); return true; } }
if (!function_exists('wp_generate_password')) { function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return substr(bin2hex(random_bytes($length)), 0, $length); } }
if (!function_exists('wp_nonce_field')) { function wp_nonce_field($action = -1, string $name = '_wpnonce'): void { echo '<input type="hidden" name="' . $name . '" value="nonce">'; } }
if (!function_exists('number_format_i18n')) { function number_format_i18n($number, int $decimals = 0): string { return number_format((float) $number, $decimals); } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($action = -1): string { return 'nonce'; } }
if (!function_exists('plugin_basename')) { function plugin_basename(string $path): string { return basename($path); } }
if (!function_exists('add_shortcode')) { function add_shortcode(string $name, callable $callback): void { $GLOBALS['avpvh_test_shortcodes'][$name] = $callback; } }
if (!function_exists('dbDelta')) { function dbDelta(string $sql): array { $GLOBALS['wpdb']->queries[] = 'dbDelta ' . $sql; return []; } }
