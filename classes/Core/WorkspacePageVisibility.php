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

    public function __construct(?WorkspaceMembershipService $memberships = null) {
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
    }

    public function registerHooks(): void {
        add_action('pre_get_posts', [$this, 'filterQuery']);
        add_action('template_redirect', [$this, 'hideSingularPage'], 0);
        add_filter('rest_prepare_page', [$this, 'filterRestPage'], 10, 2);
    }

    public function currentUserCanView(int $postId): bool {
        $workspaceId = $this->memberships->getPageWorkspaceId($postId);
        return $workspaceId === ''
            || current_user_can('manage_options')
            || $this->memberships->userBelongsToWorkspace(get_current_user_id(), $workspaceId);
    }

    /** Leave out pages of workspaces the current user does not belong to. */
    public function filterQuery(\WP_Query $query): void {
        $postTypes = array_filter((array) $query->get('post_type'));
        $mayIncludePages = $postTypes === [] || array_intersect($postTypes, ['page', 'any']) !== [];
        if (!$mayIncludePages || current_user_can('manage_options')) {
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
