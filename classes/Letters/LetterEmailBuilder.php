<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * A draft e-mail (.eml) with the letter and the cited documents as
 * attachments. Outlook, Apple Mail and Thunderbird open it as a new message;
 * the sender chooses the recipient and sends it.
 */
class LetterEmailBuilder {
    private const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;
    private const BASE64_ENCODING = 'Content-Transfer-Encoding: base64';

    /**
     * @param array<int,array{title:string,url:string,text:string}> $references
     */
    public static function build(string $subject, string $markdown, array $references): string {
        $blocks = LetterMarkdown::parse($markdown);
        [$attachments, $linkedOnly] = self::collectAttachments($references);

        $text = LetterMarkdown::toPlainText($blocks) . self::referencesText($references, $linkedOnly);
        $html = '<html><body>' . LetterMarkdown::toHtml($blocks, count($references))
            . ChatLetterComposer::referencesHtml($references) . '</body></html>';

        $mixed = 'mixed-' . bin2hex(random_bytes(8));
        $alternative = 'alt-' . bin2hex(random_bytes(8));
        $lines = [
            'X-Unsent: 1',
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="' . $mixed . '"',
            '',
            '--' . $mixed,
            'Content-Type: multipart/alternative; boundary="' . $alternative . '"',
            '',
            '--' . $alternative,
            'Content-Type: text/plain; charset=UTF-8',
            self::BASE64_ENCODING,
            '',
            chunk_split(base64_encode($text)),
            '--' . $alternative,
            'Content-Type: text/html; charset=UTF-8',
            self::BASE64_ENCODING,
            '',
            chunk_split(base64_encode($html)),
            '--' . $alternative . '--',
        ];
        foreach ($attachments as $attachment) {
            $baseName = basename($attachment['path']);
            $asciiName = self::asciiFileName($baseName);
            $lines[] = '--' . $mixed;
            $lines[] = 'Content-Type: ' . self::attachmentMime($attachment['mime']) . '; name="' . $asciiName . '"';
            $lines[] = self::BASE64_ENCODING;
            // RFC 2231: the exact name, percent-encoded, next to a plain ASCII fallback.
            $lines[] = 'Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($baseName);
            $lines[] = '';
            $lines[] = chunk_split(base64_encode((string) file_get_contents($attachment['path'])));
        }
        $lines[] = '--' . $mixed . '--';

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Local, allowed files behind the references, up to the size limit; the
     * rest stays a link in the text.
     *
     * @param array<int,array{title:string,url:string,text:string}> $references
     * @return array{0:array<int,array{path:string,mime:string}>,1:array<int,string>}
     */
    public static function collectAttachments(array $references): array {
        $attachments = [];
        $linkedOnly = [];
        $total = 0;
        foreach ($references as $reference) {
            $path = self::localFile($reference['url']);
            if ($path === null || isset($attachments[$path])) {
                continue;
            }
            $size = (int) filesize($path);
            if ($total + $size > self::MAX_ATTACHMENT_BYTES) {
                $linkedOnly[] = $reference['url'];
                continue;
            }
            $total += $size;
            $mime = function_exists('mime_content_type') ? (string) mime_content_type($path) : 'application/octet-stream';
            $attachments[$path] = ['path' => $path, 'mime' => $mime !== '' ? $mime : 'application/octet-stream'];
        }
        return [array_values($attachments), $linkedOnly];
    }

    /**
     * Only MIME tokens may enter the attachment header.
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     * @psalm-taint-escape header
     */
    private static function attachmentMime(string $mime): string {
        return preg_match('/^[a-z\d][a-z\d.+_-]*\/[a-z\d][a-z\d.+_-]*$/iD', $mime)
            ? $mime : 'application/octet-stream';
    }

    private static function localFile(string $url): ?string {
        $resolved = $url !== '' ? ReferencedAttachmentResolver::resolveReferencedLocalFilePathFromUrl(strtok($url, '#')) : null;
        $path = is_array($resolved) ? (string) ($resolved['file_path'] ?? '') : '';
        $safe = $path !== '' ? ReferencedAttachmentResolver::resolveSafeUploadFile($path) : null;
        return $safe !== null && ReferencedAttachmentResolver::hasAllowedFileType($safe) ? $safe : null;
    }

    /**
     * @param array<int,array{title:string,url:string,text:string}> $references
     * @param array<int,string> $linkedOnly
     */
    private static function referencesText(array $references, array $linkedOnly): string {
        if ($references === []) {
            return '';
        }
        $lines = ["\n\n" . ChatLetterComposer::referencesLabel() . ':'];
        foreach ($references as $index => $reference) {
            $lines[] = '[' . ($index + 1) . '] ' . $reference['title'] . ($reference['url'] !== '' ? ' - ' . $reference['url'] : '');
        }
        if ($linkedOnly !== []) {
            $lines[] = '';
            $lines[] = __('Too large to attach; see the links above.', 'avpvh-ai-search');
        }
        return implode("\n", $lines);
    }

    /**
     * A file name of letters, digits, dot, dash, underscore and space only, for
     * the quoted filename parameter; other characters become an underscore.
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     * @psalm-taint-escape header
     */
    private static function asciiFileName(string $name): string {
        $clean = (string) preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name);
        return trim($clean) !== '' ? $clean : 'attachment';
    }
}
