<?php
declare(strict_types=1);
use Geweb\AISearch\{Gemini, GeminiHttpClient, GeminiRequestDiagnostics, GeminiUsage, KeyAccessRequests, KeyBrokerAuth, KeyBrokerClient, KeyBrokerController, KeyBrokerException, KeyBrokerPayload, KeyBrokerReplayStore, KeyBrokerTransport, KeyDirectory, KeyManagementController, KeyResolver, KeyTenantConfig, KeyUsageLedger, PassageContext, ProviderFactory, SharedKeyStore};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';
require_once __DIR__ . '/fixtures/KeyDirectoryFixture.php';

final class KeyBrokerTest extends TestCase {
    private KeyDirectoryFixture $fixture;
    private KeyTenantConfig $rootConfig;
    private KeyDirectory $tree;
    private KeyBrokerController $root;
    private array $nonces = [];
    private string $key;
    private array $calls = [];
    private bool $childFile = false;

    protected function setUp(): void {
        $this->fixture = new KeyDirectoryFixture();
        $GLOBALS['security_user'] = 2;
        $GLOBALS['security_user_meta'] = [2 => ['avpvh_directory_subject' => 'leaf/alice']];
        $GLOBALS['security_caps'] = [];
        $GLOBALS['security_users'] = [];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_http'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['avpvh_test_options'] = [KeyUsageLedger::SCHEMA_OPTION => '2', KeyBrokerReplayStore::SCHEMA_OPTION => '1'];
        $GLOBALS['wpdb'] = new wpdb();
        $this->rootConfig = $this->fixture->config(['broker_sites' => ['leaf' => ['secret_file' => $this->fixture->secretFile], 'branch' => ['secret_file' => $this->fixture->secretFile]]]);
        $this->tree = KeyDirectory::configured($this->rootConfig, $this->fixture->directory());
        $this->key = (new SharedKeyStore())->addKey('Root budget', 'tenant:root', 'test-root-key-never-leaves', 1);
        (new SharedKeyStore())->grant($this->key, SharedKeyStore::GRANT_GROUP, 'tenant:root', 1);
        $this->root = new KeyBrokerController($this->rootConfig, $this->tree, new KeyBrokerAuth($this->rootConfig, [$this, 'claim']), function (string $key, string $model, array $body): array {
            $this->calls[] = [$key, $model, $body];
            return ['candidates' => [['content' => ['parts' => [['text' => 'A generated answer']]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 5]];
        });
    }
    protected function tearDown(): void {
        if ($this->childFile) {
            unlink(ABSPATH . 'wp-content/avpvh-ai-tenants.php');
        }
        $GLOBALS['security_users'] = [];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_http_responses'] = [];
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
    }
    public function claim(string $site, string $nonce, int $now): bool {
        $key = $site . ':' . $nonce;
        $new = !isset($this->nonces[$key]);
        $this->nonces[$key] = $now;
        return $new;
    }
    private function childConfig(): KeyTenantConfig {
        return $this->fixture->config(['site_tenant' => 'leaf', 'broker' => ['url' => 'https://root.example.test/wp-json/avpvh-ai/v1/broker', 'site' => 'leaf', 'secret_file' => $this->fixture->secretFile], 'directory' => null]);
    }
    private function client(): KeyBrokerClient {
        return new KeyBrokerClient($this->childConfig(), function (string $url, array $args): array {
            $action = basename($url);
            $request = new WP_REST_Request();
            $request->set_method('POST');
            $request->set_route('/avpvh-ai/v1/broker/' . $action);
            $request->set_body($args['body']);
            foreach ($args['headers'] as $name => $value) {
                $request->set_header($name, $value);
            }
            $response = $this->root->permission($request);
            if ($response === true) {
                $response = $this->root->handle($action, $request);
            }
            return $response instanceof WP_Error
                ? ['response' => ['code' => $response->get_error_data()['status']], 'body' => '{}']
                : ['response' => ['code' => $response->status], 'body' => json_encode($response->data)];
        });
    }
    private function data(): array {
        return ['subject' => 'alice', 'key_id' => $this->key, 'kind' => 'chat', 'model' => 'gemini-2.5-flash', 'body' => ['contents' => [['role' => 'user', 'parts' => [['text' => 'Local passages only']]]]]];
    }
    private function refused(callable $call, int $code): void {
        try {
            $call();
            self::fail('Expected a refusal.');
        } catch (KeyBrokerException $error) {
            self::assertSame($code, $error->getCode());
        }
    }
    public function testSigningChecksExactBytesSiteTimeMethodRouteAndReplay(): void {
        $auth = new KeyBrokerAuth($this->rootConfig, [$this, 'claim']);
        $route = '/avpvh-ai/v1/broker/keys';
        $headers = ['site' => 'leaf', 'time' => '1000', 'nonce' => str_repeat('a', 32)];
        $headers['signature'] = KeyBrokerAuth::signature(file_get_contents($this->fixture->secretFile), 'leaf', '1000', $headers['nonce'], 'POST', $route, '{}');
        self::assertFalse($auth->verify($headers, 'POST', $route, '{ }', 1000));
        self::assertFalse($auth->verify($headers, 'GET', $route, '{}', 1000));
        self::assertFalse($auth->verify($headers, 'POST', $route . '/', '{}', 1000));
        self::assertFalse($auth->verify($headers, 'POST', $route, '{}', 1301));
        self::assertFalse($auth->verify(array_replace($headers, ['site' => 'unknown']), 'POST', $route, '{}', 1000));
        self::assertTrue($auth->verify($headers, 'POST', $route, '{}', 1000));
        self::assertFalse($auth->verify($headers, 'POST', $route, '{}', 1000));
        self::assertFalse($auth->verify([], 'POST', $route, '{}', 1000));
    }
    public function testRootAndClientGenerateWithoutReturningKeyAndRecordOnce(): void {
        $client = $this->client();
        $listing = $client->listing('alice');
        self::assertSame($this->key, $listing['keys'][0]['id']);
        self::assertSame([['id' => 'tenant:leaf', 'label' => 'Leaf']], $listing['request_nodes']);
        self::assertStringNotContainsString('test-root-key-never-leaves', json_encode($listing));
        $transport = new KeyBrokerTransport($client, 'alice', $this->key);
        $http = new GeminiHttpClient('', new GeminiRequestDiagnostics(), [], $transport);
        $response = $http->request('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', $this->data()['body']);
        self::assertSame('A generated answer', $response['candidates'][0]['content']['parts'][0]['text']);
        self::assertCount(1, $this->calls);
        $rows = $GLOBALS['wpdb']->writes;
        self::assertCount(1, $rows);
        self::assertSame('leaf', $rows[0][1]['site']);
        self::assertSame('alice', $rows[0][1]['subject']);
        self::assertSame(25, $rows[0][1]['output_tokens']);
        self::assertEqualsWithDelta(0.0000925, $rows[0][1]['cost_usd'], 0.00000001);
        KeyUsageLedger::record('b:' . $this->key, 2, 'chat', []);
        self::assertCount(1, $GLOBALS['wpdb']->writes);
    }
    public function testEveryGenerationRechecksGrantDespiteCachedListing(): void {
        $client = $this->client();
        self::assertCount(1, $client->listing('alice')['keys']);
        $store = new SharedKeyStore();
        $store->revoke($store->grantsOf($this->key)[0]['id']);
        $this->refused(fn() => $client->call('generate', $this->data()), 403);
        self::assertSame([], $this->calls);
    }
    public function testCrossTenantSubjectsUnknownKeysAndWorkspaceRequestsAreRefused(): void {
        $this->refused(fn() => $this->root->execute('keys', ['subject' => 'admin'], 'leaf'), 403);
        $this->refused(fn() => $this->root->execute('generate', array_replace($this->data(), ['key_id' => 'kother']), 'leaf'), 403);
        $this->refused(fn() => $this->root->execute('requests', ['subject' => 'alice', 'node' => 'ws:board'], 'leaf'), 403);
        $this->refused(fn() => $this->root->execute('requests', ['subject' => 'alice', 'node' => 'tenant:root'], 'leaf'), 403);
        self::assertSame([], $this->calls);
    }
    public function testRemoteRequestDeduplicatesAndApprovalCreatesSubjectGrant(): void {
        $client = $this->client();
        $request = ['subject' => 'alice', 'node' => 'tenant:leaf', 'note' => str_repeat('x', 600)];
        $first = $client->call('requests', $request);
        self::assertSame($first, $client->call('requests', $request));
        $stored = (new KeyAccessRequests())->find($first['id']);
        self::assertSame(0, $stored['user_id']);
        self::assertSame('alice', $stored['subject']);
        self::assertSame(500, strlen($stored['note']));
        $GLOBALS['security_caps'][1]['manage_options'] = true;
        $controller = new KeyManagementController($this->tree);
        $fields = ['request_id' => $first['id'], 'key_id' => $this->key];
        $controller->runAdminOperation(1, 'approve', static fn(string $name): string => $fields[$name] ?? '');
        $grants = (new SharedKeyStore())->grantsOf($this->key);
        self::assertSame('subject', $grants[1]['type']);
        self::assertSame('alice', $grants[1]['target']);
    }
    public function testOnlyTextGenerationPayloadIsPermitted(): void {
        foreach (['tools' => [], 'toolConfig' => [], 'cachedContent' => 'cachedContents/other'] as $field => $value) {
            $data = $this->data();
            $data['body'][$field] = $value;
            $this->refused(fn() => $this->root->execute('generate', $data, 'leaf'), 400);
        }
        $data = $this->data();
        $data['body']['contents'][0]['parts'] = [['fileData' => ['fileUri' => 'https://example.test/a']]];
        $this->refused(fn() => $this->root->execute('generate', $data, 'leaf'), 400);
        $data = $this->data();
        $data['body']['contents'][0]['parts'][0]['text'] = str_repeat('x', KeyBrokerPayload::MAX_BYTES);
        $this->refused(fn() => $this->root->execute('generate', $data, 'leaf'), 403);
    }
    public function testBrokerTransportCannotStreamOrCallStoreOperations(): void {
        $transport = new KeyBrokerTransport($this->client(), 'alice', $this->key);
        $this->refused(fn() => $transport->request('https://generativelanguage.googleapis.com/v1beta/fileSearchStores', [], 'POST', 20), 403);
        $http = new GeminiHttpClient('', new GeminiRequestDiagnostics(), [], $transport);
        $this->refused(fn() => $http->streamingRequest('https://example.test', [], 20), 403);
        $provider = new Gemini('', new PassageContext(), $transport);
        self::assertSame('', (new ReflectionProperty($provider, 'apiKey'))->getValue($provider));
        self::assertContains('gemini-3.8-flash', $provider->getModels());
        self::assertSame('A generated answer', $provider->generateText('A letter', 'gemini-2.5-flash'));
        self::assertSame([], $GLOBALS['security_http']);
    }
    public function testBrokerModelsRespectDefaultCustomAndEmptySelectionsWithoutHttp(): void {
        $transport = new KeyBrokerTransport($this->client(), 'alice', $this->key);
        foreach ([['', '', 'gemini-3.8-flash'], ['default', 'gemini-2.5-flash', 'gemini-3.8-flash'], ['custom', '', 'gemini-3.8-flash'], ['custom', 'gemini-2.5-flash', 'gemini-2.5-flash'], ['', 'gemini-flash-latest', 'gemini-3.8-flash']] as [$mode, $model, $expected]) {
            Geweb\AISearch\UserScope::updateWorkspaceConfigOption('geweb_aisearch_model_selection_mode', $mode, false);
            Geweb\AISearch\UserScope::updateWorkspaceConfigOption('geweb_aisearch_model', $model, false);
            $provider = new Gemini('', new PassageContext(), $transport);
            self::assertSame($expected, $provider->getModel());
        }
        self::assertSame([], $GLOBALS['security_http']);
    }
    public function testClientHandlesFailuresWithoutRetryAndCachesOnlyValidMetadata(): void {
        $calls = 0;
        $client = new KeyBrokerClient($this->childConfig(), static function () use (&$calls) { $calls++; return new WP_Error('timeout', 'connection timed out'); });
        self::assertSame([], $client->listing('alice')['keys']);
        self::assertSame(1, $calls);
        $this->refused(fn() => $client->call('generate', $this->data()), 502);
        self::assertSame(2, $calls);
        self::assertSame([], $client->listing('')['keys']);
        self::assertSame(2, $calls);
    }
    public function testResolvedBrokerChoiceAndAjaxPreserveThePrefix(): void {
        $listing = $this->client()->listing('alice');
        $child = $this->childConfig();
        $file = ['site_tenant' => 'leaf', 'tenants' => $child->get('tenants'), 'broker' => $child->get('broker')];
        file_put_contents(ABSPATH . 'wp-content/avpvh-ai-tenants.php', '<?php return ' . var_export($file, true) . ';');
        $this->childFile = true;
        // The serialized config fingerprint differs from the injected fixture config.
        $GLOBALS['security_http_responses'][] = ['response' => ['code' => 200], 'body' => json_encode($listing)];
        $resolver = new KeyResolver(new KeyDirectory(), broker: $this->client());
        $id = 'b:' . $this->key;
        self::assertTrue($resolver->choose(2, $id));
        self::assertArrayHasKey('transport', $resolver->resolve(2));
        $_POST = ['choice' => $id];
        try { (new KeyManagementController())->ajaxChoose(); } catch (RuntimeException $error) { self::assertSame('JSON success', $error->getMessage()); }
        self::assertSame($id, get_user_meta(2, KeyResolver::META_CHOICE, true));
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_http_responses'][] = new WP_Error('down');
        $this->expectException(Geweb\AISearch\ConfigurationException::class);
        ProviderFactory::makeForCurrentUser();
    }
    public function testMalformedPayloadsNeverReachGeneration(): void {
        $cases = [
            ['kind' => 'upload'], ['model' => '../invalid'], ['key_id' => []],
            ['body' => []], ['body' => ['contents' => 'bad']],
            ['body' => ['contents' => [['role' => 'alien', 'parts' => [['text' => 'x']]]]]],
            ['body' => ['contents' => [['parts' => []]]]],
        ];
        foreach ($cases as $case) {
            $this->refused(fn() => KeyBrokerPayload::validate(array_replace($this->data(), $case)), 400);
        }
        foreach (['bad', ['tools' => []], ['responseMimeType' => 'image/png'], ['responseJsonSchema' => 'bad']] as $config) {
            $data = $this->data();
            $data['body']['generationConfig'] = $config;
            $this->refused(fn() => KeyBrokerPayload::validate($data), 400);
        }
        $data = $this->data();
        $data['body']['system_instruction'] = ['parts' => [['text' => 'Local context']]];
        $data['body']['generationConfig'] = ['responseMimeType' => 'application/json', 'responseJsonSchema' => ['type' => 'object']];
        KeyBrokerPayload::validate($data);
        self::assertSame([], $this->calls);
    }
    public function testRestBoundaryRejectsMalformedJsonAndMissingAuthentication(): void {
        $request = new WP_REST_Request();
        $request->set_body('{');
        self::assertInstanceOf(WP_Error::class, $this->root->permission($request));
        self::assertSame(400, $this->root->handle('generate', $request)->get_error_data()['status']);
        $request->set_body('null');
        self::assertSame(400, $this->root->handle('generate', $request)->get_error_data()['status']);
        $request->set_header('X-Avpvh-Broker-Site', 'leaf');
        $request->set_body(json_encode(['subject' => 'admin']));
        self::assertSame(403, $this->root->handle('keys', $request)->get_error_data()['status']);
        $this->fixture->unavailable = true;
        $this->refused(fn() => $this->root->execute('keys', ['subject' => 'alice'], 'leaf'), 403);
    }
    public function testRootUsesExistingHttpClientAndSanitizesUpstreamErrors(): void {
        $root = new KeyBrokerController($this->rootConfig, $this->tree);
        $GLOBALS['security_http_responses'][] = ['response' => ['code' => 429], 'body' => '{"error":{"message":"private upstream detail"}}'];
        $this->refused(fn() => $root->execute('generate', $this->data(), 'leaf'), 429);
        self::assertCount(1, $GLOBALS['security_http']);
        $GLOBALS['security_http_responses'][] = ['response' => ['code' => 200], 'body' => '{"usageMetadata":{"promptTokenCount":1}}'];
        self::assertArrayHasKey('usageMetadata', $root->execute('generate', $this->data(), 'leaf'));
        self::assertCount(1, $GLOBALS['wpdb']->writes);
    }
    public function testClientDiscardsUnexpectedMetadataAndMalformedResponses(): void {
        foreach (['{}', '{', '{"keys":[{"id":"bad","label":"x","group_label":"x"}],"request_nodes":[]}'] as $body) {
            $client = new KeyBrokerClient($this->childConfig(), static fn(): array => ['response' => ['code' => 200], 'body' => $body]);
            self::assertSame([], $client->listing('alice')['keys']);
        }
        $client = new KeyBrokerClient($this->childConfig(), static fn(): array => ['response' => ['code' => 200], 'body' => '{"keys":[],"request_nodes":[{"id":"ws:board","label":"x"}]}']);
        self::assertSame([], $client->listing('alice')['request_nodes']);
        $this->refused(fn() => $client->call('unsupported', []), 503);
        $this->refused(fn() => $client->call('generate', ['body' => str_repeat('x', KeyBrokerPayload::MAX_BYTES)]), 400);
        self::assertSame('', KeyBrokerClient::subject(0));
    }
    public function testSchemaUpgradeAndReplayClaimsUseUniqueDatabaseWrites(): void {
        $includes = ABSPATH . 'wp-admin/includes';
        if (!is_dir($includes)) { mkdir($includes, 0777, true); }
        file_put_contents($includes . '/upgrade.php', '<?php');
        delete_option(KeyUsageLedger::SCHEMA_OPTION);
        KeyUsageLedger::record($this->key, 0, 'letter', [], 'leaf', 'alice');
        self::assertSame('2', get_option(KeyUsageLedger::SCHEMA_OPTION));
        self::assertStringContainsString("subject VARCHAR(191) NOT NULL DEFAULT ''", end($GLOBALS['security_schema_queries']));
        delete_option(KeyBrokerReplayStore::SCHEMA_OPTION);
        self::assertTrue(KeyBrokerReplayStore::claim('leaf', str_repeat('b', 32), 1000));
        $GLOBALS['wpdb']->script = [['/^INSERT IGNORE/', 0]];
        self::assertFalse(KeyBrokerReplayStore::claim('leaf', str_repeat('b', 32), 1000));
        self::assertStringContainsString('INSERT IGNORE', end($GLOBALS['wpdb']->queries));
    }
}
