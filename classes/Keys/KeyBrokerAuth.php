<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Signs exact request bytes and authenticates a configured calling site. */
class KeyBrokerAuth {
    private $claim;
    public function __construct(private KeyTenantConfig $config, ?callable $claim = null) {
        $this->claim = $claim ?? [KeyBrokerReplayStore::class, 'claim'];
    }
    public static function signature(string $secret, string $site, string $time, string $nonce, string $method, string $route, string $body): string {
        return hash_hmac('sha256', implode("\n", [$site, $time, $nonce, $method, $route, hash('sha256', $body)]), $secret);
    }
    public function verify(array $headers, string $method, string $route, string $body, ?int $now = null): bool {
        $now = $now ?? time();
        if (!$this->validHeaders($headers, $method, $route, $now)) {
            return false;
        }
        try {
            $site = $headers['site'];
            $secret = KeyTenantConfig::readSecret($this->config->get('broker_sites', [])[$site]['secret_file']);
            $expected = self::signature($secret, $site, $headers['time'], $headers['nonce'], $method, $route, $body);
            return strlen($secret) >= 32 && hash_equals($expected, $headers['signature']) && ($this->claim)($site, $headers['nonce'], $now);
        } catch (\Throwable $error) {
            return false;
        }
    }
    private function validHeaders(array $headers, string $method, string $route, int $now): bool {
        foreach (['site', 'time', 'nonce', 'signature'] as $name) {
            if (!isset($headers[$name]) || !is_string($headers[$name])) {
                return false;
            }
        }
        $wellFormed = preg_match('/^[0-9]{1,12}$/D', $headers['time']) && preg_match('/^[a-f0-9]{32}$/D', $headers['nonce']) && preg_match('/^[a-f0-9]{64}$/D', $headers['signature']);
        $routeAllowed = in_array($route, ['/avpvh-ai/v1/broker/keys', '/avpvh-ai/v1/broker/generate', '/avpvh-ai/v1/broker/requests'], true);
        return $this->config->valid() && $wellFormed && $routeAllowed && $method === 'POST' && abs($now - (int) $headers['time']) <= 300 && isset($this->config->get('broker_sites', [])[$headers['site']]);
    }
}
