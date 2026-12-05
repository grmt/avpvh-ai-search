<?php
declare(strict_types=1);
use Geweb\AISearch\{KeyAccessRequests, KeyDirectory, KeyManagementController, KeyManagementView, KeyTenantConfig, KeyUsageLedger, LdapTreeSource, SharedKeyStore};
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

/** Directory failures must never leave cached, partial or ambiguous privileges. */
final class LdapFailurePathsTest extends TestCase {
    private KeyDirectoryFixture $fixture;
    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/KeyDirectoryFixture.php';
        $this->fixture = new KeyDirectoryFixture();
        $GLOBALS['security_user_meta'] = [];
        $GLOBALS['security_user_emails'] = [7 => 'alice@example.test'];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['security_caps'] = [1 => ['manage_options' => true]];
        $GLOBALS['security_users'] = [];
        $GLOBALS['avpvh_test_options'] = [KeyUsageLedger::SCHEMA_OPTION => '2'];
        $GLOBALS['wpdb'] = new wpdb();
    }
    protected function tearDown(): void {
        $GLOBALS['security_user_emails'] = [];
        $GLOBALS['security_transients'] = [];
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
    }
    public function testEmailFallbackCachesOnlyUniqueAccountsAndExpiresClosed(): void {
        $source = new LdapTreeSource($this->fixture->config(), $this->fixture->directory());
        self::assertSame('alice', $source->identity(7)['subject']);
        self::assertContains('tenant:leaf', $source->memberNodes(7));
        foreach ($GLOBALS['security_transients'] as &$entry) { $entry['expires'] = 1; }
        unset($entry);
        $this->fixture->person('other', 'Other', 'alice@example.test');
        self::assertNull($source->identity(7), 'ambiguous email cannot reuse the expired identity');
        self::assertSame([], $source->memberNodes(7));
        self::assertSame([], $source->directAdminNodes(7));
        self::assertNull($source->identity(8), 'an account without metadata or email has no directory identity');
        $this->fixture->unavailable = true;
        self::assertSame([], $source->membersOf('tenant:root'), 'a group read error lists no partial grant targets');
    }
    public function testDiamondGroupMembershipDeduplicatesBothDirections(): void {
        $this->fixture->group('left', ['cn=leaf-members,dc=example']);
        $this->fixture->group('right', ['cn=leaf-members,dc=example']);
        $this->fixture->group('diamond', ['cn=left,dc=example', 'cn=right,dc=example']);
        $directory = $this->fixture->directory();
        $groups = $directory->groupsOf('uid=alice,dc=example');
        self::assertSame(1, count(array_keys($groups, 'diamond', true)));
        self::assertSame(['alice'], array_keys($directory->membersOfGroup('diamond')));
        self::assertFalse($directory->failed());
    }
    public function testMalformedPeopleAndMissingGroupDnsDiscardAllResults(): void {
        $this->fixture->entries['uid=alice,dc=example']['uid'] = ['invalid/uid'];
        $directory = $this->fixture->directory();
        self::assertNull($directory->findByUid('invalid/uid'));
        self::assertNull($directory->membersOfGroup('leaf-members'));
        $this->fixture->entries['cn=leaf-members,dc=example']['dn'] = '';
        self::assertNull($directory->groupsOf('uid=alice,dc=example'));
    }
    public function testDuplicateUidsInDifferentDnsCannotBecomeGrantTargets(): void {
        $this->fixture->person('alias', 'Alias', 'alias@example.test');
        $this->fixture->entries['uid=alias,dc=example']['uid'] = ['alice'];
        $this->fixture->group('ambiguous', ['uid=alice,dc=example', 'uid=alias,dc=example']);
        self::assertNull($this->fixture->directory()->membersOfGroup('ambiguous'));
    }
    public function testInvalidTenantIdsAndBrokerSecretShapesAreRejected(): void {
        $good = $this->fixture->config();
        $tenants = $good->get('tenants');
        $tenants['BadTenant'] = $tenants['leaf'];
        self::assertFalse($this->fixture->config(['tenants' => $tenants])->valid());
        self::assertFalse($this->fixture->config(['broker_sites' => 'invalid'])->valid());
        file_put_contents($this->fixture->secretFile, 'short');
        self::assertFalse($this->fixture->config(['broker_sites' => ['leaf' => ['secret_file' => $this->fixture->secretFile]]])->valid());
        self::assertFalse($this->fixture->config(['broker' => ['site' => 'root', 'url' => 'https://root.example.test/wp-json/avpvh-ai/v1/broker', 'secret_file' => $this->fixture->secretFile]])->valid());
    }
    public function testApprovalRechecksMembershipAfterRequestWasFiled(): void {
        $tree = KeyDirectory::configured($this->fixture->config(), $this->fixture->directory());
        $store = new SharedKeyStore();
        $key = $store->addKey('Root', 'tenant:root', 'fixture-key', 1);
        $requests = new KeyAccessRequests();
        $id = $requests->add(0, 'tenant:leaf', 'Fixture', 'alice', 'leaf');
        $this->fixture->entries['cn=leaf-members,dc=example']['member'] = [];
        $controller = new KeyManagementController($tree, $store, $requests);
        $fields = ['request_id' => $id, 'key_id' => $key];
        try {
            $controller->runAdminOperation(1, 'approve', static fn(string $name): string => $fields[$name] ?? '');
            self::fail('An account removed from its group must not receive a grant.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('This member no longer belongs to the group.', $error->getMessage());
        }
        self::assertSame([], $store->grants());
        self::assertSame(KeyAccessRequests::PENDING, $requests->find($id)['status']);
    }
    public function testSubjectGrantLabelsAreEscapedOnTheManagementPage(): void {
        $this->fixture->entries['uid=alice,dc=example']['displayname'] = ['<script>fixture</script>'];
        $tree = KeyDirectory::configured($this->fixture->config(), $this->fixture->directory());
        $store = new SharedKeyStore();
        $key = $store->addKey('Root', 'tenant:root', 'fixture-key', 1);
        $store->grant($key, SharedKeyStore::GRANT_SUBJECT, 'alice', 1);
        $store->grant($key, SharedKeyStore::GRANT_GROUP, 'tenant:root', 1);
        ob_start();
        (new KeyManagementView($tree, $store, new KeyAccessRequests()))->render(1, 'fixture-action', '');
        $html = (string) ob_get_clean();
        self::assertStringContainsString('&lt;script&gt;fixture&lt;/script&gt; (alice)', $html);
        self::assertStringContainsString('Group Root and below', $html);
        self::assertStringNotContainsString('<script>fixture</script>', $html);
        self::assertStringNotContainsString('fixture-key', $html);
    }
}
