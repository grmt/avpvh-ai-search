<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/**
 * Resolves locally referenced attachment links from post content.
 */
class ReferencedAttachmentResolver {
    private const ALLOWED_MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'txt' => ['text/plain'], 'md' => ['text/plain', 'text/markdown'],
        'csv' => ['text/plain', 'text/csv'],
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
        if ($url === '' || $baseUrl === '' || $baseDir === '') {
            return null;
        }

        $normalizedUrl = self::normalizeReferencedUrl($url);
        $filePath = self::resolveUploadsPathFromUrl($normalizedUrl, $baseUrl, $baseDir);
        if ($filePath === null) {
            return null;
        }
        if (!is_file($filePath)) {
            // Missing links are display-only: never expose an uploadable path.
            return [
                'file_path' => '',
                'file_url' => $normalizedUrl,
                'display_name' => basename($filePath),
                'broken_reference' => '1',
            ];
        }

        return ['file_path' => $filePath, 'file_url' => $normalizedUrl];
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

            $key = $resolved['file_path'] !== '' ? $resolved['file_path'] : 'broken:' . $resolved['file_url'];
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
                $key = $resolved['file_path'] !== '' ? $resolved['file_path'] : 'broken:' . $resolved['file_url'];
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
        foreach ($entries as $filePath => $entry) {
            if (empty($entry['display_name'])) {
                $entries[$filePath]['display_name'] = basename((string) $filePath);
            }
        }
    }

    private static function normalizeReferencedUrl(string $url): string {
        $normalizedUrl = explode('#', $url, 2)[0];
        return explode('?', $normalizedUrl, 2)[0];
    }

    private static function resolveUploadsPathFromUrl(string $normalizedUrl, string $baseUrl, string $baseDir): ?string {
        $urlPrefix = rtrim($baseUrl, '/') . '/';
        if (!str_starts_with($normalizedUrl, $urlPrefix)) {
            return null;
        }

        $relativePath = rawurldecode(substr($normalizedUrl, strlen($urlPrefix)));
        if (str_contains($relativePath, "\0") || str_contains($relativePath, '\\')
            || preg_match('#(^|/)(private|\.[^/]*)(/|$)#i', $relativePath)) {
            return null;
        }

        $realBase = realpath($baseDir);
        $candidate = $baseDir . DIRECTORY_SEPARATOR . $relativePath;
        $filePath = realpath($candidate) ?: self::resolveMissingFilePath($candidate);
        if ($realBase === false || $filePath === null) {
            return null;
        }
        $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($filePath, $prefix) || self::isPrivatePath($filePath, $prefix)) {
            return null;
        }

        if (is_file($filePath)) {
            return self::isSupportedReferencedFilePath($filePath) ? $filePath : null;
        }
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        return !file_exists($filePath) && isset(self::ALLOWED_MIME_TYPES[$extension]) ? $filePath : null;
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

    private static function isSupportedReferencedFilePath(string $filePath): bool {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!is_readable($filePath) || !isset(self::ALLOWED_MIME_TYPES[$extension]) || !class_exists(\finfo::class)) {
            return false;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($filePath);
        return in_array($mime, self::ALLOWED_MIME_TYPES[$extension], true);
    }
}
