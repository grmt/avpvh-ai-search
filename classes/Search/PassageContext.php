<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Sources for an AI answer from the shared passage index: the passages that
 * match a question, as text for the model, and the check that the answer
 * only cites them. Used when a user asks with their own Gemini key, which
 * cannot reach the site's Gemini File Search store.
 */
class PassageContext {
    private const MAX_PASSAGES = 10;
    private const MAX_WORDS = 6000;
    private const MAX_QUERY_WORDS = 10;
    /** Words too common to help find passages (Meilisearch uses only the first ten words). */
    private const STOP_WORDS = [
        'aan', 'als', 'bij', 'dan', 'dat', 'de', 'den', 'der', 'des', 'die', 'dit', 'een', 'en', 'er', 'had', 'heb', 'hebben', 'heeft', 'het', 'hij', 'hoe', 'hun',
        'ik', 'in', 'is', 'je', 'kan', 'kun', 'kunnen', 'maar', 'me', 'met', 'mij', 'mijn', 'moet', 'na', 'naar', 'niet', 'nog', 'nu', 'of', 'om', 'onder', 'ons',
        'ook', 'op', 'over', 'te', 'tot', 'uit', 'van', 'veel', 'voor', 'waar', 'wanneer', 'was', 'wat', 'we', 'welk', 'welke', 'wie', 'wij', 'wil', 'worden', 'wordt',
        'zal', 'ze', 'zich', 'zij', 'zijn', 'zo', 'zou', 'graag', 'even', 'svp',
        'a', 'an', 'and', 'are', 'can', 'do', 'does', 'for', 'how', 'i', 'is', 'it', 'of', 'on', 'or', 'the', 'to', 'was', 'what', 'when', 'where', 'which', 'who', 'why', 'with',
    ];

    private PassageIndex $index;
    /** @var array<int,array{title:string,url:string,heading_path:string,content:string}> */
    private array $passages = [];

    public function __construct(?PassageIndex $index = null) {
        $this->index = $index ?? new PassageIndex();
    }

    /** The search words of a question: no punctuation, no common words, at most ten. */
    public static function searchWords(string $question): string {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn(string $word): bool => mb_strlen($word) > 1 && !in_array($word, self::STOP_WORDS, true));
        return implode(' ', array_slice(array_values(array_unique($words)), 0, self::MAX_QUERY_WORDS));
    }

    /**
     * Find the passages for the question and remember them for checking the answer.
     *
     * @return array<int,array{title:string,url:string,heading_path:string,content:string}>
     */
    public function retrieve(string $question): array {
        $hits = $this->index->readableHits(self::MAX_PASSAGES, [
            'q' => self::searchWords($question),
            'attributesToRetrieve' => ['title', 'url', 'heading_path', 'content', 'post_ids'],
            // Leave out the most common words first when not all of them match.
            'matchingStrategy' => 'frequency',
        ]) ?? [];

        $this->passages = [];
        $words = 0;
        foreach ($hits as $hit) {
            $content = trim((string) ($hit['content'] ?? ''));
            $words += str_word_count($content, 0, '0123456789');
            if ($this->passages !== [] && $words > self::MAX_WORDS) {
                break;
            }
            $this->passages[] = [
                'title' => trim((string) ($hit['title'] ?? '')),
                'url' => trim((string) ($hit['url'] ?? '')),
                'heading_path' => trim((string) ($hit['heading_path'] ?? '')),
                'content' => $content,
            ];
        }
        return $this->passages;
    }

    /** The system instruction with the passages as the only sources to answer from. */
    public function instruction(string $systemInstruction): string {
        if ($this->passages === []) {
            return rtrim($systemInstruction) . "\n\nNo documents of this site matched the question. Say that the site's documents do not answer it, and do not answer from general knowledge.\n";
        }
        $blocks = [];
        foreach ($this->passages as $number => $passage) {
            $heading = $passage['heading_path'] !== '' ? "\nSection: " . $passage['heading_path'] : '';
            $blocks[] = sprintf("[%d] %s\nURL: %s%s\n\n%s", $number + 1, $passage['title'], $passage['url'], $heading, $passage['content']);
        }
        return rtrim($systemInstruction)
            . "\n\nAnswer only from the numbered sources below, taken from this site's documents. If they do not answer the question, say so."
            . " List as sources only the ones you used, with their exact URL and title.\n\n"
            . implode("\n\n---\n\n", $blocks) . "\n";
    }

    /**
     * Keep only the cited sources that are among the passages, so an answer
     * never links to a page the user was not given.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public function restrictSources(array $result): array {
        if (!isset($result['sources']) || !is_array($result['sources'])) {
            return $result;
        }
        $titles = [];
        foreach ($this->passages as $passage) {
            $titles[$passage['url']] = $passage['title'];
        }
        $sources = [];
        foreach ($result['sources'] as $source) {
            $url = is_array($source) ? trim((string) ($source['url'] ?? '')) : '';
            if (isset($titles[$url]) && !isset($sources[$url])) {
                $sources[$url] = ['url' => $url, 'title' => $titles[$url]];
            }
        }
        $result['sources'] = array_values($sources);
        return $result;
    }
}
