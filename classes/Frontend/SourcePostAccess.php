<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Shared visibility policy for frontend source metadata and cached content. */
class SourcePostAccess {
    public static function currentUserCanRead(int $postId): bool {
        return self::canReadPost($postId, []);
    }

    /** @param array<int,bool> $visited */
    private static function canReadPost(int $postId, array $visited): bool {
        if (isset($visited[$postId]) || count($visited) >= 32) {
            return false;
        }
        $post = get_post($postId);
        if (!$post instanceof \WP_Post || !self::hasPublicStatus($post) || $post->post_password !== ''
            || !is_post_type_viewable($post->post_type)) {
            return false;
        }

        $memberships = new WorkspaceMembershipService();
        $workspaceId = $memberships->getPageWorkspaceId($postId);
        if ($workspaceId !== '' && !current_user_can('manage_options')
            && !$memberships->userBelongsToWorkspace(get_current_user_id(), $workspaceId)) {
            return false;
        }

        if ($post->post_type === 'attachment' && $post->post_parent > 0) {
            $visited[$postId] = true;
            if (!self::canReadPost((int) $post->post_parent, $visited)) {
                return false;
            }
        }

        // Anonymous users have no WordPress 'read' capability; public,
        // unscoped posts remain available when guest access is enabled.
        return is_user_logged_in() ? current_user_can('read_post', $postId) : GuestAccess::allowed();
    }

    private static function hasPublicStatus(\WP_Post $post): bool {
        return $post->post_status === 'publish'
            || ($post->post_type === 'attachment' && $post->post_status === 'inherit');
    }
}
