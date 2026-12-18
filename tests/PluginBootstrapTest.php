<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the plugin bootstrap file defines matching version metadata and
 * registers hooks safely (while staying inactive if the legacy plugin is active).
 */
final class PluginBootstrapTest extends TestCase {
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBootstrapDefinesMatchingVersionAndRegistersHooks(): void {
        self::stubBootstrapWordPressFunctions([]);

        $actions = [];
        $GLOBALS['bootstrap_actions'] = &$actions;
        $GLOBALS['bootstrap_activation_hooks'] = [];
        $GLOBALS['bootstrap_deactivation_hooks'] = [];

        require dirname(__DIR__) . '/avpvh-ai-search.php';

        self::assertTrue(defined('AVPVH_SRCH_VERSION'));

        $pluginSource = (string) file_get_contents(dirname(__DIR__) . '/avpvh-ai-search.php');
        self::assertMatchesRegularExpression('/^\s*Version:\s*' . preg_quote(AVPVH_SRCH_VERSION, '/') . '\s*$/m', $pluginSource);

        $readmeSource = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');
        self::assertMatchesRegularExpression('/^\s*Stable tag:\s*' . preg_quote(AVPVH_SRCH_VERSION, '/') . '\s*$/m', $readmeSource);

        self::assertArrayHasKey('plugins_loaded', $actions);
        self::assertCount(1, $GLOBALS['bootstrap_activation_hooks']);
        self::assertCount(1, $GLOBALS['bootstrap_deactivation_hooks']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBootstrapStaysInactiveWhenLegacyGewebPluginIsActive(): void {
        self::stubBootstrapWordPressFunctions(['geweb-ai-search/geweb-ai-search.php']);

        $actions = [];
        $GLOBALS['bootstrap_actions'] = &$actions;

        require dirname(__DIR__) . '/avpvh-ai-search.php';

        self::assertFalse(defined('AVPVH_SRCH_VERSION'));
        self::assertArrayHasKey('admin_notices', $actions);
        self::assertArrayNotHasKey('plugins_loaded', $actions);
    }

    /**
     * @param array<int,string> $activePlugins
     */
    private static function stubBootstrapWordPressFunctions(array $activePlugins): void {
        $GLOBALS['avpvh_test_options']['active_plugins'] = $activePlugins;

        if (!function_exists('is_multisite')) {
            function is_multisite(): bool {
                return false;
            }
        }
        if (!function_exists('plugin_dir_path')) {
            function plugin_dir_path(string $file): string {
                return dirname($file) . '/';
            }
        }
        if (!function_exists('plugin_dir_url')) {
            function plugin_dir_url(string $file): string {
                return 'https://example.test/wp-content/plugins/avpvh-ai-search/';
            }
        }
        if (!function_exists('add_action')) {
            function add_action(string $hook, $callback, int $priority = 10, int $acceptedArgs = 1): void {
                $GLOBALS['bootstrap_actions'][$hook] = $callback;
            }
        }
        if (!function_exists('register_activation_hook')) {
            function register_activation_hook(string $file, $callback): void {
                $GLOBALS['bootstrap_activation_hooks'][] = $callback;
            }
        }
        if (!function_exists('register_deactivation_hook')) {
            function register_deactivation_hook(string $file, $callback): void {
                $GLOBALS['bootstrap_deactivation_hooks'][] = $callback;
            }
        }
    }
}
