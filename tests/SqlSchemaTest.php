<?php
declare(strict_types=1);

use Geweb\AISearch\{DocumentStore, MarkdownCacheStore, UserScopeMigration};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/security-stubs.php';
require_once __DIR__ . '/scripted-wpdb.php';

if (!defined('WEEK_IN_SECONDS')) {
    define('WEEK_IN_SECONDS', 604800);
}

/**
 * Table and index names reach SQL only through %i placeholders; these tests
 * read the generated SQL of the schema upgrades and ownership migration.
 */
final class SqlSchemaTest extends TestCase {
    private wpdb $db;

    protected function setUp(): void {
        $GLOBALS['security_user'] = 1;
        $GLOBALS['security_caps'] = [1 => ['manage_options' => true]];
        $GLOBALS['avpvh_test_options'] = [];
        $this->db = new wpdb();
        $GLOBALS['wpdb'] = $this->db;
        $this->resetSchemaFlag();
        // install() loads WordPress's upgrade.php for dbDelta(); provide a recording one.
        $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
        if (!is_file($upgrade)) {
            @mkdir(dirname($upgrade), 0777, true);
            file_put_contents($upgrade, "<?php\nif (!function_exists('dbDelta')) { function dbDelta(string \$sql): array { \$GLOBALS['wpdb']->queries[] = 'dbDelta ' . \$sql; return []; } }\n");
        }
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new AvpvhTestWpdb();
        $this->resetSchemaFlag();
    }

    private function resetSchemaFlag(): void {
        (new ReflectionProperty(DocumentStore::class, 'schemaEnsured'))->setValue(null, false);
    }

    /** Existing tables that already carry owner_key. */
    private function scriptCurrentSchema(array $indexNames = []): void {
        $this->db->script = [
            ['/^SHOW TABLES LIKE /', static fn(string $q): string => str_replace('\\', '', (string) preg_replace("/^SHOW TABLES LIKE '([^']+)'.*/s", '$1', $q))],
            ['/^SHOW COLUMNS FROM `wp_geweb_ai_(documents|post_document_refs)` LIKE \'owner_key\'/', 'owner_key'],
            ['/^SHOW INDEX FROM `wp_geweb_ai_documents`/', array_map(static fn(string $name): array => ['Key_name' => $name], $indexNames)],
        ];
    }

    public function testCurrentSchemaDropsOnlyReplacedGlobalIndexes(): void {
        $this->scriptCurrentSchema(['PRIMARY', 'file_hash', 'owner_file_hash', 'gemini_doc_name']);
        DocumentStore::init();

        self::assertSame(
            ['ALTER TABLE `wp_geweb_ai_documents` DROP INDEX `file_hash`'],
            $this->db->queriesMatching('/^ALTER TABLE/')
        );
    }

    public function testFreshInstallCreatesBothTables(): void {
        $this->db->script = [['/^SHOW TABLES LIKE /', null]];
        DocumentStore::init();

        self::assertCount(2, $this->db->queriesMatching('/^dbDelta CREATE TABLE wp_geweb_ai_(documents|post_document_refs) /'));
    }

    public function testRefsPrimaryKeyGainsOwnerKeyColumnWhenMissing(): void {
        $this->scriptCurrentSchema();
        DocumentStore::init();
        $this->db->script = [
            ['/information_schema\.KEY_COLUMN_USAGE/', ['post_id', 'document_id']],
            ['/^SHOW COLUMNS FROM `wp_geweb_ai_post_document_refs`/', null],
        ];

        (new ReflectionMethod(DocumentStore::class, 'upgradeRefsPrimaryKey'))->invoke(null);

        $alter = $this->db->queriesMatching('/^ALTER TABLE/');
        self::assertCount(1, $alter);
        self::assertStringStartsWith("ALTER TABLE `wp_geweb_ai_post_document_refs` ADD COLUMN owner_key", $alter[0]);
    }

