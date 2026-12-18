<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Extracts local Markdown snapshots for text-based referenced documents (PDF,
 * XLSX/XLSM, DOCX, TXT/MD/CSV) so Meilisearch passage search covers uploaded
 * files without relying on Gemini File Search or OCR for text-native files.
 */
class LocalDocumentMarkdownExtractor {
    private const MAX_PDF_BYTES = 50 * 1024 * 1024;
    private const MAX_TEXT_BYTES = 10 * 1024 * 1024;
    private const MAX_DOCX_XML_BYTES = 10 * 1024 * 1024;
    private const MIN_PDF_TEXT_CHARS = 20;
    private const MAX_UNCACHED_PER_REBUILD_STEP = 5;
    private const SUPPORTED_EXTENSIONS = ['pdf', 'xlsx', 'xlsm', 'docx', 'txt', 'md', 'csv'];

    public static function supportsExtension(string $filePath): bool {
        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        return in_array($extension, self::SUPPORTED_EXTENSIONS, true);
    }

    /**
     * Extract local Markdown from a supported file, or null when unsupported,
     * unreadable, oversized, or containing no extractable text (e.g. image-only PDFs).
     */
    public function extract(string $filePath, string $displayName = '', string $fileUrl = ''): ?string {
        if (!is_file($filePath) || !is_readable($filePath) || !self::supportsExtension($filePath)) {
            return null;
        }

        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        $title = trim($displayName) !== '' ? trim($displayName) : basename($filePath);

        if (in_array($extension, ['xlsx', 'xlsm'], true)) {
            return (new XlsxMarkdownExtractor())->extract($filePath, $title);
        }

        $markdown = null;
        if ($extension === 'pdf') {
            $markdown = $this->extractPdfMarkdown($filePath, $title, $fileUrl);
        } elseif ($extension === 'docx') {
            $markdown = $this->extractDocxMarkdown($filePath, $title, $fileUrl);
        } else {
            $markdown = $this->extractPlainTextMarkdown($filePath, $title, $fileUrl, $extension);
        }

        return $markdown;
    }

    /**
     * Populate ReferencedDocumentMarkdownCacheStore for a file when no cached
     * Markdown (such as OCR or Document AI output) exists yet.
     */
    public static function cacheIfMissing(
        string $filePath,
        string $displayName,
        string $fileHash,
        string $fileUrl = '',
        bool $notify = true
    ): ?string {
        $fileHash = trim($fileHash);
        $existing = $fileHash !== '' ? ReferencedDocumentMarkdownCacheStore::findLatest($fileHash) : null;
        if ($existing !== null) {
            return $existing['markdown'];
        }
        if ($fileHash === '' || !self::supportsExtension($filePath)) {
            return null;
        }

        $markdown = null;
        try {
            $extracted = (new self())->extract($filePath, $displayName, $fileUrl);
            if (is_string($extracted) && trim($extracted) !== '') {
                $label = trim($displayName) !== '' ? trim($displayName) : basename($filePath);
                (new ReferencedDocumentMarkdownCacheStore())->saveMarkdown($fileHash, $label, $extracted, $notify);
                $markdown = $extracted;
            }
        } catch (\Throwable $error) {
            error_log('geweb-ai-search: local markdown extraction failed for ' . basename($filePath) . ': ' . $error->getMessage());
        }

        return $markdown;
    }

    /**
     * Return cached Markdown for a referenced-document overview item, extracting
     * and caching it locally (without recursive hook firing) when missing.
     *
     * @param array<string,mixed> $item
     * @return array{display_name:string,markdown:string}|null
     */
    public static function ensureCachedForItem(array $item): ?array {
        $fileHash = trim((string) ($item['file_hash'] ?? ''));
        $cached = $fileHash !== '' ? ReferencedDocumentMarkdownCacheStore::findLatest($fileHash) : null;
        if ($cached !== null) {
            return $cached;
        }

        $safePath = self::resolveIndexableItemPath($item, $fileHash);
        if ($safePath === null) {
            return null;
        }

        $displayName = trim((string) ($item['display_name'] ?? '')) ?: basename($safePath);
        $markdown = self::cacheIfMissing($safePath, $displayName, $fileHash, (string) ($item['file_url'] ?? ''), false);
        return $markdown !== null ? ['display_name' => $displayName, 'markdown' => $markdown] : null;
    }

