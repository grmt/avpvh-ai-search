<?php
declare(strict_types=1);

use Geweb\AISearch\{
    AIProviderInterface,
    LocalDocumentMarkdownExtractor,
    MeilisearchConnection,
    PassageChunker,
    PassageIndex,
    ReferencedDocumentGeminiUploadService,
    ReferencedDocumentMarkdownCacheStore,
    UserScope,
    XlsxMarkdownExtractionException,
    XlsxMarkdownExtractor
};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!function_exists('wp_delete_file')) {
    function wp_delete_file(string $file): void {
        @unlink($file);
    }
}

/**
 * Verifies local Markdown extraction and Meilisearch passage indexing for
 * text-based PDFs, XLSX/XLSM spreadsheets, DOCX, and plain-text files.
 */
final class LocalDocumentMarkdownExtractorTest extends TestCase {
    private wpdb $db;
    private string $workDir;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['manage_options' => true, 'read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_actions_done'] = [];
        $GLOBALS['avpvh_test_options'] = [];

        $this->workDir = $GLOBALS['avpvh_test_uploads_dir'] . '/local-md-' . uniqid('', true);
        mkdir($this->workDir, 0777, true);

        $this->db = new wpdb();
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
        ];
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
    }

    /** Build a minimal valid multi-page PDF with standard Helvetica text streams. */
    private static function buildSimplePdf(array $pageTexts): string {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $pageObjectIds = [];
        $nextId = 4;
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

        foreach ($pageTexts as $text) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
            $stream = "BT /F1 12 Tf 72 720 Td ({$escaped}) Tj ET";
            $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
            $pageObjectIds[] = $pageId;
        }

        $kids = implode(' ', array_map(static fn(int $id): string => $id . ' 0 R', $pageObjectIds));
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count " . count($pageObjectIds) . " >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * Build a minimal valid uncompressed ZIP archive in pure PHP (no ext-zip needed).
     *
     * @param array<string,string> $entries
     */
    private static function writeZipArchive(string $path, array $entries): void {
        $localData = '';
        $centralDir = '';
        $count = 0;

        foreach ($entries as $name => $content) {
            $offset = strlen($localData);
            $crc = crc32($content);
            $size = strlen($content);
            $nameLen = strlen($name);
            $localData .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLen, 0) . $name . $content;
            $centralDir .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
            $count++;
        }

        $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($centralDir), strlen($localData), 0);
        file_put_contents($path, $localData . $centralDir . $eocd);
    }

    /** Build a minimal valid OOXML .xlsx / .xlsm workbook. */
    private static function createMinimalSpreadsheet(string $path): void {
        self::writeZipArchive($path, [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Balans" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                . '<row r="1"><c r="A1" t="inlineStr"><is><t>Post</t></is></c><c r="B1" t="inlineStr"><is><t>Bedrag</t></is></c></row>'
                . '<row r="2"><c r="A2" t="inlineStr"><is><t>Key2Asset</t></is></c><c r="B2"><v>42000</v></c></row>'
                . '</sheetData></worksheet>',
        ]);
    }

    /** Build a minimal valid .docx document. */
    private static function createMinimalDocx(string $path, string $xml): void {
        self::writeZipArchive($path, ['word/document.xml' => $xml]);
    }

    public function testExtractsTextPdfIntoPageSectionsSuitableForPassageChunking(): void {
        $pdfPath = $this->workDir . '/vonnis.pdf';
        file_put_contents($pdfPath, self::buildSimplePdf([
            'Gebeurtenissen na balansdatum in het conceptklaagschrift.',
            'Key2Asset en de waardering van immateriele activa.',
        ]));

        $markdown = (new LocalDocumentMarkdownExtractor())->extract($pdfPath, 'Vonnis 2026', 'https://example.test/wp-content/uploads/vonnis.pdf');
        self::assertIsString($markdown);
        self::assertStringContainsString('source_type: pdf', $markdown);
        self::assertStringContainsString('url: https://example.test/wp-content/uploads/vonnis.pdf', $markdown);
        self::assertStringContainsString('## Page 1', $markdown);
        self::assertStringContainsString('## Page 2', $markdown);

        $passages = PassageChunker::split($markdown);
        self::assertCount(2, $passages);
        self::assertSame('Vonnis 2026 › Page 1', $passages[0]['heading_path']);
        self::assertSame('Vonnis 2026 › Page 2', $passages[1]['heading_path']);
        self::assertStringContainsString('Key2Asset', $passages[1]['content']);

        // Image-only / sparse PDF and 0-byte PDF return null so OCR stays in charge.
        $emptyTextPdf = $this->workDir . '/scan.pdf';
        file_put_contents($emptyTextPdf, self::buildSimplePdf(['   ']));
        self::assertNull((new LocalDocumentMarkdownExtractor())->extract($emptyTextPdf));

        $zeroPdf = $this->workDir . '/zero.pdf';
        file_put_contents($zeroPdf, '');
        self::assertNull((new LocalDocumentMarkdownExtractor())->extract($zeroPdf));
    }

    public function testExtractsXlsmDocxAndPlainTextFormatsAndRejectsInvalidInputs(): void {
        $extractor = new LocalDocumentMarkdownExtractor();

        // Macro-enabled .xlsm workbook is supported by XlsxMarkdownExtractor.
        $xlsmPath = $this->workDir . '/giantleap.xlsm';
        self::createMinimalSpreadsheet($xlsmPath);
        $xlsmMd = $extractor->extract($xlsmPath, 'Giant Leap Workbook');
        self::assertIsString($xlsmMd);
        self::assertStringContainsString('Key2Asset', $xlsmMd);
        self::assertStringContainsString('42000', $xlsmMd);

        // .docx extraction preserves heading styles and table text.
        $docxPath = $this->workDir . '/klacht.docx';
        self::createMinimalDocx($docxPath, '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Inleiding</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>   </w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Eerste alinea over balansdatum.</w:t></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Tabelcel waarde</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>');
        $docxMd = $extractor->extract($docxPath);
        self::assertIsString($docxMd);
        self::assertStringContainsString('# Inleiding', $docxMd);
        self::assertStringContainsString('Eerste alinea over balansdatum.', $docxMd);
        self::assertStringContainsString('Tabelcel waarde', $docxMd);

        // Corrupt .docx ZIP and broken XML return null cleanly.
        $badZipDocx = $this->workDir . '/bad.docx';
        file_put_contents($badZipDocx, 'not-a-zip');
        self::assertNull($extractor->extract($badZipDocx));

        $badXmlDocx = $this->workDir . '/badxml.docx';
        self::createMinimalDocx($badXmlDocx, '<w:document><unclosed>');
        self::assertNull($extractor->extract($badXmlDocx));

        // UTF-8 .txt and Windows-1252 .csv files extract cleanly; empty/whitespace/unsupported return null.
        $txtPath = $this->workDir . '/notes.txt';
        file_put_contents($txtPath, "Notitie over ingebruikname van het platform.\n");
        $txtMd = $extractor->extract($txtPath);
        self::assertIsString($txtMd);
        self::assertStringContainsString('ingebruikname van het platform', $txtMd);

        $csvPath = $this->workDir . '/latin1.csv';
        file_put_contents($csvPath, "Naam,Waarde\nCaf\xE9,100\n");
        $csvMd = $extractor->extract($csvPath);
        self::assertIsString($csvMd);
        self::assertStringContainsString('Café', $csvMd);

        $blankTxt = $this->workDir . '/blank.txt';
        file_put_contents($blankTxt, "   \n  ");
        self::assertNull($extractor->extract($blankTxt));

        $zeroTxt = $this->workDir . '/empty.txt';
        file_put_contents($zeroTxt, '');
        self::assertNull($extractor->extract($zeroTxt));

        $audioPath = $this->workDir . '/voice.ogg';
        file_put_contents($audioPath, 'ogg-bytes');
        self::assertNull($extractor->extract($audioPath));
        self::assertNull($extractor->extract($this->workDir . '/missing.pdf'));

        $this->expectException(XlsxMarkdownExtractionException::class);
        (new XlsxMarkdownExtractor())->extract($txtPath);
    }

    public function testGeminiUploadServiceCachesMarkdownForDirectPdfAndXlsxUploadsWithoutOverwritingOcr(): void {
        $pdfPath = $this->workDir . '/direct.pdf';
        file_put_contents($pdfPath, self::buildSimplePdf(['Direct geuploade PDF tekst voor Meilisearch.']));
        $xlsxPath = $this->workDir . '/direct.xlsx';
        self::createMinimalSpreadsheet($xlsxPath);

        $fakeProvider = new class implements AIProviderInterface {
            public function getProviderKey(): string { return 'gemini'; }
            public function getProviderLabel(): string { return 'Gemini'; }
            public function createStore(string $name = 'WebsiteSearch', string $embeddingModel = ''): bool { return true; }
            public function getStoreData(): string { return 'fileSearchStores/s'; }
            public function deleteStore(): void {}
            public function deleteStoreByResourceName(string $storeName): void {}
            public function getStoreOverview(bool $forceRefresh = false): array { return []; }
            public function getStoreOverviewError(): string { return ''; }
            public function clearStoresCache(): void {}
            public function getStoreDocuments(string $storeName, bool $forceRefresh = false): array { return []; }
            public function getModels(bool $forceRefresh = false): array { return []; }
            public function getModel(): string { return 'gemini-3.8-flash'; }
            public function getDefaultModel(?array $models = null): string { return 'gemini-3.8-flash'; }
            public function getDefaultSystemInstruction(): string { return ''; }
            public function getDefaultSystemInstructionForModel(?string $model = null): string { return ''; }
            public function getPromptDescriptor(?string $model = null, ?string $promptOverride = null): array { return []; }
            public function getModelStatuses(): array { return []; }
            public function getConnectionStatus(): array { return []; }
            public function validateConnection(): array { return []; }
            public function clearModelsCache(): void {}
            public function testModel(string $model): array { return []; }
            public function isDeprecatedModel(string $model): bool { return false; }
            public function uploadDocument(string $content, int $postId): string { return 'fileSearchStores/s/documents/p'; }
            public function uploadNamedDocument(string $content, string $displayName): string { return 'fileSearchStores/s/documents/n'; }
            public function uploadLocalFile(string $filePath, string $displayName, string $mimeType): string {
                if ($displayName === 'fallback.xlsm') {
                    throw new \RuntimeException('direct upload rejected');
                }
                return 'fileSearchStores/s/documents/' . basename($displayName);
            }
            public function deleteDocument(string $documentName): void {}
            public function extractImageText(string $filePath, string $mimeType): string { return ''; }
            public function describeImage(string $filePath, string $mimeType): string { return ''; }
            public function search(array $messages, ?string $model = null, ?string $promptOverride = null, array $excludedSources = []): array { return []; }
        };

        $service = new ReferencedDocumentGeminiUploadService();
        $pdfDoc = $service->upload($fakeProvider, $pdfPath, 'direct.pdf', 'application/pdf', 'hash-pdf-1');
        $xlsxDoc = $service->upload($fakeProvider, $xlsxPath, 'direct.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'hash-xlsx-1');

        $xlsmPath = $this->workDir . '/fallback.xlsm';
        self::createMinimalSpreadsheet($xlsmPath);
        $xlsmFallbackDoc = $service->upload($fakeProvider, $xlsmPath, 'fallback.xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12', 'hash-xlsm-1');

        self::assertSame('fileSearchStores/s/documents/direct.pdf', $pdfDoc);
        self::assertSame('fileSearchStores/s/documents/direct.xlsx', $xlsxDoc);
        self::assertSame('fileSearchStores/s/documents/fallback.md', $xlsmFallbackDoc);

        $savedEvents = array_values(array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_document_markdown_saved'
        ));
        self::assertSame([['hash-pdf-1'], ['hash-xlsx-1'], ['hash-xlsm-1']], array_column($savedEvents, 1));

        // Existing OCR Markdown cache must never be overwritten by local extraction.
        $this->db->script[] = ["/^SELECT display_name, markdown FROM `wp_geweb_ai_document_markdown_cache` WHERE file_hash = 'hash-ocr'/", [
            'display_name' => 'scan.pdf',
            'markdown' => '# Existing OCR output',
        ]];
        $this->db->writes = [];
        self::assertSame('# Existing OCR output', LocalDocumentMarkdownExtractor::cacheIfMissing($pdfPath, 'scan.pdf', 'hash-ocr'));
        self::assertSame([], $this->db->writes);

        // Corrupt PDF inside cacheIfMissing is caught cleanly; empty hash / unsupported file return null.
        $corruptPdf = $this->workDir . '/corrupt.pdf';
        file_put_contents($corruptPdf, '%PDF-1.4 broken binary');
        self::assertNull(LocalDocumentMarkdownExtractor::cacheIfMissing($corruptPdf, 'corrupt.pdf', 'hash-corrupt'));
        self::assertNull(LocalDocumentMarkdownExtractor::cacheIfMissing($pdfPath, 'direct.pdf', ''));
    }

    public function testPassageIndexExtractsUncachedDocumentsAndCapsRebuildBatch(): void {
        $pdfPath = $this->workDir . '/dossier.pdf';
        file_put_contents($pdfPath, self::buildSimplePdf(['Documenttekst over Key2Asset voor de passage index.']));

        $page = new WP_Post('<p>Link</p>');
        $page->ID = 10;
        $GLOBALS['security_posts'][10] = $page;
        $GLOBALS['security_post_meta'][10] = ['workspace_id' => 'board'];

        $item = [
            'file_hash' => 'hash-dossier',
            'file_path' => $pdfPath,
            'file_url' => 'https://example.test/wp-content/uploads/dossier.pdf',
            'display_name' => 'dossier.pdf',
            'nice_name' => 'Dossier PDF',
            'posts' => [['id' => 10]],
        ];

        // Guard checks in ensureCachedForItem: chat library, excluded, outside uploads.
        self::assertNull(LocalDocumentMarkdownExtractor::ensureCachedForItem($item + ['managed_by_chat_library' => true]));
        UserScope::updateGroupScopedOption('geweb_aisearch_referenced_document_selection_targets', ['hash-excluded' => false]);
        self::assertNull(LocalDocumentMarkdownExtractor::ensureCachedForItem(['file_hash' => 'hash-excluded'] + $item));
        self::assertNull(LocalDocumentMarkdownExtractor::ensureCachedForItem(['file_path' => '/etc/passwd'] + $item));

        // PassageIndex::indexDocument extracts the uncached PDF locally without firing recursive hooks.
        $calls = [];
        $meili = new class($calls) extends MeilisearchConnection {
            /** @var array<int,array{0:string,1:string,2:mixed}> */
            public array $recorded;
            public function __construct(array &$recorded) { $this->recorded = &$recorded; }
            public function request(string $method, string $path, $payload, bool $admin, bool $allowNotFound = false): ?array {
                $this->recorded[] = [$method, $path, $payload];
                return ['taskUid' => 1];
            }
        };
        $index = new PassageIndex($meili, null, static fn(string $hash): ?array => $hash === 'hash-dossier' ? $item : null);
        $index->indexDocument('hash-dossier');

        $docCalls = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST' && str_contains($c[1], '/documents?primaryKey=id')));
        self::assertCount(1, $docCalls);
        self::assertSame('Dossier PDF', $docCalls[0][2][0]['title']);
        self::assertSame('dossier.pdf › Page 1', $docCalls[0][2][0]['heading_path']);
        self::assertStringContainsString('Key2Asset', $docCalls[0][2][0]['content']);
        self::assertSame(['board'], $docCalls[0][2][0]['workspace_ids']);
        self::assertSame([], array_filter(
            $GLOBALS['security_actions_done'],
            static fn(array $action): bool => $action[0] === 'geweb_aisearch_document_markdown_saved'
        ), 'rebuild extraction must not recurse via action hook');

        // listIndexableFileHashes merges cached + uncached overview items, skips excluded/chat/audio, and caps uncached per batch.
        $overviewItems = [
            ['file_hash' => 'h01', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/1.pdf'],
            ['file_hash' => 'h02', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/2.pdf'],
            ['file_hash' => 'h03', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/3.pdf'],
            ['file_hash' => 'h04', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/4.pdf'],
            ['file_hash' => 'h05', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/5.pdf'],
            ['file_hash' => 'h06', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/6.pdf'],
            ['file_hash' => 'h06b', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/6b.pdf'],
            ['file_hash' => 'h07', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/7.pdf', 'managed_by_chat_library' => true],
            ['file_hash' => 'hash-excluded', 'file_path' => $pdfPath, 'file_url' => 'https://example.test/ex.pdf'],
            ['file_hash' => 'h08', 'file_path' => $this->workDir . '/voice.ogg', 'file_url' => 'https://example.test/8.ogg'],
        ];
        UserScope::updateGroupScopedOption('geweb_aisearch_referenced_documents_cache', $overviewItems);
        UserScope::updateGroupScopedOption('geweb_aisearch_referenced_documents_cache_time', time());
        $this->db->script[] = ["/^SELECT DISTINCT file_hash FROM `wp_geweb_ai_document_markdown_cache` WHERE file_hash > '' /", ['h01']];

        // h01 is cached, h02..h06 are 5 uncached items -> caps at 5 uncached per step (6 items total).
        $batch = LocalDocumentMarkdownExtractor::listIndexableFileHashes('', 25);
        self::assertSame(['h01', 'h02', 'h03', 'h04', 'h05', 'h06'], $batch);

        // Respects explicit $limit too.
        self::assertSame(['h01', 'h02'], LocalDocumentMarkdownExtractor::listIndexableFileHashes('', 2));
    }
}
