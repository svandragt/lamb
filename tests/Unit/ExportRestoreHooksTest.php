<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;

use function Lamb\Export\collect_posts;
use function Lamb\Export\manifest_post_entry;
use function Lamb\Hooks\add_action;
use function Lamb\Hooks\add_filter;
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
