<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

class FeedJsonTemplateTest extends TestCase
{
    /** Registers the websub module's hooks for one test; tearDown() clears them. */
    private function loadWebsubModule(): void
    {
        (require dirname(__DIR__, 2) . '/src/modules/websub/module.php')();
    }

    protected function tearDown(): void
    {
        \Lamb\Hooks\reset();
        parent::tearDown();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonHasVersionAndCoreFields(): void
    {
        $json = $this->renderJsonFeedWithPost([
            'title'       => 'Hello',
            'transformed' => '<p>Body</p>',
        ]);

        $this->assertSame('https://jsonfeed.org/version/1.1', $json['version']);
        $this->assertSame('Test Blog', $json['title']);
        $this->assertSame('http://localhost', $json['home_page_url']);
        $this->assertSame('http://localhost/feed.json', $json['feed_url']);
        $this->assertIsArray($json['authors']);
        $this->assertSame('Test Author', $json['authors'][0]['name']);
        $this->assertSame('http://localhost', $json['authors'][0]['url']);
        $this->assertIsArray($json['items']);
        $this->assertCount(1, $json['items']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonItemHasExpectedFields(): void
    {
        $json = $this->renderJsonFeedWithPost([
            'title'       => 'Hello',
            'transformed' => '<p>Full body content.</p>',
        ]);

        $item = $json['items'][0];
        $this->assertSame('Hello', $item['title']);
        $this->assertSame('<p>Full body content.</p>', $item['content_html']);
        $this->assertNotEmpty($item['id']);
        $this->assertNotEmpty($item['url']);
        $this->assertNotEmpty($item['date_published']);
        $this->assertNotEmpty($item['date_modified']);
        // Dates must be RFC3339
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/',
            $item['date_published']
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonOmitsTitleForTitlelessPosts(): void
    {
        $json = $this->renderJsonFeedWithPost([
            'title'       => '',
            'transformed' => '<p>Status update.</p>',
        ]);

        $item = $json['items'][0];
        $this->assertArrayNotHasKey('title', $item, 'Titleless posts should omit the title field per micro.blog convention');
        $this->assertSame('<p>Status update.</p>', $item['content_html']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @group module-websub
     */
    public function testFeedJsonAdvertisesWebSubHubWhenConfigured(): void
    {
        $this->loadWebsubModule();
        $json = $this->renderJsonFeedWithPost(
            ['title' => 'Hello', 'transformed' => '<p>Body</p>'],
            ['websub_hubs' => 'https://hub.example.com/']
        );

        $this->assertSame(
            [['type' => 'WebSub', 'url' => 'https://hub.example.com/']],
            $json['hubs'],
            'JSON feed should advertise the configured WebSub hub'
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @group module-websub
     */
    public function testFeedJsonAdvertisesEveryCommaSeparatedHub(): void
    {
        $this->loadWebsubModule();
        $json = $this->renderJsonFeedWithPost(
            ['title' => 'Hello', 'transformed' => '<p>Body</p>'],
            ['websub_hubs' => 'https://hub-a.example.com/, https://hub-b.example.com/']
        );

        $this->assertSame(
            [
                ['type' => 'WebSub', 'url' => 'https://hub-a.example.com/'],
                ['type' => 'WebSub', 'url' => 'https://hub-b.example.com/'],
            ],
            $json['hubs'],
            'Every comma-separated hub should appear in the hubs array'
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonOmitsHubsWhenNotConfigured(): void
    {
        $json = $this->renderJsonFeedWithPost([
            'title'       => 'Hello',
            'transformed' => '<p>Body</p>',
        ]);

        $this->assertArrayNotHasKey('hubs', $json, 'No hubs field should be emitted without websub_hubs config');
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonWithoutAnAuthorNameNamesTheSiteAsTheAuthor(): void
    {
        $json = $this->renderJsonFeedWithPost(['title' => 'Hello'], ['author_name' => null]);

        $this->assertSame('Test Blog', $json['authors'][0]['name']);
        $this->assertSame('http://localhost', $json['authors'][0]['url']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonTreatsAWhitespaceOnlyAuthorNameAsUnset(): void
    {
        $json = $this->renderJsonFeedWithPost(['title' => 'Hello'], ['author_name' => '   ']);

        $this->assertSame('Test Blog', $json['authors'][0]['name']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonNamesTheHostOfTheSiteUrlAsTheAuthorWhenNeitherAnAuthorNameNorASiteTitleIsSet(): void
    {
        $json = $this->renderJsonFeedWithPost(['title' => 'Hello'], ['author_name' => ' ', 'site_title' => ' ', 'site_url' => 'https://notes.example.com']);

        $this->assertSame('notes.example.com', $json['authors'][0]['name']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonKeepsAnAuthorNamedZero(): void
    {
        $json = $this->renderJsonFeedWithPost(['title' => 'Hello'], ['author_name' => '0']);

        $this->assertSame('0', $json['authors'][0]['name']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonAbsolutisesRootRelativeImageUrls(): void
    {
        // Same syndication concern as the Atom feed: content_html must carry
        // absolute image URLs so a re-hosting reader doesn't break the image.
        $json = $this->renderJsonFeedWithPost([
            'title'       => 'Pasted Image',
            'transformed' => '<p><img src="/assets/2026/06/abc.webp" alt="pasted-1-0.png"></p>',
        ]);

        $html = $json['items'][0]['content_html'];
        $this->assertStringContainsString('src="http://localhost/assets/2026/06/abc.webp"', $html);
        $this->assertStringNotContainsString('src="/assets', $html);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFeedJsonSurvivesAnInvalidUtf8Byte(): void
    {
        // json_encode() returns false for the whole document if one string is
        // not valid UTF-8, so a single stray byte — in a setting, or in a post
        // stored before bodies were repaired on save — served every subscriber
        // an empty 200.
        $json = $this->renderJsonFeedWithPost(
            ['title' => 'Caf' . chr(0xE9), 'transformed' => '<p>Body</p>'],
            ['site_title' => 'Caf' . chr(0xE9) . ' Blog'],
        );

        $this->assertCount(1, $json['items']);
        $this->assertStringContainsString("\u{FFFD}", $json['items'][0]['title']);
    }

    private function renderJsonFeedWithPost(array $fields, array $extraConfig = []): array
    {
        require_once __DIR__ . '/../../vendor/autoload.php';

        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);

        $bean = R::dispense('post');
        $bean->title = $fields['title'] ?? '';
        $bean->description = $fields['description'] ?? '';
        $bean->transformed = $fields['transformed'] ?? '';
        $bean->created = '2024-01-01 12:00:00';
        $bean->updated = '2024-01-01 12:00:00';
        R::store($bean);

        global $config, $data;
        $config = array_merge([
            'site_title'   => 'Test Blog',
            'author_name'  => 'Test Author',
            'author_email' => 'test@test.com',
        ], $extraConfig);
        $config = array_filter($config, static fn ($value) => $value !== null);
        $data = [
            'posts'    => [$bean],
            'title'    => 'Test Blog',
            'feed_url' => 'http://localhost/feed.json',
            'updated'  => '2024-01-01 12:00:00',
        ];

        ob_start();
        \Lamb\Response\render_json_feed($data, $config);
        $output = ob_get_clean();

        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, 'JSON feed output must be valid JSON');
        return $decoded;
    }
}