    /**
     * List file hashes to index in one rebuild step: already-cached documents
     * merged with uncached extractable documents from the overview cache.
     * Batches containing uncached files are capped to avoid PHP timeouts.
     *
     * @return array<int,string>
     */
    public static function listIndexableFileHashes(string $afterHash, int $limit): array {
        $cachedHashes = ReferencedDocumentMarkdownCacheStore::listFileHashes($afterHash, $limit);
        $store = new DocumentStore();
        if (!$store->hasReferencedDocumentOverviewCache()) {
            return $cachedHashes;
        }

        $cachedLookup = array_fill_keys($cachedHashes, true);
        $merged = $cachedLookup;
        $targets = (new ReferencedDocumentManager($store))->getReferencedDocumentSelectionTargets();
        foreach ($store->getReferencedDocumentOverview(false) as $item) {
            if (is_array($item)) {
                $hash = self::extractOverviewCandidateHash($item, $afterHash, $targets);
                if ($hash !== '') {
                    $merged[$hash] = true;
                }
            }
        }

        $allHashes = array_keys($merged);
        sort($allHashes, SORT_STRING);
        return self::sliceRebuildBatch($allHashes, $cachedLookup, $limit);
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,bool> $selectionTargets
     */
    private static function extractOverviewCandidateHash(array $item, string $afterHash, array $selectionTargets): string {
        $hash = trim((string) ($item['file_hash'] ?? ''));
        $excluded = isset($selectionTargets[$hash]) && $selectionTargets[$hash] === false;
        $filePath = (string) ($item['file_path'] ?? '');
        $eligible = $hash !== ''
            && strcmp($hash, $afterHash) > 0
            && empty($item['managed_by_chat_library'])
            && !$excluded
            && (string) ($item['file_url'] ?? '') !== ''
            && self::supportsExtension($filePath);

        return $eligible ? $hash : '';
    }

    /**
     * @param array<int,string> $sortedHashes
     * @param array<string,bool> $cachedLookup
     * @return array<int,string>
     */
    private static function sliceRebuildBatch(array $sortedHashes, array $cachedLookup, int $limit): array {
        $batch = [];
        $uncachedCount = 0;
        foreach ($sortedHashes as $hash) {
            $isUncached = !isset($cachedLookup[$hash]);
            if ($isUncached && $uncachedCount >= self::MAX_UNCACHED_PER_REBUILD_STEP) {
                break;
            }
            $batch[] = $hash;
            $uncachedCount += $isUncached ? 1 : 0;
            if (count($batch) >= $limit) {
                break;
            }
        }

        return $batch;
    }

    /**
     * @param array<string,mixed> $item
     */
    private static function resolveIndexableItemPath(array $item, string $fileHash): ?string {
        if ($fileHash === '' || !empty($item['managed_by_chat_library']) || (string) ($item['file_url'] ?? '') === '') {
            return null;
        }

        $targets = (new ReferencedDocumentManager())->getReferencedDocumentSelectionTargets();
        if (isset($targets[$fileHash]) && $targets[$fileHash] === false) {
            return null;
        }

        return ReferencedAttachmentResolver::resolveSafeUploadFile((string) ($item['file_path'] ?? ''));
    }

    private function extractPdfMarkdown(string $filePath, string $title, string $fileUrl): ?string {
        $fileSize = (int) (@filesize($filePath) ?: 0);
        if ($fileSize <= 0 || $fileSize > self::MAX_PDF_BYTES) {
            return null;
        }

        $pdf = (new \Smalot\PdfParser\Parser())->parseFile($filePath);
        $sections = [];
        $charCount = 0;
        foreach ($pdf->getPages() as $index => $page) {
            $pageText = trim(IndexableContentNormalizer::normalizeMarkdown($page->getText()));
            if ($pageText !== '') {
                $charCount += mb_strlen(preg_replace('/\s+/u', '', $pageText) ?? '');
                $sections[] = '## Page ' . ($index + 1) . "\n\n" . $pageText;
            }
        }

        return $charCount >= self::MIN_PDF_TEXT_CHARS
            ? $this->wrapMarkdownDocument($title, 'pdf', basename($filePath), $fileUrl, implode("\n\n", $sections))
            : null;
    }

    private function extractDocxMarkdown(string $filePath, string $title, string $fileUrl): ?string {
        $xml = $this->readDocxDocumentXml($filePath);
        if ($xml === '') {
            return null;
        }

        $dom = new \DOMDocument();
        $loaded = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded) {
            return null;
        }

        $body = $this->extractDocxBlocks($dom);
        return $body !== ''
            ? $this->wrapMarkdownDocument($title, 'docx', basename($filePath), $fileUrl, $body)
            : null;
    }

