<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The group tree that shared Gemini keys follow: who belongs to which group
 * and who administers it, recursively down the tree.
 *
 * With AV-PvH Members in tenant mode the tree comes from the directory
 * (OpenLDAP via Authelia): the site's tenant and its ancestors, with one
 * admin group per level; the site's workspaces hang under the site's tenant.
 * Without it the tree is flat: the workspaces, with their WordPress members
 * and workspace admins. WordPress administrators administer every group.
 *
 * Node ids: "tenant:<tenant id>" and "ws:<workspace id>".
 */
class KeyDirectory {
    /** @var array<string,array{label:string,parent:string}> */
    private array $nodes = [];
    /** @var array<string,string> tenant node => its admin group */
    private array $tenantAdminGroups = [];
    private string $siteTenantNode = '';
    private string $memberGroup = '';
    /** @var callable(int):array<int,string> */
    private $userGroups;
    private WorkspaceMembershipService $memberships;

    /**
     * @param array{tenant_id:string,ancestors:array<int,string>,admin_group:string,ancestor_admin_groups:array<int,string>,member_group:string}|null $tenant
     * @param (callable(int):array<int,string>)|null $userGroups Directory groups of a user.
     */
    public function __construct(?array $tenant = null, ?callable $userGroups = null, ?WorkspaceRegistry $registry = null, ?WorkspaceMembershipService $memberships = null) {
        $this->userGroups = $userGroups ?? static fn(int $userId): array => [];
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
        if ($tenant !== null && $tenant['tenant_id'] !== '') {
            $this->addTenantNodes($tenant);
        }
        foreach (($registry ?? new WorkspaceRegistry())->getWorkspaceDefinitions() as $workspaceId => $definition) {
            $this->nodes['ws:' . $workspaceId] = ['label' => (string) $definition['name'], 'parent' => $this->siteTenantNode];
        }
    }

    /** The tree of this site: from AV-PvH Members in tenant mode, else flat. */
    public static function current(): self {
        $tenant = null;
        $userGroups = null;
        if (class_exists('AVPVH_Tenant_Config') && class_exists('AVPVH_Tenant_SSO')) {
            $config = \AVPVH_Tenant_Config::current();
            if ($config !== null && $config->is_valid()) {
                $tenant = [
                    'tenant_id' => $config->tenant_id(),
                    'ancestors' => array_map('strval', (array) $config->get('ancestors')),
                    'admin_group' => (string) $config->get('admin_group'),
                    'ancestor_admin_groups' => array_map('strval', (array) $config->get('ancestor_admin_groups')),
                    'member_group' => $config->member_group(),
                ];
                $userGroups = static fn(int $userId): array => array_map('strval', \AVPVH_Tenant_SSO::user_groups($userId));
            }
        }
        return new self($tenant, $userGroups);
    }

    /** @param array{tenant_id:string,ancestors:array<int,string>,admin_group:string,ancestor_admin_groups:array<int,string>,member_group:string} $tenant */
    private function addTenantNodes(array $tenant): void {
        $chain = array_merge(array_values($tenant['ancestors']), [$tenant['tenant_id']]);
        $adminGroups = array_merge(array_values($tenant['ancestor_admin_groups']), [$tenant['admin_group']]);
        $parent = '';
        foreach ($chain as $index => $tenantId) {
            $node = 'tenant:' . $tenantId;
            $this->nodes[$node] = ['label' => $tenantId, 'parent' => $parent];
            $this->tenantAdminGroups[$node] = (string) ($adminGroups[$index] ?? '');
            $parent = $node;
        }
        $this->siteTenantNode = $parent;
        $this->memberGroup = $tenant['member_group'];
    }

    /** @return array<string,array{label:string,parent:string}> */
    public function nodes(): array {
        return $this->nodes;
    }

    public function exists(string $node): bool {
        return isset($this->nodes[$node]);
    }

    public function label(string $node): string {
        return $this->nodes[$node]['label'] ?? $node;
    }

    /**
     * The node and all nodes above it, nearest first.
     *
     * @return array<int,string>
     */
    public function lineage(string $node): array {
        $lineage = [];
        while ($node !== '' && isset($this->nodes[$node]) && !in_array($node, $lineage, true)) {
            $lineage[] = $node;
            $node = $this->nodes[$node]['parent'];
        }
        return $lineage;
    }

    /** True when $node is $ancestor or lies anywhere below it. */
    public function isWithin(string $node, string $ancestor): bool {
        return in_array($ancestor, $this->lineage($node), true);
    }

    /**
     * Groups the user belongs to directly.
     *
     * @return array<int,string>
     */
    public function memberNodes(int $userId): array {
        if ($userId <= 0) {
            return [];
        }
        $nodes = [];
        if ($this->siteTenantNode !== '' && in_array($this->memberGroup, ($this->userGroups)($userId), true)) {
            $nodes[] = $this->siteTenantNode;
        }
        foreach ($this->memberships->getUserWorkspaceIds($userId) as $workspaceId) {
            if (isset($this->nodes['ws:' . $workspaceId])) {
                $nodes[] = 'ws:' . $workspaceId;
            }
        }
        return $nodes;
    }

    /**
     * Every group the user may administer: the groups they are an admin of,
     * and everything below those. WordPress administrators administer all.
     *
     * @return array<int,string>
     */
    public function adminNodes(int $userId): array {
        if ($userId <= 0) {
            return [];
        }
        if (user_can($userId, 'manage_options')) {
            return array_keys($this->nodes);
        }
        $direct = [];
        $groups = ($this->userGroups)($userId);
        foreach ($this->tenantAdminGroups as $node => $adminGroup) {
            if ($adminGroup !== '' && in_array($adminGroup, $groups, true)) {
                $direct[] = $node;
            }
        }
        foreach (array_keys($this->nodes) as $node) {
            if (str_starts_with($node, 'ws:') && $this->memberships->userCanAdminWorkspace($userId, substr($node, 3))) {
                $direct[] = $node;
            }
        }
        return array_values(array_filter(array_keys($this->nodes), fn(string $node): bool => array_intersect($this->lineage($node), $direct) !== []));
    }

    public function isAdmin(int $userId, string $node): bool {
        return in_array($node, $this->adminNodes($userId), true);
    }

    /**
     * Users who belong to the node or to any group below it.
     *
     * @return array<int,string> user id => display name
     */
    public function membersWithin(string $node): array {
        $members = [];
        foreach (get_users(['fields' => ['ID', 'display_name'], 'number' => 2000]) as $user) {
            foreach ($this->memberNodes((int) $user->ID) as $memberNode) {
                if ($this->isWithin($memberNode, $node)) {
                    $members[(int) $user->ID] = (string) $user->display_name;
                    break;
                }
            }
        }
        return $members;
    }
}
