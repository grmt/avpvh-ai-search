<?php
namespace Geweb\AISearch;

// Exception messages here are plain text for logs; they are not shown as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/**
 * The search index of passages from pages and documents in Meilisearch
 * (index "avpvh_passages"). It is filled from the Markdown the plugin already
 * keeps for indexing, kept in step when that Markdown changes, and searched
 * without AI. Each passage carries the posts and workspaces it belongs to;
 * search filters on the workspaces and checks every hit against WordPress.
 */
class PassageIndex {
    public const INDEX = 'avpvh_passages';
    private const INDEX_PATH = '/indexes/' . self::INDEX;
    private const OPTION_SETTINGS = 'geweb_aisearch_passage_index_settings';
    private const SETTINGS_VERSION = '1';
    private const PUBLIC_SCOPE = 'public';
    private const REBUILD_BATCH = 25;
    private const MARK_START = "\u{E000}";
    private const MARK_END = "\u{E001}";
    /** Search modes: similar words (typos and word beginnings), whole words, or the exact phrase. */
    public const MODE_SIMILAR = '';
    public const MODE_WORDS = 'word';
    public const MODE_PHRASE = 'phrase';

    private MeilisearchConnection $connection;
    private WorkspaceMembershipService $memberships;
    /** @var callable(string):?array */
    private $findDocument;

    /** @param (callable(string):?array)|null $findDocument The document list entry for a file hash. */
    public function __construct(?MeilisearchConnection $connection = null, ?WorkspaceMembershipService $memberships = null, ?callable $findDocument = null) {
        $this->connection = $connection ?? new MeilisearchConnection();
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
        $this->findDocument = $findDocument ?? [self::class, 'findOverviewItem'];
    }

    /** Keep the index in step with the Markdown caches. */
    public function registerHooks(): void {
        $guarded = fn(callable $update): callable => function ($id) use ($update): void {
            if (!MeilisearchConnection::isConfigured()) {
                return;
            }
            try {
                $update($id);
            } catch (\Throwable $error) {
                error_log('geweb-ai-search: passage index update failed: ' . $error->getMessage());
            }
        };
        add_action('geweb_aisearch_post_markdown_saved', $guarded(fn($postId) => $this->indexPost((int) $postId)));
        add_action('geweb_aisearch_post_markdown_deleted', $guarded(fn($postId) => $this->removeSource('post-' . (int) $postId)));
        add_action('geweb_aisearch_document_markdown_saved', $guarded(fn($hash) => $this->indexDocument((string) $hash)));
        add_action('geweb_aisearch_document_markdown_deleted', $guarded(fn($hash) => $this->removeSource('file-' . self::safeId((string) $hash))));
    }

    /** (Re)index one post's passages, or remove them when it is no longer public. */
    public function indexPost(int $postId): void {
        $post = get_post($postId);
        $markdown = $post instanceof \WP_Post && self::isPublic($post) ? MarkdownCacheStore::findLatestMarkdown($postId) : '';
        $scope = $this->scopeOf($postId);
        $documents = $markdown === '' ? [] : self::buildDocuments('post-' . $postId, [
            'source_type' => 'post',
            'title' => get_the_title($postId),
            'url' => (string) get_permalink($postId),
            'post_ids' => [$postId],
            'workspace_ids' => [$scope],
        ], $markdown);
        $this->replaceSource('post-' . $postId, $documents);
    }

    /** (Re)index one referenced document's passages. Chat archive documents stay out. */
    public function indexDocument(string $fileHash): void {
        $item = ($this->findDocument)($fileHash);
        $cached = $item !== null ? ReferencedDocumentMarkdownCacheStore::findLatest($fileHash) : null;
        $sourceKey = 'file-' . self::safeId($fileHash);
        if ($item === null || $cached === null || !empty($item['managed_by_chat_library']) || (string) ($item['file_url'] ?? '') === '') {
            $this->removeSource($sourceKey);
            return;
        }

        [$postIds, $workspaceIds] = $this->publicReferencingPosts((array) ($item['posts'] ?? []));
        $niceName = trim((string) ($item['nice_name'] ?? ''));
        $this->replaceSource($sourceKey, self::buildDocuments($sourceKey, [
            'source_type' => 'file',
            'title' => $niceName !== '' ? $niceName : (string) ($item['display_name'] ?? $cached['display_name']),
            'url' => (string) $item['file_url'],
            'post_ids' => array_values(array_unique($postIds)),
            'workspace_ids' => $workspaceIds !== [] ? array_values(array_unique($workspaceIds)) : [self::PUBLIC_SCOPE],
        ], $cached['markdown']));
    }

    /** The workspace a post belongs to, or the public scope. */
    private function scopeOf(int $postId): string {
        $workspaceId = $this->memberships->getPageWorkspaceId($postId);
        return $workspaceId !== '' ? $workspaceId : self::PUBLIC_SCOPE;
    }