    private function readDocxDocumentXml(string $filePath): string {
        $xml = '';
        try {
            $archive = new \PharData($filePath);
            if (isset($archive['word/document.xml']) && $archive['word/document.xml']->getSize() <= self::MAX_DOCX_XML_BYTES) {
                $content = file_get_contents($archive['word/document.xml']->getPathname(), false, null, 0, self::MAX_DOCX_XML_BYTES + 1);
                $xml = is_string($content) && strlen($content) <= self::MAX_DOCX_XML_BYTES ? $content : '';
            }
        } catch (\Throwable $error) {
            return '';
        }

        return $xml;
    }

    private function extractDocxBlocks(\DOMDocument $dom): string {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $paragraphs = $xpath->query('//w:body/w:p | //w:body/w:tbl//w:p');
        $blocks = [];

        if ($paragraphs instanceof \DOMNodeList) {
            foreach ($paragraphs as $paragraph) {
                $line = $this->formatDocxParagraph($xpath, $paragraph);
                if ($line !== '') {
                    $blocks[] = $line;
                }
            }
        }

        return trim(IndexableContentNormalizer::normalizeMarkdown(implode("\n\n", $blocks)));
    }

    private function formatDocxParagraph(\DOMXPath $xpath, \DOMNode $paragraph): string {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $paragraph->textContent) ?? '');
        if ($text === '') {
            return '';
        }

        $style = (string) $xpath->evaluate('string(./w:pPr/w:pStyle/@w:val)', $paragraph);
        if (preg_match('/^(?:Heading|Kop)\s*([1-6])$/i', $style, $match) === 1) {
            return str_repeat('#', (int) $match[1]) . ' ' . $text;
        }

        return $text;
    }

    private function extractPlainTextMarkdown(string $filePath, string $title, string $fileUrl, string $extension): ?string {
        $fileSize = (int) (@filesize($filePath) ?: 0);
        if ($fileSize <= 0 || $fileSize > self::MAX_TEXT_BYTES) {
            return null;
        }

        $raw = file_get_contents($filePath);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252,ISO-8859-1');
        }
        $normalized = trim(IndexableContentNormalizer::normalizeMarkdown($raw));
        return $normalized !== ''
            ? $this->wrapMarkdownDocument($title, $extension, basename($filePath), $fileUrl, $normalized)
            : null;
    }

    private function wrapMarkdownDocument(string $title, string $sourceType, string $fileName, string $fileUrl, string $body): string {
        $lines = ['---'];
        if ($fileUrl !== '') {
            $lines[] = 'url: ' . str_replace(["\r", "\n"], ' ', $fileUrl);
        }
        $lines[] = 'title: ' . str_replace(["\r", "\n"], ' ', $title);
        $lines[] = 'source_type: ' . $sourceType;
        $lines[] = 'source_filename: ' . str_replace(["\r", "\n"], ' ', $fileName);
        $lines[] = '---';
        $lines[] = '';
        $lines[] = '# ' . $title;
        $lines[] = '';
        $lines[] = $body;

        return trim(implode("\n", $lines)) . "\n";
    }
}
