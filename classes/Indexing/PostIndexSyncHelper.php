<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Coordinates workspace/scope resolution, retry backoff, and out-of-sync candidate
 * discovery for background post indexing.
 */
class PostIndexSyncHelper {
    public const CRON_HOOK_SYNC = 'geweb_aisearch_sync_out_of_sync';
    public const META_QUEUED_AT = 'geweb_aisearch_queued_at';
    public const META_RETRY_COUNT = 'geweb_aisearch_retry_count';
    public const DEFAULT_CRON_GROUP_SCOPE = 'group_administrators';

    private const MAX_AUTO_RETRIES = 3;
    private const RETRY_BACKOFF_SECONDS = [120, 600, 1800];
    private const STALE_UPLOADING_SECONDS = 900;
    private const ERROR_RECONCILE_COOLDOWN_SECONDS = 3600;
    private const RECONCILE_BATCH_SIZE = 5;

    /**
     * Resolve the group scope key used by background indexing jobs.
     */
    public static function resolveExecutionScopeKey(string $scopeKey = ''): string {
        $normalized = trim($scopeKey);
        if ($normalized !== '') {
            return $normalized;
        }

        return is_user_logged_in()
            ? UserScope::getCurrentGroupScopeKey()
            : self::DEFAULT_CRON_GROUP_SCOPE;
    }

    /**
     * Resolve the workspace ID that owns a post's Gemini configuration.
     */
    public static function resolvePostWorkspaceId(int $postId, string $explicitWorkspaceId = ''): string {
        $normalized = WorkspaceRegistry::normalizeWorkspaceId($explicitWorkspaceId);
        if ($normalized !== '') {
            return $normalized;
        }

        $pageWorkspaceId = (new WorkspaceMembershipService())->getPageWorkspaceId($postId);
        if ($pageWorkspaceId !== '') {
            return $pageWorkspaceId;
        }

        return UserScope::getCurrentWorkspaceId();
    }

    public static function markQueued(int $postId, ?int $now = null): void {
        update_post_meta($postId, self::META_QUEUED_AT, (string) ($now ?? time()));
    }

    public static function resetRetryState(int $postId): void {
        delete_post_meta($postId, self::META_RETRY_COUNT);
        delete_post_meta($postId, self::META_QUEUED_AT);
    }

    /**
     * Configuration and site-binding errors will not resolve on their own by retrying.
     */
    public static function isPermanentError(\Throwable $error): bool {
        return $error instanceof ConfigurationException || $error instanceof StoreSiteMismatchException;
    }

    /**
     * Record a transient failure and return the delay in seconds until the next retry,
     * or null when no further automatic retry should be scheduled.
     */
    public static function nextRetryDelaySeconds(int $postId, \Throwable $error): ?int {
        if (self::isPermanentError($error)) {
            return null;
        }

        $retryCount = (int) get_post_meta($postId, self::META_RETRY_COUNT, true);
        if ($retryCount >= self::MAX_AUTO_RETRIES) {
            return null;
        }

        update_post_meta($postId, self::META_RETRY_COUNT, (string) ($retryCount + 1));
        return self::RETRY_BACKOFF_SECONDS[$retryCount] ?? self::RETRY_BACKOFF_SECONDS[array_key_last(self::RETRY_BACKOFF_SECONDS)];
    }

    /**
     * Decide whether an indexed or queued post should be picked up by periodic catch-up sync.
     *
     * @param array{status:string,last_indexed:int,modified_at:int,queued_at:int,last_error_at:int,retry_count:int} $state
     */
    public static function needsSync(array $state, int $now): bool {
        $status = $state['status'];
        $lastIndexed = $state['last_indexed'];
        $modifiedAt = $state['modified_at'];
        $queuedAt = $state['queued_at'];
        $lastErrorAt = $state['last_error_at'];
        $retryCount = $state['retry_count'];
        $needsSync = false;

        if ($status === 'uploading' || $status === 'pending') {
            $needsSync = $queuedAt <= 0 || ($now - $queuedAt) >= self::STALE_UPLOADING_SECONDS;
        } elseif ($lastIndexed > 0 && $modifiedAt > $lastIndexed) {
            $exhaustedForCurrentEdit = $status === 'error'
                && $retryCount >= self::MAX_AUTO_RETRIES
                && $lastErrorAt >= $modifiedAt;
            $needsSync = !$exhaustedForCurrentEdit;
        } elseif ($status === 'error' && $retryCount < self::MAX_AUTO_RETRIES) {
            $needsSync = $lastErrorAt <= 0 || ($now - $lastErrorAt) >= self::ERROR_RECONCILE_COOLDOWN_SECONDS;
        }

        return $needsSync;
    }

