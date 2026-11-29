<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\add_filter;
use function Lamb\Hooks\reset;
use function Lamb\is_notifiable;
use function Lamb\notifiable_clause;
use function Lamb\Post\populate_bean;
use function Lamb\Theme\attribution;

/**
 * The post hooks core fires so modules decide a post's attribution and whether
 * it notifies others, without core naming a module's columns. With no module
 * loaded, core still keeps the feed items a removed feed reader left behind out
 * of notifications (THIRD_PARTY_MARKER_COLUMNS).
 */
class PostHooksTest extends TestCase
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
        foreach (['post.attribution', 'post.notifiable', 'post.notifiable_sql', 'db.schema'] as $hook) {
            reset($hook);
        }
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
    }

    public function testAttributionIsEmptyWithNoModule(): void
    {
        $bean = R::dispense('post');
        $bean->feed_name = 'Left behind';

        $this->assertSame('', attribution($bean));
    }

    public function testAttributionReturnsWhatTheAttributionFilterBuilds(): void
    {
        add_filter('post.attribution', static fn(string $html, $bean): string => $html . 'From ' . $bean->id);
        $bean = R::dispense('post');
        $bean->id = 7;

        $this->assertSame('From 7', attribution($bean));
    }

    public function testAttributionSkipsAnAttributionCallbackThatFails(): void
    {
        add_filter('post.attribution', static fn(): string => 'Kept');
        add_filter('post.attribution', static function (): string {
            throw new \RuntimeException('broken module');
        });
        add_filter('post.attribution', static fn(): array => []);

        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertSame('Kept', attribution(R::dispense('post')));
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testADraftIsNeverNotifiable(): void
    {
        add_filter('post.notifiable', static fn(): bool => true);
        $bean = populate_bean("---\ndraft: true\n---\nDraft.");

        $this->assertFalse(is_notifiable($bean));
    }

    public function testTheNotifiableFilterDecides(): void
    {
        $bean = populate_bean('Mine.');
        $this->assertTrue(is_notifiable($bean));

        add_filter('post.notifiable', static fn(bool $notifiable, $post): bool => $notifiable && $post->body !== 'Mine.');
        $this->assertFalse(is_notifiable($bean));
    }

    public function testAFailingNotifiableCallbackFailsClosedAndKeepsTheSave(): void
    {
        add_filter('post.notifiable', static function (): bool {
            throw new \RuntimeException('broken module');
        });
        \register_webmention_write_hooks();
        $bean = populate_bean('Mine [a](https://other.example/a).');

        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertFalse(is_notifiable($bean));
            // mark_pending() asks inside the save's transaction.
            \Lamb\Post\save($bean, ['notify' => true]);
        } finally {
            ini_set('error_log', (string) $log);
        }

        $this->assertSame(1, R::count('post'));
        $this->assertEmpty(R::load('post', $bean->id)->webmentions_pending);
    }

    public function testAFeedItemLeftByARemovedFeedReaderIsNotNotifiable(): void
    {
        $bean = populate_bean('Copied from a feed.');
        $bean->feed_name = 'Old feed';

        $this->assertFalse(is_notifiable($bean));
    }

    /**
     * @group module-network
     */
    public function testWhileTheFeedReaderIsLoadedItsOwnRuleDecides(): void
    {
        // Its schema is declared, so core's guard for a removed module stands aside.
        add_filter('db.schema', 'Lamb\Network\add_schema');
        $bean = populate_bean('Copied from a feed.');
        $bean->feed_name = 'Some feed';
        $this->assertTrue(is_notifiable($bean), 'no post.notifiable callback registered');

        add_filter('post.notifiable', 'Lamb\Network\notifiable');
        $this->assertFalse(is_notifiable($bean));
    }

    public function testTheClauseIsAlwaysTrueWithNoConditions(): void
    {
        $this->assertSame(' 1 ', notifiable_clause());
    }

    public function testTheClauseAndsTheConditionsModulesAdd(): void
    {
        add_filter('post.notifiable_sql', static fn(array $c): array => [...$c, 'draft = 0 OR draft = 1']);
        add_filter('post.notifiable_sql', static fn(array $c): array => [...$c, "slug != 'x'"]);

        $this->assertSame(" (draft = 0 OR draft = 1) AND (slug != 'x') ", notifiable_clause());
    }

    public function testTheClauseRefusesSomethingOtherThanAListOfConditions(): void
    {
        add_filter('post.notifiable_sql', static fn(): string => '1');

        $this->expectException(\UnexpectedValueException::class);
        notifiable_clause();
    }

    public function testTheClauseKeepsOutFeedItemsLeftByARemovedFeedReader(): void
    {
        $own = R::dispense('post');
        $own->body = 'Mine';
        R::store($own);
        $feed = R::dispense('post');
        $feed->body = 'Theirs';
        $feed->feed_name = 'Old feed';
        R::store($feed);

        $this->assertSame([(int) $own->id], array_map('intval', R::getCol('SELECT id FROM post WHERE ' . notifiable_clause())));
    }
}
