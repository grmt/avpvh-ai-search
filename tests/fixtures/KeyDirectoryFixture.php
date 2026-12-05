<?php
use Geweb\AISearch\{KeyTenantConfig, LdapAdapter, LdapDirectory};

/** Fictitious in-memory LDAP server, shared by directory and broker tests. */
final class KeyDirectoryFixture implements LdapAdapter {
    public array $entries = [];
    public bool $unavailable = false;
    public int $reads = 0;
    public string $secretFile;

    public function __construct() {
        $this->secretFile = tempnam(sys_get_temp_dir(), 'ai-key-test-');
        file_put_contents($this->secretFile, str_repeat('fixture-secret-', 4));
        $this->person('alice', 'Alice', 'alice@example.test');
        $this->person('admin', 'Admin', 'admin@example.test');
        $this->group('leaf-members', ['uid=alice,dc=example']);
        $this->group('branch-members', ['cn=leaf-members,dc=example']);
        $this->group('root-members', ['cn=branch-members,dc=example']);
        $this->group('branch-admins', ['uid=admin,dc=example']);
    }
    public function __destruct() { unlink($this->secretFile); }
    public function person(string $uid, string $name, string $email): void {
        $this->entries['uid=' . $uid . ',dc=example'] = ['dn' => 'uid=' . $uid . ',dc=example', 'uid' => [$uid], 'displayname' => [$name], 'mail' => [$email], 'objectclass' => ['inetOrgPerson']];
    }
    public function group(string $cn, array $members): void {
        $this->entries['cn=' . $cn . ',dc=example'] = ['dn' => 'cn=' . $cn . ',dc=example', 'cn' => [$cn], 'member' => $members, 'objectclass' => ['groupOfNames']];
    }
    public function config(array $extra = []): KeyTenantConfig {
        $tenants = [];
        foreach (['root' => '', 'branch' => 'root', 'leaf' => 'branch'] as $id => $parent) {
            $tenants[$id] = ['parent' => $parent, 'label' => ucfirst($id), 'admin_group' => $id . '-admins', 'member_group' => $id . '-members', 'site' => 'https://' . $id . '.example.test'];
        }
        return new KeyTenantConfig(array_replace(['site_tenant' => 'root', 'tenants' => $tenants, 'directory' => ['url' => 'ldap://directory.example.test', 'bind_dn' => 'cn=reader,dc=example', 'base_dn' => 'dc=example', 'bind_password_file' => $this->secretFile]], $extra));
    }
    public function directory(): LdapDirectory { return new LdapDirectory($this, 'dc=example'); }
    public function search(string $base, string $filter, array $attributes, bool $baseOnly = false): ?array {
        $this->reads++;
        if ($this->unavailable) {
            return null;
        }
        if ($baseOnly) {
            return isset($this->entries[$base]) ? [$this->entries[$base]] : [];
        }
        preg_match('/\(objectClass=([^)]*)\)/', $filter, $class);
        preg_match('/\((uid|mail|cn|member)=([^)]*)\)/', $filter, $attribute);
        $value = preg_replace_callback('/\\\\([0-9a-f]{2})/i', static fn(array $m): string => chr(hexdec($m[1])), $attribute[2] ?? '');
        return array_values(array_filter($this->entries, static fn(array $row): bool => in_array($class[1], $row['objectclass'], true) && in_array($value, $row[$attribute[1]] ?? [], true)));
    }
}
