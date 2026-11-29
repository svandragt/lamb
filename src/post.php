<?php

namespace Lamb\Post;

use Lamb\Hooks;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use RedBeanPHP\RedException\SQL;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

use function Lamb\Http\is_valid_http_url;
use function Lamb\normalize_utf8;
use function Lamb\parse_bean;
use function Lamb\Route\is_reserved_route;
use function Lamb\with_write_transaction;

use const Lamb\HOME_SLUG;

/**
 * Populates and returns an OODBBean instance with the given text and optional feed information.
 *
 * @param string $text The text content to be set in the bean.
 * @param array{id: string, created: ?string, updated: ?string, permalink: ?string}|null $feed_item
 *        An optional feed item's fields (Network\feed_fields() builds them), for
 *        its dates, ID and permalink. Plain data, so core needs no feed library.
 * @param string|null $feed_name An optional feed name to prefix the slug and associate with the bean.
 * @param OODBBean|null $bean An optional existing bean to populate. If null, a new 'post' bean is dispensed.
 * @return OODBBean The populated bean instance.
 * @noinspection CallableParameterUseCaseInTypeContextInspection
 */
function populate_bean(string $text, ?array $feed_item = null, ?string $feed_name = null, ?OODBBean $bean = null): OODBBean
{
    global $config;

    $text = normalize_frontmatter_fence($text);
    $matter = parse_matter($text);

    if ($bean === null) {
        $bean = R::dispense('post');
    }
    $bean->body = $text;
    $bean->slug = $matter['slug'] ?? '';
    // Stamp `created` only when the row is new. A re-sync (feed cron update, or a
    // manual edit) keeps the stored date, so an upstream entry being renamed —
    // which bumps its feed date and trips update_item() — no longer re-dates the
    // post to now and reorders created-sorted listings. `updated` always tracks
    // the current write. Front matter can still override created via apply_scheduling().
    $is_new = empty($bean->id);
    if ($is_new) {
        $bean->created = \Lamb\now();
    }
    $bean->updated = \Lamb\now();
    if ($feed_item) {
        if ($is_new) {
            $bean->created = $feed_item['created'];
        }
        $bean->updated = $feed_item['updated'];
        if ($feed_name) {
            $bean->feeditem_uuid = md5($feed_name . $feed_item['id']);
            $bean->feed_name = $feed_name;
        }
        // A feed item's permalink is attacker-influenced (any feed the site
        // subscribes to can supply it) and is later rendered into an <a href>
        // by Theme\link_source() — reject anything that isn't a well-formed
        // http(s) URL so a `javascript:`/other-scheme permalink can't reach
        // that attribute unescaped for scheme.
        $permalink = (string) $feed_item['permalink'];
        $bean->source_url = is_valid_http_url($permalink) ? $permalink : null;
    }

    // parse_bean() derives draft from the body's front matter, which a feed body
    // never carries, so a re-sync would publish a stored draft. Keep what is stored.
    $stored_draft = $bean->draft;
    parse_bean($bean);
    // Prefix a title-derived feed-item slug with the feed name so same-titled
    // posts from different feeds don't collide. Applied after parse_bean(),
    // whose front-matter loop re-derives the slug from the title and would
    // otherwise clobber the prefix (issue #332). An explicit front-matter slug
    // (pinned by finalize_slug() on first save) is authoritative and must not
    // be prefixed again on cron updates.
    $derived = isset($matter['title']) && $bean->slug === slugify((string) $matter['title']);
    if ($feed_item && $feed_name && $bean->slug && $derived) {
        $bean->slug = slugify("$feed_name-" . $bean->slug);
    }
    $bean->version = POST_VERSION;

    // Applied after parse_bean so frontmatter-driven draft:false cannot
    // inadvertently publish a feed item. A new item is drafted when feeds_draft
    // is enabled; a re-synced one keeps the draft value it had.
    if ($feed_item && !$is_new) {
        $bean->draft = (int) $stored_draft;
    } elseif ($feed_item && filter_var($config['feeds_draft'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
        $bean->draft = 1;
    }

    // The edit form posts the body back, and parse_bean() reads the draft state
    // from its front matter, so a feed draft without the line is published by its
    // first edit (#924).
    if ($feed_item && $bean->draft) {
        $bean->body = set_frontmatter_key($bean->body, 'draft', true);
    }

    return $bean;
}

/**
 * Restores a front-matter fence that iOS "Smart Punctuation" has rewritten.
 *
 * Typing `---` on iOS produces em/en dashes (commonly `—-`), which stops the
 * fence from being recognised as a front-matter delimiter. When the body opens
 * with a dash-only fence line (two or more dash-like characters) and has a
 * matching closing fence line, both are normalised back to a literal `---`. A
 * single dash-like character is never treated as a fence: a lone em/en dash is
 * ordinary punctuation (or a thematic break) far more often than a mangled
 * fence, and a lone hyphen could swallow body content. Dashes anywhere else
 * (post body, em-dash punctuation, signatures) are left untouched, and the
 * surrounding whitespace and line endings are preserved.
 *
 * @param string $body The raw post body.
 * @return string The body with a normalised opening/closing front-matter fence.
 */
function normalize_frontmatter_fence(string $body): string
{
    // Dash-like fence characters: hyphen-minus, en dash (U+2013), em dash (U+2014).
    $pattern = '/\A([-\x{2013}\x{2014}]{2,})([ \t]*\R)(.*?)(\R)([-\x{2013}\x{2014}]{2,})([ \t]*)(\R|\z)/su';
    return preg_replace_callback($pattern, static function (array $m): string {
        return '---' . $m[2] . $m[3] . $m[4] . '---' . $m[6] . $m[7];
    }, $body, 1) ?? $body;
}

/**
 * Splits a body into its leading YAML front-matter block and the remaining
 * content.
 *
 * Front matter is recognised only as a *leading* fenced block: a `---` line at
 * the very start of the body, the YAML up to the next `---` line on its own,
 * and everything after that as content. A `---` anywhere else — a Markdown
 * horizontal rule, a `--- a/file` diff line, or `---` inside a fenced code
 * block — is body and is preserved verbatim. Bodies without a leading fence
 * return an empty YAML string and the body unchanged.
 *
 * @param string $body The raw post body.
 * @return array{0: string, 1: string} The YAML block (without fences) and the content.
 */
function split_frontmatter(string $body): array
{
    if (preg_match('/\A---[ \t]*\R(.*?)\R?---[ \t]*(?:\R|\z)/s', $body, $m)) {
        return [$m[1], substr($body, strlen($m[0]))];
    }

    return ['', $body];
}

/**
 * Parses the YAML of a front-matter block (without its fences).
 *
 * PARSE_DATETIME keeps absolute dates as DateTime objects carrying the author's
 * typed wall-clock time, instead of coercing them to UTC Unix timestamps (which
 * would shift the time by the server's timezone offset).
 *
 * @param string $yaml The YAML between the fences.
 * @return mixed The parsed value, normally an array.
 * @throws ParseException When the YAML is not valid.
 */
function parse_yaml_block(string $yaml): mixed
{
    return Yaml::parse($yaml, Yaml::PARSE_DATETIME);
}

/**
 * Returns the message to show when a body opens with a front-matter block that
 * is not valid YAML, or null when the body has no such block or it parses.
 *
 * parse_matter() reads an invalid block as no front matter, so saving one drops
 * every field in it — including `draft: true`, which publishes the post. Every
 * path that saves text an author wrote calls this first and refuses on a message.
 *
 * @param string $body The raw post body.
 * @return string|null The refusal message, or null when the front matter is fine.
 */
function front_matter_error(string $body): ?string
{
    // The same repairs parse_bean() makes before it reads the block, in its order.
    [$yaml] = split_frontmatter(normalize_frontmatter_fence(normalize_utf8($body)));
    if ($yaml === '') {
        return null;
    }

    try {
        parse_yaml_block($yaml);
    } catch (ParseException $e) {
        return 'Front matter is not valid YAML: ' . $e->getMessage();
    }

    return null;
}

/**
 * Parses a string body for YAML front matter and returns an associative array of the extracted metadata.
 *
 * @param string $body The string containing the content with optional YAML front matter delimited by '---'.
 * @return array<int|string, mixed> An associative array of parsed YAML metadata. Returns an empty array if the YAML is invalid or absent.
 */
function parse_matter(string $body): array
{
    [$yaml] = split_frontmatter($body);
    if ($yaml === '') {
        return [];
    }

    try {
        $matter = parse_yaml_block($yaml);
    } catch (ParseException) {
        // Invalid YAML. The save paths refuse it up front (front_matter_error());
        // what reaches here is a body stored before that check existed.
        return [];
    }

    // There is no matter.
    if (!is_array($matter)) {
        return [];
    }

    $matter = normalize_matter_keys($matter);
    $matter = normalize_matter_values($matter);

    // normalize_matter_values() has already made both of these a string when
    // present; the casts keep the static analyser's `mixed` narrowing happy.
    if (isset($matter['slug'])) {
        $matter['slug'] = sanitize_explicit_slug((string) $matter['slug']);
    }

    if (isset($matter['title']) && !isset($matter['slug'])) {
        $matter['slug'] = slugify((string) $matter['title']);
    }

    return $matter;
}

/**
 * The front-matter keys the rest of the codebase reads as plain text.
 *
 * These are the values normalize_matter_values() coerces to a string (or drops
 * as absent). Keys outside this list — `created`, `draft` — carry their own
 * type handling downstream and are left as YAML parsed them. `in-reply-to` is
 * also outside it: unlike every other text key it may legitimately be a list
 * (mf2 `u-in-reply-to` repeats, RFC 4685 allows several `thr:in-reply-to`
 * elements — #583), and coercing it here would collapse that list to its
 * first entry before \Lamb\normalize_in_reply_to() gets a chance to keep
 * every target via matter_url_list().
 */
const MATTER_TEXT_KEYS = ['title', 'slug', 'summary', 'description', 'syndicated-to'];

/**
 * Coerces a front-matter value to the string its readers assume, or null when
 * it has no faithful textual form.
 *
 * YAML is a typed format and the author picks the type by how they write the
 * line: `title: [a, b]` is a list, `title: 2024-01-02` is a date object (front
 * matter is parsed with PARSE_DATETIME), `title: yes` is a boolean. Everything
 * downstream — slugify(), the `(string)` casts in apply_frontmatter(), the
 * `?string` parameters in the Micropub adapter — expects a string, and PHP 8
 * turns that mismatch into a fatal rather than a warning, so one mistyped line
 * took down the whole save. Where it did not, an array cast to the literal
 * string "Array" and was stored as the post's title or slug.
 *
 * The coercion:
 *  - strings, integers and floats become their textual form;
 *  - a list collapses to its first entry, so `title: [a, b]` reads as `a`
 *    (see matter_url_list() for the counterpart that keeps every entry);
 *  - dates are formatted back to the wall-clock text the author typed;
 *  - a map, a nested list, a boolean or null have no faithful text (neither
 *    "1" nor "true" is what `title: yes` meant), so they are reported as
 *    absent and the caller's own fallback applies.
 *
 * @param mixed $value The raw front-matter value.
 * @return string|null The value as text, or null when it has none.
 */
function matter_string(mixed $value): ?string
{
    if (is_array($value)) {
        // One level only: the first entry of a list of lists is still not text.
        $value = array_is_list($value) ? ($value[0] ?? null) : null;
    }
    if (is_string($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    if ($value instanceof \DateTimeInterface) {
        // A bare `2024-01-02` parses to midnight; render it back without the
        // time the author never typed.
        return $value->format($value->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i:s');
    }

    return null;
}

/**
 * Coerces a front-matter value to every one of its distinct textual entries,
 * the list-preserving counterpart to matter_string().
 *
 * Where matter_string() collapses a YAML list to its first entry, this keeps
 * them all: `in-reply-to: [a, b]` yields both targets instead of silently
 * dropping the second (#583 — mf2 `u-in-reply-to` may repeat, RFC 4685 allows
 * several `thr:in-reply-to` elements, and a Micropub client legitimately sends
 * an array of targets). A scalar value is treated as a one-element list,
 * matching matter_string()'s handling of that shape.
 *
 * Each list entry is coerced through matter_string()'s own scalar rules, so a
 * date entry is formatted the same way a scalar date would be; a nested list
 * or map entry has no single textual form and is skipped rather than aborting
 * the whole value. Duplicate entries (after trimming) are removed, and an
 * absent or entirely non-textual value returns [] rather than [''].
 *
 * @param mixed $value The raw front-matter value.
 * @return list<string> The value's distinct textual entries, in order.
 */
function matter_url_list(mixed $value): array
{
    if (is_array($value) && !array_is_list($value)) {
        // A map has no textual form, matching matter_string()'s handling.
        return [];
    }
    $items = is_array($value) ? $value : [$value];

    $entries = [];
    foreach ($items as $item) {
        if (is_array($item)) {
            // A nested list/map entry carries no single URL; skip rather than
            // guess at one of its values.
            continue;
        }
        $text = matter_string($item);
        if ($text === null) {
            continue;
        }
        $text = trim($text);
        if ($text === '' || in_array($text, $entries, true)) {
            continue;
        }
        $entries[] = $text;
    }

    return $entries;
}

/**
 * Splits a space-separated multi-target column value into its individual
 * targets.
 *
 * `in_reply_to` and `syndicated_to` both store one or more targets as a
 * space-separated string in a single column (see Theme\syndication_links()):
 * a URL never contains a literal space, so joining with one and splitting on
 * runs of whitespace round-trips losslessly. Every consumer of a possibly
 * multi-target `in_reply_to` — the reply-context markup, both feed renderers,
 * the outbound webmention queue, and the Micropub source query — goes through
 * this rather than repeating the split.
 *
 * @param string $raw The raw column value.
 * @return list<string> The individual targets, in order, with no empty entries.
 */
function split_reply_targets(string $raw): array
{
    $raw = trim($raw);

    return $raw === '' ? [] : (preg_split('/\s+/', $raw) ?: []);
}

/**
 * Normalises the textual front-matter values to strings before they are matched.
 *
 * The companion to normalize_matter_keys(): that one canonicalises how a key is
 * spelled, this one canonicalises what its value is. Running both inside
 * parse_matter() makes it the single place the rest of the codebase has to
 * trust — every consumer of MATTER_TEXT_KEYS gets a string or nothing, and a
 * key whose value has no textual form is removed so `isset()` reports it as
 * absent rather than handing on an array.
 *
 * @param array<int|string, mixed> $matter The parsed front matter.
 * @return array<int|string, mixed> The front matter with textual values coerced.
 */
function normalize_matter_values(array $matter): array
{
    foreach (MATTER_TEXT_KEYS as $key) {
        if (!array_key_exists($key, $matter)) {
            continue;
        }
        $text = matter_string($matter[$key]);
        if ($text === null) {
            unset($matter[$key]);
            continue;
        }
        $matter[$key] = $text;
    }

    return $matter;
}

/**
 * Reduces an explicit front-matter `slug:` value to the single URL path
 * segment a post is served under.
 *
 * An explicit slug (unlike a title-derived one, which goes through slugify())
 * is stored close to verbatim, and two things then read it as a path:
 *
 * - It feeds an automatic redirect's `to_url` on a subsequent slug change
 *   (`'/' . $slug`, in redirect_edited()). A slug beginning with `/` (or `\`,
 *   which some browsers normalise to `/` in a URL) would make that
 *   concatenation a protocol-relative `//host/...` (or `/\host/...`) URL — an
 *   open redirect off the site. Hence the leading separators go first.
 * - permalink() serves the post at `/<slug>`, and the router matches a post
 *   against the request's *first* path segment. A slug with a separator inside
 *   it (`archive/2024`) therefore names a URL that can never route back to the
 *   post: it saves, every link on the site points at it, and it 404s. The
 *   remaining separators become hyphens so the stored slug is the URL the post
 *   actually answers on.
 *
 * Sanitised rather than rejected outright so a post with a stray slash in its
 * slug still saves.
 *
 * @param string $slug
 * @return string
 */
function sanitize_explicit_slug(string $slug): string
{
    return str_replace(['/', '\\'], '-', ltrim($slug, "/\\"));
}

/**
 * Normalises front-matter keys to a canonical form before they are matched.
 *
 * String keys are lower-cased and underscores are converted to dashes, so
 * `Title`, `TITLE`, `in_reply_to` and `In-Reply-To` all collapse onto the
 * canonical `title` / `in-reply-to` keys the rest of the codebase matches on.
 * This smooths over mobile keyboards that auto-capitalise the first letter of a
 * line and over the underscore/dash spelling ambiguity. Non-string keys (YAML
 * sequence indices) are left untouched. When two source keys normalise to the
 * same canonical key, the later one wins.
 *
 * @param array<int|string, mixed> $matter The parsed front matter.
 * @return array<int|string, mixed> The front matter with canonicalised keys.
 */
function normalize_matter_keys(array $matter): array
{
    $normalized = [];
    foreach ($matter as $key => $value) {
        if (is_string($key)) {
            $key = str_replace('_', '-', strtolower($key));
        }
        $normalized[$key] = $value;
    }

    return $normalized;
}

/**
 * Consumes a leading ATX heading as the post title.
 *
 * When a body has no front-matter `title` but its content opens with an ATX
 * heading (the Markdown document-title convention), that line is removed from
 * the content and its text written into the body's front matter as `title:`
 * via inject_title_matter() (which creates a front-matter block when the body
 * has none, or inserts the title into an existing block). The derived slug then
 * flows through the normal parse_matter()/finalize_slug() path, so slug pinning
 * and collision handling need no special casing.
 *
 * Any leading heading level is recognised (`#` through `######`): the level the
 * author types for the title is immaterial, the first heading is the title. A
 * heading that is not the first content is left in place. Idempotent — once the
 * title is in front matter, a second call is a no-op.
 *
 * @param string $body The raw post body.
 * @return string The body with a leading heading promoted to the title, or the
 *                body unchanged when no leading heading is present.
 */
function consume_leading_heading(string $body): string
{
    if (isset(parse_matter($body)['title'])) {
        return $body;
    }

    [, $content] = split_frontmatter($body);
    if (!preg_match('/\A\s*#{1,6}[ \t]+(.+?)[ \t]*(?:\R|\z)/', $content, $m)) {
        return $body;
    }

    $title = $m[1];
    $prefix = substr($body, 0, strlen($body) - strlen($content));
    $remaining = ltrim(substr($content, strlen($m[0])), "\r\n");

    return inject_title_matter($prefix . $remaining, $title);
}

/**
 * Writes a title into a body's YAML front matter, creating the front matter
 * block when the body has none.
 *
 * Used when upgrading legacy posts (e.g. old feed items) whose title lives
 * only on the title column: parse_bean() clears titles absent from front
 * matter, so the stored title is migrated into the body before re-parsing.
 * The result matches the format modern feed ingestion writes.
 *
 * An existing block is recognised by the same fence split_frontmatter() reads,
 * not by a literal `---\n`: a browser normalises a <textarea> to CRLF on
 * submit, so every body saved from the edit form arrives with `---\r\n`
 * fences. Matching only the LF spelling took those bodies down the
 * create-a-block branch and prepended a *second* front-matter block — the
 * author's real one (with its `draft:`, `slug:` and `created:` lines) became
 * body text, so parse_bean() saw no `draft` key and published the post.
 * The block's own line ending is reused for the inserted line.
 *
 * @param string $body The post body, with or without existing front matter.
 * @param string $title The title to write into the front matter.
 * @return string The body with the title present in its front matter.
 */
function inject_title_matter(string $body, string $title): string
{
    $title_line = rtrim(Yaml::dump(['title' => $title]), "\n");
    // has_frontmatter(), not a non-empty YAML block: `---\n---\n` is an empty
    // block, and adding a second one above it is the bug this guards against.
    if (has_frontmatter($body) && preg_match('/\A---[ \t]*(\R)/', $body, $m) === 1) {
        return $m[0] . $title_line . $m[1] . substr($body, strlen($m[0]));
    }

    return "---\n" . $title_line . "\n---\n\n" . $body;
}

/**
 * Whether the body opens with a complete front-matter block.
 *
 * split_frontmatter() cannot answer this on its own: it reports an empty YAML
 * string both for a body with no block at all and for one whose block is empty
 * (`---\n---\n`). The content it returns is the discriminator — it is the body
 * itself only when nothing was split off.
 *
 * @param string $body The raw post body.
 */
function has_frontmatter(string $body): bool
{
    return split_frontmatter($body)[1] !== $body;
}

function slugify(string $text): string
{
    return strtolower(preg_replace('/\W+/m', "-", $text) ?? $text);
}

/**
 * Renders a body from a `key => value` front-matter map plus content.
 *
 * Each pair becomes a `key: value` line inside a leading `---` fence; an empty
 * map returns the content verbatim (no fence). Key order is preserved. This is
 * the single place that assembles a fresh front-matter block from scratch
 * (used by Micropub create/update).
 *
 * @param array<string, string|bool|list<string>> $matter Ordered front-matter key/value pairs.
 *        A list value (e.g. a multi-target `in-reply-to`, #583) dumps as a YAML list.
 * @param string $content The post content to place after the fence.
 * @return string The assembled body.
 */
function build_matter(array $matter, string $content): string
{
    if ($matter === []) {
        return $content;
    }

    // Yaml::dump() rather than "$key: $value": the values come from Micropub
    // request properties, and an unescaped newline in one (a `name` of
    // "Title\nid: 1") injected extra front-matter keys, which apply_frontmatter()
    // then applied to the bean. It also fixes the mirror-image bug — a title
    // containing a colon produced invalid YAML, so parse_matter() returned
    // nothing and the title was silently dropped.
    return "---\n" . Yaml::dump($matter) . "---\n$content";
}

/**
 * Sets a single key in a body's leading YAML front-matter block, without
 * creating a block and without churning an unchanged save.
 *
 * A thin no-churn/no-create wrapper over set_frontmatter_key(), which is the one
 * engine that mutates a block (splitting and rebuilding through the YAML writer).
 * set_matter() adds two guarantees the every-save callers (persist_slug(),
 * persist_resolved_created()) rely on and that the engine deliberately does not
 * make:
 *
 * - A body with no leading front-matter block is returned unchanged, rather than
 *   gaining one. set_frontmatter_key() would add a block; a status update or a
 *   feed item without front matter must not sprout a `slug:`/`created:` fence.
 * - When the key's line already holds this value, the body is returned
 *   byte-for-byte — including its CRLF line endings. A browser submits a
 *   <textarea> with CRLF, so most bodies reaching here carry them; the `\r` must
 *   not make an unchanged value differ and re-store the post on every save.
 *
 * The value only reaches set_frontmatter_key() when it actually changes, so the
 * engine's rebuild (which quotes anything YAML needs, and cannot leave a stale
 * list behind under a scalar) happens once per real change, never as cosmetic
 * churn. finalize_slug() reaches this by pinning an id-suffixed slug that
 * collides or names a reserved route; apply_scheduling() by pinning a resolved
 * `created` date.
 *
 * @param string $body The raw post body.
 * @param string $key The front-matter key to set.
 * @param string $value The value to write.
 * @param bool $append When true, the key is appended if absent (otherwise the
 *                     body is returned unchanged when the key is missing).
 * @return string The body with the front-matter key set.
 */
function set_matter(string $body, string $key, string $value, bool $append = true): string
{
    // Only touch a front-matter block at the very start of the body.
    [$yaml] = split_frontmatter($body);
    if ($yaml === '') {
        return $body;
    }

    // Read-only probe for the key's column-zero line, in either spelling
    // (parse_matter() folds hyphen/underscore together). This decides no-churn
    // and, for $append === false, whether the key is present — matching the
    // engine's own column-zero, quote-trimming view of the value so an unchanged
    // save returns the body verbatim.
    $pattern = '/^' . str_replace('\-', '[-_]', preg_quote($key, '/')) . '[ \t]*:[ \t]*(.*?)[ \t]*\r?$/mi';
    if (preg_match($pattern, $yaml, $m) === 1) {
        if (trim($m[1], " \t'\"") === $value) {
            return $body;
        }
    } elseif (!$append) {
        return $body;
    }

    return set_frontmatter_key($body, $key, $value);
}

/**
 * Sets (or clears) a single key in a body's leading YAML front-matter block.
 *
 * Surgical on purpose: every other front-matter key — including ones this
 * codebase does not recognise — is carried over verbatim, because the Micropub
 * update path that calls this must not silently drop a hand-written `slug:` or
 * `draft:` while changing one value. A body with no front matter gains a block;
 * a block left with nothing but this key loses its fence again.
 *
 * Both the hyphen and underscore spellings of the key are removed before the
 * new value is appended (parse_matter() normalises them onto one key, so two
 * lines would race for it), and the value is dumped through the YAML writer
 * rather than interpolated, so a newline in it cannot inject further keys.
 *
 * Unlike set_matter(), which rewrites a value in place, this replaces the key
 * outright — so it can also remove one, and cannot leave a stale YAML list
 * behind under a key whose new value is a scalar.
 *
 * $value may be a list of strings as well as a single string, so a key that
 * legitimately repeats (`in-reply-to`, #583) can be written with several
 * targets. A list of zero or one entries is treated exactly like the scalar
 * case (removes the key, or writes a plain `key: value` line) so every
 * existing single-target caller is unaffected; two or more entries are
 * written as a YAML list, the same shape parse_matter() already accepts.
 *
 * A bool is dumped as a YAML bool (`draft: true`); as a string it would be quoted
 * (`draft: 'true'`).
 *
 * @param string $body The raw post body.
 * @param string $key The front-matter key to set, in its hyphenated spelling.
 * @param string|bool|list<string> $value The value(s) to write, or '' / [] to remove the key.
 * @return string The body with its front-matter key set.
 */
function set_frontmatter_key(string $body, string $key, string|bool|array $value): string
{
    $body = normalize_frontmatter_fence($body);

    if (is_array($value)) {
        $value = array_values(array_unique(array_filter(
            array_map('trim', $value),
            static fn(string $entry): bool => $entry !== ''
        )));
        // A single entry (or none) is the scalar case: writing it as a
        // one-element list would change the on-disk shape of every existing
        // single-target caller for no behavioural difference.
        if (count($value) <= 1) {
            $value = $value[0] ?? '';
        }
    } elseif (is_string($value)) {
        $value = trim($value);
    }
    // The array branch above always collapses to a string when 0 or 1 entries
    // survive filtering, so $value here is a string, a bool or a non-empty list.
    $is_empty = $value === '';
    [$yaml, $content] = split_frontmatter($body);

    if ($yaml === '') {
        return $is_empty ? $body : build_matter([$key => $value], $body);
    }

    // Matches whichever spelling the author used, the way normalize_matter_keys()
    // folds them together.
    $pattern = '/^' . str_replace('\-', '[-_]', preg_quote($key, '/')) . '[ \t]*:/i';

    $kept = [];
    $dropping = false;
    foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
        // Anchored to column zero: an indented key belongs to whatever block
        // encloses it, and claiming it here took that block's remaining lines
        // with it as "continuations" of a key that was never ours.
        if (preg_match($pattern, $line) === 1) {
            $dropping = true;
            continue;
        }
        // An indented line after the key is its YAML list/continuation: dropping
        // the key but keeping `  - https://…` leaves the block unparseable.
        if ($dropping && preg_match('/^[ \t]+\S/', $line) === 1) {
            continue;
        }
        $dropping = false;
        $kept[] = $line;
    }

    $new_yaml = rtrim(implode("\n", $kept), "\n");
    if (!$is_empty) {
        $new_yaml = ($new_yaml === '' ? '' : $new_yaml . "\n") . trim(Yaml::dump([$key => $value]));
    }

    if (trim($new_yaml) === '') {
        return $content;
    }

    return "---\n" . $new_yaml . "\n---\n" . $content;
}

/**
 * Sets (or clears) the reply target(s) in a body's leading YAML front-matter block.
 *
 * @param string $body The raw post body.
 * @param string|list<string> $value The reply target URL(s), or '' / [] to remove them.
 * @return string The body with its front-matter reply target(s) set.
 */
function set_reply_to(string $body, string|array $value): string
{
    return set_frontmatter_key($body, 'in-reply-to', $value);
}

/**
 * Rewrites the `slug` value inside a body's leading YAML front-matter block to
 * the given actual slug, leaving all other front matter intact.
 *
 * This keeps the front matter in sync with the slug the post is actually
 * served under after adjustments (feed-name prefix, reserved-route or
 * duplicate suffix), so a later re-parse derives the same slug instead of the
 * original colliding one. An existing `slug:` line is updated in place; when
 * the block has none (slug derived from the title) an explicit line is
 * appended. Bodies without a front-matter block, or whose slug already equals
 * the actual value, are returned unchanged (no cosmetic churn).
 *
 * @param string $body The raw post body.
 * @param string $slug The slug the post is actually served under.
 * @return string The body with its front-matter `slug` pinned.
 */
function persist_slug(string $body, string $slug): string
{
    return set_matter($body, 'slug', $slug);
}

/**
 * Finalises a stored post's slug: guarantees it is unique and not a reserved
 * route, and pins the result into the body's front matter.
 *
 * Duplicate and reserved slugs get the post's id appended (matching the
 * existing reserved-route convention), so two posts can never be served under
 * the same slug. The final slug is persisted into the front matter via
 * persist_slug() whenever it differs from what a re-parse would derive, so the
 * adjustment survives later edits and cron updates. Must be called after the
 * first R::store() (the id is part of the suffix); the caller re-stores when
 * this returns true.
 *
 * @param OODBBean $bean A stored post bean.
 * @return bool True when the slug or body changed and the bean needs re-storing.
 */
function finalize_slug(OODBBean $bean): bool
{
    $slug = (string) $bean->slug;
    if ($slug === '') {
        return false;
    }

    // `home` is the one reserved name that means a page: the post slugged `home`
    // is shown at the root, so it keeps its slug.
    if ($slug !== HOME_SLUG && is_reserved_route($slug)) {
        $slug .= '-' . $bean->id;
    }
    while (R::findOne('post', ' slug = ? AND id != ? ', [$slug, $bean->id])) {
        $slug .= '-' . $bean->id;
    }

    $body = (string) $bean->body;
    $matter = parse_matter($body);
    if (($matter['slug'] ?? '') !== $slug) {
        $body = persist_slug($body, $slug);
    }

    $changed = $slug !== (string) $bean->slug || $body !== (string) $bean->body;
    $bean->slug = $slug;
    $bean->body = $body;

    return $changed;
}

/**
 * Registers a subscriber for a post-lifecycle event.
 *
 * Events are emitted by save(): `post.created`, `post.updated`, `post.published`
 * (and, as more write sites convert, `post.deleted` and `post.restored`). A
 * subscriber is called with the stored bean. A thin wrapper over the hook API
 * (src/hooks.php), so modules can subscribe with Hooks\add_action() directly.
 *
 * @param string   $event      The event name to subscribe to.
 * @param callable $subscriber fn(OODBBean $bean): void.
 * @return void
 */
function on(string $event, callable $subscriber): void
{
    Hooks\add_action($event, $subscriber);
}

/**
 * Calls every subscriber registered for an event, in hook order.
 *
 * Events follow a committed write, so a subscriber that throws (a locked
 * database while /_cron holds it, or a bug in a module) is logged and the
 * remaining subscribers still run. Failing the request instead would report a
 * saved post as failed, and a Micropub client would retry and post it twice.
 *
 * @param string   $event The event name to emit.
 * @param OODBBean $bean  The stored post bean to hand each subscriber.
 * @return void
 */
function emit(string $event, OODBBean $bean): void
{
    Hooks\do_action_safely($event, $bean);
}

/**
 * Runs an in-transaction write hook (`post.saving`, `post.trashing`,
 * `post.restoring`). A callback that throws aborts the write: anything other
 * than a database error is logged and rethrown as one, so every caller's
 * failed-write handling (a flash message, Micropub's server_error) applies.
 *
 * @param string $hook    The hook name.
 * @param mixed  ...$args Passed to each callback.
 * @return void
 * @throws SQL When a callback fails.
 */
function fire_write_hook(string $hook, mixed ...$args): void
{
    try {
        \Lamb\Hooks\do_action($hook, ...$args);
    } catch (SQL $e) {
        throw $e;
    } catch (\Throwable $e) {
        \Lamb\Hooks\log_failure($hook, $e);
        throw new SQL(sprintf('%s callback failed: %s', $hook, $e->getMessage()), 0, $e);
    }
}

/**
 * Clears every `post.*` hook: the after-commit events and the in-transaction
 * write hooks (`post.saving`, `post.trashing`, `post.restoring`). For test
 * isolation between cases that each register their own subscribers; production
 * wiring runs once per request.
 *
 * @return void
 */
function reset_subscribers(): void
{
    foreach (array_keys(Hooks\registry()) as $hook) {
        if (str_starts_with($hook, 'post.')) {
            Hooks\reset($hook);
        }
    }
}

/**
 * Wires the subscribers every request needs at the seam.
 *
 * Publication is an event: notify-requested saves emit `post.published`, and the
 * notification subsystems subscribe to it rather than each re-deriving
 * "published" from a different signal (WebSub subscribes from its module). Each callee self-filters ineligible posts
 * (drafts, feed items, future-dated), so subscribing them unconditionally is
 * safe. Called once from the request bootstrap (src/index.php).
 *
 * @return void
 */
function register_default_subscribers(): void
{
    \Lamb\Hooks\add_unique('post.saving', '\Lamb\Webmention\mark_pending');
    \Lamb\Hooks\add_unique('post.published', '\Lamb\Webmention\enqueue_for_post');
    \Lamb\Hooks\add_unique('post.trashing', '\Lamb\Webmention\enqueue_deletion_resends');
    \Lamb\Hooks\add_unique('post.restoring', '\Lamb\Webmention\reconcile_resends_on_restore');
}

/**
 * The single funnel every post write goes through.
 *
 * Stores the bean and emits the lifecycle events that used to be a convention
 * spread across the write sites: `post.created` for a new row or `post.updated`
 * for an existing one, and `post.published` when the caller asks for
 * notification (register_default_subscribers() queues webmentions; the websub
 * module pings the hubs). Moving notification onto the
 * funnel's success path makes #685's "never notify a failed write" fix
 * structural rather than a per-site habit.
 *
 * The context flags carry the behaviours each site used to express by omitting a
 * call:
 *  - `finalize_slug` — reserve/suffix a colliding or reserved slug and pin it
 *    into the front matter (the step every create path runs after its first store).
 *  - `notify` — emit `post.published` after a successful store. The context is
 *    also passed to `post.saving`, where Webmention\mark_pending() writes, for a
 *    post that sends webmentions (not a draft or a feed item), a random token to
 *    the row's `webmentions_pending` column in the same transaction. The webmention
 *    subscriber clears it after queueing, only while the row still holds the
 *    token; a failed queueing leaves it set for /_cron to retry
 *    (Webmention\enqueue_pending_posts()).
 *  - `lock_if_feed_sourced` — mark a feed-sourced post author-owned so later
 *    crawls leave it alone (the edit form's lock_if_feed_sourced()).
 *  - `redirect_on_slug_change` / `old_slug` — when the bean's slug ends up
 *    different from `old_slug`, record a 301 from `old_slug` to the new one
 *    (the edit form's store_slug_change_redirect() call). The funnel has no
 *    pre-edit slug of its own, so the caller passes it in.
 *  - `extra_writes` — a callable that receives the stored bean and makes writes
 *    that belong to the save (an importer's legacy-URL redirects), inside the
 *    same transaction.
 *
 * The stores, the content mark, the slug-change redirect and the extra writes run in one
 * transaction, so a failed second store rolls the first back instead of leaving
 * a row behind for a resubmit to duplicate (#970). The rollback does not catch
 * the failure: each call site flashes its own message and decides what to do, so
 * the RedException\SQL propagates. The bean comes back with the properties it
 * had before the call (a new one without the id the failed save gave it), ready
 * to be saved again. The events run after the commit.
 *
 * @param OODBBean $bean A populated post bean.
 * @param array{finalize_slug?: bool, notify?: bool, lock_if_feed_sourced?: bool, redirect_on_slug_change?: bool, old_slug?: string, extra_writes?: ?callable(OODBBean): void} $context
 * @return void
 * @throws SQL When a write in the transaction fails, the transaction did not begin or it ended before the commit.
 * @throws \LogicException When a transaction is already open.
 */
function save(OODBBean $bean, array $context = []): void
{
    $context += [
        'finalize_slug'           => false,
        'notify'                  => false,
        'lock_if_feed_sourced'    => false,
        'redirect_on_slug_change' => false,
        'old_slug'                => '',
        'extra_writes'            => null,
    ];

    $is_new = empty($bean->id);
    $before = $bean->export();

    // Before the store: feed_locked is a column on the row being written.
    if ($context['lock_if_feed_sourced'] && !empty($bean->feeditem_uuid)) {
        $bean->feed_locked = 1;
    }

    try {
        with_write_transaction(function () use ($bean, $context): void {
            // Inside the transaction, before the store and not fired safely: a
            // callback sets fields written with the row (Webmention's pending
            // token), and one that throws rolls the whole save back.
            fire_write_hook('post.saving', $bean, $context);
            R::store($bean);
            // finalize_slug() needs the minted id for any dedup suffix, so it runs after
            // the first store and re-stores only when it changed the slug or body.
            if ($context['finalize_slug'] && finalize_slug($bean)) {
                R::store($bean);
            }

            // A saved post changes the content, so move the content mark (#669).
            \Lamb\Response\bump_content_timestamp();

            // Inside the transaction (#685): a failed store must never leave a 301
            // pointing at content that was never saved, nor a save without its 301.
            if ($context['redirect_on_slug_change'] && $context['old_slug'] !== '' && $context['old_slug'] !== $bean->slug) {
                \Lamb\Response\store_slug_change_redirect((string) $context['old_slug'], (string) $bean->slug);
            }

            if ($context['extra_writes'] !== null) {
                ($context['extra_writes'])($bean);
            }
        });
    } catch (\Throwable $e) {
        // The rollback restored the row, not the bean: put back what save() changed
        // (feed_locked, the finalised slug and body, a new bean's minted id, which
        // makes a retry insert instead of updating nothing).
        foreach (array_keys(array_diff_key($bean->export(), $before)) as $name) {
            unset($bean->$name);
        }
        $bean->import($before);
        throw $e;
    }

    // After the commit: a failing subscriber must not make a stored post report a
    // failed save (emit() logs it).
    emit($is_new ? 'post.created' : 'post.updated', $bean);
    if ($context['notify']) {
        emit('post.published', $bean);
    }
}

/**
 * Matches a line that could carry a task-list marker: optional blockquote
 * markers, an optional bullet or ordered list marker, then `[ ]`/`[x]`/`[X]`
 * followed by whitespace and a non-empty label.
 *
 * Whether such a marker actually renders as a checkbox depends on the block it
 * lands in, which only the renderer knows — see toggle_rendered_checkbox().
 *
 * Capture 2 is the state character, so its byte offset locates the single
 * character a toggle rewrites.
 */
const TASK_MARKER_PATTERN = '/^([ \t]*(?:>[ \t]?)*[ \t]*(?:(?:[-*+]|\d{1,9}[.)])[ \t]+)?\[)([ xX])(\][ \t]+\S)/';

/**
 * Every byte offset in $body that could be the state character of a rendered
 * checkbox — a deliberately permissive superset.
 *
 * This is only a candidate list, not an answer: which markers actually become
 * checkboxes is decided by Parsedown's block structure, and that is not
 * something a line scanner can be trusted to reproduce. So this scan skips
 * front matter (never rendered) and otherwise matches every task marker it
 * sees, leaving toggle_rendered_checkbox() to identify the real one by asking
 * the renderer.
 *
 * @param string $body The raw post body (front matter included).
 * @return list<int> Byte offsets of each candidate marker's state character.
 */
function candidate_marker_offsets(string $body): array
{
    [, $content] = split_frontmatter($body);
    $position = strlen($body) - strlen($content);

    $offsets = [];
    foreach (preg_split('/(\R)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $piece) {
        if ($index % 2 === 0 && preg_match(TASK_MARKER_PATTERN, $piece, $m, PREG_OFFSET_CAPTURE) === 1) {
            $offsets[] = $position + (int) $m[2][1];
        }
        $position += strlen($piece);
    }

    return $offsets;
}

/**
 * The checked state of every task checkbox the renderer emits for a body, in
 * the order the toggle endpoint's `data-checkbox-index` counts them.
 *
 * The renderer is the authority on which markers become checkboxes, so this is
 * what toggle_rendered_checkbox() resolves a `data-checkbox-index` against.
 *
 * @param string $body The raw post body (front matter included).
 * @return list<bool> True for each checked box, in document order.
 */
function rendered_checkbox_states(string $body): array
{
    [, $content] = split_frontmatter($body);
    $parser = new \Lamb\LambDown();
    $parser->setSafeMode(true);
    $parser->text(trim($content));

    return $parser->renderedCheckboxStates();
}

/**
 * Rewrites the source marker behind the Nth *rendered* checkbox.
 *
 * The toggle endpoint addresses a checkbox by its rendered position
 * (`data-checkbox-index`, numbered in document order by LambDown::text()), so
 * the marker to rewrite is the one whose flip moves that box and no other. That
 * is a property of the renderer, not of the source text: `    - [ ] x` on the
 * first line is a checkbox (render_body() trims the body, so the indent is
 * gone), the same line inside a list item is a code block, and a scanner that
 * guesses either way flips somebody else's box — or, when the requested state
 * already holds, silently rewrites a `[ ]` inside a code block.
 *
 * So the renderer decides. Each candidate marker is rewritten in turn and the
 * result re-rendered; the marker that produces exactly the requested change,
 * with every other box untouched, is the right one. At most one candidate can
 * satisfy that, because only the marker behind box $index can move it.
 *
 * @param string $body    The raw post body (front matter included).
 * @param int    $index   Zero-based index of the rendered checkbox to toggle.
 * @param bool   $checked True to check the box, false to uncheck it.
 * @return string|null The body with that box toggled, or null when $index names
 *                     no rendered checkbox or no marker accounts for it.
 */
function toggle_rendered_checkbox(string $body, int $index, bool $checked): ?string
{
    if ($index < 0) {
        return null;
    }

    $before = rendered_checkbox_states($body);
    if (!isset($before[$index])) {
        return null;
    }
    // Already in the requested state: nothing to rewrite. Skipping the search
    // matters, because with no state change to look for every candidate would
    // satisfy the check — including one inside a code block.
    if ($before[$index] === $checked) {
        return $body;
    }

    $expected = $before;
    $expected[$index] = $checked;

    foreach (candidate_marker_offsets($body) as $offset) {
        $candidate = substr_replace($body, $checked ? 'x' : ' ', $offset, 1);
        if (rendered_checkbox_states($candidate) === $expected) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Returns a broad SQL prefilter for posts whose body contains the given tag.
 *
 * The SQL is deliberately permissive (it also matches longer tags that share
 * this prefix, e.g. `#tildes` for `til`); callers must refine the result set
 * with body_has_tag() so the match honours the same delimiter rules as the
 * inline tag renderer (Lamb\parse_tags).
 *
 * @param string $tag The tag to match.
 * @return array{sql: string, params: array<int, string>}
 */
function get_tag_search_conditions(string $tag): array
{
    return [
        'sql'    => "body LIKE ? ESCAPE '\\'",
        'params' => ['%#' . \Lamb\like_escape($tag) . '%'],
    ];
}

/**
 * Returns true if $body contains $tag as a hashtag, using the same boundary
 * rules as the inline tag renderer (Lamb\parse_tags): the tag must follow the
 * start of the string, whitespace, or `>`, and be followed by whitespace, the
 * end of the string, or one of the tag-terminating punctuation characters.
 *
 * The terminator set is Lamb\TAG_TERMINATORS, the same class TAG_PATTERN
 * excludes from a tag name, rather than a second copy of it. The copy had
 * drifted: it was missing `>`, `"`, `'`, a backtick, `=` and both slashes, so a
 * body reading `#php/8` rendered a link to /tag/php — TAG_PATTERN ends the tag
 * at the slash — while this said the post carried no such tag. post_ids_by_tag()
 * and Theme\get_posts_by_tags() both filter on it, so the tag page and the
 * related-posts list left out the very post whose link led there.
 *
 * @param string $tag  The tag to look for (without the leading `#`).
 * @param string $body The raw post body.
 * @return bool
 */
function body_has_tag(string $tag, string $body): bool
{
    $pattern = '/(^|[\s>])#' . preg_quote($tag, '/') . '(?=[' . \Lamb\TAG_TERMINATORS . ']|$)/iu';
    return (bool) preg_match($pattern, $body);
}

/**
 * How many rows a tag scan reads per query.
 *
 * Only ids survive a page, so the page can be generous: it is the number of
 * bodies held at once, and one query per 500 matches keeps the query count
 * reasonable for a tag that really does cover the archive.
 */
const TAG_SCAN_PAGE = 500;

/**
 * The ids of every publicly visible post that really carries $tag, newest first.
 *
 * The LIKE condition get_tag_search_conditions() builds is a superset of a real
 * tag match — `#photographylover` matches `%#photography%`, and body_has_tag()
 * is what decides — so the rows cannot be narrowed to the wanted ones in SQL.
 * They are read a page at a time and only the surviving ids are kept, so one
 * page of bodies is all that is in memory at once.
 *
 * Holding a full bean per match instead made both /tag/<tag> and
 * /tag/<tag>/feed die on a tag that covers a large archive: at 20,000 posts
 * under one tag, "Allowed memory size of 134217728 bytes exhausted" on each,
 * against the default 128M limit both images inherit. Neither endpoint needs
 * more than a page of posts to render — the tag page paginates and the feed
 * takes 20 — so nothing but the id list has to grow with the tag.
 *
 * @param string $tag            The tag to search for within post content.
 * @param bool   $by_updated     Order by `updated` rather than `created` (what
 *                               the tag feeds sort on). The column is chosen
 *                               here, never interpolated from a caller.
 * @param int    $limit          Stop once this many ids have been collected;
 *                               0 collects every match.
 * @return list<int>
 */
function post_ids_by_tag(string $tag, bool $by_updated = false, int $limit = 0): array
{
    if ($limit === 0) {
        return all_post_ids_by_tag($tag, $by_updated ? 'updated' : 'created');
    }

    $conditions = get_tag_search_conditions($tag);
    $public = \Lamb\Response\public_posts_clause();
    $order = $by_updated ? 'updated' : 'created';
    $sql = 'SELECT id, body FROM post WHERE (' . $conditions['sql'] . ') AND' . $public['sql']
        . 'ORDER BY ' . $order . ' DESC LIMIT ? OFFSET ?';
    $params = array_merge($conditions['params'], $public['params']);

    // Past the early return $limit is never 0, so the loop no longer has to
    // carry the "0 means everything" case: it stops on the count alone.
    $ids = [];
    $offset = 0;
    while (count($ids) < $limit) {
        $rows = R::getAll($sql, array_merge($params, [TAG_SCAN_PAGE, $offset]));
        if ($rows === []) {
            break;
        }
        $offset += count($rows);
        foreach ($rows as $row) {
            if (!body_has_tag($tag, (string) ($row['body'] ?? ''))) {
                continue;
            }
            $ids[] = (int) $row['id'];
            if (count($ids) >= $limit) {
                break;
            }
        }
        if (count($rows) < TAG_SCAN_PAGE) {
            break;
        }
    }

    return $ids;
}

/**
 * The ids of *every* publicly visible post carrying $tag, ordered by $column
 * descending — the exhaustive half of post_ids_by_tag().
 *
 * Ordering the scan in SQL is what the limited scan above needs, because it
 * stops as soon as it has its ids and so wants the newest rows in its first
 * page. This scan has to look at every match whatever the order, and asking
 * SQL for one costs it dearly: nothing indexes `created`, so each `ORDER BY
 * created DESC LIMIT ? OFFSET ?` page re-scans and re-sorts the whole table.
 * A tag covering 4,000 of 30,000 posts took eight such pages — 57 ms to
 * produce an id list.
 *
 * So it pages on the rowid instead (`id > ?`, which SQLite seeks straight to)
 * and orders the survivors here. The table is walked once end to end, 57 ms
 * became 12 ms, and one page of bodies is still all that is held at a time.
 * The sort is on ids that survived, not on rows read, so it grows with the tag
 * rather than the archive.
 *
 * `arsort()` is stable (PHP 8), so posts sharing a timestamp come back in
 * ascending id order rather than in whatever order SQLite happened to emit
 * them — the page a reader sees no longer depends on that.
 *
 * @param string $tag    The tag to search for.
 * @param string $column The ordering column, chosen by the caller from a fixed
 *                       pair — never interpolated from request input.
 * @return list<int>
 */
function all_post_ids_by_tag(string $tag, string $column): array
{
    $conditions = get_tag_search_conditions($tag);
    $public = \Lamb\Response\public_posts_clause();
    $sql = 'SELECT id, body, ' . $column . ' AS sort_key FROM post WHERE id > ? AND ('
        . $conditions['sql'] . ') AND' . $public['sql'] . 'ORDER BY id LIMIT ?';
    $params = array_merge($conditions['params'], $public['params']);

    $sort_keys = [];
    $after = 0;
    while (true) {
        $rows = R::getAll($sql, array_merge([$after], $params, [TAG_SCAN_PAGE]));
        if ($rows === []) {
            break;
        }
        $after = (int) $rows[count($rows) - 1]['id'];
        foreach ($rows as $row) {
            if (!body_has_tag($tag, (string) ($row['body'] ?? ''))) {
                continue;
            }
            $sort_keys[(int) $row['id']] = (string) ($row['sort_key'] ?? '');
        }
        if (count($rows) < TAG_SCAN_PAGE) {
            break;
        }
    }
    arsort($sort_keys, SORT_STRING);

    return array_keys($sort_keys);
}

/**
 * Loads posts for the given ids, in the order the ids are given.
 *
 * R::loadAll() returns a map keyed by id, so the caller's ordering — which for
 * a tag listing is the whole point — has to be reapplied.
 *
 * @param list<int> $ids
 * @return list<\RedBeanPHP\OODBBean>
 */
function load_posts_in_order(array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $beans = R::loadAll('post', $ids);

    $ordered = [];
    foreach ($ids as $id) {
        if (isset($beans[$id]) && (int) $beans[$id]->id === $id) {
            $ordered[] = $beans[$id];
        }
    }

    return $ordered;
}
