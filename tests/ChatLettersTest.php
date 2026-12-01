<?php
declare(strict_types=1);

use Geweb\AISearch\{ChatLetterComposer, ChatLetterController, ConversationManager, ConversationSharing, LetterDocxBuilder, LetterEmailBuilder, LetterMarkdown, LetterReferenceCollector};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';

if (!function_exists('wp_insert_post')) {
    function wp_insert_post(array $post, bool $wpError = false) {
        $id = 900 + count($GLOBALS['security_inserted'] ?? []);
        $GLOBALS['security_inserted'][$id] = $post;
        foreach ((array) ($post['meta_input'] ?? []) as $key => $value) {
            $GLOBALS['security_post_meta'][$id][$key] = $value;
        }
        return $id;
    }
}
if (!function_exists('get_the_ID')) { function get_the_ID() { return $GLOBALS['security_the_id'] ?? 0; } }
if (!function_exists('in_the_loop')) { function in_the_loop(): bool { return true; } }
if (!function_exists('wp_nonce_url')) { function wp_nonce_url(string $url, $action = -1): string { return $url . '&_wpnonce=test'; } }
if (!function_exists('sanitize_file_name')) { function sanitize_file_name(string $name): string { return (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name); } }
if (!function_exists('wp_tempnam')) { function wp_tempnam(string $name = ''): string { return (string) tempnam(sys_get_temp_dir(), 'docx'); } }
if (!function_exists('wp_delete_file')) { function wp_delete_file(string $file): void { @unlink($file); } }
if (!function_exists('esc_html__')) { function esc_html__(string $text, string $domain = 'default'): string { return htmlspecialchars($text); } }
if (!function_exists('wp_generate_password')) { function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return substr(bin2hex(random_bytes($length)), 0, $length); } }
if (!function_exists('wp_generate_uuid4')) { function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; } }
if (!function_exists('update_user_meta')) { function update_user_meta(int $id, string $key, $value): void { $GLOBALS['security_user_meta'][$id][$key] = $value; } }

/**
 * Letters written from chats: Markdown, references, the page, e-mail and Word.
 */
