<?php
declare(strict_types=1);

use Geweb\AISearch\{AdminPreloadProgress, ChatMeilisearchService, ConversationManager, FrontendAiAccess, FrontendSearchResultExcerptBuilder, GeminiModelRules, GuestRateLimiter, ReferencedAttachmentResolver, SimpleFileListSupport, SourcePostAccess, SourceReferenceAjaxController, ManagedSourceReferenceResolver, WorkspaceMembershipService, WorkspacePageAccessController, WorkspacePageRequestHelper, XlsxMarkdownExtractor};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

/**
 * Regression tests for the findings of the November 2026 security audit.
 */
final class AuditHardeningTest extends TestCase {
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
        $GLOBALS['security_hidden_types'] = [];
        $GLOBALS['avpvh_test_options'] = [];
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        $_POST = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
    }

    /** H1: REST, the editor and list tables ask for *_page caps. */
    public function testPageMetaCapsGetTheWorkspaceCheck(): void {
        $access = new WorkspacePageAccessController();
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['edit_pages'], 'edit_page', 1, [123]));
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['delete_pages'], 'delete_page', 1, [123]));
        self::assertSame(['read'], $access->filterPageCapabilities(['read'], 'read_page', 1, [123]));
        $GLOBALS['security_post_meta'][123]['workspace_id'] = 'c';
        self::assertSame(['do_not_allow'], $access->filterPageCapabilities(['read'], 'read_page', 1, [123]));
        self::assertSame(['edit_others_posts'], $access->filterPageCapabilities(['edit_others_posts'], 'edit_others_posts', 1, [123]));
    }

    /** H2/M3: the full frontend needs a login, or guest access switched on. */
    public function testFrontendNeedsLoginOrGuestAccess(): void {
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        self::assertTrue(FrontendAiAccess::currentVisitorCanUseFrontend());
        $GLOBALS['security_user'] = 0;
        self::assertFalse(FrontendAiAccess::currentVisitorCanUseFrontend());
    }

    /** H2: no raw content from password-protected or unreadable posts. */
    public function testSearchExcerptsHideProtectedContent(): void {
        $post = $GLOBALS['security_posts'][123];
        $post->post_content = 'Secret board minutes';
        $GLOBALS['security_post_meta'][123]['workspace_id'] = '';
        self::assertStringContainsString('Secret board minutes', FrontendSearchResultExcerptBuilder::build(123));
        $post->post_password = 'hunter2';
        self::assertStringNotContainsString('Secret', FrontendSearchResultExcerptBuilder::build(123));
        $post->post_password = '';
        $GLOBALS['security_post_meta'][123]['workspace_id'] = 'c';
        self::assertStringNotContainsString('Secret', FrontendSearchResultExcerptBuilder::build(123));
    }

    /** M8: post types that are not publicly viewable are never sources. */
    public function testNonViewablePostTypesAreNotSources(): void {
        $GLOBALS['security_post_meta'][123]['workspace_id'] = '';
        self::assertTrue(SourcePostAccess::currentUserCanRead(123));
        $GLOBALS['security_hidden_types'] = ['page'];
        self::assertFalse(SourcePostAccess::currentUserCanRead(123));
    }

    /** H5: only regular files inside uploads, never through symlinks or private paths. */
    public function testSafeUploadFileRejectsSymlinksPrivateAndOutside(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'];
        @mkdir($dir . '/private', 0777, true);
        file_put_contents($dir . '/ok.pdf', '%PDF-1.4');
        file_put_contents($dir . '/private/no.pdf', '%PDF-1.4');
        file_put_contents(dirname($dir) . '/outside.pdf', '%PDF-1.4');
        if (!is_link($dir . '/link.pdf')) {
            symlink($dir . '/ok.pdf', $dir . '/link.pdf');
        }
        self::assertSame(realpath($dir . '/ok.pdf'), ReferencedAttachmentResolver::resolveSafeUploadFile($dir . '/ok.pdf'));
        self::assertNull(ReferencedAttachmentResolver::resolveSafeUploadFile($dir . '/link.pdf'));
        self::assertNull(ReferencedAttachmentResolver::resolveSafeUploadFile($dir . '/private/no.pdf'));
        self::assertNull(ReferencedAttachmentResolver::resolveSafeUploadFile($dir . '/../outside.pdf'));
        self::assertNull(ReferencedAttachmentResolver::resolveSafeUploadFile($dir . '/missing.pdf'));
    }

    /** H6: the Meilisearch URL receives bearer keys, so only a plain http(s) URL. */
    public function testMeilisearchUrlMustBePlainHttp(): void {
        self::assertSame('http://meilisearch:7700', ChatMeilisearchService::validateUrl('http://meilisearch:7700/'));
        foreach (['file:///etc/passwd', 'gopher://x', 'http://user:pw@host', 'https://host/?a=1', 'https://host/#f', 'nohost'] as $url) {
            try {
                ChatMeilisearchService::validateUrl($url);
                self::fail('Accepted ' . $url);
            } catch (RuntimeException $error) {
                self::assertStringContainsString('plain http(s)', $error->getMessage());
            }
        }
    }

    /** H7: a blocked IP does not spend the site-wide budget. */
    public function testBlockedIpDoesNotDrainSiteBudget(): void {
        for ($index = 0; $index < 120; $index++) {
            GuestRateLimiter::enforce('geweb_search');
        }
        try {
            GuestRateLimiter::enforce('geweb_search');
            self::fail('The 121st request in a minute should be refused.');
        } catch (RuntimeException $error) {
            self::assertSame(429, $error->getCode());
        }
        $bucket = (int) floor(time() / DAY_IN_SECONDS);
        $siteOption = '_transient_geweb_aisearch_guest_rate_' . hash('sha256', 'site_requests:' . $bucket);
        self::assertSame(120, (int) get_option($siteOption));
    }

    /** H7: signed-in users other than administrators are rate limited too. */
    public function testSignedInUsersHaveChatLimits(): void {
        for ($index = 0; $index < 5; $index++) {
            GuestRateLimiter::enforceForUser(1);
        }
        try {
            GuestRateLimiter::enforceForUser(1);
            self::fail('The sixth chat in a minute should be refused.');
        } catch (RuntimeException $error) {
            self::assertSame(429, $error->getCode());
        }
        $GLOBALS['security_caps'][2]['manage_options'] = true;
        for ($index = 0; $index < 10; $index++) {
            GuestRateLimiter::enforceForUser(2);
        }
        GuestRateLimiter::enforceForUser(0);
        self::assertTrue(true);
    }

    /** M1: the page workspace meta is protected and administrator-only. */
    public function testWorkspaceMetaIsProtected(): void {
        self::assertTrue(WorkspaceMembershipService::filterProtectedMeta(false, 'workspace_id', 'post'));
        self::assertFalse(WorkspaceMembershipService::filterProtectedMeta(false, 'workspace_id', 'user'));
        self::assertFalse(WorkspaceMembershipService::filterProtectedMeta(false, 'other', 'post'));
        self::assertFalse(WorkspaceMembershipService::authorizeWorkspaceMetaChange(true, 'workspace_id', 123, 1));
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        self::assertTrue(WorkspaceMembershipService::authorizeWorkspaceMetaChange(false, 'workspace_id', 123, 1));
        self::assertFalse(WorkspaceMembershipService::authorizeWorkspaceMetaChange(true, 'workspace_id', 123, 0));
    }

    /** M5: model ids are placed in URL paths. */
    public function testModelNamesCannotInjectPaths(): void {
        GeminiModelRules::assertValidModelName('gemini-3.7-flash');
        foreach (['../files', 'models/x', 'x?key=1', 'x:generateContent', '', 'a..b'] as $model) {
            try {
                GeminiModelRules::assertValidModelName($model);
                self::fail('Accepted ' . $model);
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid Gemini model name.', $error->getMessage());
            }
        }
    }

    /** M6: stored sources and meta are bounded and plain. */
    public function testStoredStructuresAreSanitizedAndBounded(): void {
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => ['h' => 'too deep']]]]]]]];
        $clean = ConversationManager::sanitizeStoredStructure([
            'title' => '<script>x</script>Report',
            'bad key!' => 'kept',
            '!!!' => 'dropped',
            'count' => 3,
            'object' => new stdClass(),
            'long' => str_repeat('a', 30000),
            'deep' => $deep,
            'list' => range(1, 150),
        ]);
        self::assertSame('xReport', $clean['title']);
        self::assertSame('kept', $clean['badkey']);
        self::assertArrayNotHasKey('', $clean);
        self::assertSame(3, $clean['count']);
        self::assertArrayNotHasKey('object', $clean);
        self::assertSame(20000, strlen($clean['long']));
        self::assertCount(100, $clean['list']);
        self::assertSame([], $clean['deep']['a']['b']['c']['d']['e']);
    }

    /** M7: one request may resolve at most 50 references. */
    public function testSourceReferenceBatchesAreCapped(): void {
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        $_POST['urls'] = array_map(static fn(int $n): string => 'https://elsewhere.test/' . $n, range(1, 80));
        $resolver = new class extends ManagedSourceReferenceResolver {
            public int $calls = 0;
            public function resolve(string $url): array { $this->calls++; return []; }
        };
        try {
            (new SourceReferenceAjaxController($resolver))->ajaxResolveSourceReferences();
        } catch (RuntimeException $done) {
            self::assertSame('JSON success', $done->getMessage());
        }
        self::assertSame(50, $resolver->calls);
    }

    /** L1: other plugins' option values never instantiate objects. */
    public function testSafeUnserializeRefusesObjects(): void {
        self::assertSame(['a' => 1], SimpleFileListSupport::safeUnserialize(serialize(['a' => 1])));
        self::assertInstanceOf(__PHP_Incomplete_Class::class, SimpleFileListSupport::safeUnserialize(serialize(new ArrayObject())));
        self::assertSame('plain', SimpleFileListSupport::safeUnserialize('plain'));
        self::assertSame(5, SimpleFileListSupport::safeUnserialize(5));
    }

    /** L6: progress jobs need a UUID and belong to the admin who started them. */
    public function testPreloadProgressIsOwnedByItsAdmin(): void {
        $jobId = '5d0f3a8e-4b1c-4d2e-9f3a-1b2c3d4e5f60';
        set_transient('geweb_admin_preload_' . $jobId, ['user_id' => 1, 'steps' => []], 60);
        self::assertIsArray(AdminPreloadProgress::get($jobId));
        $GLOBALS['security_user'] = 2;
        self::assertNull(AdminPreloadProgress::get($jobId));
        self::assertNull(AdminPreloadProgress::get('../../etc'));
    }

    /** L7: a non-string status is refused instead of raising a TypeError. */
    public function testPageStatusAcceptsOnlyStrings(): void {
        $helper = new WorkspacePageRequestHelper();
        self::assertFalse($helper->validatePageStatus(['publish']));
        self::assertTrue($helper->validatePageStatus(null));
        self::assertTrue($helper->validatePageStatus('draft'));
    }

    /** Spreadsheets without ZipArchive: PharData listing and reading stay bounded. */
    public function testPharSpreadsheetPathListsAndReadsWithinLimits(): void {
        $path = sys_get_temp_dir() . '/phar-sheet-' . bin2hex(random_bytes(5)) . '.xlsx';
        $archive = new PharData($path, 0, null, Phar::ZIP);
        $archive->addFromString('xl/workbook.xml', '<workbook/>');
        $archive->addFromString('xl/worksheets/sheet1.xml', '<worksheet/>');
        unset($archive);
        $extractor = new XlsxMarkdownExtractor();

        $entries = (new ReflectionMethod($extractor, 'listPharArchiveEntries'))->invoke($extractor, $path);
        sort($entries);
        self::assertSame(['xl/workbook.xml', 'xl/worksheets/sheet1.xml'], $entries);
        self::assertSame('<workbook/>', (new ReflectionMethod($extractor, 'readPharArchiveEntry'))->invoke($extractor, $path, 'xl/workbook.xml'));

        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        (new ReflectionMethod($extractor, 'readArchiveEntry'))->invoke($extractor, $path, '../etc/passwd');
    }

    public function testBrokenArchivesFailCleanly(): void {
        $path = sys_get_temp_dir() . '/not-a-zip-' . bin2hex(random_bytes(5)) . '.xlsx';
        file_put_contents($path, 'not a zip');
        $this->expectException(Geweb\AISearch\XlsxMarkdownExtractionException::class);
        (new ReflectionMethod(XlsxMarkdownExtractor::class, 'openPharArchive'))->invoke(new XlsxMarkdownExtractor(), $path);
    }
}
