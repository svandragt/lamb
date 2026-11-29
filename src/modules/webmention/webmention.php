<?php

/** @noinspection PhpUnused */

namespace Lamb\Webmention;

use JetBrains\PhpStorm\NoReturn;
use Lamb\Hooks;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use RedBeanPHP\RedException\SQL;

use function Lamb\Bootstrap\post_columns;
use function Lamb\Http\fetch_guarded;
use function Lamb\Http\is_public_http_url;
use function Lamb\Http\is_valid_http_url;
use function Lamb\is_deleted;
use function Lamb\is_draft;
use function Lamb\is_notifiable;
use function Lamb\is_scheduled;
use function Lamb\not_feed_item_clause;
use function Lamb\permalink;
use function Lamb\Post\split_reply_targets;
use function Lamb\visible_clause;
use function Lamb\with_write_transaction;

use const ROOT_URL;

/**
 * Seconds before fetching a webmention source page is abandoned.
 */
const WEBMENTION_FETCH_TIMEOUT = 10;

/**
 * Largest response body kept when fetching a webmention source, target or endpoint.
 *
 * POST /webmention is unauthenticated and makes the server fetch a URL the caller
 * chose, so an uncapped read lets a caller point `source` at an endless body and
 * grow the PHP worker's memory until it fatals — a handful of concurrent requests
 * is then enough to exhaust host RAM. 2 MB is far more HTML than any real page
 * that links to a post; anything larger is dropped rather than buffered.
 */
const WEBMENTION_FETCH_MAX_BYTES = 2_000_000;

/**
 * Most pending outbox rows a single /_cron run will step over while looking
 * for ones it can deliver.
 *
 * process_outbound()'s `$limit` bounds sends, and a deferred row (its source
 * post is still scheduled) costs no network request — so a run pages past
 * deferred rows rather than letting them consume the window. This caps that
 * paging: stepping over a row still costs a post load, and a queue holding
 * hundreds of scheduled rows must not make one run walk the whole backlog.
 * Well above any plausible number of simultaneously scheduled posts, so in
 * practice a run reaches deliverable rows long before this.
 */
const OUTBOX_SCAN_LIMIT = 500;

/**
 * Most posts one /_cron run queues webmentions for in enqueue_pending_posts().
 *
 * Each post costs a write transaction, so a backlog (many failures in a row)
 * must not make one run walk it end to end and hold the cron lock. The rest are
 * still marked and wait for the next run.
 */
const ENQUEUE_SWEEP_LIMIT = 100;

/**
 * Most webmentions rendered on a single post page.
 *
 * webmentions_for_post() feeds the author-only mentions list. A popular post can
 * accumulate an unbounded number of verified mentions, and rendering them all
 * loads every row and its content into one request. This caps that read at the
 * newest mentions, which is far more than any real conversation shows at once.
 */
const WEBMENTION_DISPLAY_LIMIT = 100;

/**
 * Longest content snippet kept for a webmention.
 *
 * extract_meta() derives the snippet from the source page's <title>, bounded
 * only by WEBMENTION_FETCH_MAX_BYTES until it hits this cap. A title is meant to
 * be a short label; anything past this is truncated rather than stored and
 * re-rendered in full on the post page.
 */
const WEBMENTION_CONTENT_MAX = 280;

/**
 * Maximum stored length of a webmention author name, in characters. The author
 * comes from remote HTML, so it is truncated rather than stored in full.
 */
const WEBMENTION_AUTHOR_MAX = 100;

/**
 * Route handler for POST /webmention.
 *
 * Accepts `source` and `target` form parameters per the Webmention spec,
 * verifies them, and persists a verified mention. Always terminates the
 * request with a plain-text response.
 *
 * @param array<int, string> $_args Unused route arguments.
 * @return void
 */
#[NoReturn]
function respond_webmention(array $_args): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Method Not Allowed';
        die();
    }

    $result = verify_and_store(
        \Lamb\Http\request_string($_POST['source'] ?? null) ?? '',
        \Lamb\Http\request_string($_POST['target'] ?? null) ?? ''
    );

    http_response_code($result['status']);
    header('Content-Type: text/plain; charset=utf-8');
    echo $result['body'];
    die();
}

/**
 * Verify a source→target webmention and persist (or remove) it.
 *
 * The fetcher is injectable so the verification flow can be tested without
 * network access; in production it defaults to {@see fetch_source}.
 *
 * @param string        $source  The page that supposedly links to us.
 * @param string        $target  The Lamb post URL being mentioned.
 * @param callable|null $fetcher fn(string $url): ?string — returns source HTML or null.
 * @return array{status:int, body:string}
 */
function verify_and_store(string $source, string $target, ?callable $fetcher = null): array
{
    $source = trim($source);
    $target = trim($target);

    if (!is_valid_http_url($source) || !is_valid_http_url($target)) {
        return response(400, 'source and target are required and must be http(s) URLs');
    }
    if (rtrim($source, '/') === rtrim($target, '/')) {
        return response(400, 'source and target must differ');
    }

    $post_id = target_post_id($target);
    if ($post_id === null) {
        return response(400, 'target is not a valid post on this site');
    }

    $fetcher ??= __NAMESPACE__ . '\\fetch_source';
    $html = $fetcher($source);

    $existing = R::findOne('webmention', ' source = ? AND target = ? ', [$source, $target]);

    if (!is_string($html) || !source_mentions_target($html, $target)) {
        // The source no longer links to us: drop any mention we already held.
        if ($existing) {
            R::trash($existing);
            return response(200, 'mention removed: source no longer links to target');
        }
        return response(400, 'source does not link to target');
    }

    $meta = extract_meta($html);
    $now = \Lamb\now();

    $mention = $existing ?: R::dispense('webmention');
    $mention->source = $source;
    $mention->target = $target;
    $mention->post_id = $post_id;
    $mention->type = 'mention';
    $mention->author = $meta['author'];
    $mention->content = $meta['content'];
    $mention->status = $mention->status ?: 'pending';
    $mention->created = $mention->created ?: $now;
    $mention->verified_at = $now;
    R::store($mention);

    return response(202, 'accepted');
}

