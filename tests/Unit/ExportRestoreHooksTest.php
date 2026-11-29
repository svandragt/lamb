<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;

use function Lamb\Export\collect_posts;
use function Lamb\Export\manifest_post_entry;
use function Lamb\Hooks\add_action;
use function Lamb\Hooks\add_filter;
use function Lamb\Import\run_import;
use function Lamb\Restore\import_post;

/**
 * The two hooks a module carries its own post columns through a Lamb export
 * with: `export.post_fields` adds them to the manifest, `restore.post` writes
 * them back. Core names no module column, so these tests use made-up ones.
 */
class ExportRestoreHooksTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hooks = [];

    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        $this->hooks = \hooks_snapshot();
        \Lamb\Hooks\reset('export.post_fields');
        \Lamb\Hooks\reset('restore.post');
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function post(array $overrides = []): array
    {
        return $overrides + [
            'id'          => 1,
            'slug'        => 'hello',
            'body'        => "Hello.\n",
            'created'     => '2026-07-14 09:30:00',
            'updated'     => '2026-07-14 09:30:00',
            'draft'       => false,
            'deleted'     => false,
            'deleted_at'  => null,
            'feed_locked' => false,
            'version'     => 3,
            'source_url'  => null,
        ];
    }

    public function testCollectPostsGathersTheModuleFields(): void
    {
        $bean = R::dispense('post');
        $bean->body = 'Hello.';
        $bean->created = '2026-07-14 09:30:00';
        $bean->example_mark = 'kept';
        R::store($bean);
        add_filter('export.post_fields', static fn(array $fields, OODBBean $post): array =>
            $fields + ['example_mark' => (string) $post->example_mark]);

        $this->assertSame(['example_mark' => 'kept'], collect_posts()[0]['module_fields']);
    }

    public function testWithoutAModuleThePostHasNoModuleFields(): void
    {
        $bean = R::dispense('post');
        $bean->body = 'Hello.';
        $bean->created = '2026-07-14 09:30:00';
        R::store($bean);

        $this->assertSame([], collect_posts()[0]['module_fields']);
    }

    public function testModuleFieldsSitBetweenThePostVersionAndTheSourceUrl(): void
    {
        // Where the feed reader's fields always sat, so an export with it loaded
        // is byte for byte what it was when core wrote them.
        $entry = manifest_post_entry(
            $this->post(['module_fields' => ['example_a' => 'a', 'example_b' => null]]),
            'posts/2026/07/hello.md'
        );

        $this->assertSame(
            ['path', 'id', 'slug', 'created', 'updated', 'draft', 'deleted', 'deleted_at',
                'feed_locked', 'post_version', 'example_a', 'example_b', 'source_url'],
            array_keys($entry)
        );
    }

    public function testAModuleFieldCannotReplaceACoreKeyOrCarryANonScalar(): void
    {
        $entry = $this->quietly(fn(): array => manifest_post_entry(
            $this->post(['module_fields' => [
                'slug' => 'hijacked',
                'path' => 'elsewhere',
                'example_list' => ['a'],
                'Bad Name' => 'x',
                'example_ok' => 7,
            ]]),
            'posts/2026/07/hello.md'
        ));

        $this->assertSame('hello', $entry['slug']);
        $this->assertSame('posts/2026/07/hello.md', $entry['path']);
        $this->assertArrayNotHasKey('example_list', $entry);
        $this->assertArrayNotHasKey('Bad Name', $entry);
        $this->assertSame(7, $entry['example_ok']);
    }

    public function testARestoreHandsTheModuleTheBeanAndTheManifestEntry(): void
    {
        $seen = [];
        add_action('restore.post', static function (OODBBean $bean, array $item) use (&$seen): void {
            $seen = [$bean->body, $item['example_mark'] ?? null, $bean->id];
        });

        import_post(['body' => "Hello.\n", 'example_mark' => 'kept', 'import_uuid' => 'u1'], static fn() => null);

        // Before the save: the bean has no id yet, so what the module sets is stored with the row.
        $this->assertSame(["Hello.\n", 'kept', 0], [$seen[0], $seen[1], (int) $seen[2]]);
    }

    public function testANonFiniteFloatIsSkipped(): void
    {
        // json_encode() with JSON_THROW_ON_ERROR cannot write INF or NAN, so one
        // such field would abort the whole export.
        $entry = $this->quietly(fn(): array => manifest_post_entry(
            $this->post(['module_fields' => ['example_inf' => INF, 'example_nan' => NAN, 'example_ok' => 1.5]]),
            'posts/2026/07/hello.md'
        ));

        $this->assertArrayNotHasKey('example_inf', $entry);
        $this->assertArrayNotHasKey('example_nan', $entry);
        $this->assertSame(1.5, $entry['example_ok']);
        json_encode($entry, JSON_THROW_ON_ERROR);
    }

    public function testAModuleFieldCannotTakeAKeyTheRestoreAddsToTheEntry(): void
    {
        // manifest_items() sets `damaged` from reading the archive, so a module
        // field of that name would never reach restore.post.
        $entry = $this->quietly(fn(): array => manifest_post_entry(
            $this->post(['module_fields' => ['damaged' => 'x']]),
            'posts/2026/07/hello.md'
        ));

        $this->assertArrayNotHasKey('damaged', $entry);
    }

    public function testAThrowingRestoreCallbackStopsTheRunLikeAFailedSave(): void
    {
        // The same as a save that fails: the run stops there, and the posts
        // before it stay restored.
        add_action('restore.post', static function (OODBBean $bean, array $item): void {
            if (($item['import_uuid'] ?? '') === 'u2') {
                throw new \RuntimeException('module broke');
            }
        });
        $items = [
            ['body' => "One.\n", 'import_uuid' => 'u1', 'title' => 'one'],
            ['body' => "Two.\n", 'import_uuid' => 'u2', 'title' => 'two'],
            ['body' => "Three.\n", 'import_uuid' => 'u3', 'title' => 'three'],
        ];

        ob_start();
        try {
            run_import(
                $items,
                static fn(): ?string => null,
                static fn(array $item): string => (string) $item['import_uuid'],
                import_post(...),
                false,
                static fn(string $uuid): ?OODBBean => R::findOne('post', ' import_uuid = ? ', [$uuid]),
            );
            $this->fail('The run should have stopped.');
        } catch (\RuntimeException $e) {
            $this->assertSame('module broke', $e->getMessage());
        } finally {
            ob_end_clean();
        }

        $this->assertSame(['u1'], array_values(R::getCol('SELECT import_uuid FROM post')));
    }

    /**
     * Runs $fn with error_log() sent nowhere.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function quietly(callable $fn): mixed
    {
        $previous = ini_set('error_log', '/dev/null');
        try {
            return $fn();
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }
}
