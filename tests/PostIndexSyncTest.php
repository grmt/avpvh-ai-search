<?php
declare(strict_types=1);

use Geweb\AISearch\{
    ConfigurationException,
    Encryption,
    Gemini,
    HTML2MD,
    ImageOcrService,
    MarkdownCacheStore,
    MeilisearchConnection,
    PassageIndex,
    PostIndexManager,
    PostIndexSyncHelper,
    StoreSiteBinding,
    StoreSiteMismatchException,
    UninstallCleanup,
    UserScope
};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!defined('WEEK_IN_SECONDS')) {
    define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS);
}

if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled(string $hook, array $args = []) {
        return $GLOBALS['security_scheduled'][$hook] ?? false;
    }
}
if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event(int $time, string $recurrence, string $hook, array $args = [], bool $wpError = false): bool {
        $GLOBALS['security_scheduled'][$hook] = $time;
        return true;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = [], bool $wpError = false): bool {
        $GLOBALS['post_sync_single_events'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args];
        return true;
    }
}
if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event(int $timestamp, string $hook, array $args = [], bool $wpError = false): bool {
        unset($GLOBALS['security_scheduled'][$hook]);
        $GLOBALS['post_sync_unscheduled'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args];
        return true;
    }
}
if (!function_exists('spawn_cron')) {
    function spawn_cron($gmt_time = 0): bool {
        $GLOBALS['post_sync_spawn_cron'][] = (int) $gmt_time;
        return true;
    }
}
if (!function_exists('delete_post_meta')) {
    function delete_post_meta(int $postId, string $key, $metaValue = ''): bool {
        unset($GLOBALS['security_post_meta'][$postId][$key]);
        return true;
    }
}
if (!function_exists('wp_is_post_autosave')) {
    function wp_is_post_autosave(int $postId): bool {
        return !empty($GLOBALS['post_sync_autosaves'][$postId]);
    }
}
if (!function_exists('wp_is_post_revision')) {
    function wp_is_post_revision(int $postId): bool {
        return !empty($GLOBALS['post_sync_revisions'][$postId]);
    }
}
if (!function_exists('get_post_modified_time')) {
    function get_post_modified_time(string $format = 'U', bool $gmt = false, $post = null, bool $translate = false) {
        $postId = $post instanceof WP_Post ? $post->ID : (int) $post;
        return $GLOBALS['post_sync_modified_times'][$postId] ?? 0;
    }
}
if (!function_exists('wp_attachment_is_image')) {
    function wp_attachment_is_image($post = null): bool {
        $postId = $post instanceof WP_Post ? $post->ID : (int) $post;
        return $GLOBALS['post_sync_images'][$postId] ?? true;
    }
}
if (!function_exists('get_attached_file')) {
    function get_attached_file(int $attachmentId, bool $unfiltered = false) {
        return $GLOBALS['post_sync_attached_files'][$attachmentId] ?? '';
    }
}
if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url(int $attachmentId) {
        return $GLOBALS['post_sync_attachment_urls'][$attachmentId] ?? '';
    }
}
if (!function_exists('attachment_url_to_postid')) {
    function attachment_url_to_postid(string $url): int {
        return (int) ($GLOBALS['post_sync_url_to_attachment'][$url] ?? 0);
    }
}
if (!function_exists('get_post_mime_type')) {
    function get_post_mime_type($post = null) {
        $postId = $post instanceof WP_Post ? $post->ID : (int) $post;
        return $GLOBALS['post_sync_mime_types'][$postId] ?? '';
    }
}
if (!function_exists('wp_set_current_user')) {
    function wp_set_current_user(int $id): void {
        $GLOBALS['security_user'] = $id;
    }
}
if (!function_exists('wp_date')) {
    function wp_date(string $format, ?int $timestamp = null): string {
        return gmdate($format, $timestamp ?? time());
    }
}
if (!function_exists('size_format')) {
    function size_format($bytes, int $decimals = 0): string {
        return (string) $bytes . ' B';
    }
}
if (!function_exists('disabled')) {
    function disabled($disabled, $current = true, bool $display = true): string {
        $res = ((string) $disabled === (string) $current) ? " disabled='disabled'" : '';
        if ($display) {
            echo $res;
        }
        return $res;
    }
}
if (!function_exists('wp_timezone')) {
    function wp_timezone(): DateTimeZone {
        return new DateTimeZone('UTC');
    }
}
if (!function_exists('wp_check_filetype')) {
    function wp_check_filetype(string $filename, $mimes = null): array {
        return ['ext' => '', 'type' => ''];
    }
}

