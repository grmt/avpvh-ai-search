<?php
declare(strict_types=1);
use Geweb\AISearch\{LdapDirectory, NativeLdapAdapter};
use PHPUnit\Framework\TestCase;

/** Optional real LDAP test; run only against a disposable fixture container. */
final class NativeLdapIntegrationTest extends TestCase {
    private $connection = null;
    private string $secretFile = '';
    private array $added = [];
    private const BASE = 'ou=ai-fixtures,dc=example,dc=test';

    protected function setUp(): void {
        $url = getenv('AI_TEST_LDAP_URL');
        if (!$url || !extension_loaded('ldap')) {
            self::markTestSkipped('Set AI_TEST_LDAP_URL and load ext-ldap for the disposable LDAP fixture.');
        }
        require_once __DIR__ . '/fixtures/NativeLdapReadFault.php';
        $this->connection = ldap_connect($url);
        ldap_set_option($this->connection, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($this->connection, LDAP_OPT_NETWORK_TIMEOUT, 3);
        self::assertTrue(ldap_bind($this->connection, 'cn=admin,dc=example,dc=test', 'fixture-only-password'));
        $this->secretFile = tempnam(sys_get_temp_dir(), 'ai-ldap-password-');
        file_put_contents($this->secretFile, 'fixture-only-password');
        $this->add(self::BASE, ['objectClass' => ['organizationalUnit'], 'ou' => 'ai-fixtures']);
        $this->add('uid=alice,' . self::BASE, ['objectClass' => ['inetOrgPerson'], 'uid' => 'alice', 'cn' => 'Alice', 'sn' => 'Fixture', 'displayName' => 'Alice Fixture', 'mail' => 'shared@example.test']);
        $this->add('uid=other,' . self::BASE, ['objectClass' => ['inetOrgPerson'], 'uid' => 'other', 'cn' => 'Other', 'sn' => 'Fixture', 'mail' => 'shared@example.test']);
        $this->add('cn=leaf,' . self::BASE, ['objectClass' => ['groupOfNames'], 'cn' => 'leaf', 'member' => ['uid=alice,' . self::BASE, 'cn=root,' . self::BASE]]);
        $this->add('cn=root,' . self::BASE, ['objectClass' => ['groupOfNames'], 'cn' => 'root', 'member' => ['cn=leaf,' . self::BASE, 'cn=vacant,' . self::BASE]]);
    }
    private function add(string $dn, array $attributes): void {
        self::assertTrue(ldap_add($this->connection, $dn, $attributes));
        $this->added[] = $dn;
    }
    protected function tearDown(): void {
        unset($GLOBALS['test_native_ldap_entries_fault']);
        if ($this->connection !== null) {
            foreach (array_reverse($this->added) as $dn) { ldap_delete($this->connection, $dn); }
            ldap_unbind($this->connection);
        }
        if ($this->secretFile !== '') { unlink($this->secretFile); }
    }
    public function testNativeReadBindNestedCyclesAmbiguityAndFailures(): void {
        $config = ['url' => getenv('AI_TEST_LDAP_URL'), 'bind_dn' => 'cn=admin,dc=example,dc=test', 'bind_password_file' => $this->secretFile];
        $adapter = new NativeLdapAdapter($config);
        $directory = new LdapDirectory($adapter, self::BASE);
        self::assertSame('Alice Fixture', $directory->findByUid('alice')['name']);
        self::assertNull($directory->findByEmail('shared@example.test'));
        self::assertEqualsCanonicalizing(['leaf', 'root'], $directory->groupsOf('uid=alice,' . self::BASE));
        self::assertSame(['alice'], array_keys($directory->membersOfGroup('root')));
        self::assertNull($adapter->search('dc=missing', '(objectClass=*)', ['cn']));
        file_put_contents($this->secretFile, 'wrong-password');
        $refused = new NativeLdapAdapter($config);
        self::assertNull($refused->search(self::BASE, '(objectClass=*)', ['cn']));
        self::assertNull($refused->search(self::BASE, '(objectClass=*)', ['cn']));
    }
    public function testInvalidConnectionAndRemovedSecretFailClosedWithoutRetry(): void {
        $config = ['url' => 'invalid://fixture', 'bind_dn' => 'cn=admin,dc=example,dc=test', 'bind_password_file' => $this->secretFile];
        $invalid = new NativeLdapAdapter($config);
        self::assertNull(@$invalid->search(self::BASE, '(objectClass=*)', ['cn']));
        $config['url'] = getenv('AI_TEST_LDAP_URL');
        $config['bind_password_file'] .= '.removed';
        $missingSecret = new NativeLdapAdapter($config);
        self::assertNull($missingSecret->search(self::BASE, '(objectClass=*)', ['cn']));
        self::assertNull($missingSecret->search(self::BASE, '(objectClass=*)', ['cn']));
    }
    public function testNativeDecodeFailuresReturnNoRowsAndReleaseTheResult(): void {
        $adapter = new NativeLdapAdapter(['url' => getenv('AI_TEST_LDAP_URL'), 'bind_dn' => 'cn=admin,dc=example,dc=test', 'bind_password_file' => $this->secretFile]);
        foreach (['false', 'throw'] as $fault) {
            $GLOBALS['test_native_ldap_entries_fault'] = $fault;
            self::assertNull($adapter->search(self::BASE, '(objectClass=inetOrgPerson)', ['uid']));
            unset($GLOBALS['test_native_ldap_entries_fault']);
            self::assertCount(2, $adapter->search(self::BASE, '(objectClass=inetOrgPerson)', ['uid']), 'a failed decode must leave the connection usable');
        }
    }

}
