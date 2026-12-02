<?php
declare(strict_types=1);

use Geweb\AISearch\{MeilisearchConnection, AdminPageConfigBuilder, Encryption, GuestAccess, MarkdownCacheStore, ReferencedDocumentMarkdownCacheStore, WorkspaceMembershipService, AiChatJobStore, ConversationAjaxController, ConversationManager, FrontendAiPromptManager, Gemini, GeminiStoreClient, GeminiStoreClientException, GeminiUploadClient, GeminiVisionClient, GuestRateLimiter, ImageOcrService, ReferencedDocumentGeminiUploadService, SimpleFileListSupport, UserScope, WP, WPAjaxTrait, XlsxMarkdownExtractor};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

if (!function_exists('add_action')) { function add_action(string $hook, $callback, int $priority = 10, int $args = 1): void { $GLOBALS['security_actions'][$hook] = $callback; } }
if (!function_exists('wp_next_scheduled')) { function wp_next_scheduled(string $hook, array $args = []) { return $GLOBALS['security_scheduled'][$hook] ?? false; } }
if (!function_exists('wp_schedule_event')) { function wp_schedule_event(int $time, string $recurrence, string $hook, array $args = [], bool $wpError = false): bool { $GLOBALS['security_scheduled'][$hook] = $time; return true; } }
if (!function_exists('delete_expired_transients')) { function delete_expired_transients(bool $force = false): void { $GLOBALS['security_expired_cleanups'] = ($GLOBALS['security_expired_cleanups'] ?? 0) + 1; } }
if (!function_exists('wp_check_invalid_utf8')) { function wp_check_invalid_utf8(string $text, bool $strip = false): string { return $text; } }
if (!function_exists('wp_kses_allowed_html')) { function wp_kses_allowed_html(string $context = ''): array { return ['p' => [], 'div' => [], 'ul' => [], 'span' => [], 'sup' => []]; } }
if (!function_exists('wp_kses')) { function wp_kses(string $content, array $allowed): string { return strip_tags($content, array_keys($allowed)); } }
if (!function_exists('wp_delete_file')) { function wp_delete_file(string $file): void { @unlink($file); } }

/**
 * Endpoint and helper behaviour behind the audit fixes.
 */
