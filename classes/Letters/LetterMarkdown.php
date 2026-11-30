<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The small Markdown subset a generated letter uses: headings, paragraphs,
 * bullet and numbered lists, **bold**, *italic* and citations [n]. Parsed
 * once into blocks, so the web page and the Word document show the same text.
 */
class LetterMarkdown {
    /**
     * @return array<int,array{type:string,level?:int,ordered?:bool,text?:string,items?:array<int,string>}>
     */
    public static function parse(string $markdown): array {
        $state = ['blocks' => [], 'paragraph' => [], 'list' => null];
        foreach (preg_split('/\R/', str_replace("\r", '', $markdown)) ?: [] as $rawLine) {
            self::parseLine(trim($rawLine), $state);
        }
        self::flush($state);
        return $state['blocks'];
    }

    /** @param array{blocks:array,paragraph:array,list:?array} $state */
    private static function parseLine(string $line, array &$state): void {
        if ($line === '' || str_starts_with($line, '```')) {
            self::flush($state);
        } elseif (preg_match('/^(#{1,3})\s+(.+)$/', $line, $match)) {
            self::flush($state);
            $state['blocks'][] = ['type' => 'heading', 'level' => strlen($match[1]), 'text' => $match[2]];
        } elseif (preg_match('/^(?:([-*•])|(\d+)[.)])\s+(.+)$/u', $line, $match)) {
            self::addListItem($state, $match[1] === '', $match[3]);
        } else {
            self::flushList($state);
            $state['paragraph'][] = $line;
        }
    }

    /** @param array{blocks:array,paragraph:array,list:?array} $state */
    private static function addListItem(array &$state, bool $ordered, string $text): void {
        self::flushParagraph($state);
        if ($state['list'] !== null && $state['list']['ordered'] !== $ordered) {
            self::flushList($state);
        }
        $state['list'] ??= ['type' => 'list', 'ordered' => $ordered, 'items' => []];
        $state['list']['items'][] = $text;
    }

    /** @param array{blocks:array,paragraph:array,list:?array} $state */
    private static function flush(array &$state): void {
        self::flushParagraph($state);
        self::flushList($state);
    }

    /** @param array{blocks:array,paragraph:array,list:?array} $state */
    private static function flushParagraph(array &$state): void {
        if ($state['paragraph'] !== []) {
            $state['blocks'][] = ['type' => 'paragraph', 'text' => implode(' ', $state['paragraph'])];
            $state['paragraph'] = [];
        }
    }

    /** @param array{blocks:array,paragraph:array,list:?array} $state */
    private static function flushList(array &$state): void {
        if ($state['list'] !== null) {
            $state['blocks'][] = $state['list'];
            $state['list'] = null;
        }
    }

    /**
     * Inline runs of one line: plain text, bold, italic and citations.
     *
     * @return array<int,array{text:string,bold?:bool,italic?:bool,citation?:int}>
     */
    public static function inlineRuns(string $text): array {
        $runs = [];
        $parts = preg_split('/(\*\*[^*]+\*\*|\*[^*\s][^*]*\*|\[\d{1,3}\])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            if (preg_match('/^\[(\d{1,3})\]$/', $part, $match)) {
                $runs[] = ['text' => '[' . $match[1] . ']', 'citation' => (int) $match[1]];
            } elseif (preg_match('/^\*\*(.+)\*\*$/u', $part, $match)) {
                $runs[] = ['text' => $match[1], 'bold' => true];
            } elseif (preg_match('/^\*(.+)\*$/u', $part, $match)) {
                $runs[] = ['text' => $match[1], 'italic' => true];
            } else {
                $runs[] = ['text' => $part];
            }
        }
        return $runs;
    }

    /**
     * The letter as safe HTML; citations link to the reference list (#ref-n).
     *
     * @param array<int,array<string,mixed>> $blocks
     */
    public static function toHtml(array $blocks, int $referenceCount): string {
        $html = '';
        foreach ($blocks as $block) {
            if ($block['type'] === 'heading') {
                $tag = 'h' . min(4, 1 + (int) $block['level']);
                $html .= '<' . $tag . '>' . self::inlineHtml((string) $block['text'], $referenceCount) . '</' . $tag . '>';
            } elseif ($block['type'] === 'list') {
                $tag = !empty($block['ordered']) ? 'ol' : 'ul';
                $items = array_map(static fn(string $item): string => '<li>' . self::inlineHtml($item, $referenceCount) . '</li>', $block['items']);
                $html .= '<' . $tag . '>' . implode('', $items) . '</' . $tag . '>';
            } else {
                $html .= '<p>' . self::inlineHtml((string) $block['text'], $referenceCount) . '</p>';
            }
        }
        return $html;
    }

    /** Plain text for the e-mail body. */
    public static function toPlainText(array $blocks): string {
        $lines = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'list') {
                foreach ($block['items'] as $index => $item) {
                    $lines[] = (!empty($block['ordered']) ? ($index + 1) . '. ' : '- ') . self::stripInline($item);
                }
            } else {
                $lines[] = self::stripInline((string) $block['text']);
            }
            $lines[] = '';
        }
        return trim(implode("\n", $lines));
    }

    private static function inlineHtml(string $text, int $referenceCount): string {
        $html = '';
        foreach (self::inlineRuns($text) as $run) {
            $escaped = esc_html($run['text']);
            if (isset($run['citation']) && $run['citation'] >= 1 && $run['citation'] <= $referenceCount) {
                $html .= '<a class="geweb-letter-cite" href="#ref-' . $run['citation'] . '">' . $escaped . '</a>';
            } elseif (!empty($run['bold'])) {
                $html .= '<strong>' . $escaped . '</strong>';
            } elseif (!empty($run['italic'])) {
                $html .= '<em>' . $escaped . '</em>';
            } else {
                $html .= $escaped;
            }
        }
        return $html;
    }

    private static function stripInline(string $text): string {
        return implode('', array_map(static fn(array $run): string => $run['text'], self::inlineRuns($text)));
    }
}
