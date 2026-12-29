<?php
declare(strict_types=1);

use Geweb\AISearch\{
    AdminPageConfigBuilder,
    GroupDataRevision,
    PluginUpdateGuard,
    WP
};
use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!defined('AVPVH_SRCH_URL')) {
    define('AVPVH_SRCH_URL', 'https://example.test/wp-content/plugins/avpvh-ai-search/');
}

if (!function_exists('wp_enqueue_script')) {
    // Same recorder as PassageSearchTest, whichever file defines it first.
    function wp_enqueue_script(string $handle, string $src = '', array $deps = [], $ver = false, $args = []): void {
        $GLOBALS['passage_test_scripts'][$handle] = $src;
    }
}
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(string $handle, string $src = '', array $deps = [], $ver = false): void {}
}
if (!function_exists('wp_localize_script')) {
    function wp_localize_script(string $handle, string $name, array $data): bool { return true; }
}
if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1): string { return 'nonce'; }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string {
        return '00000000-0000-4000-8000-' . substr(md5(uniqid('', true)), 0, 12);
    }
}
if (!function_exists('get_transient')) {
    function get_transient(string $transient) {
        return $GLOBALS['avpvh_test_options']['_transient_' . $transient] ?? false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient(string $transient, $value, int $expiration = 0): bool {
        $GLOBALS['avpvh_test_options']['_transient_' . $transient] = $value;
        return true;
    }
}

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
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['edit_posts' => true, 'manage_options' => true]];
        $GLOBALS['passage_test_scripts'] = [];
        unset($GLOBALS['avpvh_test_referer'], $_GET['geweb_saved'], $_GET['geweb_conflict'], $_POST['geweb_ai_search_group_revision']);
    }

    protected function tearDown(): void {
        unset($GLOBALS['avpvh_test_referer'], $_GET['geweb_saved'], $_GET['geweb_conflict'], $_POST['geweb_ai_search_group_revision']);
    }

    public function testAStaleSaveGoesBackWithTheConflictFlagAndMessage(): void {
        GroupDataRevision::touch();
        $_POST['geweb_ai_search_group_revision'] = 'revision-from-an-old-page';

        $url = WP::saveSettingsAndGetRedirectUrl();

        self::assertStringContainsString('geweb_conflict=1', $url);
        self::assertStringNotContainsString('geweb_saved', $url);
        self::assertStringContainsString('changed shared AI settings', (string) get_transient(WP::CONFLICT_NOTICE_TRANSIENT . '1'));
    }

    public function testASuccessfulSaveGoesBackWithTheSavedFlag(): void {
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['avpvh_test_referer'] = 'https://example.test/wp-admin/admin.php?page=geweb-ai-search&geweb_tab=general';

        $url = WP::saveSettingsAndGetRedirectUrl();

        self::assertStringContainsString('geweb_tab=general', $url);
        self::assertStringContainsString('geweb_saved=1', $url);
    }

    public function testSaveSettingsChecksTheNonceAndRedirectsAfterSaving(): void {
        $result = $this->saveRequest(['user' => 1, 'referer' => 'https://example.test/wp-admin/admin.php?page=geweb-ai-search']);

        self::assertSame('geweb_ai_search_save_settings', $result['nonce']);
        self::assertStringContainsString('geweb_saved=1', (string) $result['redirect']);
    }

    public function testSaveSettingsRefusesUsersWithoutTheCapability(): void {
        $result = $this->saveRequest(['user' => 2]);

        self::assertSame('Insufficient permissions', $result['error'] ?? '');
        self::assertNull($result['redirect']);
    }

    public function testTheClientScriptIsLoadedWithItsHandle(): void {
        $handle = PluginUpdateGuard::enqueueClientScript(true);

        self::assertSame(PluginUpdateGuard::CLIENT_SCRIPT_HANDLE, $handle);
        self::assertStringEndsWith('assets/js/update-pause.js', $GLOBALS['passage_test_scripts'][$handle] ?? '');
    }

    public function testTheDashboardLoadsTheClientScriptBeforeTheAdminScript(): void {
        $wp = (new ReflectionClass(WP::class))->newInstanceWithoutConstructor();

        $wp->enqueueAdminScripts('toplevel_page_geweb-ai-search');

        $handles = array_keys($GLOBALS['passage_test_scripts']);
        self::assertContains(PluginUpdateGuard::CLIENT_SCRIPT_HANDLE, $handles);
        self::assertLessThan(array_search('geweb-ai-search-admin', $handles, true), array_search(PluginUpdateGuard::CLIENT_SCRIPT_HANDLE, $handles, true));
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

    /** A separate request runs saveSettings() through to its exit. */
    private function saveRequest(array $input): array {
        $coverage = PHPUnit\Runner\CodeCoverage::instance();
        $environment = getenv();
        $environment['AVPVH_TEST_REQUEST_COVERAGE'] = $coverage->isActive() ? '1' : '0';
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/settings-save-request.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if ($coverage->isActive()) {
            self::assertArrayHasKey('coverage', $result, 'The child must use the parent coverage driver.');
            $coverage->codeCoverage()->append(RawCodeCoverageData::fromXdebugWithoutPathCoverage($result['coverage']));
        }

        return $result;
    }

    private function makeBuilder(): AdminPageConfigBuilder {
        $noop = static fn() => '';
        return new AdminPageConfigBuilder($noop, $noop, $noop, static fn(): array => [], $noop, $noop, static fn(): bool => true);
    }
}
