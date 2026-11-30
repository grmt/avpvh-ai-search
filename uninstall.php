<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/classes/Core/Encryption.php';
require_once __DIR__ . '/classes/Core/StoreSiteBinding.php';
require_once __DIR__ . '/classes/Providers/GeminiResourceName.php';
require_once __DIR__ . '/classes/Core/UninstallCleanup.php';

\Geweb\AISearch\UninstallCleanup::run();
