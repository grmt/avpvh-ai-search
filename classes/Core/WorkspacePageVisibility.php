<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Workspace pages are for the members of their workspace: other visitors get
 * "not found" on the website, in queries (lists, search, feeds, sitemaps) and
 * through the REST API. Administrators see everything.
 */
class WorkspacePageVisibility {
    private WorkspaceMembershipService $memberships;
    /** @var array<int,int>|null */
    private ?array $hiddenPageIds = null;

    public function __construct(?WorkspaceMembershipService $memberships = null) {
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
    }

    public function registerHooks(): void {
        add_action('pre_get_posts', [$this, 'filterQuery']);
        add_action('template_redirect', [$this, 'hideSingularPage'], 0);
        add_filter('rest_prepare_page', [$this, 'filterRestPage'], 10, 2);
        add_filter('rest_prepare_attachment', [$this, 'filterRestPage'], 10, 2);
        add_filter('oembed_request_post_id', [$this, 'filterEmbedPostId']);
        add_action('pre_get_comments', [$this, 'filterCommentQuery']);
    }

    /** The post, or the page an attachment belongs to, is visible to the current user. */
    public function currentUserCanView(int $postId): bool {
        $parentId = (int) wp_get_post_parent_id($postId);
        return !in_array($postId, $this->getHiddenPageIds(), true)
            && ($parentId <= 0 || !in_array($parentId, $this->getHiddenPageIds(), true));
    }

    /** oEmbed of a hidden page finds nothing. */
    public function filterEmbedPostId(int $postId): int {
        return $postId > 0 && !$this->currentUserCanView($postId) ? 0 : $postId;
    }

    /** Comments on hidden pages are left out of every comment query (REST, feeds, widgets). */
    public function filterCommentQuery(\WP_Comment_Query $query): void {
        $hidden = $this->getHiddenPageIds();
        if ($hidden === []) {
            return;
        }
        $excluded = array_filter(array_map('intval', (array) ($query->query_vars['post__not_in'] ?? [])));
        $query->query_vars['post__not_in'] = array_values(array_unique(array_merge($excluded, $hidden)));
    }

    /**
     * Pages of workspaces the current user does not belong to; none for administrators.
     *
     * @return array<int,int>
     */
    public function getHiddenPageIds(): array {
        if ($this->hiddenPageIds !== null) {
            return $this->hiddenPageIds;
        }
        $this->hiddenPageIds = [];
        if (current_user_can('manage_options')) {
            return $this->hiddenPageIds;
        }

        global $wpdb;
        // Read the meta directly: a WP_Query here would run through filterQuery.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND meta_value <> %s',
            $wpdb->postmeta,
            WorkspaceMembershipService::PAGE_WORKSPACE_META_KEY,
            ''
        ), ARRAY_A);
        $ownWorkspaces = $this->memberships->getUserWorkspaceIds(get_current_user_id());
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!in_array((string) ($row['meta_value'] ?? ''), $ownWorkspaces, true)) {
                $this->hiddenPageIds[] = (int) ($row['post_id'] ?? 0);
            }
        }
        return $this->hiddenPageIds;
    }

    /** Leave out pages of workspaces the current user does not belong to. */
    public function filterQuery(\WP_Query $query): void {
        if (current_user_can('manage_options')) {
            return;
        }
        $hidden = $this->getHiddenPageIds();
        if ($hidden !== []) {
            // Attachments and child pages of hidden pages are hidden too.
            $excludedParents = array_filter(array_map('intval', (array) $query->get('post_parent__not_in')));
            $query->set('post_parent__not_in', array_values(array_unique(array_merge($excludedParents, $hidden))));
        }

        $postTypes = array_filter((array) $query->get('post_type'));
        if ($postTypes !== [] && array_intersect($postTypes, ['page', 'any']) === []) {
            return;
        }

        $visible = [
            'relation' => 'OR',
            ['key' => WorkspaceMembershipService::PAGE_WORKSPACE_META_KEY, 'compare' => 'NOT EXISTS'],
            ['key' => WorkspaceMembershipService::PAGE_WORKSPACE_META_KEY, 'value' => ''],
        ];
        $workspaceIds = $this->memberships->getUserWorkspaceIds(get_current_user_id());
        if ($workspaceIds !== []) {
            $visible[] = ['key' => WorkspaceMembershipService::PAGE_WORKSPACE_META_KEY, 'value' => $workspaceIds, 'compare' => 'IN'];
        }

        $existing = $query->get('meta_query');
        $query->set('meta_query', is_array($existing) && $existing !== []
            ? ['relation' => 'AND', $existing, $visible]
            : [$visible]);
    }

    /** A direct link to another workspace's page shows the 404 page. */
    public function hideSingularPage(): void {
        $postId = (int) get_queried_object_id();
        if (!is_singular() || $postId <= 0 || $this->currentUserCanView($postId)) {
            return;
        }

        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /**
     * @param mixed $response
     * @return mixed
     */
    public function filterRestPage($response, \WP_Post $post) {
        if ($this->currentUserCanView((int) $post->ID)) {
            return $response;
        }

        return new \WP_REST_Response([
            'code' => 'rest_post_invalid_id',
            'message' => __('Invalid post ID.', 'avpvh-ai-search'),
            'data' => ['status' => 404],
        ], 404);
    }
}
