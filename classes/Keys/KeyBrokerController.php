<?php
namespace Geweb\AISearch;

// Exceptions are converted to generic JSON responses at the REST boundary.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/** Root-only broker: authenticate sites, independently resolve LDAP, generate. */
class KeyBrokerController {
    private const REQUEST_REFUSED = 'Request refused.';
    private KeyBrokerAuth $auth;
    private $generate;
    public function __construct(private KeyTenantConfig $config, private KeyDirectory $directory, ?KeyBrokerAuth $auth = null, ?callable $generate = null) {
        $this->auth = $auth ?? new KeyBrokerAuth($config);
        $this->generate = $generate ?? [$this, 'generateUpstream'];
    }
    public static function register(): void {
        $config = KeyTenantConfig::current();
        if ($config->valid() && $config->get('directory') !== null && $config->get('broker_sites', []) !== []) {
            (new self($config, KeyDirectory::configured($config)))->registerRoutes();
        }
    }
    public function registerRoutes(): void {
        foreach (['keys', 'generate', 'requests'] as $action) {
            register_rest_route('avpvh-ai/v1/broker', '/' . $action, [
                'methods' => 'POST', 'permission_callback' => [$this, 'permission'],
                'callback' => fn(\WP_REST_Request $request) => $this->handle($action, $request),
            ]);
        }
    }
    public function permission(\WP_REST_Request $request) {
        $headers = [];
        foreach (['site', 'time', 'nonce', 'signature'] as $name) {
            $headers[$name] = $request->get_header('X-Avpvh-Broker-' . $name);
        }
        $body = $request->get_body();
        $valid = strlen($body) <= KeyBrokerPayload::MAX_BYTES && $this->auth->verify($headers, $request->get_method(), $request->get_route(), $body);
        return $valid ? true : new \WP_Error('ai_broker_auth', __('Request refused.', 'avpvh-ai-search'), ['status' => 401]);
    }
    public function handle(string $action, \WP_REST_Request $request) {
        try {
            $data = json_decode($request->get_body(), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new KeyBrokerException('Invalid request.', 400);
            }
            return new \WP_REST_Response($this->execute($action, $data, $request->get_header('X-Avpvh-Broker-Site')));
        } catch (KeyBrokerException $error) {
            return new \WP_Error('ai_broker_request', __('AI broker request failed.', 'avpvh-ai-search'), ['status' => $error->getCode()]);
        } catch (\Throwable $error) {
            return new \WP_Error('ai_broker_request', __('AI broker request failed.', 'avpvh-ai-search'), ['status' => 400]);
        }
    }
    /** Called only after site authentication at the REST boundary. */
    public function execute(string $action, array $data, string $site): array {
        if (strlen((string) wp_json_encode($data)) > KeyBrokerPayload::MAX_BYTES || !isset($this->config->get('broker_sites', [])[$site])) {
            throw new KeyBrokerException(self::REQUEST_REFUSED, 403);
        }
        KeyBrokerPayload::assertString($data, 'subject', 191);
        $source = $this->directory->ldapSource();
        $identity = $source?->subjectIdentity($data['subject']);
        if ($identity === null) {
            throw new KeyBrokerException(self::REQUEST_REFUSED, 403);
        }
        $nodes = $source->subjectNodes($identity);
        $this->assertSiteMember($site, $nodes);
        return match ($action) {
            'keys' => $this->listKeys($identity['subject'], $nodes, $site),
            'requests' => $this->addRequest($data, $identity['subject'], $nodes, $site),
            'generate' => $this->generateFor($data, $identity['subject'], $nodes, $site),
            default => throw new KeyBrokerException('Unknown request.', 400),
        };
    }
    private function assertSiteMember(string $site, array $nodes): void {
        $allowed = array_filter($nodes, fn(string $node): bool => $this->directory->isWithin($node, 'tenant:' . $site));
        if ($allowed === []) {
            throw new KeyBrokerException(self::REQUEST_REFUSED, 403);
        }
    }
    private function listKeys(string $subject, array $nodes, string $site): array {
        $keys = [];
        foreach ((new KeyResolver($this->directory))->keysFor($nodes, 0, $subject) as $key) {
            $keys[] = ['id' => $key['id'], 'label' => $key['label'], 'group_label' => $this->directory->label($key['node'])];
        }
        $requests = [];
        foreach ($nodes as $node) {
            if ($this->directory->isWithin($node, 'tenant:' . $site)) {
                $requests[] = ['id' => $node, 'label' => $this->directory->label($node)];
            }
        }
        return ['keys' => $keys, 'request_nodes' => $requests];
    }
    private function addRequest(array $data, string $subject, array $nodes, string $site): array {
        KeyBrokerPayload::assertString($data, 'node', 80);
        $note = $data['note'] ?? '';
        if (!is_string($note) || !in_array($data['node'], $nodes, true) || !$this->directory->isWithin($data['node'], 'tenant:' . $site)) {
            throw new KeyBrokerException(self::REQUEST_REFUSED, 403);
        }
        $id = (new KeyAccessRequests())->add(0, $data['node'], sanitize_textarea_field($note), $subject, $site);
        return ['id' => $id, 'status' => KeyAccessRequests::PENDING];
    }
    private function generateFor(array $data, string $subject, array $nodes, string $site): array {
        KeyBrokerPayload::validate($data);
        $keys = (new KeyResolver($this->directory))->keysFor($nodes, 0, $subject);
        if (!isset($keys[$data['key_id']])) {
            throw new KeyBrokerException(self::REQUEST_REFUSED, 403);
        }
        $response = ($this->generate)($data['key_id'], $data['model'], $data['body']);
        KeyUsageLedger::record($data['key_id'], 0, $data['kind'], GeminiUsage::meta($response, $data['model']), $site, $subject);
        return $response;
    }
    private function generateUpstream(string $keyId, string $model, array $body): array {
        try {
            $client = new GeminiHttpClient((new SharedKeyStore())->apiKey($keyId), new GeminiRequestDiagnostics());
            return $client->request('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', $body, 'POST', 180, 1);
        } catch (\Exception $error) {
            $status = GeminiModelRules::extractHttpCodeFromMessage($error->getMessage());
            throw new KeyBrokerException('AI request failed.', $status >= 400 && $status <= 599 ? $status : 502);
        }
    }
}
