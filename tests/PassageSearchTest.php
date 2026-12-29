<?php
declare(strict_types=1);

use Geweb\AISearch\{ChatArchiveRepository, PassageResult, ChatMeilisearchService, FrontendAiContext, FrontendAiWorkspaceController, MeilisearchException, MarkdownCacheStore, MeilisearchConnection, PassageChunker, PassageIndex, PassageIndexAdminController, ReferencedDocumentMarkdownCacheStore};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!function_exists('wp_kses')) { function wp_kses(string $content, array $allowed): string { return strip_tags($content, array_keys($allowed)); } }
if (!function_exists('get_query_var')) { function get_query_var(string $name, $default = '') { return $default; } }
if (!function_exists('wp_enqueue_script')) { function wp_enqueue_script(string $handle, string $src = '', array $deps = [], $ver = false, $args = []): void { $GLOBALS['passage_test_scripts'][$handle] = $src; } }
if (!function_exists('wp_enqueue_style')) { function wp_enqueue_style(string $handle, string $src = '', array $deps = [], $ver = false): void {} }
if (!function_exists('wp_localize_script')) { function wp_localize_script(string $handle, string $name, array $data): bool { return true; } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($action = -1): string { return 'nonce'; } }
if (!function_exists('is_admin')) { function is_admin(): bool { return false; } }
if (!function_exists('get_locale')) { function get_locale(): string { return 'nl_NL'; } }
if (!function_exists('is_page')) { function is_page($page = ''): bool { return false; } }
if (!defined('WEEK_IN_SECONDS')) { define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS); }
if (!defined('AVPVH_SRCH_URL')) { define('AVPVH_SRCH_URL', 'https://example.test/wp-content/plugins/avpvh-ai-search/'); }
if (!function_exists('is_singular')) { function is_singular($types = ''): bool { return false; } }

/** Records requests and answers from a script instead of calling Meilisearch. */
final class FakeMeilisearchConnection extends MeilisearchConnection {
    /** @var array<int,array{0:string,1:string,2:mixed,3:bool}> */
    public array $calls = [];
    /** @var array<string,array<string,mixed>|null> pattern on "METHOD /path" => response */
    public array $responses = [];
    public ?Throwable $failure = null;

    public function request(string $method, string $path, $payload, bool $admin, bool $allowNotFound = false): ?array {
        $this->calls[] = [$method, $path, $payload, $admin];
        if ($this->failure !== null) {
            throw $this->failure;
        }
        foreach ($this->responses as $pattern => $response) {
            if (preg_match($pattern, $method . ' ' . $path) === 1) {
                return $response;
            }
        }
        return ['taskUid' => 1];
    }

    public function waitForTask(int $taskUid, bool $allowIndexNotFound = false): void {}

    /** @return array<int,array{0:string,1:string,2:mixed,3:bool}> */
    public function callsTo(string $pattern): array {
        return array_values(array_filter($this->calls, static fn(array $call): bool => preg_match($pattern, $call[0] . ' ' . $call[1]) === 1));
    }
}

/**
 * The passage search index: splitting, indexing, access-checked search, the
 * rebuild steps and the admin endpoints.
 */
