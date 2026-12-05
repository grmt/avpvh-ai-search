<?php
namespace Geweb\AISearch;

// Exceptions contain fixed, public messages, escaped when presented.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/** Child-site client. Only metadata and generated answers cross the boundary. */
class KeyBrokerClient {
    private const INVALID_RESPONSE = 'Invalid broker response.';
    private $http;
    public function __construct(private KeyTenantConfig $config, ?callable $http = null) {
        $this->http = $http ?? 'wp_remote_request';
    }
    public static function current(): ?self {
        $config = KeyTenantConfig::current();
        return $config->valid() && $config->get('broker') !== null ? new self($config) : null;
    }
    public static function subject(int $userId): string {
        $meta = get_user_meta($userId, 'avpvh_directory_subject', true);
        if (!is_string($meta) || !preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*\/([A-Za-z0-9][A-Za-z0-9._-]{0,190})$/D', $meta, $matches)) {
            return '';
        }
        return $matches[1];
    }
    public function listing(string $subject): array {
        if ($subject === '') {
            return ['keys' => [], 'request_nodes' => []];
        }
        $cache = 'geweb_aisearch_broker_' . hash('sha256', $this->config->fingerprint() . ':' . $subject);
        $listing = get_transient($cache);
        if (is_array($listing)) {
            return $listing;
        }
        try {
            $listing = $this->validateListing($this->call('keys', ['subject' => $subject]));
            set_transient($cache, $listing, 300);
        } catch (KeyBrokerException $error) {
            $listing = ['keys' => [], 'request_nodes' => []];
        }
        return $listing;
    }
    private function validateListing(array $data): array {
        if (!is_array($data['keys'] ?? null) || !is_array($data['request_nodes'] ?? null)) {
            throw new KeyBrokerException(self::INVALID_RESPONSE, 502);
        }
        $clean = ['keys' => [], 'request_nodes' => []];
        foreach ($data['keys'] as $key) {
            KeyBrokerPayload::assertString($key, 'id', 32);
            KeyBrokerPayload::assertString($key, 'label', 200);
            KeyBrokerPayload::assertString($key, 'group_label', 200);
            if (!preg_match('/^k[a-z0-9]+$/D', $key['id'])) {
                throw new KeyBrokerException(self::INVALID_RESPONSE, 502);
            }
            $clean['keys'][] = array_intersect_key($key, array_flip(['id', 'label', 'group_label']));
        }
        foreach ($data['request_nodes'] as $node) {
            KeyBrokerPayload::assertString($node, 'id', 80);
            KeyBrokerPayload::assertString($node, 'label', 200);
            if (!str_starts_with($node['id'], 'tenant:')) {
                throw new KeyBrokerException(self::INVALID_RESPONSE, 502);
            }
            $clean['request_nodes'][] = ['id' => $node['id'], 'label' => $node['label']];
        }
        return $clean;
    }
    public function call(string $action, array $data, int $timeout = 20): array {
        $broker = $this->config->get('broker');
        if (!$this->config->valid() || !is_array($broker) || !in_array($action, ['keys', 'requests', 'generate'], true)) {
            throw new KeyBrokerException('AI broker is unavailable.', 503);
        }
        $body = wp_json_encode($data);
        if (!is_string($body) || strlen($body) > KeyBrokerPayload::MAX_BYTES) {
            throw new KeyBrokerException('AI request is too large.', 400);
        }
        try {
            $headers = $this->headers($broker, $action, $body);
            $response = ($this->http)($broker['url'] . '/' . $action, ['method' => 'POST', 'headers' => $headers, 'body' => $body, 'timeout' => max(5, min(240, $timeout)), 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 4194304]);
        } catch (\Throwable $error) {
            throw new KeyBrokerException('AI broker connection failed.', 502);
        }
        return $this->decode($response);
    }
    private function headers(array $broker, string $action, string $body): array {
        $secret = KeyTenantConfig::readSecret($broker['secret_file']);
        if (strlen($secret) < 32) {
            throw new KeyBrokerException('AI broker is unavailable.', 503);
        }
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        return [
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
            'X-Avpvh-Broker-Site' => $broker['site'], 'X-Avpvh-Broker-Time' => $time,
            'X-Avpvh-Broker-Nonce' => $nonce,
            'X-Avpvh-Broker-Signature' => KeyBrokerAuth::signature($secret, $broker['site'], $time, $nonce, 'POST', '/avpvh-ai/v1/broker/' . $action, $body),
        ];
    }
    private function decode($response): array {
        if (is_wp_error($response)) {
            throw new KeyBrokerException('AI broker connection failed.', 502);
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            throw new KeyBrokerException('AI broker request failed (HTTP ' . $code . ').', $code);
        }
        $body = wp_remote_retrieve_body($response);
        $data = strlen($body) <= 4194304 ? json_decode($body, true, 32) : null;
        if (!is_array($data)) {
            throw new KeyBrokerException(self::INVALID_RESPONSE, 502);
        }
        return $data;
    }
}