    public function testRefsPrimaryKeyIsRebuiltWhenOwnerKeyExists(): void {
        $this->scriptCurrentSchema();
        DocumentStore::init();
        $this->db->script = [
            ['/information_schema\.KEY_COLUMN_USAGE/', ['post_id', 'document_id']],
            ['/^SHOW COLUMNS FROM/', 'owner_key'],
        ];

        (new ReflectionMethod(DocumentStore::class, 'upgradeRefsPrimaryKey'))->invoke(null);

        self::assertSame(
            ['ALTER TABLE `wp_geweb_ai_post_document_refs` DROP PRIMARY KEY, ADD PRIMARY KEY (owner_key, post_id, document_id)'],
            $this->db->queriesMatching('/^ALTER TABLE/')
        );
    }

    public function testCurrentPrimaryKeyNeedsNoUpgrade(): void {
        $this->scriptCurrentSchema();
        DocumentStore::init();
        $this->db->script = [['/information_schema\.KEY_COLUMN_USAGE/', ['owner_key', 'post_id', 'document_id']]];

        (new ReflectionMethod(DocumentStore::class, 'upgradeRefsPrimaryKey'))->invoke(null);

        self::assertSame([], $this->db->queriesMatching('/^ALTER TABLE/'));
    }

    public function testRemovedAssociationsAreDeletedOnePerDocument(): void {
        $this->scriptCurrentSchema();
        $store = new DocumentStore();
        $this->db->script[] = ['/^SELECT document_id FROM `wp_geweb_ai_post_document_refs`/', [7, 8, 9]];
        $this->db->script[] = ['/^SELECT COUNT\(\*\) FROM `wp_geweb_ai_post_document_refs`/', 1];

        $store->updatePostAssociations(42, [8]);

        $deletes = array_values(array_filter($this->db->writes, static fn(array $write): bool => $write[0] === 'delete wp_geweb_ai_post_document_refs'));
        self::assertSame([7, 9], array_map(static fn(array $write): int => $write[1]['document_id'], $deletes));
        self::assertSame(42, $deletes[0][1]['post_id']);
    }

    public function testDocumentListIsScopedToTheOwner(): void {
        $this->scriptCurrentSchema();
        $store = new DocumentStore();
        $this->db->script[] = ['/^SELECT \* FROM `wp_geweb_ai_documents` WHERE owner_key = /', [['id' => 3]]];

        self::assertSame([['id' => 3]], $store->getAllDocuments());
        self::assertSame(1, count($this->db->queriesMatching("/WHERE owner_key = '" . preg_quote($store->getOwnerKey(), '/') . "'$/")));
    }

