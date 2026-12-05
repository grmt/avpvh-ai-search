# Plan: shared Gemini keys from LDAP, across Rechtspreker sites

Status: implementation handoff, completed 2026-12-02. Phase A is on
`feature/shared-group-keys`, commit `84cdea3`, in PR #40. Check its current
status before branching; merge approval belongs to the owner. Phase C production
LDAP assumptions still require step 0. Phase B depends on phase C. Written for
Codex or Gemini; read `AGENTS.md` and `GEMINI.md` first.

The preceding request was to write this plan. This document does not authorize
merging, releasing, deploying, changing server configuration, or restarting
containers. Implement each phase only when asked to build it; local fixtures
and isolated tests can be prepared without production infrastructure changes.

## Goal

Group admins pay for other people's AI answers with a shared Gemini key.
Two things are still missing:

- **Phase C:** the group tree, members and group admins come from OpenLDAP,
  read recursively by the root site (rechtspreker.nl) itself.
- **Phase B:** a key on the root site also works on the sites below it
  (vve.rechtspreker.nl, vp40-42.vve.rechtspreker.nl). The key never leaves
  the root site.

Each user still uses exactly one key, and only group admins see usage and
costs. These rules come from phase A and must keep holding.

## What exists after phase A (PR #40)

All of these are in `classes/Keys/` unless a path is given:

| Class | Role |
|---|---|
| `KeyDirectory` | The group tree. Node ids are `tenant:<tenant_id>` and `ws:<workspace_id>`. Its methods: `lineage`, `isWithin`, `memberNodes`, `adminNodes` (recursive downwards) and `membersWithin`. Sources: AV-PvH Members tenant config (a single chain: the site plus its ancestors) or flat (workspaces only). |
| `SharedKeyStore` | Keys, stored encrypted in the option `geweb_aisearch_shared_keys`, plus grants (`group` or `user`). |
| `KeyAccessRequests` | Members ask a group for access; an admin of that group or of a group above it decides. |
| `KeyResolver` | Shared keys that reach a user through the tree. Holds the user's one pick (user meta `geweb_aisearch_active_key`); `resolve()` returns it. |
| `KeyUsageLedger` | The table `{prefix}geweb_ai_key_usage`: key, user, kind, model, tokens and cost. Only shared keys are recorded. |
| `KeyManagementController` / `KeyManagementView` | The page `?geweb_ai_keys=manage`, for group admins only. |
| `UserKeyChoiceView` | In the 🔑 "Your Gemini key" panel: pick a key, request access, and a link to the management page. |
| `classes/Providers/ProviderFactory.php` | `makeForCurrentUser()` builds `Gemini($apiKey, new PassageContext())` with the resolved key. `lastKeyId()` feeds the ledger. |

Answers from a user's own key or a shared key come from the site's own
Meilisearch passage index (`PassageContext`), never from the Gemini
File Search store.

## Ground rules for the agent

- Follow `AGENTS.md`:
  - SonarCloud: cognitive complexity ≤ 15, at most 20 methods per class, at most 3 returns per method, and form fields have labels.
  - New-code coverage ≥ 80%.
  - WordPress Plugin Check has no errors. Exception messages need the file-level `phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped` note used elsewhere.
- PHP 8.4, namespace `Geweb\AISearch`. New classes go in `classes/Keys/`; the glob autoloader picks them up.
- Unit tests:
  - First verify the runtime with `uname -a`, `pwd`, `which node`, and
    `node -p "process.platform"`, as required by `AGENTS.md`.
  - Install development dependencies in a scratch copy with PHP 8.4+ and
    Composer, including the extensions required by PHPUnit (`dom`, `mbstring`,
    `xml`, `xmlwriter`). The shipped `vendor/` is not a test installation.
    A bare `php:8.4-cli` image is insufficient unless those extensions and
    development dependencies are installed. Run `vendor/bin/phpunit` from the
    scratch copy; follow the shared CI workflow for its test image/setup.
  - Run `npm run lint` after JavaScript changes; use the repository's shared
    plugin-check and quality jobs for PHP standards and new-code coverage.
  - Stubs live in `tests/security-stubs.php`, `tests/bootstrap.php` and `tests/scripted-wpdb.php`.
