<?php

namespace Tests\Unit;

use Gimucco\Atproto\Storage\InMemorySessionStore;
use Gimucco\Atproto\StoredSession;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

/** @group module-standardsite */
class StandardSiteTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
    }

    private static function registerModule(): void
    {
        static $register;
        $register ??= require __DIR__ . '/../../src/modules/standardsite/module.php';
        $register();
    }

    public function testHandleFieldDisablesMobileTextAssistance(): void
    {
        $GLOBALS['data'] = [];
        ob_start();
        require __DIR__ . '/../../src/modules/standardsite/theme/parts/standard-site.php';
        $html = (string) ob_get_clean();

        self::assertMatchesRegularExpression('/name="handle"[^>]*autocapitalize="none"/', $html);
        self::assertMatchesRegularExpression('/name="handle"[^>]*autocorrect="off"/', $html);
        self::assertMatchesRegularExpression('/name="handle"[^>]*spellcheck="false"/', $html);
    }

    public function testReconnectKeepsTheWorkingSessionWhenTheNewGrantLacksAccess(): void
    {
        $session = static fn(string $scope, string $token): StoredSession => new StoredSession(
            'did:plc:example',
            'blog.example',
            'https://pds.example',
            'https://auth.example',
            'https://auth.example/token',
            $token,
            'refresh-token',
            'dpop-key',
            new \DateTimeImmutable('+1 hour'),
            $scope,
        );
        $store = new InMemorySessionStore();
        $original = $session(\Lamb\StandardSite\OAUTH_SCOPE, 'original-token');
        $store->save($original);

        try {
            \Lamb\StandardSite\persist_granted_session($session('atproto', 'rejected-token'), $store);
            self::fail('An incomplete grant must be rejected.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The account did not grant document and publication access.', $failure->getMessage());
        }
        self::assertSame('original-token', $store->findByDid($original->did)?->accessToken);

        \Lamb\StandardSite\persist_granted_session($session(\Lamb\StandardSite\OAUTH_SCOPE, 'renewed-token'), $store);
        self::assertSame('renewed-token', $store->findByDid($original->did)?->accessToken);
    }

    public function testOnlyNewAuthorPostsAreEnrolledAndEditsKeepTheRecordKey(): void
    {
        $old = R::dispense('post');
        $old->id = 12;
        $new = R::dispense('post');

        \Lamb\StandardSite\queue_save($old, ['notify' => true], true);
        \Lamb\StandardSite\queue_save($new, ['notify' => true], true);

        self::assertNull($old->standardsite_key);
        $key = $new->standardsite_key;
        self::assertMatchesRegularExpression('/^[234567a-z]{13}$/', (string) $key);

        $new->id = 13;
        \Lamb\StandardSite\queue_save($new, [], true);
        self::assertSame($key, $new->standardsite_key);
    }

    public function testFirstPublicationSyncInvalidatesCachedHomePageWithoutAnyPosts(): void
    {
        $hooks = \Lamb\Hooks\registry();
        R::addDatabase('standardsite-publication-test', 'sqlite::memory:');
        R::selectDatabase('standardsite-publication-test');
        try {
            self::registerModule();
            \Lamb\Bootstrap\ensure_schema();
            \Lamb\Config\save_ini_text('site_title = Example');
            $before = \Lamb\Response\latest_content_timestamp();
            $connection = ['did' => 'did:plc:example', 'key' => 'publication-key'];
            $publication = \Lamb\StandardSite\publication_record('https://example.com', 'Example');

            \Lamb\StandardSite\sync($connection, $publication, static function (): void {
            });

            self::assertGreaterThan($before, \Lamb\Response\latest_content_timestamp());
        } finally {
            $registry = &\Lamb\Hooks\registry();
            $registry = $hooks;
            R::close();
            R::selectDatabase('default');
        }
    }

    public function testSyncRetriesTheSameRecordAndWithdrawsItAfterTrash(): void
    {
        $hooks = \Lamb\Hooks\registry();
        R::addDatabase('standardsite-test', 'sqlite::memory:');
        R::selectDatabase('standardsite-test');
        try {
            self::registerModule();
            \Lamb\Bootstrap\ensure_schema();
            R::freeze(true);
            $GLOBALS['config'] = ['standardsite_enabled' => 'false'];

            $connection = ['did' => 'did:plc:example', 'key' => 'publication-key'];
            \Lamb\StandardSite\save_connection($connection);
            $GLOBALS['data'] = ['standardsite' => $connection];
            \Lamb\set_option(\Lamb\get_option('standardsite_sync_failed', false), true);
            ob_start();
            require __DIR__ . '/../../src/modules/standardsite/theme/parts/standard-site.php';
            $html = (string) ob_get_clean();
            self::assertStringNotContainsString('Lamb retries when cron runs.', $html);
            self::assertStringContainsString('Publishing is off.', $html);
            $paused = R::dispense('post');
            $paused->created = '2026-01-01 12:00:00';
            \Lamb\Post\save($paused, ['notify' => true]);
            self::assertNull($paused->standardsite_key);
            $GLOBALS['config']['standardsite_enabled'] = 'true';
            $publication = \Lamb\StandardSite\publication_record('https://example.com', 'Example blog');

            $old = R::dispense('post');
            $old->created = '2026-01-01 12:00:00';
            \Lamb\Post\save($old);
            \Lamb\Post\save($old, ['notify' => true]);

            $post = R::dispense('post');
            $post->created = '2026-01-01 12:00:00';
            $post->description = 'An untitled note.';
            \Lamb\Post\save($post, ['notify' => true]);
            $scheduled = R::dispense('post');
            $scheduled->created = '2099-01-01 12:00:00';
            \Lamb\Post\save($scheduled, ['notify' => true]);

            $requests = [];
            $write = static function (string $collection, string $key, ?array $record) use (&$requests): void {
                $requests[] = [$collection, $key, $record];
                if (count($requests) === 2) {
                    throw new \RuntimeException('Reply lost');
                }
            };
            try {
                \Lamb\StandardSite\sync($connection, $publication, $write);
                self::fail('The fake PDS must lose the first document response.');
            } catch (\RuntimeException $failure) {
                self::assertSame('Reply lost', $failure->getMessage());
            }
            $connection = \Lamb\StandardSite\connection();
            self::assertNull(\Lamb\StandardSite\document_uri(R::load('post', $post->id), $connection));
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertCount(3, $requests);
            self::assertSame($requests[1], $requests[2]);
            self::assertSame('An untitled note.', $requests[2][2]['title'] ?? null);
            self::assertSame('/status/' . $post->id, $requests[2][2]['path'] ?? null);
            self::assertSame(
                'at://did:plc:example/site.standard.publication/publication-key',
                \Lamb\StandardSite\verification_document('/.well-known/site.standard.publication', $connection)['body'] ?? null
            );
            self::assertSame(
                'at://did:plc:example/site.standard.document/' . $post->standardsite_key,
                \Lamb\StandardSite\document_uri(R::load('post', $post->id), $connection)
            );

            $post->title = 'Edited title';
            \Lamb\Post\save($post, ['notify' => true]);
            $trashDuringWrite = static function (string $collection, string $key, ?array $record) use ($write, $post): void {
                $write($collection, $key, $record);
                \Lamb\Response\soft_delete_post(R::load('post', $post->id));
            };
            \Lamb\StandardSite\sync($connection, $publication, $trashDuringWrite);
            self::assertSame($post->standardsite_key, $requests[3][1]);
            self::assertSame('Edited title', $requests[3][2]['title'] ?? null);
            self::assertNull(\Lamb\StandardSite\document_uri(R::load('post', $post->id), $connection));
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertSame(['site.standard.document', $post->standardsite_key, null], $requests[4]);

            \Lamb\Response\restore_post(R::load('post', $post->id));
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertSame($requests[3], $requests[5]);

            \Lamb\Response\soft_delete_post(R::load('post', $post->id));
            R::trash('post', $post->id);
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertSame($requests[4], $requests[6]);
            self::assertNull(R::findOne('standardsitejob', 'record_key = ?', [$post->standardsite_key]));

            $draft = R::dispense('post');
            $draft->created = '2026-01-01 12:00:00';
            $draft->draft = 1;
            \Lamb\Post\save($draft, ['notify' => true]);

            $imported = R::dispense('post');
            $imported->created = $draft->created;
            \Lamb\Post\save($imported);
            self::assertNull($imported->standardsite_key);

            $beforePublishing = $requests;
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertSame($beforePublishing, $requests);

            $draft->draft = 0;
            \Lamb\Post\save($draft, ['notify' => true]);
            \Lamb\StandardSite\sync($connection, $publication, $write);
            self::assertCount(count($beforePublishing) + 1, $requests);
            self::assertSame('/status/' . $draft->id, end($requests)[2]['path']);
        } finally {
            $registry = &\Lamb\Hooks\registry();
            $registry = $hooks;
            R::close();
            R::selectDatabase('default');
        }
    }
}
