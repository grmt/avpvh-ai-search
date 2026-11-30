<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The document passages behind the answers in a set of chats, numbered for
 * citation. Each AI answer keeps its sources (title + link) and the passages
 * Gemini retrieved (grounding chunks: document title + text).
 */
class LetterReferenceCollector {
    private const MAX_REFERENCES = 40;
    private const MAX_PASSAGE_CHARS = 1500;

    /** @var array<string,string> lower-case document name => URL */
    private array $documentUrls;

    /** @param array<string,string> $documentUrls */
    public function __construct(array $documentUrls = []) {
        $this->documentUrls = $documentUrls;
    }

    /**
     * @param array<int,array<string,mixed>> $conversations
     * @return array<int,array{title:string,url:string,text:string}>
     */
    public function collect(array $conversations): array {
        $references = [];
        foreach ($conversations as $conversation) {
            foreach ((array) ($conversation['messages'] ?? []) as $message) {
                if (is_array($message) && ($message['role'] ?? '') === 'model') {
                    $this->collectFromMessage($message, $references);
                }
            }
        }
        return array_slice(array_values($references), 0, self::MAX_REFERENCES);
    }

    /**
     * @param array<string,mixed> $message
     * @param array<string,array{title:string,url:string,text:string}> $references
     */
    private function collectFromMessage(array $message, array &$references): void {
        $sources = array_values(array_filter((array) ($message['sources'] ?? []), 'is_array'));
        $chunks = (array) ($message['meta']['candidate']['grounding_metadata']['groundingChunks'] ?? []);
        $hasPassages = false;
        foreach ($chunks as $chunk) {
            $context = is_array($chunk) ? (array) ($chunk['retrievedContext'] ?? []) : [];
            $text = trim((string) ($context['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $title = trim((string) ($context['title'] ?? ''));
            $url = $this->resolveUrl($title, (string) ($context['uri'] ?? ''), $sources);
            $this->add($references, $title, $url, mb_substr($text, 0, self::MAX_PASSAGE_CHARS));
            $hasPassages = true;
        }
        if (!$hasPassages) {
            // Without passages, a source is only worth citing with a usable link.
            foreach ($sources as $source) {
                $url = self::safeUrl((string) ($source['url'] ?? ''));
                if ($url !== '') {
                    $this->add($references, trim((string) ($source['title'] ?? '')), $url, '');
                }
            }
        }
    }

    /** @param array<string,array{title:string,url:string,text:string}> $references */
    private function add(array &$references, string $title, string $url, string $text): void {
        if ($title === '' && $url === '') {
            return;
        }
        $key = hash('sha256', strtolower($url !== '' ? $url : $title) . "\n" . $text);
        $references[$key] ??= ['title' => $title !== '' ? $title : basename((string) wp_parse_url($url, PHP_URL_PATH)), 'url' => $url, 'text' => $text];
    }

    /**
     * The link for a passage: its own URI, the answer's source with the same
     * title or file name, or the site's document list.
     *
     * @param array<int,array<string,mixed>> $sources
     */
    private function resolveUrl(string $title, string $uri, array $sources): string {
        $candidates = [$uri];
        $needle = strtolower($title);
        foreach ($sources as $source) {
            $sourceUrl = (string) ($source['url'] ?? '');
            $sourceTitle = strtolower(trim((string) ($source['title'] ?? '')));
            $fileName = strtolower(rawurldecode(basename((string) wp_parse_url($sourceUrl, PHP_URL_PATH))));
            if ($needle !== '' && ($sourceTitle === $needle || $fileName === $needle)) {
                $candidates[] = $sourceUrl;
            }
        }
        $candidates[] = $this->documentUrls[$needle] ?? '';
        foreach ($candidates as $candidate) {
            $url = self::safeUrl($candidate);
            if ($url !== '') {
                return $url;
            }
        }
        return '';
    }

    private static function safeUrl(string $url): string {
        $scheme = strtolower((string) wp_parse_url(trim($url), PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? trim($url) : '';
    }
}