- Browser tests: `npx wp-env start`, then `E2E_MEILISEARCH=1 npm run test:e2e -- --project=desktop` (see `tests/e2e/README.md`).
- The repository is public:
  - No secrets, hostnames of private services, member names or e-mail addresses in code, tests, commits or PR texts.
  - Keep security wording general.
  - Use fictitious test accounts only.
- Never print, log or return a Gemini key or an LDAP password. Log only ids and hashed subjects.
- One PR per phase, from a feature branch, squash-merged with a short message. Do not merge yourself: the owner approves every merge.
- Do not touch `docs/presentatie-bestuur-avpvh.pptx` or its lock file.
- Infrastructure (`/opt/docker/scripts` on the server, a separate repository) changes only with the owner's explicit OK. See phase D.

## Step 0 — discover the directory (read only)

The exact LDAP layout has not been confirmed from inside the directory yet.
Before writing phase C code:

1. On the server, from a container that has the tenant-reader secret, list
   only DNs and group names, with no member values:
   ```
   ldapsearch -x -H ldap://openldap:1389 -D cn=tenant-reader,dc=nl -y <secret file> \
     -b ou=rechtspreker,dc=nl -LLL "(|(objectClass=organizationalUnit)(objectClass=groupOfNames))" dn cn
   ```
   Also count, per group, how many `member` values point to other groups:
   `member` DNs that start with `cn=` and lie under an `ou=groups`.
2. Record the result in the appendix of this file:
   - the OU tree;
   - the admin group and member group per OU, e.g. `rsp-vve-admins` and `vve-leden`;
   - whether groups are nested.

   No people, no e-mail addresses.
3. If the layout differs from what is assumed below, adjust this plan and
   ask the owner before building.

Assumed layout, taken from `openldap-bootstrap.ldif` and `PLAN-rsp-tenant-hierarchy.md` in the server scripts:

```text
dc=nl
└── ou=rechtspreker            tenant rsp            admins: rsp-admins
    └── ou=vve                 tenant rsp_vve        admins: rsp-vve-admins
        └── ou=vp40-42         tenant rsp_vve_vp4042 admins: rsp-vve-vp4042-admins, members: vp4042-leden
```

- Every OU has an `ou=people` and an `ou=groups`.
- Groups are `groupOfNames`; `cn=vacant,...` is a placeholder member that is not a person.
- People can live in another subtree (for example `ou=avpvh`).
- The read-only account `cn=tenant-reader,dc=nl` can read people and groups anywhere, but no passwords.

## Phase C — the tree from LDAP on the root site

### Configuration

The root site gets one file, `wp-content/avpvh-ai-tenants.php`, which returns the tenants explicitly. A parent relation is metadata, never derived from a host name:

```php
return [
    'directory' => [
        'url' => 'ldap://openldap:1389',
        'bind_dn' => 'cn=tenant-reader,dc=nl',
        'bind_password_file' => '/run/secrets/openldap_tenant_reader_password',
        'base_dn' => 'dc=nl',
    ],
    'site_tenant' => 'rsp', // Explicitly identifies this site's workspace parent.
    'tenants' => [
        'rsp' => ['parent' => '', 'label' => 'Rechtspreker', 'admin_group' => 'rsp-admins', 'member_group' => 'rsp-leden', 'site' => 'https://rechtspreker.nl'],
        'rsp_vve' => ['parent' => 'rsp', 'label' => 'VvE', 'admin_group' => 'rsp-vve-admins', 'member_group' => 'vve-leden', 'site' => 'https://vve.rechtspreker.nl'],
        'rsp_vve_vp4042' => ['parent' => 'rsp_vve', 'label' => 'VP40-42', 'admin_group' => 'rsp-vve-vp4042-admins', 'member_group' => 'vp4042-leden', 'site' => 'https://vp40-42.vve.rechtspreker.nl'],
    ],
];
```

Fill in the group names from step 0.

Validation runs on every load, and anything invalid means no LDAP tree:
- tenant ids match `^[a-z0-9]+(?:_[a-z0-9]+)*$`;
- every parent exists and there are no cycles;
- group names match `^[a-z0-9][a-z0-9._-]{0,63}$`;
- the URLs are https;
- `site_tenant` exists in the tenant map;
- each referenced admin/member group resolves unambiguously under the configured
  base DN; use exact DNs in configuration instead if step 0 finds duplicate CNs;
