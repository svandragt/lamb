<?php

namespace Tests\Unit;

use Lamb\Network\JsonFeedItem;
use PHPUnit\Framework\TestCase;
use SimplePie\Item as SimplePieItem;

use function Lamb\Network\feed_urls;
use function Lamb\Network\feed_fields;

/**
 * The plain fields Network\feed_fields() hands Post\populate_bean(), and the
 * shared feed URL list, so core needs no feed library.
 */
class FeedFieldsTest extends TestCase
{
    /**
     * @group module-network
     */
    public function testAJsonFeedItemWithEveryField(): void
    {
        $fields = feed_fields(new JsonFeedItem([
            'id' => 'item-1',
            'url' => 'https://example.com/1',
            'date_published' => '2026-01-02T03:04:05+00:00',
            'date_modified' => '2026-01-03T03:04:05+00:00',
        ]));

        $this->assertSame('item-1', $fields['id']);
        $this->assertSame('https://example.com/1', $fields['permalink']);
        $this->assertNotNull($fields['created']);
        $this->assertNotNull($fields['updated']);
    }

    /**
     * @group module-network
     */
    public function testAJsonFeedItemWithNoIdUrlOrDates(): void
    {
        $this->assertSame(
            ['id' => '', 'created' => null, 'updated' => null, 'permalink' => null],
            feed_fields(new JsonFeedItem([]))
        );
    }

    /**
     * @group module-network
     */
    public function testASimplePieItemWithNoIdOrPermalink(): void
    {
        $item = $this->createMock(SimplePieItem::class);
        $item->method('get_date')->willReturn('2020-01-01 00:00:00');
        $item->method('get_updated_date')->willReturn(null);
        $item->method('get_id')->willReturn('');
        $item->method('get_permalink')->willReturn(null);

        $this->assertSame(
            ['id' => '', 'created' => '2020-01-01 00:00:00', 'updated' => null, 'permalink' => null],
            feed_fields($item)
        );
    }

    /**
     * @group module-network
     */
    public function testFeedUrlsKeepsOnlyHttpUrls(): void
    {
        $this->assertSame(
            ['blog' => 'https://example.com/feed'],
            feed_urls(['feeds' => [
                'blog' => 'https://example.com/feed',
                'feeds_draft' => 'false',
                'bad' => 'javascript:alert(1)',
                'nested' => ['https://example.com/x'],
            ]])
        );
        $this->assertSame([], feed_urls([]));
    }
}
