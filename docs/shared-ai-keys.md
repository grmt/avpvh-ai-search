# Directory-backed shared AI keys

Without `wp-content/avpvh-ai-tenants.php`, shared keys continue to use local
workspaces or the AV-PvH Members tenant chain. The new configuration is an
operator-owned PHP file outside the plugin; never accept its path from HTTP.

Example root configuration (all identities and addresses here are fictitious):

```php
<?php
return [
    'site_tenant' => 'root',
    'directory' => [
        'url' => 'ldaps://directory.example.test',
        'bind_dn' => 'cn=reader,dc=example',
        'base_dn' => 'dc=example',
        'bind_password_file' => '/run/secrets/ai_directory_password',
    ],
    'tenants' => [
        'root' => ['parent' => '', 'label' => 'Root', 'admin_group' => 'root-admins',
            'member_group' => 'root-members', 'site' => 'https://root.example.test'],
        'branch' => ['parent' => 'root', 'label' => 'Branch', 'admin_group' => 'branch-admins',
            'member_group' => 'branch-members', 'site' => 'https://branch.example.test'],
    ],
];
```

Use a read-only bind account, globally unique UIDs and unique group CNs under
the search base. LDAP without TLS is intended only for a trusted private
container network; remote connections must use verified TLS. Confirm actual
OU/group names before installing a configuration on production. Bind referrals
are disabled and searches have time, size and recursion limits. Exhausted
limits invalidate the expansion.

The user's `avpvh_directory_subject` meta maps to the UID; without it, an exact,
unambiguous email lookup can identify the account on the root. Successful local
identity/group lookups are cached for five minutes. Revocation of LDAP membership
can therefore take up to five minutes. No stale cache is served after expiry.
Directory failures deny directory entitlements; local workspace use remains
available. Invalid configuration shows an administrator notice.

Group admins manage descendants of their groups. WordPress administrators
retain management access to all configured groups. Subject grants require
current directory membership below the key's owning group; local user grants
retain their existing meaning. LDAP members can receive a grant without a
WordPress account on the root.

Run the unit suite with development Composer dependencies installed:
`vendor/bin/phpunit`. Directory fixtures contain no real member information.
The handoff plan lists production discovery and rollout separately; installing
this plugin does not mount secrets or modify LDAP or server containers.
