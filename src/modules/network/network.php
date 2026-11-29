<?php

namespace Lamb\Network;

use Lamb\Hooks;
use RedBeanPHP\OODBBean;

use function Lamb\Bootstrap\post_columns;
use function Lamb\Cron\feed_fetch_due;
use function Lamb\Http\is_valid_http_url;
use function Lamb\Theme\escape;

// MINUTE_IN_SECONDS is defined in constants.php
//
// Feed ingestion is split across src/modules/network/ (all in this namespace):
//   - sources.php   feed config, SimplePie setup, RSS/Atom crawl recording
//   - json_feed.php JSON Feed (jsonfeed.org) detection, parsing and adapter
//   - ingest.php    turning a feed item into a post (dedup, slug, citation)
//   - status.php    the per-feed `feedstatus` health bean (read by the Logs tab)
//
// The /_cron run that drives the crawl is in src/cron.php (Lamb\Cron).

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
 * Registers the feed reader's hooks (from module.php). Calling it again adds
 * nothing, so a test can re-register after resetting the hooks.
 *
 * @return void
 */
function register_hooks(): void
{
    $add = static function (string $hook, callable $callback, int $priority = Hooks\DEFAULT_PRIORITY): void {
        if (!in_array($callback, Hooks\callbacks($hook), true)) {
            Hooks\add($hook, $callback, $priority);
        }
    };
    // The prune is its own callback, first, so a failing prune cannot stop the crawl.
    $add('cron.fetch', __NAMESPACE__ . '\\prune_step', Hooks\DEFAULT_PRIORITY - 1);
    $add('cron.fetch', __NAMESPACE__ . '\\crawl_feeds');
    $add('data.migrate', __NAMESPACE__ . '\\add_data_migration_lines');
    $add('settings.data', __NAMESPACE__ . '\\add_settings_data');
    $add('db.schema', __NAMESPACE__ . '\\add_schema');
    $add('db.post_indexes', __NAMESPACE__ . '\\add_post_indexes');
    $add('settings.fields', __NAMESPACE__ . '\\add_settings_fields');
    $add('post.attribution', __NAMESPACE__ . '\\attribution');
    $add('post.notifiable', __NAMESPACE__ . '\\notifiable');
    $add('post.notifiable_sql', __NAMESPACE__ . '\\notifiable_sql');
    $add('post.saving', __NAMESPACE__ . '\\lock_on_author_edit');
    $add('export.post_fields', __NAMESPACE__ . '\\export_fields');
    $add('restore.post', __NAMESPACE__ . '\\restore_fields');
}

/**
 * The `export.post_fields` callback: a post's feed provenance and edit lock, so
 * a Lamb export carries them. Every post gets all three keys: `feed_locked`
 * false and the other two null for the author's own. `feed_locked` comes first,
 * the closest a module field gets to where core used to write it.
 *
 * @param array<string, mixed> $fields What earlier callbacks added.
 * @param OODBBean             $bean   The post.
 * @return array<string, mixed>
 */
function export_fields(array $fields, OODBBean $bean): array
{
    return $fields + [
        'feed_locked'   => (bool) $bean->feed_locked,
        'feed_name'     => $bean->feed_name === null ? null : (string) $bean->feed_name,
        'feeditem_uuid' => $bean->feeditem_uuid === null ? null : (string) $bean->feeditem_uuid,
    ];
}

/**
 * The `restore.post` callback: writes the feed provenance and edit lock back
 * from the manifest entry, clearing them when the entry has none, because a
 * restore sets the post to what the archive says. `feed_locked` travels with
 * `feeditem_uuid`: the uuid is what a crawl matches the post on, the lock what
 * stops it overwriting the author's edits. An entry without `feed_locked`
 * (an archive older than the key) reads as unlocked. The entry is untrusted, so
 * a name or uuid that is not a string reads as null rather than being stored.
 *
 * @param OODBBean             $bean The post being restored, not yet saved.
 * @param array<string, mixed> $item The untrusted manifest entry.
 * @return void
 */
