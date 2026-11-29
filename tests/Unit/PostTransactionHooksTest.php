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
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        reset_subscribers();
    }

    protected function tearDown(): void
    {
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

        try {
            save(populate_bean('A status.'));
            $this->fail('Expected the save to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('module refused', $e->getMessage());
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

        try {
            soft_delete_post($bean);
            $this->fail('Expected the trash to fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame((int) $bean->id, $seen);
        $this->assertEmpty(R::load('post', $bean->id)->deleted, 'rolled back: still live');
    }

    public function testRestoringFiresInsideTheRestore(): void
    {
        $bean = populate_bean('A status.');
        save($bean);
        soft_delete_post($bean);
        $deletedWhenFired = null;
        add_action('post.restoring', function (int $id) use (&$deletedWhenFired): void {
            $deletedWhenFired = R::getCell('SELECT deleted FROM post WHERE id = ?', [$id]);
        });

        restore_post($bean);

        $this->assertNull($deletedWhenFired, 'fired after the row is stored, in the same transaction');
        $this->assertEmpty(R::load('post', $bean->id)->deleted);
    }
}
