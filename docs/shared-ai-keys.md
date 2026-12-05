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

## Child sites and the root broker

On the root, add a per-site allowlist alongside `directory` and `tenants`:

```php
'broker_sites' => [
    'branch' => ['secret_file' => '/run/secrets/ai_broker_branch'],
],
```

On the child, use the same tenant map, set `site_tenant` to `branch`, omit the
`directory` block and add:

```php
'broker' => [
    'url' => 'https://root.example.test/wp-json/avpvh-ai/v1/broker',
    'site' => 'branch',
    'secret_file' => '/run/secrets/ai_broker_branch',
],
```

Use a separate random secret of at least 32 bytes per child. Mount the matching
file only on that child and the root. Keep TLS verification enabled, including
for an internal root-vhost URL. Do not configure redirects. Keep the clocks
synchronized: signed requests tolerate at most five minutes of skew. The child
is trusted to assert its locally authenticated user's directory subject; the
root verifies membership in the calling site's tenant subtree independently.
A compromised child can impersonate subjects within that scope.

The root exposes POST-only `/keys`, `/generate` and `/requests`. Each request
signs the exact JSON bytes, method, REST route, timestamp, site and a fresh random
nonce. Atomic database nonce claims reject replay across PHP workers. Authentication
errors return a generic 401; authorization and generation failures expose no
key hints or upstream diagnostics. Only text contents, system instructions and
the structured output configuration are accepted for generation. Store, upload,
streaming, cached content and external file-reference operations are denied.

The child caches only key/request-node metadata for five minutes. Generation
always rechecks the root grant and directory membership. Broker choices use
`b:<key id>` and keep the upstream API key on the root. A missing selected key
or unavailable configured provider produces an error before a site-key fallback.
An ambiguous generation timeout is never automatically resubmitted by the child.
Passage retrieval and source filtering stay on the child.

The root records actual upstream token usage, including thinking tokens, per
key/site/subject. The child skips broker entries in its local usage ledger.
Access requests are stored on the root with a canonical directory subject and
can be approved without creating a root WordPress account. Existing local
requests and user grants keep working. Schema upgrades run lazily on the first
ledger/replay operation after updating the plugin; existing usage is preserved.
Uninstall follows the existing preserve-data setting and removes the added
schema/options when full cleanup is selected.

## Native LDAP integration check

Start a disposable local OpenLDAP fixture, using the image's standard
`dc=example,dc=test` naming context:

```bash
docker run --rm -d --name avpvh-ai-ldap-fixture \
  -p 127.0.0.1:13891:389 -e LDAP_ORGANISATION=Example \
  -e LDAP_DOMAIN=example.test -e LDAP_ADMIN_PASSWORD=fixture-only-password \
  -e LDAP_TLS=false osixia/openldap:1.5.0 --copy-service
AI_TEST_LDAP_URL=ldap://127.0.0.1:13891 vendor/bin/phpunit \
  --filter NativeLdapIntegrationTest
docker stop avpvh-ai-ldap-fixture
```

The test requires `ext-ldap`. Its known password belongs only to that loopback
fixture, never a real directory. It creates and removes `ou=ai-fixtures`, tests
real binds, nested groups, cycles, placeholder members, ambiguous email and
failed operations. Without the environment variable it is skipped. Ordinary
broker integration tests run the root and child together in-process without
external services or paid API calls.

For rollback, disable child broker use before removing root configuration.
Keep ledger data and new columns; subject grants are inactive without a directory
source. Ask affected users to select an available local or personal key.