function restore_fields(OODBBean $bean, array $item): void
{
    $bean->feed_name = is_string($item['feed_name'] ?? null) ? $item['feed_name'] : null;
    $bean->feeditem_uuid = is_string($item['feeditem_uuid'] ?? null) ? $item['feeditem_uuid'] : null;
    $bean->feed_locked = empty($item['feed_locked']) ? 0 : 1;
}

/**
 * The `post.attribution` callback: "Via <feed>" for a feed item, linking the
 * item's permalink, or the feed's URL from config when it has none.
 *
 * @param string   $html What earlier callbacks returned.
 * @param OODBBean $bean The post.
 * @return string Escaped HTML.
 */
function attribution(string $html, OODBBean $bean): string
{
    global $config;

    if (!isset($bean->feed_name)) {
        return $html;
    }
    $name = escape((string) $bean->feed_name);
    $url = $bean->source_url ?? feed_urls($config ?? [])[$bean->feed_name] ?? '';

    // escape() doesn't cover URL schemes and source_url is feed-supplied. See
    // theme/README.md ("Escaping is per-context, not per-file").
    if (!is_valid_http_url((string) $url)) {
        return sprintf('Via %s', $name);
    }

    return sprintf('Via <a href="%s" title="View %s">%s</a>', escape((string) $url), $name, $name);
}

/**
 * The `post.notifiable` callback: a feed item is someone else's content, so
 * publishing it never sends webmentions or pings WebSub.
 *
 * @param bool     $notifiable What earlier callbacks decided.
 * @param OODBBean $post       The post.
 * @return bool
 */
function notifiable(bool $notifiable, OODBBean $post): bool
{
    return $notifiable && empty($post->feed_name);
}

/**
 * The `post.notifiable_sql` callback: notifiable()'s rule as an SQL condition.
 *
 * Only when the table has the column: in a fluid database (the unit tests) it
 * appears with the first feed item, and a query naming it before then fails.
 *
 * @param list<string> $conditions The conditions so far.
 * @return list<string>
 */
function notifiable_sql(array $conditions): array
{
    if (!in_array('feed_name', post_columns(), true)) {
        return $conditions;
    }

    return [...$conditions, "feed_name IS NULL OR feed_name = ''"];
}

/**
 * The `post.saving` callback: an author's edit through the form takes a feed
 * item over (`feed_locked`), so later crawls stop re-syncing it. See README.md
 * ("The watermark model") for how the crawl reads it.
 *
 * @param OODBBean             $bean    The post about to be stored.
 * @param array<string, mixed> $context Post\save()'s context; `author_edit` decides.
 * @return void
 */
function lock_on_author_edit(OODBBean $bean, array $context): void
{
    if (!empty($context['author_edit']) && !empty($bean->feeditem_uuid)) {
        $bean->feed_locked = 1;
    }
}

/**
 * The `settings.fields` callback: the feed reader's `[feeds]` section and `feeds_draft` checkbox.
 *
 * @param array<string, array<string, mixed>> $fields The settings declared so far.
 * @return array<string, array<string, mixed>>
 */
function add_settings_fields(array $fields): array
{
    return [
        ...$fields,
        'feeds' => [
            'type' => \Lamb\Config\SETTING_SECTION,
            'group' => 'Feeds',
            'label' => 'Feeds to publish',
            'help' => 'One per line, written as <code>name = feed URL</code>, for example <code>releases = https://example.com/releases.atom</code>.',
            'ini' => <<<'INI'
                ;; Add feeds whose content gets published into the blog.
                ;; Each item is in the format of <name>=<url>  where URL is a link to an RSS or Atom feed.
                ;; Feeds can be tested for compatibility here: https://simplepie.org/demo/
                ;lamb-releases=https://github.com/svandragt/lamb/releases.atom
                INI,
        ],
        'feeds_draft' => [
            'type' => \Lamb\Config\SETTING_CHECKBOX,
            'group' => 'Feeds',
            'label' => 'Save posts from these feeds as drafts for review',
            // populate_feed_bean() reads it with the same default when the key is absent.
            'ini' => <<<'INI'
                ;; Feed-ingested posts are saved as drafts by default for editorial review before
                ;; publishing. Set to false to publish feed items directly without review.
                feeds_draft = true
                INI,
        ],
    ];
}

