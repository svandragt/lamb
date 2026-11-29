<?php

namespace Lamb\Network;

use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use RedBeanPHP\RedException\SQL;
use SimplePie\Item as SimplePieItem;

use function Lamb\Http\is_valid_http_url;
use function Lamb\Post\build_matter;
use function Lamb\Post\finalize_slug;
use function Lamb\Post\normalize_frontmatter_fence;
use function Lamb\Post\parse_matter;
use function Lamb\Post\populate_bean;
use function Lamb\Post\save;
use function Lamb\Post\set_frontmatter_key;
use function Lamb\Post\slugify;

/**
 * Decides whether a single feed item is created, updated, or skipped, keyed on
 * its `feeditem_uuid` so an item that already has a post is never recreated.
 * Every date comparison is against something the feed said, never the clock:
 * a new item is created only when it is newer than the ingestion watermark, an
 * existing post re-synced only when the feed's copy is newer than ours and the
 * author has not taken it over (`feed_locked`). See network/README.md
 * ("The watermark model").
 *
 * @param SimplePieItem|JsonFeedItem $item      The feed item.
 * @param string        $name      Feed name from config.
 * @param int           $watermark Newest entry publication timestamp seen so far.
 * @return bool|null True when a post was created or updated (counts toward the
 *                   run total), false when there was nothing to do, and null
 *                   when an entry that should now exist does not because the
 *                   write failed — which the watermark has to know about.
 */
function ingest_item(SimplePieItem|JsonFeedItem $item, string $name, int $watermark): ?bool
{
    $uuid     = md5($name . $item->get_id());
    $existing = R::findOne('post', ' feeditem_uuid = ? ', [$uuid]);

    if (!$existing) {
        if ((int) $item->get_date('U') > $watermark) {
            // null, not true, when the store failed: creation is the only
            // decision the watermark gates, so a lost entry has to hold it back.
            return create_item($item, $name) ? true : null;
        }
        return false;
    }

    // The post's own `updated` is the copy we last took from the feed:
    // update_item() and populate_bean() both stamp it from the item. Comparing
    // against it makes the re-sync decision independent of when /_cron happens
    // to run, and stops a re-synced item from being re-synced on every crawl.
    $synced_at = (int) strtotime((string) $existing->updated);
    if (!$existing->feed_locked && (int) $item->get_updated_date('U') > $synced_at) {
        // A failed re-sync needs no special handling: `updated` was not stamped,
        // so the next crawl compares against the same value and tries again. It
        // just must not be counted as an entry this run took in.
        return update_item($item, $name);
    }

    return false;
}

/**
 * Runs a crawled feed's entries through ingest_item() against that feed's
 * ingestion watermark, and reports what the run should record. Shared by both
 * crawl paths so they cannot drift on which watermark they read. A run that lost
 * an entry to a failed write reports no new watermark, so the watermark is never
 * stepped over a lost entry. See network/README.md ("The watermark model").
 *
 * @param array<array-key, SimplePieItem|JsonFeedItem> $items  The feed's entries.
 * @param string   $name   Feed name from config.
 * @param OODBBean $status The feed's status bean from begin_crawl().
 * @return array{0: int, 1: int|null} Entries created or updated, and the newest
 *                                    entry date seen (null when none is dated,
 *                                    or when an entry was lost to a failed write).
 */
function ingest_items(array $items, string $name, OODBBean $status): array
{
    $watermark = (int) $status->last_item_date;
    $ingested  = 0;
    $newest    = null;
    $lost      = false;

    foreach ($items as $item) {
        $outcome = ingest_item($item, $name, $watermark);
        if ($outcome === null) {
            $lost = true;
            continue;
        }
        if ($outcome) {
            $ingested++;
        }
        $date = (int) $item->get_date('U');
        if ($date > 0 && ($newest === null || $date > $newest)) {
            $newest = $date;
        }
    }

    return [$ingested, $lost ? null : $newest];
}

/**
 * Re-syncs an already-ingested entry. Returns false when the row is gone or the
 * write failed, so the caller does not count a re-sync that did not happen.
 */
