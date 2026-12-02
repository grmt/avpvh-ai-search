<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Compatibility source for AV-PvH Members' original tenant chain. */
class TenantChainKeyTreeSource implements KeyTreeSource {
    private array $nodes = [];
    private array $adminGroups = [];
    private $groups;
    private string $site;
    private string $memberGroup;

    public function __construct(array $tenant, callable $groups) {
        $this->groups = $groups;
        $this->site = 'tenant:' . $tenant['tenant_id'];
        $this->memberGroup = $tenant['member_group'];
        $chain = array_merge(array_values($tenant['ancestors']), [$tenant['tenant_id']]);
        $admins = array_merge(array_values($tenant['ancestor_admin_groups']), [$tenant['admin_group']]);
        $parent = '';
        foreach ($chain as $index => $id) {
            $node = 'tenant:' . $id;
            $this->nodes[$node] = ['label' => $id, 'parent' => $parent];
            $this->adminGroups[$node] = $admins[$index] ?? '';
            $parent = $node;
        }
    }
    public function nodes(): array { return $this->nodes; }
    public function memberNodes(int $userId): array {
        return in_array($this->memberGroup, ($this->groups)($userId), true) ? [$this->site] : [];
    }
    public function directAdminNodes(int $userId): array {
        return array_keys(array_filter($this->adminGroups, fn(string $group): bool => $group !== '' && in_array($group, ($this->groups)($userId), true)));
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
