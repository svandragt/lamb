<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Hooks\add_action;
use function Lamb\Post\populate_bean;
use function Lamb\Post\reset_subscribers;
use function Lamb\Post\save;
use function Lamb\Response\restore_post;
use function Lamb\Response\soft_delete_post;

/**
 * post.saving, post.trashing and post.restoring run inside the write's
 * transaction and are not fired safely: what a callback writes commits with the
 * post, and a callback that throws rolls the whole write back.
 */
class PostTransactionHooksTest extends TestCase
{
    /** @var array<string, array<int, list<callable>>> */
    private array $hookSnapshot = [];

    protected function setUp(): void
    {
        $this->hookSnapshot = \hooks_snapshot();
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        reset_subscribers();
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hookSnapshot);
        reset_subscribers();
    }

    public function testPostSavingSetsFieldsWrittenWithTheRow(): void
    {
        add_action('post.saving', function ($bean, array $context): void {
            $bean->title = 'set by a module, notify=' . var_export($context['notify'], true);
        });

        $bean = populate_bean('A status.');
        save($bean, ['notify' => true]);

        $this->assertSame('set by a module, notify=true', R::load('post', $bean->id)->title);
    }

    public function testAPostSavingCallbackThatThrowsRollsTheSaveBack(): void
    {
        add_action('post.saving', function (): void {
            throw new \RuntimeException('module refused');
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            save(populate_bean('A status.'));
            $this->fail('Expected the save to fail.');
        } catch (\RedBeanPHP\RedException\SQL $e) {
            // Rethrown as a database error, so every caller's failed-save path applies.
            $this->assertSame('post.saving callback failed: module refused', $e->getMessage());
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame(0, R::count('post'));
    }

    public function testATrashingCallbackThatThrowsLeavesThePostLive(): void
    {
        $bean = populate_bean('A status.');
        save($bean);
        $seen = null;
        add_action('post.trashing', function (int $id) use (&$seen): void {
            $seen = $id;
            throw new \RuntimeException('module refused');
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            soft_delete_post($bean);
            $this->fail('Expected the trash to fail.');
        } catch (\RedBeanPHP\RedException\SQL) {
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
        }

        $this->assertSame((int) $bean->id, $seen);
        $this->assertEmpty(R::load('post', $bean->id)->deleted, 'rolled back: still live');
    }

    public function testRestoringFiresInsideTheRestore(): void
    {
        $bean = populate_bean('A status.');
        save($bean);
        soft_delete_post($bean);
        $fired = false;
        $deletedWhenFired = 'not read';
        add_action('post.restoring', function (int $id) use (&$fired, &$deletedWhenFired): void {
            $fired = true;
            $deletedWhenFired = R::getCell('SELECT deleted FROM post WHERE id = ?', [$id]);
        });

        restore_post($bean);

        $this->assertTrue($fired);
        $this->assertNull($deletedWhenFired, 'fired after the row is stored, in the same transaction');
        $this->assertEmpty(R::load('post', $bean->id)->deleted);
    }

    /**
     * @group module-webmention
     */
    public function testDefaultSubscribersWireWebmentionIntoEveryWriteOnce(): void
    {
        \Lamb\Webmention\register_hooks();
        \Lamb\Webmention\register_hooks();

        $this->assertSame(['Lamb\\Webmention\\mark_pending'], \Lamb\Hooks\callbacks('post.saving'));
        $this->assertSame(['Lamb\\Webmention\\enqueue_deletion_resends'], \Lamb\Hooks\callbacks('post.trashing'));
        $this->assertSame(['Lamb\\Webmention\\reconcile_resends_on_restore'], \Lamb\Hooks\callbacks('post.restoring'));
        $this->assertSame(['Lamb\\Webmention\\enqueue_for_post'], \Lamb\Hooks\callbacks('post.published'));
    }
}