/**
 * Resolve a target URL to the id of the Lamb post it points at.
 *
 * Returns null when the host is not ours, the path is not a recognised post
 * URL, no matching post exists, or the matching post isn't publicly visible
 * (a draft, a scheduled post, or a trashed one). The visibility check uses
 * is_publicly_visible(), not is_viewable(): POST /webmention is unauthenticated
 * and driven by whichever remote party sends the request, not by the site's
 * own logged-in session, so a hidden post must 404 here exactly as it does
 * for an anonymous permalink visit — otherwise an attacker could use the
 * differing responses to enumerate draft/scheduled/trashed post ids that
 * don't otherwise exist as far as an anonymous visitor can tell, and attach
 * an unmoderated mention to a post before it's ever published.
 *
 * @param string $target
 * @return int|null
 */
function target_post_id(string $target): ?int
{
    $root_host = parse_url(ROOT_URL, PHP_URL_HOST);
    $target_host = parse_url($target, PHP_URL_HOST);
    if (!is_string($target_host) || !is_string($root_host) || strcasecmp($target_host, $root_host) !== 0) {
        return null;
    }

    $path = parse_url($target, PHP_URL_PATH) ?: '';
    $bean = \Lamb\find_post_by_path($path);
    if ($bean === null || !\Lamb\is_publicly_visible($bean)) {
        return null;
    }

    return (int) $bean->id;
}

/**
 * Determine whether the fetched source HTML links to the target URL.
 *
 * Checks href/src attributes (the spec's primary requirement) and falls back
 * to a raw substring match so plain-text or unusual markup still counts.
 *
 * @param string $html
 * @param string $target
 * @return bool
 */
function source_mentions_target(string $html, string $target): bool
{
    if ($target === '' || $html === '') {
        return false;
    }

    $needle = rtrim($target, '/');
    if (preg_match_all('/(?:href|src)\s*=\s*["\']([^"\']+)["\']/i', $html, $matches)) {
        foreach ($matches[1] as $url) {
            if (rtrim(html_entity_decode($url), '/') === $needle) {
                return true;
            }
        }
    }

    return str_contains($html, $target);
}

/**
 * Return verified webmentions for a post, oldest first.
 *
 * Bounded to the newest WEBMENTION_DISPLAY_LIMIT mentions so a heavily mentioned
 * post cannot make the page load an unbounded number of rows.
 *
 * @param int $post_id
 * @return OODBBean[]
 */
function webmentions_for_post(int $post_id): array
{
    // Newest-first in SQL to keep the newest under the LIMIT, then reversed for
    // the oldest-first display. A plain ASC LIMIT would drop the newest instead.
    $rows = array_values(
        R::find(
            'webmention',
            ' post_id = ? AND verified_at IS NOT NULL ORDER BY created DESC LIMIT ? ',
            [$post_id, WEBMENTION_DISPLAY_LIMIT]
        )
    );

    return array_reverse($rows);
}

/**
 * Best-effort extraction of author name and a short content snippet from a
 * source page, without pulling in a full microformats2 parser.
 *
 * @param string $html
 * @return array{author:?string, content:?string}
 */
function extract_meta(string $html): array
{
    $html = html_to_utf8($html);

    $author = null;
    if (preg_match('/<meta\s+name=["\']author["\']\s+content=["\']([^"\']*)["\']/i', $html, $m)) {
        $author = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)) ?: null;
    }
    if ($author === null && preg_match('/rel=["\']author["\'][^>]*>([^<]+)</i', $html, $m)) {
        $author = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5)) ?: null;
    }

    $content = null;
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        $content = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5)) ?: null;
        $content = $content === null ? null : cap_text($content, WEBMENTION_CONTENT_MAX);
    }

    $author = $author === null ? null : cap_text($author, WEBMENTION_AUTHOR_MAX);

    return ['author' => $author, 'content' => $content];
}

/**
 * Convert a source page to valid UTF-8.
 *
 * A page that is already valid UTF-8 is left alone whatever it declares, because
 * declarations are often stale and re-decoding UTF-8 as another charset corrupts
 * it. Otherwise this honours a charset declared in a `<meta>` tag, because a page
 * that declares ISO-8859-1 would be stored as invalid UTF-8. The HTTP headers are
 * not consulted. A charset mbstring does not know is ignored, and the final
 * scrub makes the result valid UTF-8 even when the declaration is missing or wrong.
 *
 * @param string $html Page markup in any encoding.
 *
 * @return string Valid UTF-8 markup.
 */
function html_to_utf8(string $html): string
{
    $charset = mb_check_encoding($html, 'UTF-8') ? null : declared_charset($html);
    if ($charset !== null && strcasecmp($charset, 'utf-8') !== 0) {
        try {
            $html = mb_convert_encoding($html, 'UTF-8', $charset) ?: $html;
        } catch (\ValueError) {
            // Unknown charset name: fall through to the scrub.
        }
    }

    return mb_scrub($html, 'UTF-8');
}

/**
 * Find the charset a page declares in a `<meta charset>` or
 * `<meta http-equiv="Content-Type">` tag.
 *
 * Attributes are parsed, so `charset=` inside another attribute's value (a
 * description, say) is not mistaken for a declaration.
 *
 * @param string $html Page markup.
 *
 * @return string|null The first declared charset name, or null when there is none.
 */
