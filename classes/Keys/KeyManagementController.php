<?php
namespace Geweb\AISearch;

// Exception messages here are plain text for the notice on the management page,
// escaped where they are shown (esc_html in KeyManagementView), not at the throw.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

defined('ABSPATH') || exit;

/**
 * Shared Gemini keys: group admins add keys, make them available to groups
 * below them or to members, decide on requests and see the usage; members
 * pick the one key they use and ask for access.
 *
 * Admin actions are plain form posts to admin-ajax.php that go back to the
 * management page; the member actions answer JSON.
 */
class KeyManagementController {
    public const PAGE_VAR = 'geweb_ai_keys';
    public const NONCE_ACTION = 'geweb_ai_shared_keys';
    private const ADMIN_ACTION = 'geweb_shared_key_admin';

    private KeyDirectory $directory;
    private SharedKeyStore $store;
    private KeyAccessRequests $requests;
    /** @var callable(string):string */
    private $validate;

    /** @param (callable(string):string)|null $validate Error message for a key Google refuses, '' when it works. */
    public function __construct(?KeyDirectory $directory = null, ?SharedKeyStore $store = null, ?KeyAccessRequests $requests = null, ?callable $validate = null) {
        $this->directory = $directory ?? KeyDirectory::current();
        $this->store = $store ?? new SharedKeyStore();
        $this->requests = $requests ?? new KeyAccessRequests();
        $this->validate = $validate ?? [UserGeminiKey::class, 'validate'];
    }

    public function registerHooks(): void {
        GuestAccess::registerFrontendAjax(self::ADMIN_ACTION, [$this, 'handleAdminForm']);
        GuestAccess::registerFrontendAjax('geweb_choose_gemini_key', [$this, 'ajaxChoose']);
        GuestAccess::registerFrontendAjax('geweb_request_gemini_key', [$this, 'ajaxRequest']);
        add_action('template_redirect', [$this, 'maybeRenderPage']);
    }

    /** The management page, for group admins only. */
    public static function pageUrl(array $args = []): string {
        return add_query_arg(array_merge([self::PAGE_VAR => 'manage'], $args), home_url('/'));
    }

    public function maybeRenderPage(): void {
        if (!isset($_GET[self::PAGE_VAR])) {
            return;
        }
        $userId = get_current_user_id();
        if ($userId <= 0 || $this->directory->adminNodes($userId) === []) {
            wp_die(esc_html__('Only group admins can manage shared Gemini keys.', 'avpvh-ai-search'), '', ['response' => 403]);
        }
        $notice = isset($_GET['notice']) ? sanitize_text_field(wp_unslash($_GET['notice'])) : '';
        get_header();
        (new KeyManagementView($this->directory, $this->store, $this->requests))->render($userId, self::ADMIN_ACTION, $notice);
        get_footer();
        exit;
    }

