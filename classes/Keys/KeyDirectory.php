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
    private array $nodes = [];
    /** @var KeyTreeSource[] */
    private array $sources;

    /** Preserve phase A constructor arguments; sources optionally replace them. */
    public function __construct(?array $tenant = null, ?callable $userGroups = null, ?WorkspaceRegistry $registry = null, ?WorkspaceMembershipService $memberships = null, ?array $sources = null) {
        $this->sources = $sources ?? $this->legacySources($tenant, $userGroups, $registry, $memberships);
        foreach ($this->sources as $source) {
            $this->nodes += $source->nodes();
        }
    }

    private function legacySources(?array $tenant, ?callable $groups, ?WorkspaceRegistry $registry, ?WorkspaceMembershipService $memberships): array {
        $sources = [];
        if ($tenant !== null && $tenant['tenant_id'] !== '') {
            $sources[] = new TenantChainKeyTreeSource($tenant, $groups ?? static fn(int $id): array => []);
        }
        $sources[] = new WorkspaceKeyTreeSource($tenant !== null ? 'tenant:' . $tenant['tenant_id'] : '', $registry, $memberships);
        return $sources;
    }

    /** The tree of this site: from AV-PvH Members in tenant mode, else flat. */
    public static function current(): self {
        $settings = KeyTenantConfig::current();
        if ($settings->present()) {
            return self::configured($settings);
        }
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

    public static function configured(KeyTenantConfig $settings, ?LdapDirectory $ldap = null): self {
        $sources = [];
        $parent = '';
        if ($settings->valid()) {
            $parent = 'tenant:' . $settings->get('site_tenant');
            $directory = $settings->get('directory');
            if (is_array($directory)) {
                $sources[] = new LdapTreeSource($settings, $ldap ?? new LdapDirectory(new NativeLdapAdapter($directory), $directory['base_dn']));
            } elseif ($settings->get('broker') !== null) {
                $sources[] = new TenantMapKeyTreeSource($settings->get('tenants'));
            }
        }
        $sources[] = new WorkspaceKeyTreeSource($sources !== [] ? $parent : '');
        return new self(sources: $sources);
    }

    public function ldapSource(): ?LdapTreeSource {
        foreach ($this->sources as $source) {
            if ($source instanceof LdapTreeSource) {
                return $source;
            }
        }
        return null;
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
        foreach ($this->sources as $source) {
            $nodes = array_merge($nodes, $source->memberNodes($userId));
        }
        return array_values(array_unique($nodes));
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
        foreach ($this->sources as $source) {
            $direct = array_merge($direct, $source->directAdminNodes($userId));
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
    /** All eligible grant targets with collision-free, typed references. */
    public function memberTargetsWithin(string $node): array {
        $members = [];
        foreach (array_keys($this->nodes) as $candidate) {
            if ($this->isWithin($candidate, $node)) {
                foreach ($this->sources as $source) {
                    $members += $source->membersOf($candidate);
                }
            }
        }
        return $members;
    }

}
