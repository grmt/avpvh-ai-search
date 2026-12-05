<?php
declare(strict_types=1);

use Geweb\AISearch\{AiChatJobProcessor, AiChatJobStore, ChatLetterController, ConversationManager, Gemini, KeyAccessRequests, KeyDirectory, KeyManagementController, KeyManagementView, KeyResolver, KeyUsageLedger, ProviderFactory, SharedKeyStore, UserKeyChoiceView, WP, WPAjaxTrait};
use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;

require_once __DIR__ . '/shared-key-stubs.php';
require_once __DIR__ . '/ChatLettersTest.php';

final class SharedKeyBoundaryTest extends TestCase {
    private const API_KEY = 'AIzaSyFixtureSharedKey0123456789abcd';
    private string $key;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 2;
        $GLOBALS['security_caps'] = [2 => ['read_post' => true]];
        $GLOBALS['security_user_meta'] = [
            2 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
            4 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'admin']]],
        ];
        $GLOBALS['security_users'] = [new WP_User(2, 'Member'), new WP_User(4, 'Board admin')];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['security_inserted'] = [];
        $GLOBALS['security_posts'] = [];
        $GLOBALS['security_post_meta'] = [];
        $GLOBALS['avpvh_test_options'] = [
            KeyUsageLedger::SCHEMA_OPTION => '2',
            'geweb_ai_workspace_definitions' => ['board' => ['workspace_id' => 'board', 'name' => 'Board']],
            'geweb_aisearch_model' => 'gemini-2.5-flash',
        ];
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['wpdb']->script = [['/^SHOW TABLES LIKE/', 'wp_geweb_ai_key_usage']];
        $store = new SharedKeyStore();
        $this->key = $store->addKey('Board budget', 'ws:board', self::API_KEY, 4);
        $store->grant($this->key, SharedKeyStore::GRANT_GROUP, 'ws:board', 4);
        $_POST = [];
        $_GET = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
        $_GET = [];
    }

    public function testManagementPageRendersOnlyForAdminsAndEscapesNotices(): void {
        $page = $this->request(['action' => 'page', 'user' => 4, 'get' => ['geweb_ai_keys' => 'manage', 'notice' => '<b>Saved</b>'], 'seed_key' => true]);
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('<header>Site header</header>', $page['body']);
        self::assertStringContainsString('<footer>Site footer</footer>', $page['body']);
        self::assertStringContainsString('&lt;budget&gt;', $page['body']);
        self::assertStringContainsString('Saved', $page['body']);
        self::assertStringNotContainsString('<b>Saved</b>', $page['body']);
        self::assertStringNotContainsString('test-key-never-rendered', $page['body']);
        foreach ([0, 6] as $user) {
            $denied = $this->request(['action' => 'page', 'user' => $user, 'get' => ['geweb_ai_keys' => 'manage']]);
            self::assertSame(403, $denied['status']);
            self::assertSame('', $denied['body']);
        }
        self::assertSame('', $this->request(['action' => 'page', 'user' => 4])['body']);
    }

    public function testAdminFormsRedirectWithSuccessOrRefusalAndNeverExposeTheKey(): void {
        $fields = ['op' => 'add_key', 'label' => '<b>Board</b>', 'node' => 'ws:board', 'api_key' => self::API_KEY];
        $created = $this->request(['action' => 'form', 'user' => 4, 'post' => $fields]);
        self::assertCount(1, $created['keys']);
        self::assertSame('Board', array_values($created['keys'])[0]['label']);
        self::assertStringContainsString('notice=Key added.', $created['redirect']);
        self::assertStringNotContainsString(self::API_KEY, $created['redirect']);
        $denied = $this->request(['action' => 'form', 'user' => 6, 'post' => $fields]);
        self::assertSame([], $denied['keys']);
        self::assertStringContainsString('Only admins of this group', $denied['redirect']);
        self::assertStringContainsString('Unknown action.', $this->request(['action' => 'form', 'user' => 4])['redirect']);
    }

    /** A separate request exercises redirects and exit without changing production control flow. */
    private function request(array $input): array {
        $coverage = PHPUnit\Runner\CodeCoverage::instance();
        $environment = getenv();
        $environment['AVPVH_TEST_REQUEST_COVERAGE'] = $coverage->isActive() ? '1' : '0';
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/key-management-request.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if ($coverage->isActive()) {
            self::assertArrayHasKey('coverage', $result, 'The child must use the parent coverage driver.');
            $coverage->codeCoverage()->append(RawCodeCoverageData::fromXdebugWithoutPathCoverage($result['coverage']));
        }
        return $result;
    }

    public function testBootstrapRegistersSharedKeyActionsAndRejectsAnonymousRequests(): void {
        new WP();
        foreach (['geweb_choose_gemini_key', 'geweb_request_gemini_key', 'geweb_shared_key_admin'] as $action) {
            self::assertInstanceOf(KeyManagementController::class, $GLOBALS['security_actions']['wp_ajax_' . $action][0]);
            self::assertSame(401, $this->json($GLOBALS['security_actions']['wp_ajax_nopriv_' . $action])[1]);
        }
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testMembersAdapterUsesOnlyAValidatedTenantAndItsSsoGroups(): void {
        require_once __DIR__ . '/fixtures/MembersTenant.php';
        $data = ['tenant_id' => 'leaf', 'ancestors' => ['root'], 'admin_group' => 'leaf-admins', 'ancestor_admin_groups' => ['root-admins'], 'member_group' => 'leaf-members'];
        self::assertSame(['ws:board'], array_keys(KeyDirectory::current()->nodes()));
        $GLOBALS['test_members_tenant'] = new AVPVH_Tenant_Config($data, false);
        self::assertSame(['ws:board'], array_keys(KeyDirectory::current()->nodes()));
        $GLOBALS['test_members_tenant'] = new AVPVH_Tenant_Config($data);
        $GLOBALS['test_members_groups'] = [2 => ['leaf-members', 42], 4 => ['root-admins']];
        $tree = KeyDirectory::current();
        self::assertSame(['ws:board', 'tenant:leaf', 'tenant:root'], $tree->lineage('ws:board'));
        self::assertSame(['tenant:leaf', 'ws:board'], $tree->memberNodes(2));
        self::assertSame(['tenant:root', 'tenant:leaf', 'ws:board'], $tree->adminNodes(4));
        self::assertSame([], $tree->memberNodes(0));
    }

    public function testUnknownAndAnonymousChoicesDoNotCreateEntitlements(): void {
        self::assertSame([], (new KeyResolver())->availableSharedKeys(0));
        self::assertSame([], (new KeyDirectory())->memberNodes(0));
        self::assertNull((new KeyAccessRequests())->find('missing'));
        self::assertNull((new SharedKeyStore())->findGrant('missing'));
        (new SharedKeyStore())->removeKey($this->key);
        $requests = new KeyAccessRequests();
        $requests->add(2, 'ws:board', str_repeat('note ', 200));
        self::assertSame(500, mb_strlen($requests->ofUser(2)[0]['note']));
        ob_start();
        UserKeyChoiceView::render(2);
        $panel = ob_get_clean();
        self::assertStringContainsString('No key available yet.', $panel);
        self::assertStringContainsString('Your request is waiting for a group admin.', $panel);
    }

    public function testGroupGrantsAreLabelledInTheManagementPage(): void {
        ob_start();
        (new KeyManagementView(new KeyDirectory(), new SharedKeyStore(), new KeyAccessRequests()))->render(4, 'geweb_shared_key_admin', '');
        self::assertStringContainsString('Group Board and below', ob_get_clean());
    }

    public function testUsageSchemaIsCreatedOnFirstSharedRequest(): void {
        $saved = get_option(KeyUsageLedger::SCHEMA_OPTION);
        delete_option(KeyUsageLedger::SCHEMA_OPTION);
        $GLOBALS['wpdb']->script = [];
        $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
        if (!is_file($upgrade)) {
            @mkdir(dirname($upgrade), 0777, true);
            file_put_contents($upgrade, '<?php');
        }
        try {
            KeyUsageLedger::record($this->key, 2, 'chat', ['usage' => ['input_tokens' => 10, 'output_tokens' => 3, 'thought_tokens' => 2]]);
            KeyUsageLedger::record($this->key, 2, 'letter', []);
            self::assertCount(1, $GLOBALS['wpdb']->queriesMatching('/^dbDelta CREATE TABLE wp_geweb_ai_key_usage/'));
            self::assertCount(2, $GLOBALS['wpdb']->writes);
            self::assertSame(5, $GLOBALS['wpdb']->writes[0][1]['output_tokens']);
            self::assertSame(0, $GLOBALS['wpdb']->writes[1][1]['input_tokens']);
            self::assertSame('2', get_option(KeyUsageLedger::SCHEMA_OPTION));
        } finally {
            update_option(KeyUsageLedger::SCHEMA_OPTION, $saved);
        }
    }

    private function reply(string $text): array {
        return ['response' => ['code' => 200], 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 5],
        ])];
    }

    public function testDefaultLetterGeneratorRecordsTheSelectedSharedKeyAndActualUsage(): void {
        (new ConversationManager())->saveFrontendConversation('shared-letter', [['role' => 'user', 'content' => 'Please write a letter']]);
        $GLOBALS['security_http_responses'] = [$this->reply("# Letter\n\nA generated letter.")];
        $_POST = ['instruction' => 'Write a letter', 'workspace_id' => 'board', 'chats' => [['owner_id' => '0', 'conversation_id' => 'shared-letter']]];
        $result = $this->json([new ChatLetterController(), 'ajaxCreateLetter']);
        self::assertTrue($result[0]);
        self::assertCount(1, $GLOBALS['security_inserted']);
        self::assertCount(1, $GLOBALS['wpdb']->writes);
        $usage = $GLOBALS['wpdb']->writes[0][1];
        self::assertSame($this->key, $usage['key_id']);
        self::assertSame('letter', $usage['kind']);
        self::assertSame(100, $usage['input_tokens']);
        self::assertSame(25, $usage['output_tokens']);
        self::assertSame(self::API_KEY, $GLOBALS['security_http'][0]['args']['headers']['x-goog-api-key']);
    }

    public function testQueuedSharedKeyChatsKeepPassageScopeAndRecordUsage(): void {
        $prompts = $this->createMock(Geweb\AISearch\FrontendAiPromptManager::class);
        $prompts->method('getFrontendAiChatModelConfig')->willReturn(['models' => ['gemini-2.5-flash'], 'selected_model' => 'gemini-2.5-flash']);
        $controller = new class(new ConversationManager(), new AiChatJobStore(), $prompts) {
            use WPAjaxTrait;
            public array $payload = [];
            public function __construct(public ConversationManager $conversationManager, public AiChatJobStore $aiChatJobStore, public Geweb\AISearch\FrontendAiPromptManager $frontendAiPromptManager) {}
            private function sendAsyncJsonAndContinue(array $payload): void {
                $this->payload = $payload;
                throw new Error('Async response sent');
            }
        };
        $_POST = ['messages' => [['role' => 'user', 'content' => 'Please explain the report']], 'model' => 'gemini-2.5-flash'];
        try {
            $controller->ajaxAiChat();
            self::fail('Expected the async response boundary.');
        } catch (Error $response) {
            self::assertSame('Async response sent', $response->getMessage());
        }
        $id = $controller->payload['data']['job_id'];
        $store = new AiChatJobStore();
        self::assertTrue($store->read($id)['own_key'], 'shared keys must use the bounded passage context');
        $provider = ProviderFactory::makeForCurrentUser();
        $coordinator = $this->createMock(Geweb\AISearch\GeminiSearchCoordinator::class);
        $coordinator->expects(self::once())->method('search')->willReturn([
            'role' => 'model', 'content' => 'A shared-key answer.', 'sources' => [],
            'meta' => ['model' => 'gemini-2.5-flash', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'thought_tokens' => 5]],
        ]);
        (new ReflectionProperty($provider, 'searchCoordinator'))->setValue($provider, $coordinator);
        $processor = new AiChatJobProcessor(new ConversationManager(), $store);
        $job = $store->read($id);
        $history = [];
        (new ReflectionMethod($processor, 'runJob'))->invokeArgs($processor, [&$job, $provider, &$history]);
        self::assertSame('completed', $store->read($id)['status']);
        self::assertSame($this->key, $GLOBALS['wpdb']->writes[0][1]['key_id']);
        self::assertSame('chat', $GLOBALS['wpdb']->writes[0][1]['kind']);
        self::assertSame(25, $GLOBALS['wpdb']->writes[0][1]['output_tokens']);
    }

    private function json(callable $action): array {
        try {
            $action();
        } catch (RuntimeException $response) {
            return [$response->getMessage() === 'JSON success', $response->getCode()];
        }
        self::fail('Expected a JSON response.');
    }
}