final class PassageSearchTest extends TestCase {
    private FakeMeilisearchConnection $meili;
    private wpdb $db;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [1 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]]];
        $GLOBALS['security_hidden_types'] = [];
        $GLOBALS['avpvh_test_options'] = ['meili_search_url' => 'http://meilisearch:7700'];
        $this->db = new wpdb();
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
            ["/^SELECT markdown FROM `wp_geweb_ai_markdown_cache` WHERE post_id = 10 /", "# Vonnis\n\n## Rente\n\nDe wettelijke rente loopt vanaf 1 maart."],
            ["/^SELECT display_name, markdown FROM `wp_geweb_ai_document_markdown_cache` WHERE file_hash = 'abc123'/", ['display_name' => 'verzoek.pdf', 'markdown' => "De rente is 8%."]],
            ["/^SELECT DISTINCT post_id FROM .* WHERE post_id > 0 /", [10]],
            ["/^SELECT DISTINCT post_id FROM .* WHERE post_id > 10 /", []],
            ["/^SELECT DISTINCT file_hash FROM .* WHERE file_hash > '' /", ['abc123']],
            ["/^SELECT DISTINCT file_hash FROM .* WHERE file_hash > 'abc123' /", []],
        ];
        $GLOBALS['wpdb'] = $this->db;
        $this->meili = new FakeMeilisearchConnection();
        $page = new WP_Post();
        $page->ID = 10;
        $GLOBALS['security_posts'][10] = $page;
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
    }

    private function index(?callable $findDocument = null): PassageIndex {
        return new PassageIndex($this->meili, null, $findDocument ?? static fn(string $hash): ?array => null);
    }

    public function testMarkdownIsSplitIntoSectionPassages(): void {
        $long = str_repeat('De wettelijke rente loopt door. ', 130);
        $passages = PassageChunker::split("---\ntitle: x\n---\n# Vonnis\n\nInleiding.\n\n## Rente\n\n{$long}\n\n## Kosten\nBegroot op nihil.");

        self::assertSame(['heading_path' => 'Vonnis', 'content' => 'Inleiding.'], $passages[0]);
        self::assertSame('Vonnis › Rente', $passages[1]['heading_path']);
        self::assertSame(400, str_word_count($passages[1]['content'], 0, '.'));
        self::assertSame('Vonnis › Kosten', end($passages)['heading_path']);
        self::assertSame('Begroot op nihil.', end($passages)['content']);
        self::assertStringNotContainsString('title: x', implode(' ', array_column($passages, 'content')));
    }

    public function testPublicPageIsIndexedWithItsWorkspace(): void {
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => 'board'];
        $this->index()->indexPost(10);

        $delete = $this->meili->callsTo('#^POST /indexes/avpvh_passages/documents/delete$#');
        self::assertSame('source_key = "post-10"', $delete[0][2]['filter']);
        $added = $this->meili->callsTo('#documents\?primaryKey=id$#')[0][2];
        self::assertSame('post-10-0', $added[0]['id']);
        self::assertSame('Vonnis › Rente', $added[0]['heading_path']);
        self::assertSame(['board'], $added[0]['workspace_ids']);
        self::assertSame([10], $added[0]['post_ids']);
        self::assertTrue($this->meili->callsTo('#^POST /indexes/avpvh_passages/documents#')[0][3], 'indexing uses the admin key');
        self::assertCount(1, $this->meili->callsTo('#^PATCH /indexes/avpvh_passages/settings$#'));
    }

    public function testPrivateOrProtectedPagesAreRemovedNotIndexed(): void {
        $GLOBALS['security_posts'][10]->post_password = 'secret';
        $this->index()->indexPost(10);
        self::assertCount(1, $this->meili->callsTo('#/documents/delete$#'));
        self::assertSame([], $this->meili->callsTo('#primaryKey=id$#'));
    }

    public function testDocumentsFollowTheirPagesAndChatArchiveStaysOut(): void {
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => ''];
        $item = ['file_hash' => 'abc123', 'file_url' => 'https://example.test/wp-content/uploads/verzoek.pdf', 'nice_name' => 'Verzoek', 'posts' => [['id' => 10], ['id' => 99]]];
        $this->index(static fn(string $hash): ?array => $hash === 'abc123' ? $item : null)->indexDocument('abc123');

        $added = $this->meili->callsTo('#primaryKey=id$#')[0][2];
        self::assertSame('file-abc123-0', $added[0]['id']);
        self::assertSame('Verzoek', $added[0]['title']);
        self::assertSame([10], $added[0]['post_ids']);
        self::assertSame(['public'], $added[0]['workspace_ids']);

        $this->meili->calls = [];
        $this->index(static fn(string $hash): ?array => $item + ['managed_by_chat_library' => true])->indexDocument('abc123');
        self::assertSame([], $this->meili->callsTo('#primaryKey=id$#'));
        self::assertCount(1, $this->meili->callsTo('#/documents/delete$#'));
    }

    public function testSearchFiltersOnWorkspacesAndChecksEveryHit(): void {
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => ''];
        $hidden = new WP_Post();
        $hidden->ID = 11;
        $hidden->post_status = 'draft';
        $GLOBALS['security_posts'][11] = $hidden;
        $this->meili->responses['#^POST /indexes/avpvh_passages/search$#'] = ['hits' => [
            ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'heading_path' => 'Vonnis › Rente', 'source_type' => 'post', 'post_ids' => [10],
                '_formatted' => ['content' => "De wettelijke \u{E000}rente\u{E001} <b>loopt</b> & meer", 'heading_path' => "Vonnis › \u{E000}Rente\u{E001}"]],
            ['title' => 'Concept', 'url' => 'https://example.test/concept/', 'source_type' => 'post', 'post_ids' => [11], '_formatted' => ['content' => 'x']],
            ['title' => 'Verzoek', 'url' => 'https://example.test/wp-content/uploads/verzoek.pdf', 'source_type' => 'file', 'post_ids' => [],
                '_formatted' => ['content' => "De \u{E000}rente\u{E001} is 8%"]],
        ]];

        $results = $this->index()->search('rente');

        $request = $this->meili->callsTo('#/search$#')[0];
        self::assertFalse($request[3], 'searching uses the search key');
        self::assertSame('workspace_ids IN ["public","board"]', $request[2]['filter']);
        self::assertCount(2, $results);
        self::assertSame('De wettelijke <mark>rente</mark> loopt &amp; meer', $results[0]['snippet_html']);
        self::assertSame('Vonnis › <mark>Rente</mark>', $results[0]['heading_html'], 'a match in the heading is marked too');
        self::assertSame('https://example.test/vonnis/?geweb_ai_find=rente', $results[0]['url']);
        self::assertSame('https://example.test/wp-content/uploads/verzoek.pdf#search=rente', $results[1]['url']);
        self::assertSame('', $results[1]['heading_html']);

        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $this->index()->search('rente');
        self::assertArrayNotHasKey('filter', $this->meili->callsTo('#/search$#')[1][2]);
    }

    public function testSearchFallsBackWhenMeilisearchIsUnavailable(): void {
        $this->meili->failure = new RuntimeException('HTTP 403');
        self::assertNull($this->index()->search('rente'));
        unset($GLOBALS['avpvh_test_options']['meili_search_url']);
        self::assertNull($this->index()->search('rente'));
        self::assertNull($this->index()->search('  '));
    }

    public function testRebuildRunsInSteps(): void {
        $this->meili->responses['#^DELETE /indexes/avpvh_passages$#'] = ['taskUid' => 7];
        $index = $this->index(static fn(string $hash): ?array => null);

        self::assertSame(['phase' => 'posts', 'cursor' => '0', 'done' => false, 'processed' => 0], $index->rebuildStep('start', ''));
        self::assertSame(['phase' => 'posts', 'cursor' => '10', 'done' => false, 'processed' => 1], $index->rebuildStep('posts', '0'));
        self::assertSame(['phase' => 'files', 'cursor' => '', 'done' => false, 'processed' => 0], $index->rebuildStep('posts', '10'));
        self::assertSame(['phase' => 'files', 'cursor' => 'abc123', 'done' => false, 'processed' => 1], $index->rebuildStep('files', ''));
        self::assertTrue($index->rebuildStep('files', 'abc123')['done']);
        self::assertCount(1, $this->meili->callsTo('#^DELETE /indexes/avpvh_passages$#'));
    }

    public function testIndexStats(): void {
        $this->meili->responses['#/stats$#'] = ['numberOfDocuments' => 42, 'isIndexing' => true];
        self::assertSame(['documents' => 42, 'indexing' => true], $this->index()->stats());
        $this->meili->responses['#/stats$#'] = null;
        self::assertNull($this->index()->stats());
    }

    public function testCachesAnnounceChangesAndListTheirContent(): void {
        $GLOBALS['security_actions_done'] = [];
        (new MarkdownCacheStore())->saveMarkdown(10, '# x');
        (new MarkdownCacheStore())->deleteMarkdown(10);
        (new ReferencedDocumentMarkdownCacheStore())->saveMarkdown('abc123', 'verzoek.pdf', 'y');
        (new ReferencedDocumentMarkdownCacheStore())->deleteMarkdown('abc123');
        self::assertSame(
            ['geweb_aisearch_post_markdown_saved', 'geweb_aisearch_post_markdown_deleted', 'geweb_aisearch_document_markdown_saved', 'geweb_aisearch_document_markdown_deleted'],
            array_column($GLOBALS['security_actions_done'], 0)
        );
        self::assertSame([10], MarkdownCacheStore::listPostIds(0, 25));
        self::assertSame(['abc123'], ReferencedDocumentMarkdownCacheStore::listFileHashes('', 25));
        self::assertNull(ReferencedDocumentMarkdownCacheStore::findLatest('unknown'));
    }

    private function callJson(callable $call): array {
        try {
            $call();
        } catch (RuntimeException $done) {
            return ['status' => $done->getCode(), 'success' => $done->getMessage() === 'JSON success', 'data' => $done->getMessage() === 'JSON success' ? $GLOBALS['security_json'] : $GLOBALS['security_json_error']];
        }
        self::fail('Expected a JSON response.');
    }

    public function testAdminEndpointsNeedAdministrators(): void {
        $controller = new PassageIndexAdminController(fn(): PassageIndex => $this->index());
        self::assertSame(403, $this->callJson([$controller, 'ajaxStatus'])['status']);

        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $this->meili->responses['#/stats$#'] = ['numberOfDocuments' => 3, 'isIndexing' => false];
        $status = $this->callJson([$controller, 'ajaxStatus']);
        self::assertSame(['configured' => true, 'exists' => true, 'documents' => 3, 'indexing' => false, 'search_access' => 'ok'], $status['data']);

        $_POST = ['phase' => 'posts', 'cursor' => '10'];
        self::assertSame('files', $this->callJson([$controller, 'ajaxRebuildStep'])['data']['phase']);
        $_POST = ['phase' => 'bogus'];
        self::assertSame(400, $this->callJson([$controller, 'ajaxRebuildStep'])['status']);

        unset($GLOBALS['avpvh_test_options']['meili_search_url']);
        self::assertFalse($this->callJson([$controller, 'ajaxStatus'])['data']['configured']);
    }

    /** @param array<string,mixed> $body */
    private static function httpResponse(int $code, array $body): array {
        return ['response' => ['code' => $code], 'body' => json_encode($body)];
    }

    public function testConnectionSendsTheRightKeyToTheRightPlace(): void {
        $GLOBALS['avpvh_test_options'] += ['meili_search_key' => 'search-key', 'meili_admin_key' => 'admin-key'];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [
            self::httpResponse(200, ['hits' => []]),
            self::httpResponse(202, ['taskUid' => 5]),
            ['response' => ['code' => 404], 'body' => '{}'],
            self::httpResponse(500, ['message' => 'boom']),
        ];
        $connection = new MeilisearchConnection();

        self::assertSame(['hits' => []], $connection->request('POST', '/indexes/x/search', ['q' => 'a'], false));
        self::assertSame('Bearer search-key', $GLOBALS['security_http'][0]['args']['headers']['Authorization']);
        self::assertSame('http://meilisearch:7700/indexes/x/search', $GLOBALS['security_http'][0]['url']);
        self::assertSame(0, $GLOBALS['security_http'][0]['args']['redirection']);
        self::assertSame(['taskUid' => 5], $connection->request('POST', '/indexes/x/documents', [], true));
        self::assertSame('Bearer admin-key', $GLOBALS['security_http'][1]['args']['headers']['Authorization']);
        self::assertNull($connection->request('GET', '/indexes/x/stats', null, true, true));
        $this->expectException(MeilisearchException::class);
        $connection->request('GET', '/indexes/x/stats', null, true);
    }

    public function testConnectionRefusesMissingKeysAndPublicHostsForTheMasterKey(): void {
        $connection = new MeilisearchConnection();
        try {
            $connection->request('POST', '/indexes/x/documents', [], true);
            self::fail('No admin key configured.');
        } catch (MeilisearchException $missing) {
            self::assertStringContainsString('admin key', $missing->getMessage());
        }
        unset($GLOBALS['avpvh_test_options']['meili_search_url']);
        self::assertFalse(MeilisearchConnection::isConfigured());
        $this->expectException(MeilisearchException::class);
        $connection->request('POST', '/indexes/x/search', [], false);
    }

    public function testWaitingForTasks(): void {
        $GLOBALS['avpvh_test_options']['meili_admin_key'] = 'admin-key';
        $GLOBALS['security_http_responses'] = [
            self::httpResponse(200, ['status' => 'processing']),
            self::httpResponse(200, ['status' => 'succeeded']),
            self::httpResponse(200, ['status' => 'failed', 'error' => ['code' => 'x']]),
        ];
        $connection = new MeilisearchConnection();
        $connection->waitForTask(3);
        // Deleting an index that does not exist yet is accepted, then fails: that is fine.
        $GLOBALS['security_http_responses'][] = self::httpResponse(200, ['status' => 'failed', 'error' => ['code' => 'index_not_found']]);
        array_unshift($GLOBALS['security_http_responses'], array_pop($GLOBALS['security_http_responses']));
        $connection->waitForTask(5, true);
        try {
            $connection->waitForTask(4);
            self::fail('A failed task must be reported.');
        } catch (MeilisearchException $failed) {
            self::assertStringContainsString('task failed', $failed->getMessage());
        }
        $this->expectException(MeilisearchException::class);
        $connection->waitForTask(0);
    }

    public function testChatArchiveSearchesAndSynchronizesThroughTheConnection(): void {
        $this->meili->responses['#^POST /indexes/rsp_chats/search$#'] = ['hits' => [['id' => 'c1', 'path' => 'a/b.md', 'title' => 'Chat', '_formatted' => ['content' => '<b>x</b>']]]];
        $repository = (new ReflectionClass(ChatArchiveRepository::class))->newInstanceWithoutConstructor();
        $service = new ChatMeilisearchService($repository, $this->meili);
        $hits = $service->search('rente');
        self::assertSame('c1', $hits[0]['id']);
        self::assertSame('x', $hits[0]['snippet']);
        self::assertFalse($this->meili->callsTo('#/search$#')[0][3]);
    }

    public function testRequestsSeparateASearchFromAQuestionForTheAi(): void {
        $_GET = ['geweb_ai_search' => 'rente'];
        self::assertSame('rente', FrontendAiContext::getRequestedFrontendQuery());
        self::assertSame('', FrontendAiContext::getRequestedAiQuery());
        $_GET = ['geweb_ai_query' => 'Hoe hoog is de rente?'];
        self::assertSame('Hoe hoog is de rente?', FrontendAiContext::getRequestedAiQuery());
        $_GET = [];
    }

    public function testPassageResultsAreRenderedSafely(): void {
        $controller = (new ReflectionClass(FrontendAiWorkspaceController::class))->newInstanceWithoutConstructor();
        $render = new ReflectionMethod($controller, 'renderPassageResults');
        ob_start();
        $render->invoke($controller, [
            ['title' => 'Vonnis <x>', 'url' => 'https://example.test/vonnis/?geweb_ai_find=rente', 'heading_path' => 'Vonnis › Rente', 'heading_html' => 'Vonnis › <mark>Rente</mark><b>!</b>', 'snippet_html' => 'De <mark>rente</mark><script>x</script>', 'source_type' => 'post'],
            ['title' => 'Verzoek', 'url' => 'https://example.test/v.pdf', 'heading_path' => '', 'heading_html' => '', 'snippet_html' => 'tekst', 'source_type' => 'file'],
        ]);
        $html = (string) ob_get_clean();
        self::assertStringContainsString('Vonnis &lt;x&gt;', $html);
        self::assertStringContainsString('<div class="geweb-ai-passage-heading">Vonnis › <mark>Rente</mark>!</div>', $html);
        self::assertStringContainsString('De <mark>rente</mark>x', $html);
        self::assertStringContainsString('target="_blank"', $html);
        self::assertSame(1, substr_count($html, 'geweb-ai-passage-heading'));
    }

    public function testHooksIndexChangesOnlyWhenMeilisearchIsConfigured(): void {
        $GLOBALS['security_actions'] = [];
        $this->index()->registerHooks();
        self::assertArrayHasKey('geweb_aisearch_post_markdown_saved', $GLOBALS['security_actions']);
        ($GLOBALS['security_actions']['geweb_aisearch_post_markdown_deleted'])(10);
        self::assertCount(1, $this->meili->callsTo('#/documents/delete$#'));
        // A failing Meilisearch is logged, not passed on to the indexing that triggered it.
        $this->meili->failure = new RuntimeException('down');
        ($GLOBALS['security_actions']['geweb_aisearch_document_markdown_deleted'])('abc123');
        self::assertCount(2, $this->meili->callsTo('#/documents/delete$#'));
        // Without a configured Meilisearch nothing is sent.
        unset($GLOBALS['avpvh_test_options']['meili_search_url']);
        $this->meili->failure = null;
        ($GLOBALS['security_actions']['geweb_aisearch_post_markdown_saved'])(10);
        self::assertCount(2, $this->meili->callsTo('#/documents/delete$#'));
    }

    public function testSearchAccessIsReportedInPlainTerms(): void {
        $index = $this->index();
        self::assertSame('ok', $index->searchAccess());
        $this->meili->failure = new MeilisearchException('HTTP 403', 403);
        self::assertSame('no_access', $index->searchAccess());
        $this->meili->failure = new MeilisearchException('HTTP 404', 404);
        self::assertSame('no_index', $index->searchAccess());
        $this->meili->failure = new UnexpectedValueException('no key');
        self::assertSame('no_key', $index->searchAccess());
    }

    public function testCreatedSearchKeyIsStoredEncryptedAndUsedForSearching(): void {
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY');
        $GLOBALS['avpvh_test_options'] += ['meili_admin_key' => 'admin-key', 'meili_search_key' => 'old-site-key'];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [
            self::httpResponse(201, ['key' => 'new-search-key', 'actions' => ['search']]),
            self::httpResponse(200, ['hits' => []]),
        ];
        $connection = new MeilisearchConnection();
        $connection->createSearchKey(['rsp_chats', 'avpvh_passages']);

        $created = json_decode($GLOBALS['security_http'][0]['args']['body'], true);
        self::assertSame('http://meilisearch:7700/keys', $GLOBALS['security_http'][0]['url']);
        self::assertSame('Bearer admin-key', $GLOBALS['security_http'][0]['args']['headers']['Authorization']);
        self::assertSame(['search'], $created['actions']);
        self::assertSame(['rsp_chats', 'avpvh_passages'], $created['indexes']);
        $stored = (string) get_option(MeilisearchConnection::OPTION_OWN_SEARCH_KEY);
        self::assertNotSame('', $stored);
        self::assertStringNotContainsString('new-search-key', $stored);
        self::assertSame('old-site-key', get_option('meili_search_key'), 'the site key stays as it was');

        $connection->request('POST', '/indexes/avpvh_passages/search', ['q' => 'x'], false);
        self::assertSame('Bearer new-search-key', $GLOBALS['security_http'][1]['args']['headers']['Authorization']);

        $GLOBALS['security_http_responses'] = [self::httpResponse(201, ['name' => 'no key returned'])];
        $this->expectException(MeilisearchException::class);
        $connection->createSearchKey(['avpvh_passages']);
    }

    public function testCreateSearchKeyEndpoint(): void {
        $controller = new PassageIndexAdminController(fn(): PassageIndex => $this->index());
        self::assertSame(403, $this->callJson([$controller, 'ajaxCreateSearchKey'])['status']);
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $this->meili->responses['#^POST /keys$#'] = ['key' => 'k'];
        self::assertSame(['search_access' => 'ok'], $this->callJson([$controller, 'ajaxCreateSearchKey'])['data']);
        self::assertSame(['rsp_chats', 'avpvh_passages'], $this->meili->callsTo('#^POST /keys$#')[0][2]['indexes']);
        $this->meili->failure = new MeilisearchException('HTTP 403', 403);
        self::assertSame(500, $this->callJson([$controller, 'ajaxCreateSearchKey'])['status']);
    }

    public function testChatArchiveSyncReplacesItsIndex(): void {
        // Without a chat archive on disk the repository has no documents to send.
        $repository = new ChatArchiveRepository();
        $this->meili->responses['#^DELETE /indexes/rsp_chats$#'] = ['taskUid' => 3];
        $result = (new ChatMeilisearchService($repository, $this->meili))->synchronize();

        self::assertSame(['index' => 'rsp_chats', 'documents' => 0], $result);
        self::assertSame(['DELETE /indexes/rsp_chats', 'POST /indexes/rsp_chats/documents?primaryKey=id', 'PATCH /indexes/rsp_chats/settings'],
            array_map(static fn(array $call): string => $call[0] . ' ' . $call[1], $this->meili->calls));
        self::assertTrue($this->meili->calls[1][3], 'indexing uses the admin key');

        $this->meili->calls = [];
        $this->meili->responses['#^DELETE /indexes/rsp_chats$#'] = null;
        (new ChatMeilisearchService($repository, $this->meili))->synchronize();
        self::assertSame('DELETE', $this->meili->calls[0][0]);
    }

    public function testAdminEndpointsReportMeilisearchErrors(): void {
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $controller = new PassageIndexAdminController(fn(): PassageIndex => $this->index());
        $this->meili->failure = new MeilisearchException('connection refused');
        self::assertSame(['configured' => true, 'message' => 'connection refused'], $this->callJson([$controller, 'ajaxStatus'])['data']);
        $_POST = ['phase' => 'files', 'cursor' => ''];
        self::assertSame(500, $this->callJson([$controller, 'ajaxRebuildStep'])['status']);

        $this->meili->failure = null;
        $this->meili->responses['#/stats$#'] = null;
        self::assertSame('no_index', $this->callJson([$controller, 'ajaxStatus'])['data']['search_access']);
    }

    public function testRebuildStartsCleanWhenThereIsNoIndexYet(): void {
        $this->meili->responses['#^DELETE /indexes/avpvh_passages$#'] = null;
        self::assertSame('posts', $this->index()->rebuildStep('start', '')['phase']);
        self::assertCount(1, $this->meili->callsTo('#/settings$#'));
        $this->index()->removeSource('post-1');
        self::assertCount(1, $this->meili->callsTo('#/settings$#'), 'settings are applied once');
    }

    public function testUnknownDocumentsAreRemovedFromTheIndex(): void {
        $this->index()->indexDocument('unknown');
        self::assertSame('source_key = "file-unknown"', $this->meili->callsTo('#/documents/delete$#')[0][2]['filter']);
        self::assertSame([], $this->meili->callsTo('#primaryKey=id$#'));
        self::assertNull(PassageIndex::findOverviewItem('abc123'));
    }

    public function testHeadingsDirectlyBelowTextStartANewPassage(): void {
        $passages = PassageChunker::split("Intro zonder kop.\n# Hoofdstuk\nTekst direct onder de kop.\n## Sub\nMeer.");
        self::assertSame(['', 'Hoofdstuk', 'Hoofdstuk › Sub'], array_column($passages, 'heading_path'));
        self::assertSame('Tekst direct onder de kop.', $passages[1]['content']);
        self::assertSame([], PassageChunker::split("---\ntitle: x\n---\n"));
    }

    public function testLongTextIsSplitIntoPassagesOfLimitedSize(): void {
        $paragraph = static fn(int $words, string $word): string => trim(str_repeat($word . ' ', $words));
        // Two paragraphs that together pass the maximum are kept apart.
        $passages = PassageChunker::split($paragraph(350, 'een') . "\n\n" . $paragraph(350, 'twee'));
        self::assertCount(2, $passages);
        // Small paragraphs are joined until a passage reaches its target size.
        $passages = PassageChunker::split(implode("\n\n", array_fill(0, 5, $paragraph(200, 'drie'))));
        self::assertCount(3, $passages);
        self::assertSame(400, str_word_count($passages[0]['content']));
    }

    public function testSearchStopsAtTheLimit(): void {
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => ''];
        $hit = ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'source_type' => 'post', 'post_ids' => [10], '_formatted' => ['content' => 'rente']];
        $this->meili->responses['#/search$#'] = ['hits' => [$hit, $hit, $hit]];
        self::assertCount(2, $this->index()->search('rente', 2));
    }

    public function testAdminEndpointsAreRegistered(): void {
        $GLOBALS['security_actions'] = [];
        (new PassageIndexAdminController())->registerHooks();
        foreach (['status', 'rebuild_step', 'create_search_key'] as $action) {
            self::assertArrayHasKey('wp_ajax_geweb_passage_index_' . $action, $GLOBALS['security_actions']);
        }
    }

    public function testConnectionReportsNetworkErrors(): void {
        $GLOBALS['avpvh_test_options'] += ['meili_search_key' => 'search-key'];
        $GLOBALS['security_http_responses'] = [new WP_Error('http_request_failed', 'Could not resolve host')];
        $this->expectExceptionMessage('Could not resolve host');
        (new MeilisearchConnection())->request('POST', '/indexes/x/search', [], false);
    }

    public function testWholeWordsAndPhrasesAreQuotedForMeilisearch(): void {
        self::assertSame('wettelijke rente', PassageResult::meilisearchQuery('wettelijke rente', PassageIndex::MODE_SIMILAR));
        self::assertSame('"wettelijke" "rente"', PassageResult::meilisearchQuery('wettelijke rente', PassageIndex::MODE_WORDS));
        self::assertSame('"wettelijke rente"', PassageResult::meilisearchQuery('wettelijke rente', PassageIndex::MODE_PHRASE));

        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => ''];
        $this->meili->responses['#/search$#'] = ['hits' => [
            ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'source_type' => 'post', 'post_ids' => [10], '_formatted' => ['content' => 'x']],
        ]];
        $results = $this->index()->search('wettelijke "rente"', 20, PassageIndex::MODE_PHRASE);
        self::assertSame('"wettelijke rente"', $this->meili->callsTo('#/search$#')[0][2]['q'], 'quotes typed by the user cannot break the phrase');
        self::assertSame('https://example.test/vonnis/?geweb_ai_find=wettelijke%20rente&geweb_ai_find_mode=phrase', $results[0]['url']);
    }

    public function testSearchModeMenuShowsTheChosenMode(): void {
        $_GET = ['geweb_ai_search_mode' => 'phrase'];
        $controller = (new ReflectionClass(FrontendAiWorkspaceController::class))->newInstanceWithoutConstructor();
        ob_start();
        (new ReflectionMethod($controller, 'renderSearchModeSelect'))->invoke($controller);
        $html = (string) ob_get_clean();
        $_GET = [];
        self::assertStringContainsString('name="geweb_ai_search_mode"', $html);
        self::assertSame(3, substr_count($html, '<option '));
        self::assertMatchesRegularExpression('/value="phrase" selected=\'selected\'>Exact phrase</', $html);
        self::assertStringNotContainsString("value=\"\" selected", $html);
    }

    public function testSearchModeIsReadFromTheRequest(): void {
        foreach (['word' => 'word', 'phrase' => 'phrase', 'other' => '', '' => ''] as $requested => $expected) {
            $_GET = ['geweb_ai_search_mode' => $requested];
            self::assertSame($expected, FrontendAiContext::getRequestedSearchMode());
        }
        $_GET = [];
        self::assertSame('', FrontendAiContext::getRequestedSearchMode());
    }

    public function testSearchPanelOffersTheMatchMenuAndShowsPassages(): void {
        $_GET = ['geweb_ai_search' => 'rente', 'geweb_ai_search_mode' => 'word'];
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => ''];
        $this->workspacePage();
        $this->meili->responses['#/search$#'] = ['hits' => [
            ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'heading_path' => 'Rente', 'source_type' => 'post', 'post_ids' => [10],
                '_formatted' => ['content' => "De \u{E000}rente\u{E001}", 'heading_path' => "\u{E000}Rente\u{E001}"]],
        ]];
        $controller = (new ReflectionClass(FrontendAiWorkspaceController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($controller, 'passageIndex'))->setValue($controller, $this->index());

        ob_start();
        (new ReflectionMethod($controller, 'renderFrontendAiSearchResultsPanel'))->invoke($controller);
        $html = (string) ob_get_clean();
        $_GET = [];

        self::assertSame('"rente"', $this->meili->callsTo('#/search$#')[0][2]['q'], 'the chosen mode reaches Meilisearch');
        self::assertMatchesRegularExpression('/value="word" selected=\'selected\'>Whole words</', $html);
        self::assertStringContainsString('<div class="geweb-ai-passage-heading"><mark>Rente</mark></div>', $html);
        self::assertStringContainsString('geweb_ai_find_mode=word', $html);
    }

    public function testEveryPageLoadsTheScriptThatMarksTheSearchTerm(): void {
        $GLOBALS['security_user'] = 0;
        $GLOBALS['passage_test_scripts'] = [];
        $this->workspacePage();
        $controller = new FrontendAiWorkspaceController(static fn(): string => '', static fn(): array => [], static fn(): array => []);
        $controller->enqueueScripts();
        self::assertStringEndsWith('assets/js/ai-page-find.js', $GLOBALS['passage_test_scripts']['geweb-ai-search-page-find'] ?? '');
    }

    public function testTheFullWorkspaceExplainsThePauseAfterAnUpdate(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read' => true, 'edit_posts' => true]];
        $GLOBALS['passage_test_scripts'] = [];
        $GLOBALS['avpvh_test_options']['geweb_aisearch_frontend_ai_interface'] = 'modal';
        $this->workspacePage();
        $controller = new FrontendAiWorkspaceController(static fn(): string => '', static fn(): array => [], static fn(): array => []);
        $controller->enqueueScripts();
        $handles = array_keys($GLOBALS['passage_test_scripts']);
        self::assertContains('geweb-ai-search', $handles, 'the full workspace is loaded');
        self::assertLessThan(
            array_search('geweb-ai-search', $handles, true),
            array_search(\Geweb\AISearch\PluginUpdateGuard::CLIENT_SCRIPT_HANDLE, $handles, true),
            'update-pause.js loads before the workspace script'
        );
    }

    /** The page the AI workspace lives on, so no page has to be created. */
    private function workspacePage(): void {
        $page = new WP_Post();
        $page->ID = 12;
        $page->post_type = 'page';
        $GLOBALS['security_posts'][12] = $page;
        $GLOBALS['avpvh_test_options']['geweb_aisearch_frontend_ai_page_id'] = 12;
    }
}
