<?php
namespace Geweb\AISearch;

// Exception messages here are plain text for logs and JSON responses; they are
// escaped where they are shown (esc_html in PHP, .text() in JS), not at the throw.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/**
 * Spreadsheet conversion failure.
 */
class XlsxMarkdownExtractionException extends \RuntimeException {}

/**
 * Extracts basic worksheet content from .xlsx files into Markdown.
 */
class XlsxMarkdownExtractor {
    private const MESSAGE_ENTRY_TOO_LARGE = 'Spreadsheet entry exceeds the uncompressed size limit.';
    private const MAX_XML_BYTES = 10 * 1024 * 1024;
    private const MAX_TOTAL_XML_BYTES = 20 * 1024 * 1024;
    private const MAX_ARCHIVE_ENTRIES = 2048;
    private const MAX_SHEETS = 64;
    private const MAX_ROWS = 10000;
    private const MAX_COLUMNS = 256;
    private const MAX_RENDERED_CELLS = 250000;
    private const MAX_SHARED_STRINGS = 100000;
    private const MAX_CELL_BYTES = 65536;
    private int $readBytes = 0;

    /**
     * @throws XlsxMarkdownExtractionException
     */
    public function extract(string $filePath, string $displayName = ''): string {
        $this->readBytes = 0;
        if (!is_file($filePath)) {
            throw new XlsxMarkdownExtractionException('Spreadsheet file does not exist.');
        }

        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xlsx', 'xlsm'], true)) {
            throw new XlsxMarkdownExtractionException('Spreadsheet extractor only supports .xlsx and .xlsm files.');
        }

        $archiveEntries = $this->listArchiveEntries($filePath);
        if (
            !in_array('xl/workbook.xml', $archiveEntries, true)
            || !in_array('xl/_rels/workbook.xml.rels', $archiveEntries, true)
        ) {
            throw new XlsxMarkdownExtractionException('Spreadsheet does not look like a valid .xlsx workbook.');
        }

        $workbookXml = $this->readArchiveEntry($filePath, 'xl/workbook.xml');
        $relsXml = $this->readArchiveEntry($filePath, 'xl/_rels/workbook.xml.rels');
        $sharedStrings = in_array('xl/sharedStrings.xml', $archiveEntries, true)
            ? $this->parseSharedStrings($this->readArchiveEntry($filePath, 'xl/sharedStrings.xml'))
            : [];

        $sheetDefinitions = $this->parseWorkbookSheets($workbookXml, $relsXml);
        if ($sheetDefinitions === []) {
            throw new XlsxMarkdownExtractionException('No worksheets were found in the spreadsheet.');
        }

        $documentTitle = $displayName !== '' ? $displayName : basename($filePath);
        $markdown = [];
        $markdown[] = '---';
        $markdown[] = 'title: ' . $this->escapeFrontmatterValue($documentTitle);
        $markdown[] = 'source_type: xlsx';
        $markdown[] = 'source_filename: ' . $this->escapeFrontmatterValue(basename($filePath));
        $markdown[] = '---';
        $markdown[] = '';
        $markdown[] = '# ' . $documentTitle;
        $markdown[] = '';

        $markdownBytes = 0;
        foreach ($sheetDefinitions as $sheetDefinition) {
            $sheetPath = $sheetDefinition['path'];
            if (!in_array($sheetPath, $archiveEntries, true)) {
                continue;
            }

            $sheetXml = $this->readArchiveEntry($filePath, $sheetPath);
            $sheetMarkdown = $this->buildSheetMarkdown($sheetDefinition['name'], $sheetXml, $sharedStrings);
            if ($sheetMarkdown === '') {
                continue;
            }
            $markdownBytes += strlen($sheetMarkdown);
            if ($markdownBytes > self::MAX_XML_BYTES) {
                throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the Markdown output limit.');
            }

            $markdown[] = $sheetMarkdown;
            $markdown[] = '';
        }

