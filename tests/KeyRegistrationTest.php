<?php
declare(strict_types=1);
use Geweb\AISearch\{GuestAccess, KeyBrokerController, KeyManagementController, KeyTenantConfig, WP};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';

if (!function_exists('plugin_basename')) {
    function plugin_basename(string $path): string { return basename($path); }
}
if (!function_exists('add_shortcode')) {
    function add_shortcode(string $name, callable $callback): void { $GLOBALS['avpvh_test_shortcodes'][$name] = $callback; }
}

/** Exercise application bootstrap, not just controllers constructed in isolation. */
final class KeyRegistrationTest extends TestCase {
    public function testWordPressRegistersKeyNoticesAndAuthenticatedEndpoints(): void {
        $saved = [];
        foreach (['security_user', 'security_caps', 'security_actions', 'security_action_callbacks', 'avpvh_test_shortcodes', 'security_scheduled', 'avpvh_test_options'] as $name) {
            $saved[$name] = $GLOBALS[$name] ?? null;
        }
        $GLOBALS['security_user'] = 2;
        $GLOBALS['security_caps'] = [];
        $GLOBALS['security_actions'] = [];
        $GLOBALS['security_action_callbacks'] = [];
        try {
            new WP();
            self::assertContains([KeyTenantConfig::class, 'adminNotice'], $GLOBALS['security_action_callbacks']['admin_notices']);
            self::assertContains([KeyBrokerController::class, 'register'], $GLOBALS['security_action_callbacks']['rest_api_init']);
            foreach (['geweb_choose_gemini_key', 'geweb_request_gemini_key', 'geweb_shared_key_admin'] as $action) {
                self::assertInstanceOf(KeyManagementController::class, $GLOBALS['security_actions']['wp_ajax_' . $action][0]);
                try {
                    $GLOBALS['security_actions']['wp_ajax_nopriv_' . $action]();
                    self::fail('An anonymous request must be refused.');
                } catch (RuntimeException $error) {
                    self::assertSame(401, $error->getCode());
                    self::assertSame('Log in to use the search.', $GLOBALS['security_json_error']['message']);
                }
            }
        } finally {
            foreach ($saved as $name => $value) { $GLOBALS[$name] = $value; }
        }
    }
}
