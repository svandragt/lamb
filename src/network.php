<?php

namespace Lamb\Network;

use Lamb\Hooks;

// MINUTE_IN_SECONDS is defined in constants.php
//
// Feed ingestion is split across src/network/ (all in this namespace):
//   - sources.php   feed config, SimplePie setup, RSS/Atom crawl recording
//   - json_feed.php JSON Feed (jsonfeed.org) detection, parsing and adapter
//   - ingest.php    turning a feed item into a post (dedup, slug, citation)
//   - status.php    the per-feed `feedstatus` health bean (read by the Logs tab)
//
// The /_cron run that drives the crawl is in src/cron.php (Lamb\Cron).

/**
 * Whether an individual feed is due another fetch.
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
 * The per-feed outcome line for the cron output.
 *
 * @param string $name   Feed name from config.
 * @param array{ok: bool, items: int, error: ?string} $result As returned by crawl_feed().
 * @return string The line including its newline.
 */
function crawl_line(string $name, array $result): string
{
    return $result['ok']
        ? sprintf('OK: %s - %d item(s) ingested' . PHP_EOL, $name, $result['items'])
        : sprintf('FAILED: %s - %s' . PHP_EOL, $name, $result['error']);
}

/**
 * Fetches and ingests one configured feed, dispatching by source type: JSON Feed
 * URLs (`.json`) go through the JSON parser, everything else through SimplePie.
 * Returns the crawl outcome for the cron summary line.
 *
 * @param string $name Feed name from config.
 * @param string $url  Feed URL from config.
 * @return array{ok: bool, items: int, error: ?string}
 */
function crawl_feed(string $name, string $url): array
{
    // JSON Feed sources are not XML, so SimplePie cannot parse them. Route
    // .json URLs through a small JSON parser instead; RSS/Atom is unchanged.
    if (is_json_feed_url($url)) {
        echo PHP_EOL . "Processing " . $url . PHP_EOL;
        return record_json_feed_crawl($name, $url);
    }

    $feed = init_simplepie_feed($url);
    echo PHP_EOL . "Processing " . $feed->get_title() . PHP_EOL;
    return record_feed_crawl($name, $url, $feed);
}

/**
 * Crawls one feed, turning any throw into the crawl error shape.
 *
 * crawl_feed() only catches SQL around individual stores, so a throw from the
 * JSON or SimplePie path would abort the whole /_cron run and starve the
 * notification drains — the same outage a mid-crawl timeout causes. Guarding
 * here lets one bad feed report a failure and the run continue to the next feed
 * and the drains.
 *
 * @param string $name Feed name from config.
 * @param string $url  Feed URL from config.
 * @param (callable(string, string): array{ok: bool, items: int, error: ?string})|null $crawler
 *        The crawler to run; defaults to crawl_feed(). Injectable for tests.
 * @return array{ok: bool, items: int, error: ?string}
 */
function crawl_feed_guarded(string $name, string $url, ?callable $crawler = null): array
{
    $crawler ??= crawl_feed(...);
    try {
        return $crawler($name, $url);
    } catch (\Throwable $e) {
        // Stamp the attempt so a feed that throws before begin_crawl() runs backs
        // off on the per-feed gate instead of being re-attempted every run. The
        // Atom path fetches inside init_simplepie_feed() *before* record_feed_crawl()
        // stamps last_attempt, so a SimplePie init() throw would otherwise leave
        // the feed permanently due (#705). begin_crawl() is idempotent, so a throw
        // after it already ran just re-stamps.
        begin_crawl($name, $url);
        return ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
    }
}

/**
 * Crawls every due feed for a /_cron run, writing one line per feed.
 *
 * The feed reader's part of the run: Cron\run_feed_cycle() fires it through the
 * `cron.fetch` hook, before the run watermark and the drains.
 *
 * @param callable(string): void $output Output sink.
 * @param array<string, string>|null $feeds Feed name => URL map (default get_feeds()).
 * @param callable(string, string): array{ok: bool, items: int, error: ?string}|null $crawler
 *        Per-feed crawler (default crawl_feed_guarded(), which never throws).
 * @param callable(): int|null $clock Current Unix timestamp (default time()).
 * @return void
 */
function crawl_feeds(callable $output, ?array $feeds = null, ?callable $crawler = null, ?callable $clock = null): void
{
    $feeds ??= get_feeds();
    $crawler ??= static fn(string $name, string $url): array => crawl_feed_guarded($name, $url);
    $clock ??= static fn(): int => time();

    $output("Updating feeds..." . PHP_EOL);
    foreach ($feeds as $name => $url) {
        flush();
        $status = feed_status_bean($name, $url);
        if (!feed_fetch_due((int)$status->last_attempt, $clock())) {
            $output('Skipped ' . $url . PHP_EOL);
            continue;
        }

        $output(crawl_line($name, $crawler($name, $url)));
    }
}

/**
 * Registers the feed reader's hooks, once per process. Called from index.php.
 *
 * @return void
 */
function register_hooks(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;
    Hooks\add_action('cron.fetch', static function (callable $output): void {
        crawl_feeds($output);
    });
}
