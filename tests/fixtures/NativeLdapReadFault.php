<?php
namespace Geweb\AISearch;

/** Inject failures at the native I/O boundary while other reads use real LDAP. */
function ldap_get_entries($connection, $result) {
    $fault = $GLOBALS['test_native_ldap_entries_fault'] ?? '';
    if ($fault === 'false') {
        return false;
    }
    if ($fault === 'throw') {
        throw new \RuntimeException('Fixture LDAP decoding failure.');
    }
    return \ldap_get_entries($connection, $result);
}
