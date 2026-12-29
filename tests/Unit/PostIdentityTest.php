<?php

namespace Tests\Unit;

use Lamb\Bootstrap;
use Lamb\Export;
use Lamb\Post;
use Lamb\Restore;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Response\feed_entry_id;

class PostIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        Bootstrap\ensure_schema();
    }

    public function testUpgradeBeforeRenamePreservesOldUrlsAndTimestamps(): void
    {
        foreach (array_merge(['café & tea', ''], range(10, 32)) as $slug) {
            R::exec("INSERT INTO post (slug, updated) VALUES (?, '2020-01-01')", [$slug]);
        }
        Bootstrap\ensure_post_identities();
        $ids = R::getCol('SELECT uuid FROM post ORDER BY id');
        $this->assertCount(25, array_unique($ids));
        $this->assertSame(ROOT_URL . '/status/2', feed_entry_id(R::load('post', 2)));
        $post = R::load('post', 1);
        $post->slug = 'new';
        Post\save($post);
        Bootstrap\ensure_post_identities();
        $this->assertSame($ids, R::getCol('SELECT uuid FROM post ORDER BY id'));
        $this->assertSame(['2020-01-01'], R::getCol('SELECT DISTINCT updated FROM post'));
        $this->assertSame(ROOT_URL . '/caf%C3%A9%20&%20tea', feed_entry_id(R::load('post', 1)));
        $new = Post\populate_bean("---\nslug: café & tea\n---\nBody");
        Post\save($new);
        $this->assertSame('urn:uuid:' . $new->uuid, feed_entry_id($new));
        $this->assertNotSame(feed_entry_id($post), feed_entry_id($new));
    }

    public function testPostFromOlderCodeAfterUpgradeKeepsItsId(): void
    {
        Bootstrap\ensure_post_identities();
        R::exec("INSERT INTO post (slug) VALUES ('old-code')");
        Bootstrap\ensure_post_identities();
        $post = R::load('post', 1);
        $post->slug = 'renamed';
        Post\save($post);
        $this->assertSame(ROOT_URL . '/old-code', feed_entry_id($post));
    }

    public function testOlderArchiveKeepsOriginalStatusAndSlugIds(): void
    {
        $manifest = ['site' => ['url' => ROOT_URL], 'posts' => [
            ['id' => 42, 'slug' => '', 'path' => 'posts/2026/07/status.md'],
            ['id' => 43, 'slug' => 'a b', 'path' => 'posts/2026/07/title.md'],
        ]];
        $items = Restore\manifest_items($manifest, static fn() => 'Body', 'https://override.example');
        foreach (['/status/42', '/a%20b'] as $index => $path) {
            $post = Restore\import_post($items[$index], static fn() => null);
            $this->assertNotEmpty($post->uuid);
            $this->assertSame(ROOT_URL . $path, feed_entry_id($post));
        }
    }

    public function testOlderArchiveUsesSuppliedOriginWhenSiteUrlIsMissing(): void
    {
        $manifest = ['posts' => [['id' => 42, 'path' => 'posts/2026/07/status.md']]];
        $items = Restore\manifest_items($manifest, static fn() => 'Body', ROOT_URL);
        $post = Restore\import_post($items[0], static fn() => null);
        $this->assertSame(ROOT_URL . '/status/42', feed_entry_id($post));
    }

    public function testExportIncludesTheOriginOfALegacyPath(): void
    {
        R::exec("INSERT INTO post (slug) VALUES ('original')");
        Bootstrap\ensure_post_identities();
        $this->assertSame(ROOT_URL . '/original', Export\collect_posts()[0]['legacy_feed_id']);
    }

    public function testConfiguredOriginSurvivesASiteMove(): void
    {
        R::exec("INSERT INTO post (slug) VALUES ('original')");
        $previous = getenv('LAMB_SITE_URL');
        try {
            putenv('LAMB_SITE_URL=https://before.example');
            Bootstrap\ensure_post_identities();
            putenv('LAMB_SITE_URL=https://after.example');
            Bootstrap\ensure_post_identities();
            $this->assertSame('https://before.example/original', feed_entry_id(R::load('post', 1)));
        } finally {
            putenv($previous === false ? 'LAMB_SITE_URL' : 'LAMB_SITE_URL=' . $previous);
        }
    }

    public function testRestoreCannotReuseAnExistingRelativeId(): void
    {
        R::exec("INSERT INTO post (slug) VALUES ('old')");
        Bootstrap\ensure_post_identities();
        $item = [
            'body' => 'Imported',
            'uuid' => Post\new_uuid(),
            'legacy_feed_id' => ROOT_URL . '/old',
        ];
        $copy = Restore\import_post($item, static fn() => null);
        $this->assertSame('urn:uuid:' . $item['uuid'], feed_entry_id($copy));
        $item['uuid'] = Post\new_uuid();
        $item['legacy_feed_id'] = '/relative';
        $copy = Restore\import_post($item, static fn() => null);
        $this->assertSame('urn:uuid:' . $item['uuid'], feed_entry_id($copy));
    }

    public function testRestoreKeepsIdentityUnlessTakenOrReplacing(): void
    {
        $post = Post\populate_bean("# First\n\nBody");
        Post\save($post);
        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',
            (string) $post->uuid
        );
        $post->legacy_feed_id = 'https://example.org/old';
        Post\save($post);
        $item = Export\manifest_post_entry(Export\collect_posts()[0], 'first.md');
        $item['body'] = $post->body;
        R::wipe('post');
        $download = static fn() => null;
        $copy = Restore\import_post($item, $download);
        $this->assertSame($post->uuid, $copy->uuid);
        $this->assertSame($post->legacy_feed_id, feed_entry_id($copy));
        $collision = Restore\import_post($item, $download);
        $this->assertNotSame($copy->uuid, $collision->uuid);
        $this->assertSame('urn:uuid:' . $collision->uuid, feed_entry_id($collision));
        $old = Restore\import_post(['body' => 'Older archive'], $download);
        $oldId = feed_entry_id($old);
        Restore\import_post($item, $download, false, $old);
        $this->assertSame($oldId, feed_entry_id($old));
    }
}