- when a `directory` block is configured, its password file is readable,
  nonempty, and its content is never included in validation messages;
- directory URLs use only `ldap` or `ldaps`; use LDAP only on the private container
  network, otherwise verified TLS; disable referrals and set connection/search
  timeouts.

Load only the fixed `WP_CONTENT_DIR . '/avpvh-ai-tenants.php'` path, never a
request-supplied path. Catch load/type/validation failures and show a generic
notice on the plugin's admin page. If the file is missing, keep phase A's
behaviour. A present but invalid file disables LDAP/broker entitlements instead
of silently restoring cached directory rights. Local workspace/own-key use can
continue; configuration failure must not grant access through another source.

### Code

1. **Generalise `KeyDirectory` to a tree source.** Add an interface `KeyTreeSource` with:
   - `nodes(): array<string,array{label,parent}>`;
   - `memberNodes(int $userId): array`;
   - `directAdminNodes(int $userId): array`;
   - `membersOf(string $node): array<string,string>` (typed member reference => name).

   Use `user:<WordPress id>` for local members and `subject:<uid>` for directory
   members, so numeric UIDs cannot collide with local ids. Keep the existing
   `membersWithin(): array<int,string>` contract for current callers, and add
   `memberTargetsWithin(): array<string,string>` for the grant picker; adapt
   management callers explicitly. Do not silently change integer-keyed APIs.

   Then:
   - `KeyDirectory` keeps its public methods and recursion, and takes one or more sources.
   - The current tenant-config chain and the flat workspaces become two sources.
   - Workspace nodes (`ws:*`) always come from the local site and hang under that site's own tenant node.
   - Preserve existing constructor call sites/tests while introducing source
     injection (an optional parameter or factory). LDAP replaces the legacy
     tenant-chain source when configured; it does not duplicate its nodes.
   - Keep the existing tests green. Phase A's behaviour must not change when
     `avpvh-ai-tenants.php` is missing.
2. **`LdapDirectory`** (read only, with the `ldap` extension). Follow the pattern of AV-PvH Members' `AVPVH_Tenant_Directory`: bind once per request, `ldap_escape`, size limits, and failures reported as a status, never thrown to the page.
   - `findByUid(string $uid)` and `findByEmail(string $email)` each return exactly
     one `inetOrgPerson`. Treat ambiguity as not found. Require unique UIDs
     across the search base; never strip a tenant prefix from identity meta and
     assume that the remainder is globally unique without checking.
   - Compare and escape DNs using LDAP-aware operations, not suffix string
     comparisons or comma splitting. Detect people/groups by object class;
     `cn=` alone does not identify a group. Disable referrals. Bound searches,
     time, result counts and recursion; a limit/error invalidates the whole
     expansion, never returns partially accumulated permissions.
   - `groupsOf(string $dn): ?array` resolves recursively. Search `(&(objectClass=groupOfNames)(member=<dn>))`, then repeat with each found group's DN as the member, so groups nested in groups count. Keep a visited set and stop at depth 10. Return the lowercase group names. `null` means a directory error.
   - `membersOfGroup(string $cn)` resolves recursively in the other direction: expand members that are groups, skip `cn=vacant,*`, and return person DNs with `uid` and `displayName`.
3. **`LdapTreeSource`** implements `KeyTreeSource` from `avpvh-ai-tenants.php` plus `LdapDirectory`:
   - **WordPress user → directory account:** first the user meta `avpvh_directory_subject` (`<tenant>/<uid>`, set by AV-PvH Members), else the WordPress e-mail address with exactly one match. No match means no LDAP groups.
   - `memberNodes`: tenants whose `member_group` is among the user's recursive groups.
   - `directAdminNodes`: tenants whose `admin_group` is among them. `KeyDirectory` already extends admin rights downwards.
   - Cache successful identity/group lookups for at most 5 minutes, keyed by
     a hash of canonical subject plus directory/configuration fingerprint.
     Cache hits therefore allow up to 5 minutes of revocation delay. Never
     extend that delay with stale-on-error responses; after expiry or an observed
     lookup error, answer "no groups" and log one generic line without the uid.
     Cache no partial expansion and no raw credentials.
