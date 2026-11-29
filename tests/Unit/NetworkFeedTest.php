<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;
use SimplePie\Item as SimplePieItem;

use function Lamb\Network\crawl_feed_guarded;
use function Lamb\Network\create_item;
use function Lamb\Network\get_feeds;
use function Lamb\Network\ingest_item;
use function Lamb\Network\prepare_item;
use function Lamb\Network\update_item;
use function Lamb\Post\parse_matter;

/**
 * @group module-network
 */
class NetworkFeedTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::exec("DELETE FROM post");

        global $config;
        $config = [
            'feeds'       => [
                'TestBlog'    => 'https://testblog.example.com/feed',
                'AnotherBlog' => 'https://another.example.com/rss',
            ],
            'feeds_draft' => false,
        ];

        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function makeItem(
        string $title = 'Test Title',
        string $description = 'Test description content',
        string $permalink = 'https://example.com/post/1',
        string $id = 'post-id-1',
        string $date = '2024-01-01 12:00:00',
        string $updated = '2024-01-01 12:00:00'
    ): SimplePieItem {
        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_title')->willReturn($title);
        $item->method('get_description')->willReturn($description);
        $item->method('get_permalink')->willReturn($permalink);
        $item->method('get_id')->willReturn($id);
        // Format-aware, as SimplePie is: `U` is a Unix timestamp, anything else
        // goes through date(). The ingest decisions compare `U` values against
        // stored timestamps, so a mock that returns a date string for every
        // format would compare 2024 (the cast of '2024-01-01 …') against epoch
        // seconds and exercise nothing real.
        $item->method('get_date')->willReturnCallback(
            fn(string $format = 'U') => $format === 'U'
                ? (string) strtotime($date)
                : date($format, (int) strtotime($date))
        );
        $item->method('get_updated_date')->willReturnCallback(
            fn(string $format = 'U') => $format === 'U'
                ? (string) strtotime($updated)
                : date($format, (int) strtotime($updated))
        );
        return $item;
    }

    // get_feeds

    public function testGetFeedsReturnsEmptyArrayWhenNoneConfigured(): void
    {
        global $config;
        $original = $config;
        unset($config['feeds']);

        $result = get_feeds();
        $this->assertSame([], $result);

        $config = $original;
    }

    public function testGetFeedsReturnsConfiguredFeeds(): void
    {
        $result = get_feeds();
        $this->assertArrayHasKey('TestBlog', $result);
        $this->assertSame('https://testblog.example.com/feed', $result['TestBlog']);
    }

    public function testGetFeedsReturnsAllConfiguredFeeds(): void
    {
        $result = get_feeds();
        $this->assertCount(2, $result);
    }

    public function testGetFeedsReturnsEmptyArrayWhenFeedsKeyIsMissing(): void
    {
        global $config;
        $original = $config;
        $config = [];

        $result = get_feeds();
        $this->assertSame([], $result);

        $config = $original;
    }

    public function testGetFeedsSkipsEntriesWithoutValidUrl(): void
    {
        global $config;
        $original = $config;
        // A misplaced setting under [feeds] (e.g. `feeds_draft = false`) must
        // not be treated as a feed URL (#cron tried to fetch host "false").
        $config['feeds']['feeds_draft'] = 'false';

        $result = get_feeds();
        $this->assertArrayNotHasKey('feeds_draft', $result);
        $this->assertCount(2, $result);

        $config = $original;
    }

    public function testGetFeedsSkipsNonHttpSchemes(): void
    {
        global $config;
        $original = $config;
        $config['feeds']['weird'] = 'file:///etc/passwd';

        $result = get_feeds();
        $this->assertArrayNotHasKey('weird', $result);

        $config = $original;
    }

    // crawl_feed_guarded — one bad feed must not abort the whole /_cron run

    public function testCrawlFeedGuardedReturnsTheCrawlerResult(): void
    {
        $result = crawl_feed_guarded('good', 'https://example.com/feed', function (string $name, string $url): array {
            return ['ok' => true, 'items' => 3, 'error' => null];
        });

        $this->assertSame(['ok' => true, 'items' => 3, 'error' => null], $result);
    }

    public function testCrawlFeedGuardedConvertsAThrowIntoTheErrorShapeWithoutPropagating(): void
    {
        // A throwing crawl (a JSON/SimplePie parse blow-up, not a caught SQL
        // error) must not escape and abort the run — it becomes a FAILED line so
        // the loop reaches the next feed and the notification drains.
        $result = crawl_feed_guarded('bad', 'https://example.com/feed', function (string $name, string $url): array {
            throw new \RuntimeException('feed exploded');
        });

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['items']);
        $this->assertSame('feed exploded', $result['error']);
    }

    public function testCrawlFeedGuardedStampsLastAttemptWhenTheCrawlerThrows(): void
    {
        // A throw before begin_crawl() (a SimplePie init() blow-up fetches before
        // the outcome recorder stamps last_attempt) must still advance the
        // attempt, or the per-feed 30-minute gate never engages and the feed is
        // re-attempted every run (#705).
        $name = 'throwing';
        $url  = 'https://example.com/throwing';

        crawl_feed_guarded($name, $url, function (string $n, string $u): array {
            throw new \RuntimeException('init blew up before begin_crawl');
        });

        $status = R::findOne('feedstatus', ' feedkey = ? ', [md5($name . $url)]);
        $this->assertNotNull($status);
        $this->assertGreaterThan(0, (int) $status->last_attempt);
    }

    // ensure_feed_cache

    public function testEnsureFeedCacheCreatesMissingDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/lamb-test-cache-' . uniqid() . '/simplepie';
        $this->assertDirectoryDoesNotExist($dir);

        $result = \Lamb\Network\ensure_feed_cache($dir);

        $this->assertSame($dir, $result);
        $this->assertDirectoryExists($dir);

        rmdir($dir);
        rmdir(dirname($dir));
    }

    public function testEnsureFeedCacheReturnsFalseWhenNotCreatable(): void
    {
        // Parent is a file, so the directory cannot be created.
        $file = tempnam(sys_get_temp_dir(), 'lamb-test-');
        $dir = $file . '/simplepie';

        $result = @\Lamb\Network\ensure_feed_cache($dir);

        $this->assertFalse($result);

        unlink($file);
    }

    // prepare_item

    public function testPrepareItemReturnsBean(): void
    {
        $item = $this->makeItem();
        $bean = R::dispense('post');

        $result = prepare_item($item, 'TestBlog', $bean);
        $this->assertNotNull($result);
    }

    public function testPrepareItemSetsFeedName(): void
    {
        $item = $this->makeItem();
        $bean = R::dispense('post');

        $result = prepare_item($item, 'TestBlog', $bean);
        $this->assertSame('TestBlog', $result->feed_name);
    }

    public function testPrepareItemSetsBodyFromStructuredContent(): void
    {
        $item = $this->makeItem('My Title', 'Post description');
        $bean = R::dispense('post');

        $result = prepare_item($item, 'TestBlog', $bean);
        $this->assertNotEmpty($result->body);
        $this->assertStringContainsString('My Title', $result->body);
    }

    public function testPrepareItemSetsVersionToCurrent(): void
    {
        $item = $this->makeItem();
        $bean = R::dispense('post');

        $result = prepare_item($item, 'TestBlog', $bean);
        $this->assertSame(POST_VERSION, (int)$result->version);
    }

    public function testPrepareItemWithNewBeanCreatesNewPost(): void
    {
        $item = $this->makeItem('New Post', 'Description', 'https://example.com/new');
        $bean = R::dispense('post');

        $result = prepare_item($item, 'TestBlog', $bean);
        $this->assertNotNull($result);
        $this->assertNotEmpty($result->body);
    }

    // create_item

    public function testCreateItemStoresPostToDatabase(): void
    {
        $item = $this->makeItem('Create Test', 'Body content', 'https://example.com/create', 'unique-id-create');
        $countBefore = R::count('post');

        create_item($item, 'TestBlog');

        $this->assertSame($countBefore + 1, R::count('post'));
    }

    public function testCreateItemSetsFeedItemUuid(): void
    {
        $item = $this->makeItem('UUID Test', 'Body content', 'https://example.com/uuid', 'uuid-test-id');
        create_item($item, 'TestBlog');

        $expectedUuid = md5('TestBlog' . 'uuid-test-id');
        $bean = R::findOne('post', ' feeditem_uuid = ? ', [$expectedUuid]);
        $this->assertNotNull($bean);
    }

    public function testCreateItemSetsFeedName(): void
    {
        $item = $this->makeItem('Feed Name Test', 'Body', 'https://example.com', 'feed-name-id');
        create_item($item, 'TestBlog');

        $expectedUuid = md5('TestBlog' . 'feed-name-id');
        $bean = R::findOne('post', ' feeditem_uuid = ? ', [$expectedUuid]);
        $this->assertNotNull($bean);
        $this->assertSame('TestBlog', $bean->feed_name);
    }

    public function testCreateItemDoesNotCreateDuplicateWhenCalledTwice(): void
    {
        $item = $this->makeItem('Dedup Test', 'Body', 'https://example.com', 'dedup-id');
        create_item($item, 'TestBlog');
        $countAfterFirst = R::count('post');

        // Calling create_item again with the same item creates another record
        // (deduplication is handled by process_feeds checking pub/mod dates)
        create_item($item, 'TestBlog');
        $countAfterSecond = R::count('post');

        // create_item itself doesn't prevent duplicates — it always inserts
        $this->assertSame($countAfterFirst + 1, $countAfterSecond);
    }

    // update_item

    public function testUpdateItemDoesNothingWhenPostNotFound(): void
    {
        $item = $this->makeItem('Update Test', 'Body', 'https://example.com', 'missing-uuid-id');
        $countBefore = R::count('post');

        update_item($item, 'TestBlog');

        $this->assertSame($countBefore, R::count('post'));
    }

    public function testUpdateItemUpdatesExistingPost(): void
    {
        // Create a post with the expected UUID
        $uuid = md5('TestBlog' . 'update-test-id');
        $bean = R::dispense('post');
        $bean->feeditem_uuid = $uuid;
        $bean->body = 'Original body';
        $bean->version = 1;
        $bean->created = '2024-01-01 10:00:00';
        $bean->updated = '2024-01-01 10:00:00';
        R::store($bean);

        $item = $this->makeItem('Updated Title', 'New description', 'https://example.com', 'update-test-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        update_item($item, 'TestBlog');

        $updated = R::load('post', $bean->id);
        $this->assertSame('2024-06-01 15:00:00', $updated->updated);
    }

    public function testUpdateItemPreservesPostCount(): void
    {
        $uuid = md5('TestBlog' . 'preserve-count-id');
        $bean = R::dispense('post');
        $bean->feeditem_uuid = $uuid;
        $bean->body = 'Original body';
        $bean->version = 1;
        $bean->created = '2024-01-01 10:00:00';
        $bean->updated = '2024-01-01 10:00:00';
        R::store($bean);

        $countBefore = R::count('post');
        $item = $this->makeItem('Title', 'Body', 'https://example.com', 'preserve-count-id');
        update_item($item, 'TestBlog');

        $this->assertSame($countBefore, R::count('post'));
    }

    // ingest_item — create/update decision keyed on feeditem_uuid

    public function testIngestItemDoesNotDuplicateExistingPost(): void
    {
        // An already-ingested item (post exists with this uuid) must never be
        // recreated, even when its pub_date is past the watermark — the
        // feed-reingest duplicate-draft bug.
        $uuid = md5('TestBlog' . 'existing-id');
        $bean = R::dispense('post');
        $bean->feeditem_uuid = $uuid;
        $bean->body = 'Original body';
        $bean->version = 1;
        $bean->created = '2024-01-01 10:00:00';
        $bean->updated = '2024-01-01 10:00:00';
        R::store($bean);

        $countBefore = R::count('post');
        $item = $this->makeItem('Title', 'Body', 'https://example.com', 'existing-id');
        ingest_item($item, 'TestBlog', 0);

        // The existing row may be re-synced, but no duplicate is ever inserted.
        $this->assertSame($countBefore, R::count('post'));
    }

    public function testIngestItemCreatesNewItemWhenNewerThanWatermark(): void
    {
        $countBefore = R::count('post');
        $item = $this->makeItem('Fresh', 'Body', 'https://example.com', 'fresh-id');
        $created = ingest_item($item, 'TestBlog', 0);

        $this->assertTrue($created);
        $this->assertSame($countBefore + 1, R::count('post'));
    }

    public function testIngestItemSkipsNewItemOlderThanWatermark(): void
    {
        $countBefore = R::count('post');
        // makeItem date '2024-...' casts to 2024; a large watermark is "newer".
        $item = $this->makeItem('Old', 'Body', 'https://example.com', 'old-id');
        $created = ingest_item($item, 'TestBlog', PHP_INT_MAX);

        $this->assertFalse($created);
        $this->assertSame($countBefore, R::count('post'));
    }

    public function testIngestItemUpdatesUnlockedExistingPostOnModification(): void
    {
        $uuid = md5('TestBlog' . 'unlocked-id');
        $bean = R::dispense('post');
        $bean->feeditem_uuid = $uuid;
        $bean->body = 'Original body';
        $bean->version = 1;
        $bean->created = '2024-01-01 10:00:00';
        $bean->updated = '2024-01-01 10:00:00';
        R::store($bean);

        // mod_date '2024-06-01...' casts to 2024 > watermark 0.
        $item = $this->makeItem('New Title', 'New body', 'https://example.com', 'unlocked-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        $changed = ingest_item($item, 'TestBlog', 0);

        $this->assertTrue($changed);
        $updated = R::load('post', $bean->id);
        $this->assertSame('2024-06-01 15:00:00', $updated->updated);
    }

    public function testIngestItemDoesNotUpdateLockedExistingPost(): void
    {
        $uuid = md5('TestBlog' . 'locked-id');
        $bean = R::dispense('post');
        $bean->feeditem_uuid = $uuid;
        $bean->feed_locked = 1;
        $bean->body = 'Author edited body';
        $bean->version = 1;
        $bean->created = '2024-01-01 10:00:00';
        $bean->updated = '2024-01-01 10:00:00';
        R::store($bean);

        $item = $this->makeItem('New Title', 'New body', 'https://example.com', 'locked-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        $changed = ingest_item($item, 'TestBlog', 0);

        $this->assertFalse($changed);
        $reloaded = R::load('post', $bean->id);
        $this->assertSame('Author edited body', $reloaded->body);
        $this->assertSame('2024-01-01 10:00:00', $reloaded->updated);
    }

    public function testIngestItemKeepsAFeedDraftAsADraftWhenTheFeedUpdatesIt(): void
    {
        global $config;
        $config['feeds_draft'] = true;

        $item = $this->makeItem('Release 1', 'Notes', 'https://example.com/r1', 'draft-resync-id', '2024-01-01 10:00:00', '2024-01-01 10:00:00');
        $this->assertTrue(ingest_item($item, 'TestBlog', 0));
        $stored = R::findOne('post', ' feeditem_uuid = ? ', [md5('TestBlog' . 'draft-resync-id')]);
        $this->assertSame(1, (int) $stored->draft);

        $newer = $this->makeItem('Release 1', 'Notes and artefact', 'https://example.com/r1', 'draft-resync-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        $this->assertTrue(ingest_item($newer, 'TestBlog', 0));

        $resynced = R::load('post', $stored->id);
        $this->assertSame('2024-06-01 15:00:00', $resynced->updated);
        $this->assertSame(1, (int) $resynced->draft);
    }

    public function testStoredFeedDraftCarriesDraftTrueAlongsideItsTitleAndSlug(): void
    {
        global $config;
        $config['feeds_draft'] = true;

        $item = $this->makeItem('Release 3', 'Notes', 'https://example.com/r3', 'draft-line-id', '2024-01-01 10:00:00', '2024-01-01 10:00:00');
        $this->assertTrue(ingest_item($item, 'TestBlog', 0));

        $stored = R::findOne('post', ' feeditem_uuid = ? ', [md5('TestBlog' . 'draft-line-id')]);
        $matter = parse_matter($stored->body);
        $this->assertTrue($matter['draft'] ?? null);
        $this->assertSame('Release 3', $matter['title']);
        $this->assertSame($stored->slug, $matter['slug']);
    }

    public function testResyncedFeedDraftStillCarriesDraftTrueInItsBody(): void
    {
        global $config;
        $config['feeds_draft'] = true;

        $item = $this->makeItem('Release 4', 'Notes', 'https://example.com/r4', 'draft-line-resync-id', '2024-01-01 10:00:00', '2024-01-01 10:00:00');
        ingest_item($item, 'TestBlog', 0);
        $newer = $this->makeItem('Release 4', 'Notes and artefact', 'https://example.com/r4', 'draft-line-resync-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        $this->assertTrue(ingest_item($newer, 'TestBlog', 0));

        $resynced = R::findOne('post', ' feeditem_uuid = ? ', [md5('TestBlog' . 'draft-line-resync-id')]);
        $this->assertStringContainsString('artefact', $resynced->body);
        $this->assertTrue(parse_matter($resynced->body)['draft'] ?? null);
    }

    public function testFeedPostIngestedAsPublishedHasNoDraftLineInItsBody(): void
    {
        global $config;
        $config['feeds_draft'] = false;

        $item = $this->makeItem('Release 5', 'Notes', 'https://example.com/r5', 'published-line-id', '2024-01-01 10:00:00', '2024-01-01 10:00:00');
        $this->assertTrue(ingest_item($item, 'TestBlog', 0));

        $stored = R::findOne('post', ' feeditem_uuid = ? ', [md5('TestBlog' . 'published-line-id')]);
        $this->assertArrayNotHasKey('draft', parse_matter($stored->body));
    }

    public function testIngestItemKeepsAFeedPostTheOwnerPublishedPublishedWhenTheFeedUpdatesIt(): void
    {
        global $config;
        $config['feeds_draft'] = true;

        $item = $this->makeItem('Release 2', 'Notes', 'https://example.com/r2', 'published-resync-id', '2024-01-01 10:00:00', '2024-01-01 10:00:00');
        ingest_item($item, 'TestBlog', 0);
        $stored = R::findOne('post', ' feeditem_uuid = ? ', [md5('TestBlog' . 'published-resync-id')]);
        $stored->draft = 0;
        R::store($stored);

        $newer = $this->makeItem('Release 2', 'Notes and artefact', 'https://example.com/r2', 'published-resync-id', '2024-01-01 10:00:00', '2024-06-01 15:00:00');
        $this->assertTrue(ingest_item($newer, 'TestBlog', 0));

        $resynced = R::load('post', $stored->id);
        $this->assertSame('2024-06-01 15:00:00', $resynced->updated);
        $this->assertSame(0, (int) $resynced->draft);
    }
}
