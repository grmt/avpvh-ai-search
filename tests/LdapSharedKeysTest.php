<?php
declare(strict_types=1);
use Geweb\AISearch\{KeyDirectory, KeyTenantConfig, KeyResolver, LdapDirectory, LdapTreeSource, SharedKeyStore};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';

final class LdapSharedKeysTest extends TestCase {
    private KeyDirectoryFixture $fixture;
    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/KeyDirectoryFixture.php';
        $this->fixture = new KeyDirectoryFixture();
        $GLOBALS['security_user_meta'] = [2 => ['avpvh_directory_subject' => 'leaf/alice'], 3 => ['avpvh_directory_subject' => 'branch/admin']];
        $GLOBALS['security_users'] = [new WP_User(2, 'Alice'), new WP_User(3, 'Admin')];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_caps'] = [];
        $GLOBALS['avpvh_test_options'] = ['geweb_ai_workspace_definitions' => ['board' => ['workspace_id' => 'board', 'name' => 'Board']]];
    }
    protected function tearDown(): void {
        $GLOBALS['security_users'] = [];
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_transients'] = [];
    }
    public function testNestedGroupsAndCyclesTerminateInBothDirections(): void {
        $this->fixture->group('root-members', ['cn=branch-members,dc=example', 'cn=vacant,dc=example']);
        $this->fixture->entries['cn=leaf-members,dc=example']['member'][] = 'cn=root-members,dc=example';
        $directory = $this->fixture->directory();
        self::assertSame(['leaf-members', 'branch-members', 'root-members'], $directory->groupsOf('uid=alice,dc=example'));
        self::assertSame(['alice'], array_keys($directory->membersOfGroup('root-members')));
        self::assertSame('Alice', $directory->findByUid('alice')['name']);
        self::assertSame('alice', $directory->findByEmail('alice@example.test')['uid']);
    }
    public function testAmbiguityAndErrorsNeverReturnPartialMembership(): void {
        $this->fixture->person('other', 'Other', 'alice@example.test');
        self::assertNull($this->fixture->directory()->findByEmail('alice@example.test'));
        $this->fixture->group('broken', ['uid=alice,dc=example', 'uid=missing,dc=example']);
        self::assertNull($this->fixture->directory()->membersOfGroup('broken'));
        $this->fixture->unavailable = true;
        self::assertNull($this->fixture->directory()->groupsOf('uid=alice,dc=example'));
    }
    public function testRecursionLimitFailsClosed(): void {
        $previous = 'uid=alice,dc=example';
        for ($i = 0; $i < 12; $i++) {
            $this->fixture->group('deep-' . $i, [$previous]);
            $previous = 'cn=deep-' . $i . ',dc=example';
        }
        self::assertNull($this->fixture->directory()->groupsOf('uid=alice,dc=example'));
        self::assertNull($this->fixture->directory()->membersOfGroup('deep-11'));
    }
    public function testFilterInputIsEscaped(): void {
        self::assertSame('a\\2a\\28\\29\\5c\\00', LdapDirectory::escape("a*()\\\0"));
        self::assertNull($this->fixture->directory()->findByUid('alice*)(uid=*)'));
    }
    public function testTenantTreeAdminRecursionSubjectGrantAndRevocation(): void {
        $tree = KeyDirectory::configured($this->fixture->config(), $this->fixture->directory());
        self::assertSame(['tenant:branch', 'tenant:leaf'], $tree->adminNodes(3));
        self::assertSame(['ws:board', 'tenant:root'], $tree->lineage('ws:board'));
        self::assertArrayHasKey('subject:alice', $tree->memberTargetsWithin('tenant:root'));
        $store = new SharedKeyStore();
        $key = $store->addKey('Root', 'tenant:root', 'test-key', 3);
        $store->grant($key, SharedKeyStore::GRANT_GROUP, 'tenant:root', 3);
        $resolver = new KeyResolver($tree, $store);
        self::assertArrayHasKey($key, $resolver->availableSharedKeys(2));
        $store->revoke($store->grantsOf($key)[0]['id']);
        $store->grant($key, SharedKeyStore::GRANT_SUBJECT, 'alice', 3);
        self::assertArrayHasKey($key, $resolver->availableSharedKeys(2));
        $GLOBALS['security_transients'] = [];
        $this->fixture->unavailable = true;
        self::assertSame([], $resolver->availableSharedKeys(2));
    }
    public function testIdentityCacheAndInvalidMetadata(): void {
        $source = new LdapTreeSource($this->fixture->config(), $this->fixture->directory());
        self::assertSame('alice', $source->identity(2)['subject']);
        $reads = $this->fixture->reads;
        self::assertSame('alice', $source->identity(2)['subject']);
        self::assertSame($reads, $this->fixture->reads);
        $GLOBALS['security_user_meta'][2]['avpvh_directory_subject'] = 'bad/unknown';
        self::assertNull($source->identity(2));
    }
    public function testConfigurationRejectsCyclesUnsafeSitesAndMissingSecrets(): void {
        $good = $this->fixture->config();
        self::assertTrue($good->valid());
        $tenants = $good->get('tenants');
        $tenants['root']['parent'] = 'leaf';
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        $tenants = $good->get('tenants');
        $tenants['leaf']['site'] = 'http://example.test';
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        self::assertFalse($this->fixture->config(['site_tenant' => 'missing'])->valid());
        self::assertFalse($this->fixture->config(['directory' => ['url' => 'ldap://example.test', 'bind_dn' => 'cn=r', 'base_dn' => 'dc=x', 'bind_password_file' => '/missing']])->valid());
        self::assertFalse((new KeyTenantConfig([], false))->present());
        self::assertSame(['ws:board'], array_keys(KeyDirectory::configured(new KeyTenantConfig())->nodes()));
    }
    public function testMalformedConfigurationCannotRestoreLegacyRightsOrSiteKey(): void {
        $path = ABSPATH . 'wp-content/avpvh-ai-tenants.php';
        self::assertFalse(KeyTenantConfig::current()->present());
        $store = new SharedKeyStore();
        $key = $store->addKey('Legacy tenant key', 'tenant:root', 'fixture-key', 1);
        $store->grant($key, SharedKeyStore::GRANT_USER, '2', 1);
        try {
            file_put_contents($path, '<?php throw new RuntimeException("fixture");');
            self::assertFalse(KeyTenantConfig::current()->valid());
            $GLOBALS['security_caps'][2]['manage_options'] = true;
            $GLOBALS['security_user'] = 2;
            ob_start();
            KeyTenantConfig::adminNotice();
            self::assertStringContainsString('configuration is invalid', (string) ob_get_clean());
            try {
                Geweb\AISearch\ProviderFactory::makeForCurrentUser();
                self::fail('An invalid directory must not select the site key.');
            } catch (Geweb\AISearch\ConfigurationException $error) {
                self::assertStringContainsString('Choose an available Gemini key', $error->getMessage());
            }
            file_put_contents($path, '<?php return "wrong type";');
            self::assertFalse(KeyTenantConfig::current()->valid());
        } finally {
            unlink($path);
        }
    }
    public function testConfigurationValidatesParentsGroupsDirectoryAndBrokerFields(): void {
        $good = $this->fixture->config();
        $tenants = $good->get('tenants');
        $tenants['leaf']['parent'] = 'missing';
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        $tenants = $good->get('tenants');
        $tenants['leaf']['admin_group'] = '*';
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        $tenants = $good->get('tenants');
        $tenants['leaf']['label'] = '';
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        $directory = $good->get('directory');
        $directory['url'] = 'https://directory.example.test';
        self::assertFalse($this->fixture->config(['directory' => $directory])->valid());
        $broker = ['url' => 'https://root.example.test/wp-json/avpvh-ai/v1/broker', 'site' => 'wrong', 'secret_file' => $this->fixture->secretFile];
        self::assertFalse($this->fixture->config(['broker' => $broker])->valid());
        $broker['site'] = 'root';
        self::assertTrue($this->fixture->config(['broker' => $broker])->valid());
        self::assertFalse($this->fixture->config(['broker_sites' => ['missing' => ['secret_file' => $this->fixture->secretFile]]])->valid());
    }
    public function testSubjectRequestsCanBeApprovedWithoutLocalIdGrants(): void {
        $tree = KeyDirectory::configured($this->fixture->config(), $this->fixture->directory());
        $controller = new Geweb\AISearch\KeyManagementController($tree);
        $store = new SharedKeyStore();
        $key = $store->addKey('Branch', 'tenant:branch', 'fixture-key', 3);
        $_POST = ['node' => 'tenant:leaf', 'note' => 'Fixture request'];
        $GLOBALS['security_user'] = 2;
        try { $controller->ajaxRequest(); } catch (RuntimeException $error) { self::assertSame('JSON success', $error->getMessage()); }
        $request = (new Geweb\AISearch\KeyAccessRequests())->all()[0];
        self::assertSame('alice', $request['subject']);
        $fields = ['request_id' => $request['id'], 'key_id' => $key];
        $controller->runAdminOperation(3, 'approve', static fn(string $name): string => $fields[$name] ?? '');
        self::assertSame('subject', $store->grantsOf($key)[0]['type']);
        self::assertSame('alice', $store->grantsOf($key)[0]['target']);
        $_POST = [];
    }
    public function testDuplicateGroupsAndUnsupportedIdentitiesFailClosed(): void {
        $source = new LdapTreeSource($this->fixture->config(), $this->fixture->directory());
        $GLOBALS['security_user_meta'][2]['avpvh_directory_subject'] = 'malformed';
        self::assertNull($source->identity(2));
        self::assertSame([], $source->membersOf('ws:board'));
        self::assertNull($this->fixture->directory()->membersOfGroup('missing'));
        $this->fixture->entries['cn=duplicate,dc=other'] = $this->fixture->entries['cn=leaf-members,dc=example'];
        self::assertNull($this->fixture->directory()->groupsOf('uid=alice,dc=example'));
    }

    public function testRepeatedConfigurationLoadsReturnAndValidateTheCurrentArray(): void {
        $path = ABSPATH . 'wp-content/avpvh-ai-tenants.php';
        $fixture = $this->fixture->config();
        $data = ['site_tenant' => 'root', 'tenants' => $fixture->get('tenants'), 'directory' => $fixture->get('directory')];
        try {
            file_put_contents($path, '<?php return ' . var_export($data, true) . ';');
            self::assertSame('root', KeyTenantConfig::current()->get('site_tenant'));
            self::assertSame('root', KeyTenantConfig::current()->get('site_tenant'));
            $data['site_tenant'] = 'branch';
            file_put_contents($path, '<?php return ' . var_export($data, true) . ';');
            self::assertSame('branch', KeyTenantConfig::current()->get('site_tenant'));
        } finally {
            unlink($path);
        }
    }

}