function declared_charset(string $html): ?string
{
    $markup = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
    preg_match_all('/<meta\s(?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>/i', $markup, $tags);
    foreach ($tags[0] as $tag) {
        preg_match_all('/([^\s"\'=\/>]+)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $pairs, PREG_SET_ORDER);
        $attrs = [];
        foreach ($pairs as $pair) {
            $attrs[strtolower($pair[1])] ??= $pair[2] ?? '';
        }
        if (trim($attrs['charset'] ?? '') !== '') {
            return trim($attrs['charset']);
        }
        $is_content_type = strtolower($attrs['http-equiv'] ?? '') === 'content-type';
        if ($is_content_type && preg_match('/charset\s*=\s*["\']?([\w:.-]+)/i', $attrs['content'] ?? '', $m)) {
            return $m[1];
        }
    }

    return null;
}

/**
 * Truncate text to a maximum number of characters, then trim the cut edge.
 *
 * @param string $text Text to cap.
 * @param int    $max  Maximum length in characters.
 *
 * @return string
 */
function cap_text(string $text, int $max): string
{
    return trim(mb_substr($text, 0, $max));
}

/**
 * The fetch_guarded() options every webmention HTTP call shares.
 *
 * Receiving (fetching a source), sending discovery (fetching a target) and the
 * send itself all identify themselves as Lamb-Webmention and use the same
 * timeout and response-size cap, so a remote site sees one consistent client and
 * one place changes it. Sharing the cap here is what keeps it on every one of
 * those calls — see WEBMENTION_FETCH_MAX_BYTES for why an uncapped read on the
 * unauthenticated receive path is a memory-exhaustion lever.
 *
 * @param array<string, mixed> $extra Per-call options; `headers` are appended to
 *                                    the shared ones, anything else overrides.
 * @return array<string, mixed>
 */
function request_options(array $extra = []): array
{
    $headers = array_merge(
        ['Accept: text/html, */*', 'User-Agent: Lamb-Webmention'],
        $extra['headers'] ?? []
    );
    unset($extra['headers']);

    return array_merge(
        [
            'headers' => $headers,
            'timeout' => WEBMENTION_FETCH_TIMEOUT,
            'max_bytes' => WEBMENTION_FETCH_MAX_BYTES,
        ],
        $extra
    );
}

/**
 * Fetch the raw HTML of a webmention source page.
 *
 * @param string $url
 * @return string|null
 */
function fetch_source(string $url): ?string
{
    // $url is attacker-controlled (the `source` of an unauthenticated
    // webmention POST): use the SSRF-safe fetcher, which rejects loopback/
    // private/link-local destinations and re-checks every redirect hop.
    $result = fetch_guarded($url, request_options());

    return $result === null ? null : $result['body'];
}

/**
 * Build a {status, body} response array.
 *
 * @param int    $status
 * @param string $body
 * @return array{status:int, body:string}
 */
function response(int $status, string $body): array
{
    return ['status' => $status, 'body' => $body];
}

// ---------------------------------------------------------------------------
// Sending webmentions on publish (#248)
// ---------------------------------------------------------------------------

/**
 * Extract distinct external http(s) link targets from rendered post HTML.
 *
 * Only absolute links to other hosts are returned — links back to this site,
 * relative links, and non-http(s) schemes (mailto:, etc.) are ignored.
 *
 * @param string $html
 * @return string[]
 */
function extract_outbound_links(string $html): array
{
    $targets = [];

    if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $html, $matches)) {
        foreach ($matches[1] as $href) {
            $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5);
            if (is_external_http_url($href) && !in_array($href, $targets, true)) {
                $targets[] = $href;
            }
        }
    }

    return $targets;
}

/**
 * Whether a URL is an absolute http(s) URL pointing at a host other than ours.
 *
 * @param string $url
 * @return bool
 */
function is_external_http_url(string $url): bool
{
    if (!is_valid_http_url($url)) {
        return false;
    }
    $own_host = strtolower((string) parse_url(ROOT_URL, PHP_URL_HOST));
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return $host !== '' && $host !== $own_host;
}

/**
 * Discover a target's webmention endpoint.
 *
 * Resolution order follows the spec: HTTP `Link` headers first, then the first
 * `<link>`/`<a>` with `rel="webmention"` in document order. Relative endpoints
 * are resolved against the target URL. Returns null when none is found.
 *
 * @param string   $html         The fetched target HTML.
 * @param string[] $link_headers Raw `Link` header values (without the "Link:" prefix).
 * @param string   $target_url   The URL the headers/HTML were fetched from.
 * @return string|null
 */
function discover_endpoint(string $html, array $link_headers, string $target_url): ?string
{
    foreach ($link_headers as $header) {
        foreach (explode(',', $header) as $part) {
            if (!preg_match('/<([^>]+)>\s*;\s*(.*)/s', trim($part), $m)) {
                continue;
            }
            if (preg_match('/\brel\s*=\s*"?([^";]+)"?/i', $m[2], $rel) && rel_has_webmention($rel[1])) {
                return resolve_url($target_url, trim($m[1]));
            }
        }
    }

    if (preg_match_all('/<(?:link|a)\b[^>]*>/i', $html, $tags)) {
        foreach ($tags[0] as $tag) {
            if (!preg_match('/\brel\s*=\s*["\']([^"\']*)["\']/i', $tag, $rel) || !rel_has_webmention($rel[1])) {
                continue;
            }
            if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href)) {
                return resolve_url($target_url, html_entity_decode(trim($href[1]), ENT_QUOTES | ENT_HTML5));
            }
        }
    }

    return null;
}

/**
 * Whether a rel attribute's space-separated token list contains "webmention".
 *
 * @param string $rel
 * @return bool
 */