4. **`memberTargetsWithin`** for a tenant node uses `membersOfGroup(member_group)` of that node and of every tenant below it. Grants to single members then store the subject (`uid`), not a WordPress user id: add grant type `subject`.
   - `KeyResolver` matches a WordPress user by their subject (see the mapping above).
   - Existing `user` grants keep working. Subject grants require a successful
     current directory identity/membership lookup; an old subject grant cannot
     bypass a directory error or removal from the key owner's subtree.
   - Update grant creation, validation, display and request approval together;
     changing only the resolver leaves approval creating local-id grants.
   - Introduce a directory entitlement service that accepts a canonical subject
     directly. Phase B must reuse it without creating WordPress users at the root
     or impersonating a root user id.
5. **Management page.** Tenant nodes show their label. Members are listed by display name and subject. Requests show the requester by name.

### Tests

- **Unit tests:** use a fake `LdapDirectory`, an injectable adapter around the `ldap_*` calls. Cover:
  - nested groups;
  - a cycle between groups;
  - the vacant placeholder;
  - an ambiguous e-mail address;
  - a directory error, which must fail closed;
  - recursion through admins: `rsp-vve-admins` manages `rsp_vve` and `rsp_vve_vp4042` but not `rsp`;
  - a grant on `tenant:rsp` reaching a member of `vp4042-leden`;
  - a cache hit, expiry, config changes and no stale-on-error reuse;
  - invalid config, missing config, duplicate CN/UID and LDAP size/depth limits;
  - local numeric ids versus numeric directory UIDs and subject-grant withdrawal.
- **Integration test:** an OpenLDAP test container with fictitious entries, in the style of AV-PvH Members' `scripts/test-directory-openldap.php`. Run it in CI if feasible, otherwise as a documented script.
- **Acceptance:** without `avpvh-ai-tenants.php`, all phase A tests pass unchanged.

## Phase B — sites below use keys of the root site (key broker)

The databases of the sites are, or will be, separated (`PLAN-rsp-tenant-hierarchy.md`). Keys, grants, requests and the ledger therefore stay on the root site. Sites below call it server to server.

### Root configuration and identity boundary

The root configuration also needs an explicit allowlist, using the same
`site_tenant` and `tenants` map as phase C:

```php
'broker_sites' => [
    'rsp_vve' => ['secret_file' => '/run/secrets/ai_broker_rsp_vve'],
    'rsp_vve_vp4042' => ['secret_file' => '/run/secrets/ai_broker_rsp_vve_vp4042'],
],
```

Only configured sites with readable, nonempty secrets can authenticate. Every
site id must exist in the tenant map. Do not derive a secret-file path from a
header. Tenant ids describe the calling site; the subject is a globally unique
LDAP UID verified by phase C, not a local WordPress id.

A site is trusted to assert which authenticated local user's subject is calling.
The root independently checks that subject's directory membership in the calling
site's tenant subtree. It must reject subjects outside that subtree, arbitrary
workspace nodes and requests to unrelated tenant nodes. Ancestor grants can
still reach an entitled member through the tree. Client code reads the subject
from server-side user meta only, never from browser parameters. A compromised
site can assert another subject within its own scope; per-user proof would need
a separate identity protocol and is outside this handoff.

### Root side: `KeyBrokerController` (REST, namespace `avpvh-ai/v1/broker`)

**Authentication on every request.** Each request carries these headers:
- `X-Avpvh-Broker-Site`: the tenant id;
- `X-Avpvh-Broker-Time`: unix seconds;
- `X-Avpvh-Broker-Nonce`: fresh random 128-bit hex value for every HTTP attempt;
- `X-Avpvh-Broker-Signature`: hex `hmac_sha256(secret_of_site, site . "\n" . time . "\n" . nonce . "\n" . method . "\n" . route . "\n" . sha256(body))`.

Sign the exact raw UTF-8 bytes sent, not re-encoded parsed JSON. Use uppercase
`POST` and the full WordPress REST route, e.g. `/avpvh-ai/v1/broker/keys`, with
no query or trailing slash. The receiver derives method/route from the request.
Compare signatures with `hash_equals`; reject malformed headers before LDAP.

