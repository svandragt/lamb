<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Bootstrap\ensure_schema;
use function Lamb\Bootstrap\migrate_post_table;
use function Lamb\Response\count_drafts;
use function Lamb\Response\count_trash;
use function Lamb\Response\listing_data;
use function Lamb\Response\respond_404;
use function Lamb\Response\respond_drafts;
use function Lamb\Response\respond_home;
use function Lamb\Response\respond_post;
use function Lamb\Response\respond_search;
use function Lamb\Response\respond_settings;
use function Lamb\Response\respond_status;
use function Lamb\Response\respond_tag;
use function Lamb\Response\respond_trash;
use function Lamb\Response\restore_post;
use function Lamb\Response\soft_delete_post;

use const Lamb\SQL_IS_DRAFT;
use const Lamb\SQL_IS_SCHEDULED;

class ResponseHandlersTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);

        // Start from a fresh post table: a sibling test may have created it with column
        // types that ensure_schema() does not widen, because it only ALTER-adds missing columns.
        R::exec('DROP TABLE IF EXISTS post');
        ensure_schema();

        R::exec("DELETE FROM option");

        global $config;
        $config = [
            'site_title'    => 'Test Blog',
            'menu_items'    => [],
            'feeds'         => [],
        ];

        $_SESSION = [];
        $_POST    = [];
        $_GET     = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST    = [];
        $_GET     = [];
    }

    // respond_404

    public function testRespond404ReturnsArray(): void
    {
        $result = respond_404();
        $this->assertIsArray($result);
    }

    public function testRespond404HasTitleKey(): void
    {
        $result = respond_404();
        $this->assertArrayHasKey('title', $result);
    }

    public function testRespond404HasIntroKey(): void
    {
        $result = respond_404();
        $this->assertArrayHasKey('intro', $result);
    }

    public function testRespond404HasActionKey(): void
    {
        $result = respond_404();
        $this->assertArrayHasKey('action', $result);
    }

    public function testRespond404ActionIs404(): void
    {
        $result = respond_404();
        $this->assertSame('404', $result['action']);
    }

    public function testRespond404IntroMentionsPageNotFound(): void
    {
        $result = respond_404();
        $this->assertStringContainsString('not found', strtolower($result['intro']));
    }

    public function testRespond404TitleIsHumanReadableNotTheStatusLine(): void
    {
        // The title is rendered as the page's <title> and <h1>, so the raw
        // status line ("HTTP/1.0 404 Not Found") must never reach it.
        $result = respond_404();
        $this->assertStringNotContainsString('HTTP/', $result['title']);
        $this->assertStringContainsString('not found', strtolower($result['title']));
    }

    public function testRespond404ReportsTheRequestedPath(): void
    {
        // The template offers to search for what the visitor asked for; it used
        // to read $data['action'], which is always the literal '404' by then.
        $_SERVER['REQUEST_URI'] = '/no-such-page?utm=1';
        $result = respond_404();
        $this->assertSame('no-such-page', $result['requested']);
    }

    public function testRespond404RequestedPathIsEmptyForTheRoot(): void
    {
        $_SERVER['REQUEST_URI'] = '/';
        $result = respond_404();
        $this->assertSame('', $result['requested']);
    }

    // respond_home

    public function testRespondHomeReturnsArray(): void
    {
        $result = respond_home();
        $this->assertIsArray($result);
    }

    public function testRespondHomeHasPostsKey(): void
    {
        $result = respond_home();
        $this->assertArrayHasKey('posts', $result);
    }

    public function testRespondHomeHasPaginationKey(): void
    {
        $result = respond_home();
        $this->assertArrayHasKey('pagination', $result);
    }

    public function testRespondHomeTitleMatchesSiteTitle(): void
    {
        $result = respond_home();
        $this->assertSame('Test Blog', $result['title']);
    }

    public function testRespondHomePostsIsArray(): void
    {
        $result = respond_home();
        $this->assertIsArray($result['posts']);
    }

    public function testRespondHomeExcludesDrafts(): void
    {
        $draft = R::dispense('post');
        $draft->body = 'Draft post';
        $draft->draft = 1;
        $draft->version = 1;
        $draft->created = date('Y-m-d H:i:s');
        R::store($draft);

        $result = respond_home();
        $this->assertCount(0, $result['posts']);
    }

    public function testRespondHomeIncludesPublishedPosts(): void
    {
        $post = R::dispense('post');
        $post->body = 'Hello world';
        $post->draft = null;
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_home();
        $this->assertCount(1, $result['posts']);
    }

    // respond_status

    public function testRespondStatusReturnsArray(): void
    {
        $post = R::dispense('post');
        $post->body = 'Status post body';
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_status([$post->id]);
        $this->assertIsArray($result);
    }

    public function testRespondStatusHasPostsKey(): void
    {
        $post = R::dispense('post');
        $post->body = 'Status post body';
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_status([$post->id]);
        $this->assertArrayHasKey('posts', $result);
    }

    public function testRespondStatusContainsSinglePost(): void
    {
        $post = R::dispense('post');
        $post->body = 'Status post body';
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_status([$post->id]);
        $this->assertCount(1, $result['posts']);
    }

    public function testRespondStatusTitleMatchesPostTitle(): void
    {
        $post = R::dispense('post');
        $post->body = 'Status post body';
        $post->title = 'My Post Title';
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_status([$post->id]);
        $this->assertSame('My Post Title', $result['title']);
    }

    // respond_post

    public function testRespondPostReturnsArrayForKnownSlug(): void
    {
        $post = R::dispense('post');
        $post->body = 'Post content';
        $post->slug = 'my-test-slug';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_post(['my-test-slug']);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('posts', $result);
    }

    public function testRespondPostContainsCorrectPost(): void
    {
        $post = R::dispense('post');
        $post->body = 'Post content';
        $post->slug = 'test-slug-unique';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_post(['test-slug-unique']);
        $this->assertCount(1, $result['posts']);
        $this->assertSame($post->id, $result['posts'][0]->id);
    }

    public function testRespondPostReturns404ForUnknownSlug(): void
    {
        $result = respond_post(['no-such-slug-xyz']);
        // respond_404 returns ['title', 'intro', 'action']
        $this->assertArrayHasKey('action', $result);
        $this->assertSame('404', $result['action']);
    }

    public function testRespondPostReturns404ForDraftPost(): void
    {
        $post = R::dispense('post');
        $post->body = 'Draft';
        $post->slug = 'draft-slug';
        $post->draft = 1;
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_post(['draft-slug']);
        $this->assertArrayHasKey('action', $result);
        $this->assertSame('404', $result['action']);
    }

    /**
     * #814: viewing a stale, legacy post (title stored only on the column,
     * never in front matter) must render its real title/slug and must not
     * write the version-bump upgrade back to the row.
     */
    public function testRespondPostRendersAStaleLegacyPostWithoutStoringTheUpgrade(): void
    {
        $post = R::dispense('post');
        $post->body = 'Legacy feed item body';
        $post->title = 'Legacy Title';
        $post->slug = 'legacy-slug';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_post(['legacy-slug']);

        $this->assertSame('Legacy Title', $result['posts'][0]->title);
        $this->assertSame('legacy-slug', $result['posts'][0]->slug);
        $this->assertStringContainsString('Legacy feed item body', $result['posts'][0]->transformed);

        $stored = R::getRow('SELECT version FROM post WHERE id = ?', [$post->id]);
        $this->assertSame(1, (int) $stored['version']);
    }

    // respond_search

    public function testRespondSearchReturnsEmptyArrayWhenNoQuery(): void
    {
        $result = respond_search([]);
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    public function testRespondSearchReturnsArrayWithRequiredKeys(): void
    {
        $result = respond_search(['hello']);
        $this->assertArrayHasKey('title', $result);
        $this->assertArrayHasKey('intro', $result);
        $this->assertArrayHasKey('posts', $result);
        $this->assertArrayHasKey('pagination', $result);
    }

    public function testRespondSearchTitleContainsQuery(): void
    {
        $result = respond_search(['hello']);
        $this->assertStringContainsString('hello', $result['title']);
    }

    public function testRespondSearchExcludesMenuPagesFromResultsAndCount(): void
    {
        global $config;
        $config['menu_items'] = ['About' => 'about'];

        $ids = [];
        foreach (['about', 'a-real-post'] as $slug) {
            $post = R::dispense('post');
            $post->body    = 'menuwordprobe in the body';
            $post->slug    = $slug;
            $post->created = '2020-01-01 00:00:00';
            $ids[$slug] = R::store($post);
        }

        $result = respond_search(['menuwordprobe']);

        $this->assertCount(1, $result['posts']);
        $this->assertSame($ids['a-real-post'], (int) reset($result['posts'])->id);
        $this->assertSame(1, (int) $result['pagination']['total_posts']);
        $this->assertSame('1 result found.', $result['intro']);
    }

    public function testRespondTagExcludesMenuPages(): void
    {
        global $config;
        $config['menu_items'] = ['About' => 'about'];

        foreach (['about', 'a-real-post'] as $slug) {
            $post = R::dispense('post');
            $post->body    = 'tagged #menuprobe here';
            $post->slug    = $slug;
            $post->created = '2020-01-01 00:00:00';
            R::store($post);
        }

        $result = respond_tag(['menuprobe']);

        $this->assertCount(1, $result['posts']);
        $this->assertSame('a-real-post', (string) $result['posts'][0]->slug);
        $this->assertSame(1, (int) $result['pagination']['total_posts']);
    }

    public function testRespondSearchFindsMatchingPost(): void
    {
        $post = R::dispense('post');
        $post->body = 'This post is about testing search functionality';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_search(['testing']);
        $this->assertGreaterThan(0, $result['pagination']['total_posts']);
    }

    public function testRespondSearchIntroSaysNoResultsWhenNoneFound(): void
    {
        $result = respond_search(['xyzzy_no_match_abc']);
        $this->assertStringContainsString('No results', $result['intro']);
    }

    public function testRespondSearchIntroIncludesCountWhenResultsFound(): void
    {
        $post = R::dispense('post');
        $post->body = 'uniquesearchterm123';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_search(['uniquesearchterm123']);
        $this->assertStringContainsString('1', $result['intro']);
    }

    public function testRespondSearchExcludesDrafts(): void
    {
        $post = R::dispense('post');
        $post->body = 'uniquedraftterm456';
        $post->draft = 1;
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_search(['uniquedraftterm456']);
        $this->assertSame(0, $result['pagination']['total_posts']);
    }

    // respond_tag

    private function seedPostWithTag(string $tag): void
    {
        $post = R::dispense('post');
        $post->body = "Hello #$tag end";
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);
    }

    public function testRespondTagReturnsArray(): void
    {
        $this->seedPostWithTag('lamb');
        $result = respond_tag(['lamb']);
        $this->assertIsArray($result);
    }

    public function testRespondTagHasRequiredKeys(): void
    {
        $this->seedPostWithTag('lamb');
        $result = respond_tag(['lamb']);
        $this->assertArrayHasKey('title', $result);
        $this->assertArrayHasKey('posts', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertArrayHasKey('feed_url', $result);
    }

    public function testRespondTagTitleContainsTagName(): void
    {
        $this->seedPostWithTag('lamb');
        $result = respond_tag(['lamb']);
        $this->assertStringContainsString('lamb', $result['title']);
    }

    public function testRespondTagFeedUrlContainsTag(): void
    {
        $this->seedPostWithTag('lamb');
        $result = respond_tag(['lamb']);
        $this->assertStringContainsString('lamb', $result['feed_url']);
    }

    public function testRespondTagReturns404ForNonExistentTag(): void
    {
        $result = respond_tag(['nonexistenttag999']);
        $this->assertSame('404', $result['action']);
    }

    public function testRespondTagFindsPostWithMatchingTag(): void
    {
        $post = R::dispense('post');
        $post->body = 'Hello #uniqtag end';
        $post->version = 1;
        $post->draft = null;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_tag(['uniqtag']);
        $this->assertGreaterThan(0, $result['pagination']['total_posts']);
    }

    // respond_settings

    public function testRespondSettingsReturnsArray(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_settings();
        $this->assertIsArray($result);
    }

    public function testRespondSettingsHasTitleKey(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_settings();
        $this->assertArrayHasKey('title', $result);
    }

    public function testRespondSettingsTitleIsSettings(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_settings();
        $this->assertSame('Settings', $result['title']);
    }

    public function testRespondSettingsHasIniTextKey(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_settings();
        $this->assertArrayHasKey('ini_text', $result);
    }

    public function testRespondSettingsIniTextIsString(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_settings();
        $this->assertIsString($result['ini_text']);
    }

    /**
     * @group module-network
     */
    public function testRespondSettingsHasFeedStatusesKeyFromTheFeedReader(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $this->assertArrayNotHasKey('feed_statuses', respond_settings(), 'core alone adds no feed panel');

        \Lamb\Hooks\add_filter('settings.data', fn(array $data): array => [...$data, 'feed_statuses' => \Lamb\Network\get_feed_statuses()]);
        try {
            $result = respond_settings();
        } finally {
            \Lamb\Hooks\reset('settings.data');
        }
        $this->assertArrayHasKey('feed_statuses', $result);
        $this->assertIsArray($result['feed_statuses']);
    }

    public function testASettingsDataFilterCannotDropCoreKeys(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        \Lamb\Hooks\add_filter('settings.data', fn(): array => ['my_panel' => 1]);
        try {
            $result = respond_settings();
        } finally {
            \Lamb\Hooks\reset('settings.data');
        }

        $this->assertArrayHasKey('ini_text', $result);
        $this->assertSame(1, $result['my_panel']);
    }

    // respond_drafts

    public function testRespondDraftsReturnsArray(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_drafts();
        $this->assertIsArray($result);
    }

    public function testRespondDraftsHasRequiredKeys(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_drafts();
        $this->assertArrayHasKey('posts', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertArrayHasKey('title', $result);
    }

    public function testRespondDraftsTitleIsDrafts(): void
    {
        $_SESSION[SESSION_LOGIN] = true;
        $result = respond_drafts();
        $this->assertSame('Drafts', $result['title']);
    }

    public function testRespondDraftsOnlyReturnsDraftPosts(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        $published = R::dispense('post');
        $published->body = 'Published post';
        $published->draft = null;
        $published->version = 1;
        $published->created = date('Y-m-d H:i:s');
        R::store($published);

        $draft = R::dispense('post');
        $draft->body = 'Draft post';
        $draft->draft = 1;
        $draft->version = 1;
        $draft->created = date('Y-m-d H:i:s');
        R::store($draft);

        $result = respond_drafts();
        $this->assertCount(1, $result['posts']);
        $this->assertSame($draft->id, array_values($result['posts'])[0]->id);
    }

    public function testRespondDraftsExcludesSoftDeletedDrafts(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        $deletedDraft = R::dispense('post');
        $deletedDraft->body    = 'Deleted draft';
        $deletedDraft->draft   = 1;
        $deletedDraft->deleted = 1;
        $deletedDraft->version = 1;
        $deletedDraft->created = date('Y-m-d H:i:s');
        R::store($deletedDraft);

        $result = respond_drafts();
        $this->assertCount(0, $result['posts']);
    }

    public function testRespondDraftsReturnsEmptyWhenNoDrafts(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        $result = respond_drafts();
        $this->assertCount(0, $result['posts']);
    }

    // deleted post visibility

    public function testRespondHomeReturnsPostsWhenDeletedColumnAbsent(): void
    {
        // Simulate a production DB that predates soft-delete: drop the column.
        R::exec('ALTER TABLE post DROP COLUMN deleted');

        // Mirror what bootstrap_db() does before any request: ensure_schema()
        // puts the column back, then the row migrations run.
        ensure_schema();
        migrate_post_table();

        $post = R::dispense('post');
        $post->body    = 'Old post before soft-delete feature';
        $post->version = 1;
        $post->created = date('Y-m-d H:i:s');
        R::store($post);

        $result = respond_home();
        $this->assertCount(1, $result['posts']);
    }

    public function testRespondHomeExcludesDeletedPosts(): void
    {
        $visible = R::dispense('post');
        $visible->body = 'Visible post';
        $visible->created = date('Y-m-d H:i:s');
        $visible->updated = date('Y-m-d H:i:s');
        R::store($visible);

        $deleted = R::dispense('post');
        $deleted->body = 'Deleted post';
        $deleted->deleted = 1;
        $deleted->created = date('Y-m-d H:i:s');
        $deleted->updated = date('Y-m-d H:i:s');
        R::store($deleted);

        $result = respond_home();
        $ids = array_map(fn($p) => $p->id, $result['posts']);
        $this->assertContains($visible->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function testRespondStatusReturns404ForDeletedPost(): void
    {
        $deleted = R::dispense('post');
        $deleted->body = 'Soft-deleted post';
        $deleted->deleted = 1;
        $deleted->created = date('Y-m-d H:i:s');
        $deleted->updated = date('Y-m-d H:i:s');
        R::store($deleted);

        $result = respond_status([(string) $deleted->id]);
        $this->assertSame('404', $result['action'] ?? null);
    }

    // soft_delete_post

    public function testSoftDeletePostSetsDeletedFlag(): void
    {
        $bean = R::dispense('post');
        $bean->body    = 'A post to soft-delete';
        $bean->created = date('Y-m-d H:i:s');
        $bean->updated = date('Y-m-d H:i:s');
        R::store($bean);

        soft_delete_post($bean);

        $loaded = R::load('post', $bean->id);
        $this->assertSame(1, (int) $loaded->deleted);
    }

    public function testSoftDeletePostSetsDeletedAt(): void
    {
        $bean = R::dispense('post');
        $bean->body    = 'A post to soft-delete';
        $bean->created = date('Y-m-d H:i:s');
        $bean->updated = date('Y-m-d H:i:s');
        R::store($bean);

        soft_delete_post($bean);

        $loaded = R::load('post', $bean->id);
        $this->assertNotEmpty($loaded->deleted_at);
        $this->assertStringStartsWith(date('Y-m-d'), $loaded->deleted_at);
    }

    public function testSoftDeletePostKeepsPostInDatabase(): void
    {
        $bean = R::dispense('post');
        $bean->body    = 'Keep in DB';
        $bean->created = date('Y-m-d H:i:s');
        $bean->updated = date('Y-m-d H:i:s');
        R::store($bean);
        $id = $bean->id;

        soft_delete_post($bean);

        $loaded = R::load('post', $id);
        $this->assertSame($id, $loaded->id);
    }

    // respond_trash

    public function testRespondTrashReturnsOnlyDeletedPosts(): void
    {
        $_SESSION[SESSION_LOGIN] = true;

        $live = R::dispense('post');
        $live->body    = 'Live post';
        $live->created = date('Y-m-d H:i:s');
        $live->updated = date('Y-m-d H:i:s');
        R::store($live);

        $deleted = R::dispense('post');
        $deleted->body       = 'Deleted post';
        $deleted->deleted    = 1;
        $deleted->deleted_at = date('Y-m-d H:i:s');
        $deleted->created    = date('Y-m-d H:i:s');
        $deleted->updated    = date('Y-m-d H:i:s');
        R::store($deleted);

        $result = respond_trash();
        $ids = array_map(fn($p) => $p->id, $result['posts']);
        $this->assertContains($deleted->id, $ids);
        $this->assertNotContains($live->id, $ids);
    }

    // listing_data

    public function testListingDataReturnsTitlePostsAndPagination(): void
    {
        $post = R::dispense('post');
        $post->body    = 'A draft';
        $post->draft   = 1;
        $post->created = date('Y-m-d H:i:s');
        $post->updated = date('Y-m-d H:i:s');
        R::store($post);

        $data = listing_data('Drafts', 'created DESC', SQL_IS_DRAFT);

        $this->assertSame('Drafts', $data['title']);
        $this->assertSame([$post->id], array_values(array_map(fn($p) => $p->id, $data['posts'])));
        $this->assertSame(1, $data['pagination']['total_posts']);
    }

    public function testListingDataBindsSuppliedParameters(): void
    {
        $future = R::dispense('post');
        $future->body    = 'Scheduled';
        $future->created = date('Y-m-d H:i:s', time() + 3600);
        $future->updated = date('Y-m-d H:i:s');
        R::store($future);

        $past = R::dispense('post');
        $past->body    = 'Published';
        $past->created = date('Y-m-d H:i:s', time() - 3600);
        $past->updated = date('Y-m-d H:i:s');
        R::store($past);

        $data = listing_data('Scheduled', 'created ASC', SQL_IS_SCHEDULED, [\Lamb\now()]);

        $this->assertSame([$future->id], array_values(array_map(fn($p) => $p->id, $data['posts'])));
    }

    // count_drafts / count_trash

    public function testCountDraftsReturnsZeroWhenNoDrafts(): void
    {
        $this->assertSame(0, count_drafts());
    }

    public function testCountDraftsReturnsCorrectNumber(): void
    {
        $draft = R::dispense('post');
        $draft->body    = 'A draft';
        $draft->draft   = 1;
        $draft->created = date('Y-m-d H:i:s');
        $draft->updated = date('Y-m-d H:i:s');
        R::store($draft);

        $this->assertSame(1, count_drafts());
    }

    public function testCountDraftsExcludesSoftDeletedDrafts(): void
    {
        $deletedDraft = R::dispense('post');
        $deletedDraft->body    = 'Deleted draft';
        $deletedDraft->draft   = 1;
        $deletedDraft->deleted = 1;
        $deletedDraft->created = date('Y-m-d H:i:s');
        $deletedDraft->updated = date('Y-m-d H:i:s');
        R::store($deletedDraft);

        $this->assertSame(0, count_drafts());
    }

    public function testCountTrashReturnsZeroWhenEmpty(): void
    {
        $this->assertSame(0, count_trash());
    }

    public function testCountTrashReturnsCorrectNumber(): void
    {
        $deleted = R::dispense('post');
        $deleted->body       = 'Trashed post';
        $deleted->deleted    = 1;
        $deleted->deleted_at = date('Y-m-d H:i:s');
        $deleted->created    = date('Y-m-d H:i:s');
        $deleted->updated    = date('Y-m-d H:i:s');
        R::store($deleted);

        $this->assertSame(1, count_trash());
    }

    // restore_post

    public function testRestorePostClearsDeletedFlag(): void
    {
        $bean = R::dispense('post');
        $bean->body       = 'Deleted post';
        $bean->deleted    = 1;
        $bean->deleted_at = date('Y-m-d H:i:s');
        $bean->created    = date('Y-m-d H:i:s');
        $bean->updated    = date('Y-m-d H:i:s');
        R::store($bean);

        restore_post($bean);

        $loaded = R::load('post', $bean->id);
        $this->assertEmpty($loaded->deleted);
        $this->assertEmpty($loaded->deleted_at);
    }

    public function testRespondSearchExcludesDeletedPosts(): void
    {
        $deleted = R::dispense('post');
        $deleted->body = 'Uniquefindableterm deleted post';
        $deleted->deleted = 1;
        $deleted->created = date('Y-m-d H:i:s');
        $deleted->updated = date('Y-m-d H:i:s');
        R::store($deleted);

        $result = respond_search(['Uniquefindableterm']);
        $ids = array_map(fn($p) => $p->id, $result['posts']);
        $this->assertNotContains($deleted->id, $ids);
    }
}
