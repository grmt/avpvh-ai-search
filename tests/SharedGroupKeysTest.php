<?php
declare(strict_types=1);

use Geweb\AISearch\{KeyAccessRequests, KeyDirectory, KeyManagementController, KeyManagementView, KeyResolver, KeyUsageLedger, ProviderFactory, SharedKeyStore, UserGeminiKey, UserKeyChoiceView};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!function_exists('update_user_meta')) { function update_user_meta(int $id, string $key, $value): bool { $GLOBALS['security_user_meta'][$id][$key] = $value; return true; } }
if (!function_exists('delete_user_meta')) { function delete_user_meta(int $id, string $key): bool { unset($GLOBALS['security_user_meta'][$id][$key]); return true; } }
if (!function_exists('wp_generate_password')) { function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string { return substr(bin2hex(random_bytes($length)), 0, $length); } }
if (!function_exists('wp_nonce_field')) { function wp_nonce_field($action = -1, string $name = '_wpnonce'): void { echo '<input type="hidden" name="' . $name . '" value="nonce">'; } }
if (!function_exists('number_format_i18n')) { function number_format_i18n($number, int $decimals = 0): string { return number_format((float) $number, $decimals); } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($action = -1): string { return 'nonce'; } }

/**
 * Shared Gemini keys along the group tree: who belongs where, who may make
 * keys available, which one key a member uses, requests, and the usage that
 * only group admins see.
 */
final class SharedGroupKeysTest extends TestCase {
    private const KEY = 'AIzaSyTestKey0123456789abcdWXYZ';
    private const TENANT = [
        'tenant_id' => 'rsp_vve_vp4042',
        'ancestors' => ['rsp', 'rsp_vve'],
        'admin_group' => 'rsp-vve-vp4042-admins',
        'ancestor_admin_groups' => ['rsp-admins', 'rsp-vve-admins'],
        'member_group' => 'vp4042-leden',
    ];
    /** Directory groups per user, as Authelia confirmed them. */
    private const GROUPS = [2 => ['vp4042-leden'], 3 => ['rsp-vve-admins'], 5 => ['rsp-admins']];

