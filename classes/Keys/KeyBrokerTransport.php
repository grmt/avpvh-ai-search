<?php
namespace Geweb\AISearch;

// Exceptions are public messages, escaped when presented.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/** Routes generation through the root; all other Gemini operations are denied. */
class KeyBrokerTransport implements GeminiTransport {
    public function __construct(private KeyBrokerClient $client, private string $subject, private string $keyId, private string $kind = 'chat') {}
    public function request(string $url, ?array $body, string $method, int $timeout): array {
        if ($method !== 'POST' || $body === null || !preg_match('~^https://generativelanguage\.googleapis\.com/v1beta/models/([A-Za-z0-9._-]+):generateContent$~D', $url, $matches)) {
            throw new KeyBrokerException('This operation is unavailable with a shared broker key.', 403);
        }
        $data = ['subject' => $this->subject, 'key_id' => $this->keyId, 'kind' => $this->kind, 'model' => $matches[1], 'body' => $body];
        KeyBrokerPayload::validate($data);
        return $this->client->call('generate', $data, $timeout);
    }
}
