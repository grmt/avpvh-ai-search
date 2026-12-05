<?php
namespace Geweb\AISearch;

/** Supplies MIME probe results in an isolated attachment-header test. */
function mime_content_type(string $path): string {
    return $GLOBALS['test_attachment_mime'];
}
