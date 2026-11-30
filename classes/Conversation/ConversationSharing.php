<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Chats are personal; their owner can share one with a group (workspace) they
 * belong to. Members of that group can then read it. The conversation itself
 * stays in the owner's storage: each workspace keeps an index of what is
 * shared with it, and every read checks the owner's entry again, so a chat
 * the owner unshared or deleted is gone for the group at once.
 */
class ConversationSharing {
    private const OPTION_SHARED_INDEX = 'geweb_aisearch_shared_conversations';
    private const MAX_SHARED_PER_WORKSPACE = 500;

    private WorkspaceMembershipService $memberships;

    public function __construct(?WorkspaceMembershipService $memberships = null) {
        $this->memberships = $memberships ?? new WorkspaceMembershipService();
    }

    /**
     * The groups the current user can share with: id and name.
     *
     * @return array<int,array{id:string,name:string}>
     */
    public function getShareableWorkspaces(): array {
        $definitions = (new WorkspaceRegistry())->getWorkspaceDefinitions();
        $workspaces = [];
        foreach ($this->memberships->getUserWorkspaceIds(get_current_user_id()) as $workspaceId) {
            if (isset($definitions[$workspaceId])) {
                $workspaces[] = ['id' => $workspaceId, 'name' => (string) $definitions[$workspaceId]['name']];
            }
        }
        return $workspaces;
    }

    /**
     * Share (or stop sharing) one of the current user's chats with a group.
     *
     * @return array<int,string>|null The groups the chat is now shared with; null when not allowed.
     */
    public function setShared(ConversationManager $conversations, string $conversationId, string $workspaceId, bool $shared): ?array {
        $userId = get_current_user_id();
        $workspaceId = WorkspaceRegistry::normalizeWorkspaceId($workspaceId);
        $conversation = $conversations->getOwnConversation($conversationId);
        if ($userId <= 0 || $conversation === null || !$this->memberships->userBelongsToWorkspace($userId, $workspaceId)) {
            return null;
        }

        $workspaceIds = array_values(array_diff(self::sharedWorkspaceIds($conversation), [$workspaceId]));
        if ($shared) {
            $workspaceIds[] = $workspaceId;
        }
        $conversations->setSharedWorkspaceIds($conversationId, $workspaceIds);
        $this->updateIndex($workspaceId, $userId, $conversationId, $shared);

        return $workspaceIds;
    }

    /**
     * Chats shared with the current user's groups, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function getSharedSummaries(): array {
        $userId = get_current_user_id();
        $exporter = new ConversationFrontendExporter();
        $summaries = [];
        foreach ($this->getShareableWorkspaces() as $workspace) {
            foreach ($this->readIndex($workspace['id']) as $entry) {
                $conversation = $this->resolveShared((int) $entry['owner_id'], (string) $entry['conversation_id'], $workspace['id']);
                if ($conversation === null) {
                    continue;
                }
                $summaries[] = array_merge($exporter->exportSummary($conversation), [
                    'ownerId' => (int) $entry['owner_id'],
                    'ownerName' => self::displayName((int) $entry['owner_id']),
                    'isOwn' => (int) $entry['owner_id'] === $userId,
                    'workspaceId' => $workspace['id'],
                    'workspaceName' => $workspace['name'],
                ]);
            }
        }
        usort($summaries, static fn(array $a, array $b): int => $b['savedAt'] <=> $a['savedAt']);
        return $summaries;
    }

    /**
     * A shared chat with its messages, for a member of the group it is shared with.
     *
     * @return array<string,mixed>|null
     */
    public function getSharedConversation(ConversationManager $conversations, int $ownerId, string $conversationId, string $workspaceId): ?array {
        $workspaceId = WorkspaceRegistry::normalizeWorkspaceId($workspaceId);
        if (!$this->memberships->userBelongsToWorkspace(get_current_user_id(), $workspaceId)) {
            return null;
        }
        $conversation = $this->resolveShared($ownerId, $conversationId, $workspaceId);
        if ($conversation === null) {
            return null;
        }

        $messages = $conversations->normalizeConversationMessages(
            isset($conversation['messages']) && is_array($conversation['messages']) ? $conversation['messages'] : []
        );
        return array_merge((new ConversationFrontendExporter())->export($conversation, $messages), [
            'ownerId' => $ownerId,
            'ownerName' => self::displayName($ownerId),
            'workspaceId' => $workspaceId,
        ]);
    }

    /**
     * Drop a deleted chat from every group index it was listed in.
     *
     * @param array<int,string> $workspaceIds
     */
    public function forget(int $ownerId, string $conversationId, array $workspaceIds): void {
        foreach ($workspaceIds as $workspaceId) {
            $this->updateIndex((string) $workspaceId, $ownerId, $conversationId, false);
        }
    }

    /**
     * @param array<string,mixed> $conversation
     * @return array<int,string>
     */
    public static function sharedWorkspaceIds(array $conversation): array {
        $ids = isset($conversation['shared_workspace_ids']) && is_array($conversation['shared_workspace_ids'])
            ? $conversation['shared_workspace_ids']
            : [];
        return array_values(array_unique(array_filter(array_map('strval', $ids))));
    }

    /**
     * The owner's chat, only while the owner still shares it with this group.
     *
     * @return array<string,mixed>|null
     */
    private function resolveShared(int $ownerId, string $conversationId, string $workspaceId): ?array {
        $conversation = $ownerId > 0 ? ConversationManager::findConversationOfUser($ownerId, $conversationId) : null;
        return $conversation !== null && in_array($workspaceId, self::sharedWorkspaceIds($conversation), true)
            ? $conversation
            : null;
    }

    private function updateIndex(string $workspaceId, int $ownerId, string $conversationId, bool $shared): void {
        $index = $this->readIndex($workspaceId);
        $key = $ownerId . ':' . $conversationId;
        unset($index[$key]);
        if ($shared) {
            $index = [$key => ['owner_id' => $ownerId, 'conversation_id' => $conversationId, 'shared_at' => time()]] + $index;
        }
        update_option(self::indexOptionName($workspaceId), array_slice($index, 0, self::MAX_SHARED_PER_WORKSPACE, true), false);
    }

    /** @return array<string,array{owner_id:int,conversation_id:string,shared_at:int}> */
    private function readIndex(string $workspaceId): array {
        $index = get_option(self::indexOptionName($workspaceId), []);
        return is_array($index) ? array_filter($index, 'is_array') : [];
    }

    private static function indexOptionName(string $workspaceId): string {
        return UserScope::getOptionNameForScope(self::OPTION_SHARED_INDEX, 'workspace_' . WorkspaceRegistry::normalizeWorkspaceId($workspaceId));
    }

    private static function displayName(int $userId): string {
        $user = get_userdata($userId);
        return $user instanceof \WP_User ? (string) $user->display_name : '';
    }
}
