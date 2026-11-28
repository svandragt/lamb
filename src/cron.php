<?php

namespace Lamb\Cron;

use JetBrains\PhpStorm\NoReturn;
use RedBeanPHP\R;

use function Lamb\get_option;
use function Lamb\Network\prune_feed_status;
use function Lamb\set_option;

// The /_cron run: its lock, its rate limit, the data migrations it triggers,
// and the housekeeping and notification steps around the feed crawl, plus the
// per-fetch window (feed_fetch_due()) that the feed reader and SocialSpec's
// following-list refresh share. The feed reader itself lives in src/network.php
// and src/network/.
//
// MINUTE_IN_SECONDS is defined in constants.php. The `/_cron` route is
// registered centrally in Lamb\Route\register_app_routes().

/**
 * Whether a whole /_cron run may proceed.
 *
 * /_cron is unauthenticated and hit by an external scheduler, so runs are capped
 * at one a minute. The watermark is only written once a run completes.
 *
 * @param int $last_run Unix timestamp of the last completed run (0 = never).
 * @param int $now      Current Unix timestamp.
 * @return bool
 */
function cron_run_due(int $last_run, int $now): bool
{
    return ($now - $last_run) >= MINUTE_IN_SECONDS;
}

/**
 * Whether an individual feed is due another fetch. Core because SocialSpec's
 * following-list refresh shares the same window.
 *
 * Gated on the last *attempt*, not the last success, so a failing feed is retried
 * on schedule rather than locked out — and a healthy one is not re-fetched inside
 * the 30-minute window.
 *
 * @param int $last_attempt Unix timestamp of the last fetch attempt (0 = never).
 * @param int $now          Current Unix timestamp.
 * @return bool
 */
function feed_fetch_due(int $last_attempt, int $now): bool
{
    return ($now - $last_attempt) >= FEED_FETCH_INTERVAL;
}

/**
 * A maintenance report line, or '' when the count is zero.
 *
 * The cron output stays quiet about work that did not happen, so every
 * maintenance step formats its line the same way.
 *
 * @param int    $count    How many rows the step touched.
 * @param string $template A sprintf template taking the count (e.g. 'Purged %d post(s).').
 * @return string The line including its newline, or ''.
 */
function count_line(int $count, string $template): string
{
    return $count > 0 ? sprintf($template, $count) . PHP_EOL : '';
}

/**
 * The outbound-webmention summary line, or '' when the queue was idle.
 *
 * @param array{sent: int, failed: int, skipped: int, cancelled: int} $sent As returned by process_outbound().
 * @return string The line including its newline, or ''.
 */
function webmention_line(array $sent): string
{
    if (!$sent['sent'] && !$sent['failed'] && !$sent['skipped'] && !$sent['cancelled']) {
        return '';
    }

    return sprintf(
        'Webmentions sent: %d, failed: %d, skipped: %d, cancelled: %d' . PHP_EOL,
        $sent['sent'],
        $sent['failed'],
        $sent['skipped'],
        $sent['cancelled']
    );
}

/**
 * Runs the fetch phase (`cron.fetch`: the feed reader crawls its feeds), then
 * advances the run watermark and runs the drain phase (`cron.run` and the
 * outbound webmentions).
 *
 * Extracted from process_feeds() so the run's orchestration is unit-testable —
 * process_feeds() itself is not, because it sends a header, takes a file lock
 * and ends in exit()/die(). Every collaborator is injectable so a test drives
 * the phases without touching the network; real /_cron requests get the
 * production collaborators from the defaults. The feed crawl's own due checks
 * use Network\crawl_feeds()'s clock, not this one.
 *
 * The watermark advance and both drains run in a `finally`, so a feed that fails
 * — or the fetch phase throwing outright — can never starve webmention/WebSub
 * delivery. The watermark is advanced after the fetch phase and before draining,
 * so a partial run still rate-limits the next one even if a drain throws; the
 * drains then retry on the next run.
 *
 * @param callable(callable(string): void): void|null $fetch Runs the fetch
 *        phase, handed the output sink (default fires `cron.fetch` safely).
 * @param callable(callable(string): void): void|null $module_drain Runs the
 *        modules' cron work, handed the output sink (default fires `cron.run`).
 * @param callable(): array{sent: int, failed: int, skipped: int, cancelled: int}|null $webmention_drain
 *        Outbound-webmention drain (default process_outbound()).
 * @param callable(int): void|null $advance_watermark Persists the run timestamp
 *        (default writes the last_processed_date option).
 * @param callable(string): void|null $output Output sink (default echo).
 * @param callable(): int|null $clock The run timestamp for the watermark (default time()).
 * @return void
 */
