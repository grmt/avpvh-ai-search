<?php
namespace Geweb\AISearch;

defined('ABSPATH') || exit;

/** A local workspace or directory-backed portion of the group tree. */
interface KeyTreeSource {
    public function nodes(): array;
    public function memberNodes(int $userId): array;
    public function directAdminNodes(int $userId): array;
    /** @return array<string,string> Typed reference (user:id or subject:uid) => label. */
    public function membersOf(string $node): array;
}
