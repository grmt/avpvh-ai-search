<?php
declare(strict_types=1);

use Geweb\AISearch\{Encryption, GuestRateLimiter, ManagedSourceReferenceResolver, MarkdownCacheStore, MarkdownContextReconstructor, ReferencedAttachmentResolver, SourcePostAccess, SourceReferenceAjaxController, UninstallCleanup, UserScope, UserScopeGuestCookie, WorkspacePageAccessController, WorkspacePageRequestHelper, WorkspacePageRestController, XlsxMarkdownExtractor};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

final class SecurityRegressionTest extends TestCase {
    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true, 'edit_pages' => true]];
        $GLOBALS['security_posts'] = [123 => new WP_Post()];
        $GLOBALS['security_posts'][123]->ID = 123;
        $GLOBALS['security_post_meta'] = [123 => ['workspace_id' => 'b']];
        $GLOBALS['security_user_meta'] = [1 => ['geweb_ai_workspace_memberships' => [
            ['workspace_id' => 'a', 'role' => 'editor'],
            ['workspace_id' => 'b', 'role' => 'member'],
        ]]];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['avpvh_test_options'] = [];
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        $_COOKIE = [];
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY');
    }

    protected function tearDown(): void {
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY');
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
    }

    public function testReferencedFilesRejectTraversalPrivateAliasesAndWrongMime(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        @mkdir($dir . '/private', 0777, true);
        file_put_contents($dir . '/public-report.pdf', '%PDF-1.4 safe document');
        file_put_contents($dir . '/private/chat.txt', 'private chat');
        file_put_contents($dir . '/wrong.pdf', '<?php echo "secret";');
        file_put_contents(dirname($dir) . '/secret.txt', 'outside secret');
        if (!is_link($dir . '/outside.txt')) { symlink(dirname($dir) . '/secret.txt', $dir . '/outside.txt'); }
        if (!is_link($dir . '/chat-alias.txt')) { symlink($dir . '/private/chat.txt', $dir . '/chat-alias.txt'); }
        $base = 'https://example.test/wp-content/uploads/';
        foreach (['../secret.txt', '%2e%2e/secret.txt', 'private/chat.txt', 'chat-alias.txt', 'outside.txt', 'wrong.pdf', '../uploads-other/test.txt'] as $path) {
            self::assertNull(ReferencedAttachmentResolver::resolveReferencedLocalFilePathFromUrl($base . $path), $path);
        }
        self::assertNotNull(ReferencedAttachmentResolver::resolveReferencedLocalFilePathFromUrl($base . 'public-report.pdf?x=1'));
        self::assertNull(ReferencedAttachmentResolver::resolveReferencedLocalFilePathFromUrl(rtrim($base, '/') . '-other/report.pdf'));
    }

    public function testMissingReferencesRemainVisibleWithoutUploadPaths(): void {
        $base = 'https://example.test/wp-content/uploads/';
        $GLOBALS['security_posts'][123]->post_content = '<a href="' . $base . 'not-created/report.pdf">Missing report</a>'
            . '<a href="' . $base . 'not-created/second.txt">Missing text</a>';
        $references = ReferencedAttachmentResolver::getReferencedAttachmentEntriesForPost(123);
        self::assertCount(2, $references);
        foreach ($references as $reference) {
            self::assertSame('1', $reference['broken_reference']);
            self::assertSame('', $reference['file_path']);
        }
        self::assertSame('Missing report', $references[0]['display_name']);
        $manager = (new ReflectionClass(Geweb\AISearch\PostIndexManager::class))->newInstanceWithoutConstructor();
        self::assertSame([], (new ReflectionMethod($manager, 'getReferencedAttachmentPaths'))->invoke($manager, 123));
        self::assertCount(2, (new Geweb\AISearch\SimpleFileListSupport())->expandSimpleFileListReferences($references));
    }

    public function testMissingReferencesCannotEscapeThroughSymlinkedParents(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        $outside = dirname($dir) . '/outside-directory';
        @mkdir($outside, 0777, true);
        @mkdir($dir . '/private', 0777, true);
        if (!is_link($dir . '/outside-directory')) { symlink($outside, $dir . '/outside-directory'); }
        if (!is_link($dir . '/private-alias')) { symlink($dir . '/private', $dir . '/private-alias'); }
        if (!is_link($dir . '/dangling.txt')) { symlink($outside . '/absent.txt', $dir . '/dangling.txt'); }
        foreach (['outside-directory/missing.txt', 'private-alias/missing.txt', 'dangling.txt', 'absent.php', 'private/absent.txt'] as $path) {
            self::assertNull(ReferencedAttachmentResolver::resolveReferencedLocalFilePathFromUrl('https://example.test/wp-content/uploads/' . $path), $path);
        }
    }

    public function testAttachmentDisplayNamesPreservePathsAndDeduplication(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        file_put_contents($dir . '/display-name.txt', 'A public document');
        $base = 'https://example.test/wp-content/uploads/';
        $file = $base . 'display-name.txt';
        $missing = $base . 'missing-display-name.pdf';
        $manager = (new ReflectionClass(Geweb\AISearch\PostIndexManager::class))->newInstanceWithoutConstructor();
        $paths = new ReflectionMethod($manager, 'getReferencedAttachmentPaths');
        foreach (['<a href="%s"></a>', '<link href="%s">'] as $link) {
            $GLOBALS['security_posts'][123]->post_content = sprintf($link, $file)
                . sprintf($link, $file . '?download=1') . sprintf($link, $missing);
            $references = ReferencedAttachmentResolver::getReferencedAttachmentEntriesForPost(123);
            self::assertCount(2, $references);
            self::assertSame(realpath($dir . '/display-name.txt'), $references[0]['file_path']);
            self::assertSame($file, $references[0]['file_url']);
            self::assertSame('display-name.txt', $references[0]['display_name']);
            self::assertSame('', $references[1]['file_path']);
            self::assertSame($missing, $references[1]['file_url']);
            self::assertSame('missing-display-name.pdf', $references[1]['display_name']);
            self::assertSame([realpath($dir . '/display-name.txt')], $paths->invoke($manager, 123));
        }
        $GLOBALS['security_posts'][123]->post_content = '<a href="' . $file . '">Public document</a>';
        self::assertSame('Public document', ReferencedAttachmentResolver::getReferencedAttachmentEntriesForPost(123)[0]['display_name']);
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testOverviewPathsRequirePublicUploadsOrRegisteredSharedChats(): void {
        $GLOBALS['avpvh_test_uploads_dir'] .= '/overview-boundary-' . bin2hex(random_bytes(5));
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        $root = $dir . '/private/scans/chats';
        @mkdir($root, 0777, true);
        file_put_contents($dir . '/overview-public.txt', 'Public document');
        file_put_contents($root . '/shared.md', 'Shared chat');
        file_put_contents($root . '/private.md', 'Private chat');
        $outside = dirname($dir) . '/outside-overview.txt';
        file_put_contents($outside, 'Outside secret');
        if (!is_link($root . '/outside.md')) {
            symlink($outside, $root . '/outside.md');
        }
        file_put_contents($root . '/manifest.json', json_encode(['files' => [
            ['path' => 'shared.md', 'visibility' => 'internal'],
            ['path' => 'private.md', 'visibility' => 'private'],
            ['path' => 'outside.md', 'visibility' => 'internal'],
        ]]));
        $manager = (new ReflectionClass(Geweb\AISearch\ReferencedDocumentManager::class))->newInstanceWithoutConstructor();
        $resolve = new ReflectionMethod($manager, 'resolveExistingOverviewFilePath');
        self::assertSame(realpath($dir . '/overview-public.txt'), $resolve->invoke($manager, ['file_path' => $dir . '/overview-public.txt']));
        foreach ([$outside, $root . '/private.md', $dir . '/absent.txt', 'php://filter/resource=' . $outside] as $path) {
            self::assertSame('', $resolve->invoke($manager, ['file_path' => $path]));
        }
        self::assertSame(realpath($root . '/shared.md'), $resolve->invoke($manager, ['file_path' => $root . '/shared.md', 'managed_by_chat_library' => true]));
        foreach ([$root . '/private.md', $outside, $dir . '/overview-public.txt', $root . '/outside.md'] as $path) {
            self::assertSame('', $resolve->invoke($manager, ['file_path' => $path, 'managed_by_chat_library' => true]));
        }
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testEmailAttachmentsRejectMalformedMimeHeaders(): void {
        require_once __DIR__ . '/fixtures/AttachmentMime.php';
        file_put_contents($GLOBALS['avpvh_test_uploads_dir'] . '/mime-header.txt', 'Public text');
        $reference = [['title' => 'Public text', 'url' => 'https://example.test/wp-content/uploads/mime-header.txt', 'text' => '']];
        foreach (['text/plain', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] as $mime) {
            $GLOBALS['test_attachment_mime'] = $mime;
            $email = Geweb\AISearch\LetterEmailBuilder::build('Public text', '# Public text', $reference);
            self::assertStringContainsString('Content-Type: ' . $mime . '; name="mime-header.txt"', $email);
        }
        foreach (['', "text/plain\r\nX-Injected: yes", 'text/<script>', 'text/"plain', "text/plain\n"] as $mime) {
            $GLOBALS['test_attachment_mime'] = $mime;
            $email = Geweb\AISearch\LetterEmailBuilder::build('Public text', '# Public text', $reference);
            self::assertStringContainsString('Content-Type: application/octet-stream; name="mime-header.txt"', $email);
            self::assertStringNotContainsString('X-Injected: yes', $email);
        }
    }

    public function testBrokenOverviewNeverInspectsAnEmptyFilePath(): void {
        $store = $this->createMock(Geweb\AISearch\DocumentStore::class);
        $store->expects(self::never())->method('resolveMimeType');
        $builder = new Geweb\AISearch\ReferencedDocumentOverviewBuilder($store);
        $item = (new ReflectionMethod($builder, 'buildOverviewEntry'))->invoke(
            $builder, 'broken-hash', '', 'https://example.test/wp-content/uploads/missing.pdf', 'Missing report', null, false, true
        );
        self::assertSame('Referenced on site, but file is missing', $item['status']);
        self::assertSame('missing.pdf', $item['display_name']);
        self::assertSame('', $item['file_path']);
    }

    public function testSourceAccessRejectsDraftPasswordAndForeignWorkspace(): void {
        self::assertTrue(SourcePostAccess::currentUserCanRead(123));
        $GLOBALS['security_posts'][123]->post_status = 'draft';
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
        $GLOBALS['security_posts'][123]->post_status = 'publish';
        $GLOBALS['security_posts'][123]->post_password = 'password';
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
        $GLOBALS['security_posts'][123]->post_password = '';
        $GLOBALS['security_post_meta'][123]['workspace_id'] = 'foreign';
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
        self::assertSame([], (new ManagedSourceReferenceResolver())->resolve('https://example.test/?p=123'));
        $cache = $this->createMock(MarkdownCacheStore::class);
        $cache->expects(self::never())->method('getMarkdown');
        self::assertSame('', (new MarkdownContextReconstructor($cache))->reconstructForUrl('123.md', 'some private table'));
    }

    public function testGuestsCannotReadAnySource(): void {
        $GLOBALS['security_user'] = 0;
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
        $GLOBALS['security_post_meta'][123]['workspace_id'] = '';
        $GLOBALS['avpvh_test_options']['geweb_aisearch_allow_guests'] = '1';
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
    }

    public function testInheritedAttachmentsFollowParentVisibility(): void {
        $attachment = new WP_Post();
        $attachment->ID = 456;
        $attachment->post_type = 'attachment';
        $attachment->post_status = 'inherit';
        $attachment->post_parent = 123;
        $GLOBALS['security_posts'][456] = $attachment;
        self::assertTrue(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_posts'][123]->post_status = 'draft';
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_posts'][123]->post_status = 'publish';
        $GLOBALS['security_posts'][123]->post_password = 'secret';
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_posts'][123]->post_password = '';
        $GLOBALS['security_post_meta'][123]['workspace_id'] = 'foreign';
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_posts'][456]->post_parent = 999;
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
    }

    public function testOrphanAttachmentsAndParentCycles(): void {
        $attachment = new WP_Post();
        $attachment->ID = 456;
        $attachment->post_type = 'attachment';
        $attachment->post_status = 'inherit';
        $GLOBALS['security_posts'][456] = $attachment;
        self::assertTrue(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_caps'][1]['read_post'] = false;
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_caps'][1]['read_post'] = true;
        $attachment->post_parent = 456;
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $attachment->post_parent = 0;
        self::assertTrue(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_post_meta'][123]['workspace_id'] = 'c';
        $attachment->post_parent = 123;
        self::assertFalse(SourcePostAccess::currentUserCanRead(456));
        $GLOBALS['security_post_meta'][123]['workspace_id'] = '';
        self::assertTrue(SourcePostAccess::currentUserCanRead(456));
    }

    public function testVisitorsRejectedByBothSourceAjaxEndpoints(): void {
        $GLOBALS['security_user'] = 0;
        $controller = new SourceReferenceAjaxController(new ManagedSourceReferenceResolver());
        foreach (['ajaxResolveSourceReferences', 'ajaxReconstructSourceContexts'] as $method) {
            try {
                $controller->$method();
                self::fail('Disabled frontend request should be rejected.');
            } catch (RuntimeException $error) {
                self::assertSame(403, $error->getCode());
            }
        }
    }

    public function testWorkspaceMemberCannotEditDeleteOrCreatePages(): void {
        $access = new WorkspacePageAccessController();
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['edit_pages'], 'edit_post', 1, [123]));
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['delete_pages'], 'delete_post', 1, [123]));
        self::assertSame(['read'], $access->filterPageCapabilities(['read'], 'read_post', 1, [123]));
        $GLOBALS['security_user_meta'][1]['geweb_ai_workspace_memberships'] = [['workspace_id' => 'b', 'role' => 'member']];
        self::assertFalse($access->canUserCreateWorkspacePages(1));
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['read'], 'read_post', 0, [123]));
    }

    public function testWorkspaceUpdateKeepsWorkspaceAndRejectsForeignParent(): void {
        $controller = new WorkspacePageRestController(new WorkspacePageAccessController());
        $response = $controller->updatePage(new WP_REST_Request(['id' => 123, 'title' => 'New title']));
        self::assertSame(200, $response->status);
        self::assertSame('b', get_post_meta(123, 'workspace_id', true));
        $GLOBALS['security_posts'][456] = new WP_Post();
        $GLOBALS['security_post_meta'][456]['workspace_id'] = 'a';
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $GLOBALS['security_caps'][1]['edit_post'] = true;
        self::assertSame(403, $controller->updatePage(new WP_REST_Request(['id' => 123, 'parent' => 456]))->status);
    }

    public function testPublishingRequiresWordPressPublishCapability(): void {
        $helper = new WorkspacePageRequestHelper();
        self::assertTrue($helper->validatePageStatus('draft'));
        self::assertFalse($helper->validatePageStatus('publish'));
        self::assertFalse($helper->validatePageStatus('private'));
        $GLOBALS['security_caps'][1]['publish_pages'] = true;
        self::assertTrue($helper->validatePageStatus('publish'));
    }

    public function testGuestCookieCannotBeInventedTamperedOrReplayedAfterExpiry(): void {
        $_COOKIE['scope'] = 'attacker_chosen_scope';
        $scope = UserScopeGuestCookie::resolve('scope', 3600);
        self::assertNotSame('attacker_chosen_scope', $scope);
        $signed = $_COOKIE['scope'];
        $parts = explode('.', $signed);
        self::assertSame(64, strlen($parts[2]));
        self::assertSame(hash_hmac('sha256', 'scope:' . $parts[0] . '.' . $parts[1], wp_salt('auth')), $parts[2]);
        self::assertSame($scope, UserScopeGuestCookie::resolve('scope', 3600));
        $_COOKIE['scope'] = '0' . substr($signed, 1);
        if ($_COOKIE['scope'] === $signed) { $_COOKIE['scope'][0] = '1'; }
        self::assertNotSame($scope, UserScopeGuestCookie::resolve('scope', 3600));
        $payload = $scope . '.' . (time() - 10);
        $_COOKIE['scope'] = $payload . '.' . hash_hmac('sha256', 'scope:' . $payload, wp_salt('auth'));
        self::assertNotSame($scope, UserScopeGuestCookie::resolve('scope', 3600));
    }

    public function testGuestStorageExpiresWithoutCreatingPermanentOptions(): void {
        $GLOBALS['security_user'] = 0;
        UserScope::updateUserScopedOption('geweb_aisearch_conversations', ['chat' => 'hello']);
        self::assertSame(['chat' => 'hello'], UserScope::getUserScopedOption('geweb_aisearch_conversations'));
        self::assertSame([], $GLOBALS['avpvh_test_options']);
        $key = UserScope::getUserScopedOptionName('geweb_aisearch_conversations');
        $GLOBALS['security_transients'][$key]['expires'] = time() - 1;
        self::assertSame([], UserScope::getUserScopedOption('geweb_aisearch_conversations', []));
    }

    public function testExternalEncryptionKeyDoesNotCreateDatabaseKey(): void {
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY=' . base64_encode(random_bytes(32)));
        $encrypted = Encryption::encrypt('token');
        self::assertSame('token', Encryption::decrypt($encrypted));
        self::assertFalse(get_option('geweb_aisearch_encryption_key'));
        self::assertSame('', Encryption::decrypt(base64_encode('short')));
        putenv('GEWEB_AISEARCH_ENCRYPTION_KEY=invalid');
        $this->expectException(RuntimeException::class);
        Encryption::encrypt('token');
    }

    public function testDocumentAiTokenCacheEncryptsAndRefreshesLegacyTokens(): void {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        update_option('geweb_aisearch_document_ai_service_account_json_encrypted', Encryption::encrypt(json_encode([
            'client_email' => 'test@example.test', 'private_key' => $privateKey,
        ])));
        $service = new Geweb\AISearch\DocumentAiOcrService();
        $method = new ReflectionMethod($service, 'getAccessToken');
        self::assertSame('issued-access-token', $method->invoke($service));
        $cached = get_transient('geweb_aisearch_document_ai_access_token');
        self::assertNotSame('issued-access-token', $cached['encrypted']);
        self::assertSame('issued-access-token', Encryption::decrypt($cached['encrypted']));
        self::assertSame('issued-access-token', $method->invoke($service));
        self::assertCount(1, $GLOBALS['security_http']);
        set_transient('geweb_aisearch_document_ai_access_token', 'old-plaintext-token', 3600);
        self::assertSame('issued-access-token', $method->invoke($service));
        self::assertCount(2, $GLOBALS['security_http']);
    }

    public function testFileApiCredentialsUseHeaders(): void {
        $client = new Geweb\AISearch\GeminiVisionClient('https://example.test/v1beta', 'https://example.test/upload', 'api-secret', 'model', []);
        (new ReflectionMethod($client, 'deletePromptFile'))->invoke($client, ['name' => 'files/test']);
        self::assertSame('https://example.test/v1beta/files/test', $GLOBALS['security_http'][0]['url']);
        self::assertSame('api-secret', $GLOBALS['security_http'][0]['args']['headers']['x-goog-api-key']);
    }

    public function testStoreResourceNamesRejectPathsAndQueryStrings(): void {
        Geweb\AISearch\GeminiResourceName::assertStoreName('fileSearchStores/valid_name-123');
        foreach (['../models', 'fileSearchStores/id?key=value', '/fileSearchStores/id', 'fileSearchStores/id/documents'] as $name) {
            try {
                Geweb\AISearch\GeminiResourceName::assertStoreName($name);
                self::fail('Invalid resource name should be rejected.');
            } catch (Geweb\AISearch\GeminiStoreClientException $error) {
                self::assertSame('Invalid Gemini store resource name.', $error->getMessage());
            }
        }
    }

    public function testUninstallDeletesWorkspaceStoresBeforeSecrets(): void {
        $GLOBALS['avpvh_test_options']['geweb_aisearch_api_key_encrypted__workspacecfg_b'] = Encryption::encrypt('api-key');
        update_option('geweb_aisearch_gemini_store__workspacecfg_b', 'fileSearchStores/test');
        update_option('geweb_aisearch_conversations__user_1', ['private chat']);
        update_option('geweb_aisearch_document_ai_service_account_json_encrypted', 'credential');
        UninstallCleanup::run();
        self::assertCount(1, $GLOBALS['security_http']);
        self::assertTrue($GLOBALS['security_http'][0]['key_present']);
        self::assertSame('api-key', $GLOBALS['security_http'][0]['args']['headers']['x-goog-api-key']);
        self::assertSame([], $GLOBALS['avpvh_test_options']);
        self::assertCount(6, array_filter($GLOBALS['wpdb']->queries, static fn(string $query): bool => str_starts_with($query, 'DROP TABLE')), 'four cache tables, key usage ledger and broker replay table');
    }

    public function testUninstallPreservationKeepsChatsAndRemovesSecrets(): void {
        update_option('geweb_aisearch_preserve_data_on_uninstall', '1');
        update_option('geweb_aisearch_api_key_encrypted__workspacecfg_b', Encryption::encrypt('api-key'));
        update_option('geweb_aisearch_conversations__user_1', ['private chat']);
        UninstallCleanup::run();
        self::assertSame(['private chat'], get_option('geweb_aisearch_conversations__user_1'));
        self::assertFalse(get_option('geweb_aisearch_api_key_encrypted__workspacecfg_b'));
        self::assertFalse(get_option('geweb_aisearch_encryption_key'));
        self::assertSame([], $GLOBALS['security_http']);
        self::assertSame([], $GLOBALS['wpdb']->queries);
    }

    public function testSpreadsheetRejectsExtremeColumnReferences(): void {
        $extractor = new XlsxMarkdownExtractor();
        $method = new ReflectionMethod($extractor, 'buildSheetMarkdown');
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        $method->invoke($extractor, 'Bomb', '<row r="1"><c r="ZZZZZZ1"><v>1</v></c></row>', []);
    }

    public function testSpreadsheetRejectsExcessiveRows(): void {
        $extractor = new XlsxMarkdownExtractor();
        $method = new ReflectionMethod($extractor, 'parseWorksheetRows');
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        $method->invoke($extractor, str_repeat('<row r="1"><c r="A1"><v>1</v></c></row>', 10001), []);
    }

    public function testSmallSpreadsheetConvertsWithoutShellCommands(): void {
        $path = sys_get_temp_dir() . '/worksheet-' . bin2hex(random_bytes(5)) . '.xlsx';
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $archive->addFromString('xl/workbook.xml', '<workbook><sheet name="Data" r:id="r1"/></workbook>');
        $archive->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/></Relationships>');
        $archive->addFromString('xl/worksheets/sheet1.xml', '<worksheet><row r="1"><c r="A1"><v>42</v></c></row></worksheet>');
        self::assertStringContainsString('| 1 | 42 |', (new XlsxMarkdownExtractor())->extract($path));
    }

    public function testSpreadsheetChecksSizeBeforeDecompression(): void {
        $path = sys_get_temp_dir() . '/worksheet-' . bin2hex(random_bytes(5)) . '.xlsx';
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $archive->addFromString('xl/workbook.xml', str_repeat('x', 10 * 1024 * 1024 + 1));
        $archive->compressFiles(Phar::GZ);
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        (new XlsxMarkdownExtractor())->extract($path);
    }

    public function testSpreadsheetBudgetAccumulatesDecompressedBytesAcrossReads(): void {
        $path = sys_get_temp_dir() . '/worksheet-' . bin2hex(random_bytes(5)) . '.xlsx';
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $contents = str_repeat('a', 1024 * 1024);
        $archive->addFromString('xl/repeated.xml', $contents);
        $archive->compressFiles(Phar::GZ);
        $extractor = new XlsxMarkdownExtractor();
        $read = new ReflectionMethod($extractor, 'readArchiveEntry');
        $bytes = new ReflectionProperty($extractor, 'readBytes');
        for ($index = 1; $index <= 20; $index++) {
            self::assertSame(strlen($contents), strlen($read->invoke($extractor, $path, 'xl/repeated.xml')));
            self::assertSame($index * strlen($contents), $bytes->getValue($extractor));
        }
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        $read->invoke($extractor, $path, 'xl/repeated.xml');
    }
}
