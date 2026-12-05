<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Local workspaces remain local even when tenant groups use LDAP. */
class WorkspaceKeyTreeSource implements KeyTreeSource {
    private array $nodes = [];
    private WorkspaceMembershipService $memberships;

    public function __construct(string $parent = '', ?WorkspaceRegistry $registry = null, ?WorkspaceMembershipService $memberships = null) {
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
        foreach (($registry ?? new WorkspaceRegistry())->getWorkspaceDefinitions() as $id => $definition) {
            $this->nodes['ws:' . $id] = ['label' => (string) $definition['name'], 'parent' => $parent];
        }
    }

    public function nodes(): array { return $this->nodes; }
    public function memberNodes(int $userId): array {
        $nodes = array_map(static fn(string $id): string => 'ws:' . $id, $this->memberships->getUserWorkspaceIds($userId));
        return array_values(array_intersect($nodes, array_keys($this->nodes)));
    }
    public function directAdminNodes(int $userId): array {
        return array_values(array_filter(array_keys($this->nodes), fn(string $node): bool => $this->memberships->userCanAdminWorkspace($userId, substr($node, 3))));
    }
    public function membersOf(string $node): array {
        $members = [];
        foreach (get_users(['fields' => ['ID', 'display_name'], 'number' => 2000]) as $user) {
            if (in_array($node, $this->memberNodes((int) $user->ID), true)) {
                $members['user:' . $user->ID] = (string) $user->display_name;
            }
        }
        return $members;
    }
}
