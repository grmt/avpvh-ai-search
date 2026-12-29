<?php
declare(strict_types=1);

use Geweb\AISearch\{
    AdminPageConfigBuilder,
    AdminPageRenderer,
    AdminSettingsManager,
    Encryption,
    Gemini,
    GeminiStoreClient,
    GeminiStoreEmbeddingModel,
    GeminiStoreListTable,
    StoreSiteBinding,
    UserScope
};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!defined('WEEK_IN_SECONDS')) {
    define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS);
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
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
if (!function_exists('delete_transient')) {
    function delete_transient(string $transient): bool {
        unset($GLOBALS['avpvh_test_options']['_transient_' . $transient]);
        return true;
    }
}
if (!function_exists('current_time')) {
    function current_time(string $type = 'mysql'): string|int {
        return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s');
    }
}
if (!function_exists('selected')) {
    function selected($selected, $current = true, bool $display = true): string {
        $out = (string) $selected === (string) $current ? " selected='selected'" : '';
        if ($display) {
            echo $out;
        }
        return $out;
    }
}
if (!function_exists('checked')) {
    function checked($checked, $current = true, bool $display = true): string {
        $out = (string) $checked === (string) $current ? " checked='checked'" : '';
        if ($display) {
            echo $out;
        }
        return $out;
    }
}
if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true): string {
        $out = '<input type="hidden" name="' . esc_attr($name) . '" value="nonce">';
        if ($display) {
            echo $out;
        }
        return $out;
    }
}
if (!function_exists('admin_url')) {
    function admin_url(string $path = ''): string {
        return 'https://example.test/wp-admin/' . ltrim($path, '/');
    }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, string $url = ''): string {
        return is_array($args) ? $url . '?' . http_build_query($args) : $url;
    }
}
if (!function_exists('esc_textarea')) {
    function esc_textarea(string $text): string {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('get_post_types')) {
    function get_post_types(array $args = [], string $output = 'names'): array {
        return [];
    }
}
if (!function_exists('get_permalink')) {
    function get_permalink(int $postId = 0): string {
        return 'https://example.test/?p=' . $postId;
    }
}
if (!function_exists('get_edit_post_link')) {
    function get_edit_post_link(int $postId = 0): string {
        return 'https://example.test/wp-admin/post.php?post=' . $postId;
    }
}
if (!function_exists('get_post_status')) {
    function get_post_status(int $postId = 0): string {
        return 'publish';
    }
}
if (!function_exists('wp_date')) {
    function wp_date(string $format, ?int $timestamp = null): string {
        return gmdate($format, $timestamp ?? time());
    }
}
if (!function_exists('get_page_by_path')) {
    function get_page_by_path(string $path) {
        return null;
    }
}
if (!function_exists('wp_insert_post')) {
    function wp_insert_post(array $postarr, bool $wp_error = false): int {
        return 0;
    }
}

if (!class_exists('WP_List_Table')) {
    class WP_List_Table {
        /** @var array<int,mixed> */
        public $items = [];
        /** @var array<int,mixed> */
        protected $_column_headers = [];
        /** @param array<string,mixed> $args */
        public function __construct(array $args = []) {}
    }
}

/**
 * Verifies Gemini File Search Store embedding model selection, API payload,
 * store overview parsing, admin table display, and recreate-store handling.
 */
final class GeminiStoreEmbeddingModelTest extends TestCase {
    private wpdb $db;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['manage_options' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_actions_done'] = [];
        $GLOBALS['avpvh_test_options'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $_POST = [];
        $_GET = [];

        $this->db = new wpdb();
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
        ];
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void {
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
        $_GET = [];
    }

    public function testNormalizationConfigurationFormattingAndSettingsRow(): void {
        $options = GeminiStoreEmbeddingModel::getSupportedOptions();
        self::assertArrayHasKey(GeminiStoreEmbeddingModel::MODEL_MULTIMODAL, $options);
        self::assertArrayHasKey(GeminiStoreEmbeddingModel::MODEL_TEXT, $options);

        self::assertSame('models/gemini-embedding-2', GeminiStoreEmbeddingModel::normalize('gemini-embedding-2'));
        self::assertSame('models/gemini-embedding-2', GeminiStoreEmbeddingModel::normalize('models/gemini-embedding-2'));
        self::assertSame('models/gemini-embedding-001', GeminiStoreEmbeddingModel::normalize('gemini-embedding-001'));
        self::assertSame('', GeminiStoreEmbeddingModel::normalize(''));
        self::assertSame('', GeminiStoreEmbeddingModel::normalize('models/unknown-embedder'));

        // Defaults to multimodal when unset, saves valid choice, falls back on invalid choice.
        self::assertSame(GeminiStoreEmbeddingModel::MODEL_MULTIMODAL, GeminiStoreEmbeddingModel::getConfigured());
        self::assertSame(GeminiStoreEmbeddingModel::MODEL_TEXT, GeminiStoreEmbeddingModel::saveConfigured('gemini-embedding-001'));
        self::assertSame(GeminiStoreEmbeddingModel::MODEL_TEXT, GeminiStoreEmbeddingModel::getConfigured());
        self::assertSame(GeminiStoreEmbeddingModel::MODEL_MULTIMODAL, GeminiStoreEmbeddingModel::saveConfigured('invalid-model'));
        self::assertSame(GeminiStoreEmbeddingModel::MODEL_MULTIMODAL, GeminiStoreEmbeddingModel::getConfigured());

        self::assertSame('gemini-embedding-2', GeminiStoreEmbeddingModel::formatShortLabel('models/gemini-embedding-2'));
        self::assertSame('gemini-embedding-001', GeminiStoreEmbeddingModel::formatShortLabel('gemini-embedding-001'));
        self::assertSame('—', GeminiStoreEmbeddingModel::formatShortLabel(''));

        ob_start();
        GeminiStoreEmbeddingModel::renderSettingsRow(GeminiStoreEmbeddingModel::MODEL_MULTIMODAL, 'models/gemini-embedding-001');
        $html = (string) ob_get_clean();
        self::assertStringContainsString('name="geweb_ai_search_store_embedding_model"', $html);
        self::assertStringContainsString('value="models/gemini-embedding-2" selected="selected"', $html);
        self::assertStringContainsString('Active store embedding model: <code>gemini-embedding-001</code>', $html);

        ob_start();
        GeminiStoreEmbeddingModel::renderSettingsRow(GeminiStoreEmbeddingModel::MODEL_TEXT, '');
        $htmlWithoutActive = (string) ob_get_clean();
        self::assertStringContainsString('value="models/gemini-embedding-001" selected="selected"', $htmlWithoutActive);
        self::assertStringNotContainsString('Active store embedding model:', $htmlWithoutActive);
    }

    public function testGeminiStoreClientSendsEmbeddingModelAndParsesOverview(): void {
        $requests = [];
        $scopedOptions = [];
        $client = new GeminiStoreClient(
            'https://generativelanguage.googleapis.com/v1beta',
            'test-key',
            [
                'option_store' => 'geweb_aisearch_gemini_store',
                'option_stores_cache' => 'geweb_aisearch_gemini_stores_cache',
                'option_stores_cache_time' => 'geweb_aisearch_gemini_stores_cache_time',
                'option_stores_cache_error' => 'geweb_aisearch_gemini_stores_cache_error',
                'option_store_documents_cache' => 'geweb_aisearch_gemini_store_documents_cache',
                'option_store_documents_cache_time' => 'geweb_aisearch_gemini_store_documents_cache_time',
            ],
            [
                'get_scoped_option' => static function (string $name, $default = false) use (&$scopedOptions) {
                    return array_key_exists($name, $scopedOptions) ? $scopedOptions[$name] : $default;
                },
                'update_scoped_option' => static function (string $name, $value) use (&$scopedOptions): bool {
                    $scopedOptions[$name] = $value;
                    return true;
                },
                'delete_scoped_option' => static function (string $name) use (&$scopedOptions): bool {
                    unset($scopedOptions[$name]);
                    return true;
                },
                'make_request' => static function (string $url, $body = null, string $method = 'GET') use (&$requests): array {
                    $requests[] = [$method, $url, $body];
                    if ($method === 'POST' && str_ends_with($url, '/fileSearchStores')) {
                        return ['name' => 'fileSearchStores/newstore-abc123'];
                    }
                    if ($method === 'GET' && str_ends_with($url, '/fileSearchStores')) {
                        return [
                            'fileSearchStores' => [
                                [
                                    'name' => 'fileSearchStores/newstore-abc123',
                                    'displayName' => 'WebsiteSearch-New',
                                    'embeddingModel' => 'models/gemini-embedding-2',
                                ],
                                [
                                    'name' => 'fileSearchStores/oldstore-xyz789',
                                    'display_name' => 'WebsiteSearch-Old',
                                    'embedding_model' => 'models/gemini-embedding-001',
                                ],
                            ],
                        ];
                    }
                    return ['documents' => []];
                },
            ]
        );

        self::assertTrue($client->createStore('WebsiteSearch', 'models/gemini-embedding-2'));
        self::assertSame('models/gemini-embedding-2', $requests[0][2]['embedding_model'] ?? null);

        // Creating without embeddingModel omits the field for default compatibility.
        $requests = [];
        $scopedOptions['geweb_aisearch_gemini_store'] = '';
        self::assertTrue($client->createStore('WebsiteSearch'));
        self::assertArrayNotHasKey('embedding_model', $requests[0][2]);

        $overview = $client->getStoreOverview(true);
        self::assertCount(2, $overview);
        self::assertSame('models/gemini-embedding-2', $overview[0]['embedding_model']);
        self::assertSame('models/gemini-embedding-001', $overview[1]['embedding_model']);
    }

    public function testGeminiStoreListTableRendersAndSortsEmbeddingModelColumn(): void {
        $table = new GeminiStoreListTable();
        $columns = $table->get_columns();
        self::assertSame('Embedding Model', $columns['embedding_model'] ?? null);

        $sortable = (new ReflectionMethod(GeminiStoreListTable::class, 'get_sortable_columns'))->invoke($table);
        self::assertSame(['embedding_model', false], $sortable['embedding_model'] ?? null);

        $colMethod = new ReflectionMethod(GeminiStoreListTable::class, 'column_default');
        self::assertSame('<code>gemini-embedding-2</code>', $colMethod->invoke($table, ['embedding_model' => 'models/gemini-embedding-2'], 'embedding_model'));
        self::assertSame('—', $colMethod->invoke($table, ['embedding_model' => ''], 'embedding_model'));
        self::assertSame('fileSearchStores/a', $colMethod->invoke($table, ['name' => 'fileSearchStores/a'], 'name'));

        $_GET['orderby'] = 'embedding_model';
        $_GET['order'] = 'desc';
        $sorted = (new ReflectionMethod(GeminiStoreListTable::class, 'sortItems'))->invoke($table, [
            ['name' => 'fileSearchStores/a', 'embedding_model' => 'models/gemini-embedding-001'],
            ['name' => 'fileSearchStores/b', 'embedding_model' => 'models/gemini-embedding-2'],
        ]);
        self::assertSame('fileSearchStores/b', $sorted[0]['name']);
    }

    public function testAdminSettingsManagerRecreatesStoreWithSelectedEmbeddingModelWithoutReenteringKey(): void {
        (new Encryption())->saveApiKey('saved-gemini-key');
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store', 'fileSearchStores/old-store', false);
        StoreSiteBinding::bind('fileSearchStores/old-store');

        $manager = new AdminSettingsManager();
        $handleMethod = new ReflectionMethod(AdminSettingsManager::class, 'handleSubmittedApiKey');

        // Saving only the embedding model without create_store checkbox persists the choice without calling API.
        $_POST = ['geweb_ai_search_store_embedding_model' => 'models/gemini-embedding-001'];
        $handleMethod->invoke($manager);
        self::assertSame('models/gemini-embedding-001', GeminiStoreEmbeddingModel::getConfigured());
        self::assertCount(0, $GLOBALS['security_http']);

        // Checking Create a New Store WITHOUT re-entering the API key recreates the store with the selected embedder.
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 200], 'body' => (string) json_encode(['name' => 'fileSearchStores/multimodal-store'])],
            ['response' => ['code' => 200], 'body' => '{}'],
        ];
        $_POST = [
            'geweb_ai_search_store_embedding_model' => 'models/gemini-embedding-2',
            'geweb_ai_search_create_store' => '1',
        ];
        $handleMethod->invoke($manager);
        $createReq = $GLOBALS['security_http'][0] ?? null;
        self::assertIsArray($createReq);
        $createPayload = json_decode((string) ($createReq['args']['body'] ?? ''), true);
        self::assertSame('models/gemini-embedding-2', $createPayload['embedding_model'] ?? null);
        self::assertSame('fileSearchStores/multimodal-store', UserScope::getSharedSearchScopedOption('geweb_aisearch_gemini_store', ''));

        // Submitting a new API key with failing validation aborts store creation cleanly.
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 403], 'body' => '{"error":{"message":"bad key"}}'],
        ];
        $_POST = [
            'geweb_gemini_token' => 'bad-new-key',
            'geweb_ai_search_create_store' => '1',
        ];
        $handleMethod->invoke($manager);
        self::assertCount(1, $GLOBALS['security_http']);
        self::assertSame('fileSearchStores/multimodal-store', UserScope::getSharedSearchScopedOption('geweb_aisearch_gemini_store', ''));
    }

    public function testConfigBuilderExposesActiveAndConfiguredEmbeddingModels(): void {
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store', 'fileSearchStores/active-store', false);
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_stores_cache', [
            ['name' => 'fileSearchStores/other-store', 'embedding_model' => 'models/gemini-embedding-001'],
            ['name' => 'fileSearchStores/active-store', 'embedding_model' => 'models/gemini-embedding-2'],
        ], false);
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_stores_cache_time', time(), false);
        GeminiStoreEmbeddingModel::saveConfigured('models/gemini-embedding-001');

        $gemini = new Gemini();
        self::assertSame('models/gemini-embedding-2', GeminiStoreEmbeddingModel::findActiveStoreEmbeddingModel($gemini));

        // Missing active match returns empty string.
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store', 'fileSearchStores/missing-store', false);
        self::assertSame('', GeminiStoreEmbeddingModel::findActiveStoreEmbeddingModel($gemini));

        // Missing store name returns empty string.
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store', '', false);
        self::assertSame('', GeminiStoreEmbeddingModel::findActiveStoreEmbeddingModel($gemini));

        $noop = static fn() => '';
        $builder = new AdminPageConfigBuilder($noop, $noop, $noop, static fn(): array => [], $noop, $noop, static fn(): bool => true);
        $providerContext = (new ReflectionMethod(AdminPageConfigBuilder::class, 'buildProviderContext'))->invoke($builder, $gemini);
        self::assertSame('', $providerContext['activeStoreEmbeddingModel']);
        self::assertSame('models/gemini-embedding-001', $providerContext['selectedStoreEmbeddingModel']);
        self::assertArrayHasKey('models/gemini-embedding-2', $providerContext['storeEmbeddingModelOptions']);

        // Render the admin settings template end-to-end with an active store to verify the Store Embedding Model row.
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store', 'fileSearchStores/active-store', false);
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store_documents_cache', ['fileSearchStores/active-store' => []], false);
        UserScope::updateSharedSearchScopedOption('geweb_aisearch_gemini_store_documents_cache_time', ['fileSearchStores/active-store' => time()], false);
        UserScope::updateGroupScopedOption('geweb_aisearch_referenced_documents_cache', [], false);
        UserScope::updateGroupScopedOption('geweb_aisearch_referenced_documents_cache_time', time(), false);
        // Coming back from Save Settings shows a confirmation; during the
        // update pause the notice carries the id update-pause.js reuses.
        $_GET['geweb_saved'] = '1';
        update_option('geweb_aisearch_update_guard_until', time() + 30, false);
        $context = $builder->build();
        unset($_GET['geweb_saved']);
        update_option('geweb_aisearch_update_guard_until', 0, false);
        ob_start();
        (new AdminPageRenderer())->render($context);
        $pageHtml = (string) ob_get_clean();
        self::assertStringContainsString('Settings saved.', $pageHtml);
        self::assertStringContainsString('id="geweb-ai-update-pause-notice"', $pageHtml);
        self::assertStringContainsString('geweb_ai_search_store_embedding_model', $pageHtml);
        self::assertStringContainsString('Active store embedding model: <code>gemini-embedding-2</code>', $pageHtml);
        self::assertStringContainsString('geweb_ai_search_create_store', $pageHtml);
    }
}