function update_item(SimplePieItem|JsonFeedItem $item, string $name): bool
{
    $uuid = md5($name . $item->get_id());
    $bean = R::findOne('post', ' feeditem_uuid = ?', [$uuid]);
    if (!$bean) {
        // Record not found
        return false;
    }
    $bean = prepare_item($item, $name, $bean);
    $bean->updated = $item->get_updated_date("Y-m-d H:i:s");
    finalize_slug($bean);

    try {
        R::store($bean);
    } catch (SQL) {
        return false;
    }

    return true;
}

function prepare_item(SimplePieItem|JsonFeedItem $item, string $name, ?OODBBean $bean = null): OODBBean
{
    $contents = get_structured_content($item, $name);

    return populate_feed_bean($contents, feed_fields($item), $name, $bean);
}

/**
 * Populates a post bean for a feed item: Post\populate_bean() with the text,
 * then the feed's dates, identity, permalink, slug prefix and draft state.
 *
 * @param string   $text The post text (get_structured_content()).
 * @param array{id: string, created: ?string, updated: ?string, permalink: ?string} $fields
 *        The item's fields (feed_fields()).
 * @param string   $name Feed name from config.
 * @param OODBBean|null $bean The stored post when re-syncing, or null for a new one.
 * @return OODBBean The populated bean.
 */