function run_feed_cycle(
    ?callable $fetch = null,
    ?callable $module_drain = null,
    ?callable $webmention_drain = null,
    ?callable $advance_watermark = null,
    ?callable $output = null,
    ?callable $clock = null
): void {
    $fetch ??= static function (callable $output): void {
        // A crawl that threw is logged by do_action_safely(); say so in the reply
        // too, so the scheduler's log shows the run was cut short.
        if (\Lamb\Hooks\do_action_safely('cron.fetch', $output) > 0) {
            $output('Feed fetch failed; see the PHP error log.' . PHP_EOL);
        }
    };
    $module_drain ??= static fn(callable $output) => run_cron_hooks($output);
    $webmention_drain ??= static fn(): array => \Lamb\Webmention\process_outbound();
    $output ??= static function (string $line): void {
        echo $line;
    };
    $clock ??= static fn(): int => time();
    $advance_watermark ??= static function (int $timestamp): void {
        set_option(get_option('last_processed_date', 0), $timestamp);
    };

    try {
        $fetch($output);
    } finally {
        $advance_watermark($clock());

        $module_drain($output);
        $output(webmention_line($webmention_drain()));
    }
}

/**
 * Runs each module's `cron.run` callback with the output sink.
 *
 * A callback that throws is logged and the rest still run, so one module cannot
 * stop the webmention drain that follows, or hide an exception from the crawl.
 *
 * @param callable(string): void $output Output sink.
 * @return void
 */
function run_cron_hooks(callable $output): void
{
    \Lamb\Hooks\do_action_safely('cron.run', $output);
}

/**
 * The /_cron route: takes the lock, runs pending data migrations, then (when a
 * run is due) the housekeeping steps and run_feed_cycle(), and ends the request.
 * The name predates the move out of src/network.php. See network/README.md for
 * the run's design.
 *
 * @return void Never returns: it ends the request with exit().
 */