    /** One admin form post: do it, then back to the page with what happened. */
    public function handleAdminForm(): void {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        $userId = get_current_user_id();
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        $field = static fn(string $name): string => isset($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';
        try {
            $notice = $this->runAdminOperation($userId, $op, $field);
        } catch (\InvalidArgumentException $refused) {
            $notice = $refused->getMessage();
        }
        wp_safe_redirect(self::pageUrl(['notice' => $notice]));
        exit;
    }

    /**
     * @param callable(string):string $field
     * @throws \InvalidArgumentException When the admin may not do this.
     */
    public function runAdminOperation(int $userId, string $op, callable $field): string {
        $operations = [
            'add_key' => fn(): string => $this->addKey($userId, $field('label'), $field('node'), $field('api_key')),
            'remove_key' => fn(): string => $this->removeKey($userId, $field('key_id')),
            'grant' => fn(): string => $this->grant($userId, $field('key_id'), $field('target')),
            'revoke' => fn(): string => $this->revoke($userId, $field('grant_id')),
            'approve' => fn(): string => $this->decide($userId, $field('request_id'), $field('key_id')),
            'reject' => fn(): string => $this->decide($userId, $field('request_id'), ''),
        ];
        if (!isset($operations[$op])) {
            throw new \InvalidArgumentException(__('Unknown action.', 'avpvh-ai-search'));
        }
        return $operations[$op]();
    }

    private function removeKey(int $userId, string $keyId): string {
        $this->managedKey($userId, $keyId);
        $this->store->removeKey($keyId);
        return __('Key removed.', 'avpvh-ai-search');
    }

    private function revoke(int $userId, string $grantId): string {
        $grant = $this->store->findGrant($grantId);
        $this->managedKey($userId, (string) ($grant['key_id'] ?? ''));
        $this->store->revoke($grantId);
        return __('Access withdrawn.', 'avpvh-ai-search');
    }

    private function addKey(int $userId, string $label, string $node, string $apiKey): string {
        $this->assertAdmin($userId, $node);
        $apiKey = UserGeminiKey::normalize($apiKey);
        if ($apiKey === '' || trim($label) === '') {
            throw new \InvalidArgumentException(__('Give the key a name and paste a Gemini API key.', 'avpvh-ai-search'));
        }
        $error = (string) ($this->validate)($apiKey);
        if ($error !== '') {
            throw new \InvalidArgumentException($error);
        }
        $this->store->addKey(mb_substr(trim($label), 0, 80), $node, $apiKey, $userId);
        return __('Key added. Make it available to groups or members below.', 'avpvh-ai-search');
    }

    /** $target is "group:<node>" or "user:<id>"; only within the key's own group. */
    private function grant(int $userId, string $keyId, string $target): string {
        $key = $this->managedKey($userId, $keyId);
        [$type, $value] = array_pad(explode(':', $target, 2), 2, '');
        if ($type === SharedKeyStore::GRANT_GROUP && $this->directory->exists($value) && $this->directory->isWithin($value, $key['node'])) {
            $this->store->grant($keyId, SharedKeyStore::GRANT_GROUP, $value, $userId);
        } elseif (in_array($type, [SharedKeyStore::GRANT_USER, SharedKeyStore::GRANT_SUBJECT], true) && isset($this->directory->memberTargetsWithin($key['node'])[$target])) {
            $this->store->grant($keyId, $type, $value, $userId);
        } else {
            throw new \InvalidArgumentException(__('A key can only be made available to its own group, groups below it, or their members.', 'avpvh-ai-search'));
        }
        return __('Key made available.', 'avpvh-ai-search');
    }

    /** Approve with a key the admin manages for that group, or reject ($keyId ''). */
    private function decide(int $userId, string $requestId, string $keyId): string {
        $request = $this->requests->find($requestId);
        if ($request === null || $request['status'] !== KeyAccessRequests::PENDING) {
            throw new \InvalidArgumentException(__('This request was already handled.', 'avpvh-ai-search'));
        }
        $this->assertAdmin($userId, $request['node']);
        if ($keyId === '') {
            $this->requests->decide($requestId, KeyAccessRequests::REJECTED, $userId);
            return __('Request rejected.', 'avpvh-ai-search');
        }
        $key = $this->managedKey($userId, $keyId);
        if (!$this->directory->isWithin($request['node'], $key['node'])) {
            throw new \InvalidArgumentException(__('Choose a key of this group or of a group above it.', 'avpvh-ai-search'));
        }
        $subject = (string) ($request['subject'] ?? '');
        $type = $subject !== '' ? SharedKeyStore::GRANT_SUBJECT : SharedKeyStore::GRANT_USER;
        $target = $subject !== '' ? $subject : (string) $request['user_id'];
        $this->assertRequestMember($request, $key['node']);
        $this->store->grant($keyId, $type, $target, $userId);
        $this->requests->decide($requestId, KeyAccessRequests::APPROVED, $userId);
        return __('Request approved.', 'avpvh-ai-search');
    }

    private function assertRequestMember(array $request, string $keyNode): void {
        $subject = (string) ($request['subject'] ?? '');
        if ($subject === '') {
            $nodes = $this->directory->memberNodes((int) $request['user_id']);
        } else {
            $source = $this->directory->ldapSource();
            $identity = $source?->subjectIdentity($subject);
            $nodes = $identity !== null ? $source->subjectNodes($identity) : [];
        }
        $within = array_filter($nodes, fn(string $node): bool => $this->directory->isWithin($node, $keyNode));
        if (!in_array($request['node'], $nodes, true) || $within === []) {
            throw new \InvalidArgumentException(__('This member no longer belongs to the group.', 'avpvh-ai-search'));
        }
    }

    /** @return array{id:string,label:string,node:string,secret:string,created_by:int,created_at:int} */
    private function managedKey(int $userId, string $keyId): array {
        $key = $this->store->find($keyId);
        if ($key === null) {
            throw new \InvalidArgumentException(__('That key no longer exists.', 'avpvh-ai-search'));
        }
        $this->assertAdmin($userId, $key['node']);
        return $key;
    }

    private function assertAdmin(int $userId, string $node): void {
        if (!$this->directory->exists($node) || !$this->directory->isAdmin($userId, $node)) {
            throw new \InvalidArgumentException(__('Only admins of this group can do that.', 'avpvh-ai-search'));
        }
    }

    /** A member picks the one key their answers use. */
    public function ajaxChoose(): void {
        check_ajax_referer(UserGeminiKeyController::NONCE_ACTION, 'nonce');
        $userId = get_current_user_id();
        $choice = isset($_POST['choice']) && is_string($_POST['choice']) ? wp_unslash($_POST['choice']) : '';
        if (!preg_match('/^(?:own|(?:b:)?k[a-z0-9]+)$/D', $choice)) {
            wp_send_json_error(['message' => __('Invalid key choice.', 'avpvh-ai-search')], 400);
        }
        if ($userId <= 0 || !(new KeyResolver($this->directory, $this->store))->choose($userId, $choice)) {
            wp_send_json_error(['message' => __('This key is not available to you.', 'avpvh-ai-search')], 403);
        }
        wp_send_json_success(['choice' => $choice]);
    }

    /** A member asks the admins of one of their groups for a key. */
    public function ajaxRequest(): void {
        check_ajax_referer(UserGeminiKeyController::NONCE_ACTION, 'nonce');
        $userId = get_current_user_id();
        $node = isset($_POST['node']) ? sanitize_text_field(wp_unslash($_POST['node'])) : '';
        $broker = KeyBrokerClient::current();
        if ($userId > 0 && $broker !== null && str_starts_with($node, 'tenant:')) {
            $this->requestBroker($broker, $userId, $node);
            return;
        }
        if ($userId <= 0 || !in_array($node, $this->directory->memberNodes($userId), true)) {
            wp_send_json_error(['message' => __('You can only ask in a group you belong to.', 'avpvh-ai-search')], 403);
        }
        $note = isset($_POST['note']) ? sanitize_textarea_field(wp_unslash($_POST['note'])) : '';
        $identity = $this->directory->ldapSource()?->identity($userId);
        $this->requests->add($userId, $node, $note, $identity['subject'] ?? '');
        wp_send_json_success(['message' => __('Your request was sent to the group admins.', 'avpvh-ai-search')]);
    }
    private function requestBroker(KeyBrokerClient $broker, int $userId, string $node): void {
        $note = isset($_POST['note']) && is_string($_POST['note']) ? sanitize_textarea_field(wp_unslash($_POST['note'])) : '';
        try {
            $broker->call('requests', ['subject' => KeyBrokerClient::subject($userId), 'node' => $node, 'note' => mb_substr($note, 0, 500)]);
        } catch (KeyBrokerException $error) {
            wp_send_json_error(['message' => __('The access request could not be sent. Please try again.', 'avpvh-ai-search')], 503);
        }
        wp_send_json_success(['message' => __('Your request was sent to the group admins.', 'avpvh-ai-search')]);
    }

}
