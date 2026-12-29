<?php
declare(strict_types=1);

// Run Save Settings as a complete request, including its exit, and report where it redirects.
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
require_once __DIR__ . '/../SettingsFeedbackTest.php';
require_once __DIR__ . '/../scripted-wpdb.php';

function check_admin_referer(string $action): bool {
    $GLOBALS['test_checked_nonce'] = $action;
    return true;
}
function wp_safe_redirect(string $url): bool { $GLOBALS['test_redirect'] = $url; return true; }
function wp_die(string $message, string $title = '', array $args = []): never {
    throw new RuntimeException($message, $args['response'] ?? 500);
}

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$GLOBALS['security_user'] = $input['user'];
$GLOBALS['security_caps'] = [1 => ['manage_options' => true]];
$GLOBALS['avpvh_test_options'] = [];
$GLOBALS['avpvh_test_referer'] = $input['referer'] ?? false;
$GLOBALS['wpdb'] = new wpdb();
$_GET = [];
$_POST = [];
$response = ['status' => 200];
ob_start();
register_shutdown_function(static function () use (&$response, $coverageDriver): void {
    $response['body'] = ob_get_clean();
    $response['redirect'] = $GLOBALS['test_redirect'] ?? null;
    $response['nonce'] = $GLOBALS['test_checked_nonce'] ?? null;
    if ($coverageDriver === 'pcov') {
        \pcov\stop();
        $response['coverage'] = \pcov\collect();
    } elseif ($coverageDriver === 'xdebug') {
        $response['coverage'] = xdebug_get_code_coverage();
        xdebug_stop_code_coverage();
    }
    echo json_encode($response, JSON_THROW_ON_ERROR);
});
try {
    (new ReflectionClass(Geweb\AISearch\WP::class))->newInstanceWithoutConstructor()->saveSettings();
} catch (Throwable $error) {
    $response['status'] = $error->getCode();
    $response['error'] = $error->getMessage();
}