/**
 * The `cron.fetch` step that drops the health rows of feeds no longer in config.
 *
 * @param callable(string): void $output Output sink.
 * @return void
 */
function prune_step(callable $output): void
{
    $line = \Lamb\Cron\count_line(prune_feed_status(), 'Pruned %d stale feed status row(s).');
    if ($line !== '') {
        $output($line);
    }
}

/**
 * The `data.migrate` callback: appends the feed reader's report lines.
 *
 * @param list<string> $lines   The lines so far.
 * @param bool         $dry_run When true, report what would change but write nothing.
 * @return list<string>
 */
function add_data_migration_lines(array $lines, bool $dry_run): array
{
    return [...$lines, ...data_migration_lines($dry_run)];
}

/**
 * The `settings.data` callback: adds the Logs tab's feed health.
 *
 * @param array<string, mixed> $data The settings template data.
 * @return array<string, mixed>
 */
function add_settings_data(array $data): array
{
    return [...$data, 'feed_statuses' => get_feed_statuses()];
}

/**
 * The feed reader's data migrations, one report line each, for the
 * `data.migrate` hook (Bootstrap\migrate_data() adds the dry-run prefix).
 *
 * @param bool $dry_run When true, report what would change but write nothing.
 * @return list<string> The report lines.
 */
function data_migration_lines(bool $dry_run): array
{
    $count = migrate_feed_watermarks(get_feeds(), $dry_run);
    $watermarks = 'migrate_feed_watermarks: ' . ($dry_run ? 'would seed' : 'seeded') . " $count feed(s) from their legacy watermark";

    $count = migrate_feed_drafts($dry_run);
    $drafts = 'migrate_feed_drafts: ' . ($dry_run ? 'would add' : 'added') . " draft: true to $count feed draft(s)";

    return [$watermarks, $drafts];
}

/**
 * The `db.schema` callback: the per-feed `feedstatus` health table, and the
 * post columns that mark a post as a feed item (`feed_name`), dedupe it
 * (`feeditem_uuid`, see README.md) and record that the author took it over
 * (`feed_locked`). add_post_indexes() indexes `feeditem_uuid`.
 *
 * @param array<string, array<string, string>> $schema Unused: each callback returns only its own additions.
 * @return array<string, array<string, string>>
 */
function add_schema(array $schema): array
{
    return [
        'post' => [
            'feed_name' => 'TEXT',
            'feeditem_uuid' => 'TEXT',
            'feed_locked' => 'INTEGER',
        ],
        'feedstatus' => [
            'feedkey' => 'TEXT',
            'name' => 'TEXT',
            'url' => 'TEXT',
            'last_success' => 'INTEGER',
            'last_item_date' => 'INTEGER',
            'last_attempt' => 'INTEGER',
            'last_error' => 'INTEGER',
            'item_count' => 'INTEGER',
            'error_message' => 'TEXT',
        ],
    ];
}

/**
 * The `db.post_indexes` callback: the crawl looks every item up by its
 * `feeditem_uuid` (ingest_item(), update_item()), a full scan of `post`
 * without the index.
 *
 * `feed_name` gets none. Feed items are a small share of the posts, so
 * `feed_name IS NULL OR feed_name = ''`, the predicate that keeps them out of
 * WebSub and Webmention, matches almost every row, and with an index SQLite
 * picked a multi-index OR plan that measured about 2x slower than the table
 * scan (3.517 ms against 1.775 ms on 20,000 rows).
 *
 * @param array<string, string> $indexes Unused: return only your own additions.
 * @return array<string, string>
 */
function add_post_indexes(array $indexes): array
{
    return ['idx_post_feeditem_uuid' => 'feeditem_uuid'];
}
