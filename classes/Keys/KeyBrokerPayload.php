<?php
namespace Geweb\AISearch;

// Exceptions are converted to generic JSON responses at the REST boundary.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/** Restricts the broker to text generation with caller-supplied local passages. */
class KeyBrokerPayload {
    public const MAX_BYTES = 1048576;
    public static function validate(array $data): void {
        self::assertString($data, 'key_id', 32);
        self::assertString($data, 'model', 100);
        try {
            GeminiModelRules::assertValidModelName($data['model']);
        } catch (\InvalidArgumentException $error) {
            throw new KeyBrokerException('Invalid generation model.', 400);
        }
        if (!in_array($data['kind'] ?? '', ['chat', 'letter'], true) || !is_array($data['body'] ?? null)) {
            throw new KeyBrokerException('Invalid generation request.', 400);
        }
        self::validateBody($data['body']);
    }
    private static function validateBody(array $body): void {
        if (array_diff(array_keys($body), ['contents', 'systemInstruction', 'system_instruction', 'generationConfig']) !== [] || empty($body['contents']) || !is_array($body['contents']) || !array_is_list($body['contents'])) {
            throw new KeyBrokerException('Unsupported generation request.', 400);
        }
        foreach ($body['contents'] as $content) {
            self::validateContent($content);
        }
        foreach (['systemInstruction', 'system_instruction'] as $instruction) {
            if (isset($body[$instruction])) {
                self::validateContent($body[$instruction]);
            }
        }
        if (isset($body['generationConfig'])) {
            self::validateGenerationConfig($body['generationConfig']);
        }
    }
    private static function validateGenerationConfig($config): void {
        $allowed = ['responseMimeType', 'responseJsonSchema'];
        if (!is_array($config) || array_diff(array_keys($config), $allowed) !== []) {
            throw new KeyBrokerException('Invalid generation configuration.', 400);
        }
        if (isset($config['responseMimeType']) && !in_array($config['responseMimeType'], ['application/json', 'text/plain'], true)) {
            throw new KeyBrokerException('Invalid response format.', 400);
        }
        if (isset($config['responseJsonSchema']) && !is_array($config['responseJsonSchema'])) {
            throw new KeyBrokerException('Invalid response schema.', 400);
        }
    }
    private static function validateContent($content): void {
        if (!is_array($content) || array_diff(array_keys($content), ['role', 'parts']) !== [] || empty($content['parts']) || !is_array($content['parts'])) {
            throw new KeyBrokerException('Invalid generation content.', 400);
        }
        if (isset($content['role']) && !in_array($content['role'], ['user', 'model', 'system'], true)) {
            throw new KeyBrokerException('Invalid generation role.', 400);
        }
        foreach ($content['parts'] as $part) {
            if (!is_array($part) || array_keys($part) !== ['text'] || !is_string($part['text'])) {
                throw new KeyBrokerException('Only text generation is supported.', 400);
            }
        }
    }
    public static function assertString(array $data, string $field, int $max): void {
        if (!is_string($data[$field] ?? null) || $data[$field] === '' || strlen($data[$field]) > $max) {
            throw new KeyBrokerException('Invalid request.', 400);
        }
    }
}
