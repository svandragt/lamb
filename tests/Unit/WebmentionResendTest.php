<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Response\soft_delete_post;
use function Lamb\Webmention\enqueue_deletion_resends;
use function Lamb\Webmention\process_outbound;
use function Lamb\Webmention\reconcile_resends_on_restore;

/**
 * @group module-webmention
 */
class WebmentionResendTest extends TestCase
{
    private int $postId;

    protected function setUp(): void
    {
        \Lamb\Post\reset_subscribers();
        \register_webmention_write_hooks();
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();

        $post = R::dispense('post');
        $post->body = 'Hello';
        $post->transformed = '<p>Hello</p>';
        $post->created = '2026-01-01 00:00:00';
        $post->updated = '2026-01-01 00:00:00';
        $post->version = 1;
        $this->postId = (int) R::store($post);
    }

    protected function tearDown(): void
    {
        \Lamb\Post\reset_subscribers();
    }

    private function seedRow(string $status, string $target = 'https://other.example/a'): int
    {
        $row = R::dispense('webmentionoutbox');
        $row->post_id = $this->postId;
        $row->source = ROOT_URL . '/status/' . $this->postId;
        $row->target = $target;
        $row->endpoint = 'https://other.example/wm';
        $row->status = $status;
        $row->attempts = $status === 'sent' ? 1 : 0;
        $row->created = '2026-01-01 00:00:00';
        return (int) R::store($row);
    }

    private function deletePost(): void
    {
        $post = R::load('post', $this->postId);
        $post->deleted = 1;
        R::store($post);
    }

    /**
     * A fake DNS resolver so tests using the example.com/example.org RFC 2606
     * hostnames (not actually resolvable) pass the SSRF public-host check
     * without a real network lookup.
     *
     * @return callable(string): string[]
     */
    private function publicResolver(): callable
    {
        return fn (string $host): array => ['93.184.216.34'];
    }

    /** @return array{0: callable, 1: callable} */
    private function unreachableNetwork(): array
    {
        return [
            function (string $url): ?array {
                $this->fail('fetcher must not be called');
            },
            function (string $e, string $s, string $t): int {
                $this->fail('sender must not be called');
            },
        ];
    }

    public function testEnqueueResendsFlipsSentRowsToPendingWithMarker(): void
    {
        $id = $this->seedRow('sent');

        $count = enqueue_deletion_resends($this->postId);

        $this->assertSame(1, $count);
        $row = R::load('webmentionoutbox', $id);
        $this->assertSame('pending', $row->status);
        $this->assertEquals(1, $row->resend);
    }

    public function testEnqueueResendsIgnoresNeverSentPendingRows(): void
    {
        $id = $this->seedRow('pending');

        $count = enqueue_deletion_resends($this->postId);

        $this->assertSame(0, $count);
        $row = R::load('webmentionoutbox', $id);
        $this->assertSame('pending', $row->status);
        $this->assertEmpty($row->resend);
    }

    public function testProcessSendsResendEvenThoughSourceIsDeleted(): void
    {
        $this->seedRow('sent');
        enqueue_deletion_resends($this->postId);
        $this->deletePost();

        $fetcher = fn (string $url) => ['headers' => ['<https://other.example/wm>; rel="webmention"'], 'body' => ''];
        $sender = fn (string $e, string $s, string $t): int => 202;

        $result = process_outbound($fetcher, $sender, 20, $this->publicResolver());

        $this->assertSame(1, $result['sent'], 'a deletion re-send must be sent, not cancelled by the deleted-source guard');
        $this->assertSame('sent', R::findOne('webmentionoutbox')->status);
    }

    public function testProcessStillCancelsNormalPendingRowForDeletedPost(): void
    {
        // Regression for #329: a never-sent pending row for a deleted post is
        // still cancelled (only resend-marked rows survive the guard).
        $this->seedRow('pending');
        $this->deletePost();

        [$fetcher, $sender] = $this->unreachableNetwork();
        $result = process_outbound($fetcher, $sender);

        $this->assertSame(1, $result['cancelled']);
        $this->assertSame('cancelled', R::findOne('webmentionoutbox')->status);
    }

    public function testRestoreBeforeCronRevertsPendingResendToSent(): void
    {
        $id = $this->seedRow('sent');
        enqueue_deletion_resends($this->postId);

        // Restored before /_cron drained the queue: the deletion never went out.
        $count = reconcile_resends_on_restore($this->postId);

        $this->assertSame(1, $count);
        $row = R::load('webmentionoutbox', $id);
        $this->assertSame('sent', $row->status);
        $this->assertEmpty($row->resend);
    }

    public function testRestoreAfterCronSentResendRequeuesForRedisplay(): void
    {
        // The deletion re-send was already delivered by /_cron (status 'sent',
        // still carrying the resend marker) before the author restored the post.
        $row = R::dispense('webmentionoutbox');
        $row->post_id = $this->postId;
        $row->source = ROOT_URL . '/status/' . $this->postId;
        $row->target = 'https://other.example/a';
        $row->endpoint = 'https://other.example/wm';
        $row->status = 'sent';
        $row->resend = 1;
        $row->attempts = 2;
        $row->created = '2026-01-01 00:00:00';
        $id = (int) R::store($row);

        $count = reconcile_resends_on_restore($this->postId);

        $this->assertSame(1, $count);
        $reloaded = R::load('webmentionoutbox', $id);
        // Re-queued so the next cron re-sends a normal webmention and the
        // receiver re-fetches the now-live source and re-displays the mention.
        $this->assertSame('pending', $reloaded->status);
        $this->assertEmpty($reloaded->resend);
    }

    public function testSoftDeletePostEnqueuesResendForSentRow(): void
    {
        $id = $this->seedRow('sent');

        $post = R::load('post', $this->postId);
        soft_delete_post($post);

        $row = R::load('webmentionoutbox', $id);
        $this->assertSame('pending', $row->status);
        $this->assertEquals(1, $row->resend);
    }

    public function testProcessAbandonsResendWhenPostIsAliveAgain(): void
    {
        // The resend was queued, but the post is no longer deleted (restored
        // before cron drained the queue). No deletion notification must go out.
        $this->seedRow('sent');
        enqueue_deletion_resends($this->postId);
        // Post left not-deleted.

        [$fetcher, $sender] = $this->unreachableNetwork();
        $result = process_outbound($fetcher, $sender);

        $row = R::findOne('webmentionoutbox');
        $this->assertSame('sent', $row->status);
        $this->assertEmpty($row->resend);
        $this->assertSame(1, $result['cancelled']);
    }
}
