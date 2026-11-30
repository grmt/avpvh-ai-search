<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Gemini resource names are placed in request URLs: only the exact shapes the
 * API uses may get there, never a path, query or another resource type.
 */
class GeminiResourceName {
    private const STORE_PATTERN = '#^fileSearchStores/[A-Za-z0-9_-]+$#D';
    private const DOCUMENT_PATTERN = '#^(fileSearchStores/[A-Za-z0-9_-]+)/documents/[A-Za-z0-9_-]+$#D';

    public static function isStoreName(string $storeName): bool {
        return preg_match(self::STORE_PATTERN, $storeName) === 1;
    }

    public static function assertStoreName(string $storeName): void {
        if (!self::isStoreName($storeName)) {
            throw new GeminiStoreClientException('Invalid Gemini store resource name.');
        }
    }

    /** @return string The store the document belongs to. */
    public static function assertDocumentName(string $documentName): string {
        if (preg_match(self::DOCUMENT_PATTERN, $documentName, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid Gemini document name.');
        }
        return $matches[1];
    }
}
