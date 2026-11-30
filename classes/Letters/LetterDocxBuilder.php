<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * The letter as a Word document (.docx, Office Open XML) without a library:
 * headings, paragraphs, lists, bold/italic, citations that jump to the
 * reference list, and references that link to the documents.
 */
class LetterDocxBuilder {
    private const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    private const REL_HYPERLINK = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink';

    /** @var array<int,string> external link targets, index = rId suffix */
    private array $links = [];

    /**
     * @param array<int,array{title:string,url:string,text:string}> $references
     * @return string The .docx file contents.
     */
    public function build(string $title, string $markdown, array $references): string {
        $this->links = [];
        $blocks = LetterMarkdown::parse($markdown);
        if (($blocks[0]['type'] ?? '') === 'heading') {
            $blocks = array_slice($blocks, 1);
        }

        $body = $this->paragraph('Title', [['text' => $title]]);
        foreach ($blocks as $block) {
            $body .= $this->block($block, count($references));
        }
        $body .= $this->referencesXml($references);

        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . self::NS . '><w:body>' . $body
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>';

        return self::zip([
            '[Content_Types].xml' => self::contentTypes(),
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => $document,
            'word/_rels/document.xml.rels' => $this->documentRels(),
            'word/styles.xml' => self::styles(),
        ]);
    }

    /** @param array<string,mixed> $block */
    private function block(array $block, int $referenceCount): string {
        if ($block['type'] === 'heading') {
            return $this->paragraph('Heading' . min(2, (int) $block['level']), $this->runs((string) $block['text'], $referenceCount));
        }
        if ($block['type'] === 'list') {
            $xml = '';
            foreach ($block['items'] as $index => $item) {
                $marker = !empty($block['ordered']) ? ($index + 1) . '. ' : '• ';
                $xml .= $this->paragraph('ListParagraph', array_merge([['text' => $marker]], $this->runs($item, $referenceCount)));
            }
            return $xml;
        }
        return $this->paragraph('Normal', $this->runs((string) $block['text'], $referenceCount));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function runs(string $text, int $referenceCount): array {
        return array_map(static function (array $run) use ($referenceCount): array {
            if (isset($run['citation']) && ($run['citation'] < 1 || $run['citation'] > $referenceCount)) {
                unset($run['citation']);
            }
            return $run;
        }, LetterMarkdown::inlineRuns($text));
    }

    /** @param array<int,array<string,mixed>> $runs */
    private function paragraph(string $style, array $runs, string $bookmark = '', int $bookmarkId = 0): string {
        $xml = '<w:p><w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>';
        if ($bookmark !== '') {
            $xml .= '<w:bookmarkStart w:id="' . $bookmarkId . '" w:name="' . $bookmark . '"/>';
        }
        foreach ($runs as $run) {
            $xml .= $this->runXml($run);
        }
        if ($bookmark !== '') {
            $xml .= '<w:bookmarkEnd w:id="' . $bookmarkId . '"/>';
        }
        return $xml . '</w:p>';
    }

    /** @param array<string,mixed> $run */
    private function runXml(array $run): string {
        $props = (!empty($run['bold']) ? '<w:b/>' : '') . (!empty($run['italic']) ? '<w:i/>' : '');
        if (isset($run['citation']) || isset($run['link'])) {
            $props .= '<w:rStyle w:val="Hyperlink"/>';
        }
        $text = '<w:r>' . ($props !== '' ? '<w:rPr>' . $props . '</w:rPr>' : '') . '<w:t xml:space="preserve">' . self::xml((string) $run['text']) . '</w:t></w:r>';
        if (isset($run['citation'])) {
            return '<w:hyperlink w:anchor="ref_' . (int) $run['citation'] . '">' . $text . '</w:hyperlink>';
        }
        if (isset($run['link'])) {
            $this->links[] = (string) $run['link'];
            return '<w:hyperlink r:id="rIdLink' . count($this->links) . '">' . $text . '</w:hyperlink>';
        }
        return $text;
    }

    /** @param array<int,array{title:string,url:string,text:string}> $references */
    private function referencesXml(array $references): string {
        if ($references === []) {
            return '';
        }
        $xml = $this->paragraph('Heading1', [['text' => ChatLetterComposer::referencesLabel()]]);
        foreach ($references as $index => $reference) {
            $number = $index + 1;
            $label = $reference['title'] !== '' ? $reference['title'] : $reference['url'];
            $titleRun = $reference['url'] !== ''
                ? ['text' => $label, 'link' => ChatLetterComposer::passageUrl($reference)]
                : ['text' => $label];
            $xml .= $this->paragraph('Normal', [['text' => '[' . $number . '] '], $titleRun], 'ref_' . $number, $number);
            if ($reference['text'] !== '') {
                $xml .= $this->paragraph('Quote', [['text' => $reference['text'], 'italic' => true]]);
            }
        }
        return $xml;
    }

    private function documentRels(): string {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        foreach ($this->links as $index => $target) {
            $xml .= '<Relationship Id="rIdLink' . ($index + 1) . '" Type="' . self::REL_HYPERLINK . '" Target="' . self::xml($target) . '" TargetMode="External"/>';
        }
        return $xml . '</Relationships>';
    }

    private static function contentTypes(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '</Types>';
    }

    private static function styles(): string {
        $paragraph = static fn(string $id, string $name, string $props, string $runProps = ''): string =>
            '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr>' . $props . '</w:pPr><w:rPr>' . $runProps . '</w:rPr></w:style>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles ' . self::NS . '>'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/><w:sz w:val="22"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="160" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . $paragraph('Title', 'Title', '<w:spacing w:after="240"/>', '<w:b/><w:sz w:val="36"/>')
            . $paragraph('Heading1', 'heading 1', '<w:keepNext/><w:spacing w:before="240" w:after="120"/><w:outlineLvl w:val="0"/>', '<w:b/><w:sz w:val="28"/>')
            . $paragraph('Heading2', 'heading 2', '<w:keepNext/><w:spacing w:before="200" w:after="80"/><w:outlineLvl w:val="1"/>', '<w:b/><w:sz w:val="24"/>')
            . $paragraph('ListParagraph', 'List Paragraph', '<w:ind w:left="360" w:hanging="360"/>')
            . $paragraph('Quote', 'Quote', '<w:ind w:left="567"/>', '<w:color w:val="555555"/>')
            . '<w:style w:type="character" w:styleId="Hyperlink"><w:name w:val="Hyperlink"/><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr></w:style>'
            . '</w:styles>';
    }

    private static function xml(string $text): string {
        $clean = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text);
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param array<string,string> $files */
    private static function zip(array $files): string {
        $reserved = wp_tempnam('geweb-letter');
        $path = $reserved . '.zip';
        try {
            if (class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
                foreach ($files as $name => $contents) {
                    $zip->addFromString($name, $contents);
                }
                $zip->close();
            } else {
                $archive = new \PharData($path, 0, null, \Phar::ZIP);
                foreach ($files as $name => $contents) {
                    $archive->addFromString($name, $contents);
                }
                unset($archive);
            }
            return (string) file_get_contents($path);
        } finally {
            wp_delete_file($path);
            wp_delete_file($reserved);
        }
    }
}