#[NoReturn] function process_feeds(): void
{
    header('Content-Type: text/plain');
    // index.php marks an anonymous response cacheable; a proxy must not serve an old result line.
    header('Cache-Control: no-store');

    // A single feed fetch may take up to FEED_FETCH_TIMEOUT, so a handful of slow
    // feeds can outlast a web request's PHP limit (typically 30s under FPM). A
    // timeout mid-crawl skips the notification drains and the watermark write
    // below, and because the watermark is unwritten the next run walks the same
    // feeds and dies the same way — webmentions then never deliver. Raise the
    // limit so a normal run (each fetch bounded to FEED_FETCH_TIMEOUT) finishes
    // well within it. See network/README.md ("Finishing the run").
    //
    // A finite cap, not 0: the run holds the cron flock until the process ends,
    // so an unbounded run that wedged would leave every later /_cron stuck on
    // "Already running". 30 minutes is far above any legitimate run yet still
    // frees the lock if one hangs. The cap only bites a CPU-bound wedge, though —
    // on Unix max_execution_time excludes time blocked in a syscall, so a hung
    // socket is still caught only by the per-fetch curl/SimplePie timeouts, which
    // must stay in place.
    set_time_limit(1800);

    // Serialise overlapping runs before anything else: /_cron is unauthenticated
    // and the rate-limit watermark is only written after all work finishes, so a
    // concurrent burst without this lock would run in parallel on the same stale
    // watermark. See network/README.md ("The run") for what that duplicates.
    $lock = acquire_cron_lock();
    if ($lock === false) {
        http_response_code(500);
        die('Cannot take the cron lock at ' . cron_lock_path() . ' — is the data directory writable, and does its filesystem support file locks?');
    }
    if ($lock === null) {
        die(\Lamb\Bootstrap\data_migration_result_line('busy') . PHP_EOL);
    }

    // Before the rate-limit gate below, so the first request after an upgrade
    // migrates even when the feed tasks are not due. This request runs as the
    // user that owns the database, which a deploy user's bin/lamb cannot be.
    $migration = \Lamb\Bootstrap\run_pending_data_migrations();
    $result = $migration['result'];
    if ($result === 'failed') {
        http_response_code(500);
    }
    echo \Lamb\Bootstrap\data_migration_result_line($result) . PHP_EOL;
    foreach ($migration['lines'] as $line) {
        echo $line . PHP_EOL;
    }
    // See network/README.md ("Data migrations after an upgrade") for why each of these ends the run.
    if ($result === 'failed' || isset($_GET['migrations'])) {
        exit;
    }
    if ($result !== 'already current' && function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    $cron_last_updated = get_option('last_processed_date', 0);
    if (!cron_run_due((int)$cron_last_updated->value, time())) {
        die('Too often, try again later.');
    }

    echo count_line(purge_deleted_posts(), 'Purged %d deleted post(s).');
    echo count_line(prune_feed_status(), 'Pruned %d stale feed status row(s).');
    echo count_line(\Lamb\flatten_redirects(), 'Flattened %d redirect(s).');
    // Before the drain in run_feed_cycle(), so a post queued here is sent in this run.
    echo count_line(\Lamb\Webmention\enqueue_pending_posts(), 'Queued webmentions for %d post(s).');

    // Reuse the option bean already fetched for the rate-limit check rather than
    // re-reading it, and keep date('U') as the run timestamp (== time()).
    run_feed_cycle(
        advance_watermark: static function (int $timestamp) use ($cron_last_updated): void {
            set_option($cron_last_updated, $timestamp);
        },
    );

    // After the drains, so a slow following_url never delays webmention or
    // WebSub delivery. See src/socialspec.php.
    global $config;
    echo \Lamb\SocialSpec\refresh_following($config['following_url'] ?? null, \Lamb\SocialSpec\following_cache_path());

    exit('Done');
}

/**
 * The path of the lock file serialising /_cron runs and `bin/lamb migrate`.
 * Lives in the install's data directory, wherever that is — see
 * Bootstrap\data_dir().
 *
 * @param string|null $data_dir The data directory; null means the web default
 *                              from Bootstrap\data_dir(). A CLI entry point passes
 *                              the directory it resolved against its own root.
 * @return string The lock file path.
 */
function cron_lock_path(?string $data_dir = null): string
{
    return ($data_dir ?? \Lamb\Bootstrap\data_dir()) . '/cron.lock';
}

/**
 * Acquires an exclusive, non-blocking lock serialising /_cron runs and
 * `bin/lamb migrate`, which both run the data migrations.
 *
 * The handle must stay referenced until the request ends: the lock releases
 * when it closes, so no explicit unlock is needed as long as every
 * process_feeds() exit path terminates via die()/exit().
 *
 * The two failure modes are kept apart deliberately — a lock file that cannot
 * be *opened* is a broken install (false), not another run in progress (null);
 * collapsing them once silently stopped every cron run. See network/README.md
 * ("The run").
 *
 * A file that cannot be opened for writing is opened read-only: flock() needs no
 * write access, and `bin/lamb migrate` can have created the file as another user.
 * Only flock()'s "would block" answer means another run holds the lock. Any other
 * failure, such as a filesystem that cannot lock, is an error and not "busy", which
 * would otherwise stop every run for good.
 *
 * @param string|null $path Lock file path; defaults to cron_lock_path().
 * @return resource|false|null The open lock-file handle; null when another run
 *                             holds the lock; false when the lock file cannot
 *                             be opened or locked.
 */
function acquire_cron_lock(?string $path = null)
{
    $path ??= cron_lock_path();
    $handle = @fopen($path, 'c') ?: @fopen($path, 'r');
    if ($handle === false) {
        return false;
    }
    $would_block = 0;
    if (!flock($handle, LOCK_EX | LOCK_NB, $would_block)) {
        fclose($handle);
        return $would_block ? null : false;
    }

    return $handle;
}

/**
 * Hard-delete posts that were soft-deleted more than 30 days ago.
 *
 * @return int Number of posts permanently deleted.
 */
function purge_deleted_posts(): int
{
    $cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));
    // Backfill any rows trashed before deleted_at tracking existed.
    R::exec('UPDATE post SET deleted_at = ? WHERE deleted = 1 AND deleted_at IS NULL', [date('Y-m-d H:i:s')]);
    $posts  = R::find('post', ' deleted = 1 AND deleted_at < ? ', [$cutoff]);
    foreach ($posts as $post) {
        R::trash($post);
    }
    return count($posts);
}
