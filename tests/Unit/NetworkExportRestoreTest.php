<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Export\collect_posts;
use function Lamb\Export\manifest_post_entry;
use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\callbacks;
use function Lamb\Hooks\reset;
use function Lamb\Network\register_hooks;
use function Lamb\Restore\import_post;

/**
 * The feed reader carries a feed item's `feed_locked`, `feed_name` and
 * `feeditem_uuid` through a Lamb export (`export.post_fields`) and back
 * (`restore.post`).
 *
 * @group module-network
 */
class NetworkExportRestoreTest extends TestCase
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
        reset('export.post_fields');
        reset('restore.post');
        reset('db.schema');
        add_filter('db.schema', 'Lamb\Network\add_schema');
        \Lamb\Hooks\add_unique('export.post_fields', 'Lamb\Network\export_fields');
        \Lamb\Hooks\add_unique('restore.post', 'Lamb\Network\restore_fields');
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
    }

    public function testRegisterHooksAddsTheExportAndRestoreHooks(): void
    {
        reset('export.post_fields');
        reset('restore.post');
        register_hooks();

        $this->assertContains('Lamb\Network\export_fields', callbacks('export.post_fields'));
        $this->assertContains('Lamb\Network\restore_fields', callbacks('restore.post'));
    }

    public function testTheManifestEntryKeepsEveryValueCoreUsedToWrite(): void
    {
        $bean = R::dispense('post');
        $bean->body = 'Mine now.';
        $bean->slug = 'taken-over';
        $bean->created = '2026-07-14 09:30:00';
        $bean->updated = '2026-07-15 11:00:00';
        $bean->feed_locked = 1;
        $bean->version = 3;
        $bean->feed_name = 'example';
        $bean->feeditem_uuid = 'abc123';
        $bean->source_url = 'https://example.test/post';
        $id = R::store($bean);
        $plain = R::dispense('post');
        $plain->body = 'Mine.';
        $plain->created = '2026-07-16 09:30:00';
        R::store($plain);

        $posts = collect_posts();
        $entry = manifest_post_entry($posts[0], 'posts/2026/07/taken-over.md');
        $own = manifest_post_entry($posts[1], 'posts/2026/07/2.md');

        // The same keys and values as before the module owned feed_locked; only
        // feed_locked moved, from before post_version to the module fields.
        $this->assertSame(
            '{"path":"posts/2026/07/taken-over.md","id":' . $id . ',"slug":"taken-over",'
            . '"created":"2026-07-14 09:30:00","updated":"2026-07-15 11:00:00","draft":false,'
            . '"deleted":false,"deleted_at":null,"post_version":3,"feed_locked":true,'
            . '"feed_name":"example","feeditem_uuid":"abc123","source_url":"https://example.test/post"}',
            json_encode($entry, JSON_UNESCAPED_SLASHES)
        );
        // The author's own post keeps every key, as before.
        $this->assertFalse($own['feed_locked']);
        $this->assertArrayHasKey('feed_name', $own);
        $this->assertNull($own['feed_name']);
        $this->assertNull($own['feeditem_uuid']);
        $this->assertSame('source_url', array_key_last($own));
    }

    public function testARestoreWritesTheFeedColumnsAndAReplaceClearsThem(): void
    {
        $bean = import_post([
            'body' => "Mine now.\n",
            'feed_name' => 'example',
            'feeditem_uuid' => 'abc123',
            'feed_locked' => true,
            'import_uuid' => 'u1',
        ], static fn() => null);
        $this->assertSame('example', R::load('post', $bean->id)->feed_name);
        $this->assertSame('abc123', R::load('post', $bean->id)->feeditem_uuid);
        $this->assertSame(1, (int) R::load('post', $bean->id)->feed_locked);

        // A replace from an entry without them clears them, as a total restore must.
        import_post(['body' => "Mine now.\n", 'import_uuid' => 'u1'], static fn() => null, false, R::load('post', $bean->id));

        $this->assertNull(R::load('post', $bean->id)->feed_name);
        $this->assertNull(R::load('post', $bean->id)->feeditem_uuid);
        $this->assertSame(0, (int) R::load('post', $bean->id)->feed_locked);
    }

    public function testARestoreStoresOnlyStringsAndNullForTheFeedColumns(): void
    {
        // The manifest is untrusted: anything but a string or null reads as null.
        $bean = R::dispense('post');
        \Lamb\Network\restore_fields($bean, ['feed_name' => ['a'], 'feeditem_uuid' => 42]);
        $this->assertNull($bean->feed_name);
        $this->assertNull($bean->feeditem_uuid);

        $this->assertSame(0, $bean->feed_locked, 'an entry without feed_locked, as from an older archive, is unlocked');

        \Lamb\Network\restore_fields($bean, ['feed_name' => 'example', 'feeditem_uuid' => 'abc123', 'feed_locked' => true]);
        $this->assertSame('example', $bean->feed_name);
        $this->assertSame('abc123', $bean->feeditem_uuid);
        $this->assertSame(1, $bean->feed_locked);
    }
}
