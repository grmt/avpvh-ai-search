<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Client-supplied arrays (chat sources, meta) before they are stored. */
class StoredStructureSanitizer {
    private const MAX_DEPTH = 6;
    private const MAX_ITEMS = 100;
    private const MAX_STRING_CHARS = 20000;

    /**
     * Sanitize a client-supplied array (sources, meta) for storage: bounded depth
     * and size, plain keys, scalar leaves with text sanitized.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function sanitize(array $value, int $depth = 0): array {
        $clean = [];
        foreach (array_slice($value, 0, self::MAX_ITEMS, true) as $key => $item) {
            $key = is_int($key) ? $key : substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $key), 0, 64);
            if ($key === '') {
                continue;
            }
            if (is_array($item)) {
                if ($depth < self::MAX_DEPTH) {
                    $clean[$key] = self::sanitize($item, $depth + 1);
                }
            } elseif (is_string($item)) {
                $clean[$key] = sanitize_textarea_field(mb_substr($item, 0, self::MAX_STRING_CHARS));
            } elseif (is_int($item) || is_float($item) || is_bool($item) || $item === null) {
                $clean[$key] = $item;
            }
        }
        return $clean;
    }
}
