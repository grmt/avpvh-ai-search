<?php
declare(strict_types=1);

use Geweb\AISearch\{
    AdminPageConfigBuilder,
    PluginUpdateGuard,
    WP
};
use PHPUnit\Framework\TestCase;

if (!function_exists('wp_get_referer')) {
    function wp_get_referer() {
        return $GLOBALS['avpvh_test_referer'] ?? false;
    }
}
if (!function_exists('remove_query_arg')) {
    function remove_query_arg($keys, $url = '') {
        $keys = (array) $keys;
        $parts = explode('?', (string) $url, 2);
        if (count($parts) < 2) {
            return $parts[0];
        }
        parse_str($parts[1], $query);
        foreach ($keys as $key) {
            unset($query[$key]);
        }
        return $query === [] ? $parts[0] : $parts[0] . '?' . http_build_query($query);
    }
}

/**
 * Feedback after Save Settings, and the notice for the pause after an update.
 */
final class SettingsFeedbackTest extends TestCase {
    protected function setUp(): void {
        $GLOBALS['avpvh_test_options'] = [];
        unset($GLOBALS['avpvh_test_referer'], $_GET['geweb_saved'], $_GET['geweb_conflict']);
    }

    protected function tearDown(): void {
        unset($GLOBALS['avpvh_test_referer'], $_GET['geweb_saved'], $_GET['geweb_conflict']);
    }

    public function testSaveRedirectsBackToTheFormWithOnlyTheSavedFlag(): void {
        $GLOBALS['avpvh_test_referer'] = 'https://example.test/wp-admin/admin.php?page=geweb-ai-search&geweb_tab=prompts&geweb_conflict=1';

        $url = WP::buildSettingsRedirectUrl('geweb_saved');

        self::assertStringContainsString('geweb_tab=prompts', $url);
        self::assertStringContainsString('geweb_saved=1', $url);
        self::assertStringNotContainsString('geweb_conflict', $url);
    }

    public function testConflictRedirectDropsAnEarlierSavedFlag(): void {
        $GLOBALS['avpvh_test_referer'] = 'https://example.test/wp-admin/admin.php?page=geweb-ai-search&geweb_saved=1';

        $url = WP::buildSettingsRedirectUrl('geweb_conflict');

        self::assertStringContainsString('geweb_conflict=1', $url);
        self::assertStringNotContainsString('geweb_saved', $url);
    }

    public function testSaveWithoutRefererReturnsToTheSettingsPage(): void {
        $url = WP::buildSettingsRedirectUrl('geweb_saved');

        self::assertStringContainsString('admin.php?page=geweb-ai-search', $url);
        self::assertStringContainsString('geweb_saved=1', $url);
    }

    public function testResultFlagsAreRemovedFromTheAddressBar(): void {
        $args = WP::addRemovableQueryArgs(['message']);

        self::assertSame(['message', 'geweb_saved', 'geweb_conflict'], $args);
    }

    public function testSavedFlagIsReadFromTheUrl(): void {
        $builder = $this->makeBuilder();
        $method = new ReflectionMethod(AdminPageConfigBuilder::class, 'wasSettingsSaveRedirect');

        self::assertFalse($method->invoke($builder));
        $_GET['geweb_saved'] = '1';
        self::assertTrue($method->invoke($builder));
    }

    public function testClientConfigDuringThePause(): void {
        update_option('geweb_aisearch_update_guard_until', time() + 40, false);

        $config = PluginUpdateGuard::buildClientConfig(true);

        self::assertTrue($config['active']);
        self::assertTrue($config['autoReload']);
        self::assertGreaterThan(0, $config['retryAfter']);
        self::assertLessThanOrEqual(40, $config['retryAfter']);
        self::assertSame(PluginUpdateGuard::getNoticeMessage(), $config['message']);
        self::assertStringContainsString('%d', $config['i18n']['countdown']);
        self::assertNotSame('', $config['i18n']['reload']);
    }

    public function testClientConfigOutsideThePause(): void {
        update_option('geweb_aisearch_update_guard_until', time() - 5, false);

        $config = PluginUpdateGuard::buildClientConfig();

        self::assertFalse($config['active']);
        self::assertFalse($config['autoReload']);
        self::assertSame(0, $config['retryAfter']);
    }

    private function makeBuilder(): AdminPageConfigBuilder {
        $noop = static fn() => '';
        return new AdminPageConfigBuilder($noop, $noop, $noop, static fn(): array => [], $noop, $noop, static fn(): bool => true);
    }
}