The root checks them as follows:
- reject a time skew of more than 300 s;
- atomically claim `(site, nonce)` for 10 minutes, after signature validation,
  and reject reuse, including concurrent requests; a transient read then write
  is not atomic. Use a table with a unique site/nonce hash and expiry/cleanup;
- secrets are per site and read from files (phase D).

On authentication failure, answer `401` with no detail. Register authentication
in REST permission callbacks; no cookie/nonce or unauthenticated bypass. Missing
config or replay-store failure denies access. Identical legitimate requests in
the same second work because their nonces differ. Do not automatically retry
`/generate` after an ambiguous timeout: it may already have incurred a charge;
fresh authentication alone is not generation idempotency. Disable ambiguous
broker retries in every calling layer, including the search coordinator's
fallback/retry path, not just in the HTTP transport. Explicit upstream 429/503
responses can follow the existing bounded retry policy with a fresh nonce.

**The root never trusts the calling site's claims about groups.** It looks up the subject in LDAP itself (phase C) and computes the entitlement.

Endpoints, all `POST` with a JSON body:

| Route | Request | Answer |
|---|---|---|
| `/keys` | `{subject}` | `{keys: [{id, label, group_label}], request_nodes: [{id, label}]}`: entitled shared keys and tenant nodes where this subject may request access. Never a secret or a hint. |
| `/generate` | `{subject, key_id, kind, model, body}` | Gemini's `generateContent` JSON, unchanged. |
| `/requests` | `{subject, node, note}` | `{id, status}`. Creates an access request at the root. The subject must be a member of `node`. |

Rules for `/generate`:
- `key_id` must be among the subject's keys; otherwise `403`.
- `model` passes `GeminiModelRules::assertValidModelName`.
- limit the entire raw JSON request to 1 MiB before parsing. Validate the JSON
  schema, scalar types, subject/key/model lengths and `kind` (`chat` or `letter`);
- allow only generation fields the local passage/text code actually emits;
  reject `tools`, `toolConfig`, `cachedContent`, external `fileData` references
  and unsupported fields. The broker must not access the root's File Search,
  caches or arbitrary remote files;
- Call Gemini non-streaming with that key.
- Record the ledger row with `site` and `subject`.
- Errors return the HTTP status, with a generic message for 400/401/403/429 so the caller can use `UserGeminiKey::explainFailure()`.

**Ledger.** Add `site VARCHAR(64) NOT NULL DEFAULT ''` and
`subject VARCHAR(191) NOT NULL DEFAULT ''` via `dbDelta`; existing rows retain
`user_id` and get empty new fields. Broker rows use `user_id = 0`, canonical
subject and verified calling site. Group totals by key, site, subject and local
user id, so different sites/users are not combined under user id zero. Update
`KeyManagementView` accordingly and keep its managed-key filtering.

`ensureSchema()` currently installs only if the table is missing: add a stored
schema version and an idempotent upgrade on plugin update, not only activation.
Record usage from each successful upstream response using the existing token/
cost calculation, including thinking tokens; each actual upstream generation
is recorded once. Never accept caller-supplied cost/usage. Failed calls without
usage are not zero-cost successful rows. Do not store prompts or response text.

**Choice.** Each user's single pick stays on their own site. The root does not store it.

### Site below: `KeyBrokerClient`

- **Config:** `avpvh-ai-tenants.php` on a site below has the same `tenants` map, plus:
  ```
  'broker' => [
      'url' => 'https://rechtspreker.nl/wp-json/avpvh-ai/v1/broker',
      'site' => 'rsp_vve_vp4042', // Must equal this file's site_tenant.
      'secret_file' => '/run/secrets/ai_broker_rsp_vve_vp4042',
  ]
  ```
  Set `site_tenant` to the child site's tenant id. No `directory` block is
  needed there. Validate `broker.url` as a fixed HTTPS endpoint from the trusted
  file, never user input; disable redirects and verify TLS. Keep HTTPS for an
  internal root-vhost URL too.
- **Keys from the broker:** `KeyResolver::availableSharedKeys()` merges local keys with the broker's keys, whose ids are prefixed `b:`.
  - Cache the broker list per subject/site/configuration for at most 5 minutes.
    Cache only key and request-node metadata; validate responses and impose
    time/size limits. Authorize every generation at the root regardless of this
    list, so revoking a grant cannot be bypassed with cached key metadata.
  - If the broker cannot be reached, offer no broker keys, never someone else's.
