<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Directory tenants, canonical subjects and their recursive memberships. */
class LdapTreeSource implements KeyTreeSource {
    private static bool $loggedError = false;
    public function __construct(private KeyTenantConfig $config, private LdapDirectory $directory) {}

    public function nodes(): array {
        $nodes = [];
        foreach ($this->config->get('tenants', []) as $id => $tenant) {
            $nodes['tenant:' . $id] = ['label' => $tenant['label'], 'parent' => $tenant['parent'] === '' ? '' : 'tenant:' . $tenant['parent']];
        }
        return $nodes;
    }

    public function identity(int $userId): ?array {
        $meta = get_user_meta($userId, 'avpvh_directory_subject', true);
        $user = get_userdata($userId);
        $email = $user->user_email ?? '';
        $lookup = is_string($meta) && $meta !== '' ? $meta : $email;
        $cacheKey = 'geweb_aisearch_identity_' . hash('sha256', $this->config->fingerprint() . ':' . $userId . ':' . $lookup);
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $person = $this->lookupIdentity($meta, $email);
        $identity = $person === null ? null : $this->subjectIdentity($person['uid']);
        if ($identity !== null) {
            set_transient($cacheKey, $identity, 300);
        }
        return $identity;
    }

    private function lookupIdentity($meta, string $email): ?array {
        if (is_string($meta) && $meta !== '') {
            $parts = explode('/', $meta);
            return count($parts) === 2 && $parts[0] !== '' ? $this->directory->findByUid($parts[1]) : null;
        }
        return $email !== '' ? $this->directory->findByEmail($email) : null;
    }

    /** The broker uses this directly; it never creates or impersonates WP users. */
    public function subjectIdentity(string $uid): ?array {
        $person = $this->directory->findByUid($uid);
        $groups = $person === null ? null : $this->directory->groupsOf($person['dn']);
        if ($groups === null) {
            $this->reportError();
            return null;
        }
        return ['subject' => $person['uid'], 'name' => $person['name'], 'groups' => $groups];
    }

    private function reportError(): void {
        if (!self::$loggedError) {
            error_log('geweb-ai-search: directory identity or group lookup unavailable.');
            self::$loggedError = true;
        }
    }

    public function subjectNodes(array $identity, string $field = 'member_group'): array {
        $nodes = [];
        foreach ($this->config->get('tenants', []) as $id => $tenant) {
            if (in_array($tenant[$field], $identity['groups'], true)) {
                $nodes[] = 'tenant:' . $id;
            }
        }
        return $nodes;
    }
    public function memberNodes(int $userId): array {
        $identity = $this->identity($userId);
        return $identity !== null ? $this->subjectNodes($identity) : [];
    }
    public function directAdminNodes(int $userId): array {
        $identity = $this->identity($userId);
        return $identity !== null ? $this->subjectNodes($identity, 'admin_group') : [];
    }
    public function membersOf(string $node): array {
        $tenant = $this->config->get('tenants', [])[substr($node, 7)] ?? null;
        if (!str_starts_with($node, 'tenant:') || $tenant === null) {
            return [];
        }
        $people = $this->directory->membersOfGroup($tenant['member_group']);
        if ($people === null) {
            $this->reportError();
            return [];
        }
        $members = [];
        foreach ($people as $person) {
            $members['subject:' . $person['uid']] = $person['name'] . ' (' . $person['uid'] . ')';
        }
        return $members;
    }
}
