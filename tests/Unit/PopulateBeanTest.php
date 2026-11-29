<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;
use SimplePie\Item as SimplePieItem;

use function Lamb\Post\parse_matter;
use function Lamb\Network\feed_fields;
use function Lamb\Network\populate_feed_bean;
use function Lamb\Post\populate_bean;

class PopulateBeanTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);

        global $config;
        $config = $config ?? [];
    }

    public function testPopulateBeanReturnsBean(): void
    {
        $bean = populate_bean('Hello world');
        $this->assertNotNull($bean);
    }

    public function testPopulateBeanSetsBodyText(): void
    {
        $bean = populate_bean('Hello world');
        $this->assertSame('Hello world', $bean->body);
    }

    public function testPopulateBeanSetsCreatedDate(): void
    {
        $bean = populate_bean('Hello world');
        $this->assertNotEmpty($bean->created);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}/', $bean->created);
    }

    public function testPopulateBeanSetsUpdatedDate(): void
    {
        $bean = populate_bean('Hello world');
        $this->assertNotEmpty($bean->updated);
    }

    public function testPopulateBeanExtractsSlugFromFrontMatter(): void
    {
        $text = "---\ntitle: My Post Title\n---\nContent here.";
        $bean = populate_bean($text);
        $this->assertSame('my-post-title', $bean->slug);
    }

    public function testPopulateBeanSetsEmptySlugForPlainText(): void
    {
        $bean = populate_bean('Just a plain status update.');
        $this->assertSame('', $bean->slug);
    }

    public function testPopulateBeanPopulatesTransformed(): void
    {
        $bean = populate_bean('Hello **world**');
        $this->assertNotEmpty($bean->transformed);
        $this->assertStringContainsString('world', $bean->transformed);
    }

    public function testPopulateBeanConvertsMarkdownInTransformed(): void
    {
        $bean = populate_bean('Hello **bold**');
        $this->assertStringContainsString('<strong>', $bean->transformed);
    }

    public function testPopulateBeanSetsDescriptionFromFirstLine(): void
    {
        $bean = populate_bean("First line content.\n\nSecond paragraph.");
        $this->assertNotEmpty($bean->description);
        $this->assertStringContainsString('First line', $bean->description);
    }

    public function testPopulateBeanReusesExistingBeanWhenProvided(): void
    {
        $existing = R::dispense('post');
        $existing->slug = 'preserved-slug';
        R::store($existing);

        $result = populate_bean('Updated content', $existing);
        $this->assertSame($existing->id, $result->id);
    }

    public function testPopulateBeanSetsDraftZeroForPublishedPost(): void
    {
        $bean = populate_bean("---\ntitle: Post\ndraft: false\n---\nContent.");
        $this->assertSame(0, $bean->draft);
    }

    public function testPopulateBeanSetsDraftOneForDraftPost(): void
    {
        $bean = populate_bean("---\ntitle: Draft\ndraft: true\n---\nContent.");
        $this->assertSame(1, $bean->draft);
    }

    /**
     * @group module-network
     */
    public function testFeedItemIsDraftByDefaultWhenNoConfigSet(): void
    {
        global $config;
        $saved = $config;
        unset($config['feeds_draft']);

        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-1');

        $bean = populate_feed_bean("Hello feed", feed_fields($item), 'test-feed');
        $config = $saved;

        $this->assertSame(1, $bean->draft);
    }

    /**
     * @group module-network
     */
    public function testFeedItemIsPublishedWhenFeedsDraftIsFalse(): void
    {
        global $config;
        $saved = $config;
        $config['feeds_draft'] = 'false';

        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-2');

        $bean = populate_feed_bean("Hello feed", feed_fields($item), 'test-feed');
        $config = $saved;

        $this->assertNotSame(1, $bean->draft);
    }

    private function makeStoredPublishedBean(): \RedBeanPHP\OODBBean
    {
        $bean = \RedBeanPHP\R::dispense('post');
        $bean->body = 'Existing post';
        $bean->draft = 0;
        \RedBeanPHP\R::store($bean);
        return $bean;
    }

    /**
     * @group module-network
     */
    public function testExistingPublishedFeedItemStaysPublishedOnCronUpdate(): void
    {
        global $config;
        $saved = $config;
        unset($config['feeds_draft']);

        $bean = $this->makeStoredPublishedBean();

        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-3');

        $bean = populate_feed_bean("Hello feed", feed_fields($item), 'test-feed', $bean);
        $config = $saved;

        $this->assertNotSame(1, $bean->draft);
    }

    /**
     * @group module-network
     */
    public function testExistingPublishedFeedItemStaysPublishedWhenFeedsDraftTrue(): void
    {
        global $config;
        $saved = $config;
        $config['feeds_draft'] = 'true';

        $bean = $this->makeStoredPublishedBean();

        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-4');

        $bean = populate_feed_bean("Hello feed", feed_fields($item), 'test-feed', $bean);
        $config = $saved;

        $this->assertNotSame(1, $bean->draft);
    }

    public function testRemovingDraftFromFrontMatterOfAStoredPostPublishesIt(): void
    {
        $bean = \RedBeanPHP\R::dispense('post');
        $bean->body = "---\ndraft: true\n---\nContent.";
        $bean->draft = 1;
        \RedBeanPHP\R::store($bean);

        $bean = populate_bean("---\ntitle: Now live\n---\nContent.", $bean);

        $this->assertSame(0, $bean->draft);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function feedBodies(): array
    {
        return [
            'with a title' => ["---\ntitle: Hello feed\n---\n\nFeed content"],
            'without a title' => ['Feed content'],
        ];
    }

    /**
     * @dataProvider feedBodies
     * @group module-network
     */
    public function testNewFeedDraftCarriesDraftTrueInItsFrontMatter(string $text): void
    {
        global $config;
        $saved = $config;
        $config['feeds_draft'] = true;

        $bean = populate_feed_bean($text, feed_fields($this->makeFeedItem('draft-fm-1')), 'test-feed');
        $config = $saved;

        $this->assertSame(1, $bean->draft);
        $this->assertTrue(parse_matter($bean->body)['draft'] ?? null);
    }

    /**
     * @group module-network
     */
    public function testNewFeedDraftKeepsItsTitleInFrontMatter(): void
    {
        global $config;
        $saved = $config;
        $config['feeds_draft'] = true;

        $bean = populate_feed_bean("---\ntitle: Hello feed\n---\n\nFeed content", feed_fields($this->makeFeedItem('draft-fm-2')), 'test-feed');
        $config = $saved;

        $this->assertSame('Hello feed', parse_matter($bean->body)['title']);
        $this->assertSame('Hello feed', $bean->title);
    }

    /**
     * @dataProvider feedBodies
     * @group module-network
     */
    public function testResyncedFeedDraftKeepsDraftTrueInItsFrontMatter(string $text): void
    {
        $stored = R::dispense('post');
        $stored->body = 'Old content';
        $stored->draft = 1;
        R::store($stored);

        $bean = populate_feed_bean($text, feed_fields($this->makeFeedItem('draft-fm-3')), 'test-feed', $stored);

        $this->assertSame(1, $bean->draft);
        $this->assertTrue(parse_matter($bean->body)['draft'] ?? null);
    }

    /**
     * @dataProvider feedBodies
     * @group module-network
     */
    public function testPublishedFeedPostHasNoDraftLineInItsFrontMatter(string $text): void
    {
        $stored = R::dispense('post');
        $stored->body = 'Old content';
        $stored->draft = 0;
        R::store($stored);

        $bean = populate_feed_bean($text, feed_fields($this->makeFeedItem('draft-fm-4')), 'test-feed', $stored);

        $this->assertArrayNotHasKey('draft', parse_matter($bean->body));
        $this->assertStringNotContainsString('draft', $bean->body);
    }

    /**
     * @dataProvider feedBodies
     * @group module-network
     */
    public function testFeedPostIngestedAsPublishedHasNoDraftLineInItsFrontMatter(string $text): void
    {
        global $config;
        $saved = $config;
        $config['feeds_draft'] = 'false';

        $bean = populate_feed_bean($text, feed_fields($this->makeFeedItem('draft-fm-5')), 'test-feed');
        $config = $saved;

        $this->assertStringNotContainsString('draft', $bean->body);
    }

    public function testPopulateBeanSetsCurrentVersion(): void
    {
        $bean = populate_bean('Hello world');
        $this->assertSame(POST_VERSION, $bean->version);
    }

    public function testPopulateBeanNormalisesIosSmartDashFenceForSlug(): void
    {
        // iOS "Smart Punctuation" rewrites the typed `---` fence as `—-`.
        $text = "\u{2014}-\ntitle: My Post Title\n\u{2014}-\nContent here.";
        $bean = populate_bean($text);
        $this->assertSame('my-post-title', $bean->slug);
    }

    public function testPopulateBeanRewritesMangledFenceInStoredBody(): void
    {
        $text = "\u{2014}-\ntitle: Hello World\n\u{2014}-\nContent.";
        $bean = populate_bean($text);
        $this->assertStringStartsWith("---\n", $bean->body);
        $this->assertStringNotContainsString("\u{2014}", $bean->body);
    }

    public function testPopulateBeanNormalisesDoubleEmDashFence(): void
    {
        $text = "\u{2014}\u{2014}\ntitle: Double Dash\n\u{2014}\u{2014}\nBody.";
        $bean = populate_bean($text);
        $this->assertSame('double-dash', $bean->slug);
    }

    public function testPopulateBeanLeavesEmDashesInContentUntouched(): void
    {
        $text = "A plain status \u{2014} with an em dash in it.";
        $bean = populate_bean($text);
        $this->assertSame($text, $bean->body);
        $this->assertSame('', $bean->slug);
    }

    /**
     * @group module-network
     */
    public function testPopulateBeanSetsSourceUrlFromFeedItem(): void
    {
        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-src');
        $item->method('get_permalink')->willReturn('https://example.com/article');

        $bean = populate_feed_bean("Feed content", feed_fields($item), 'test-feed');

        $this->assertSame('https://example.com/article', $bean->source_url);
    }

    /**
     * @group module-network
     */
    public function testPopulateBeanRejectsNonHttpPermalinkScheme(): void
    {
        // A malicious/compromised feed's permalink is rendered into an <a
        // href> by Theme\attribution() — a javascript: URI must never reach
        // source_url (issue: stored XSS via feed attribution link).
        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn('test-id-xss');
        $item->method('get_permalink')->willReturn('javascript:alert(document.cookie)');

        $bean = populate_feed_bean("Feed content", feed_fields($item), 'test-feed');

        $this->assertNull($bean->source_url);
    }

    private function makeFeedItem(string $id): SimplePieItem
    {
        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn('2024-01-01 00:00:00');
        $item->method('get_id')->willReturn($id);
        return $item;
    }

    /**
     * @group module-network
     */
    public function testFeedItemSlugIsPrefixedWithFeedName(): void
    {
        $text = "---\ntitle: Hello World\n---\nContent.";
        $bean = populate_feed_bean($text, feed_fields($this->makeFeedItem('item-1')), 'myfeed');

        $this->assertSame('myfeed-hello-world', $bean->slug);
    }

    /**
     * @group module-network
     */
    public function testSameTitleFromTwoFeedsYieldsDistinctSlugs(): void
    {
        $text = "---\ntitle: Hello World\n---\nContent.";
        $a = populate_feed_bean($text, feed_fields($this->makeFeedItem('item-a')), 'feeda');
        $b = populate_feed_bean($text, feed_fields($this->makeFeedItem('item-b')), 'feedb');

        $this->assertSame('feeda-hello-world', $a->slug);
        $this->assertSame('feedb-hello-world', $b->slug);
        $this->assertNotSame($a->slug, $b->slug);
    }

    /**
     * @group module-network
     */
    public function testCronUpdateDoesNotDoublePrefixSlug(): void
    {
        $text = "---\ntitle: Hello World\n---\nContent.";
        $item = $this->makeFeedItem('item-upd');
        $bean = populate_feed_bean($text, feed_fields($item), 'myfeed');
        R::store($bean);

        // Cron's update_item() runs the same bean through populate_bean again.
        $bean = populate_feed_bean($text, feed_fields($item), 'myfeed', $bean);

        $this->assertSame('myfeed-hello-world', $bean->slug);
    }

    /**
     * @group module-network
     */
    public function testCronUpdatePreservesOriginalCreatedDate(): void
    {
        // Renaming an upstream entry bumps its feed date, which trips update_item().
        // The re-sync must keep the original `created` — only `updated` tracks the
        // feed — or the post jumps to the top of a created-sorted listing.
        $first = $this->createMock(SimplePieItem::class);
        $first->method('get_date')->willReturn('2020-01-01 00:00:00');
        $first->method('get_updated_date')->willReturn('2020-01-01 00:00:00');
        $first->method('get_id')->willReturn('rel-1');

        $bean = populate_feed_bean('Release notes', feed_fields($first), 'gh');
        R::store($bean);
        $this->assertSame('2020-01-01 00:00:00', $bean->created);

        $renamed = $this->createMock(SimplePieItem::class);
        $renamed->method('get_date')->willReturn('2026-08-22 12:00:00');
        $renamed->method('get_updated_date')->willReturn('2026-08-22 12:00:00');
        $renamed->method('get_id')->willReturn('rel-1');

        $bean = populate_feed_bean('Release notes', feed_fields($renamed), 'gh', $bean);

        $this->assertSame('2020-01-01 00:00:00', $bean->created);
        $this->assertSame('2026-08-22 12:00:00', $bean->updated);
    }

    public function testNonFeedPostSlugIsNotPrefixed(): void
    {
        $bean = populate_bean("---\ntitle: Hello World\n---\nContent.");
        $this->assertSame('hello-world', $bean->slug);
    }

    // syndicated-to front matter → bean->syndicated_to

    public function testPopulateBeanExtractsSyndicatedTo(): void
    {
        $text = "---\nsyndicated-to: https://bsky.app/profile/me\n---\nContent.";
        $bean = populate_bean($text);
        $this->assertSame('https://bsky.app/profile/me', $bean->syndicated_to);
    }

    public function testPopulateBeanSyndicatedToEmptyWhenAbsent(): void
    {
        $bean = populate_bean('Just content.');
        $this->assertSame('', $bean->syndicated_to);
    }

    public function testPopulateBeanExtractsMultipleSyndicatedToUrls(): void
    {
        $text = "---\nsyndicated-to: https://bsky.app/profile/me https://mastodon.social/@me\n---\nContent.";
        $bean = populate_bean($text);
        $this->assertSame('https://bsky.app/profile/me https://mastodon.social/@me', $bean->syndicated_to);
    }
}