function populate_feed_bean(string $text, array $fields, string $name, ?OODBBean $bean = null): OODBBean
{
    global $config;

    $is_new = $bean === null || empty($bean->id);
    // parse_bean() derives draft from the body's front matter, which a feed body
    // never carries, so a re-sync would publish a stored draft. Keep what is stored.
    $stored_draft = $bean?->draft;
    // The title as the feed sent it: parse_bean() may promote a leading heading
    // into front matter, and a title it made must not get the feed prefix.
    $matter = parse_matter(normalize_frontmatter_fence($text));

    $bean = populate_bean($text, $bean);
    // Stamp `created` only when the row is new, so a renamed upstream entry
    // (which bumps its feed date and trips update_item()) keeps its place.
    if ($is_new) {
        $bean->created = $fields['created'];
    }
    $bean->updated = $fields['updated'];
    $bean->feeditem_uuid = md5($name . $fields['id']);
    $bean->feed_name = $name;
    // A feed item's permalink is attacker-influenced (any feed the site
    // subscribes to can supply it) and is later rendered into an <a href> by
    // attribution(): reject anything that isn't a well-formed http(s) URL.
    $permalink = (string) $fields['permalink'];
    $bean->source_url = is_valid_http_url($permalink) ? $permalink : null;

    // Prefix a title-derived slug with the feed name so same-titled posts from
    // different feeds don't collide. After parse_bean(), whose front-matter loop
    // re-derives the slug from the title and would clobber the prefix (#332).
    // An explicit front-matter slug (pinned by finalize_slug() on first save) is
    // authoritative and must not be prefixed again on cron updates.
    $derived = isset($matter['title']) && $bean->slug === slugify((string) $matter['title']);
    if ($bean->slug && $derived) {
        $bean->slug = slugify("$name-" . $bean->slug);
    }

    // After parse_bean() so a front-matter `draft: false` cannot publish a feed
    // item. A new item is drafted when feeds_draft is on; a re-synced one keeps
    // the draft value it had.
    if (!$is_new) {
        $bean->draft = (int) $stored_draft;
    } elseif (filter_var($config['feeds_draft'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
        $bean->draft = 1;
    }

    // The edit form posts the body back, and parse_bean() reads the draft state
    // from its front matter, so a feed draft without the line is published by its
    // first edit (#924).
    if ($bean->draft) {
        $bean->body = set_frontmatter_key($bean->body, 'draft', true);
    }

    return $bean;
}

/**
 * Creates a post for a feed entry. Returns false when the write failed, so the
 * caller can hold the watermark back instead of stepping over a lost entry.
 */
function create_item(SimplePieItem|JsonFeedItem $item, string $name): bool
{
    $bean = prepare_item($item, $name);

    try {
        // Reserved-route and duplicate slugs (e.g. two same-titled items in
        // one feed) get an id suffix; the final slug is pinned into the
        // body's front matter so cron updates re-derive it unchanged. No
        // notify: ingested feed content must never fire webmention/websub.
        save($bean, ['finalize_slug' => true]);
    } catch (SQL) {
        return false;
    }

    return true;
}

/**
 * One-time migration: adds `draft: true` to the front matter of feed drafts
 * stored before ingestion wrote it there (#924). Without the line the edit form
 * shows a body with no draft state, and saving it publishes the post.
 *
 * Idempotent: a feed draft whose front matter already says `draft: true` is
 * skipped, and so is one the write would leave unchanged, so a second run finds
 * nothing. Runs only from `bin/lamb migrate`.
 * `updated` is left alone, because ingest_item() compares it with the feed's
 * date to decide whether to re-sync.
 *
 * @param bool $dry_run When true, report the count but write nothing.
 * @return int Number of feed drafts updated (or that dry-run would update).
 * @throws SQL When a write fails.
 */
function migrate_feed_drafts(bool $dry_run = false): int
{
    $count = 0;
    foreach (R::find('post', " feed_name IS NOT NULL AND feed_name != '' AND draft = 1 ") as $post) {
        $body = (string) $post->body;
        if (!empty(parse_matter($body)['draft'])) {
            continue;
        }

        // Unchanged for front matter parse_matter() cannot read: the key is
        // already there but unseen, so counting it would repeat on every run.
        $migrated = set_frontmatter_key($body, 'draft', true);
        if ($migrated === $body) {
            continue;
        }

        $count++;
        if ($dry_run) {
            continue;
        }
        $post->body = $migrated;
        R::store($post);
    }

    return $count;
}

/**
 * @param SimplePieItem|JsonFeedItem $item
 * @param string $name
 * @return string
 */
function get_structured_content(SimplePieItem|JsonFeedItem $item, string $name): string
{
    $contents = attributed_content($item, $name);
    $title = sanitize_feed_title($item->get_title() ?? '');
    if (!empty($title)) {
        // Dump via build_matter() (Yaml::dump), never string interpolation: a
        // feed could otherwise choose its title's YAML type and crash the run.
        // See network/README.md ("Untrusted content → front matter").
        $contents = build_matter(['title' => $title], "\n" . $contents);
    }
    return $contents;
}

/**
 * Sanitises a remote feed title before it is embedded in a post's YAML front
 * matter: collapses whitespace, shortens `---` runs, and length-caps it so an
 * untrusted title cannot inject keys or close the block early. Quoting is left to
 * Yaml::dump() in get_structured_content(). See network/README.md
 * ("Untrusted content → front matter").
 *
 * @param string $title The raw feed item title.
 * @return string A single-line, length-capped title safe for front matter.
 */
function sanitize_feed_title(string $title): string
{
    $title = (string) preg_replace('/\s+/', ' ', $title);
    $title = (string) preg_replace('/-{3,}/', '--', $title);
    $title = trim($title);
    if (mb_strlen($title) > 200) {
        $title = rtrim(mb_substr($title, 0, 200));
    }

    return $title;
}

/**
 * Returns the description of a feed item formatted as a quoted block,
 * along with a citation to the original source.
 *
 * @param SimplePieItem|JsonFeedItem $item The feed item from which to extract the description and URL.
 * @param string $name The name to use in the citation.
 * @return string The formatted description with a citation to the original source.
 */
function attributed_content(SimplePieItem|JsonFeedItem $item, string $name): string
{
    $contents = strip_tags($item->get_description() ?? '');
    $lines = explode(PHP_EOL, $contents);
    $lines = array_slice($lines, 0, 5); // Get only the first 5 lines
    foreach ($lines as &$line) {
        $line = "> $line";
    }
    unset($line);
    $contents = implode(PHP_EOL, $lines);
    $url = $item->get_permalink();
    return "Originally written on [$name]($url): " . PHP_EOL . PHP_EOL . $contents;
}

/**
 * The fields of a feed item that populate_feed_bean() stores, as plain data, so
 * it takes either item type.
 *
 * @param SimplePieItem|JsonFeedItem $item The feed item.
 * @return array{id: string, created: ?string, updated: ?string, permalink: ?string}
 */
function feed_fields(SimplePieItem|JsonFeedItem $item): array
{
    $created = $item->get_date('Y-m-d H:i:s');
    $updated = $item->get_updated_date('Y-m-d H:i:s');
    $permalink = $item->get_permalink();

    return [
        'id' => (string) $item->get_id(),
        'created' => $created === null ? null : (string) $created,
        'updated' => $updated === null ? null : (string) $updated,
        'permalink' => $permalink === null ? null : (string) $permalink,
    ];
}
