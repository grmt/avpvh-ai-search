<?php
declare(strict_types=1);

use Geweb\AISearch\{
    ConfigurationException,
    Encryption,
    Gemini,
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
        return false;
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
        $GLOBALS['post_sync_single_events'] = [];
        $GLOBALS['post_sync_unscheduled'] = [];
        $GLOBALS['post_sync_spawn_cron'] = [];
        $GLOBALS['post_sync_autosaves'] = [];
        $GLOBALS['post_sync_revisions'] = [];
        $GLOBALS['post_sync_modified_times'] = [];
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
        $GLOBALS['post_sync_modified_times'] = [];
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

        $manager = new PostIndexManager();
        $manager->onSavePost(42, $page);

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

    public function testOnSavePostSkipsRevisionsAndDeletesMarkdownForPrivatePosts(): void {
        $revision = new WP_Post('<p>Oude revisie.</p>');
        $revision->ID = 99;
        $revision->post_type = 'revision';
        $GLOBALS['post_sync_revisions'][99] = true;

        $manager = new PostIndexManager();
        $manager->onSavePost(99, $revision);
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

        // Now simulate a successful replacement upload: must upload new doc FIRST, then delete old doc.
        $GLOBALS['security_http'] = [];
        $GLOBALS['post_sync_single_events'] = [];
        $GLOBALS['security_http_responses'] = [
            ['response' => ['code' => 200], 'body' => json_encode(['documentName' => 'fileSearchStores/board-store/documents/new-doc'])],
            ['response' => ['code' => 200], 'body' => '{}'],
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

    public function testSyncHelperDetectsOutOfSyncStuckAndRetryStates(): void {
        $now = 1_800_000_000;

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

        // Freshly queued upload (< 15 min): do not duplicate.
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'uploading', 'last_indexed' => $now - 3600, 'modified_at' => $now - 60,
            'queued_at' => $now - 300, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));

        // Stuck upload (>= 15 min): needs sync.
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'uploading', 'last_indexed' => $now - 3600, 'modified_at' => $now - 60,
            'queued_at' => $now - 1000, 'last_error_at' => 0, 'retry_count' => 0,
        ], $now));

        // Exhausted errors for the same edit: stop retrying automatically until edited again.
        self::assertFalse(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => $now - 7200, 'modified_at' => $now - 3600,
            'queued_at' => 0, 'last_error_at' => $now - 1800, 'retry_count' => 3,
        ], $now));
        // Edited again after the last error: resume syncing.
        self::assertTrue(PostIndexSyncHelper::needsSync([
            'status' => 'error', 'last_indexed' => $now - 7200, 'modified_at' => $now - 60,
            'queued_at' => 0, 'last_error_at' => $now - 1800, 'retry_count' => 3,
        ], $now));

        // Permanent errors never schedule backoff retries.
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new ConfigurationException('Configuration error')));
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new StoreSiteMismatchException('Wrong site')));

        // Transient errors back off up to 3 attempts.
        self::assertSame(120, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertSame(600, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertSame(1800, PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
        self::assertNull(PostIndexSyncHelper::nextRetryDelaySeconds(70, new RuntimeException('timeout')));
    }

    public function testPassageIndexRefreshesStaleMarkdownWithoutRecursion(): void {
        $page = new WP_Post('<h2>Actueel</h2><p>Tekst na bewerking op 17 december.</p>');
        $page->ID = 60;
        $page->post_type = 'page';
        $page->post_status = 'publish';
        $GLOBALS['security_posts'][60] = $page;
        $GLOBALS['post_sync_modified_times'][60] = 1_800_000_500;
        $GLOBALS['avpvh_test_options']['meili_search_url'] = 'http://meilisearch:7700';

        $this->db->script[] = ["/^SELECT markdown FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", "# Oud\n\nOude tekst uit augustus."];
        $this->db->script[] = ["/^SELECT updated_at FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 60 /", '1800000000'];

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

        (new PassageIndex($meili))->indexPost(60);

        $docCalls = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call[0] === 'POST' && str_contains($call[1], '/documents?primaryKey=id')
        ));
        self::assertCount(1, $docCalls);
        self::assertStringContainsString('Tekst na bewerking op 17 december.', $docCalls[0][2][0]['content']);
        self::assertSame([], array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_post_markdown_saved'
        ), 'refreshing stale cache inside PassageIndex must not recurse via action hook');
    }

    public function testUninstallUnschedulesSyncCatchUpHook(): void {
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        update_option('geweb_aisearch_preserve_data_on_uninstall', '1');
        UninstallCleanup::run();

        self::assertContains(PostIndexSyncHelper::CRON_HOOK_SYNC, $GLOBALS['security_removed_hooks']);
        self::assertContains('geweb_aisearch_process_post', $GLOBALS['security_removed_hooks']);
    }
}