function rel_has_webmention(string $rel): bool
{
    foreach (preg_split('/\s+/', strtolower($rel)) ?: [] as $token) {
        if (trim($token, " \t\"'") === 'webmention') {
            return true;
        }
    }
    return false;
}

/**
 * Resolve a possibly-relative URL against a base URL.
 *
 * @param string $base
 * @param string $rel
 * @return string
 */
function resolve_url(string $base, string $rel): string
{
    if ($rel === '') {
        return $base;
    }
    if (parse_url($rel, PHP_URL_SCHEME) !== null) {
        return $rel;
    }

    $scheme = parse_url($base, PHP_URL_SCHEME) ?: 'https';
    $host = parse_url($base, PHP_URL_HOST) ?: '';
    $port = parse_url($base, PHP_URL_PORT);
    $authority = $scheme . '://' . $host . ($port ? ':' . $port : '');

    if (str_starts_with($rel, '//')) {
        return $scheme . ':' . $rel;
    }
    if (str_starts_with($rel, '/')) {
        return $authority . $rel;
    }

    $path = parse_url($base, PHP_URL_PATH) ?: '/';
    $dir = rtrim(substr($path, 0, strrpos($path, '/') + 1), '/');
    return $authority . $dir . '/' . $rel;
}

/**
 * The `post.saving` callback: marks a notify save of a post that sends
 * webmentions, in the row being written, so the mark commits and rolls back with
 * the save. A token of its own, not a flag: whoever queues the webmentions clears
 * the mark only while it still holds this save's token, so a slow queueing of an
 * earlier save cannot clear the mark a later save set. 31 bits, because fluid
 * mode widens an INTEGER column for a larger value, and only two saves of one
 * post within seconds of each other ever need telling apart. Only a post that
 * will be queued is marked: nothing would ever clear the mark of a draft or a
 * feed item.
 *
 * @param OODBBean             $bean    The post about to be stored.
 * @param array<string, mixed> $context Post\save()'s context; `notify` decides.
 * @return void
 */
function mark_pending(OODBBean $bean, array $context): void
{
    if (!empty($context['notify']) && is_notifiable($bean)) {
        $bean->webmentions_pending = random_int(1, 2147483647);
    }
}

/**
 * Queue outbound webmentions for a freshly saved post, if it is eligible, and
 * clear the `webmentions_pending` mark its save set.
 *
 * Skips ingested feed items (third-party content) and drafts — neither should
 * notify external targets. Future-dated scheduled posts ARE queued: their rows
 * wait in the outbox until publication, because process_outbound() only sends
 * once the source post is publicly visible (#302).
 *
 * The mark holds the token of the save that set it, and this clears it only
 * while the row still holds the token $bean carries. If a later save has marked
 * the post since, this call is stale: it writes nothing, and that save's own
 * queueing (or /_cron) does the work from the newer content. Once the clear has
 * committed, $bean's own copy of the token is zeroed too, so a later store of the
 * bean does not write the old token back. A stale call leaves the bean alone.
 *
 * @param OODBBean $bean A stored post bean, carrying the token its save wrote.
 * @return int Number of queue rows this call wrote.
 * @throws SQL When a write fails, the transaction did not begin or it ended before the commit.
 * @throws \LogicException When a transaction is already open.
 */
function enqueue_for_post(OODBBean $bean): int
{
    if (!$bean->id || !is_notifiable($bean)) {
        return 0;
    }

    $post_id = (int) $bean->id;
    $token = (int) $bean->webmentions_pending;
    $cleared = false;
    $claim = static function () use ($post_id, $token, &$cleared): bool {
        $cleared = $token !== 0 && clear_webmentions_pending($post_id, $token);

        return $token === 0 || $cleared;
    };

    $written = enqueue_outbound(
        $post_id,
        permalink($bean),
        (string) ($bean->transformed ?? ''),
        (string) ($bean->in_reply_to ?? ''),
        $claim
    );
    if ($cleared) {
        $bean->webmentions_pending = 0;
    }

    return $written;
}

/**
 * The query that lists the ids enqueue_pending_posts() works on.
 *
 * Its own function so a test can ask SQLite how it plans exactly this statement.
 * It orders by the indexed column first: with `ORDER BY id` alone SQLite walks the
 * whole table in id order and filters, instead of probing the index.
 *
 * @return array{sql: string, params: list<mixed>}
 */
function pending_posts_query(): array
{
    $visible = visible_clause();

    return [
        'sql' => 'SELECT id FROM post WHERE webmentions_pending > 0 AND '
            . $visible['sql']
            . ' AND ' . not_feed_item_clause() . ' ORDER BY webmentions_pending, id LIMIT ?',
        'params' => [...$visible['params'], ENQUEUE_SWEEP_LIMIT],
    ];
}

/**
 * Queue webmentions for the posts whose queueing did not finish, so a publish
 * or edit that failed to queue is retried by /_cron.
 *
 * Post\save() sets `webmentions_pending` on a notify save and emits
 * `post.published` after its commit. enqueue_for_post() clears the mark with the
 * rows it queues, but emit() only logs a subscriber's failure (a locked
 * database), so a failed queueing leaves the mark set. This sweep takes the ids
 * of the marked posts that are publicly visible (a scheduled post is picked up
 * once its time has passed), at most ENQUEUE_SWEEP_LIMIT per run, and runs
 * enqueue_for_post() on each. Saves that do not notify (an import, a checkbox
 * toggle) never set the mark, so they are never queued here.
 *
 * Each post is read just before it is queued, not up front: a run over many posts
 * would otherwise queue from content an edit has since replaced. Only the columns
 * enqueue_for_post() reads are loaded. A post that fails is logged and the sweep
 * carries on, so one bad post cannot stop the feed crawl and the drain steps that
 * follow in the /_cron run; the next run tries it again.
 *
 * @return int Number of posts whose queue changed: rows created, reset to pending or cancelled.
 */