- **Provider:** `ProviderFactory::makeForCurrentUser()` builds a Gemini provider whose HTTP transport goes to the broker's `/generate` when the key is `b:*`. Add an injectable transport to `Gemini`/`GeminiHttpClient`, not a second copy of the request logic.
  - Use non-streaming only (no thought summaries) on this route. Pass an
    explicit capability to `GeminiSearchCoordinator`; do not attempt streaming
    and wait for it to fail. The broker transport permits generation only,
    never store/upload/model-list operations. Existing model selection must
    work without sending a broker credential to Google.
  - Represent a resolved broker choice explicitly (key id, subject and transport,
    no API key). Adapt Gemini's constructor and empty-key guards to accept this
    transport; do not use a dummy API key or let `null` select the site's key.
    Update the background-job `own_key` flag/selection integration as needed.
  - Passage retrieval stays local (`PassageContext` on the site's own index).
- **Requests:** populate tenant choices from the broker's verified
  `request_nodes`, since the child has no LDAP reader. A tenant request goes to
  `/requests`, where the root rechecks membership. Do not run that branch through
  the existing local `memberNodes()` gate. Requests for local `ws:*` nodes keep
  their local membership checks and storage.
- **Key selection input:** `KeyManagementController::ajaxChoose()` currently
  uses `sanitize_key`, which removes the colon in `b:<id>`. Validate an explicit
  choice grammar (`own`, local ids, `b:<id>`) without changing a valid value,
  and still check availability. Update PHP/JS metadata shapes so broker entries
  never require the local encrypted `secret` field or a key hint.
- **Access requests:** extend `KeyAccessRequests` records with backward-compatible
  `site` and `subject` fields. Existing local records still use `user_id`; remote
  records use zero and canonical subject. Deduplicate pending remote requests by
  site/subject/node, bound notes to the existing 500-character limit, display the
  subject's directory name, and approve with a `subject` grant. No root WordPress
  account is needed. Recheck membership and grant scope at approval. Return the
  pending request id/status to the child, never private directory attributes.
- **Ledger:** the site below records nothing for `b:*` keys; enforce this at
  `KeyUsageLedger::record()` as well as both chat/letter call sites; the root does.
- **Identity:** use the canonical UID resolved from server-side user meta
  `avpvh_directory_subject`; a user without one gets no broker keys. Do not
  derive it from a request, display name or local id.
- **Unavailable selection:** when an explicitly chosen broker key disappears,
  a directory/broker lookup fails, or several keys require a choice, return a
  clear error before provider construction. Do not let `resolve() === null`
  cause `ProviderFactory` to use the site's key/store for such a request. Make
  unavailable versus no personal/shared-key mode distinct. Preserve phase A's
  existing selection policy when the new config file is absent.

### Tests

- **Unit tests:**
  - signing and verification (time skew, replay including a concurrent claim,
    wrong site, changed raw body, method/route and nonce);
  - entitlement at the root using a fake directory;
  - a refused key id;
  - a body with `tools`, cached/file references, invalid schema or excess size;
  - a subject outside the site's subtree and requests for another site's workspace;
  - remote access request approval creating a subject grant, with no root user;
  - a selected broker key round-tripping through AJAX unchanged and never
    falling back to the site's key on broker/directory failure;
  - ledger upgrades on an existing table, separation by site/subject and no
    duplicate child rows, for both chat and letters;
  - the client merging, caching and handling an unreachable broker;
  - broker transport via stubbed WordPress HTTP functions (the existing client
    uses `wp_remote_request`), local passage retrieval, no streaming, and no
    store/upload/model-list call carrying broker credentials;
  - no automatic generation resubmission after an ambiguous transport timeout.
- **End-to-end:** if two wp-env instances are impractical, write a PHP integration test that runs the root controller and the client against each other in-process.

## Phase D — infrastructure (owner's OK required; repository `/opt/docker/scripts`)

1. Mount `openldap_tenant_reader_password` into `wordpress-rsp` and `wpcli-rsp`. The secret already exists in `docker-compose.yml`. All WordPress images already have the `ldap` extension (server PR #130).
2. Create one broker secret per site below (`secrets/compose/ai_broker_<tenant>.txt`, 32+ random bytes, never in git):
   - mount all of them into `wordpress-rsp`;
   - mount each one into its own site's container.
3. Write `wp-content*/avpvh-ai-tenants.php` on each site. These are files on the server, not in this repository.
4. Optionally, in nginx/OpenResty, restrict `/wp-json/avpvh-ai/v1/broker/` to the internal Docker network. Prefer an internal URL for `broker.url` if the containers can reach the root vhost internally.
5. Optionally, switch on AV-PvH Members tenant mode on rechtspreker.nl (its `PLAN-rsp-tenant-admin-sso.md`) so users get `avpvh_directory_subject`. Without it, phase C maps users by e-mail address.

## Rollout

1. Merge phase A (#40) and release. Phase C goes in a PR with release x.y.0; phase B in its own PR and release.
2. On rechtspreker.nl, after phase D steps 1 and 3, check:
   - the management page shows the tenant tree;
   - an `rsp-vve-admins` test account manages VvE and VP40-42 but not RSP.
3. On VP40-42, after phase D steps 2 and 3, check a fictitious member:
   - they see a key granted on `tenant:rsp_vve`;
   - an answer works;
   - the root ledger shows site `rsp_vve_vp4042`;
   - withdrawing the grant removes the key within 5 minutes.
4. Rollback: disable broker use on the child sites first, then remove the new
   config files to restore phase A. Keep encrypted keys/grants/ledger data and
   added columns; do not drop tables during rollback. Subject grants become
   inactive without a directory source. Tell affected users to choose an
   available local/own key. Verify no remaining child attempts to call the root.

## Acceptance criteria

- A key never leaves the root site: not in REST answers, logs, HTML or the database of a site below.
- Admin rights and key grants follow the LDAP tree recursively. Nested groups count. An admin never gains rights above their own level.
- Each user has exactly one active key, on every site.
- Only group admins see usage, and only for keys of groups they manage, across all sites.
- A directory error or an unreachable broker fails closed: no key, a clear message, and no use of anyone else's key.
- Without `avpvh-ai-tenants.php`, behaviour is identical to phase A.

## Open questions (ask the owner)

1. The member group names per tenant (step 0). Do RSP and VvE have their own member groups?
2. Should members of `ou=avpvh` accounts that are also in a Rechtspreker group be treated the same? The assumption is yes: groups decide, not where the account lives.
3. Ledger retention: keep everything, or delete rows older than, say, 24 months?
   Until decided, preserve the current retention behaviour; do not add deletion.
4. Should a group admin be able to set a monthly budget per key, with requests refused once it is reached? This is not in scope; it would be a phase E.

## Appendix — directory layout (fill in at step 0)

_Not yet recorded. The layout above is an assumption, not a verified LDAP read._

Record the discovery date, OU/group DNs and nested-group counts here after an
authorized read-only lookup. If access is unavailable, build/test against
fictitious fixtures and leave production validation explicitly pending; do not
invent production group names or edit server infrastructure to obtain access.

## Completion checklist for the implementing agent

- Phase C PR: validated config, source adapters, bounded LDAP adapter, canonical
  identity/entitlements, subject grants, management changes, fixture integration
  script and tests. Include a safe configuration example and update this plan
  with actual discovery results or the remaining production prerequisite.
- Phase B PR: root config/authentication/replay store, routes, client/transport,
  remote requests, ledger migration, choice/error handling and in-process
  root/client integration tests. Cover chat and letter flows with fictitious
  identities; mocked provider responses cannot establish live paid generation.
- Run PHPUnit and the relevant browser checks, lint changed JS, and review the
  shared CI results (PHP compatibility, Plugin Check, coverage and Sonar).
  Report exact checks run and untested acceptance items in each PR.
- Add new database/options/cache cleanup to the existing uninstall lifecycle,
  including the replay table and schema-version option. Never put secrets,
  real LDAP member data or production credentials in examples/artifacts.
- Keep development handoff/config examples out of release ZIPs using the existing
  `.gitattributes` export-ignore convention.
- Stop at a reviewable PR. Merges, version releases, deployment and phase D
  infrastructure changes each follow the owner's authorization.
