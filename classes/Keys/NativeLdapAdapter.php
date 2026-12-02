<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** One bounded, read-only LDAP connection per request. */
class NativeLdapAdapter implements LdapAdapter {
    private $connection = null;
    private bool $attempted = false;
    public function __construct(private array $config) {}

    private function connect(): bool {
        if ($this->attempted) {
            return $this->connection !== null;
        }
        $this->attempted = true;
        if (function_exists('ldap_connect')) {
            $this->bind();
        }
        return $this->connection !== null;
    }

    private function bind(): void {
        try {
            $connection = ldap_connect($this->config['url']);
            if ($connection === false) {
                return;
            }
            ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
            ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, 5);
            ldap_set_option($connection, LDAP_OPT_TIMELIMIT, 5);
            if (@ldap_bind($connection, $this->config['bind_dn'], KeyTenantConfig::readSecret($this->config['bind_password_file']))) {
                $this->connection = $connection;
            } else {
                ldap_unbind($connection);
            }
        } catch (\Throwable $error) {
            $this->connection = null;
        }
    }

    public function search(string $base, string $filter, array $attributes, bool $baseOnly = false): ?array {
        if (!$this->connect()) {
            return null;
        }
        try {
            return $this->read($base, $filter, $attributes, $baseOnly);
        } catch (\Throwable $error) {
            return null;
        }
    }

    private function read(string $base, string $filter, array $attributes, bool $baseOnly): ?array {
        $result = $baseOnly
            ? @ldap_read($this->connection, $base, $filter, $attributes, 0, 2000, 5)
            : @ldap_search($this->connection, $base, $filter, $attributes, 0, 2000, 5);
        if ($result === false || !ldap_parse_result($this->connection, $result, $code) || $code !== 0) {
            return null;
        }
        $entries = ldap_get_entries($this->connection, $result);
        if ($entries === false) {
            ldap_free_result($result);
            return null;
        }
        $rows = [];
        for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
            $rows[] = $entries[$i];
        }
        ldap_free_result($result);
        return $rows;
    }

    public function __destruct() {
        if ($this->connection !== null) {
            ldap_unbind($this->connection);
        }
    }
}
