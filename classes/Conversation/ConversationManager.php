<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

class ConversationManager {
    private const MAX_STRUCTURE_DEPTH = 6;
    private const MAX_STRUCTURE_ITEMS = 100;
    private const MAX_STRUCTURE_STRING_CHARS = 20000;
    private const MAX_MESSAGE_EXTRA_BYTES = 262144;
    private const MAX_CONVERSATION_BYTES = 2097152;
    private const MAX_MESSAGE_CHARS = 200000;
    private const MAX_SUMMARY_CHARS = 300;
    private const MAX_CONTEXT_SUMMARY_CHARS = 20000;

    private const OPTION_CONVERSATIONS = 'geweb_aisearch_conversations';
    private const DEFAULT_CONVERSATION_LIMIT = 50;
    private const LABEL_UNTITLED_CONVERSATION = 'Untitled conversation';

    /**
     * @return array<int,array<string,mixed>>
     */
    public function getConversationLog(): array {
        return array_values($this->getConversationOption());
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function getFrontendConversationSummaries(): array {
        $exporter = new ConversationFrontendExporter();
        return array_map(static function (array $entry) use ($exporter): array {
            return $exporter->exportSummary($entry);
        }, $this->getConversationLog());
    }

    /**
     * @param string $conversationId
     * @return array<string,mixed>|null
     */
    public function getFrontendConversation(string $conversationId): ?array {
        $conversation = $this->getConversationById($conversationId);
        if ($conversation === null) {
            return null;
        }

        return (new ConversationFrontendExporter())->export($conversation, $this->normalizeConversationMessages(
            isset($conversation['messages']) && is_array($conversation['messages']) ? $conversation['messages'] : []
        ));
    }

    /**
     * @param string $conversationId
     * @param string $summary
     * @return bool
     */
    public function renameConversation(string $conversationId, string $summary): bool {
        $conversations = $this->getConversationOption();
        if (!isset($conversations[$conversationId]) || !is_array($conversations[$conversationId])) {
            return false;
        }

        $conversations[$conversationId]['summary'] = $summary;
        UserScope::updateUserScopedOption(self::OPTION_CONVERSATIONS, $conversations, false);
        AdminViewRevision::touchChats();

        return true;
    }

    /**
     * @param string $conversationId
     * @return bool
     */
    public function deleteConversation(string $conversationId): bool {
        $conversations = $this->getConversationOption();
        if (!isset($conversations[$conversationId]) || !is_array($conversations[$conversationId])) {
            return false;
        }

        $sharedWith = ConversationSharing::sharedWorkspaceIds($conversations[$conversationId]);
        unset($conversations[$conversationId]);
        UserScope::updateUserScopedOption(self::OPTION_CONVERSATIONS, $conversations, false);
        (new ConversationSharing())->forget(get_current_user_id(), $conversationId, $sharedWith);
        AdminViewRevision::touchChats();

        return true;
    }

    /**
     * Keep the newest chats; chats that fall off are no longer shared.
     *
     * @param array<string,array<string,mixed>> $conversations
     */
    private function storeTrimmedConversations(array $conversations): void {
        $kept = array_slice($conversations, 0, self::DEFAULT_CONVERSATION_LIMIT, true);
        UserScope::updateUserScopedOption(self::OPTION_CONVERSATIONS, $kept, false);
        $sharing = new ConversationSharing();
        foreach (array_diff_key($conversations, $kept) as $conversationId => $dropped) {
            $sharing->forget(get_current_user_id(), (string) $conversationId, ConversationSharing::sharedWorkspaceIds((array) $dropped));
        }
    }

    /**
     * One of the current user's own chats.
     *
     * @return array<string,mixed>|null
     */
    public function getOwnConversation(string $conversationId): ?array {
        return $this->getConversationById($conversationId);
    }

    /**
     * @param array<int,string> $workspaceIds
     */
    public function setSharedWorkspaceIds(string $conversationId, array $workspaceIds): bool {
        $conversations = $this->getConversationOption();
        if (!isset($conversations[$conversationId]) || !is_array($conversations[$conversationId])) {
            return false;
        }

        $conversations[$conversationId]['shared_workspace_ids'] = array_values(array_unique($workspaceIds));
        UserScope::updateUserScopedOption(self::OPTION_CONVERSATIONS, $conversations, false);
        return true;
    }

    /**
     * Another user's chat, read for sharing. Callers check that it is shared.
     *
     * @return array<string,mixed>|null
     */
    public static function findConversationOfUser(int $userId, string $conversationId): ?array {
        $conversations = get_option(UserScope::getOptionNameForScope(self::OPTION_CONVERSATIONS, 'user_' . $userId), []);
        return is_array($conversations) && isset($conversations[$conversationId]) && is_array($conversations[$conversationId])
            ? $conversations[$conversationId]
            : null;
    }

    /**
     * @param string $conversationId
     * @param array<int,array<string,mixed>> $messages
     * @param string $summary
     * @param bool $compacted
     * @return array<string,mixed>
     */
    public function saveFrontendConversation(string $conversationId, array $messages, string $summary = '', bool $compacted = false, string $contextSummary = ''): array {
        $conversationId = trim($conversationId);
        if ($conversationId === '') {
            $conversationId = 'geweb-ai-' . wp_generate_password(12, false, false);
        }

        $normalizedMessages = $this->enforceStoredContextLimits($this->normalizeConversationMessages($messages));
        $normalizedSummary = trim(mb_substr($summary, 0, self::MAX_SUMMARY_CHARS));
        $contextSummary = mb_substr($contextSummary, 0, self::MAX_CONTEXT_SUMMARY_CHARS);
        if ($normalizedSummary === '') {
            $normalizedSummary = (new ConversationFrontendExporter())->buildSummary($normalizedMessages);
        }

        $conversations = $this->getConversationOption();
        $existing = isset($conversations[$conversationId]) && is_array($conversations[$conversationId])
            ? $conversations[$conversationId]
            : [];
        $now = time();
        $normalizedContextSummary = trim($contextSummary);
        if ($normalizedContextSummary === '' && $compacted) {
            $existingContextSummary = trim((string) ($existing['context_summary'] ?? ''));
            $normalizedContextSummary = $existingContextSummary !== ''
                ? $existingContextSummary
                : '__frontend_compacted__';
        }

        $conversation = [
            'id' => $conversationId,
            'summary' => $normalizedSummary !== '' ? $normalizedSummary : self::LABEL_UNTITLED_CONVERSATION,
            'started_at' => (int) ($existing['started_at'] ?? $now),
            'last_used_at' => $now,
            'provider' => (string) ($existing['provider'] ?? ''),
            'model' => (string) ($existing['model'] ?? ''),
            'request_count' => (int) ($existing['request_count'] ?? 0),
            'input_tokens' => (int) ($existing['input_tokens'] ?? 0),
            'output_tokens' => (int) ($existing['output_tokens'] ?? 0),
            'total_tokens' => (int) ($existing['total_tokens'] ?? 0),
            'estimated_cost_usd' => (float) ($existing['estimated_cost_usd'] ?? 0),
            'messages' => $normalizedMessages,
            'context_summary' => $normalizedContextSummary,
            'shared_workspace_ids' => ConversationSharing::sharedWorkspaceIds($existing),
        ];

        $conversations[$conversationId] = $conversation;
        uasort($conversations, static function (array $a, array $b): int {
            return ((int) ($b['last_used_at'] ?? 0)) <=> ((int) ($a['last_used_at'] ?? 0));
        });

        $this->storeTrimmedConversations($conversations);
        AdminViewRevision::touchChats();

        return $conversation;
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @return array{role:string,content:string,created_at?:int}|null
     */
    public function extractLatestUserMessage(array $messages): ?array {
        for ($index = count($messages) - 1; $index >= 0; $index -= 1) {
            $message = $messages[$index] ?? null;
            if (!is_array($message)) {
                continue;
            }

            $role = isset($message['role']) ? (string) $message['role'] : '';
            $content = trim((string) ($message['content'] ?? ''));
            if ($role !== 'user' || $content === '') {
                continue;
            }

            $result = [
                'role' => 'user',
                'content' => $content,
            ];

            $createdAt = $this->normalizeMessageCreatedAt($message);
            if ($createdAt !== null) {
                $result['created_at'] = $createdAt;
            }

            return $result;
        }

        return null;
    }

    /**
     * @param string $conversationId
     * @param array<int,array<string,mixed>> $incomingMessages
     * @param array{role:string,content:string,created_at?:int}|null $latestUserMessage
     * @return array<int,array<string,mixed>>
     */
    public function buildFullConversationMessages(string $conversationId, array $incomingMessages, ?array $latestUserMessage): array {
        $existing = $conversationId !== '' ? $this->getConversationById($conversationId) : null;
        $storedMessages = $this->enforceStoredContextLimits($this->normalizeConversationMessages(isset($existing['messages']) && is_array($existing['messages']) ? $existing['messages'] : []));

        if (empty($storedMessages)) {
            return !empty($incomingMessages)
                ? $this->enforceStoredContextLimits($this->normalizeConversationMessages($incomingMessages))
                : [];
        }

        if ($latestUserMessage === null) {
            return $storedMessages;
        }

        $lastStored = end($storedMessages);
        if (!is_array($lastStored) || ($lastStored['role'] ?? '') !== 'user' || ($lastStored['content'] ?? '') !== $latestUserMessage['content']) {
            $storedMessages[] = $latestUserMessage;
        }

        return $this->enforceStoredContextLimits($storedMessages);
    }

    /**
     * @param string $conversationId
     * @return string
     */
    public function getConversationContextSummary(string $conversationId): string {
        $conversationId = trim($conversationId);
        if ($conversationId === '') {
            return '';
        }

        $conversation = $this->getConversationById($conversationId);
        if ($conversation === null) {
            return '';
        }

        $summary = trim((string) ($conversation['context_summary'] ?? ''));
        return $summary === '__frontend_compacted__' ? '' : $summary;
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @return array<int,array<string,mixed>>
     */
    public function normalizeConversationMessages(array $messages): array {
        $normalized = [];
        foreach ($messages as $message) {
            $normalizedMessage = $this->normalizeConversationMessage($message);
            if ($normalizedMessage !== null) {
                $normalized[] = $normalizedMessage;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @return array{messages:array<int,array<string,mixed>>,summary:string,compacted:bool}
     */
    public function compactConversationForRequest(array $messages): array {
        $messages = $this->normalizeConversationMessages($messages);
        if (empty($messages)) {
            return [
                'messages' => [],
                'summary' => '',
                'compacted' => false,
            ];
        }

        $maxMessages = FrontendAiContext::getConversationTrimMessageLimit();
        $maxChars = FrontendAiContext::getConversationTrimCharLimit();
        if (count($messages) <= $maxMessages && $this->getConversationMessageLength($messages) <= $maxChars) {
            return [
                'messages' => $messages,
                'summary' => '',
                'compacted' => false,
            ];
        }

        $recentCount = max(2, $maxMessages - 1);
        $recentMessages = array_slice($messages, -$recentCount);
        $olderMessages = array_slice($messages, 0, max(0, count($messages) - $recentCount));
        $summary = (new ConversationFrontendExporter())->buildContextSummary($olderMessages);

        $compactedMessages = $recentMessages;
        if ($summary !== '') {
            array_unshift($compactedMessages, [
                'role' => 'user',
                'content' => $summary,
            ]);
        }

        while ($this->getConversationMessageLength($compactedMessages) > $maxChars && count($compactedMessages) > 3) {
            $removalIndex = $summary !== '' ? 1 : 0;
            if (!isset($compactedMessages[$removalIndex])) {
                break;
            }
            array_splice($compactedMessages, $removalIndex, 1);
        }

        return [
            'messages' => array_values($compactedMessages),
            'summary' => $summary,
            'compacted' => true,
        ];
    }

    /**
     * @param string $conversationId
     * @param array<int,array<string,mixed>> $messages
     * @param string $contextSummary
     * @param array<string,mixed> $result
     * @param AIProviderInterface $provider
     * @return void
     */
    public function recordConversationUsage(string $conversationId, array $messages, string $contextSummary, array $result, AIProviderInterface $provider): void {
        $conversationId = $conversationId !== '' ? $conversationId : 'geweb-ai-' . wp_generate_password(12, false, false);
        $conversations = $this->getConversationOption();
        $now = time();
        $meta = isset($result['meta']) && is_array($result['meta']) ? $result['meta'] : [];
        $usage = isset($meta['usage']) && is_array($meta['usage']) ? $meta['usage'] : [];

        if (isset($conversations[$conversationId]) && is_array($conversations[$conversationId])) {
            $existing = $conversations[$conversationId];
        } else {
            $existing = [
                'id' => $conversationId,
                'summary' => (new ConversationFrontendExporter())->buildSummary($messages),
                'started_at' => $now,
                'last_used_at' => $now,
                'provider' => $provider->getProviderLabel(),
                'model' => method_exists($provider, 'getModel') ? $provider->getModel() : '',
                'request_count' => 0,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'total_tokens' => 0,
                'estimated_cost_usd' => 0.0,
                'messages' => [],
                'context_summary' => '',
            ];
        }

        if (trim((string) ($existing['summary'] ?? '')) === '') {
            $existing['summary'] = (new ConversationFrontendExporter())->buildSummary($messages);
        }

        $existing['last_used_at'] = $now;
        $existing['provider'] = isset($meta['provider']) ? (string) $meta['provider'] : $provider->getProviderLabel();
        if (isset($meta['model'])) {
            $existing['model'] = (string) $meta['model'];
        } elseif (method_exists($provider, 'getModel')) {
            $existing['model'] = $provider->getModel();
        } else {
            $existing['model'] = '';
        }
        $existing['request_count'] = (int) ($existing['request_count'] ?? 0) + 1;
        $existing['input_tokens'] = (int) ($existing['input_tokens'] ?? 0) + (int) ($usage['input_tokens'] ?? 0);
        $existing['output_tokens'] = (int) ($existing['output_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0);
        $existing['total_tokens'] = (int) ($existing['total_tokens'] ?? 0) + (int) ($usage['total_tokens'] ?? 0);
        $existing['estimated_cost_usd'] = (float) ($existing['estimated_cost_usd'] ?? 0) + (float) ($meta['estimated_cost_usd'] ?? 0);
        $existing['messages'] = $this->enforceStoredContextLimits($this->normalizeConversationMessages($messages));
        $existing['context_summary'] = $contextSummary;

        $conversations[$conversationId] = $existing;

        uasort($conversations, static function (array $a, array $b): int {
            return ((int) ($b['last_used_at'] ?? 0)) <=> ((int) ($a['last_used_at'] ?? 0));
        });

        $this->storeTrimmedConversations($conversations);
        AdminViewRevision::touchChats();
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function getConversationOption(): array {
        $conversations = UserScope::getUserScopedOption(self::OPTION_CONVERSATIONS, []);
        return is_array($conversations) ? $conversations : [];
    }

    /**
     * @param string $conversationId
     * @return array<string,mixed>|null
     */
    private function getConversationById(string $conversationId): ?array {
        $conversations = $this->getConversationOption();
        return isset($conversations[$conversationId]) && is_array($conversations[$conversationId]) ? $conversations[$conversationId] : null;
    }

    /**
     * @param mixed $message
     * @return array<string,mixed>|null
     */
    private function normalizeConversationMessage($message): ?array {
        if (!is_array($message)) {
            return null;
        }

        $role = isset($message['role']) ? (string) $message['role'] : 'user';
        $rawContent = $message['content'] ?? $message['answer'] ?? $message['text'] ?? $message['message'] ?? '';
        $content = trim(mb_substr((string) $rawContent, 0, self::MAX_MESSAGE_CHARS));
        if ($content === '') {
            return null;
        }

        $sources = isset($message['sources']) && is_array($message['sources'])
            ? array_values(array_filter(self::sanitizeStoredStructure($message['sources']), 'is_array'))
            : [];
        $meta = isset($message['meta']) && is_array($message['meta'])
            ? self::sanitizeStoredStructure($message['meta'])
            : [];
        // Client-supplied extras never outweigh the message itself.
        if (strlen((string) wp_json_encode($meta)) > self::MAX_MESSAGE_EXTRA_BYTES) {
            $meta = [];
        }
        while ($sources !== [] && strlen((string) wp_json_encode($sources)) > self::MAX_MESSAGE_EXTRA_BYTES) {
            array_pop($sources);
        }
        $isModelMessage = in_array($role, ['model', 'assistant', 'ai'], true);

        return [
            'role' => $isModelMessage ? 'model' : 'user',
            'content' => $isModelMessage ? $this->sanitizeStoredModelContent($content) : sanitize_textarea_field($content),
            'sources' => $sources,
            'meta' => $isModelMessage ? $meta : [],
            'created_at' => $this->normalizeMessageCreatedAt($message),
        ];
    }

    /**
     * Sanitize a client-supplied array (sources, meta) for storage: bounded depth
     * and size, plain keys, scalar leaves with text sanitized.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function sanitizeStoredStructure(array $value, int $depth = 0): array {
        $clean = [];
        foreach (array_slice($value, 0, self::MAX_STRUCTURE_ITEMS, true) as $key => $item) {
            $key = is_int($key) ? $key : substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $key), 0, 64);
            if ($key === '') {
                continue;
            }
            if (is_array($item)) {
                if ($depth < self::MAX_STRUCTURE_DEPTH) {
                    $clean[$key] = self::sanitizeStoredStructure($item, $depth + 1);
                }
            } elseif (is_string($item)) {
                $clean[$key] = sanitize_textarea_field(mb_substr($item, 0, self::MAX_STRUCTURE_STRING_CHARS));
            } elseif (is_int($item) || is_float($item) || is_bool($item) || $item === null) {
                $clean[$key] = $item;
            }
        }
        return $clean;
    }

    private function sanitizeStoredModelContent(string $content): string {
        $allowedHtml = wp_kses_allowed_html('post');
        $allowedHtml['div'] = array_merge($allowedHtml['div'] ?? [], [
            'class' => true,
        ]);
        $allowedHtml['ul'] = array_merge($allowedHtml['ul'] ?? [], [
            'class' => true,
        ]);
        $allowedHtml['span'] = array_merge($allowedHtml['span'] ?? [], [
            'class' => true,
        ]);
        $allowedHtml['sup'] = array_merge($allowedHtml['sup'] ?? [], [
            'class' => true,
            'data-footnote' => true,
        ]);

        return wp_kses($content, $allowedHtml);
    }

    /**
     * @param array<string,mixed> $message
     * @return int|null
     */
    private function normalizeMessageCreatedAt(array $message): ?int {
        $raw = $message['created_at'] ?? $message['createdAt'] ?? null;
        if ($raw === null || !is_numeric($raw)) {
            return null;
        }

        $createdAt = (int) $raw;
        if ($createdAt > 1000000000000) {
            $createdAt = (int) floor($createdAt / 1000);
        }

        return $createdAt > 0 ? $createdAt : null;
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @return int
     */
    private function getConversationMessageLength(array $messages): int {
        $total = 0;
        foreach ($messages as $message) {
            $total += strlen(wp_strip_all_tags((string) ($message['content'] ?? '')));
        }

        return $total;
    }

    /**
     * Enforce a hard upper bound for stored conversation context.
     * Oldest messages are dropped first when limits are exceeded.
     *
     * @param array<int,array<string,mixed>> $messages
     * @return array<int,array<string,mixed>>
     */
    private function enforceStoredContextLimits(array $messages): array {
        if (empty($messages)) {
            return [];
        }

        $maxMessages = FrontendAiContext::getStoredContextMessageLimit();
        $maxChars = FrontendAiContext::getStoredContextCharLimit();

        $messages = array_values(array_slice($messages, -$maxMessages));

        while ($this->getConversationMessageLength($messages) > $maxChars && count($messages) > 2) {
            array_shift($messages);
        }
        // Hard cap on everything stored, sources and meta included.
        while (count($messages) > 1 && strlen((string) wp_json_encode($messages)) > self::MAX_CONVERSATION_BYTES) {
            array_shift($messages);
        }

        return array_values($messages);
    }

}