    public function testLegacyOwnershipMigrationMergesAndMovesDocuments(): void {
        $this->scriptCurrentSchema();
        $this->db->script = array_merge([
            // Blank-owner documents: #1 already exists for the group (merge), #2 does not (move).
            ["/^SELECT \\* FROM `wp_geweb_ai_documents` WHERE owner_key IS NULL/", [
                ['id' => 1, 'file_hash' => 'h1', 'gemini_doc_name' => 'd1'],
                ['id' => 2, 'file_hash' => 'h2', 'gemini_doc_name' => 'd2'],
                ['id' => 0, 'file_hash' => ''],
            ]],
            // The user's own documents: #3 merges into the group's copy.
            ["/^SELECT \\* FROM `wp_geweb_ai_documents` WHERE owner_key = 'user'/", [['id' => 3, 'file_hash' => 'h3', 'gemini_doc_name' => 'd3']]],
            ["/^SELECT id FROM `wp_geweb_ai_documents` WHERE owner_key = 'group' AND \\(file_hash = '(h1|h3)'/", ['id' => 10]],
            ["/^SELECT id FROM `wp_geweb_ai_documents`/", null],
            ["/^SELECT post_id FROM `wp_geweb_ai_post_document_refs` WHERE document_id = 1 /", [5, 6]],
            ["/^SELECT post_id FROM `wp_geweb_ai_post_document_refs` WHERE owner_key = 'user' AND document_id = 3/", [7]],
            ["/^SELECT COUNT\\(\\*\\) FROM `wp_geweb_ai_post_document_refs` WHERE owner_key = 'group' AND post_id = 6 /", 1],
            ["/^SELECT COUNT\\(\\*\\)/", 0],
        ], $this->db->script);

        (new ReflectionMethod(UserScopeMigration::class, 'migrateLegacyDocumentOwnership'))->invoke(null, 'user', 'group');

        $inserted = array_map(static fn(array $write): int => $write[1]['post_id'], array_filter($this->db->writes, static fn(array $write): bool => str_starts_with($write[0], 'insert')));
        self::assertSame([5, 7], array_values($inserted));
        self::assertCount(1, $this->db->queriesMatching("/^DELETE FROM `wp_geweb_ai_documents` WHERE id = 1 AND \\(owner_key IS NULL/"));
        self::assertCount(1, $this->db->queriesMatching("/^DELETE FROM `wp_geweb_ai_post_document_refs` WHERE document_id = 1 AND \\(owner_key IS NULL/"));
        self::assertCount(1, $this->db->queriesMatching("/^UPDATE `wp_geweb_ai_post_document_refs` SET owner_key = 'group' WHERE document_id = 2 AND/"));
        self::assertCount(1, $this->db->queriesMatching("/^UPDATE `wp_geweb_ai_documents` SET owner_key = 'group' WHERE id = 2 AND \\(owner_key IS NULL/"));
        self::assertContains(['delete wp_geweb_ai_documents', ['id' => 3, 'owner_key' => 'user']], $this->db->writes);
        self::assertContains(['delete wp_geweb_ai_post_document_refs', ['owner_key' => 'user', 'document_id' => 3]], $this->db->writes);
    }

    public function testOwnerMigrationMovesDocumentsWithoutTarget(): void {
        $this->scriptCurrentSchema();
        $this->db->script = array_merge([
            ["/WHERE owner_key IS NULL/", []],
            ["/^SELECT \\* FROM `wp_geweb_ai_documents` WHERE owner_key = 'user'/", [['id' => 4, 'file_hash' => 'h4', 'gemini_doc_name' => 'd4']]],
            ["/^SELECT id FROM/", null],
        ], $this->db->script);

        (new ReflectionMethod(UserScopeMigration::class, 'migrateLegacyDocumentOwnership'))->invoke(null, 'user', 'group');

        self::assertCount(1, $this->db->queriesMatching("/^UPDATE `wp_geweb_ai_post_document_refs` SET owner_key = 'group' WHERE owner_key = 'user' AND document_id = 4$/"));
        self::assertCount(1, $this->db->queriesMatching("/^UPDATE `wp_geweb_ai_documents` SET owner_key = 'group' WHERE id = 4 AND owner_key = 'user'$/"));
    }

    public function testMigrationSkipsTablesWithoutOwnerKey(): void {
        $this->scriptCurrentSchema();
        DocumentStore::init();
        $this->db->script = [['/^SHOW COLUMNS FROM/', null]];

        (new ReflectionMethod(UserScopeMigration::class, 'migrateLegacyDocumentOwnership'))->invoke(null, 'user', 'group');

        self::assertSame([], $this->db->queriesMatching('/^(UPDATE|DELETE|SELECT \*)/'));
    }

    public function testMarkdownCacheWipeIsScopedToTheCurrentGroup(): void {
        $this->db->script = [['/^SHOW TABLES LIKE/', 'wp_geweb_ai_markdown_cache']];
        MarkdownCacheStore::deleteAllMarkdown();

        $deletes = $this->db->queriesMatching('/^DELETE FROM `wp_geweb_ai_markdown_cache`/');
        self::assertCount(1, $deletes);
        self::assertMatchesRegularExpression("/WHERE owner_key = '[^']+'$/", $deletes[0]);
    }
}