final class ChatLettersTest extends TestCase {
    private const SOURCE_URL = 'https://example.test/wp-content/uploads/claims/verzoek.pdf';

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true], 2 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_inserted'] = [];
        $GLOBALS['security_user_meta'] = [
            1 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
            2 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
        ];
        $GLOBALS['avpvh_test_options'] = [
            'geweb_ai_workspace_definitions' => ['board' => ['workspace_id' => 'board', 'name' => 'Board']],
        ];
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
    }

    /** @return array<string,mixed> */
    private static function answer(string $text, string $chunkTitle, string $passage): array {
        return [
            'role' => 'model',
            'content' => $text,
            'sources' => [['title' => 'Verzoek', 'url' => self::SOURCE_URL]],
            'meta' => ['candidate' => ['grounding_metadata' => ['groundingChunks' => [
                ['retrievedContext' => ['title' => $chunkTitle, 'text' => $passage]],
            ]]]],
        ];
    }

    public function testMarkdownBecomesSafeHtmlAndPlainText(): void {
        $blocks = LetterMarkdown::parse("# Brief aan de curator\n\nGeachte heer,\nzie **het verzoek** [1] en [9].\n\n- eerste <b>punt</b>\n- tweede\n1. een\n\n```\nAfsluiting *groet*");
        self::assertSame('heading', $blocks[0]['type']);
        self::assertSame(['eerste <b>punt</b>', 'tweede'], $blocks[2]['items']);
        self::assertTrue($blocks[3]['ordered']);

        $html = LetterMarkdown::toHtml($blocks, 1);
        self::assertStringContainsString('<strong>het verzoek</strong> <a class="geweb-letter-cite" href="#ref-1">[1]</a>', $html);
        self::assertStringContainsString('[9]', $html);
        self::assertStringNotContainsString('#ref-9', $html);
        self::assertStringContainsString('&lt;b&gt;punt&lt;/b&gt;', $html);
        self::assertStringContainsString('<em>groet</em>', $html);

        $text = LetterMarkdown::toPlainText($blocks);
        self::assertStringContainsString("- eerste <b>punt</b>\n- tweede", $text);
        self::assertStringContainsString('1. een', $text);
    }

    public function testReferencesComeFromPassagesWithTheirDocumentLinks(): void {
        $collector = new LetterReferenceCollector(['notulen.pdf' => 'https://example.test/wp-content/uploads/notulen.pdf']);
        $references = $collector->collect([[
            'messages' => [
                ['role' => 'user', 'content' => 'Vraag'],
                self::answer('A', 'Verzoek', 'De vordering bedraagt EUR 12.000.'),
                self::answer('B', 'verzoek.pdf', 'De vordering bedraagt EUR 12.000.'),
                self::answer('C', 'notulen.pdf', 'Besluit van 3 maart.'),
                ['role' => 'model', 'content' => 'D', 'sources' => [['title' => 'Website', 'url' => 'javascript:alert(1)'], ['title' => 'Uitspraak', 'url' => 'https://example.test/uitspraak/']]],
            ],
        ]]);

        self::assertCount(3, $references);
        self::assertSame(['title' => 'Verzoek', 'url' => self::SOURCE_URL, 'text' => 'De vordering bedraagt EUR 12.000.'], $references[0]);
        self::assertSame('https://example.test/wp-content/uploads/notulen.pdf', $references[1]['url']);
        self::assertSame(['title' => 'Uitspraak', 'url' => 'https://example.test/uitspraak/', 'text' => ''], $references[2]);
    }

    public function testComposePublishesAWorkspacePageFromOwnAndSharedChats(): void {
        $GLOBALS['security_user'] = 2;
        (new ConversationManager())->saveFrontendConversation('shared-chat', [
            ['role' => 'user', 'content' => 'Hoe hoog is de vordering?'],
            self::answer('EUR 12.000', 'Verzoek', 'De vordering bedraagt EUR 12.000.'),
        ]);
        (new ConversationSharing())->setShared('shared-chat', 'board', true);
        $GLOBALS['security_user'] = 1;
        (new ConversationManager())->saveFrontendConversation('own-chat', [
            ['role' => 'user', 'content' => 'Wie is de curator?'],
            ['role' => 'model', 'content' => 'Mr. Jansen'],
        ]);

        $prompts = [];
        $result = (new ChatLetterComposer())->compose('Schrijf een brief aan de curator', [
            ['owner_id' => 0, 'conversation_id' => 'own-chat'],
            ['owner_id' => 2, 'conversation_id' => 'shared-chat', 'workspace_id' => 'board'],
            ['owner_id' => 2, 'conversation_id' => 'not-shared', 'workspace_id' => 'board'],
        ], 'board', static function (string $prompt) use (&$prompts): string {
            $prompts[] = $prompt;
            return "# Brief aan de curator\n\nDe vordering bedraagt EUR 12.000 [1].";
        });

        self::assertStringContainsString('Task: Schrijf een brief aan de curator', $prompts[0]);
        self::assertStringContainsString("[1] Verzoek\nDe vordering bedraagt EUR 12.000.", $prompts[0]);
        self::assertStringContainsString('Question: Wie is de curator?', $prompts[0]);
        $page = $GLOBALS['security_inserted'][$result['page_id']];
        self::assertSame('Brief aan de curator', $page['post_title']);
        self::assertSame('board', $page['meta_input']['workspace_id']);
        self::assertStringContainsString('href="#ref-1"', $page['post_content']);
        self::assertStringContainsString('<li id="ref-1"><a href="' . self::SOURCE_URL . '#search=De%20vordering%20bedraagt%20EUR%2012.000."', $page['post_content']);
        $letter = ChatLetterController::getLetter($result['page_id']);
        self::assertCount(1, $letter['references']);
        self::assertSame('Schrijf een brief aan de curator', $letter['instruction']);
    }

    public function testComposeNeedsGroupMembershipAndReadableChats(): void {
        $generate = static fn(string $prompt): string => 'x';
        $composer = new ChatLetterComposer();
        foreach ([['', [['conversation_id' => 'x']], 'board'], ['Brief', [['conversation_id' => 'x']], 'press'], ['Brief', [['conversation_id' => 'missing']], 'board']] as [$instruction, $refs, $group]) {
            try {
                $composer->compose($instruction, $refs, $group, $generate);
                self::fail('Expected the letter to be refused.');
            } catch (InvalidArgumentException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }
        self::assertSame([], $GLOBALS['security_inserted']);
    }

    public function testEmailDraftAttachesCitedUploadsOnce(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'] . '/claims';
        @mkdir($dir, 0777, true);
        file_put_contents($dir . '/verzoek.pdf', '%PDF-1.4 verzoek');
        $references = [
            ['title' => 'Verzoek', 'url' => 'https://example.test/wp-content/uploads/claims/verzoek.pdf', 'text' => 'Passage'],
            ['title' => 'Verzoek', 'url' => 'https://example.test/wp-content/uploads/claims/verzoek.pdf#page=2', 'text' => 'Other'],
            ['title' => 'Website', 'url' => 'https://elsewhere.test/page', 'text' => ''],
        ];

        $eml = LetterEmailBuilder::build('Brief aan de curator', "Tekst [1].", $references);
        self::assertStringStartsWith("X-Unsent: 1\r\n", $eml);
        self::assertSame(1, substr_count($eml, 'filename="verzoek.pdf"'));
        self::assertStringContainsString(chunk_split(base64_encode('%PDF-1.4 verzoek')), $eml);
        self::assertStringContainsString("Subject: Brief aan de curator\r\n", $eml);
        self::assertStringContainsString('=?UTF-8?B?', LetterEmailBuilder::build('Brief één', 'x', []));
    }

    public function testWordDocumentHasLinkedCitationsAndReferences(): void {
        $docx = (new LetterDocxBuilder())->build('Brief & co', "# Titel\n\nZie **dit** [1].\n\n- punt", [
            ['title' => 'Verzoek', 'url' => self::SOURCE_URL, 'text' => 'De vordering'],
        ]);
        $path = sys_get_temp_dir() . '/letter-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $docx);
        $read = static function (string $name) use ($path): string {
            $archive = new PharData($path);
            return (string) file_get_contents($archive[$name]->getPathname());
        };

        $document = $read('word/document.xml');
        self::assertNotFalse(simplexml_load_string($document));
        self::assertStringContainsString('Brief &amp; co', $document);
        self::assertStringContainsString('<w:hyperlink w:anchor="ref_1">', $document);
        self::assertStringContainsString('<w:bookmarkStart w:id="1" w:name="ref_1"/>', $document);
        self::assertStringContainsString('<w:hyperlink r:id="rIdLink1">', $document);
        self::assertStringContainsString('<w:b/>', $document);
        $rels = $read('word/_rels/document.xml.rels');
        self::assertStringContainsString('Target="' . self::SOURCE_URL . '#search=De%20vordering" TargetMode="External"', $rels);
        self::assertNotFalse(simplexml_load_string($read('word/styles.xml')));
        self::assertNotFalse(simplexml_load_string($read('[Content_Types].xml')));
        @unlink($path);
    }

    public function testDutchSitesGetDutchReferenceHeadings(): void {
        $references = [['title' => 'Verzoek', 'url' => self::SOURCE_URL, 'text' => '']];
        self::assertStringContainsString('<h2>References</h2>', ChatLetterComposer::referencesHtml($references));
        $GLOBALS['security_locale'] = 'nl_NL';
        self::assertStringContainsString('<h2>Referenties</h2>', ChatLetterComposer::referencesHtml($references));
        $eml = LetterEmailBuilder::build('Brief', 'x', $references);
        preg_match("/text\\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n(.+?)\r\n--/s", $eml, $part);
        self::assertStringContainsString("Referenties:\n[1] Verzoek", base64_decode(str_replace("\r\n", '', $part[1])));
        $GLOBALS['security_locale'] = 'en_US';
    }

    private function createLetterPage(): int {
        $GLOBALS['security_post_meta'][950] = [ChatLetterComposer::META_LETTER => [
            'instruction' => 'Brief',
            'markdown' => "# Brief\n\nTekst [1].",
            'references' => [['title' => 'Verzoek', 'url' => self::SOURCE_URL, 'text' => 'Passage']],
        ]];
        return 950;
    }

    public function testLetterPageOffersDownloadsToSignedInReaders(): void {
        $pageId = $this->createLetterPage();
        $eml = ChatLetterController::buildDownload($pageId, 'eml');
        self::assertSame('message/rfc822', $eml['type']);
        self::assertSame('Page-950.eml', $eml['name']);
        self::assertStringStartsWith('X-Unsent: 1', $eml['contents']);
        $docx = ChatLetterController::buildDownload($pageId, 'docx');
        self::assertStringStartsWith('PK', $docx['contents']);
        self::assertNull(ChatLetterController::buildDownload($pageId, 'pdf'));
        self::assertNull(ChatLetterController::buildDownload(951, 'eml'));

        $GLOBALS['security_the_id'] = $pageId;
        $html = (new ChatLetterController())->appendLetterActions('<p>Letter</p>');
        self::assertStringContainsString('format=eml', $html);
        self::assertStringContainsString('format=docx', $html);
        self::assertStringContainsString('window.print()', $html);
        self::assertStringEndsWith('<p>Letter</p>', $html);
        $GLOBALS['security_the_id'] = 951;
        self::assertSame('<p>Other</p>', (new ChatLetterController())->appendLetterActions('<p>Other</p>'));

        $GLOBALS['security_user'] = 0;
        self::assertNull(ChatLetterController::buildDownload($pageId, 'eml'));
        $GLOBALS['security_the_id'] = 0;
    }

    private function callJson(callable $call): array {
        try {
            $call();
        } catch (RuntimeException $done) {
            return ['status' => $done->getCode(), 'success' => $done->getMessage() === 'JSON success', 'data' => $GLOBALS['security_json'] ?? null];
        }
        self::fail('Expected a JSON response.');
    }

    public function testCreateLetterEndpoint(): void {
        (new ConversationManager())->saveFrontendConversation('own-chat', [
            ['role' => 'user', 'content' => 'Vraag'],
            self::answer('Antwoord', 'Verzoek', 'Passage'),
        ]);
        $_POST = ['instruction' => 'Schrijf een brief', 'workspace_id' => 'board', 'chats' => [['owner_id' => '0', 'conversation_id' => 'own-chat']]];

        $denied = $this->callJson([new ChatLetterController(static fn(string $prompt): string => 'x'), 'ajaxCreateLetter']);
        self::assertSame(403, $denied['status']);

        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        $created = $this->callJson([new ChatLetterController(static fn(string $prompt): string => "# Brief\n\nTekst [1]."), 'ajaxCreateLetter']);
        self::assertTrue($created['success']);
        self::assertMatchesRegularExpression('/^https:\/\/example\.test\/\?p=\d+$/', $created['data']['url']);

        $failed = $this->callJson([new ChatLetterController(static function (string $prompt): string {
            throw new RuntimeException('upstream detail');
        }), 'ajaxCreateLetter']);
        self::assertSame(400, $failed['status']);
        self::assertSame('The letter could not be written. Please try again.', $GLOBALS['security_json_error']['message']);

        $_POST['workspace_id'] = 'press';
        $refused = $this->callJson([new ChatLetterController(static fn(string $prompt): string => 'x'), 'ajaxCreateLetter']);
        self::assertSame(400, $refused['status']);
        $_POST = [];
    }

    public function testAttachmentNamesAreSafeAndKeepTheirOriginalSpelling(): void {
        $dir = $GLOBALS['avpvh_test_uploads_dir'] . '/claims';
        @mkdir($dir, 0777, true);
        file_put_contents($dir . '/één "x".pdf', '%PDF-1.4 een');
        $eml = LetterEmailBuilder::build('Brief', 'Tekst [1].', [
            ['title' => 'Een', 'url' => 'https://example.test/wp-content/uploads/claims/' . rawurlencode('één "x".pdf'), 'text' => ''],
        ]);
        self::assertStringContainsString('filename="__n _x_.pdf"; filename*=UTF-8\'\'' . rawurlencode('één "x".pdf'), $eml);
        self::assertStringContainsString('name="__n _x_.pdf"', $eml);
    }
}
