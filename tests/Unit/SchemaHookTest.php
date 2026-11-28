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

    public function testAModuleAddsATableAndAColumnButCannotChangeCore(): void
    {
        add_filter('db.schema', fn(array $s): array => [...$s,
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
        add_filter('db.schema', fn(array $s): array => [...$s,
            'bad; DROP TABLE post' => ['x' => 'TEXT'],
            'okay' => ['fine' => 'TEXT', 'evil)' => 'TEXT', 'typed' => 'TEXT); DROP TABLE post; --'],
        ]);
        add_filter('db.post_indexes', fn(array $i): array => [...$i, 'idx_ok' => 'slug', 'idx bad' => 'slug']);

        $schema = $this->quietly(fn() => schema());
        $indexes = $this->quietly(fn() => post_indexes());

        $this->assertArrayNotHasKey('bad; DROP TABLE post', $schema);
        $this->assertSame(['fine' => 'TEXT'], $schema['okay']);
        $this->assertSame('slug', $indexes['idx_ok']);
        $this->assertArrayNotHasKey('idx bad', $indexes);
    }
}
