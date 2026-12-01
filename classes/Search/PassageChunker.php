<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Splits a page's or document's Markdown into passages for search: at
 * headings first, then between paragraphs, so a passage stays within one
 * section and holds roughly 150 to 600 words. Each passage keeps the path of
 * headings above it ("Chapter › Section").
 */
class PassageChunker {
    private const TARGET_WORDS = 400;
    private const MAX_WORDS = 600;

    /**
     * @return array<int,array{heading_path:string,content:string}>
     */
    public static function split(string $markdown): array {
        $state = ['headings' => [], 'blocks' => [], 'words' => 0, 'passages' => []];
        foreach (self::blocks(self::stripFrontMatter($markdown)) as $block) {
            self::addBlock($state, $block);
        }
        self::flush($state);
        return $state['passages'];
    }

    /** @return array<int,string> Paragraph-level blocks, headings on their own. */
    private static function blocks(string $markdown): array {
        $blocks = [];
        foreach (preg_split('/\n\s*\n/', str_replace("\r", '', $markdown)) ?: [] as $chunk) {
            $lines = [];
            foreach (explode("\n", trim($chunk)) as $line) {
                if (preg_match('/^#{1,6}\s+\S/', $line) === 1) {
                    if ($lines !== []) {
                        $blocks[] = implode("\n", $lines);
                        $lines = [];
                    }
                    $blocks[] = $line;
                } elseif (trim($line) !== '') {
                    $lines[] = $line;
                }
            }
            if ($lines !== []) {
                $blocks[] = implode("\n", $lines);
            }
        }
        return $blocks;
    }

    /** @param array{headings:array<int,string>,blocks:array<int,string>,words:int,passages:array} $state */
    private static function addBlock(array &$state, string $block): void {
        if (preg_match('/^(#{1,6})\s+(.+)$/', $block, $match) === 1) {
            self::flush($state);
            $level = strlen($match[1]);
            $state['headings'] = array_slice($state['headings'], 0, $level - 1);
            $state['headings'][$level - 1] = trim(str_replace(['*', '_', '`'], '', $match[2]));
            return;
        }

        $words = self::countWords($block);
        if ($state['words'] > 0 && $state['words'] + $words > self::MAX_WORDS) {
            self::flush($state);
        }
        if ($words > self::MAX_WORDS) {
            foreach (self::splitLongBlock($block) as $piece) {
                $state['blocks'] = [$piece];
                $state['words'] = self::countWords($piece);
                self::flush($state);
            }
            return;
        }
        $state['blocks'][] = $block;
        $state['words'] += $words;
        if ($state['words'] >= self::TARGET_WORDS) {
            self::flush($state);
        }
    }

    /** @param array{headings:array<int,string>,blocks:array<int,string>,words:int,passages:array} $state */
    private static function flush(array &$state): void {
        $content = trim(implode("\n\n", $state['blocks']));
        if ($content !== '') {
            $state['passages'][] = [
                'heading_path' => implode(' › ', array_filter($state['headings'], static fn($heading): bool => $heading !== '')),
                'content' => $content,
            ];
        }
        $state['blocks'] = [];
        $state['words'] = 0;
    }

    /** @return array<int,string> A long paragraph or table cut at word boundaries. */
    private static function splitLongBlock(string $block): array {
        $words = preg_split('/\s+/u', trim($block)) ?: [];
        return array_map(static fn(array $part): string => implode(' ', $part), array_chunk($words, self::TARGET_WORDS));
    }

    private static function countWords(string $text): int {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private static function stripFrontMatter(string $markdown): string {
        return (string) preg_replace('/\A---\n.*?\n---\n/s', '', ltrim(str_replace("\r", '', $markdown)));
    }
}
