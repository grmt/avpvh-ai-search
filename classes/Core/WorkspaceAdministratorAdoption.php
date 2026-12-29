<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Administrators created or promoted after the workspace bootstrap join the
 * site's only workspace as its admin, as the bootstrap did for the
 * administrators that existed then. Without this such an administrator has no
 * workspace, and the setup checklist reports the workspace's API key and store
 * as missing although they are set.
 *
 * Other users still join only when an administrator adds them, and nobody is
 * added automatically once a site has more than one workspace.
 */
class WorkspaceAdministratorAdoption {
    public static function registerHooks(): void {
        add_action('user_register', [self::class, 'adopt'], 20, 1);
        add_action('set_user_role', [self::class, 'adopt'], 20, 1);
        add_action('add_user_role', [self::class, 'adopt'], 20, 1);
        add_action('granted_super_admin', [self::class, 'adopt'], 20, 1);
    }

    /** @param mixed $userId */
    public static function adopt($userId): void {
        $userId = absint($userId);
        if ($userId <= 0 || !user_can($userId, 'manage_options')) {
            return;
        }

        $workspaceId = self::onlyWorkspaceId();
        if ($workspaceId === '') {
            return;
        }

        $membershipService = new WorkspaceMembershipService();
        if (!empty($membershipService->getUserMemberships($userId))) {
            return;
        }

        update_user_meta(
            $userId,
            WorkspaceMembershipService::USER_WORKSPACES_META_KEY,
            [[
                'workspace_id' => $workspaceId,
                'role' => WorkspaceMembershipService::ROLE_ADMIN,
                'external_groups' => [],
            ]]
        );
    }

    private static function onlyWorkspaceId(): string {
        $definitions = (new WorkspaceRegistry())->getWorkspaceDefinitions();
        if (count($definitions) !== 1) {
            return '';
        }

        return (string) array_key_first($definitions);
    }
}
