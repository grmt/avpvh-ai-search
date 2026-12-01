<?php
namespace Geweb\AISearch;

// Exception messages here are plain text for logs and JSON responses; they are
// escaped where they are shown (esc_html in PHP, .text() in JS), not at the throw.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

final class ChatMeilisearchService {
    public const INDEX_NAME = 'rsp_chats';

    private ChatArchiveRepository $repository;
    private MeilisearchConnection $connection;

    public function __construct(ChatArchiveRepository $repository, ?MeilisearchConnection $connection = null) {
        $this->repository = $repository;
        $this->connection = $connection ?? new MeilisearchConnection();
    }

    /**
     * @return array<int,array<string,mixed>>|null
     */
    public function search(string $query, int $limit = 100): ?array {
        $response = $this->connection->request(
            'POST',
            '/indexes/' . self::INDEX_NAME . '/search',
            [
                'q' => $query,
                'limit' => $limit,
                'attributesToRetrieve' => ['id', 'path', 'title', 'participants', 'message_count', 'part', 'part_count', 'visibility'],
                'attributesToCrop' => ['content'],
                'cropLength' => 45,
            ],
            false
        );
        if (!is_array($response) || !is_array($response['hits'] ?? null)) {
            return null;
        }
        return array_values(array_map([$this, 'normalizeHit'], $response['hits']));
    }

    /**
     * @return array<string,mixed>
     */
    public function synchronize(): array {
        $documents = $this->repository->getMeilisearchDocuments();
        $this->deleteExistingIndex();
        $upload = $this->connection->request('POST', '/indexes/' . self::INDEX_NAME . '/documents?primaryKey=id', $documents, true);
        $this->connection->waitForTask((int) ($upload['taskUid'] ?? 0));
        $settings = $this->connection->request('PATCH', '/indexes/' . self::INDEX_NAME . '/settings', [
            'searchableAttributes' => ['title', 'participants', 'content', 'path'],
            'displayedAttributes' => ['id', 'path', 'title', 'participants', 'message_count', 'part', 'part_count', 'visibility', 'content'],
            'filterableAttributes' => ['visibility', 'participants'],
            'sortableAttributes' => ['message_count'],
        ], true);
        $this->connection->waitForTask((int) ($settings['taskUid'] ?? 0));
        return ['index' => self::INDEX_NAME, 'documents' => count($documents)];
    }

    private function deleteExistingIndex(): void {
        $response = $this->connection->request('DELETE', '/indexes/' . self::INDEX_NAME, null, true, true);
        $taskUid = is_array($response) ? (int) ($response['taskUid'] ?? 0) : 0;
        if ($taskUid > 0) {
            $this->connection->waitForTask($taskUid, true);
        }
    }

    /**
     * @param mixed $hit
     * @return array<string,mixed>
     */
    private function normalizeHit($hit): array {
        $item = is_array($hit) ? $hit : [];
        $formatted = is_array($item['_formatted'] ?? null) ? $item['_formatted'] : [];
        return [
            'id' => (string) ($item['id'] ?? ''),
            'path' => (string) ($item['path'] ?? ''),
            'display_title' => (string) ($item['title'] ?? 'Chat'),
            'participants' => array_values((array) ($item['participants'] ?? [])),
            'indexed_messages' => (int) ($item['message_count'] ?? 0),
            'part' => (int) ($item['part'] ?? 1),
            'part_count' => (int) ($item['part_count'] ?? 1),
            'visibility' => 'internal',
            'snippet' => wp_strip_all_tags((string) ($formatted['content'] ?? '')),
        ];
    }
}