function enqueue_pending_posts(): int
{
    // A locked database fails this query too, and /_cron has to go on to the feed
    // crawl and the drains, so it is logged here like a failing post is below.
    try {
        $query = pending_posts_query();
        $ids = R::getCol($query['sql'], $query['params']);
    } catch (\Throwable $e) {
        error_log('Webmention sweep could not list the marked posts: ' . $e->getMessage());

        return 0;
    }

    // is_notifiable() reads feed_name, which a site without the feed reader lacks.
    $columns = 'id, slug, transformed, in_reply_to, draft, webmentions_pending'
        . (in_array('feed_name', post_columns(), true) ? ', feed_name' : '');
    $processed = 0;
    foreach ($ids as $id) {
        try {
            $rows = R::getAll("SELECT $columns FROM post WHERE id = ?", [$id]);
            // No row: the post was purged since the ids were read.
            if ($rows !== [] && enqueue_for_post(array_values(R::convertToBeans('post', $rows))[0]) > 0) {
                $processed++;
            }
        } catch (\Throwable $e) {
            error_log(sprintf('Webmention sweep failed for post %d: %s', $id, $e->getMessage()));
        }
    }

    return $processed;
}

/**
 * Queue outbound webmentions for every external link in a post.
 *
 * Idempotent across edits: an existing pending/sent row for the same
 * source+target is left untouched (so receivers are not spammed), while a
 * previously failed or cancelled row is reset to pending for another attempt.
 * Pending rows whose target no longer appears in the post are cancelled, so a
 * scheduled post edited to remove a link before publication does not notify it.
 *
 * The reply target(s) (from a post's `in-reply-to` front matter, space-
 * separated when there is more than one — #583) are each treated as an
 * outbound link even when they do not appear in the body, so every reply
 * parent gets notified. Each is subject to the same external-host filter as
 * body links.
 *
 * All the writes commit together, so a failure part-way queues no target.
 * $claim, when given, is the caller's own write: it runs first inside that
 * transaction and returns whether the caller still owns the work. When it
 * returns false nothing is written, and when a later write fails it rolls back
 * with the rest. A post with nothing to write (no targets, no pending rows to
 * cancel) opens no transaction: $claim alone runs, as a single statement.
 *
 * @param int           $post_id
 * @param string        $source   This post's permalink.
 * @param string        $html     The post's rendered HTML.
 * @param string        $reply_to Optional `in-reply-to` target URL(s), space-separated.
 * @param callable|null $claim    fn(): bool, run first in the transaction (see above).
 * @return int Number of queue rows written: created, reset to pending or cancelled.
 * @throws SQL When a write fails, the transaction did not begin or it ended before the commit.
 * @throws \LogicException When a transaction is already open.
 */
function enqueue_outbound(int $post_id, string $source, string $html, string $reply_to = '', ?callable $claim = null): int
{
    $targets = extract_outbound_links($html);

    foreach (split_reply_targets($reply_to) as $target) {
        if (is_external_http_url($target) && !in_array($target, $targets, true)) {
            $targets[] = $target;
        }
    }

    // A pending row for a link the post no longer has still needs cancelling, so
    // "no targets" alone is not "nothing to write".
    if ($targets === [] && R::count('webmentionoutbox', ' source = ? AND status = ? ', [$source, 'pending']) === 0) {
        if ($claim !== null) {
            $claim();
        }

        return 0;
    }

    return with_write_transaction(function () use ($post_id, $source, $targets, $claim): int {
        if ($claim !== null && !$claim()) {
            return 0;
        }

        $written = 0;

        // Cancel pending rows for links the post no longer contains.
        $stale = R::find('webmentionoutbox', ' source = ? AND status = ? ', [$source, 'pending']);
        foreach ($stale as $row) {
            if (!in_array((string) $row->target, $targets, true)) {
                $row->status = 'cancelled';
                R::store($row);
                $written++;
            }
        }

        foreach ($targets as $target) {
            $row = R::findOne('webmentionoutbox', ' source = ? AND target = ? ', [$source, $target]);
            if ($row) {
                if ($row->status === 'failed' || $row->status === 'cancelled') {
                    $row->status = 'pending';
                    R::store($row);
                    $written++;
                }
                continue;
            }

            $row = R::dispense('webmentionoutbox');
            $row->post_id = $post_id;
            $row->source = $source;
            $row->target = $target;
            $row->status = 'pending';
            $row->attempts = 0;
            $row->created = \Lamb\now();
            $row->processed_at = null;
            R::store($row);
            $written++;
        }

        return $written;
    });
}

/**
 * Clears a post's `webmentions_pending` mark, if it still holds $token.
 *
 * @param int $post_id The post's id.
 * @param int $token   The token the caller's save wrote.
 * @return bool Whether the mark was cleared: false when a later save has replaced the token, or it was already cleared.
 * @throws SQL When the write fails.
 */
function clear_webmentions_pending(int $post_id, int $token): bool
{
    return R::exec('UPDATE post SET webmentions_pending = 0 WHERE id = ? AND webmentions_pending = ?', [$post_id, $token]) === 1;
}

/**
 * Re-queue webmentions for a soft-deleted post so receivers learn it is gone.
 *
 * Per the Webmention spec (sending webmentions for deleted posts), when a post
 * that previously sent webmentions is deleted the sender SHOULD re-send each
 * one; the receiver re-fetches the source, sees the 410/404, and drops the
 * displayed mention. Only already-`sent` rows are re-queued, and they are
 * marked `resend` so process_outbound_row() sends them despite the deleted
 * source instead of cancelling them the way it cancels the never-sent rows of a
 * deleted post (#329).
 *
 * @param int $post_id The soft-deleted post's id.
 * @return int Number of re-sends queued.
 */
