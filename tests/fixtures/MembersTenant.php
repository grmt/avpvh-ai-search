<?php
declare(strict_types=1);

/** The Members plugin's public tenant/SSO contract, loaded only in isolation. */
final class AVPVH_Tenant_Config {
    public function __construct(private array $data, private bool $valid = true) {}
    public static function current(): ?self { return $GLOBALS['test_members_tenant'] ?? null; }
    public function is_valid(): bool { return $this->valid; }
    public function tenant_id(): string { return $this->data['tenant_id']; }
    public function member_group(): string { return $this->data['member_group']; }
    public function get(string $name) { return $this->data[$name] ?? null; }
}
final class AVPVH_Tenant_SSO {
    public static function user_groups(int $userId): array { return $GLOBALS['test_members_groups'][$userId] ?? []; }
}
