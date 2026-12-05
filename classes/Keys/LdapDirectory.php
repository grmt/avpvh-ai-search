<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** Read-only person lookup and bounded expansion of nested directory groups. */
class LdapDirectory {
    private const ATTRIBUTES = ['uid', 'displayName', 'cn', 'objectClass', 'member'];
    private bool $failed = false;
    public function __construct(private LdapAdapter $adapter, private string $base) {}
    public function failed(): bool { return $this->failed; }

    /** RFC 4515 filter escaping, also usable when the LDAP extension is absent. */
    public static function escape(string $value): string {
        return str_replace(['\\', '*', '(', ')', "\0"], ['\\5c', '\\2a', '\\28', '\\29', '\\00'], $value);
    }

    private function search(string $base, string $filter, bool $baseOnly = false): ?array {
        $rows = $this->adapter->search($base, $filter, self::ATTRIBUTES, $baseOnly);
        $this->failed = $this->failed || $rows === null;
        return $rows;
    }

    public function findByUid(string $uid): ?array { return $this->person('uid', $uid); }
    public function findByEmail(string $email): ?array { return $this->person('mail', $email); }
    private function person(string $attribute, string $value): ?array {
        $rows = $this->search($this->base, '(&(objectClass=inetOrgPerson)(' . $attribute . '=' . self::escape($value) . '))');
        return $rows !== null && count($rows) === 1 ? $this->normalizePerson($rows[0]) : null;
    }

    private function normalizePerson(array $row): ?array {
        $uid = $row['uid'][0] ?? '';
        if (!is_string($uid) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D', $uid) || empty($row['dn'])) {
            return null;
        }
        return ['uid' => $uid, 'dn' => $row['dn'], 'name' => (string) ($row['displayname'][0] ?? $uid)];
    }

    /** All groups containing a person, including groups containing those groups. */
    public function groupsOf(string $dn): ?array {
        $queue = [[$dn, 0]];
        $seen = [];
        $groups = [];
        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);
            if (isset($seen[strtolower($current)])) {
                continue;
            }
            $seen[strtolower($current)] = true;
            $rows = $this->search($this->base, '(&(objectClass=groupOfNames)(member=' . self::escape($current) . '))');
            if ($rows === null || count($seen) > 2000) {
                return null;
            }
            foreach ($rows as $row) {
                if (!$this->enqueueGroup($row, $depth, $seen, $queue, $groups)) {
                    return null;
                }
            }
        }
        return array_values(array_unique($groups));
    }

    private function enqueueGroup(array $row, int $depth, array $seen, array &$queue, array &$groups): bool {
        $dn = (string) ($row['dn'] ?? '');
        $cn = strtolower((string) ($row['cn'][0] ?? ''));
        if ($dn === '' || $cn === '') {
            return false;
        }
        $matches = $this->search($this->base, '(&(objectClass=groupOfNames)(cn=' . self::escape($cn) . '))');
        if ($matches === null || count($matches) !== 1) {
            return false;
        }
        $groups[] = $cn;
        $withinDepth = $depth < 10 || isset($seen[strtolower($dn)]);
        if ($withinDepth && !isset($seen[strtolower($dn)])) {
            $queue[] = [$dn, $depth + 1];
        }
        return $withinDepth && count($queue) <= 2000;
    }

    /** Expand one uniquely named group to people, discarding partial results. */
    public function membersOfGroup(string $cn): ?array {
        $rows = $this->search($this->base, '(&(objectClass=groupOfNames)(cn=' . self::escape($cn) . '))');
        if ($rows === null || count($rows) !== 1) {
            return null;
        }
        return $this->expandMembers($rows[0]);
    }

    private function expandMembers(array $group): ?array {
        $queue = [[$group, 0]];
        $seen = [];
        $people = [];
        while ($queue !== []) {
            [$row, $depth] = array_shift($queue);
            $dn = strtolower((string) ($row['dn'] ?? ''));
            if (isset($seen[$dn])) {
                continue;
            }
            $seen[$dn] = true;
            if (count($seen) > 2000 || !$this->expandRow($row, $depth, $seen, $queue, $people)) {
                return null;
            }
        }
        return $people;
    }

    private function expandRow(array $row, int $depth, array $seen, array &$queue, array &$people): bool {
        $members = $row['member'] ?? [];
        unset($members['count']);
        foreach ($members as $dn) {
            if (preg_match('/^cn=vacant,/i', $dn) || isset($seen[strtolower($dn)])) {
                continue;
            }
            if ($depth >= 10 || count($queue) + count($people) > 2000) {
                return false;
            }
            $rows = $this->search($dn, '(objectClass=*)', true);
            if ($rows === null || count($rows) !== 1 || !$this->addMember($rows[0], $depth, $queue, $people)) {
                return false;
            }
        }
        return true;
    }

    private function addMember(array $row, int $depth, array &$queue, array &$people): bool {
        $classes = array_map('strtolower', array_filter($row['objectclass'] ?? [], 'is_string'));
        if (in_array('groupofnames', $classes, true)) {
            $queue[] = [$row, $depth + 1];
        } elseif (in_array('inetorgperson', $classes, true)) {
            $person = $this->normalizePerson($row);
            if ($person === null || isset($people[$person['uid']]) && $people[$person['uid']]['dn'] !== $person['dn']) {
                return false;
            }
            $people[$person['uid']] = $person;
        }
        return true;
    }
}
