<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Injectable LDAP I/O; null denotes an error, never a partial result. */
interface LdapAdapter {
    public function search(string $base, string $filter, array $attributes, bool $baseOnly = false): ?array;
}
