# Feed ingestion (`Lamb\Network`)

Developer notes for the feed-ingestion subsystem. This is the *why* behind the
code in this directory; the per-function docblocks carry the contract (params,
returns, invariants) and point here for the design. For the project-wide
architecture see [AGENTS.md](../../../AGENTS.md); for the end-user cron setup see
[docs/cron-scheduled-tasks.md](../../../docs/cron-scheduled-tasks.md). The feed reader
is a module: `module.php` registers its hooks (`cron.fetch`, `data.migrate`,
`settings.data`, `settings.fields`, `db.schema`, `db.post_indexes` and the post hooks below). Its `db.schema` declares the `feedstatus` table
and the post columns `feed_locked`, `feed_name` and `feeditem_uuid`, and `db.post_indexes` indexes `feeditem_uuid`, the dedup key every crawled item is looked up by. The `/_cron` run that drives it is core, documented in
[`../../cron/README.md`](../../cron/README.md).

## What a feed item means to the rest of Lamb

Core reads no feed column for these rules (its one fallback is below). Everything that treats a feed item differently from
the author's own post lives here, behind hooks core fires:

| Hook | Callback | Effect |
|------|----------|--------|
| — | `populate_feed_bean()` | Calls `Post\populate_bean()`, then sets the item's dates, `feed_name`, `feeditem_uuid`, `source_url`, the feed-prefixed slug and the draft state |
| `post.attribution` | `attribution()` | "Via <feed>" under the post, linking the item, or the feed URL from `[feeds]` |
| `post.notifiable`, `post.notifiable_sql` | `notifiable()`, `notifiable_sql()` | A feed item sends no webmentions and pings no WebSub hub |
| `post.saving` | `lock_on_author_edit()` | A save with `author_edit` (the edit form) sets `feed_locked`, so crawls stop re-syncing it |
| `export.post_fields`, `restore.post` | `export_fields()`, `restore_fields()` | A Lamb export carries `feed_locked`, `feed_name` and `feeditem_uuid` (false and null for the author's own posts), and a restore writes them back |

Without the module, feed items left in the table are ordinary posts: no "Via"
line (the body still opens with "Originally written on …"), and an edit no
longer locks anything, since no crawl runs, and a Lamb export leaves out
their `feed_locked`, `feed_name` and `feeditem_uuid` (a restore leaves those columns alone). Core still keeps them out of
Webmention and WebSub through `Lamb\THIRD_PARTY_MARKER_COLUMNS`, which names
`feed_name` and applies only while no loaded module declares that column
(DECISIONS.md, 2026-11-29).

## Files

All files declare the `Lamb\Network` namespace (a split, not separate
namespaces — callers don't care which file a function lives in):

| File | Responsibility |
|------|----------------|
| `module.php` | Registers the feed reader's hooks (`register_hooks()`) |
| `network.php` | The crawl (`crawl_feeds()`, `crawl_feed()`, `crawl_feed_guarded()`), its output line, the hook callbacks |
| `sources.php` | Feed config, SimplePie setup, the SSRF/body-cap-hardened `SafeFile` fetch class |
| `json_feed.php` | JSON Feed (jsonfeed.org) detection, parsing, and the `JsonFeedItem` adapter |
| `ingest.php` | Turning a feed item into a post: dedup, watermark decisions, slug, citation |
| `status.php` | The per-feed `feedstatus` health bean (read by the Logs tab) |


## The watermark model (the crux)

Three timestamps on the `feedstatus` bean do three different jobs. Conflating
them is what caused both the "dropped items" and "recreated draft" bugs, so keep
them distinct:

| Field | Question it answers | Used by |
|-------|--------------------|---------|
| `last_attempt` | When did we last *try* to reach the host? | the per-feed rate-limit gate |
| `last_success` | When did we last *reach* the host? | crawl health only (Logs tab) |
| `last_item_date` | How new is the newest entry we've *seen*? | the create/skip decision |

Two rules follow, and both matter:

- **`last_attempt` is stamped *before* the fetch** (`begin_crawl()`), persisted
  immediately. If it were left to the success/failure recorders, a fetch that
  never returns (OOM on a hostile body, `max_execution_time`, a parser fatal)
  would leave `last_attempt` untouched, the feed would still be due next run,
  and `/_cron` would die at the same feed every time — taking down everything
  downstream of the feed loop with it (remaining feeds, WebSub pings, the entire
  outbound webmention queue). One row-write per crawl turns "cron wedged
  forever" into "one lost run per 30-minute window".

- **Every date comparison is against something the *feed* said, never the
  clock** (`ingest_item()`):
  - A **new** item (no post with its `feeditem_uuid`) is created only when its
    publish date is newer than `last_item_date`. That mark exists solely to stop
    an entry still sitting in the feed window from resurrecting a post the author
    trashed. It used to be the *crawl* timestamp, which silently dropped items:
    any crawl that succeeded without seeing the entry (CDN-stale feed, lagging
    publisher) stamped `last_success = now`, and the entry's own date was by then
    older than that stamp, so it was never created.
  - An **existing** post is re-synced only when the item's modified date is newer
    than the post's `updated` column (the copy we last took from the feed) **and**
    `feed_locked` is false. `feed_locked` means the author took the post over via
    the edit form, so a published, re-slugged post is left intact.

- **`last_item_date` only ever moves forward** (`record_crawl_success()` takes a
  `max`). A feed whose newest entry has scrolled out of its window, or that
  briefly serves a truncated copy, must not lower it — or every older entry still
  listed becomes eligible again. A run that **lost an entry to a failed write**
  also reports no new watermark at all: `ingest_item()` returns `null` for a
  create that should have happened but didn't, and `ingest_items()` then withholds
  the date. Stepping the watermark over an entry the run failed to create would
  drop it below the create line for good — the same drop-forever bug by another
  route. Holding the watermark for one run re-creates nothing that did land, since
  every entry is deduped on `feeditem_uuid`.

Dedup key throughout: `feeditem_uuid = md5(feed_name . item_id)`.

## Two source types, one spine

`crawl_feed()` dispatches by URL: a `.json` path goes to the JSON Feed parser,
everything else to SimplePie (the default path — most feeds are RSS/Atom).

The two paths deliberately **share** `begin_crawl()`, `record_crawl_success()`,
`record_crawl_failure()`, and `ingest_items()`, so they can't drift on which
watermark they read or how they record health — the exact divergence this shape
is prone to. `JsonFeedItem` (in `json_feed.php`) adapts a JSON Feed item to the
subset of SimplePie's `snake_case` `Item` API that the ingest pipeline uses, so a
JSON item flows through `ingest_item()` / `create_item()` / `populate_feed_bean()`
unchanged. Dateless items return `null` (as SimplePie does) and are not ingested —
we match RSS/Atom rather than invent a date.

## Fetch hardening

Feed URLs are admin-configured (trusted at add-time), but nothing pins their
*eventual* destination — a compromised host or a redirect could point the
unauthenticated cron worker at internal/loopback addresses or an endless body.
Both fetch paths defend against this on **every redirect hop**:

- **SSRF pinning.** `SafeFile` (SimplePie's fetch class, subclassed) refuses a
  request whose host doesn't resolve to a public address, and pins curl to the
  exact validated address via `CURLOPT_RESOLVE` (keeping the original hostname
  for `Host:`, SNI, and cert verification). Validating the URL and then letting
  curl do its own DNS lookup is a DNS-rebinding TOCTOU; the pin closes it. That
  only works through curl, so a forced-`fsockopen` request (no `CURLOPT_RESOLVE`
  equivalent) is refused rather than left unpinned. SimplePie follows redirects
  by recursively re-entering the constructor, so the check runs per hop. The
  JSON path uses `Http\fetch_guarded()`, which re-checks each hop the same way.
- **Body cap** (`FEED_FETCH_MAX_BYTES`, `SafeFile::capBodyCurlOptions()`). Without
  a cap a feed can stream an endless body into the worker until it fatals.
  SimplePie reads the body out of `curl_exec()`'s return value, so a
  `WRITEFUNCTION` (what `fetch_guarded()` uses) would lose it; instead the cap is
  enforced with `CURLOPT_ENCODING: identity` (an uncompressed body, so the cap
  bounds real bytes and not a gzip bomb's compressed size), `CURLOPT_MAXFILESIZE`
  (rejects an over-cap declared `Content-Length` up front), and a progress
  callback (catches chunked/undeclared-length bodies; aborting surfaces as a
  fetch error, so the success watermark is left alone exactly as for a timeout).
- **Timeout** (`FEED_FETCH_TIMEOUT`) so a slow or hostile feed can't stall the run.

`FEED_FETCH_TIMEOUT` / `FEED_FETCH_MAX_BYTES` / `FEED_FETCH_INTERVAL` are defined
in `constants.php`.

## Untrusted content → front matter

A feed item's title is remote and untrusted, and it ends up inside a post's YAML
front matter (delimited by `---`). `sanitize_feed_title()` collapses whitespace,
shortens `---` runs, and length-caps it so a title can't inject extra keys or
close the block early; `get_structured_content()` then renders the block with
`Yaml::dump()` (via `Post\build_matter()`) rather than string interpolation.
Interpolation let the feed choose the YAML *type* of its own title — `[a, b]`
arrived as a list, `2024-01-02` as a date object — and the run died on the first
such item. Dumping always quotes the scalar back to text.

## Feed drafts carry `draft: true`

A draft is stored twice: in the `draft` column and as `draft: true` in the
body's front matter. The edit form posts the body back and `parse_bean()` reads
the draft state from that front matter, so a feed draft whose body lacked the
line was published by its first edit (#924). `populate_feed_bean()` therefore writes
the line whenever a feed item ends up a draft, new or re-synced, through
`set_frontmatter_key()` (a YAML bool, not the quoted string `'true'`). Drafts
stored before that get it from `migrate_feed_drafts()`, run by `bin/lamb migrate`.

## `feedstatus` bean

Config is the source of truth for *which* feeds exist; `feedstatus` records only
crawl *health*, keyed by `md5(name . url)`. Beans are created lazily
(`feed_status_bean()`, which starts every timestamp at 0). The one-time
`migrate_feed_watermarks()` data migration copies a legacy
`last_processed_date_<key>` option into a new bean's `last_success` and
`last_item_date`, the create/skip mark, so the first crawl after the upgrade does
not re-create entries the author trashed. Beans are
pruned when their feed leaves config
(`prune_feed_status()`, at the start of the feed reader's `cron.fetch` step).
`get_feed_statuses()` returns a zeroed row for never-crawled feeds so the Logs
tab lists them too; the reader adds them to the settings page through the
`settings.data` hook. Its two data migrations (`migrate_feed_watermarks()`,
`migrate_feed_drafts()`) run through the `data.migrate` hook.