    /**
     * The public posts that refer to a document, and their scopes.
     *
     * @param array<int,mixed> $posts
     * @return array{0:array<int,int>,1:array<int,string>}
     */
    private function publicReferencingPosts(array $posts): array {
        $postIds = [];
        $scopes = [];
        foreach ($posts as $post) {
            $postId = is_array($post) ? (int) ($post['id'] ?? 0) : 0;
            $postObject = $postId > 0 ? get_post($postId) : null;
            if ($postObject instanceof \WP_Post && self::isPublic($postObject)) {
                $postIds[] = $postId;
                $scopes[] = $this->scopeOf($postId);
            }
        }
        return [$postIds, $scopes];
    }

    public function removeSource(string $sourceKey): void {
        $this->ensureSettings();
        $this->connection->request('POST', self::INDEX_PATH . '/documents/delete', [
            'filter' => 'source_key = ' . wp_json_encode($sourceKey),
        ], true);
    }

    /**
     * One step of a full rebuild: start, then pages, then documents.
     *
     * @return array{phase:string,cursor:string,done:bool,processed:int}
     */
    public function rebuildStep(string $phase, string $cursor): array {
        if ($phase === 'start') {
            $deleted = $this->connection->request('DELETE', self::INDEX_PATH, null, true, true);
            if (is_array($deleted)) {
                $this->connection->waitForTask((int) ($deleted['taskUid'] ?? 0), true);
            }
            delete_option(self::OPTION_SETTINGS);
            $this->ensureSettings();
            return ['phase' => 'posts', 'cursor' => '0', 'done' => false, 'processed' => 0];
        }
        if ($phase === 'posts') {
            $postIds = MarkdownCacheStore::listPostIds((int) $cursor, self::REBUILD_BATCH);
            array_walk($postIds, fn(int $postId) => $this->indexPost($postId));
            return $postIds === []
                ? ['phase' => 'files', 'cursor' => '', 'done' => false, 'processed' => 0]
                : ['phase' => 'posts', 'cursor' => (string) end($postIds), 'done' => false, 'processed' => count($postIds)];
        }
        $hashes = ReferencedDocumentMarkdownCacheStore::listFileHashes($cursor, self::REBUILD_BATCH);
        array_walk($hashes, fn(string $hash) => $this->indexDocument($hash));
        return ['phase' => 'files', 'cursor' => (string) end($hashes), 'done' => $hashes === [], 'processed' => count($hashes)];
    }

    /**
     * Whether the search key may search the passage index: "ok", "no_access"
     * (the key is refused), "no_key", or "no_index" (build the index first).
     */
    public function searchAccess(): string {
        try {
            $this->connection->request('POST', self::INDEX_PATH . '/search', ['q' => '', 'limit' => 0], false);
            return 'ok';
        } catch (\UnexpectedValueException $missingKey) {
            return 'no_key';
        } catch (MeilisearchException $refused) {
            return $refused->getCode() === 404 ? 'no_index' : 'no_access';
        }
    }

    /** A search-only key for the chat archive and the passage index. */
    public function createSearchKey(): void {
        $this->connection->createSearchKey([ChatMeilisearchService::INDEX_NAME, self::INDEX]);
    }

    /**
     * Number of passages and whether Meilisearch is still indexing; null when the index does not exist.
     *
     * @return array{documents:int,indexing:bool}|null
     */
    public function stats(): ?array {
        $stats = $this->connection->request('GET', self::INDEX_PATH . '/stats', null, true, true);
        return is_array($stats)
            ? ['documents' => (int) ($stats['numberOfDocuments'] ?? 0), 'indexing' => !empty($stats['isIndexing'])]
            : null;
    }

    /**
     * Passages for a query that the current user may read; null when the
     * index cannot be searched (not configured, unreachable, no access).
     *
     * @return array<int,array{title:string,url:string,heading_path:string,heading_html:string,snippet_html:string,source_type:string}>|null
     */
    public function search(string $query, int $limit = 20, string $mode = self::MODE_SIMILAR): ?array {
        $query = trim((string) preg_replace('/[\s"]+/u', ' ', mb_substr($query, 0, 200)));
        if ($query === '' || !MeilisearchConnection::isConfigured()) {
            return null;
        }
        $body = [
            'q' => self::meilisearchQuery($query, $mode),
            'limit' => $limit * 3,
            'attributesToRetrieve' => ['title', 'url', 'heading_path', 'source_type', 'post_ids'],
            'attributesToCrop' => ['content'],
            'cropLength' => 40,
            'attributesToHighlight' => ['content', 'heading_path'],
            'highlightPreTag' => self::MARK_START,
            'highlightPostTag' => self::MARK_END,
        ];
        if (!current_user_can('manage_options')) {
            $scopes = array_merge([self::PUBLIC_SCOPE], $this->memberships->getUserWorkspaceIds(get_current_user_id()));
            $body['filter'] = 'workspace_ids IN ' . wp_json_encode(array_values($scopes));
        }

        try {
            $response = $this->connection->request('POST', self::INDEX_PATH . '/search', $body, false);
        } catch (\Throwable $error) {
            error_log('geweb-ai-search: passage search unavailable: ' . $error->getMessage());
            return null;
        }

        $results = [];
        foreach ((array) ($response['hits'] ?? []) as $hit) {
            if (is_array($hit) && self::currentUserCanReadHit($hit)) {
                $results[] = self::formatHit($hit, $query, $mode);
            }
            if (count($results) >= $limit) {
                break;
            }
        }
        return $results;
    }

