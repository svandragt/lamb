<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\callbacks;
use function Lamb\Hooks\reset;
use function Lamb\is_notifiable;
use function Lamb\Network\register_hooks;
use function Lamb\notifiable_clause;
use function Lamb\Post\populate_bean;
use function Lamb\Post\save;
use function Lamb\Theme\attribution;

/**
 * The feed reader's answers to the post hooks core fires: the "Via" attribution,
 * keeping feed items out of notifications, and taking a feed item over when the
 * author edits it.
 *
 * @group module-network
 */
class NetworkPostHooksTest extends TestCase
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
        \Lamb\Post\reset_subscribers();
        reset('db.schema');
        add_filter('db.schema', 'Lamb\Network\add_schema');
        \register_network_post_hooks();

        global $config;
        $config['feeds'] = [
            'ExampleBlog' => 'https://example.com/feed',
            'AnotherFeed' => 'https://another.com/rss',
        ];
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
    }

    public function testRegisterHooksAddsThePostHooks(): void
    {
        foreach (['post.attribution', 'post.notifiable', 'post.notifiable_sql', 'post.saving'] as $hook) {
            reset($hook);
        }
        register_hooks();

        $this->assertSame(['Lamb\Network\attribution'], callbacks('post.attribution'));
        $this->assertSame(['Lamb\Network\notifiable'], callbacks('post.notifiable'));
        $this->assertSame(['Lamb\Network\notifiable_sql'], callbacks('post.notifiable_sql'));
        $this->assertSame(['Lamb\Network\lock_on_author_edit'], callbacks('post.saving'));
    }

    public function testNoAttributionForTheAuthorsOwnPost(): void
    {
        $this->assertSame('', attribution(R::dispense('post')));
    }

    public function testAttributionLinksTheFeedFromConfig(): void
    {
        $bean = R::dispense('post');
        $bean->feed_name = 'ExampleBlog';

        $this->assertSame(
            'Via <a href="https://example.com/feed" title="View ExampleBlog">ExampleBlog</a>',
            attribution($bean)
        );

        $bean->feed_name = 'AnotherFeed';
        $this->assertStringContainsString('https://another.com/rss', attribution($bean));
    }

    public function testAttributionPrefersTheItemsSourceUrl(): void
    {
        $bean = R::dispense('post');
        $bean->feed_name = 'ExampleBlog';
        $bean->source_url = 'https://example.com/original-article';

        $this->assertStringContainsString('href="https://example.com/original-article"', attribution($bean));
    }

    public function testAttributionRejectsAJavascriptSourceUrl(): void
    {
        // Defense-in-depth: even if a non-http(s) source_url reaches this point
        // (an old row from before ingestion validated it), it is never an href.
        $bean = R::dispense('post');
        $bean->feed_name = 'Test<Feed>';
        $bean->source_url = 'javascript:alert(document.cookie)';

        $this->assertSame('Via Test&lt;Feed&gt;', attribution($bean));
    }

    public function testAFeedItemIsNotNotifiable(): void
    {
        $bean = populate_bean('Copied.');
        $this->assertTrue(is_notifiable($bean));

        $bean->feed_name = 'ExampleBlog';
        $this->assertFalse(is_notifiable($bean));
    }

    public function testTheClauseKeepsFeedItemsOutOfAQuery(): void
    {
        $feed = R::dispense('post');
        $feed->feed_name = 'ExampleBlog';
        R::store($feed);
        $own = R::dispense('post');
        $own->feed_name = '';
        R::store($own);

        $this->assertSame([(int) $own->id], array_map('intval', R::getCol('SELECT id FROM post WHERE ' . notifiable_clause())));
    }

    public function testTheClauseNamesNoColumnTheTableLacks(): void
    {
        R::store(R::dispense('post'));

        $this->assertSame(' 1 ', notifiable_clause());
    }

    public function testAnAuthorEditTakesAFeedItemOver(): void
    {
        $bean = populate_bean('Copied.');
        $bean->feeditem_uuid = md5('ExampleBlog' . 'item-1');

        save($bean);
        $this->assertEmpty($bean->feed_locked, 'a crawl save does not lock');

        save($bean, ['author_edit' => true]);
        $this->assertSame(1, (int) R::load('post', $bean->id)->feed_locked);
    }

    public function testAnAuthorEditOfTheirOwnPostLocksNothing(): void
    {
        $bean = populate_bean('Mine.');

        save($bean, ['author_edit' => true]);

        $this->assertEmpty($bean->feed_locked);
    }
}
