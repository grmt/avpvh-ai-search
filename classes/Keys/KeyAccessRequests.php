<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * A member asks the admins of one of their groups for AI access through a
 * shared key; an admin of that group (or a group above it) decides.
 */
class KeyAccessRequests {
    public const OPTION = 'geweb_aisearch_key_access_requests';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    private const MAX_NOTE = 500;

    /**
     * @return array<int,array{id:string,user_id:int,node:string,note:string,status:string,created_at:int,decided_by:int,decided_at:int}>
     */
    public function all(): array {
        $requests = get_option(self::OPTION, []);
        return is_array($requests) ? array_values($requests) : [];
    }

    /** @return array{id:string,user_id:int,node:string,note:string,status:string,created_at:int,decided_by:int,decided_at:int}|null */
    public function find(string $requestId): ?array {
        foreach ($this->all() as $request) {
            if ($request['id'] === $requestId) {
                return $request;
            }
        }
        return null;
    }

    /** A new request, or the user's open request for that group again. */
    public function add(int $userId, string $node, string $note, string $subject = '', string $site = ''): string {
        $requests = $this->all();
        foreach ($requests as $request) {
            if ($request['user_id'] === $userId && $request['node'] === $node && ($request['subject'] ?? '') === $subject && ($request['site'] ?? '') === $site && $request['status'] === self::PENDING) {
                return $request['id'];
            }
        }
        $requestId = 'r' . strtolower(wp_generate_password(10, false, false));
        $requests[] = [
            'id' => $requestId,
            'user_id' => $userId,
            'node' => $node,
            'note' => mb_substr(trim($note), 0, self::MAX_NOTE),
            'status' => self::PENDING,
            'created_at' => time(),
            'decided_by' => 0,
            'decided_at' => 0,
        ];
        if ($subject !== '') {
            $requests[array_key_last($requests)]['subject'] = $subject;
            $requests[array_key_last($requests)]['site'] = $site;
        }
        update_option(self::OPTION, $requests, false);
        return $requestId;
    }

    public function decide(string $requestId, string $status, int $decidedBy): void {
        $requests = $this->all();
        foreach ($requests as $index => $request) {
            if ($request['id'] === $requestId && $request['status'] === self::PENDING) {
                $requests[$index]['status'] = $status;
                $requests[$index]['decided_by'] = $decidedBy;
                $requests[$index]['decided_at'] = time();
            }
        }
        update_option(self::OPTION, $requests, false);
    }

    /**
     * Open requests for groups the user administers.
     *
     * @param array<int,string> $adminNodes
     * @return array<int,array{id:string,user_id:int,node:string,note:string,status:string,created_at:int,decided_by:int,decided_at:int}>
     */
    public function pendingFor(array $adminNodes): array {
        return array_values(array_filter($this->all(), static fn(array $request): bool => $request['status'] === self::PENDING && in_array($request['node'], $adminNodes, true)));
    }

    /** @return array<int,array{id:string,user_id:int,node:string,note:string,status:string,created_at:int,decided_by:int,decided_at:int}> */
    public function ofUser(int $userId): array {
        return array_values(array_filter($this->all(), static fn(array $request): bool => $request['user_id'] === $userId));
    }
}