function enqueue_deletion_resends(int $post_id): int
{
    $rows = R::find('webmentionoutbox', ' post_id = ? AND status = ? ', [$post_id, 'sent']);
    foreach ($rows as $row) {
        $row->status = 'pending';
        $row->resend = 1;
        $row->processed_at = null;
        R::store($row);
    }

    return count($rows);
}

/**
 * Reconcile a post's deletion re-sends when it is restored, depending on whether
 * /_cron had already drained them. Counterpart to enqueue_deletion_resends().
 *
 * A re-send row carries the `resend` marker. Its status tells us what the
 * receiver currently shows:
 *  - still `pending`: the deletion notification never went out, so the receiver
 *    still displays the mention — revert the row to `sent` and drop the marker
 *    (cancel, no network).
 *  - already `sent`: the deletion notification was delivered and the receiver
 *    removed the mention — re-queue the row (back to `pending`, marker cleared)
 *    so the next /_cron re-sends a normal webmention and the receiver re-fetches
 *    the now-live source and re-displays it.
 *
 * The `resend` marker is filtered in PHP so this works before any row has
 * caused the column to be created.
 *
 * @param int $post_id The restored post's id.
 * @return int Number of re-send rows reconciled (cancelled or re-queued).
 */
function reconcile_resends_on_restore(int $post_id): int
{
    $rows = R::find('webmentionoutbox', ' post_id = ? ', [$post_id]);
    $reconciled = 0;
    foreach ($rows as $row) {
        if (empty($row->resend)) {
            continue;
        }
        if ($row->status === 'sent') {
            // Deletion was delivered; re-publish so the mention reappears.
            $row->status = 'pending';
            $row->resend = 0;
            $row->processed_at = null;
        } else {
            // Deletion never went out; just abandon it.
            $row->status = 'sent';
            $row->resend = 0;
        }
        R::store($row);
        $reconciled++;
    }

    return $reconciled;
}

/**
 * Process queued outbound webmentions: discover each target's endpoint and
 * POST the mention. Intended to be driven by the `/_cron` route.
 *
 * Each row's source post is re-checked before sending: rows for deleted,
 * draft, or missing posts are cancelled, and rows for still-scheduled posts
 * are left pending (untouched, no attempt counted) until publication. This
 * deliberately does not use is_viewable(), which trusts logged-in sessions —
 * a logged-in author hitting /_cron must not leak drafts.
 *
 * `$limit` bounds the rows that *attempt a send*, not the rows looked at. A
 * deferred row stays pending, so it stays at the front of the queue: once
 * `$limit` scheduled posts with external links are queued, they filled the
 * whole window on every run and no webmention was ever sent again — silently,
 * because a deferred row increments no counter and webmention_line() prints
 * nothing when all four are zero. Deferring costs one post load and no network
 * request, so a run steps over deferred rows (paging by how many it has seen)
 * and spends its window on rows that can actually be delivered.
 *
 * OUTBOX_SCAN_LIMIT bounds that stepping, so a queue with a very large backlog
 * of scheduled rows cannot make a single run walk it end to end.
 *
 * Both network operations are injectable for testing:
 *  - $fetcher fn(string $url): ?array{headers: string[], body: string}
 *  - $sender  fn(string $endpoint, string $source, string $target): int (HTTP status)
 *
 * @param callable|null $fetcher
 * @param callable|null $sender
 * @param int           $limit Maximum rows to process per run.
 * @param callable|null $resolver Passed through to {@see is_public_http_url} for the discovered-endpoint SSRF check; injectable for testing.
 * @return array{sent:int, failed:int, skipped:int, cancelled:int}
 */
function process_outbound(?callable $fetcher = null, ?callable $sender = null, int $limit = 20, ?callable $resolver = null): array
{
    $fetcher ??= __NAMESPACE__ . '\\fetch_target';
    $sender ??= __NAMESPACE__ . '\\send_webmention';

    $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'cancelled' => 0];
    $handled  = 0;
    $deferred = 0;

    while ($handled < $limit && $deferred < OUTBOX_SCAN_LIMIT) {
        // `id` breaks ties on `created`: enqueue_for_post() writes every row for
        // one post in the same second, so `created` alone is not a total order
        // and SQLite may return tied rows differently between the pages below —
        // which would let a row be seen twice, or skipped.
        $rows = R::find(
            'webmentionoutbox',
            ' status = ? ORDER BY created ASC, id ASC LIMIT ? OFFSET ? ',
            ['pending', $limit - $handled, $deferred]
        );
        if (count($rows) === 0) {
            break;
        }

        foreach ($rows as $row) {
            $outcome = process_outbound_row($row, $fetcher, $sender, $resolver);
            if ($outcome === null) {
                // Left pending and untouched, so it stays in this result set —
                // the next page has to step over it.
                $deferred++;
                continue;
            }
            $stats[$outcome]++;
            $handled++;
        }
    }

    return $stats;
}

/**
 * Process a single outbox row: re-check its source post, discover the target's
 * endpoint, and POST the mention. Mutates and stores `$row` as a side effect.
 *
 * Returns the stat bucket the row falls into ('cancelled', 'skipped', 'sent' or
 * 'failed'), or null when the row is deferred — its source post is still
 * scheduled, so it is left pending and untouched (no attempt counted, no store)
 * until publication.
 *
 * @param OODBBean      $row
 * @param callable      $fetcher  fn(string $url): ?array{headers: string[], body: string}
 * @param callable      $sender   fn(string $endpoint, string $source, string $target): int
 * @param callable|null $resolver Passed through to {@see is_public_http_url}; injectable for testing.
 * @return 'sent'|'failed'|'skipped'|'cancelled'|null Stat bucket name, or null when the row is deferred.
 */