    protected function setUp(): void {
        $GLOBALS['security_user'] = 2;
        $GLOBALS['security_caps'] = [];
        $GLOBALS['security_user_meta'] = [
            2 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'member']]],
            4 => ['geweb_ai_workspace_memberships' => [['workspace_id' => 'board', 'role' => 'admin']]],
        ];
        $GLOBALS['security_users'] = [new WP_User(2, 'Member'), new WP_User(3, 'VvE admin'), new WP_User(4, 'Board admin'), new WP_User(6, 'Outsider')];
        $GLOBALS['security_http'] = [];
        $GLOBALS['avpvh_test_options'] = [KeyUsageLedger::SCHEMA_OPTION => '2', 'geweb_ai_workspace_definitions' => ['board' => ['workspace_id' => 'board', 'name' => 'Board']]];
        $GLOBALS['wpdb'] = new wpdb();
        $_POST = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $_POST = [];
    }

    private function tenantTree(): KeyDirectory {
        return new KeyDirectory(self::TENANT, static fn(int $userId): array => self::GROUPS[$userId] ?? []);
    }

    private function controller(KeyDirectory $directory): KeyManagementController {
        return new KeyManagementController($directory, null, null, static fn(string $key): string => $key === self::KEY ? '' : 'Google rejected the key.');
    }

    /** @param array<string,string> $fields */
    private static function op(KeyManagementController $controller, int $userId, string $op, array $fields): string {
        return $controller->runAdminOperation($userId, $op, static fn(string $name): string => $fields[$name] ?? '');
    }

    public function testTheTenantTreeComesFromTheDirectoryWithWorkspacesBelowTheSite(): void {
        $tree = $this->tenantTree();
        self::assertSame(['ws:board', 'tenant:rsp_vve_vp4042', 'tenant:rsp_vve', 'tenant:rsp'], $tree->lineage('ws:board'));
        self::assertSame(['tenant:rsp_vve_vp4042', 'ws:board'], $tree->memberNodes(2));
        self::assertSame([], $tree->memberNodes(3), 'an admin is not automatically a member');
        self::assertSame(['tenant:rsp_vve', 'tenant:rsp_vve_vp4042', 'ws:board'], $tree->adminNodes(3), 'admins of a level manage everything below it');
        self::assertCount(4, $tree->adminNodes(5));
        self::assertSame(['ws:board'], $tree->adminNodes(4), 'a workspace admin manages their workspace');
        self::assertSame([], $tree->adminNodes(2));
        self::assertSame([2 => 'Member', 4 => 'Board admin'], $tree->membersWithin('tenant:rsp'), 'members of the site and of its workspaces');
        self::assertSame([], $tree->membersWithin('tenant:nowhere'));
        self::assertSame('rsp_vve', $tree->label('tenant:rsp_vve'));
    }

    public function testWithoutTheMembersPluginTheTreeIsFlatWordPressUsers(): void {
        $flat = KeyDirectory::current();
        self::assertSame(['ws:board' => ['label' => 'Board', 'parent' => '']], $flat->nodes());
        self::assertSame(['ws:board'], $flat->memberNodes(2));
        self::assertSame(['ws:board'], $flat->adminNodes(4));
        $GLOBALS['security_caps'][6]['manage_options'] = true;
        self::assertSame(['ws:board'], $flat->adminNodes(6), 'WordPress administrators manage every group');
        self::assertSame([], $flat->adminNodes(0));
    }

    public function testAKeyGrantedHighUpReachesMembersOfEveryGroupBelow(): void {
        $tree = $this->tenantTree();
        $store = new SharedKeyStore();
        $resolver = new KeyResolver($tree, $store);
        self::assertNull($resolver->resolve(2));

        $vve = $store->addKey('VvE budget', 'tenant:rsp_vve', self::KEY, 3);
        $store->grant($vve, SharedKeyStore::GRANT_GROUP, 'tenant:rsp_vve', 3);
        $store->grant($vve, SharedKeyStore::GRANT_GROUP, 'tenant:rsp_vve', 3);
        self::assertCount(1, $store->grants(), 'granting twice changes nothing');
        self::assertSame([$vve], array_keys($resolver->availableSharedKeys(2)));
        self::assertSame(['key_id' => $vve, 'api_key' => self::KEY], $resolver->resolve(2), 'a single shared key is used without a pick');
        self::assertSame([], $resolver->availableSharedKeys(6), 'not for users outside the tree');
        self::assertStringNotContainsString(self::KEY, (string) json_encode($store->keys()), 'stored encrypted');
        self::assertSame('…WXYZ', $store->hint($vve));

        $board = $store->addKey('Board', 'ws:board', str_replace('WXYZ', 'BORD', self::KEY), 4);
        $store->grant($board, SharedKeyStore::GRANT_USER, '2', 4);
        self::assertNull($resolver->resolve(2), 'two keys: the member has to pick one');
        self::assertFalse($resolver->choose(2, 'k-unknown'));
        self::assertFalse($resolver->choose(2, KeyResolver::OWN), 'no own key saved');
        self::assertTrue($resolver->choose(2, $board));
        self::assertSame($board, $resolver->resolve(2)['key_id']);

        UserGeminiKey::save(2, self::KEY);
        self::assertSame($board, $resolver->resolve(2)['key_id'], 'the pick holds when an own key is added');
        $store->removeKey($board);
        self::assertSame([], $store->grantsOf($board));
        self::assertSame(KeyResolver::OWN, $resolver->resolve(2)['key_id'], 'a pick that is gone falls back to the own key');
        self::assertNull($resolver->resolve(0));
    }

    public function testOnlyGroupAdminsMakeKeysAvailableAndOnlyBelowTheirGroup(): void {
        $tree = $this->tenantTree();
        $controller = $this->controller($tree);
        $store = new SharedKeyStore();

        $refused = static function (callable $call): string {
            try {
                $call();
            } catch (InvalidArgumentException $error) {
                return $error->getMessage();
            }
            return 'allowed';
        };
        self::assertSame('Only admins of this group can do that.', $refused(fn() => self::op($controller, 2, 'add_key', ['label' => 'Mine', 'node' => 'tenant:rsp_vve', 'api_key' => self::KEY])));
        self::assertSame('Only admins of this group can do that.', $refused(fn() => self::op($controller, 3, 'add_key', ['label' => 'Top', 'node' => 'tenant:rsp', 'api_key' => self::KEY])), 'not above their own level');
        self::assertSame('Google rejected the key.', $refused(fn() => self::op($controller, 3, 'add_key', ['label' => 'VvE', 'node' => 'tenant:rsp_vve', 'api_key' => str_replace('WXYZ', 'QQQQ', self::KEY)])));
        self::assertSame('Give the key a name and paste a Gemini API key.', $refused(fn() => self::op($controller, 3, 'add_key', ['label' => ' ', 'node' => 'tenant:rsp_vve', 'api_key' => self::KEY])));

        self::op($controller, 3, 'add_key', ['label' => 'VvE', 'node' => 'tenant:rsp_vve', 'api_key' => self::KEY]);
        $keyId = (string) array_key_first($store->keys());
        self::op($controller, 3, 'grant', ['key_id' => $keyId, 'target' => 'group:ws:board']);
        self::op($controller, 3, 'grant', ['key_id' => $keyId, 'target' => 'user:2']);
        self::assertSame(['group', 'user'], array_column($store->grantsOf($keyId), 'type'));
        self::assertStringContainsString('only be made available', $refused(fn() => self::op($controller, 3, 'grant', ['key_id' => $keyId, 'target' => 'group:tenant:rsp'])));
        self::assertStringContainsString('only be made available', $refused(fn() => self::op($controller, 3, 'grant', ['key_id' => $keyId, 'target' => 'user:6'])));
        self::assertSame('Only admins of this group can do that.', $refused(fn() => self::op($controller, 4, 'grant', ['key_id' => $keyId, 'target' => 'user:2'])), 'a workspace admin cannot hand out a key from above');

        $grantId = $store->grantsOf($keyId)[1]['id'];
        self::assertSame('Only admins of this group can do that.', $refused(fn() => self::op($controller, 4, 'revoke', ['grant_id' => $grantId])));
        self::op($controller, 3, 'revoke', ['grant_id' => $grantId]);
        self::assertCount(1, $store->grantsOf($keyId));
        self::assertSame('That key no longer exists.', $refused(fn() => self::op($controller, 3, 'remove_key', ['key_id' => 'k-gone'])));
        self::assertSame('Unknown action.', $refused(fn() => self::op($controller, 3, 'explode', [])));
        self::op($controller, 3, 'remove_key', ['key_id' => $keyId]);
        self::assertSame([], $store->keys());
    }

    public function testAMemberAsksAGroupAndAnAdminAboveDecides(): void {
        $tree = $this->tenantTree();
        $controller = $this->controller($tree);
        $store = new SharedKeyStore();
        $requests = new KeyAccessRequests();

        $_POST = ['node' => 'tenant:rsp_vve', 'note' => 'x'];
        self::assertSame(403, $this->json([$controller, 'ajaxRequest'])[1], 'only in a group you belong to');
        $_POST = ['node' => 'ws:board', 'note' => 'For the board minutes'];
        self::assertTrue($this->json([$controller, 'ajaxRequest'])[0]);
        self::assertTrue($this->json([$controller, 'ajaxRequest'])[0]);
        self::assertCount(1, $requests->all(), 'asking again keeps one open request');
        $request = $requests->all()[0];
        self::assertSame([], $requests->pendingFor($tree->adminNodes(2)));
        self::assertSame([$request['id']], array_column($requests->pendingFor($tree->adminNodes(3)), 'id'));

        $low = $store->addKey('Board', 'ws:board', self::KEY, 4);
        $high = $store->addKey('VvE', 'tenant:rsp_vve', self::KEY, 3);
        try {
            self::op($controller, 4, 'approve', ['request_id' => $request['id'], 'key_id' => $high]);
            self::fail('a workspace admin cannot approve with a key from above');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Only admins of this group can do that.', $error->getMessage());
        }
        self::assertSame('Request approved.', self::op($controller, 3, 'approve', ['request_id' => $request['id'], 'key_id' => $high]));
        self::assertSame([['user', '2']], array_map(static fn(array $grant): array => [$grant['type'], $grant['target']], $store->grantsOf($high)));
        self::assertSame(KeyAccessRequests::APPROVED, $requests->find($request['id'])['status']);
        self::assertSame('This request was already handled.', self::catchMessage(fn() => self::op($controller, 3, 'reject', ['request_id' => $request['id']])));

        $_POST = ['node' => 'tenant:rsp_vve_vp4042', 'note' => ''];
        $this->json([$controller, 'ajaxRequest']);
        $second = $requests->ofUser(2)[1];
        self::assertSame('Choose a key of this group or of a group above it.', self::catchMessage(fn() => self::op($controller, 3, 'approve', ['request_id' => $second['id'], 'key_id' => $low])));
        self::assertSame('Request rejected.', self::op($controller, 3, 'reject', ['request_id' => $second['id']]));
    }

    public function testMembersPickOneKeyThroughThePanel(): void {
        $tree = $this->tenantTree();
        $controller = $this->controller($tree);
        $store = new SharedKeyStore();
        $keyId = $store->addKey('VvE', 'tenant:rsp_vve', self::KEY, 3);
        $store->grant($keyId, SharedKeyStore::GRANT_GROUP, 'tenant:rsp_vve', 3);

        $_POST = ['choice' => $keyId];
        self::assertSame([true, 200, ['choice' => $keyId]], $this->json([$controller, 'ajaxChoose']));
        self::assertSame($keyId, get_user_meta(2, KeyResolver::META_CHOICE, true));
        $_POST = ['choice' => KeyResolver::OWN];
        self::assertSame(403, $this->json([$controller, 'ajaxChoose'])[1]);
    }

    public function testThePanelListsTheKeysAndOffersManagementOnlyToGroupAdmins(): void {
        $GLOBALS['security_user_meta'][2]['geweb_ai_workspace_memberships'][] = ['workspace_id' => 'press', 'role' => 'member'];
        $store = new SharedKeyStore();
        $keyId = $store->addKey('Board budget', 'ws:board', self::KEY, 4);
        $store->grant($keyId, SharedKeyStore::GRANT_GROUP, 'ws:board', 4);

        ob_start();
        UserKeyChoiceView::render(2);
        $member = (string) ob_get_clean();
        self::assertStringContainsString('Board budget (from Board)', $member);
        self::assertStringContainsString("checked='checked'", $member);
        self::assertStringContainsString('<option value="ws:board">Board</option>', $member);
        self::assertStringNotContainsString('Manage shared keys', $member);
        self::assertStringNotContainsString(self::KEY, $member);

        ob_start();
        UserKeyChoiceView::render(4);
        self::assertStringContainsString('Manage shared keys and usage', (string) ob_get_clean());
    }

    public function testUsageOfSharedKeysIsRecordedAndOnlyShownForManagedKeys(): void {
        $GLOBALS['wpdb']->script = [['/^SHOW TABLES LIKE/', 'wp_geweb_ai_key_usage']];
        KeyUsageLedger::record(KeyResolver::OWN, 2, 'chat', ['model' => 'm']);
        KeyUsageLedger::record('', 2, 'chat', ['model' => 'm']);
        self::assertSame([], $GLOBALS['wpdb']->writes, 'own keys are the user\'s business');
        KeyUsageLedger::record('kabc', 2, 'chat', ['model' => 'gemini-flash', 'usage' => ['input_tokens' => 1200, 'output_tokens' => 300, 'thought_tokens' => 50], 'estimated_cost_usd' => 0.0012]);
        self::assertSame(['key_id' => 'kabc', 'user_id' => 2, 'site' => '', 'subject' => '', 'kind' => 'chat', 'model' => 'gemini-flash', 'input_tokens' => 1200, 'output_tokens' => 350, 'cost_usd' => 0.0012], array_diff_key(end($GLOBALS['wpdb']->writes)[1], ['created_at' => 0]));

        self::assertSame([], KeyUsageLedger::totals([], 0));
        $GLOBALS['wpdb']->script[] = ['/^SELECT key_id, user_id/', [['key_id' => 'kabc', 'user_id' => '2', 'requests' => '3', 'input_tokens' => '3600', 'output_tokens' => '900', 'cost_usd' => '0.0036']]];
        $totals = KeyUsageLedger::totals(['kabc'], 100);
        self::assertSame([['key_id' => 'kabc', 'user_id' => 2, 'site' => '', 'subject' => '', 'requests' => 3, 'input_tokens' => 3600, 'output_tokens' => 900, 'cost_usd' => 0.0036]], $totals);
        self::assertStringContainsString("created_at >= 100 AND key_id IN ('kabc')", (string) end($GLOBALS['wpdb']->queries));

        $tree = new KeyDirectory();
        $store = new SharedKeyStore();
        $board = $store->addKey('Board budget', 'ws:board', self::KEY, 4);
        $store->grant($board, SharedKeyStore::GRANT_USER, '2', 4);
        $requests = new KeyAccessRequests();
        $requests->add(2, 'ws:board', 'Please');
        $GLOBALS['wpdb']->script = [['/^SELECT key_id, user_id/', [['key_id' => $board, 'user_id' => '2', 'requests' => '1', 'input_tokens' => '1200', 'output_tokens' => '350', 'cost_usd' => '0.0012']]]];

        ob_start();
        (new KeyManagementView($tree, $store, $requests))->render(4, 'geweb_shared_key_admin', 'Key added.');
        $page = (string) ob_get_clean();
        self::assertStringContainsString('Key added.', $page);
        self::assertStringContainsString('Board budget <small>…WXYZ · Board</small>', $page);
        self::assertStringContainsString('<em>Please</em>', $page);
        self::assertStringContainsString('<td>1,200</td>', $page);
        self::assertStringContainsString('<td>0.0012</td>', $page);
        self::assertStringNotContainsString(self::KEY, $page);

        $GLOBALS['wpdb']->script = [];
        ob_start();
        (new KeyManagementView($tree, $store, $requests))->render(6, 'geweb_shared_key_admin', '');
        $outsider = (string) ob_get_clean();
        self::assertStringNotContainsString('Board budget', $outsider, 'no keys or usage of groups you do not manage');
        self::assertStringContainsString('No AI requests with these keys yet.', $outsider);
    }

    public function testAnswersUseTheChosenSharedKeyAndNameItForTheLedger(): void {
        $store = new SharedKeyStore();
        $keyId = $store->addKey('Board', 'ws:board', self::KEY, 4);
        $store->grant($keyId, SharedKeyStore::GRANT_GROUP, 'ws:board', 4);
        $provider = ProviderFactory::makeForCurrentUser();
        self::assertSame($keyId, ProviderFactory::lastKeyId());
        self::assertSame(self::KEY, (new ReflectionProperty($provider, 'apiKey'))->getValue($provider));
        self::assertNotNull((new ReflectionProperty($provider, 'passageContext'))->getValue($provider), 'a shared key cannot reach the site store either');
    }

    /** @return array{0:bool,1:int,2:mixed} */
    private function json(callable $call): array {
        try {
            $call();
        } catch (RuntimeException $response) {
            $success = $response->getMessage() === 'JSON success';
            return [$success, $response->getCode(), $success ? $GLOBALS['security_json'] : $GLOBALS['security_json_error']];
        }
        self::fail('Expected a JSON response.');
    }

    private static function catchMessage(callable $call): string {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            return $error->getMessage();
        }
        return '';
    }
}
