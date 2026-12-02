<?php
declare(strict_types=1);

use Geweb\AISearch\{FrontendAiAccess, Gemini, MeilisearchConnection, PassageContext, PassageIndex, ProviderFactory, UserGeminiKey, UserGeminiKeyController};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!function_exists('update_user_meta')) { function update_user_meta(int $id, string $key, $value): bool { $GLOBALS['security_user_meta'][$id][$key] = $value; return true; } }
if (!function_exists('delete_user_meta')) { function delete_user_meta(int $id, string $key): bool { unset($GLOBALS['security_user_meta'][$id][$key]); return true; } }
if (!function_exists('wp_remote_get')) { function wp_remote_get(string $url, array $args = []) { return wp_remote_request($url, $args + ['method' => 'GET']); } }
if (!function_exists('current_time')) { function current_time(string $type, bool $gmt = false) { return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s'); } }
if (!function_exists('wp_kses_post')) { function wp_kses_post(string $html): string { return $html; } }
if (!function_exists('wpautop')) { function wpautop(string $text): string { return '<p>' . $text . '</p>'; } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($action = -1): string { return 'nonce'; } }

/** Answers passage searches from a script instead of calling Meilisearch. */
final class ScriptedPassageConnection extends MeilisearchConnection {
    /** @var array<int,array<string,mixed>> */
    public array $bodies = [];
    /** @var array<int,array<string,mixed>> */
    public array $hits = [];

    public function request(string $method, string $path, $payload, bool $admin, bool $allowNotFound = false): ?array {
        $this->bodies[] = (array) $payload;
        return ['hits' => $this->hits];
    }
}

/**
 * Users ask the AI with their own Gemini key, over the shared passage index:
 * the key's storage, the toolbar panel, who may ask, and the answer itself.
 */
final class UserGeminiKeyTest extends TestCase {
    private const KEY = 'AIzaSyTestKey0123456789abcdWXYZ';

    private ScriptedPassageConnection $meili;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['read_post' => true]];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['avpvh_test_options'] = ['meili_search_url' => 'http://meilisearch:7700'];
        $GLOBALS['wpdb'] = new SecurityTestWpdb();
        $_POST = [];
        $this->meili = new ScriptedPassageConnection();
        $page = new WP_Post();
        $page->ID = 10;
        $GLOBALS['security_posts'][10] = $page;
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
    }

    private static function json(callable $call): array {
        try {
            $call();
        } catch (RuntimeException $response) {
            $success = $response->getMessage() === 'JSON success';
            return [$success, $response->getCode(), $success ? $GLOBALS['security_json'] : $GLOBALS['security_json_error']];
        }
        self::fail('Expected a JSON response.');
    }

    private static function httpResponse(int $code, array $body): array {
        return ['response' => ['code' => $code], 'body' => (string) json_encode($body)];
    }

    public function testKeyIsStoredEncryptedAndShownOnlyByItsLastCharacters(): void {
        self::assertFalse(UserGeminiKey::has(1));
        UserGeminiKey::save(1, self::KEY);
        $stored = (string) $GLOBALS['security_user_meta'][1][UserGeminiKey::META_KEY];
        self::assertStringNotContainsString(self::KEY, $stored);
        self::assertSame(self::KEY, UserGeminiKey::get(1));
        self::assertSame('…WXYZ', UserGeminiKey::hint(1));
        self::assertSame('', UserGeminiKey::get(2), 'another user has no key');
        self::assertSame('', UserGeminiKey::get(0));
        UserGeminiKey::delete(1);
        self::assertSame('', UserGeminiKey::hint(1));

        self::assertSame(self::KEY, UserGeminiKey::normalize('  ' . self::KEY . "\n"));
        self::assertSame('', UserGeminiKey::normalize('short'));
        self::assertSame('', UserGeminiKey::normalize('AIza key with spaces and more than twenty'));
    }

    public function testGoogleChecksTheKeyBeforeItIsSaved(): void {
        $GLOBALS['security_http_responses'] = [
            self::httpResponse(200, ['models' => []]),
            self::httpResponse(400, ['error' => ['message' => 'API key not valid.']]),
            self::httpResponse(403, []),
        ];
        self::assertSame('', UserGeminiKey::validate(self::KEY));
        self::assertSame(self::KEY, $GLOBALS['security_http'][0]['args']['headers']['x-goog-api-key'], 'the key travels in a header, not in the URL');
        self::assertStringNotContainsString(self::KEY, $GLOBALS['security_http'][0]['url']);
        self::assertSame('Google rejected the key: API key not valid.', UserGeminiKey::validate(self::KEY));
        self::assertSame('Google rejected the key.', UserGeminiKey::validate(self::KEY));
    }

    public function testFailuresOfAUserKeyAreExplainedToThatUser(): void {
        self::assertStringContainsString('key was rejected', UserGeminiKey::explainFailure('Gemini API error (HTTP code 403): PERMISSION_DENIED'));
        self::assertStringContainsString('quota is used up', UserGeminiKey::explainFailure('HTTP code 429 RESOURCE_EXHAUSTED'));
        self::assertSame('The AI request failed. Please try again.', UserGeminiKey::explainFailure('timeout'));
    }

    public function testThePanelSavesChecksAndRemovesTheKey(): void {
        $controller = new UserGeminiKeyController(static fn(string $key): string => $key === self::KEY ? '' : 'Google rejected the key.');

        $_POST = ['api_key' => 'nonsense'];
        self::assertSame([false, 400, ['message' => 'This does not look like a Gemini API key.']], self::json([$controller, 'ajaxSave']));
        $_POST = ['api_key' => str_replace('WXYZ', 'QQQQ', self::KEY)];
        self::assertSame([false, 400, ['message' => 'Google rejected the key.']], self::json([$controller, 'ajaxSave']));
        self::assertFalse(UserGeminiKey::has(1));

        $_POST = ['api_key' => self::KEY];
        self::assertSame([true, 200, ['hint' => '…WXYZ']], self::json([$controller, 'ajaxSave']));
        self::assertTrue(UserGeminiKey::has(1));

        ob_start();
        UserGeminiKeyController::renderPanel();
        $html = (string) ob_get_clean();
        self::assertStringContainsString('Your key …WXYZ is saved', $html);
        self::assertStringNotContainsString(self::KEY, $html, 'the key itself never goes back to the browser');
        self::assertStringNotContainsString('hidden>Remove key', $html);

        self::assertSame([true, 200, ['hint' => '']], self::json([$controller, 'ajaxDelete']));
        self::assertFalse(UserGeminiKey::has(1));

        $GLOBALS['security_user'] = 0;
        self::assertSame(403, self::json([$controller, 'ajaxDelete'])[1], 'visitors cannot save keys');
    }

    public function testMembersAskWithTheirOwnKeyOrWhereTheSiteSharesItsKey(): void {
        self::assertTrue(FrontendAiAccess::currentUserCanUseGeminiFrontend(), 'searching needs no key');
        self::assertFalse(FrontendAiAccess::currentUserCanAskAi());
        UserGeminiKey::save(1, self::KEY);
        self::assertTrue(FrontendAiAccess::currentUserCanAskAi());
        UserGeminiKey::delete(1);
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '1');
        self::assertTrue(FrontendAiAccess::currentUserCanAskAi());
        update_option('geweb_aisearch_share_gemini_config_with_frontend', '0');
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        self::assertTrue(FrontendAiAccess::currentUserCanAskAi(), 'administrators use the site key');
        $GLOBALS['security_user'] = 0;
        $GLOBALS['security_caps'] = [];
        self::assertFalse(FrontendAiAccess::currentUserCanAskAi());
        self::assertStringContainsString('Your Gemini key', FrontendAiAccess::getMissingKeyMessage());
    }

    public function testAUserKeyAnswersFromTheSharedIndexAndNeverFromTheSiteStore(): void {
        $context = new ReflectionProperty(Gemini::class, 'passageContext');
        self::assertNull($context->getValue(ProviderFactory::makeForCurrentUser()));
        UserGeminiKey::save(1, self::KEY);
        $provider = ProviderFactory::makeForCurrentUser();
        self::assertInstanceOf(PassageContext::class, $context->getValue($provider));
        self::assertSame(self::KEY, (new ReflectionProperty(Gemini::class, 'apiKey'))->getValue($provider));
    }

    public function testQuestionsBecomeSearchWords(): void {
        self::assertSame('hoog wettelijke rente vonnis', PassageContext::searchWords('Hoe hoog is de wettelijke rente in het vonnis?'));
        self::assertSame('', PassageContext::searchWords('Wat is het?'));
        self::assertCount(10, explode(' ', PassageContext::searchWords('a1 b2 c3 d4 e5 f6 g7 h8 i9 j10 k11 l12')));
    }

    public function testPassagesForAQuestionAreReadableAndCapped(): void {
        $GLOBALS['security_user_meta'][1] = ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]];
        $hidden = new WP_Post();
        $hidden->ID = 11;
        $hidden->post_status = 'draft';
        $GLOBALS['security_posts'][11] = $hidden;
        $long = str_repeat('woord ', 5000);
        $this->meili->hits = [
            ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'heading_path' => 'Rente', 'content' => 'De wettelijke rente loopt.', 'post_ids' => [10]],
            ['title' => 'Concept', 'url' => 'https://example.test/concept/', 'content' => 'Geheim.', 'post_ids' => [11]],
            ['title' => 'Lang', 'url' => 'https://example.test/lang/', 'content' => $long, 'post_ids' => [10]],
            ['title' => 'Te veel', 'url' => 'https://example.test/te-veel/', 'content' => $long, 'post_ids' => [10]],
        ];
        $context = new PassageContext(new PassageIndex($this->meili));

        $passages = $context->retrieve('Hoe hoog is de wettelijke rente?');

        self::assertSame('hoog wettelijke rente', $this->meili->bodies[0]['q']);
        self::assertSame('frequency', $this->meili->bodies[0]['matchingStrategy']);
        self::assertSame('workspace_ids IN ["public","board"]', $this->meili->bodies[0]['filter']);
        self::assertSame(['Vonnis', 'Lang'], array_column($passages, 'title'), 'no drafts, and no more than about 6,000 words');

        $instruction = $context->instruction('Be brief.');
        self::assertStringStartsWith('Be brief.', $instruction);
        self::assertStringContainsString("[1] Vonnis\nURL: https://example.test/vonnis/\nSection: Rente\n\nDe wettelijke rente loopt.", $instruction);
        self::assertStringNotContainsString('Geheim', $instruction);

        $answer = $context->restrictSources(['answer' => 'x', 'sources' => [
            ['url' => 'https://example.test/vonnis/', 'title' => 'Made up title'],
            ['url' => 'https://example.test/vonnis/', 'title' => 'Twice'],
            ['url' => 'https://elsewhere.test/', 'title' => 'Not given'],
            'junk',
        ]]);
        self::assertSame([['url' => 'https://example.test/vonnis/', 'title' => 'Vonnis']], $answer['sources']);
        self::assertSame(['answer' => 'x'], $context->restrictSources(['answer' => 'x']));
    }

    public function testWithoutMatchingPassagesTheModelIsToldNotToGuess(): void {
        $context = new PassageContext(new PassageIndex($this->meili));
        self::assertSame([], $context->retrieve('rente'));
        self::assertStringContainsString('do not answer from general knowledge', $context->instruction('Be brief.'));
        self::assertSame([], (new PassageContext(new PassageIndex($this->meili)))->retrieve('Wat is het?'), 'no search words, no search');
    }

    public function testAnAnswerWithAUserKeySendsThePassagesInsteadOfTheStore(): void {
        $this->meili->hits = [
            ['title' => 'Vonnis', 'url' => 'https://example.test/vonnis/', 'heading_path' => '', 'content' => 'De wettelijke rente loopt.', 'post_ids' => [10]],
        ];
        $GLOBALS['security_http_responses'] = [self::httpResponse(200, ['candidates' => [['content' => ['parts' => [['text' => (string) json_encode([
            'answer' => 'De rente loopt.',
            'sources' => [['url' => 'https://example.test/vonnis/', 'title' => 'x'], ['url' => 'https://elsewhere.test/', 'title' => 'y']],
        ])]]]]]])];
        $gemini = new Gemini(self::KEY, new PassageContext(new PassageIndex($this->meili)));

        $result = $gemini->search([['role' => 'user', 'content' => 'Hoe hoog is de rente?']], 'gemini-flash-latest');

        $request = end($GLOBALS['security_http']);
        $body = json_decode((string) $request['args']['body'], true);
        self::assertArrayNotHasKey('tools', $body, 'a user key cannot use the site store');
        self::assertStringContainsString('De wettelijke rente loopt.', $body['system_instruction']['parts'][0]['text']);
        self::assertSame(self::KEY, $request['args']['headers']['x-goog-api-key']);
        self::assertStringContainsString('De rente loopt.', $result['answer']);
        self::assertSame([['url' => 'https://example.test/vonnis/', 'title' => 'Vonnis']], $result['sources']);
    }
}
