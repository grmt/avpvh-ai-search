<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Resolves locally referenced attachment links from post content.
 */
class ReferencedAttachmentResolver {
    private const MIME_OLE = 'application/x-ole-storage';
    private const MIME_CDF = 'application/CDFV2';
    private const MIME_ZIP = 'application/zip';
    private const MIME_TEXT = 'text/plain';
    private const ALLOWED_MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', self::MIME_OLE, self::MIME_CDF],
        'xls' => ['application/vnd.ms-excel', self::MIME_OLE, self::MIME_CDF],
        'ppt' => ['application/vnd.ms-powerpoint', self::MIME_OLE, self::MIME_CDF],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', self::MIME_ZIP],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', self::MIME_ZIP],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', self::MIME_ZIP],
        'txt' => [self::MIME_TEXT], 'md' => [self::MIME_TEXT, 'text/markdown'],
        'csv' => [self::MIME_TEXT, 'text/csv'],
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
        'gif' => ['image/gif'], 'webp' => ['image/webp'], 'tif' => ['image/tiff'], 'tiff' => ['image/tiff'],
    ];

    /**
     * Find referenced local attachment entries in post content.
     *
     * @param int $postId
     * @return array<int,array<string,string>>
     */
    public static function getReferencedAttachmentEntriesForPost(int $postId): array {
        $post = get_post($postId);
        if (!$post instanceof \WP_Post) {
            return [];
        }

        $content = IndexingRenderContext::renderPostContent($post);
        if ($content === '') {
            return [];
        }

        $entries = [];
        self::collectReferencedAttachmentEntriesFromAnchors($content, $entries);
        self::collectFallbackReferencedAttachmentEntries($content, $entries);
        self::applyReferencedAttachmentDisplayNames($entries);

        return array_values($entries);
    }

    /**
     * Resolve a linked local URL to an uploads file path and URL.
     *
     * @param string $url
     * @return array<string,string>|null
     */
    public static function resolveReferencedLocalFilePathFromUrl(string $url): ?array {
        $url = trim($url);
        $uploads = wp_get_upload_dir();
        $baseUrl = (string) ($uploads['baseurl'] ?? '');
        $baseDir = (string) ($uploads['basedir'] ?? '');
        $normalizedUrl = self::normalizeReferencedUrl($url);
        $filePath = $url !== '' && $baseUrl !== '' && $baseDir !== ''
            ? self::resolveUploadsPathFromUrl($normalizedUrl, $baseUrl, $baseDir)
            : null;
        if ($filePath === null) {
            return null;
        }

        // Missing links are display-only: never expose an uploadable path.
        return is_file($filePath)
            ? ['file_path' => $filePath, 'file_url' => $normalizedUrl]
            : ['file_path' => '', 'file_url' => $normalizedUrl, 'display_name' => basename($filePath), 'broken_reference' => '1'];
    }

    /**
     * @param string $content
     * @param array<string,array<string,string>> $entries
     * @return void
     */
    private static function collectReferencedAttachmentEntriesFromAnchors(string $content, array &$entries): void {
        if (!preg_match_all('/<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $content, $matches, PREG_SET_ORDER)) {
            return;
        }

        foreach ($matches as $match) {
            $url = isset($match[1]) ? (string) $match[1] : '';
            $resolved = self::resolveReferencedLocalFilePathFromUrl($url);
            if ($resolved === null) {
                continue;
            }

            $label = self::extractReferencedAttachmentLabel(isset($match[2]) ? (string) $match[2] : '');
            if ($label !== '') {
                $resolved['display_name'] = $label;
            }

            $key = $resolved['file_path'] !== '' ? $resolved['file_path'] : self::brokenReferenceKey($resolved['file_url']);
            $entries[$key] = $resolved;
        }
    }

    /**
     * @param string $content
     * @param array<string,array<string,string>> $entries
     * @return void
     */
    private static function collectFallbackReferencedAttachmentEntries(string $content, array &$entries): void {
        if (!empty($entries) || !preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $content, $matches)) {
            return;
        }

        $urls = isset($matches[1]) && is_array($matches[1]) ? $matches[1] : [];
        foreach ($urls as $url) {
            $resolved = self::resolveReferencedLocalFilePathFromUrl((string) $url);
            if ($resolved !== null) {
                $key = $resolved['file_path'] !== '' ? $resolved['file_path'] : self::brokenReferenceKey($resolved['file_url']);
                $entries[$key] = $resolved;
            }
        }
    }

    /**
     * @param string $labelHtml
     * @return string
     */
    private static function extractReferencedAttachmentLabel(string $labelHtml): string {
        return trim(wp_strip_all_tags(html_entity_decode($labelHtml, ENT_QUOTES | ENT_HTML5, get_bloginfo('charset'))));
    }

    /**
     * @param array<string,array<string,string>> $entries
     * @return void
     */
    private static function applyReferencedAttachmentDisplayNames(array &$entries): void {
        foreach ($entries as $key => $entry) {
            if (empty($entry['display_name'])) {
                $entries[$key]['display_name'] = basename($entry['file_path'] !== '' ? $entry['file_path'] : $entry['file_url']);
            }
        }
    }

    /**
     * A deduplication key made from a fixed prefix and a hexadecimal digest.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     */
    private static function brokenReferenceKey(string $url): string {
        return 'broken:' . hash('sha256', $url);
    }

    private static function normalizeReferencedUrl(string $url): string {
        $normalizedUrl = explode('#', $url, 2)[0];
        return explode('?', $normalizedUrl, 2)[0];
    }

    /** The checked file path for a link (inside uploads, an allowed type), or null. */
    private static function resolveUploadsPathFromUrl(string $normalizedUrl, string $baseUrl, string $baseDir): ?string {
        $filePath = self::confineToUploads($normalizedUrl, $baseUrl, $baseDir);
        return $filePath !== null && self::isAcceptableReferencedPath($filePath) ? $filePath : null;
    }

    /**
     * The real path a link points to inside uploads (or would, for a missing
     * file), or null: never a symlink out, a dot or private path, or anything
     * outside uploads. This check is what makes a path from a link safe to
     * open, so it ends the taint for file access.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function confineToUploads(string $normalizedUrl, string $baseUrl, string $baseDir): ?string {
        $relativePath = self::extractSafeRelativeUploadPath($normalizedUrl, $baseUrl);
        $realBase = realpath($baseDir);
        $filePath = null;
        if ($relativePath !== null && $realBase !== false) {
            $candidate = $baseDir . DIRECTORY_SEPARATOR . $relativePath;
            $filePath = realpath($candidate) ?: self::resolveMissingFilePath($candidate);
        }
        $prefix = $realBase !== false ? rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
        return $filePath !== null && str_starts_with($filePath, $prefix) && !self::isPrivatePath($filePath, $prefix)
            ? $filePath
            : null;
    }

    /** The decoded path below the uploads URL, or null for anything that is not a plain path there. */
    private static function extractSafeRelativeUploadPath(string $normalizedUrl, string $baseUrl): ?string {
        $urlPrefix = rtrim($baseUrl, '/') . '/';
        $relativePath = str_starts_with($normalizedUrl, $urlPrefix)
            ? rawurldecode(substr($normalizedUrl, strlen($urlPrefix)))
            : null;
        $unsafe = $relativePath === null || str_contains($relativePath, "\0") || str_contains($relativePath, '\\')
            || preg_match('#(^|/)(private|\.[^/]*)(/|$)#i', $relativePath) === 1;
        return $unsafe ? null : $relativePath;
    }

    /** An existing file of an allowed type, or a missing file with an allowed extension. */
    private static function isAcceptableReferencedPath(string $filePath): bool {
        if (is_file($filePath)) {
            return self::isSupportedReferencedFilePath($filePath);
        }
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        return !file_exists($filePath) && isset(self::ALLOWED_MIME_TYPES[$extension]);
    }

    private static function resolveMissingFilePath(string $candidate): ?string {
        if (is_link($candidate) || file_exists($candidate)) {
            return null;
        }
        $suffix = [basename($candidate)];
        $ancestor = dirname($candidate);
        while (!is_dir($ancestor)) {
            if (file_exists($ancestor) || is_link($ancestor) || dirname($ancestor) === $ancestor) {
                return null;
            }
            $suffix[] = basename($ancestor);
            $ancestor = dirname($ancestor);
        }
        $realAncestor = realpath($ancestor);
        return $realAncestor !== false
            ? $realAncestor . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($suffix))
            : null;
    }

    /**
     * The real path of an existing file inside uploads, or null for symlinks,
     * dot or private paths and anything that resolves outside uploads.
     */
    public static function resolveSafeUploadFile(string $path): ?string {
        $uploads = wp_get_upload_dir();
        $realBase = realpath((string) ($uploads['basedir'] ?? ''));
        $realPath = realpath($path);
        if ($realBase === false || $realPath === false || is_link($path) || !is_file($realPath)) {
            return null;
        }
        $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($realPath, $prefix) && !self::isPrivatePath($realPath, $prefix) ? $realPath : null;
    }

    private static function isPrivatePath(string $filePath, string $prefix): bool {
        $relative = wp_normalize_path(substr($filePath, strlen($prefix)));
        if (preg_match('#(^|/)(private|\.[^/]+)(/|$)#i', $relative)) {
            return true;
        }
        // Also reject aliases that resolve into the private directory.
        $privatePath = realpath($prefix . 'private');
        return $privatePath !== false
            && str_starts_with($filePath, rtrim($privatePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    /** The file's content type (finfo) matches one of the allowed document and image types. */
    public static function hasAllowedFileType(string $filePath): bool {
        return self::isSupportedReferencedFilePath($filePath);
    }

    private static function isSupportedReferencedFilePath(string $filePath): bool {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!is_readable($filePath) || !isset(self::ALLOWED_MIME_TYPES[$extension]) || !class_exists(\finfo::class)) {
            return false;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($filePath);
        return in_array($mime, self::ALLOWED_MIME_TYPES[$extension], true);
    }
}
