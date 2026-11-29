<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

use function Lamb\Bootstrap\post_indexes;
use function Lamb\Bootstrap\schema;
use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\reset;

use const Lamb\Bootstrap\POST_INDEXES;
use const Lamb\Bootstrap\SCHEMA;

/**
 * Modules add tables, columns and post indexes through `db.schema` and
 * `db.post_indexes`. The names end up in DDL, so only safe ones get through,
 * and core's own columns cannot be changed.
 */
class SchemaHookTest extends TestCase
{
    protected function setUp(): void
    {
        // The tests that switch databases switch back to the default one.
        if (!\RedBeanPHP\R::testConnection()) {
            \RedBeanPHP\R::setup('sqlite::memory:');
        }
        reset('db.schema');
        reset('db.post_indexes');
    }

    protected function tearDown(): void
    {
        reset('db.schema');
        reset('db.post_indexes');
    }

    private function quietly(callable $fn): mixed
    {
        $log = ini_set('error_log', '/dev/null');
        try {
            return $fn();
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }
    }

    public function testWithoutModulesTheSchemaIsCores(): void
    {
        $this->assertSame(SCHEMA, schema());
        $this->assertSame(POST_INDEXES, post_indexes());
    }

    /**
     * @group module-network
     */
    public function testTheFeedColumnsComeWithTheNetworkModule(): void
    {
        $this->assertArrayNotHasKey('feed_name', SCHEMA['post']);
        $this->assertArrayNotHasKey('feeditem_uuid', SCHEMA['post']);
        $this->assertArrayNotHasKey('feed_locked', SCHEMA['post']);

        add_filter('db.schema', '\Lamb\Network\add_schema');
        $post = schema()['post'];

        $this->assertSame('TEXT', $post['feed_name']);
        $this->assertSame('TEXT', $post['feeditem_uuid']);
        $this->assertSame('INTEGER', $post['feed_locked']);
    }

    public function testAModuleAddsATableAndAColumnButCannotChangeCore(): void
    {
        add_filter('db.schema', fn(): array => [
            'mytable' => ['label' => 'TEXT', 'hits' => 'INTEGER'],
            'post' => ['my_flag' => 'INTEGER', 'body' => 'INTEGER'],
        ]);

        $schema = schema();

        $this->assertSame(['label' => 'TEXT', 'hits' => 'INTEGER'], $schema['mytable']);
        $this->assertSame('INTEGER', $schema['post']['my_flag']);
        $this->assertSame('TEXT', $schema['post']['body'], 'core keeps its own column type');
    }

    public function testUnsafeNamesAndTypesAreSkipped(): void
    {
        add_filter('db.schema', fn(): array => [
            'bad; DROP TABLE post' => ['x' => 'TEXT'],
            'sqlite_sequence' => ['x' => 'TEXT'],
            'okay' => ['fine' => 'TEXT', 'order' => 'TEXT', 'id' => 'INTEGER', 'evil)' => 'TEXT', 'typed' => 'TEXT); DROP TABLE post; --'],
        ]);
        add_filter('db.post_indexes', fn(): array => ['idx_ok' => 'slug', 'idx bad' => 'slug']);

        $schema = $this->quietly(fn() => schema());
        $indexes = $this->quietly(fn() => post_indexes());

        $this->assertArrayNotHasKey('bad; DROP TABLE post', $schema);
        $this->assertArrayNotHasKey('sqlite_sequence', $schema);
        $this->assertSame(['fine' => 'TEXT', 'order' => 'TEXT'], $schema['okay'], 'a keyword is fine (quoted); id is not');
        $this->assertSame('slug', $indexes['idx_ok']);
        $this->assertArrayNotHasKey('idx bad', $indexes);
    }

    public function testTwoModulesAddingToOneTableBothKeepTheirColumns(): void
    {
        add_filter('db.schema', fn(): array => ['post' => ['a_flag' => 'INTEGER']]);
        add_filter('db.schema', fn(): array => ['post' => ['b_flag' => 'INTEGER']]);

        $post = schema()['post'];

        $this->assertSame('INTEGER', $post['a_flag']);
        $this->assertSame('INTEGER', $post['b_flag']);
    }

    public function testABadModuleTableIsSkippedAndTheRestIsCreated(): void
    {
        \RedBeanPHP\R::addDatabase('schema-hook-test', 'sqlite::memory:');
        \RedBeanPHP\R::selectDatabase('schema-hook-test');
        try {
            // A view named like a module table: CREATE TABLE IF NOT EXISTS skips it, and
            // adding a column to a view fails, so the isolation path really runs.
            \RedBeanPHP\R::exec('CREATE VIEW "badview" AS SELECT 1 AS a');
            \RedBeanPHP\R::exec('CREATE TABLE "taken" (id INTEGER PRIMARY KEY)');
            add_filter('db.post_indexes', fn(): array => ['taken' => 'slug']);
            $this->quietly(fn() => \Lamb\Bootstrap\ensure_tables(
                ['badview' => ['label' => 'TEXT'], 'good' => ['label' => 'TEXT'], 'post' => ['slug' => 'TEXT']],
                ['taken']
            ));
            $this->quietly(fn() => \Lamb\Bootstrap\ensure_post_indexes(['slug']));
            $tables = \RedBeanPHP\R::getCol("SELECT name FROM sqlite_master WHERE type='table'");
            $indexes = \RedBeanPHP\R::getCol("SELECT name FROM sqlite_master WHERE type='index'");
        } finally {
            \RedBeanPHP\R::selectDatabase('default');
        }

        $this->assertContains('good', $tables, 'created despite the failing badview before it');
        $this->assertContains('post', $tables);
        $this->assertNotContains('taken', $indexes, 'an index name already used by a table is skipped');
        $this->assertContains('idx_post_slug', $indexes);
    }

    public function testANameWithATrailingNewlineIsRejected(): void
    {
        $this->assertFalse(\Lamb\Bootstrap\is_module_identifier("feedstatus\n"));
        $this->assertTrue(\Lamb\Bootstrap\is_module_identifier('feedstatus'));
    }

    public function testANewInstallGetsAModulesColumnOnACoreTable(): void
    {
        \RedBeanPHP\R::addDatabase('schema-hook-new', 'sqlite::memory:');
        \RedBeanPHP\R::selectDatabase('schema-hook-new');
        try {
            add_filter('db.schema', fn(): array => ['post' => ['module_flag' => 'INTEGER'], 'moduletable' => ['label' => 'TEXT']]);
            \Lamb\Bootstrap\ensure_schema();
            $columns = array_column(\RedBeanPHP\R::getAll('PRAGMA table_info(post)'), 'name');
            $tables = \RedBeanPHP\R::getCol("SELECT name FROM sqlite_master WHERE type='table'");
        } finally {
            \RedBeanPHP\R::selectDatabase('default');
        }

        $this->assertContains('module_flag', $columns);
        $this->assertContains('moduletable', $tables);
    }
}
