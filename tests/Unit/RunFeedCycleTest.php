<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Cron\run_feed_cycle;
use function Lamb\Network\crawl_feeds;
use function Lamb\Network\feed_status_bean;

/**
 * process_feeds() cannot be unit-tested directly — it calls header(), takes a
 * file lock and ends in exit()/die() — so the orchestration it delegates to
 * run_feed_cycle() (both drains always run, the watermark still advances) and
 * the feed reader's crawl_feeds() (a failing feed must not abort the crawl, a
 * good feed alongside it still ingests) are exercised here instead, with every
 * collaborator injected so nothing touches the network.
 */
class RunFeedCycleTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
    }

    /** @return callable(callable(string): void): void */
    private function noopModuleDrain(): callable
    {
        return function (callable $output): void {
        };
    }

    /** @return callable(): array{sent: int, failed: int, skipped: int, cancelled: int} */
    private function noopWebmentionDrain(): callable
    {
        return fn(): array => ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'cancelled' => 0];
    }

    /** @return callable(string): void */
    private function collectingOutput(array &$lines): callable
    {
        return function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
    }

    private function due(string $name, string $url, int $lastAttempt = 0): void
    {
        $status = feed_status_bean($name, $url);
        $status->last_attempt = $lastAttempt;
        R::store($status);
    }

    public function testAFailingFeedProducesAFailedLine(): void
    {
        $this->due('bad', 'https://example.com/bad');
        $lines = [];

        crawl_feeds(
            output: $this->collectingOutput($lines),
            feeds: ['bad' => 'https://example.com/bad'],
            crawler: fn(string $name, string $url): array => ['ok' => false, 'items' => 0, 'error' => 'boom']
        );

        $this->assertStringContainsString('FAILED: bad - boom', implode('', $lines));
    }

    public function testAGoodFeedAlongsideAFailingOneStillIngests(): void
    {
        $this->due('bad', 'https://example.com/bad');
        $this->due('good', 'https://example.com/good');
        $lines = [];

        crawl_feeds(
            output: $this->collectingOutput($lines),
            feeds: ['bad' => 'https://example.com/bad', 'good' => 'https://example.com/good'],
            crawler: fn(string $name, string $url): array => $name === 'bad'
                ? ['ok' => false, 'items' => 0, 'error' => 'boom']
                : ['ok' => true, 'items' => 3, 'error' => null]
        );

        $report = implode('', $lines);
        $this->assertStringContainsString('FAILED: bad - boom', $report);
        $this->assertStringContainsString('OK: good - 3 item(s) ingested', $report);
    }

    public function testTheRunReachesTheDrainsEvenWhenAFeedFails(): void
    {
        $this->due('bad', 'https://example.com/bad');
        $drained = false;
        $lines = [];

        run_feed_cycle(
            fetch: fn(callable $output) => crawl_feeds(
                $output,
                ['bad' => 'https://example.com/bad'],
                fn(string $name, string $url): array => ['ok' => false, 'items' => 0, 'error' => 'boom']
            ),
            module_drain: function () use (&$drained): void {
                $drained = true;
            },
            webmention_drain: $this->noopWebmentionDrain(),
            output: $this->collectingOutput($lines)
        );

        $this->assertTrue($drained);
    }

    public function testTheWatermarkSetterReceivesTheAdvancedTimestamp(): void
    {
        $now = time();
        $seen = null;
        $lines = [];

        run_feed_cycle(
            fetch: $this->noopModuleDrain(),
            module_drain: $this->noopModuleDrain(),
            webmention_drain: $this->noopWebmentionDrain(),
            advance_watermark: function (int $timestamp) use (&$seen): void {
                $seen = $timestamp;
            },
            output: $this->collectingOutput($lines),
            clock: fn(): int => $now
        );

        $this->assertSame($now, $seen);
    }

    public function testBothDrainsRunEvenWhenTheFetchPhaseThrows(): void
    {
        $modulesRan = false;
        $webmentionRan = false;
        $lines = [];

        try {
            run_feed_cycle(
                fetch: function (): void {
                    throw new \RuntimeException('unexpected crawl failure');
                },
                module_drain: function () use (&$modulesRan): void {
                    $modulesRan = true;
                },
                webmention_drain: function () use (&$webmentionRan): array {
                    $webmentionRan = true;
                    return ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'cancelled' => 0];
                },
                output: $this->collectingOutput($lines)
            );
            $this->fail('Expected an injected fetch phase that throws to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('unexpected crawl failure', $e->getMessage());
        }

        $this->assertTrue($modulesRan);
        $this->assertTrue($webmentionRan);
    }

    public function testAFeedNotYetDueIsSkippedWithoutCallingTheCrawler(): void
    {
        $this->due('recent', 'https://example.com/recent', time());
        $called = false;
        $lines = [];

        crawl_feeds(
            output: $this->collectingOutput($lines),
            feeds: ['recent' => 'https://example.com/recent'],
            crawler: function () use (&$called): array {
                $called = true;
                return ['ok' => true, 'items' => 1, 'error' => null];
            }
        );

        $this->assertFalse($called);
    }

    public function testTheDefaultDrainRunsEveryCronHookEvenWhenOneThrows(): void
    {
        $webmentionRan = false;
        $lines = [];
        \Lamb\Hooks\add_action('cron.run', function (): void {
            throw new \RuntimeException('module failure');
        });
        \Lamb\Hooks\add_action('cron.run', function (callable $output): void {
            $output('module line' . PHP_EOL);
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            run_feed_cycle(
                fetch: $this->noopModuleDrain(),
                webmention_drain: function () use (&$webmentionRan): array {
                    $webmentionRan = true;
                    return ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'cancelled' => 0];
                },
                output: $this->collectingOutput($lines)
            );
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            \Lamb\Hooks\reset('cron.run');
        }

        $this->assertStringContainsString('module line', implode('', $lines));
        $this->assertTrue($webmentionRan);
    }

    public function testTheDefaultFetchPhaseRunsEveryFetchHookEvenWhenOneThrows(): void
    {
        $lines = [];
        \Lamb\Hooks\add_action('cron.fetch', function (): void {
            throw new \RuntimeException('broken reader');
        });
        \Lamb\Hooks\add_action('cron.fetch', function (callable $output): void {
            $output('fetched' . PHP_EOL);
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            run_feed_cycle(
                module_drain: $this->noopModuleDrain(),
                webmention_drain: $this->noopWebmentionDrain(),
                advance_watermark: function (): void {
                },
                output: $this->collectingOutput($lines)
            );
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            \Lamb\Hooks\reset('cron.fetch');
        }

        $this->assertSame(['fetched' . PHP_EOL, 'Feed fetch failed; see the PHP error log.' . PHP_EOL, ''], $lines);
    }

    public function testAFetchPhaseThatThrowsIsReportedInTheOutput(): void
    {
        $lines = [];
        \Lamb\Hooks\add_action('cron.fetch', function (): void {
            throw new \RuntimeException('database is locked');
        });

        $log = ini_set('error_log', '/dev/null');
        try {
            run_feed_cycle(
                module_drain: $this->noopModuleDrain(),
                webmention_drain: $this->noopWebmentionDrain(),
                advance_watermark: function (): void {
                },
                output: $this->collectingOutput($lines)
            );
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            \Lamb\Hooks\reset('cron.fetch');
        }

        $this->assertContains('Feed fetch failed; see the PHP error log.' . PHP_EOL, $lines);
    }

    public function testRegisterHooksWiresTheReaderOnceAndAgainAfterAReset(): void
    {
        global $config;
        $saved = $config;
        $config = ['feeds' => []];
        $lines = [];
        $hooks = ['cron.fetch', 'data.migrate', 'settings.data', 'db.schema'];
        try {
            \Lamb\Network\register_hooks();
            \Lamb\Network\register_hooks();
            \Lamb\Hooks\do_action_safely('cron.fetch', $this->collectingOutput($lines));
            $migrations = \Lamb\Hooks\apply_filters('data.migrate', [], true);
            $settings = \Lamb\Hooks\apply_filters('settings.data', ['title' => 'Settings']);

            foreach ($hooks as $hook) {
                \Lamb\Hooks\reset($hook);
            }
            \Lamb\Network\register_hooks();
            $again = count(\Lamb\Hooks\callbacks('cron.fetch'));
        } finally {
            $config = $saved;
            foreach ($hooks as $hook) {
                \Lamb\Hooks\reset($hook);
            }
        }

        $this->assertSame(['Updating feeds...' . PHP_EOL], $lines, 'nothing pruned prints nothing');
        $this->assertCount(2, $migrations);
        $this->assertStringStartsWith('migrate_feed_watermarks: would seed', $migrations[0]);
        $this->assertStringStartsWith('migrate_feed_drafts: would add', $migrations[1]);
        $this->assertArrayHasKey('feed_statuses', $settings);
        $this->assertSame(2, $again, 'prune and crawl, registered again after the reset');
    }

    public function testRegisterHooksRunsThePruneAsItsOwnCallbackBeforeTheCrawl(): void
    {
        try {
            \Lamb\Hooks\reset('cron.fetch');
            \Lamb\Network\register_hooks();
            $callbacks = \Lamb\Hooks\callbacks('cron.fetch');
        } finally {
            foreach (['cron.fetch', 'data.migrate', 'settings.data', 'db.schema'] as $hook) {
                \Lamb\Hooks\reset($hook);
            }
        }

        // Separate callbacks, prune first: do_action_safely() isolates each, so a
        // failing prune (next test) cannot stop the crawl.
        $this->assertSame(['Lamb\\Network\\prune_step', 'Lamb\\Network\\crawl_feeds'], $callbacks);
    }

    public function testAThrowingEarlierFetchCallbackDoesNotStopTheCrawl(): void
    {
        $lines = [];
        \Lamb\Hooks\add('cron.fetch', function (): void {
            throw new \RuntimeException('locked');
        }, \Lamb\Hooks\DEFAULT_PRIORITY - 1);
        \Lamb\Hooks\add_action('cron.fetch', fn(callable $output) => crawl_feeds($output, []));

        $log = ini_set('error_log', '/dev/null');
        try {
            \Lamb\Hooks\do_action_safely('cron.fetch', $this->collectingOutput($lines));
        } finally {
            if ($log !== false) {
                ini_set('error_log', $log);
            }
            \Lamb\Hooks\reset('cron.fetch');
        }

        $this->assertSame(['Updating feeds...' . PHP_EOL], $lines);
    }
}