    /**
     * Read cached Markdown for a post, refreshing it locally when the post was
     * modified after the cache snapshot was written.
     */
    public static function resolveFreshPostMarkdown(\WP_Post $post): string {
        $markdown = MarkdownCacheStore::findLatestMarkdown($post->ID);
        if (!self::shouldRefreshCachedMarkdown($post, $markdown)) {
            return $markdown;
        }

        try {
            $fresh = (new HTML2MD())->convert($post->ID, false);
            if (is_string($fresh) && trim($fresh) !== '') {
                (new MarkdownCacheStore())->saveMarkdown($post->ID, $fresh, false);
                update_post_meta($post->ID, 'geweb_aisearch_markdown_bytes', (string) strlen($fresh));
                $markdown = $fresh;
            }
        } catch (\Throwable $error) {
            error_log('geweb-ai-search: failed to refresh stale markdown for post ' . $post->ID . ': ' . $error->getMessage());
        }

        return $markdown;
    }

    private static function shouldRefreshCachedMarkdown(\WP_Post $post, string $cachedMarkdown): bool {
        if ($post->post_type === 'attachment' || !function_exists('get_post_modified_time')) {
            return false;
        }

        $modifiedAt = (int) get_post_modified_time('U', true, $post->ID);
        if ($modifiedAt <= 0) {
            return false;
        }

        $cachedUpdatedAt = MarkdownCacheStore::findLatestUpdatedAt($post->ID);
        return $cachedMarkdown === '' || ($cachedUpdatedAt > 0 && $modifiedAt > $cachedUpdatedAt);
    }

    /**
     * Collect up to a small batch of published managed posts that are out of sync or stuck.
     *
     * @param array<int,string> $postTypes
     * @param array<int,int> $excludedPostIds
     * @param callable(int):bool $isExcluded
     * @return array<int,int>
     */
    public static function collectCandidatePostIds(
        array $postTypes,
        array $excludedPostIds,
        callable $isExcluded,
        int $limit = self::RECONCILE_BATCH_SIZE,
        ?int $now = null
    ): array {
        if ($postTypes === [] || $limit <= 0) {
            return [];
        }

        $currentTime = $now ?? time();
        $candidateIds = IndexingRenderContext::runAsIndexingUser(static fn() => get_posts([
            'post_type' => $postTypes,
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => -1,
            'fields' => 'ids',
            'post__not_in' => $excludedPostIds,
            'orderby' => 'modified',
            'order' => 'DESC',
        ]));

        if (!is_array($candidateIds)) {
            return [];
        }

        $dueIds = [];
        foreach ($candidateIds as $rawId) {
            $postId = (int) $rawId;
            if ($postId > 0 && !$isExcluded($postId) && self::postNeedsSync($postId, $currentTime)) {
                $dueIds[] = $postId;
                if (count($dueIds) >= $limit) {
                    break;
                }
            }
        }

        return $dueIds;
    }

    private static function postNeedsSync(int $postId, int $now): bool {
        return self::needsSync([
            'status' => trim((string) get_post_meta($postId, 'geweb_aisearch_status', true)),
            'last_indexed' => (int) get_post_meta($postId, 'geweb_aisearch_last_indexed', true),
            'modified_at' => (int) get_post_modified_time('U', true, $postId),
            'queued_at' => (int) get_post_meta($postId, self::META_QUEUED_AT, true),
            'last_error_at' => (int) get_post_meta($postId, 'geweb_aisearch_last_error_at', true),
            'retry_count' => (int) get_post_meta($postId, self::META_RETRY_COUNT, true),
        ], $now);
    }
}
