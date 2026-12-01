<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * How a search is sent to the passage index, and how one of its hits is
 * shown: the link to the page or document, and the section and text with the
 * matching words marked.
 */
final class PassageResult {
    public const MODE_SIMILAR = '';
    public const MODE_WORDS = 'word';
    public const MODE_PHRASE = 'phrase';
    /** Private-use characters around matches, so the text can be escaped before <mark> is added. */
    public const MARK_START = "\u{E000}";
    public const MARK_END = "\u{E001}";

    /**
     * Whole words and phrases are quoted: Meilisearch then matches those words
     * exactly, without typos or longer words that start with them.
     */
    public static function meilisearchQuery(string $query, string $mode): string {
        if ($mode === self::MODE_PHRASE) {
            return '"' . $query . '"';
        }
        if ($mode === self::MODE_WORDS) {
            $words = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return implode(' ', array_map(static fn(string $word): string => '"' . $word . '"', $words));
        }
        return $query;
    }

    /**
     * @param array<string,mixed> $hit
     * @return array{title:string,url:string,heading_path:string,heading_html:string,snippet_html:string,source_type:string}
     */
    public static function fromHit(array $hit, string $query, string $mode): array {
        $sourceType = (string) ($hit['source_type'] ?? '');
        $url = (string) ($hit['url'] ?? '');
        $headingPath = (string) ($hit['heading_path'] ?? '');
        return [
            'title' => (string) ($hit['title'] ?? ''),
            'url' => $sourceType === 'post'
                ? add_query_arg(array_filter(['geweb_ai_find' => rawurlencode($query), 'geweb_ai_find_mode' => $mode]), $url)
                : ChatLetterComposer::passageUrl(['title' => '', 'url' => $url, 'text' => $query]),
            'heading_path' => $headingPath,
            'heading_html' => self::markedHtml((string) ($hit['_formatted']['heading_path'] ?? $headingPath)),
            'snippet_html' => self::markedHtml((string) ($hit['_formatted']['content'] ?? '')),
            'source_type' => $sourceType,
        ];
    }

    /** Escaped text with the matched words in <mark>. */
    private static function markedHtml(string $text): string {
        return str_replace([self::MARK_START, self::MARK_END], ['<mark>', '</mark>'], esc_html(wp_strip_all_tags($text)));
    }
}