final class AuditEndpointsTest extends TestCase {
    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_scheduled'] = [];
        $GLOBALS['avpvh_test_options'] = [];
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        $_POST = [];
        $_GET = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        putenv('GEWEB_MEILISEARCH_URL');
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
        $_GET = [];
        putenv('GEWEB_MEILISEARCH_URL');
    }

    private static function expectJsonError(callable $call): int {
        try {
            $call();
        } catch (RuntimeException $response) {
            if ($response->getMessage() === 'JSON error') {
                return $response->getCode();
            }
            throw $response;
        }
        self::fail('Expected a JSON error response.');
    }

    public function testConversationEndpointsNeedWorkspaceAccess(): void {
        $GLOBALS['security_user'] = 0;
        $controller = new ConversationAjaxController(new ConversationManager());
        foreach (['ajaxGetFrontendConversations', 'ajaxGetFrontendConversation', 'ajaxSaveFrontendConversation', 'ajaxFrontendRenameConversation', 'ajaxFrontendDeleteConversation'] as $method) {
            self::assertSame(403, self::expectJsonError([$controller, $method]), $method);
        }
    }

    public function testTemporaryMarkdownFileIsPrivateAndExclusive(): void {
        $service = (new ReflectionClass(ReferencedDocumentGeminiUploadService::class))->newInstanceWithoutConstructor();
        $create = new ReflectionMethod($service, 'createTemporaryMarkdownFile');
        $path = $create->invoke($service, "# Title\n");

        self::assertStringEndsWith('.md', $path);
        self::assertSame("# Title\n", file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);
        (new ReflectionMethod($service, 'deleteTemporaryMarkdownFile'))->invoke($service, $path);
        self::assertFileDoesNotExist($path);
    }

    public function testOcrOnlyForImagesOfPublicPosts(): void {
        $hasPublicParent = new ReflectionMethod(ImageOcrService::class, 'hasPublicParent');
        $image = new WP_Post();
        $GLOBALS['security_posts'][10] = $image;
        self::assertTrue($hasPublicParent->invoke(null, 10));

        $parent = new WP_Post();
        $GLOBALS['security_posts'][11] = $parent;
        $image->post_parent = 11;
        self::assertTrue($hasPublicParent->invoke(null, 10));
        $parent->post_password = 'secret';
        self::assertFalse($hasPublicParent->invoke(null, 10));
        $parent->post_password = '';
        $parent->post_status = 'private';
        self::assertFalse($hasPublicParent->invoke(null, 10));
        unset($GLOBALS['security_posts'][11]);
        self::assertFalse($hasPublicParent->invoke(null, 10));
    }

    public function testMeilisearchUrlAndSearchKeyConfiguration(): void {
        $service = new MeilisearchConnection();
        $getUrl = new ReflectionMethod($service, 'getUrl');
        $getSearchKey = new ReflectionMethod($service, 'getSearchKey');

        update_option('meili_search_url', 'http://from-option:7700/');
        self::assertSame('http://from-option:7700', $getUrl->invoke($service));
        update_option('fav_settings', ['meili_url' => 'http://from-settings:7700']);
        self::assertSame('http://from-settings:7700', $getUrl->invoke($service));
        putenv('GEWEB_MEILISEARCH_URL=https://pinned.example:7700');
        self::assertSame('https://pinned.example:7700', $getUrl->invoke($service));

        try {
            $getSearchKey->invoke($service);
            self::fail('A missing search key must not fall back to the master key.');
        } catch (UnexpectedValueException $error) {
            self::assertStringContainsString('search key', $error->getMessage());
        }
        update_option('meili_search_key', 'search-only');
        self::assertSame('search-only', $getSearchKey->invoke($service));
    }

    public function testGuestCleanupIsScheduledAndRemovesLegacyScopes(): void {
        GuestRateLimiter::registerHooks();
        self::assertArrayHasKey('geweb_aisearch_guest_cleanup', $GLOBALS['security_scheduled']);
        $scheduledAt = $GLOBALS['security_scheduled']['geweb_aisearch_guest_cleanup'];
        GuestRateLimiter::registerHooks();
        self::assertSame($scheduledAt, $GLOBALS['security_scheduled']['geweb_aisearch_guest_cleanup']);

        update_option('geweb_aisearch_conversations__guest_abc', ['old']);
        update_option('geweb_aisearch_conversations__user_1', ['keep']);
        $GLOBALS['wpdb'] = new class extends SecurityTestWpdb {
            public function get_col(string $query): array {
                return str_contains($query, 'guest')
                    ? array_values(array_filter(array_keys($GLOBALS['avpvh_test_options']), static fn(string $name): bool => str_contains($name, '__guest_')))
                    : [];
            }
        };
        GuestRateLimiter::cleanup();
        self::assertFalse(get_option('geweb_aisearch_conversations__guest_abc'));
        self::assertSame(['keep'], get_option('geweb_aisearch_conversations__user_1'));
        self::assertGreaterThan(0, $GLOBALS['security_expired_cleanups']);
    }

    public function testStoredMessagesDropOversizedExtras(): void {
        $manager = new ConversationManager();
        $normalize = new ReflectionMethod($manager, 'normalizeConversationMessage');
        $big = str_repeat('m', 19000);
        $message = $normalize->invoke($manager, [
            'role' => 'model',
            'content' => '<p>Answer</p>',
            'meta' => array_fill(0, 20, $big),
            'sources' => array_fill(0, 30, ['title' => $big]),
        ]);
        self::assertSame([], $message['meta']);
        self::assertLessThanOrEqual(262144, strlen(json_encode($message['sources'])));
        self::assertNotEmpty($message['sources']);
        self::assertNull($normalize->invoke($manager, ['role' => 'user', 'content' => '']));

        $limit = new ReflectionMethod($manager, 'enforceStoredContextLimits');
        $messages = array_fill(0, 3, ['role' => 'model', 'content' => 'x', 'sources' => [str_repeat('s', 900000)]]);
        self::assertCount(2, $limit->invoke($manager, $messages));
    }

    public function testGeminiResourceNamesAreValidatedBeforeRequests(): void {
        $gemini = (new ReflectionClass(Gemini::class))->newInstanceWithoutConstructor();
        foreach (['fileSearchStores/a/documents/../x', 'fileSearchStores/a', 'models/x', 'fileSearchStores/a/documents/b?key=1'] as $name) {
            try {
                $gemini->deleteDocument($name);
                self::fail('Accepted ' . $name);
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid Gemini document name.', $error->getMessage());
            }
        }

        $upload = new GeminiUploadClient('https://api.test', 'https://upload.test', 'key', [], []);
        $this->assertThrowsInvalid(static fn() => $upload->deleteDocument('fileSearchStores/a/../../files'));

        $store = new GeminiStoreClient('https://api.test', 'key', [], []);
        $this->expectException(GeminiStoreClientException::class);
        $store->deleteStoreByResourceName('fileSearchStores/../files');
    }

    private function assertThrowsInvalid(callable $call): void {
        try {
            $call();
            self::fail('Expected an invalid resource name to be refused.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Invalid Gemini', $error->getMessage());
        }
    }

    public function testUploadUrlMustBeGooglesUploadHost(): void {
        GeminiVisionClient::assertGoogleUploadUrl('https://generativelanguage.googleapis.com/upload/v1beta/files?upload_id=1');
        foreach (['http://generativelanguage.googleapis.com/x', 'https://evil.example/x', 'https://generativelanguage.googleapis.com.evil.example/x', 'nonsense'] as $url) {
            try {
                GeminiVisionClient::assertGoogleUploadUrl($url);
                self::fail('Accepted ' . $url);
            } catch (UnexpectedValueException $error) {
                self::assertStringContainsString('unexpected upload URL', $error->getMessage());
            }
        }
    }

    public function testConflictNoticeComesFromTheServerNotTheUrl(): void {
        $builder = (new ReflectionClass(AdminPageConfigBuilder::class))->newInstanceWithoutConstructor();
        $notice = new ReflectionMethod($builder, 'getConflictNotice');
        $_GET['geweb_conflict'] = '<b>Injected text</b>';
        self::assertSame('', $notice->invoke($builder));
        set_transient(WP::CONFLICT_NOTICE_TRANSIENT . '1', 'Settings changed in another tab.', 60);
        self::assertSame('Settings changed in another tab.', $notice->invoke($builder));
        self::assertSame('', $notice->invoke($builder));
        unset($_GET['geweb_conflict']);
        self::assertSame('', $notice->invoke($builder));
    }

    public function testChatEndpointsRejectLongPromptsAndForeignJobs(): void {
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        $store = new class extends AiChatJobStore {
            public array $jobs = [];
            public function read(string $jobId): ?array { return $this->jobs[$jobId] ?? null; }
        };
        $ajax = new class($store) {
            use WPAjaxTrait;
            private FrontendAiPromptManager $frontendAiPromptManager;
            public function __construct(public $aiChatJobStore) {
                $this->frontendAiPromptManager = new FrontendAiPromptManager();
            }
        };

        $_POST = ['messages' => [['role' => 'user', 'content' => 'Hi']], 'temporary_prompt' => str_repeat('p', 8001)];
        self::assertSame(400, self::expectJsonError([$ajax, 'ajaxAiChat']));
        $_POST['temporary_prompt'] = 'See https://example.test';
        self::assertSame(400, self::expectJsonError([$ajax, 'ajaxAiChat']));

        $_POST = ['job_id' => ''];
        self::assertSame(400, self::expectJsonError([$ajax, 'ajaxGetAiChatJob']));
        $store->jobs['j1'] = ['id' => 'j1', 'owner_scope' => 'someone-else', 'status' => 'completed'];
        $_POST = ['job_id' => 'j1'];
        self::assertSame(404, self::expectJsonError([$ajax, 'ajaxGetAiChatJob']));

        $store->jobs['j2'] = ['id' => 'j2', 'owner_scope' => UserScope::getCurrentUserScopeKey(), 'status' => 'error', 'error_meta' => ['request_attempts' => 3]];
        $_POST = ['job_id' => 'j2'];
        try {
            $ajax->ajaxGetAiChatJob();
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }
        self::assertSame([], $GLOBALS['security_json']['meta']);

        // A member asking with their own key learns that Google refused that key.
        $store->jobs['j3'] = ['id' => 'j3', 'owner_scope' => UserScope::getCurrentUserScopeKey(), 'status' => 'error', 'own_key' => true, 'error_message' => 'Gemini API error (HTTP code 403)'];
        $_POST = ['job_id' => 'j3'];
        try {
            $ajax->ajaxGetAiChatJob();
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }
        self::assertStringContainsString('Your Gemini key was rejected', $GLOBALS['security_json']['message']);

        // Without the site's key shared and without a key of their own, a member may not ask.
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '0');
        $_POST = ['messages' => [['role' => 'user', 'content' => 'Hi']]];
        self::assertSame(403, self::expectJsonError([$ajax, 'ajaxAiChat']));
        self::assertSame('missing_key', $GLOBALS['security_json_error']['code']);

        $GLOBALS['security_user'] = 0;
        self::assertSame(403, self::expectJsonError([$ajax, 'ajaxGetAiChatJob']));
    }

    public function testFileListPathsStayInsideUploads(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        @mkdir($dir . '/lists', 0777, true);
        file_put_contents($dir . '/lists/minutes.pdf', '%PDF-1.4');
        if (!is_link($dir . '/lists/alias.pdf')) {
            symlink($dir . '/lists/minutes.pdf', $dir . '/lists/alias.pdf');
        }
        $support = new SimpleFileListSupport();

        $resolved = $support->resolveSimpleFileListRecordPath('lists/minutes.pdf');
        self::assertSame(wp_normalize_path((string) realpath($dir . '/lists/minutes.pdf')), $resolved['file_path']);
        self::assertStringEndsWith('/wp-content/uploads/lists/minutes.pdf', $resolved['file_url']);
        self::assertNull($support->resolveSimpleFileListRecordPath('lists/alias.pdf'));
        self::assertNull($support->resolveSimpleFileListRecordPath('../wp-config.php'));
    }

    public function testSpreadsheetsWithTooManyEntriesAreRefused(): void {
        $path = sys_get_temp_dir() . '/many-entries-' . bin2hex(random_bytes(5)) . '.xlsx';
        $files = [];
        for ($index = 0; $index <= 2048; $index++) {
            $files['xl/e' . $index . '.xml'] = 'x';
        }
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $archive->buildFromIterator(new ArrayIterator(array_map(static function (string $content): string {
            $file = tempnam(sys_get_temp_dir(), 'xl');
            file_put_contents($file, $content);
            return $file;
        }, $files)));
        unset($archive);
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        (new ReflectionMethod(XlsxMarkdownExtractor::class, 'listArchiveEntries'))->invoke(new XlsxMarkdownExtractor(), $path);
    }

    public function testVisitorsAlwaysGetLoginRequired(): void {
        $handled = 0;
        GuestAccess::registerFrontendAjax('geweb_search', static function () use (&$handled): void { $handled++; });
        self::assertArrayHasKey('wp_ajax_geweb_search', $GLOBALS['security_actions']);
        $guestSearch = $GLOBALS['security_actions']['wp_ajax_nopriv_geweb_search'];

        self::assertSame(401, self::expectJsonError($guestSearch));
        update_option('geweb_aisearch_allow_guests', '1');
        self::assertSame(401, self::expectJsonError($guestSearch));
        self::assertFalse(GuestAccess::allowed());
        self::assertSame(0, $handled);
        ($GLOBALS['security_actions']['wp_ajax_geweb_search'])();
        self::assertSame(1, $handled);
    }

    public function testWorkspaceMetaHooksAndGuestStorageCleanup(): void {
        WorkspaceMembershipService::registerHooks();
        $GLOBALS['security_user'] = 0;
        UserScope::updateUserScopedOption('geweb_aisearch_conversations', ['chat']);
        UserScope::deleteUserScopedOption('geweb_aisearch_conversations');
        self::assertSame([], UserScope::getUserScopedOption('geweb_aisearch_conversations', []));
    }

    public function testEncryptionKeyIsCreatedOnceAndEmptyValuesReplaced(): void {
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY');
        $cipher = Encryption::encrypt('secret');
        $key = get_option('geweb_aisearch_encryption_key');
        self::assertSame(32, strlen(base64_decode((string) $key, true)));
        self::assertSame('secret', Encryption::decrypt($cipher));
        self::assertSame($key, get_option('geweb_aisearch_encryption_key'));

        update_option('geweb_aisearch_encryption_key', '');
        self::assertSame('again', Encryption::decrypt(Encryption::encrypt('again')));
        self::assertNotSame('', get_option('geweb_aisearch_encryption_key'));
    }

    public function testMarkdownCachesQueryTheirOwnTables(): void {
        require_once __DIR__ . '/scripted-wpdb.php';
        $db = new wpdb();
        $db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => trim(preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q), "'")],
            ['/^SELECT markdown FROM/', '# Cached'],
            ['/^SELECT (LENGTH|OCTET_LENGTH|CHAR_LENGTH)/i', 8],
            ['/^SELECT display_name FROM/', 'Minutes.pdf'],
        ];
        $GLOBALS['wpdb'] = $db;
        $posts = new MarkdownCacheStore();
        self::assertSame('# Cached', $posts->getMarkdown(5));
        $posts->getMarkdownBytes(5);
        $posts->deleteMarkdown(5);
        $files = new ReferencedDocumentMarkdownCacheStore();
        self::assertSame('# Cached', $files->getMarkdown('hash'));
        self::assertSame('Minutes.pdf', $files->getDisplayName('hash'));
        self::assertNotEmpty($db->queriesMatching('/FROM `wp_geweb_ai_markdown_cache` WHERE owner_key = /'));
        self::assertNotEmpty($db->queriesMatching('/FROM `wp_geweb_ai_document_markdown_cache` WHERE owner_key = /'));
    }
}
