<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Optional generation-only transport; it never exposes an upstream API key. */
interface GeminiTransport {
    public function request(string $url, ?array $body, string $method, int $timeout): array;
}