/**
 * Verifies reliable post indexing: immediate cron due-time, workspace context in
 * WP-Cron, immediate Markdown/Meilisearch refresh, upload-before-delete, retries,
 * stale-cache refresh during passage rebuild, and periodic catch-up sync.
 */
final class PostIndexSyncTest extends TestCase {
    private wpdb $db;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['manage_options' => true, 'edit_post' => true, 'read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_users'] = [1];
        $GLOBALS['security_actions'] = [];
        $GLOBALS['security_actions_done'] = [];
        $GLOBALS['security_scheduled'] = [];
        $GLOBALS['security_removed_hooks'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['avpvh_test_options'] = [
            'geweb_aisearch_post_types' => ['page'],
            'geweb_aisearch_include_referenced_documents' => '0',
        ];
        $GLOBALS['avpvh_test_get_posts'] = null;
        $GLOBALS['post_sync_single_events'] = [];
        $GLOBALS['post_sync_unscheduled'] = [];
        $GLOBALS['post_sync_spawn_cron'] = [];
        $GLOBALS['post_sync_autosaves'] = [];
        $GLOBALS['post_sync_revisions'] = [];
        $GLOBALS['post_sync_modified_times'] = [];
        $GLOBALS['post_sync_images'] = [];
        $GLOBALS['post_sync_attached_files'] = [];
        $GLOBALS['post_sync_attachment_urls'] = [];
        $GLOBALS['post_sync_url_to_attachment'] = [];
        $GLOBALS['post_sync_mime_types'] = [];
        $_POST = [];
        $_GET = [];

        $this->db = new wpdb();
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
        ];
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $GLOBALS['avpvh_test_get_posts'] = null;
        $GLOBALS['post_sync_modified_times'] = [];
        $GLOBALS['post_sync_images'] = [];
        $GLOBALS['security_scheduled'] = [];
        $_POST = [];
        $_GET = [];
    }

    public function testWorkspaceOverrideRestoresWorkspaceConfigDuringCron(): void {
        $GLOBALS['security_user'] = 0;
        $GLOBALS['avpvh_test_options']['geweb_aisearch_api_key_encrypted__workspacecfg_board'] = Encryption::encrypt('workspace-secret-key');
        $GLOBALS['avpvh_test_options']['geweb_aisearch_gemini_store__workspacecfg_board'] = 'fileSearchStores/board-store';

        self::assertSame('', UserScope::getCurrentWorkspaceId());
        self::assertSame('', (new Encryption())->getApiKey());
        self::assertSame('unchanged', UserScope::withWorkspaceOverride('', static fn(): string => 'unchanged'));

        $observed = UserScope::withWorkspaceOverride('board', static fn(): array => [
            'workspace' => UserScope::getCurrentWorkspaceId(),
            'api_key' => (new Encryption())->getApiKey(),
            'store' => (new Gemini())->getStoreData(),
        ]);

        self::assertSame('board', $observed['workspace']);
        self::assertSame('workspace-secret-key', $observed['api_key']);
        self::assertSame('fileSearchStores/board-store', $observed['store']);
        self::assertSame('', UserScope::getCurrentWorkspaceId(), 'override must not leak after callback');
    }

    public function testOnSavePostSchedulesDueCronImmediatelyAndRefreshesMarkdown(): void {
        $page = new WP_Post('<p>Nieuwe tekst voor het dossier.</p>');
        $page->ID = 42;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][42] = $page;
        $GLOBALS['security_post_meta'][42] = ['workspace_id' => 'board'];
        $GLOBALS['security_scheduled']['geweb_aisearch_process_post'] = time();

        $manager = new PostIndexManager();
        $manager->onSavePost(42, $page);

        self::assertNotEmpty($GLOBALS['post_sync_unscheduled'], 'prior scheduled job must be cleared before rescheduling');
        self::assertCount(1, $GLOBALS['post_sync_single_events']);
        $event = $GLOBALS['post_sync_single_events'][0];
        self::assertSame('geweb_aisearch_process_post', $event['hook']);
        self::assertSame([42, 'index', 'group_administrators', 'board'], $event['args']);

        self::assertCount(1, $GLOBALS['post_sync_spawn_cron']);
        self::assertLessThanOrEqual(
            $GLOBALS['post_sync_spawn_cron'][0],
            $event['timestamp'],
            'scheduled cron timestamp must already be due when spawn_cron() is called'
        );

        $savedHooks = array_values(array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_post_markdown_saved'
        ));
        self::assertCount(1, $savedHooks, 'Markdown cache and Meilisearch hook must update immediately on save');
        self::assertSame([42], $savedHooks[0][1]);
        self::assertSame('uploading', get_post_meta(42, 'geweb_aisearch_status', true));
        self::assertNotSame('', get_post_meta(42, PostIndexSyncHelper::META_QUEUED_AT, true));
        self::assertArrayHasKey(PostIndexSyncHelper::CRON_HOOK_SYNC, $GLOBALS['security_scheduled']);
    }

    public function testOnSavePostHandlesRevisionsNonManagedFrontendAndErrors(): void {
        $manager = new PostIndexManager();

        $revision = new WP_Post('<p>Oude revisie.</p>');
        $revision->ID = 99;
        $revision->post_type = 'revision';
        $GLOBALS['post_sync_revisions'][99] = true;
        $manager->onSavePost(99, $revision);
        self::assertSame([], $GLOBALS['post_sync_single_events']);

        $unmanaged = new WP_Post('<p>Niet geselecteerd type.</p>');
        $unmanaged->ID = 98;
        $unmanaged->post_type = 'post';
        $GLOBALS['security_posts'][98] = $unmanaged;
        $manager->onSavePost(98, $unmanaged);
        self::assertSame([], $GLOBALS['post_sync_single_events']);

        $draft = new WP_Post('<p>Geheim concept.</p>');
        $draft->ID = 43;
        $draft->post_type = 'page';
        $draft->post_status = 'draft';
        $GLOBALS['security_posts'][43] = $draft;
        $manager->onSavePost(43, $draft);
        $deletedHooks = array_values(array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_post_markdown_deleted'
        ));
        self::assertCount(1, $deletedHooks);
        self::assertSame('removing', get_post_meta(43, 'geweb_aisearch_status', true));
        self::assertSame('delete', $GLOBALS['post_sync_single_events'][0]['args'][1]);

        // Immediate markdown refresh errors must be swallowed so saving never fails.
        $failingDb = new class extends wpdb {
            public function replace(string $table, array $data, $format = null): int {
                throw new RuntimeException('disk full');
            }
        };
        $failingDb->script = $this->db->script;
        $GLOBALS['wpdb'] = $failingDb;
        $page = new WP_Post('<p>Tekst ondanks cache-fout.</p>');
        $page->ID = 44;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][44] = $page;
        $manager->onSavePost(44, $page);
        self::assertSame('uploading', get_post_meta(44, 'geweb_aisearch_status', true));
    }

    public function testUploadBeforeDeletePreservesOldDocumentOnFailureAndSchedulesRetry(): void {
        $GLOBALS['security_user'] = 0; // Simulate WP-Cron anonymous execution
        $GLOBALS['avpvh_test_options']['geweb_aisearch_api_key_encrypted__workspacecfg_board'] = Encryption::encrypt('board-key');
        $GLOBALS['avpvh_test_options']['geweb_aisearch_gemini_store__workspacecfg_board'] = 'fileSearchStores/board-store';
        StoreSiteBinding::bind('fileSearchStores/board-store');

        $page = new WP_Post('<p>Bijgewerkte alinea.</p>');
        $page->ID = 55;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][55] = $page;
        $GLOBALS['security_post_meta'][55] = [
            'workspace_id' => 'board',
            'geweb_aisearch_document_name' => 'fileSearchStores/board-store/documents/old-doc',
            'geweb_aisearch_last_indexed' => '1700000000',
        ];

        // Transient upload failure (HTTP 503): must NOT delete the old document and must schedule a retry.
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 503], 'body' => '{"error":{"message":"unavailable"}}'],
        ];

        $manager = (new ReflectionClass(PostIndexManager::class))->newInstanceWithoutConstructor();
        $manager->processQueuedPost(55, 'index', 'group_administrators', '');

        self::assertSame(
            'fileSearchStores/board-store/documents/old-doc',
            get_post_meta(55, 'geweb_aisearch_document_name', true),
            'existing Gemini document must be kept when replacement upload fails'
        );
        self::assertCount(1, $GLOBALS['security_http']);
        self::assertSame('board-key', $GLOBALS['security_http'][0]['args']['headers']['x-goog-api-key']);
        self::assertSame('error', get_post_meta(55, 'geweb_aisearch_status', true));
        self::assertSame('1', get_post_meta(55, PostIndexSyncHelper::META_RETRY_COUNT, true));
        self::assertCount(1, $GLOBALS['post_sync_single_events'], 'transient failure must schedule automatic retry');
        self::assertGreaterThan(time(), $GLOBALS['post_sync_single_events'][0]['timestamp']);

        // Successful upload where deleting the old remote doc fails (HTTP 500): new doc still becomes active.
        $GLOBALS['security_http'] = [];
        $GLOBALS['post_sync_single_events'] = [];
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 200], 'body' => json_encode(['documentName' => 'fileSearchStores/board-store/documents/new-doc'])],
            ['response' => ['code' => 500], 'body' => '{"error":"ignore"}'],
        ];

        $manager->processQueuedPost(55, 'index', 'group_administrators', '');

        self::assertCount(2, $GLOBALS['security_http']);
        self::assertStringContainsString(':uploadToFileSearchStore', $GLOBALS['security_http'][0]['url']);
        self::assertStringContainsString('fileSearchStores/board-store/documents/old-doc?force=1', $GLOBALS['security_http'][1]['url']);
        self::assertSame('DELETE', $GLOBALS['security_http'][1]['args']['method']);
        self::assertSame('fileSearchStores/board-store/documents/new-doc', get_post_meta(55, 'geweb_aisearch_document_name', true));
        self::assertSame('indexed', get_post_meta(55, 'geweb_aisearch_status', true));
        self::assertSame('', get_post_meta(55, PostIndexSyncHelper::META_RETRY_COUNT, true));
        self::assertSame([], $GLOBALS['post_sync_single_events']);
    }

    public function testProcessQueuedPostHandlesDeleteGuardsAndPermanentErrors(): void {
        $manager = (new ReflectionClass(PostIndexManager::class))->newInstanceWithoutConstructor();

        // Missing post: no-op.
        $manager->processQueuedPost(999, 'index', '', '');
        self::assertSame([], $GLOBALS['post_sync_single_events']);

        // Delete operation on excluded and non-excluded posts.
        $GLOBALS['security_post_meta'][51] = ['geweb_aisearch_exclude' => '1'];
        $manager->processQueuedPost(51, 'delete', '', '');
        self::assertSame('excluded', get_post_meta(51, 'geweb_aisearch_status', true));

        $manager->processQueuedPost(52, 'delete', '', '');
        self::assertSame('not_indexed', get_post_meta(52, 'geweb_aisearch_status', true));

        // Excluded post during index operation is deleted with excluded status.
        $excluded = new WP_Post('<p>Uitgesloten.</p>');
        $excluded->ID = 53;
        $GLOBALS['security_posts'][53] = $excluded;
        $GLOBALS['security_post_meta'][53] = ['geweb_aisearch_exclude' => '1'];
        $manager->processQueuedPost(53, 'index', '', '');
        self::assertSame('excluded', get_post_meta(53, 'geweb_aisearch_status', true));

        // Password-protected post during index operation is removed.
        $protected = new WP_Post('<p>Beschermd.</p>');
        $protected->ID = 54;
        $protected->post_password = 'secret';
        $GLOBALS['security_posts'][54] = $protected;
        $manager->processQueuedPost(54, 'index', '', '');
        self::assertSame('not_indexed', get_post_meta(54, 'geweb_aisearch_status', true));

        // Permanent configuration error (no API key/store): status=error, NO retry scheduled.
        $unconfigured = new WP_Post('<p>Geen sleutel.</p>');
        $unconfigured->ID = 56;
        $GLOBALS['security_posts'][56] = $unconfigured;
        $manager->processQueuedPost(56, 'index', '', '');
        self::assertSame('error', get_post_meta(56, 'geweb_aisearch_status', true));
        self::assertSame([], $GLOBALS['post_sync_single_events']);

        // Direct indexPost validation failure (non-managed post type) returns early.
        $otherType = new WP_Post('<p>Bericht.</p>');
        $otherType->ID = 57;
        $otherType->post_type = 'post';
        $GLOBALS['security_posts'][57] = $otherType;
        $indexMethod = new ReflectionMethod($manager, 'indexPost');
        $validationResult = $indexMethod->invoke($manager, 57, false);
        self::assertFalse($validationResult['success']);

        // Clear all indexed state wipes queued/retry meta too.
        PostIndexManager::clearAllIndexedState();
        self::assertNotEmpty($this->db->queriesMatching('/DELETE FROM `wp_geweb_ai_markdown_cache`/'));
    }

    public function testAjaxReuploadPostQueuesImmediateReindex(): void {
        $page = new WP_Post('<p>Opnieuw uploaden.</p>');
        $page->ID = 58;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][58] = $page;
        $GLOBALS['security_post_meta'][58] = [
            'geweb_aisearch_exclude' => '1',
            PostIndexSyncHelper::META_RETRY_COUNT => '3',
        ];
        $_POST = ['post_id' => '58'];

        $manager = (new ReflectionClass(PostIndexManager::class))->newInstanceWithoutConstructor();
        try {
            $manager->ajaxReuploadPost();
            self::fail('Expected JSON success response.');
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }

        self::assertSame('', get_post_meta(58, PostIndexSyncHelper::META_RETRY_COUNT, true));
        self::assertSame('uploading', get_post_meta(58, 'geweb_aisearch_status', true));
        self::assertCount(1, $GLOBALS['post_sync_single_events']);
    }

    public function testSyncOutOfSyncPostsProcessesOnlyDueCandidates(): void {
        $now = time();
        $GLOBALS['avpvh_test_options']['geweb_aisearch_api_key_encrypted'] = Encryption::encrypt('site-key');
        $GLOBALS['avpvh_test_options']['geweb_aisearch_gemini_store__shared_search'] = 'fileSearchStores/site-store';
        StoreSiteBinding::bind('fileSearchStores/site-store');

        $outOfSync = new WP_Post('<p>Achterlopende pagina.</p>');
        $outOfSync->ID = 81;
        $upToDate = new WP_Post('<p>Actuele pagina.</p>');
        $upToDate->ID = 82;
        $excluded = new WP_Post('<p>Uitgesloten pagina.</p>');
        $excluded->ID = 83;
        $GLOBALS['security_posts'] = [81 => $outOfSync, 82 => $upToDate, 83 => $excluded];
        $GLOBALS['security_post_meta'] = [
            81 => ['geweb_aisearch_status' => 'indexed', 'geweb_aisearch_last_indexed' => (string) ($now - 7200)],
            82 => ['geweb_aisearch_status' => 'indexed', 'geweb_aisearch_last_indexed' => (string) ($now - 60)],
            83 => ['geweb_aisearch_status' => 'indexed', 'geweb_aisearch_last_indexed' => (string) ($now - 7200), 'geweb_aisearch_exclude' => '1'],
        ];
        $GLOBALS['post_sync_modified_times'] = [
            81 => $now - 60,
            82 => $now - 3600,
            83 => $now - 60,
        ];
        $GLOBALS['avpvh_test_get_posts'] = static fn(array $args): array => [81, 82, 83];
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 200], 'body' => json_encode(['documentName' => 'fileSearchStores/site-store/documents/doc-81'])],
        ];

        $manager = (new ReflectionClass(PostIndexManager::class))->newInstanceWithoutConstructor();
        $manager->syncOutOfSyncPosts();

        self::assertSame('fileSearchStores/site-store/documents/doc-81', get_post_meta(81, 'geweb_aisearch_document_name', true));
        self::assertSame('', get_post_meta(82, 'geweb_aisearch_document_name', true));
        self::assertSame('', get_post_meta(83, 'geweb_aisearch_document_name', true));

        // Empty post types returns immediately without calling get_posts.
        $GLOBALS['avpvh_test_options']['geweb_aisearch_post_types'] = [];
        $GLOBALS['security_http'] = [];
        $manager->syncOutOfSyncPosts();
        self::assertSame([], $GLOBALS['security_http']);
    }

    public function testSyncHelperResolvesScopesDetectsStatesAndBoundsBatches(): void {
        $now = 1_800_000_000;

        // Scope & workspace helpers
        self::assertSame('custom_scope', PostIndexSyncHelper::resolveExecutionScopeKey(' custom_scope '));
        self::assertSame('group_administrators', PostIndexSyncHelper::resolveExecutionScopeKey(''));
        $GLOBALS['security_user'] = 0;
        self::assertSame(PostIndexSyncHelper::DEFAULT_CRON_GROUP_SCOPE, PostIndexSyncHelper::resolveExecutionScopeKey(''));
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_user_meta'][1] = ['geweb_ai_workspace_memberships' => [['workspace_id' => 'legal', 'role' => 'member']]];
        self::assertSame('explicit_ws', PostIndexSyncHelper::resolvePostWorkspaceId(70, 'explicit_ws'));
        self::assertSame('legal', PostIndexSyncHelper::resolvePostWorkspaceId(70, ''));

        // Up-to-date indexed post: no sync needed.
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'indexed', 'last_indexed' => $now - 60, 'modified_at' => $now - 120,
            'queued_at' => 0, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));

        // Modified after last index: needs sync.
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'indexed', 'last_indexed' => $now - 3600, 'modified_at' => $now - 60,
            'queued_at' => 0, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));

        // Freshly queued upload (< 15 min) vs stuck upload (>= 15 min).
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'uploading', 'last_indexed' => $now - 3600, 'modified_at' => $now - 60,
            'queued_at' => $now - 300, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'uploading', 'last_indexed' => $now - 3600, 'modified_at' => $now - 60,
            'queued_at' => $now - 1000, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));

        // Retryable error respects cooldown before hourly catch-up picks it up.
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => 0, 'modified_at' => $now - 3600,
            'queued_at' => 0, 'last_error_at' => $now - 600, 'retry_count' => 1,
        ], $now));
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => 0, 'modified_at' => $now - 7200,
            'queued_at' => 0, 'last_error_at' => $now - 4000, 'retry_count' => 1,
        ], $now));

        // Exhausted errors stop retrying until edited again.
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => $now - 7200, 'modified_at' => $now - 3600,
            'queued_at' => 0, 'last_error_at' => $now - 1800, 'retry_count' => 3,
        ], $now));
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => $now - 7200, 'modified_at' => $now - 60,
            'queued_at' => 0, 'last_error_at' => $now - 1800, 'retry_count' => 3,
        ], $now));

        // Permanent errors never schedule backoff retries; transient errors back off up to 3 attempts.
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new ConfigurationException('Configuration error')));
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new StoreSiteMismatchException('Wrong site')));
        self::assertSame(120, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertSame(600, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertSame(1800, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));

        // Candidate collector guards and batch limit.
        self::assertSame([], PostIndexSyncHelper::collectCandidatePostIds([], [], static fn(int $id): bool => false));
        self::assertSame([], PostIndexSyncHelper::collectCandidatePostIds(['page'], [], static fn(int $id): bool => false, 0));
        $GLOBALS['security_post_meta'][91] = ['geweb_aisearch_status' => 'uploading', 'geweb_aisearch_queued_at' => (string) ($now - 2000)];
        $GLOBALS['security_post_meta'][92] = ['geweb_aisearch_status' => 'uploading', 'geweb_aisearch_queued_at' => (string) ($now - 2000)];
        $GLOBALS['avpvh_test_get_posts'] = static fn(array $args): array => [91, 92];
        self::assertSame([91], PostIndexSyncHelper::collectCandidatePostIds(['page'], [], static fn(int $id): bool => false, 1, $now));
    }

    public function testLocalMarkdownConversionUsesCachedOcrAndSkipsRemoteOcr(): void {
        $imgPath = $GLOBALS['avpvh_test_uploads_dir'] . '/ocr-sample.png';
        // Minimal valid 1x1 PNG so finfo detects image/png.
        file_put_contents($imgPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        $fileHash = hash_file('sha256', $imgPath);
        $imgUrl = 'https://example.test/wp-content/uploads/ocr-sample.png';

        $attachment = new WP_Post('');
        $attachment->ID = 200;
        $attachment->post_type = 'attachment';
        $attachment->post_status = 'inherit';
        $page = new WP_Post('<p>Zie scan:</p><img src="' . $imgUrl . '" alt="scan">');
        $page->ID = 201;
        $page->post_type = 'page';
        $page->post_status = 'publish';

        $GLOBALS['security_posts'] = [200 => $attachment, 201 => $page];
        $GLOBALS['post_sync_images'] = [200 => true, 201 => false];
        $GLOBALS['post_sync_attached_files'][200] = $imgPath;
        $GLOBALS['post_sync_attachment_urls'][200] = $imgUrl;
        $GLOBALS['post_sync_url_to_attachment'][$imgUrl] = 200;
        $GLOBALS['post_sync_mime_types'][200] = 'image/png';
        $GLOBALS['security_post_meta'][200] = [
            ImageOcrService::META_ATTACHMENT_IMAGE_PROCESSING_MODE => ImageOcrService::MODE_OCR,
        ];

        // Uncached image with allowRemoteOcr=false: skips Gemini Vision calls completely.
        self::assertNull((new ImageOcrService())->buildAttachmentMarkdown(200, false));
        $pageMarkdownWithoutCache = (new HTML2MD())->convert(201, false);
        self::assertIsString($pageMarkdownWithoutCache);
        self::assertSame([], $GLOBALS['security_http']);

        // Remote OCR failure (missing API key) is caught cleanly and returns null.
        self::assertNull((new ImageOcrService())->buildAttachmentMarkdown(200, true));

        // Remote OCR success stores the extracted text and hash in post meta.
        $GLOBALS['avpvh_test_options']['geweb_aisearch_api_key_encrypted'] = Encryption::encrypt('ocr-key');
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 200], 'body' => json_encode([
                'candidates' => [['content' => ['parts' => [['text' => 'Remote OCR tekst uit scan.']]]]],
            ])],
        ];
        $remoteAttachmentMarkdown = (new ImageOcrService())->buildAttachmentMarkdown(200, true);
        self::assertIsString($remoteAttachmentMarkdown);
        self::assertStringContainsString('Remote OCR tekst uit scan.', $remoteAttachmentMarkdown);
        self::assertSame($fileHash, get_post_meta(200, 'geweb_aisearch_attachment_ocr_hash', true));

        // Cached OCR text with allowRemoteOcr=false: included in both attachment and page Markdown without HTTP calls.
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_post_meta'][200]['geweb_aisearch_attachment_ocr_hash'] = $fileHash;
        $GLOBALS['security_post_meta'][200]['geweb_aisearch_attachment_ocr_text'] = 'Gecachte OCR tekst uit scan.';
        $attachmentMarkdown = (new HTML2MD())->convert(200, false);
        self::assertIsString($attachmentMarkdown);
        self::assertStringContainsString('Gecachte OCR tekst uit scan.', $attachmentMarkdown);

        $pageMarkdownWithCache = (new HTML2MD())->convert(201, false);
        self::assertIsString($pageMarkdownWithCache);
        self::assertStringContainsString('Gecachte OCR tekst uit scan.', $pageMarkdownWithCache);
        self::assertSame([], $GLOBALS['security_http']);

        // Non-image file content and missing file both return null cleanly.
        $txtPath = $GLOBALS['avpvh_test_uploads_dir'] . '/not-an-image.txt';
        file_put_contents($txtPath, 'plain text');
        $GLOBALS['post_sync_attached_files'][200] = $txtPath;
        $GLOBALS['post_sync_mime_types'][200] = 'text/plain';
        self::assertNull((new ImageOcrService())->buildAttachmentMarkdown(200, true));

        $GLOBALS['post_sync_attached_files'][200] = '';
        self::assertNull((new ImageOcrService())->buildAttachmentMarkdown(200, true));
    }

    public function testPassageIndexRefreshesStaleMarkdownHandlesFreshCacheAndFallsBackOnError(): void {
        $page = new WP_Post('<h2>Actueel</h2><p>Tekst na bewerking op 17 december.</p>');
        $page->ID = 60;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][60] = $page;
        $GLOBALS['avpvh_test_options']['meili_search_url'] = 'http://meilisearch:7700';

        $calls = [];
        $meili = new class($calls) extends MeilisearchConnection {
            /** @var array<int,array{0:string,1:string,2:mixed}> */
            public array $recorded;
            public function __construct(array &$recorded) {
                $this->recorded = &$recorded;
            }
            public function request(string $method, string $path, $payload, bool $admin, bool $allowNotFound = false): ?array {
                $this->recorded[] = [$method, $path, $payload];
                return ['taskUid' => 1];
            }
        };

        // 1. Fresh cache (updated_at >= modified_at): keeps cached Markdown without regenerating.
        $GLOBALS['post_sync_modified_times'][60] = 1_800_000_000;
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
            ["/^SELECT markdown FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", "# Actueel\n\nVers gecachte tekst."],
            ["/^SELECT updated_at FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", '1800000100'],
        ];
        (new PassageIndex($meili))->indexPost(60);
        $docCalls = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST' && str_contains($c[1], '/documents?primaryKey=id')));
        self::assertStringContainsString('Vers gecachte tekst.', $docCalls[0][2][0]['content']);

        // 2. Stale cache (modified_at > updated_at): regenerates fresh Markdown without firing recursive hook.
        $calls = [];
        $GLOBALS['post_sync_modified_times'][60] = 1_800_000_500;
        $this->db->script[1] = ["/^SELECT markdown FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", "# Oud\n\nOude tekst uit augustus."];
        $this->db->script[2] = ["/^SELECT updated_at FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", '1800000000'];
        (new PassageIndex($meili))->indexPost(60);
        $docCalls = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST' && str_contains($c[1], '/documents?primaryKey=id')));
        self::assertCount(1, $docCalls);
        self::assertStringContainsString('Tekst na bewerking op 17 december.', $docCalls[0][2][0]['content']);
        self::assertSame([], array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_post_markdown_saved'
        ), 'refreshing stale cache inside PassageIndex must not recurse via action hook');

        // 3. Refresh failure falls back to the cached Markdown instead of breaking indexing.
        $calls = [];
        $failingDb = new class extends wpdb {
            public function replace(string $table, array $data, $format = null): int {
                throw new RuntimeException('db write failed');
            }
        };
        $failingDb->script = $this->db->script;
        $GLOBALS['wpdb'] = $failingDb;
        (new PassageIndex($meili))->indexPost(60);
        $docCalls = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST' && str_contains($c[1], '/documents?primaryKey=id')));
        self::assertStringContainsString('Oude tekst uit augustus.', $docCalls[0][2][0]['content']);

        // 4. Attachments keep cached Markdown without running HTML2MD refresh.
        $attachment = new WP_Post('');
        $attachment->ID = 61;
        $attachment->post_type = 'attachment';
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
            ["/^SELECT markdown FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 61 /", '# Attachment cache'],
        ];
        $GLOBALS['wpdb'] = $this->db;
        self::assertSame('# Attachment cache', PostIndexSyncHelper::resolveFreshPostMarkdown($attachment));
    }

    public function testUninstallUnschedulesSyncCatchUpHook(): void {
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        update_option('geweb_aisearch_preserve_data_on_uninstall', '1');
        UninstallCleanup::run();

        self::assertContains(PostIndexSyncHelper::CRON_HOOK_SYNC, $GLOBALS['security_removed_hooks']);
        self::assertContains('geweb_aisearch_process_post', $GLOBALS['security_removed_hooks']);
    }
}