        return trim(implode("\n", $markdown)) . "\n";
    }

    /**
     * @return string[]
     * @throws XlsxMarkdownExtractionException
     */
    private function listArchiveEntries(string $filePath): array {
        return class_exists(\ZipArchive::class)
            ? $this->listZipArchiveEntries($filePath)
            : $this->listPharArchiveEntries($filePath);
    }

    /**
     * @return array<int,string>
     * @throws XlsxMarkdownExtractionException
     */
    private function listPharArchiveEntries(string $filePath): array {
        $archive = $this->openPharArchive($filePath);
        $prefix = 'phar://' . wp_normalize_path((string) realpath($filePath)) . '/';
        $entries = [];
        $total = 0;
        foreach (new \RecursiveIteratorIterator($archive) as $entry) {
            $total += $entry->getSize();
            if (count($entries) >= self::MAX_ARCHIVE_ENTRIES || $entry->getSize() > self::MAX_XML_BYTES
                || $total > self::MAX_TOTAL_XML_BYTES) {
                throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the archive size or entry limit.');
            }
            $entries[] = substr($entry->getPathname(), strlen($prefix));
        }
        return $entries;
    }

    /**
     * @throws XlsxMarkdownExtractionException
     */
    private function readArchiveEntry(string $filePath, string $entryPath): string {
        if (!preg_match('#^xl/[A-Za-z0-9_./-]+$#D', $entryPath) || in_array('..', explode('/', $entryPath), true)) {
            throw new XlsxMarkdownExtractionException('Spreadsheet contains an invalid internal entry path.');
        }

        $contents = class_exists(\ZipArchive::class)
            ? $this->readZipArchiveEntry($filePath, $entryPath)
            : $this->readPharArchiveEntry($filePath, $entryPath);
        if ($contents === '' || strlen($contents) > self::MAX_XML_BYTES) {
            throw new XlsxMarkdownExtractionException('Could not safely read spreadsheet XML.');
        }
        $this->recordEntryRead(strlen($contents));
        return $contents;
    }

    private function readPharArchiveEntry(string $filePath, string $entryPath): string {
        $archive = $this->openPharArchive($filePath);
        $entry = $archive[$entryPath];
        if ($entry->getSize() > self::MAX_XML_BYTES) {
            throw new XlsxMarkdownExtractionException(self::MESSAGE_ENTRY_TOO_LARGE);
        }
        $reader = $entry->openFile('r');
        $contents = '';
        while (!$reader->eof() && strlen($contents) <= self::MAX_XML_BYTES) {
            $chunk = $reader->fread(min(8192, self::MAX_XML_BYTES + 1 - strlen($contents)));
            if ($chunk === '') {
                break;
            }
            $contents .= $chunk;
        }
        return $contents;
    }

    private function openPharArchive(string $filePath): \PharData {
        if (!class_exists(\PharData::class)) {
            throw new XlsxMarkdownExtractionException('Spreadsheet conversion requires ZipArchive or PharData.');
        }
        try {
            return new \PharData($filePath);
        } catch (\UnexpectedValueException $error) {
            throw new XlsxMarkdownExtractionException('Could not inspect spreadsheet archive contents.', 0, $error);
        }
    }

    /**
     * @return string[]
     * @throws XlsxMarkdownExtractionException
     */
    private function listZipArchiveEntries(string $filePath): array {
        $archive = $this->openZipArchive($filePath);
        $entries = [];
        try {
            $this->validateArchiveSize($archive);
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->getNameIndex($index);
                if (is_string($entry) && $entry !== '') {
                    $entries[] = $entry;
                }
            }
        } finally {
            $archive->close();
        }

        return $entries;
    }

    private function validateArchiveSize(\ZipArchive $archive): void {
        if ($archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            throw new XlsxMarkdownExtractionException('Spreadsheet has too many archive entries.');
        }
        $total = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $stat = $archive->statIndex($index);
            if ($stat === false || $stat['size'] > self::MAX_XML_BYTES) {
                throw new XlsxMarkdownExtractionException(self::MESSAGE_ENTRY_TOO_LARGE);
            }
            $total += $stat['size'];
            if ($total > self::MAX_TOTAL_XML_BYTES) {
                throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the total uncompressed size limit.');
            }
        }
    }

    /**
     * @throws XlsxMarkdownExtractionException
     */
    private function readZipArchiveEntry(string $filePath, string $entryPath): string {
        $archive = $this->openZipArchive($filePath);
        try {
            $stat = $archive->statName($entryPath);
            if ($stat === false || $stat['size'] > self::MAX_XML_BYTES) {
                throw new XlsxMarkdownExtractionException(self::MESSAGE_ENTRY_TOO_LARGE);
            }
            $contents = $archive->getFromName($entryPath, self::MAX_XML_BYTES + 1);
        } finally {
            $archive->close();
        }

        if (!is_string($contents)) {
            throw new XlsxMarkdownExtractionException(sprintf('Could not read spreadsheet entry: %s', $entryPath));
        }

        return $contents;
    }

    private function recordEntryRead(int $size): void {
        $this->readBytes += $size;
        if ($size > self::MAX_XML_BYTES || $this->readBytes > self::MAX_TOTAL_XML_BYTES) {
            throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the XML read limit.');
        }
    }

    /**
     * @throws XlsxMarkdownExtractionException
     */
    private function openZipArchive(string $filePath): \ZipArchive {
        $archive = new \ZipArchive();
        if ($archive->open($filePath) !== true) {
            throw new XlsxMarkdownExtractionException('Could not inspect spreadsheet archive contents.');
        }

        return $archive;
    }

    /**
     * @return array<int,string>
     */
    private function parseSharedStrings(string $xml): array {
        $strings = [];
        foreach ($this->iterateXmlMatches('/<si\b[^>]*>(.*?)<\/si>/si', $xml, self::MAX_SHARED_STRINGS) as $match) {
            $strings[] = $this->extractInlineText($match[1]);
        }

        return $strings;
    }

    /**
     * @return array<int,array{name:string,path:string}>
     */
    private function parseWorkbookSheets(string $workbookXml, string $relsXml): array {
        $relationshipTargets = [];
        foreach ($this->iterateXmlMatches('/<Relationship\b([^>]*)\/>/si', $relsXml, self::MAX_ARCHIVE_ENTRIES) as $match) {
            $attributes = $match[1];
            $id = $this->extractAttribute($attributes, 'Id');
            $target = $this->extractAttribute($attributes, 'Target');
            if ($id === '' || $target === '') {
                continue;
            }

            $relationshipTargets[$id] = 'xl/' . ltrim($target, '/');
        }

        $sheets = [];
        foreach ($this->iterateXmlMatches('/<sheet\b([^>]*)\/>/si', $workbookXml, self::MAX_SHEETS) as $match) {
            $attributes = $match[1];
            $name = $this->extractAttribute($attributes, 'name');
            $relationshipId = $this->extractAttribute($attributes, 'r:id');
            if ($name === '' || $relationshipId === '' || empty($relationshipTargets[$relationshipId])) {
                continue;
            }

            $sheets[] = [
                'name' => $name,
                'path' => $relationshipTargets[$relationshipId],
            ];
        }

        return $sheets;
    }

    private function buildSheetMarkdown(string $sheetName, string $sheetXml, array $sharedStrings): string {
        $rows = $this->parseWorksheetRows($sheetXml, $sharedStrings);
        if ($rows === []) {
            return '## Sheet: ' . $sheetName . "\n\n" . '_No visible rows found._';
        }

        $maxColumnIndex = 0;
        foreach ($rows as $row) {
            if ($row !== []) {
                $maxColumnIndex = max($maxColumnIndex, max(array_keys($row)));
            }
        }

        $maxColumnIndex = max(1, $maxColumnIndex);
        if (count($rows) * $maxColumnIndex > self::MAX_RENDERED_CELLS) {
            throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the rendered cell limit.');
        }

        $markdown = [];
        $markdown[] = '## Sheet: ' . $sheetName;
        $markdown[] = '';

        $headerCells = ['Row'];
        for ($columnIndex = 1; $columnIndex <= $maxColumnIndex; $columnIndex++) {
            $headerCells[] = $this->columnIndexToLetters($columnIndex);
        }
        $markdown[] = $this->buildMarkdownRow($headerCells);
        $markdown[] = $this->buildMarkdownRow(array_fill(0, count($headerCells), '---'));

        foreach ($rows as $rowNumber => $rowCells) {
            $cells = [(string) $rowNumber];
            for ($columnIndex = 1; $columnIndex <= $maxColumnIndex; $columnIndex++) {
                $cells[] = $rowCells[$columnIndex] ?? '';
            }
            $markdown[] = $this->buildMarkdownRow($cells);
        }

        return implode("\n", $markdown);
    }

    /**
     * @return array<int,array<int,string>>
     */
    private function parseWorksheetRows(string $sheetXml, array $sharedStrings): array {
        $rows = [];
        foreach ($this->iterateXmlMatches('/<row\b([^>]*)>(.*?)<\/row>/si', $sheetXml, self::MAX_ROWS) as $rowMatch) {
            $rowNumber = (int) $this->extractAttribute($rowMatch[1], 'r');
            if ($rowNumber <= 0) {
                $rowNumber = count($rows) + 1;
            }

            $rowCells = $this->parseWorksheetRowCells((string) $rowMatch[2], $sharedStrings);
            if ($this->rowHasVisibleContent($rowCells)) {
                ksort($rowCells);
                $rows[$rowNumber] = $rowCells;
            }
        }

        ksort($rows);
        return $rows;
    }

    /** @return \Generator<int,array<int,string>> */
    private function iterateXmlMatches(string $pattern, string $xml, int $limit): \Generator {
        $offset = 0;
        $count = 0;
        while (preg_match($pattern, $xml, $match, PREG_OFFSET_CAPTURE, $offset)) {
            if (++$count > $limit) {
                throw new XlsxMarkdownExtractionException('Spreadsheet exceeds the XML element limit.');
            }
            $offset = $match[0][1] + strlen($match[0][0]);
            yield array_map(static fn(array $part): string => $part[0], $match);
        }
    }

    /**
     * @return array<int,string>
     */
    private function parseWorksheetRowCells(string $rowXml, array $sharedStrings): array {
        $rowCells = [];
        foreach ($this->iterateXmlMatches('/<c\b([^>]*?)(?:\/>|>(.*?)<\/c>)/si', $rowXml, self::MAX_COLUMNS) as $cellMatch) {
            $columnIndex = $this->extractCellColumnIndex((string) $cellMatch[1], $rowCells);
            $type = strtolower($this->extractAttribute((string) $cellMatch[1], 't'));
            $cellBody = isset($cellMatch[2]) ? (string) $cellMatch[2] : '';
            $rowCells[$columnIndex] = $this->extractCellValue($type, $cellBody, $sharedStrings);
        }

        return $rowCells;
    }

    /**
     * @param array<int,string> $rowCells
     */
    private function extractCellColumnIndex(string $attributes, array $rowCells): int {
        $columnIndex = $this->cellReferenceToColumnIndex($this->extractAttribute($attributes, 'r'));
        return $columnIndex > 0 ? $columnIndex : count($rowCells) + 1;
    }

    private function extractCellValue(string $type, string $cellXml, array $sharedStrings): string {
        if (strlen($cellXml) > self::MAX_CELL_BYTES) {
            throw new XlsxMarkdownExtractionException('Spreadsheet cell exceeds the text size limit.');
        }
        $value = '';

        if ($type === 'inlineStr') {
            if (preg_match('/<is\b[^>]*>(.*?)<\/is>/si', $cellXml, $match)) {
                $value = $this->extractInlineText($match[1]);
            }
        } else {
            if (preg_match('/<v\b[^>]*>(.*?)<\/v>/si', $cellXml, $match)) {
                $value = html_entity_decode(wp_strip_all_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif (preg_match('/<t\b[^>]*>(.*?)<\/t>/si', $cellXml, $match)) {
                $value = html_entity_decode(trim($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        if ($type === 's') {
            $sharedStringIndex = (int) trim($value);
            $value = $sharedStrings[$sharedStringIndex] ?? '';
        } elseif ($type === 'b') {
            $value = trim($value) === '1' ? 'TRUE' : 'FALSE';
        }

        if ($value === '' && preg_match('/<f\b[^>]*>(.*?)<\/f>/si', $cellXml, $formulaMatch)) {
            $value = 'Formula: ' . html_entity_decode(wp_strip_all_tags($formulaMatch[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $this->normalizeCellText($value);
    }

    private function extractInlineText(string $xml): string {
        if (strlen($xml) > self::MAX_CELL_BYTES) {
            throw new XlsxMarkdownExtractionException('Spreadsheet cell exceeds the text size limit.');
        }
        if (!preg_match_all('/<t\b[^>]*>(.*?)<\/t>/si', $xml, $matches)) {
            return $this->normalizeCellText(html_entity_decode(wp_strip_all_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $parts = array_map(static function (string $text): string {
            return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }, $matches[1]);

        return $this->normalizeCellText(implode('', $parts));
    }

    private function normalizeCellText(string $text): string {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        return trim($text);
    }

    private function buildMarkdownRow(array $cells): string {
        $escapedCells = array_map(function (string $cell): string {
            $cell = trim($cell);
            $cell = str_replace('|', '\|', $cell);
            $cell = str_replace("\n", ' <br> ', $cell);
            return $cell;
        }, $cells);

        return '| ' . implode(' | ', $escapedCells) . ' |';
    }

    private function rowHasVisibleContent(array $rowCells): bool {
        foreach ($rowCells as $cell) {
            if (trim((string) $cell) !== '') {
                return true;
            }
        }

        return false;
    }

    private function extractAttribute(string $attributeText, string $attributeName): string {
        $pattern = '/\b' . preg_quote($attributeName, '/') . '="([^"]*)"/i';
        if (!preg_match($pattern, $attributeText, $match)) {
            return '';
        }

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function cellReferenceToColumnIndex(string $reference): int {
        if (!preg_match('/^([A-Z]+)/i', $reference, $match)) {
            return 0;
        }

        $letters = strtoupper($match[1]);
        $index = 0;
        $length = strlen($letters);
        for ($offset = 0; $offset < $length; $offset++) {
            $index = ($index * 26) + (ord($letters[$offset]) - 64);
            if ($index > self::MAX_COLUMNS) {
                throw new XlsxMarkdownExtractionException('Spreadsheet cell reference exceeds the column limit.');
            }
        }

        return $index;
    }

    private function columnIndexToLetters(int $index): string {
        $letters = '';
        while ($index > 0) {
            $index--;
            $letters = chr(($index % 26) + 65) . $letters;
            $index = (int) floor($index / 26);
        }

        return $letters !== '' ? $letters : 'A';
    }

    private function escapeFrontmatterValue(string $value): string {
        return '"' . str_replace('"', '\"', $value) . '"';
    }
}
