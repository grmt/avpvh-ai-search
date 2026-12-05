<?php
declare(strict_types=1);

// Run a complete request, including its exit, and report its observable result.
$coverageDriver = '';
if (getenv('AVPVH_TEST_REQUEST_COVERAGE') === '1') {
    if (function_exists('pcov\start') && ini_get('pcov.enabled')) {
        $coverageDriver = 'pcov';
        \pcov\start();
    } elseif (function_exists('xdebug_start_code_coverage')) {
        $coverageDriver = 'xdebug';
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
    }
}
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../shared-key-stubs.php';

function get_header(): void { echo '<header>Site header</header>'; }
function get_footer(): void { echo '<footer>Site footer</footer>'; }
function wp_safe_redirect(string $url): bool { $GLOBALS['test_redirect'] = $url; return true; }
function wp_die(string $message, string $title = '', array $args = []): never {
    throw new RuntimeException($message, $args['response'] ?? 500);
}

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$GLOBALS['security_user'] = $input['user'];
$GLOBALS['security_caps'] = [];
$GLOBALS['security_user_meta'] = [4 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'admin']]]];
$GLOBALS['security_users'] = [new WP_User(4, 'Board admin')];
$GLOBALS['avpvh_test_options'] = [Geweb\AISearch\KeyUsageLedger::SCHEMA_OPTION => '2', 'geweb_ai_workspace_definitions' => ['board' => ['workspace_id' => 'board', 'name' => 'Board']]];
$GLOBALS['wpdb'] = new wpdb();
$GLOBALS['wpdb']->script = [['/^SHOW TABLES LIKE/', 'wp_geweb_ai_key_usage']];
if (!empty($input['seed_key'])) {
    (new Geweb\AISearch\SharedKeyStore())->addKey('<budget>', 'ws:board', 'test-key-never-rendered', 4);
}
$_GET = $input['get'] ?? [];
$_POST = $input['post'] ?? [];
$response = ['status' => 200];
ob_start();
register_shutdown_function(static function () use (&$response, $coverageDriver): void {
    $response['body'] = ob_get_clean();
    $response['redirect'] = $GLOBALS['test_redirect'] ?? null;
    $response['keys'] = (new Geweb\AISearch\SharedKeyStore())->keys();
    if ($coverageDriver === 'pcov') {
        \pcov\stop();
        $response['coverage'] = \pcov\collect();
    } elseif ($coverageDriver === 'xdebug') {
        $response['coverage'] = xdebug_get_code_coverage();
        xdebug_stop_code_coverage();
    }
    echo json_encode($response, JSON_THROW_ON_ERROR);
});
$controller = new Geweb\AISearch\KeyManagementController(validate: static fn(string $key): string => '');
try {
    if ($input['action'] === 'page') {
        $controller->maybeRenderPage();
    } else {
        $controller->handleAdminForm();
    }
} catch (Throwable $error) {
    $response['status'] = $error->getCode();
    $response['error'] = $error->getMessage();
}
