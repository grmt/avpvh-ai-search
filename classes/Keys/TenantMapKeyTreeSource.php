<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Child-site tenant labels only: directory permissions are verified at the root. */
class TenantMapKeyTreeSource implements KeyTreeSource {
    public function __construct(private array $tenants) {}
    public function nodes(): array {
        $nodes = [];
        foreach ($this->tenants as $id => $tenant) {
            $nodes['tenant:' . $id] = ['label' => $tenant['label'], 'parent' => $tenant['parent'] !== '' ? 'tenant:' . $tenant['parent'] : ''];
        }
        return $nodes;
    }
    public function memberNodes(int $userId): array { return []; }
    public function directAdminNodes(int $userId): array { return []; }
    public function membersOf(string $node): array { return []; }
}