function process_outbound_row(OODBBean $row, callable $fetcher, callable $sender, ?callable $resolver = null): ?string
{
    $post = R::load('post', (int) $row->post_id);

    if (!empty($row->resend)) {
        // Deletion re-send (#331): notify the target so it re-fetches the now
        // 410/404 source and drops the mention. If the post is alive again
        // (restored before this ran), abandon the re-send rather than falsely
        // report it as deleted.
        if ($post->id && !is_deleted($post)) {
            $row->status = 'sent';
            $row->resend = 0;
            $row->processed_at = \Lamb\now();
            R::store($row);
            return 'cancelled';
        }
    } else {
        if (!$post->id || is_deleted($post) || is_draft($post)) {
            $row->status = 'cancelled';
            $row->processed_at = \Lamb\now();
            R::store($row);
            return 'cancelled';
        }
        if (is_scheduled($post)) {
            return null;
        }
    }

    $row->attempts = (int) $row->attempts + 1;
    $row->processed_at = \Lamb\now();

    $fetched = $fetcher($row->target);
    $endpoint = is_array($fetched)
        ? discover_endpoint($fetched['body'] ?? '', $fetched['headers'] ?? [], $row->target)
        : null;

    // A target may advertise any URL as its endpoint, so this is just as
    // attacker-influenced as the source in verify_and_store(): reject
    // anything that isn't a public, non-internal http(s) destination before
    // POSTing to it (SSRF via a malicious/compromised linked-to page).
    if ($endpoint !== null && !is_public_http_url($endpoint, $resolver)) {
        $endpoint = null;
    }

    if ($endpoint === null) {
        $row->status = 'skipped';
        R::store($row);
        return 'skipped';
    }

    $row->endpoint = $endpoint;
    $code = (int) $sender($endpoint, $row->source, $row->target);
    if ($code >= 200 && $code < 300) {
        $row->status = 'sent';
        $outcome = 'sent';
    } else {
        $row->status = 'failed';
        $outcome = 'failed';
    }
    R::store($row);
    return $outcome;
}

/**
 * Fetch a target page, returning its `Link` headers and body.
 *
 * @param string $url
 * @return array{headers: string[], body: string}|null
 */
function fetch_target(string $url): ?array
{
    $result = fetch_guarded($url, request_options());

    if ($result === null) {
        return null;
    }

    $link_headers = [];
    foreach ($result['headers'] as $header) {
        if (preg_match('/^link:\s*(.*)$/i', $header, $m)) {
            $link_headers[] = trim($m[1]);
        }
    }

    return ['headers' => $link_headers, 'body' => $result['body']];
}

/**
 * POST a webmention to a discovered endpoint and return the HTTP status code.
 *
 * @param string $endpoint
 * @param string $source
 * @param string $target
 * @return int HTTP status code, or 0 on transport failure.
 */
function send_webmention(string $endpoint, string $source, string $target): int
{
    // Every outbound POST goes through fetch_guarded(), which re-validates the
    // destination on every redirect hop — needed here because $endpoint came
    // from the target page's own (attacker-influenced) endpoint discovery.
    $result = fetch_guarded($endpoint, request_options([
        'method'  => 'POST',
        'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        'content' => http_build_query(['source' => $source, 'target' => $target]),
    ]));

    return $result === null ? 0 : $result['status'];
}

/**
 * Registers all of Webmention's hooks, from module.php: its writes inside the post
 * transactions, its /_cron steps, routes, tables, discovery links and UI.
 * Calling it again adds nothing.
 *
 * @return void
 */
function register_hooks(): void
{
    // Inside the post write transactions (Post\fire_write_hook()): a failure rolls the write back.
    Hooks\add_unique('post.saving', __NAMESPACE__ . '\\mark_pending');
    Hooks\add_unique('post.trashing', __NAMESPACE__ . '\\enqueue_deletion_resends');
    Hooks\add_unique('post.restoring', __NAMESPACE__ . '\\reconcile_resends_on_restore');
    Hooks\add_unique('post.published', __NAMESPACE__ . '\\enqueue_for_post');
    // /_cron: queue the posts still marked before the feed crawl (so a crawl that
    // dies cannot hold them back), then send the queue last, after WebSub.
    Hooks\add_unique('cron.fetch', __NAMESPACE__ . '\\cron_enqueue_step', Hooks\DEFAULT_PRIORITY - 5);
    Hooks\add_unique('cron.run', __NAMESPACE__ . '\\cron_send_step', Hooks\DEFAULT_PRIORITY + 10);
    Hooks\add_unique('routes.register', __NAMESPACE__ . '\\register_routes');
    Hooks\add_unique('db.schema', __NAMESPACE__ . '\\add_schema');
    Hooks\add_unique('db.post_indexes', __NAMESPACE__ . '\\add_post_indexes');
    Hooks\add_unique('http.link_headers', __NAMESPACE__ . '\\add_link_header');
    Hooks\add_unique('theme.head', __NAMESPACE__ . '\\print_head_link');
    Hooks\add_unique('theme.part_dirs', __NAMESPACE__ . '\\add_part_dir');
    Hooks\add_unique('theme.after_content', __NAMESPACE__ . '\\print_received_mentions');
    Hooks\add_unique('admin.toolbar_links', __NAMESPACE__ . '\\add_toolbar_link');
}

/**
 * The `http.link_headers` callback.
 *
 * @param list<string> $links The Link header values so far.
 * @return list<string>
 */
