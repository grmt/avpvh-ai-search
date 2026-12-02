<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Gemini keys that group admins make available, and to whom: a group (and
 * every group below it) or a single member. Keys are stored encrypted and
 * never leave the server.
 */
class SharedKeyStore {
    public const OPTION_KEYS = 'geweb_aisearch_shared_keys';
    public const OPTION_GRANTS = 'geweb_aisearch_shared_key_grants';
    public const GRANT_GROUP = 'group';
    public const GRANT_USER = 'user';
    public const GRANT_SUBJECT = 'subject';

    /**
     * @return array<string,array{id:string,label:string,node:string,secret:string,created_by:int,created_at:int}>
     */
    public function keys(): array {
        $keys = get_option(self::OPTION_KEYS, []);
        return is_array($keys) ? $keys : [];
    }

    /** @return array{id:string,label:string,node:string,secret:string,created_by:int,created_at:int}|null */
    public function find(string $keyId): ?array {
        return $this->keys()[$keyId] ?? null;
    }

    public function apiKey(string $keyId): string {
        $key = $this->find($keyId);
        return $key !== null ? Encryption::decrypt($key['secret']) : '';
    }

    public function hint(string $keyId): string {
        $apiKey = $this->apiKey($keyId);
        return $apiKey !== '' ? '…' . substr($apiKey, -4) : '';
    }

    public function addKey(string $label, string $node, string $apiKey, int $userId): string {
        $keys = $this->keys();
        $keyId = 'k' . strtolower(wp_generate_password(10, false, false));
        $keys[$keyId] = [
            'id' => $keyId,
            'label' => $label,
            'node' => $node,
            'secret' => Encryption::encrypt($apiKey),
            'created_by' => $userId,
            'created_at' => time(),
        ];
        update_option(self::OPTION_KEYS, $keys, false);
        return $keyId;
    }

    /** Removes the key and every grant of it. */
    public function removeKey(string $keyId): void {
        $keys = $this->keys();
        unset($keys[$keyId]);
        update_option(self::OPTION_KEYS, $keys, false);
        update_option(self::OPTION_GRANTS, array_values(array_filter($this->grants(), static fn(array $grant): bool => $grant['key_id'] !== $keyId)), false);
    }

    /**
     * @return array<int,array{id:string,key_id:string,type:string,target:string,granted_by:int,granted_at:int}>
     */
    public function grants(): array {
        $grants = get_option(self::OPTION_GRANTS, []);
        return is_array($grants) ? array_values($grants) : [];
    }

    /** @return array<int,array{id:string,key_id:string,type:string,target:string,granted_by:int,granted_at:int}> */
    public function grantsOf(string $keyId): array {
        return array_values(array_filter($this->grants(), static fn(array $grant): bool => $grant['key_id'] === $keyId));
    }

    /** Make a key available to a group (and below) or to one user; no duplicates. */
    public function grant(string $keyId, string $type, string $target, int $grantedBy): void {
        $grants = $this->grants();
        foreach ($grants as $grant) {
            if ($grant['key_id'] === $keyId && $grant['type'] === $type && $grant['target'] === $target) {
                return;
            }
        }
        $grants[] = [
            'id' => 'g' . strtolower(wp_generate_password(10, false, false)),
            'key_id' => $keyId,
            'type' => $type,
            'target' => $target,
            'granted_by' => $grantedBy,
            'granted_at' => time(),
        ];
        update_option(self::OPTION_GRANTS, $grants, false);
    }

    public function revoke(string $grantId): void {
        update_option(self::OPTION_GRANTS, array_values(array_filter($this->grants(), static fn(array $grant): bool => $grant['id'] !== $grantId)), false);
    }

    /** @return array{id:string,key_id:string,type:string,target:string,granted_by:int,granted_at:int}|null */
    public function findGrant(string $grantId): ?array {
        foreach ($this->grants() as $grant) {
            if ($grant['id'] === $grantId) {
                return $grant;
            }
        }
        return null;
    }
}