    /**
     * @param array<string,mixed> $source
     * @return array<int,array<string,mixed>>
     */
    public static function buildDocuments(string $sourceKey, array $source, string $markdown): array {
        $documents = [];
        foreach (PassageChunker::split($markdown) as $index => $passage) {
            $documents[] = array_merge($source, [
                'id' => $sourceKey . '-' . $index,
                'source_key' => $sourceKey,
                'heading_path' => $passage['heading_path'],
                'content' => $passage['content'],
            ]);
        }
        return $documents;
    }

    /** @param array<int,array<string,mixed>> $documents */
    private function replaceSource(string $sourceKey, array $documents): void {
        $this->removeSource($sourceKey);
        if ($documents !== []) {
            // Meilisearch runs the tasks of one index in order: delete, then add.
            $this->connection->request('POST', self::INDEX_PATH . '/documents?primaryKey=id', $documents, true);
        }
    }

    private function ensureSettings(): void {
        if (get_option(self::OPTION_SETTINGS) === self::SETTINGS_VERSION) {
            return;
        }
        // Updating the settings of a missing index creates it.
        $this->connection->request('PATCH', self::INDEX_PATH . '/settings', [
            'searchableAttributes' => ['title', 'heading_path', 'content'],
            'filterableAttributes' => ['source_key', 'source_type', 'workspace_ids', 'post_ids'],
        ], true);
        update_option(self::OPTION_SETTINGS, self::SETTINGS_VERSION, false);
    }

    /** @param array<string,mixed> $hit */
    private static function currentUserCanReadHit(array $hit): bool {
        $postIds = array_map('intval', (array) ($hit['post_ids'] ?? []));
        if ($postIds === []) {
            // A file list document on no page: available to everyone who may search.
            return is_user_logged_in();
        }
        foreach ($postIds as $postId) {
            if (SourcePostAccess::currentUserCanRead($postId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whole words and phrases are quoted: Meilisearch then matches those words
     * exactly, without typos or longer words that start with them.
     */
    public static function meilisearchQuery(string $query, string $mode): string {
        if ($mode === self::MODE_PHRASE) {
            return '"' . $query . '"';
        }
        if ($mode === self::MODE_WORDS) {
            $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return implode(' ', array_map(static fn(string $word): string => '"' . $word . '"', $words));
        }
        return $query;
    }

    /**
     * @param array<string,mixed> $hit
     * @return array{title:string,url:string,heading_path:string,heading_html:string,snippet_html:string,source_type:string}
     */
    private static function formatHit(array $hit, string $query, string $mode): array {
        $sourceType = (string) ($hit['source_type'] ?? '');
        $url = (string) ($hit['url'] ?? '');
        $headingPath = (string) ($hit['heading_path'] ?? '');
        return [
            'title' => (string) ($hit['title'] ?? ''),
            'url' => $sourceType === 'post'
                ? add_query_arg(array_filter(['geweb_ai_find' => rawurlencode($query), 'geweb_ai_find_mode' => $mode]), $url)
                : ChatLetterComposer::passageUrl(['title' => '', 'url' => $url, 'text' => $query]),
            'heading_path' => $headingPath,
            'heading_html' => self::markedHtml((string) ($hit['_formatted']['heading_path'] ?? $headingPath)),
            'snippet_html' => self::markedHtml((string) ($hit['_formatted']['content'] ?? '')),
            'source_type' => $sourceType,
        ];
    }

    /** Escaped text with the matched words in <mark>. */
    private static function markedHtml(string $text): string {
        return str_replace([self::MARK_START, self::MARK_END], ['<mark>', '</mark>'], esc_html(wp_strip_all_tags($text)));
    }

    private static function isPublic(\WP_Post $post): bool {
        return $post->post_status === 'publish' && $post->post_password === '' && is_post_type_viewable($post->post_type);
    }

    /** @return array<string,mixed>|null */
    public static function findOverviewItem(string $fileHash): ?array {
        $store = new DocumentStore();
        if (!$store->hasReferencedDocumentOverviewCache()) {
            return null;
        }
        foreach ($store->getReferencedDocumentOverview(false) as $item) {
            if (is_array($item) && (string) ($item['file_hash'] ?? '') === $fileHash) {
                return $item;
            }
        }
        return null;
    }

    private static function safeId(string $value): string {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $value);
    }
}
