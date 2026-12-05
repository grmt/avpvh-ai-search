<?php
/** Local wp-env fixture; never run against an external WordPress site. */
$host = wp_parse_url(home_url(), PHP_URL_HOST);
if (!in_array($host, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('This fixture requires a local test site.');
}
$mode = $args[0] ?? 'setup';
$configPath = WP_CONTENT_DIR . '/avpvh-ai-tenants.php';
$muPath = WP_CONTENT_DIR . '/mu-plugins/ai-broker-e2e.php';
$user = get_user_by('login', 'admin');
$backupName = 'geweb_aisearch_broker_e2e_backup';
if ($mode === 'cleanup') {
    $backup = get_option($backupName);
    if (is_array($backup)) {
        update_user_meta($user->ID, 'avpvh_directory_subject', $backup['subject']);
        update_user_meta($user->ID, 'geweb_aisearch_active_key', $backup['choice']);
        unlink($configPath);
        unlink($muPath);
        delete_option($backupName);
    }
    return;
}
if (file_exists($configPath) || file_exists($muPath)) {
    throw new RuntimeException('An existing tenant configuration must not be overwritten.');
}
update_option($backupName, ['subject' => get_user_meta($user->ID, 'avpvh_directory_subject', true), 'choice' => get_user_meta($user->ID, 'geweb_aisearch_active_key', true)], false);
$config = [
    'site_tenant' => 'child',
    'tenants' => ['child' => ['parent' => '', 'label' => 'Fixture group', 'member_group' => 'fixture-members', 'admin_group' => 'fixture-admins', 'site' => 'https://child.example.test']],
    'broker' => ['url' => 'https://root.example.test/wp-json/avpvh-ai/v1/broker', 'site' => 'child', 'secret_file' => $configPath],
];
file_put_contents($configPath, '<?php return ' . var_export($config, true) . ';');
if (!is_dir(dirname($muPath))) { mkdir(dirname($muPath), 0777, true); }
file_put_contents($muPath, <<<'MU'
<?php
add_filter('pre_http_request', static function ($response, $args, $url) {
    if (!str_starts_with($url, 'https://root.example.test/wp-json/avpvh-ai/v1/broker/')) {
        return $response;
    }
    $body = basename($url) === 'keys'
        ? ['keys' => [['id' => 'kfixture', 'label' => 'Fixture budget', 'group_label' => 'Fixture group'], ['id' => 'kother', 'label' => 'Another budget', 'group_label' => 'Fixture group']], 'request_nodes' => [['id' => 'tenant:child', 'label' => 'Fixture group']]]
        : ['id' => 'rfixture', 'status' => 'pending'];
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode($body)];
}, 10, 3);
MU);
update_user_meta($user->ID, 'avpvh_directory_subject', 'child/fixture-user');
delete_user_meta($user->ID, 'geweb_aisearch_active_key');