function add_link_header(array $links): array
{
    return [...$links, '<' . ROOT_URL . '/webmention>; rel="webmention"'];
}

/**
 * The `theme.head` callback.
 *
 * @return void
 */
function print_head_link(): void
{
    echo '<link rel="webmention" href="' . \Lamb\Theme\escape(ROOT_URL . '/webmention') . '">' . "\n";
}

/**
 * The `theme.part_dirs` callback: the module's templates, `parts/_webmentions.php`
 * and `parts/mentions.php`. A theme overrides either by shipping a part of the
 * same name.
 *
 * @param list<string> $dirs The module template directories so far.
 * @return list<string>
 */
function add_part_dir(array $dirs): array
{
    return [...$dirs, __DIR__ . '/theme'];
}

/**
 * The `theme.after_content` callback: the received-mentions part, which renders
 * only for the logged-in author on a single post.
 *
 * @return void
 */
function print_received_mentions(): void
{
    \Lamb\Theme\part('_webmentions');
}

/**
 * The `admin.toolbar_links` callback: "Mentions (N)" when there are any.
 *
 * @param list<string> $links The toolbar links so far.
 * @return list<string>
 */
function add_toolbar_link(array $links): array
{
    $count = count_webmentions();
    if ($count === 0) {
        return $links;
    }

    return [...$links, '<a href="/mentions">' . \Lamb\Theme\escape("Mentions ($count)") . '</a>'];
}

// The list and the count share this filter, so the toolbar number matches what /mentions shows.
// Only the list is capped, at WEBMENTION_DISPLAY_LIMIT; the count is not.
const MENTION_LISTED = ' verified_at IS NOT NULL AND post_id IN (SELECT id FROM post WHERE ' . \Lamb\SQL_NOT_DELETED . ') ';

/**
 * Responds with the mentions page listing received webmentions across all posts (login required).
 *
 * Newest verified first, bounded to WEBMENTION_DISPLAY_LIMIT. Mentions of a
 * trashed or purged post are left out, so each entry carries its post.
 *
 * @return array{title: string, mentions: list<array{mention: \RedBeanPHP\OODBBean, post: \RedBeanPHP\OODBBean}>}
 */
function respond_mentions(): array
{
    \Lamb\Security\require_login();

    $rows = array_values(R::find(
        'webmention',
        MENTION_LISTED . ' ORDER BY verified_at DESC, id DESC LIMIT ? ',
        [WEBMENTION_DISPLAY_LIMIT]
    ));
    $posts = R::batch('post', array_unique(array_map(static fn($row) => (int) $row->post_id, $rows)));

    $mentions = [];
    foreach ($rows as $row) {
        $mentions[] = ['mention' => $row, 'post' => $posts[(int) $row->post_id]];
    }

    return ['title' => 'Mentions', 'mentions' => $mentions];
}

/**
 * Returns the count of received (inbound) webmentions.
 *
 * Outbound ones live in the separate webmentionoutbox table, so every webmention
 * row is a received one. Counts the rows respond_mentions() lists: verified, and
 * on a post that is neither trashed nor purged.
 *
 * @return int
 */
function count_webmentions(): int
{
    return R::count('webmention', MENTION_LISTED);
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
 * The `routes.register` callback: the public endpoint and the private /mentions page.
 *
 * @return void
 */
function register_routes(): void
{
    \Lamb\Route\register_route('webmention', __NAMESPACE__ . '\\respond_webmention');
    \Lamb\Route\register_private_route('mentions', __NAMESPACE__ . '\\respond_mentions');
}

/**
 * The first /_cron step (`cron.fetch`, before the feed reader): queue webmentions
 * for posts still marked `webmentions_pending`, so the send step below delivers
 * them this run.
 *
 * @param callable(string): void $output Output sink.
 * @return void
 */
function cron_enqueue_step(callable $output): void
{
    $output(\Lamb\Cron\count_line(enqueue_pending_posts(), 'Queued webmentions for %d post(s).'));
}

/**
 * The last /_cron step (`cron.run`, late): send the outbound queue.
 *
 * @param callable(string): void $output Output sink.
 * @return void
 */
function cron_send_step(callable $output): void
{
    $output(webmention_line(process_outbound()));
}

/**
 * The `db.schema` callback: the received and outbound tables, and the post
 * column that marks a save still to be queued.
 *
 * @param array<string, array<string, string>> $schema Unused: return only your own additions.
 * @return array<string, array<string, string>>
 */
function add_schema(array $schema): array
{
    return [
        'post' => ['webmentions_pending' => 'INTEGER'],
        'webmention' => [
            'source' => 'TEXT',
            'target' => 'TEXT',
            'post_id' => 'INTEGER',
            'type' => 'TEXT',
            'author' => 'TEXT',
            'content' => 'TEXT',
            'status' => 'TEXT',
            'created' => 'TEXT',
            'verified_at' => 'TEXT',
        ],
        'webmentionoutbox' => [
            'post_id' => 'INTEGER',
            'source' => 'TEXT',
            'target' => 'TEXT',
            'endpoint' => 'TEXT',
            'status' => 'TEXT',
            'attempts' => 'INTEGER',
            'created' => 'TEXT',
            'processed_at' => 'TEXT',
            'resend' => 'INTEGER',
        ],
    ];
}

/**
 * The `db.post_indexes` callback: enqueue_pending_posts() asks for the marked
 * rows on every /_cron run, and almost every post is unmarked.
 *
 * @param array<string, string> $indexes Unused: return only your own additions.
 * @return array<string, string>
 */
function add_post_indexes(array $indexes): array
{
    return ['idx_post_webmentions_pending' => 'webmentions_pending'];
}
