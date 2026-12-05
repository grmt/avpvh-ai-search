<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Which Gemini key a user's AI answers use. A user uses exactly one key at
 * a time: their own, or one of the shared keys their groups make available
 * (through the group tree, recursively). The user picks it; without a pick,
 * the own key wins, and otherwise a single available shared key.
 */
class KeyResolver {
    public const META_CHOICE = 'geweb_aisearch_active_key';
    public const OWN = 'own';

    private KeyDirectory $directory;
    private SharedKeyStore $store;
    private ?KeyBrokerClient $broker;

    public function __construct(?KeyDirectory $directory = null, ?SharedKeyStore $store = null, ?KeyBrokerClient $broker = null) {
        $this->directory = $directory ?? KeyDirectory::current();
        $this->store = $store ?? new SharedKeyStore();
        $this->broker = $broker ?? KeyBrokerClient::current();
    }

    /**
     * Shared keys available to the user: granted to them, or to one of their
     * groups or a group above it.
     *
     * @return array<string,array{id:string,label:string,node:string,secret:string,created_by:int,created_at:int}>
     */
    public function availableSharedKeys(int $userId): array {
        if ($userId <= 0) {
            return [];
        }
        $identity = $this->directory->ldapSource()?->identity($userId);
        $keys = $this->keysFor($this->directory->memberNodes($userId), $userId, $identity['subject'] ?? '');
        foreach ($this->brokerListing($userId)['keys'] as $key) {
            $id = 'b:' . $key['id'];
            $keys[$id] = ['id' => $id, 'label' => $key['label'], 'group_label' => $key['group_label']];
        }
        return $keys;
    }

    /** Shared entitlement logic for local users and broker subjects. */
    public function keysFor(array $memberNodes, int $userId = 0, string $subject = ''): array {
        $reach = [];
        foreach ($memberNodes as $node) {
            $reach = array_merge($reach, $this->directory->lineage($node));
        }
        $keys = $this->store->keys();
        $available = [];
        $configured = KeyTenantConfig::current()->present();
        foreach ($this->store->grants() as $grant) {
            $key = $keys[$grant['key_id']] ?? null;
            if ($key !== null && (!$configured || $this->directory->exists($key['node'])) && $this->grantApplies($grant, $key, $reach, $userId, $subject)) {
                $available[$grant['key_id']] = $key;
            }
        }
        return $available;
    }

    private function grantApplies(array $grant, array $key, array $reach, int $userId, string $subject): bool {
        return match ($grant['type']) {
            SharedKeyStore::GRANT_USER => $userId > 0 && (int) $grant['target'] === $userId,
            SharedKeyStore::GRANT_SUBJECT => $subject !== '' && $grant['target'] === $subject && in_array($key['node'], $reach, true),
            SharedKeyStore::GRANT_GROUP => in_array($grant['target'], $reach, true),
            default => false,
        };
    }

    /** The user's own pick ('own' or a shared key id), '' when they made none. */
    public function choice(int $userId): string {
        $choice = get_user_meta($userId, self::META_CHOICE, true);
        return is_string($choice) ? $choice : '';
    }

    /** Pick a key; false when it is not available to the user. */
    public function choose(int $userId, string $choice): bool {
        $allowed = $choice === self::OWN ? UserGeminiKey::has($userId) : isset($this->availableSharedKeys($userId)[$choice]);
        if (!$allowed) {
            return false;
        }
        update_user_meta($userId, self::META_CHOICE, $choice);
        return true;
    }

    /**
     * The key for the user's next answer, or null when they have none.
     *
     * @return array{key_id:string,api_key:string}|null key_id is 'own' or a shared key id
     */
    public function resolve(int $userId, string $kind = 'chat'): ?array {
        $keyId = $userId > 0 ? $this->activeKeyId($userId) : '';
        if ($keyId === '') {
            return null;
        }
        if (str_starts_with($keyId, 'b:') && $this->broker !== null) {
            return ['key_id' => $keyId, 'transport' => new KeyBrokerTransport($this->broker, KeyBrokerClient::subject($userId), substr($keyId, 2), $kind)];
        }
        $apiKey = $keyId === self::OWN ? UserGeminiKey::get($userId) : $this->store->apiKey($keyId);
        return $apiKey !== '' ? ['key_id' => $keyId, 'api_key' => $apiKey] : null;
    }

    public function requestNodes(int $userId): array {
        $nodes = [];
        foreach ($this->directory->memberNodes($userId) as $node) {
            $nodes[$node] = $this->directory->label($node);
        }
        foreach ($this->brokerListing($userId)['request_nodes'] as $node) {
            $nodes[$node['id']] = $node['label'];
        }
        return $nodes;
    }

    private function brokerListing(int $userId): array {
        return $this->broker?->listing(KeyBrokerClient::subject($userId)) ?? ['keys' => [], 'request_nodes' => []];
    }

    /** The pick when it is still valid; else the own key, or the only shared key there is; else ''. */
    private function activeKeyId(int $userId): string {
        $hasOwn = UserGeminiKey::has($userId);
        $shared = $this->availableSharedKeys($userId);
        $choice = $this->choice($userId);
        if ($choice !== '' && $choice !== self::OWN && !isset($shared[$choice]) && KeyTenantConfig::current()->present()) {
            return '';
        }
        $valid = ($choice === self::OWN && $hasOwn) || ($choice !== self::OWN && isset($shared[$choice]));
        if ($valid) {
            $keyId = $choice;
        } elseif ($hasOwn) {
            $keyId = self::OWN;
        } else {
            $keyId = count($shared) === 1 ? (string) array_key_first($shared) : '';
        }
        return $keyId;
    }
}
