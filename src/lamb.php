<?php

namespace Lamb;

use RedBeanPHP\OODBBean;

// SQL fragments for common post visibility filters. SQL_PUBLISHED/SQL_IS_DRAFT/
// SQL_IS_SCHEDULED compose from SQL_NOT_DRAFT/SQL_NOT_DELETED rather than
// re-spelling the NULL-handling, so a future change to what "not draft" or
// "not deleted" means only has to happen in one place.
const SQL_NOT_DRAFT  = ' (draft IS NULL OR draft != 1) ';
const SQL_NOT_DELETED = ' (deleted IS NULL OR deleted != 1) ';
const SQL_PUBLISHED  = SQL_NOT_DRAFT . ' AND ' . SQL_NOT_DELETED;
const SQL_IS_DRAFT   = ' draft = 1 AND ' . SQL_NOT_DELETED;
const SQL_IS_DELETED = ' deleted = 1 ';
// SQL fragment selecting posts that are scheduled for the future (and not draft/deleted).
const SQL_IS_SCHEDULED = ' created > ? AND ' . SQL_NOT_DRAFT . ' AND ' . SQL_NOT_DELETED;
// The slug of the post shown above the timeline at `/`. Its SQL fragment keeps
// slug-less rows, which `slug != 'home'` alone would drop (NULL compares as unknown).
const HOME_SLUG = 'home';
const SQL_NOT_HOME = " (slug IS NULL OR slug != '" . HOME_SLUG . "') ";
use RedBeanPHP\R;
use RedBeanPHP\RedException\SQL;

use function Lamb\Post\consume_leading_heading;
use function Lamb\Post\matter_string;
use function Lamb\Post\matter_url_list;
use function Lamb\Post\normalize_frontmatter_fence;
use function Lamb\Post\parse_matter;
use function Lamb\Post\set_matter;
use function Lamb\Post\split_frontmatter;

/**
 * Returns the current time in the canonical `Y-m-d H:i:s` format used for every
 * datetime column in the app, so the format (and timezone basis) lives in one place.
 *
 * @return string The current datetime string.
 */
function now(): string
{
    return date('Y-m-d H:i:s');
}

// Matches a #hashtag preceded by start-of-string, whitespace, or a closing tag
// bracket. Capture 1 is the preceding character, capture 2 the tag name.
//
// The excluded set covers the characters that let a tag escape the markup
// parse_tags() builds around it — quotes, angle brackets, a backtick, `=`, and
// the slashes — on top of the punctuation that merely ends a tag. Emoji and other
// non-Latin scripts stay valid in a tag name.
// The character class itself, so the one other place that has to agree on where
// a tag ends — Post\body_has_tag(), which decides whether a post belongs on the
// /tag/ page the link below points at — can be built from it instead of
// restating it. The two had drifted: body_has_tag() was missing `>`, `"`, `'`,
// a backtick, `=` and the slashes, so `#php/8` rendered a link to /tag/php and
// then the tag page left the post out.
const TAG_TERMINATORS = '\s#&.,!?;:()\[\]{}<>"\'`=\/\\\\';
const TAG_PATTERN = '/(^|[\s>])#([^' . TAG_TERMINATORS . ']+)/u';

// Bean fields front matter is allowed to set. Anything else in a front-matter
// block is metadata for the author's own use, not a column to write; see the
// allowlist check in apply_frontmatter() for why this is not open-ended.
const FRONT_MATTER_FIELDS = ['title', 'slug', 'created', 'draft', 'description', 'transformed'];

/**
 * Retrieves the tags from the given HTML.
 *
 * @param string $html The HTML content to search for tags.
 *
 * @return list<string> An array of tags found in the HTML.
 */
function get_tags(string $html): array
{
    preg_match_all(TAG_PATTERN, $html, $matches);

    return $matches[2];
}

/**
 * Parses tags in the given HTML string and converts them into links.
 *
 * This method replaces all occurrences of the "#" symbol followed by an alphanumeric word with
 * a hyperlink to the corresponding tag page. The replacement is done using regular expressions.
 * The resulting HTML string is returned.
 *
 * @param string $html The HTML string to parse tags from.
 *
 * @return string The modified HTML string with tags converted into links.
 */
function parse_tags(string $html): string
{
    // This runs over already-rendered HTML, so it must only substitute in text
    // position. A hashtag can also sit inside an attribute Parsedown built from
    // user text — an image `alt`, a link `title` — and injecting `<a href="…">`
    // there closed the attribute and turned the rest into attributes of the
    // enclosing element, giving an `onerror=` handler that fires on its own.
    // Feed ingestion reaches here with remote content, which is then stored and
    // served to every visitor, so that was remotely triggerable stored XSS.
    // Splitting on tags keeps the substitution out of every attribute value;
    // escaping the tag name covers the text position it still runs in.
    $parts = preg_split('/(<[^<>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $html;
    }

    // A hashtag can also be the visible text of a link Markdown already built,
    // e.g. `[#42](https://…/issues/42)`. TAG_PATTERN matches at the start of a
    // text segment regardless of what preceded it, so without this the anchor's
    // own text got hashtag-linked too, nesting an `<a>` inside an `<a>` — HTML5
    // parsers de-nest that, silently breaking the author's link.
    $anchor_depth = 0;
    foreach ($parts as $i => $part) {
        // Odd indices are the captured tags themselves — never rewritten.
        if ($i % 2 === 1) {
            if (preg_match('/^<a[\s>]/i', $part) === 1) {
                $anchor_depth++;
            } elseif (preg_match('/^<\/a\s*>$/i', $part) === 1) {
                $anchor_depth = max(0, $anchor_depth - 1);
            }
            continue;
        }
        if ($anchor_depth > 0 || !str_contains($part, '#')) {
            continue;
        }
        $parts[$i] = preg_replace_callback(TAG_PATTERN, function ($matches) {
            $escape = fn(string $value): string
                => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE);

            return $matches[1] . '<a href="/tag/' . $escape(strtolower($matches[2])) . '" rel="tag">#'
                . $escape($matches[2]) . '</a>';
        }, $part) ?? $part;
    }

    return implode('', $parts);
}

/**
 * Normalizes an arbitrary string into a single hashtag-safe token: a run of
 * characters get_tags() cannot parse past (TAG_TERMINATORS) collapses to one
 * hyphen. Without this, a multi-word Micropub category like "day trip"
 * appended verbatim as `#day trip` splits into the hashtag `#day` plus the
 * bare, unlinked, silently-dropped-from-round-trip text ` trip`.
 *
 * @param string $tag
 * @return string The sanitized tag, or '' if nothing tag-safe remained.
 */
function sanitize_tag_name(string $tag): string
{
    $safe = preg_replace('/[' . TAG_TERMINATORS . ']+/u', '-', trim($tag));

    return trim($safe ?? '', '-');
}

/**
 * Appends the given tags to a body as trailing hashtags, skipping ones the
 * body already carries. Returns the body unchanged when nothing is missing.
 *
 * Counterpart of get_tags(): used by Micropub category `add` updates, where
 * categories live in the body as hashtags rather than in a column. Each tag
 * is passed through sanitize_tag_name() first, so what get_tags() recovers
 * from the result always matches what was asked for — see that function's
 * docblock for why this is necessary.
 *
 * "Already carries" is case-insensitive, and a tag repeated in $tags is added
 * once: `#PHP` and `#php` are one tag everywhere else (the link parse_tags()
 * writes, the lookup post_ids_by_tag() runs), so appending the other spelling
 * just prints the same tag twice.
 *
 * @param string       $body The raw post body.
 * @param list<string> $tags Tag names (without `#`).
 * @return string The body with missing tags appended.
 */
function add_body_tags(string $body, array $tags): string
{
    $present = array_map('mb_strtolower', get_tags($body));
    $to_add = [];
    foreach ($tags as $tag) {
        $tag = sanitize_tag_name($tag);
        $key = mb_strtolower($tag);
        if ($tag === '' || in_array($key, $present, true)) {
            continue;
        }
        $present[] = $key;
        $to_add[] = $tag;
    }
    if ($to_add === []) {
        return $body;
    }
    $hashtags = implode(' ', array_map(fn(string $tag): string => '#' . $tag, $to_add));

    return rtrim($body) . ' ' . $hashtags;
}

/**
 * Removes the run of trailing hashtags from a body, leaving inline tags alone.
 *
 * Used by Micropub category delete-property updates (drop all categories).
 *
 * @param string $body The raw post body.
 * @return string The body without its trailing hashtag run.
 */
function strip_trailing_body_tags(string $body): string
{
    // TAG_TERMINATORS, not a third copy of the class: the copy here was missing
    // `&`, `>`, `"`, `'`, a backtick, `=` and both slashes, so a token like
    // `#php&more` counted as one long "hashtag" and the whole of it was
    // stripped — taking `&more`, which is body text, with it. Ending the token
    // where a tag actually ends means such a run is no longer trailing (there
    // is text after the tag), so it is left alone, which is what this function
    // says it does with an inline tag.
    return rtrim(preg_replace('/(\s+#[^' . TAG_TERMINATORS . ']+)+$/u', '', $body) ?? $body);
}

/**
 * Removes the named hashtags (and their preceding whitespace) from a body,
 * wherever they appear. Used by Micropub category delete-values updates.
 *
 * Each tag goes through sanitize_tag_name() first, like add_body_tags(), so a
 * multi-word category ("day trip") matches the hashtag add wrote (`#day-trip`).
 * Without it, a client deleting a category it added gets a success response but
 * the hashtag stays in the body.
 *
 * @param string       $body The raw post body.
 * @param list<string> $tags Tag names (without `#`) to remove.
 * @return string The body without the named tags.
 */
function remove_body_tags(string $body, array $tags): string
{
    foreach ($tags as $tag) {
        $tag = sanitize_tag_name($tag);
        // An empty name would leave a pattern that matches a bare `#`, deleting
        // a literal one out of the body. add_body_tags() skips it the same way.
        if ($tag === '') {
            continue;
        }
        // Matched with the same boundaries as TAG_PATTERN, and case-insensitively
        // like add_body_tags(), so this removes exactly the tags get_tags()
        // reports. Demanding whitespace on both sides instead leaves the tag in
        // place for most real bodies — `Hello #php.`, `Hello #php, ok`, `#php at
        // the start` — while Micropub's category delete-values still answer
        // success, so the client is told the tag is gone.
        //
        // A callback rather than a replacement string: the leading whitespace
        // goes with the tag (or two spaces close up where one belonged), but a
        // `>` before it is the quote marker it was already part of and stays.
        $body = preg_replace_callback(
            '/(^|[\s>])#' . preg_quote($tag, '/') . '(?=[' . TAG_TERMINATORS . ']|$)/iu',
            static fn(array $match): string => $match[1] === '>' ? '>' : '',
            $body
        ) ?? $body;
    }

    return $body;
}

/**
 * Repairs a body that is not valid UTF-8.
 *
 * Everything downstream assumes UTF-8, and the failure is silent rather than
 * loud: htmlspecialchars() (inside Parsedown, and inside escape()) returns an
 * empty string for input it cannot decode, so one stray byte rendered the whole
 * paragraph containing it as `<p></p>` — the text was still in the `body`
 * column, but the post, its description, its feed entry and its search text
 * were blank. Symfony's YAML parser refuses such a block outright, so the front
 * matter went with it.
 *
 * A body that is already valid UTF-8 is returned untouched. Otherwise it is
 * read as Windows-1252, which is where a stray byte almost always comes from
 * (a Latin-1 feed, a smart quote pasted from a word processor) and which maps
 * every byte value, so the result is always valid UTF-8. That turns a blank
 * post into a readable one, and a genuinely different encoding into visible
 * mojibake the author can see and fix rather than silent emptiness.
 *
 * @param string $text The raw post body.
 * @return string The body as valid UTF-8.
 */
function normalize_utf8(string $text): string
{
    if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
        return $text;
    }

    return mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
}

/**
 * Escapes the wildcards in a value that is about to be embedded in a SQL `LIKE`
 * pattern. The query that uses it must say `ESCAPE '\'`.
 *
 * `%` and `_` are wildcards, so a search for "100%" matched every post and one
 * for "a_pha" matched "alpha" — the visitor's literal text has to stay literal.
 * The escape character itself is escaped first, or a trailing backslash in the
 * search term would escape the closing wildcard instead of itself.
 *
 * @param string $value The literal text to match.
 * @return string The text with LIKE wildcards escaped.
 */
function like_escape(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

/**
 * The root-relative URL path a post is served at: `/<slug>`, or `/status/<id>`
 * for a slug-less status post.
 *
 * The slug is percent-encoded where a path needs it (see
 * encode_path_segment()). It is stored as the author wrote it — an explicit
 * front-matter `slug:` can carry a space or a non-ASCII character — and a path
 * is not a place to put those raw: the router decodes the request before
 * matching a slug, so the encoded form is the one that round-trips.
 *
 * @param OODBBean $bean The post. It should have the 'slug' and 'id' properties.
 * @return string The post's URL path.
 */
function permalink_path(OODBBean $bean): string
{
    return post_path((string) $bean->slug, (int) $bean->id);
}

/**
 * The same rule, from a post's slug and id rather than from its bean.
 *
 * /sitemap.xml walks every publicly visible post and already reads just the
 * three columns it needs (see sitemap_urls()) — but it then had to turn each
 * row back into a bean purely to ask it this question, which at 30,000 posts
 * was about 130 ms of the response, more than half of it. Splitting the rule
 * out lets that path answer straight from the row, while permalink_path()
 * delegates here so there is still one implementation of what a post's URL is.
 *
 * @param string $slug The post's stored slug (empty for a status post).
 * @param int    $id   The post's id.
 * @return string The post's URL path.
 */
function post_path(string $slug, int $id): string
{
    if ($slug === HOME_SLUG) {
        return '/';
    }
    if ($slug) {
        return '/' . encode_path_segment($slug);
    }

    return '/status/' . $id;
}

/**
 * Percent-encodes a string for use as a single URL path segment.
 *
 * rawurlencode() over-encodes for this: RFC 3986 lets a path segment carry the
 * sub-delimiters (`&`, `+`, `,`, `=`, …) plus `:` and `@` verbatim, and those
 * already resolve today. A post's permalink is also its Atom entry id, so
 * re-encoding a character that never needed it would show every subscriber the
 * post again as new. They are put back, leaving exactly what a path cannot hold
 * encoded: whitespace, `?`, `#`, `%`, the brackets, the slashes, and anything
 * non-ASCII.
 *
 * @param string $segment The raw segment text (e.g. a slug).
 * @return string The segment, safe to place in a URL path.
 */
function encode_path_segment(string $segment): string
{
    return strtr(rawurlencode($segment), [
        '%21' => '!',
        '%24' => '$',
        '%26' => '&',
        '%27' => "'",
        '%28' => '(',
        '%29' => ')',
        '%2A' => '*',
        '%2B' => '+',
        '%2C' => ',',
        '%3A' => ':',
        '%3B' => ';',
        '%3D' => '=',
        '%40' => '@',
    ]);
}

/**
 * Generates a permalink for the given item.
 *
 * This method creates a permalink for the given item based on its slug or ID.
 * If the item has a slug, it appends it to the root URL. Otherwise, it appends
 * the item's ID to the root URL with the "status" path.
 *
 * @param OODBBean $bean The item for which the permalink is generated.
 *                    It should have the 'slug' and 'id' properties.
 *
 * @return string The generated permalink URL.
 */
function permalink(OODBBean $bean): string
{
    return ROOT_URL . permalink_path($bean);
}

/**
 * Rewrites root-relative src/href attributes in an HTML fragment to absolute URLs.
 *
 * Posts store asset links as root-relative URLs ("/assets/Y/m/hash.webp" via
 * asset_url()) so they survive a domain change and work from the CLI importer.
 * That resolves correctly on-site, but a feed reader or syndication service that
 * re-hosts the content (micro.blog, etc.) resolves "/assets/..." against its own
 * host, leaving a broken image. Feed templates pass content through here so the
 * syndicated copy keeps loading images and following links.
 *
 * Only root-relative values ("/path") are rewritten: already-absolute
 * ("https://...") and protocol-relative ("//host/...") URLs are left untouched.
 *
 * @param string      $html The HTML fragment (e.g. a post's transformed body).
 * @param string|null $base The base URL to prefix (defaults to ROOT_URL); a
 *                          trailing slash is trimmed so paths don't double up.
 * @return string The HTML with root-relative URLs made absolute.
 */
function absolute_urls(string $html, ?string $base = null): string
{
    return preg_replace_callback(
        '#\b(src|href)="(/[^/][^"]*)"#i',
        static fn(array $m): string => $m[1] . '="' . absolute_url($m[2], $base) . '"',
        $html
    ) ?? $html;
}

/**
 * Makes a single root-relative URL absolute against $base (defaults to ROOT_URL).
 *
 * Already-absolute ("https://...") and protocol-relative ("//host/...") URLs are
 * returned unchanged. Used for one-off URLs (e.g. an Open Graph image src pulled
 * from a post body) where {@see absolute_urls} would be overkill.
 *
 * @param string      $url  A URL that may be root-relative.
 * @param string|null $base The base URL to prefix (defaults to ROOT_URL).
 * @return string The absolute URL.
 */
function absolute_url(string $url, ?string $base = null): string
{
    if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//')) {
        return $url;
    }

    return rtrim($base ?? ROOT_URL, '/') . $url;
}


/**
 * Parses the given bean to extract and transform its content.
 *
 * This method processes the content of an OODBBean object, typically containing
 * a body with markdown text separated by '---'. It processes the markdown, extracts
 * front matter, and updates the bean with the parsed and transformed content.
 *
 * @param OODBBean $bean The item whose body content is parsed and transformed.
 *                       It must have a 'body' property containing the text to be processed.
 *
 * @return void This method does not return any value. It modifies the input bean directly.
 */
function parse_bean(OODBBean $bean): void
{
    // Repair a body that is not valid UTF-8 first: every step below (the YAML
    // parser, Parsedown's escaping) treats such a body as empty rather than
    // reporting it.
    $bean->body = normalize_utf8((string) $bean->body);

    // Restore an iOS Smart-Punctuation front-matter fence (e.g. a single em
    // dash for a typed `---`) before parsing, and persist the normalised body.
    // This is the single choke point every save path runs through — web
    // create/edit, Micropub create/update, feed ingestion, upgrade re-parse —
    // so the recovery is not limited to populate_bean(). Idempotent for bodies
    // already using a literal `---` fence.
    $bean->body = normalize_frontmatter_fence($bean->body);

    // Promote a leading `# Heading` to the post title when no front-matter title
    // exists, so the body's document title isn't rendered as a duplicate heading
    // inside the content. Runs at the same choke point as the fence recovery, so
    // every save path benefits, and is idempotent once the title is in front
    // matter.
    $bean->body = consume_leading_heading($bean->body);

    $markdown = render_body($bean->body);

    $front_matter = parse_matter($bean->body);
    // A hand-written `summary` (or `description`) in front matter wins over the
    // auto-extracted first line; both feed the post's `description` column, which
    // drives the feeds and the OpenGraph/meta tags.
    $front_matter['description'] = front_matter_summary($front_matter) ?? extract_description($markdown);
    // The summary is stored as the description, so drop the raw `summary` key
    // before apply_frontmatter()'s blind copy persists it as a stray column.
    unset($front_matter['summary']);
    $front_matter['transformed'] = highlight_and_link($markdown);

    // Capture the existing created date before apply_frontmatter() blind-copies the
    // raw front-matter `created` value over it, so apply_scheduling() can fall back
    // to the prior date when the front-matter value is unparseable.
    $previous_created = $bean->created;
    apply_frontmatter($bean, $front_matter);
    apply_scheduling($bean, $front_matter, $previous_created);
}

/**
 * Renders the Markdown body (everything after the leading front-matter block)
 * to HTML via LambDown with safe mode enabled. A `---` in the body itself — a
 * horizontal rule, a diff line, or `---` inside a fenced code block — is left
 * for the Markdown parser to handle rather than being mistaken for a fence.
 *
 * @param string $body The raw post body, optionally prefixed by front matter.
 * @return string The rendered HTML.
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function render_body(string $body): string
{
    [, $content] = split_frontmatter($body);
    $parser = new LambDown();
    $parser->setSafeMode(true);
    // Stamp intrinsic width/height on images stored under src/assets/, so the
    // browser can reserve their box instead of reflowing the post around each
    // lazily-loaded image. Resolved once here, at parse time, and cached in
    // `transformed` — not per request.
    $parser->setImageSizeResolver(Response\asset_dimensions(...));
    // Stamp a responsive srcset/sizes on the same images, so the browser can
    // pick a smaller variant instead of always downloading the full-size WebP.
    $parser->setSrcsetResolver(Response\asset_srcset(...));

    return $parser->text(trim($content));
}

/**
 * Extracts a plain-text, single-line description from rendered post HTML.
 *
 * @param string $markdown The rendered post HTML.
 * @return string The first line of stripped, entity-decoded text.
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function extract_description(string $markdown): string
{
    $description = strtok(strip_tags($markdown), "\n") ?: '';
    // Decode twice: feed-ingested bodies already contain HTML entities (e.g. `&#039;`),
    // which Parsedown then re-encodes (`&amp;#039;`). A single decode only undoes one layer.
    $description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Returns the author's hand-written summary from front matter, or null when none.
 *
 * Accepts `summary` (the canonical key) and `description` as an alias;
 * parse_matter() has already lower-cased the keys and converted underscores to
 * dashes. A whitespace-only value is treated as absent, so an empty line falls
 * back to the auto-generated description.
 *
 * @param array<int|string, mixed> $front_matter The parsed front matter.
 * @return string|null The trimmed manual summary, or null to fall back to auto.
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function front_matter_summary(array $front_matter): ?string
{
    foreach (['summary', 'description'] as $key) {
        $value = $front_matter[$key] ?? null;
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
    }

    return null;
}

/**
 * Runs one extracted code block through the `render.code_block` filter.
 *
 * A filter that throws or returns a non-string is logged and the block is kept
 * as it was, so a broken module never stops a post from saving or rendering.
 *
 * @param string $block One `<pre><code …>…</code></pre>` block.
 * @return string The filtered block, or the original.
 *
 * @internal Step of highlight_and_link(); not part of the public API.
 */
function filter_code_block(string $block): string
{
    try {
        $filtered = Hooks\apply_filters('render.code_block', $block);
    } catch (\Throwable $e) {
        error_log(sprintf('render.code_block filter failed: %s: %s', $e::class, $e->getMessage()));

        return $block;
    }

    if (is_string($filtered)) {
        return $filtered;
    }
    error_log(sprintf('render.code_block filter returned %s; expected a string.', get_debug_type($filtered)));

    return $block;
}

/**
 * Hashtag-links the rendered HTML while server-side highlighting fenced code.
 *
 * Code blocks are pulled out before hashtag linking so a `#comment` or a
 * highlighter colour like `style="color: #005cc5"` can never become a /tag/
 * link, then passed through the `render.code_block` filter (the highlight
 * module highlights them) and restored so visitors get pre-rendered markup.
 * The extract/restore order is load-bearing: linking must run on the
 * code-free HTML, and the highlighted blocks are spliced back afterwards.
 *
 * @param string $markdown The rendered post HTML.
 * @return string The HTML with hashtag links, and code blocks as the
 *                `render.code_block` filter returned them.
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function highlight_and_link(string $markdown): string
{
    [$markdown_without_code, $code_blocks] = Highlight\extract_code_blocks($markdown);
    $code_blocks = array_map(filter_code_block(...), $code_blocks);

    return Highlight\restore_code_blocks(parse_tags($markdown_without_code), $code_blocks);
}

/**
 * Normalises the reply target(s) from front matter into a single
 * space-separated string, the same storage convention `syndicated_to` uses
 * (the micropub module's syndication links split it back on whitespace).
 *
 * Reads the `in-reply-to` key (parse_matter() has already canonicalised the
 * `in_reply_to` spelling onto it, but deliberately leaves its value alone —
 * see MATTER_TEXT_KEYS) via matter_url_list(), which keeps every entry of a
 * YAML list rather than collapsing to the first: mf2 `u-in-reply-to` may
 * repeat, RFC 4685 allows several `thr:in-reply-to` elements, and a Micropub
 * client legitimately sends multiple targets (#583). A URL never contains a
 * literal space, so joining with one round-trips losslessly. The key is
 * removed from the passed-by-reference front matter so the hyphenated key is
 * never written as an invalid column by the blind copy in apply_frontmatter().
 *
 * @param array<int|string, mixed> $front_matter The parsed front matter, modified in place.
 * @return string The normalised reply target(s), space-separated, or '' when absent.
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function normalize_in_reply_to(array &$front_matter): string
{
    $targets = matter_url_list($front_matter['in-reply-to'] ?? null);
    unset($front_matter['in-reply-to']);

    return implode(' ', $targets);
}

/**
 * Applies non-date front-matter fields onto the bean.
 *
 * Resets `in_reply_to`, `title`, and `draft` to their defaults when absent so
 * removing a line on edit clears the stored value, then copies the remaining
 * front-matter keys. Keys that are not valid bean column names (e.g. a
 * normalised multi-word key like `reading-time`) are skipped rather than
 * written, since RedBean rejects them — only the recognised single-word fields
 * map to columns. Date normalisation is handled separately by
 * apply_scheduling().
 *
 * @param OODBBean                  $bean         The bean to mutate.
 * @param array<int|string, mixed>  $front_matter The parsed front matter (including derived keys).
 * @return void
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function apply_frontmatter(OODBBean $bean, array $front_matter): void
{
    // Normalise the reply target(s). Empty when absent, so removing it from
    // front matter on edit clears the stored value.
    $bean->in_reply_to = normalize_in_reply_to($front_matter);

    // Normalise syndication record. Hyphenated key can't map via the loop below.
    // Kept in core though the micropub module renders it: see DECISIONS.md (2026-11-29).
    $bean->syndicated_to = matter_string($front_matter['syndicated-to'] ?? null) ?? '';

    // Reset the title to empty when it is absent from front matter, so removing
    // the `title:` line (or all front matter) on an edit clears a previously
    // stored title. The additive loop below only ever sets keys that are
    // present, so without this an old title would survive every save. The key
    // is consumed here (as in_reply_to is) so the loop cannot put the raw,
    // uncoerced value back on the bean two lines later.
    $bean->title = matter_string($front_matter['title'] ?? null) ?? '';
    unset($front_matter['title']);

    foreach ($front_matter as $key => $value) {
        // Only the fields front matter is meant to drive. This used to copy any
        // word-character key onto the bean, which made front matter a way to set
        // *any* column — including `id`, turning the store that follows into an
        // UPDATE of whatever row the author named. A Micropub client holding only
        // `create` scope could reach it, since a create whose content is itself a
        // front-matter block is parsed as front matter: `id:` overwrote an
        // arbitrary post and `deleted:` trashed one, both bypassing the scope
        // checks that correctly refuse update and delete. Unknown keys are also
        // no longer turned into new columns by RedBean's fluid mode.
        if (!is_string($key) || !in_array($key, FRONT_MATTER_FIELDS, true)) {
            continue;
        }
        // RedBean refuses an array or object as a property value ("Invalid Bean
        // value"), and the refusal surfaces at R::store() — past every catch
        // block, which only handles SQL errors — as a 500 with the post lost.
        // A YAML list or map here has nothing to say about a scalar column, so
        // leave the existing value in place and let the per-field normalisation
        // that follows (apply_scheduling, the draft flag) settle it.
        if (!is_scalar($value)) {
            continue;
        }
        $bean->$key = $value;
    }

    // Explicitly normalise draft: 1 if truthy in frontmatter, 0 otherwise.
    // This ensures removing "draft: true" from frontmatter publishes the post on next save.
    $bean->draft = !empty($front_matter['draft']) ? 1 : 0;
}

/**
 * Normalises a front-matter `created` date onto the bean and schedules accordingly.
 *
 * Accepts absolute dates (kept as the typed wall-clock) and relative strings such
 * as "next friday 3pm" (resolved in the server timezone). A future date schedules
 * the post; an unparseable value falls back to the date already on the bean so the
 * post still publishes rather than staying hidden forever. The resolved date is
 * pinned back into the body so relative phrases don't drift on the next edit.
 *
 * Must run after apply_frontmatter(), which has already blind-copied the raw
 * `created` value onto the bean. The previous (pre-blind-copy) created date is
 * passed in by parse_bean() so the unparseable-date fallback uses the genuine
 * prior value rather than the raw front-matter string now sitting on the bean.
 *
 * @param OODBBean                 $bean             The bean to mutate.
 * @param array<int|string, mixed> $front_matter     The parsed front matter.
 * @param mixed                    $previous_created The created date held before apply_frontmatter().
 * @return void
 *
 * @internal Decomposed step of parse_bean(); not part of the public API.
 */
function apply_scheduling(OODBBean $bean, array $front_matter, mixed $previous_created): void
{
    // array_key_exists(), not isset(): a bare `created:` line parses to null,
    // which isset() reports as absent. The copy loop in apply_frontmatter()
    // sees the key either way, so an isset() check here skipped the repair and
    // left the column NULL — a post with no date at all, listed publicly and
    // dated "now" by the feeds.
    if (!array_key_exists('created', $front_matter)) {
        return;
    }

    // Preserve the existing created date (now for new posts, the stored value for
    // edits, the feed date for ingested items) so an unparseable front-matter date
    // falls back to it rather than leaving a non-date string in the column.
    $bean->created = normalize_datetime($front_matter['created'])
        ?? ($previous_created ?: now());
    // Pin the resolved date back into the body so relative phrases like
    // "next friday" don't drift to a new date on the next edit.
    $bean->body = persist_resolved_created($bean->body, $bean->created);
}

/**
 * Retrieves a named option bean from the database, dispensing a new one with the
 * given default value when the key does not yet exist.
 *
 * @param string $name          The option name (key).
 * @param mixed  $default_value Value to use when the option does not exist.
 * @return OODBBean             Existing or freshly dispensed (unsaved) bean.
 */
function get_option(string $name, mixed $default_value): OODBBean
{
    $bean = R::findOneOrDispense('option', ' name = ? ', [$name]);
    $bean->name = $name;
    if ($bean->id === 0) {
        $bean->value = $default_value;
    }

    return $bean;
}

/**
 * Persists the given value into an option bean.
 *
 * A failed store propagates, so a caller inside with_write_transaction() rolls
 * back instead of the request ending on a fatal error.
 *
 * @param OODBBean $bean  The option bean to update.
 * @param mixed    $value New value to store.
 * @return void
 * @throws SQL When the store fails.
 */
function set_option(OODBBean $bean, mixed $value): void
{
    $bean->value = $value;
    R::store($bean);
}

/**
 * Reports whether the database connection has an open transaction.
 *
 * Impure because $fn can end the transaction, so static analysis must not reuse an earlier answer.
 *
 * @phpstan-impure
 * @return bool
 */
function in_write_transaction(): bool
{
    return R::getPDO()?->inTransaction() ?? false;
}

/**
 * Runs $fn in one write transaction: BEGIN IMMEDIATE, $fn, COMMIT.
 *
 * SQLite has no nested transactions and a caller that joined an outer one could
 * not know whether its writes were committed, so a transaction that is already
 * open is a programming error. A throw rolls the transaction back and the
 * original exception is rethrown, whatever the rollback does (it fails when the
 * engine already ended the transaction). The same check runs before the COMMIT,
 * because in fluid mode R::exec() swallows a failed COMMIT and the helper would
 * report success for writes that were rolled back.
 *
 * Raw statements, not R::begin(): that is a no-op unless the schema is frozen,
 * and the transaction must hold in either mode.
 *
 * @template T
 * @param callable(): T $fn The writes to make atomic.
 * @return T Whatever $fn returns.
 * @throws \LogicException When a transaction is already open.
 * @throws SQL When the BEGIN did not open a transaction, it ended before the COMMIT, or the COMMIT failed.
 * @throws \Throwable Whatever $fn or the COMMIT throws.
 */
function with_write_transaction(callable $fn): mixed
{
    if (in_write_transaction()) {
        throw new \LogicException('with_write_transaction() cannot run inside an open transaction.');
    }

    R::exec('BEGIN IMMEDIATE');
    // Fluid mode swallows some failed R::exec() calls, so $fn must never run in autocommit mode.
    if (!in_write_transaction()) {
        throw new SQL('The transaction did not begin');
    }
    try {
        $result = $fn();
        if (!in_write_transaction()) {
            throw new SQL('The transaction ended before commit');
        }
        R::exec('COMMIT');
        // Fluid mode can swallow a failed COMMIT, which leaves the transaction open.
        if (in_write_transaction()) {
            throw new SQL('The commit failed');
        }

        return $result;
    } catch (\Throwable $e) {
        try {
            R::exec('ROLLBACK');
        } catch (SQL) {
            // A failed rollback must not replace the failure the caller needs to see.
        }
        throw $e;
    }
}

/**
 * Returns the SQL fragment and bound parameter that exclude posts scheduled for
 * the future. A post is publicly visible only once its `created` date has arrived.
 *
 * The current time is bound as a parameter so the comparison uses the same
 * timezone basis as the stored `created` values (both produced by PHP's date()).
 *
 * @return array{sql: string, params: array<int, string>}
 */
function not_scheduled_clause(): array
{
    return [
        'sql'    => ' (created IS NULL OR created <= ?) ',
        'params' => [now()],
    ];
}

/**
 * Returns the SQL fragment and bound parameters selecting only posts that are
 * publicly visible to anonymous visitors: not draft, not deleted, and not
 * scheduled for the future.
 *
 * This is the single allow-list definition of "visible". Every public listing
 * query should use it instead of re-assembling SQL_PUBLISHED with
 * not_scheduled_clause(), so a new query cannot accidentally omit one of the
 * conditions (which is how scheduled posts leaked into related posts).
 *
 * @return array{sql: string, params: array<int, string>}
 */
function visible_clause(): array
{
    $not_scheduled = not_scheduled_clause();
    return [
        'sql'    => SQL_PUBLISHED . 'AND' . $not_scheduled['sql'],
        'params' => $not_scheduled['params'],
    ];
}

/**
 * Rewrites the `created` value inside a body's leading YAML front-matter block to
 * the given resolved (absolute) datetime, leaving all other front-matter intact.
 *
 * This pins relative phrases (e.g. "next friday") to a fixed timestamp the first
 * time a post is saved, so later edits re-resolve a stable absolute date rather
 * than drifting to a new "next friday" relative to the edit time. Bodies without a
 * front-matter block, or whose `created` is already the resolved value, are
 * returned unchanged (no cosmetic churn).
 *
 * @param string $body     The raw post body.
 * @param string $resolved The canonical `Y-m-d H:i:s` value to persist.
 * @return string The body with its front-matter `created` pinned.
 */
function persist_resolved_created(string $body, string $resolved): string
{
    return set_matter($body, 'created', $resolved, append: false);
}

/**
 * Normalises a date value (YAML timestamp int, DateTime, or parseable string)
 * into the canonical `Y-m-d H:i:s` string used throughout the app.
 *
 * @param mixed $value The raw date value.
 * @return string|null The normalised string, or null when the value is unparseable.
 */
function normalize_datetime(mixed $value): ?string
{
    if ($value instanceof \DateTimeInterface) {
        return $value->format('Y-m-d H:i:s');
    }
    if (is_int($value)) {
        return date('Y-m-d H:i:s', $value);
    }
    if (is_string($value) && $value !== '') {
        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            return date('Y-m-d H:i:s', $timestamp);
        }
    }
    return null;
}

/**
 * Returns true when the post's `created` date lies in the future (scheduled).
 *
 * @param OODBBean $post The post to inspect.
 * @return bool
 */
function is_scheduled(OODBBean $post): bool
{
    return !empty($post->created) && $post->created > now();
}

/**
 * Returns true when a post is a draft. The in-memory counterpart to
 * SQL_NOT_DRAFT: an unset column is not a draft, so a loaded bean and a SQL
 * listing agree on the definition.
 *
 * @param OODBBean $post The post to inspect.
 * @return bool
 */
function is_draft(OODBBean $post): bool
{
    return ($post->draft ?? null) == 1;
}

/**
 * Returns true when publishing a post may notify others about it (Webmention,
 * WebSub): it is not a draft, and no module says it is someone else's content.
 *
 * The `post.notifiable` filter decides the second part; the feed reader answers
 * false for a feed item. A callback that throws is logged and the post counts
 * as not notifiable: a `post.saving` callback may call this inside the save's
 * transaction, so letting it throw would roll back the author's save, and
 * treating it as notifiable would send what the module may have refused. A
 * callback may get a bean with only some columns loaded (a cron sweep that
 * selected a few, after its query applied notifiable_clause()), so it adds the
 * same rule to `post.notifiable_sql`.
 *
 * @param OODBBean $post The post to inspect.
 * @return bool
 */
function is_notifiable(OODBBean $post): bool
{
    if (is_draft($post)) {
        return false;
    }
    foreach (orphaned_marker_columns() as $column) {
        if (!empty($post->$column)) {
            return false;
        }
    }

    try {
        return (bool) Hooks\apply_filters('post.notifiable', true, $post);
    } catch (\Throwable $e) {
        Hooks\log_failure('post.notifiable', $e);

        return false;
    }
}

/**
 * The SQL condition that keeps posts out of a notification query when
 * is_notifiable() would refuse them for their content: the conditions modules
 * add through `post.notifiable_sql` (the feed reader's `feed_name` check), ANDed,
 * or `1` when there are none.
 *
 * Not fired safely, like `post.notifiable`: a callback that throws fails the query.
 *
 * @return string An SQL condition, with no bound parameters.
 * @throws \UnexpectedValueException When a callback returns something other than a list of strings.
 */
function notifiable_clause(): string
{
    $conditions = Hooks\apply_filters('post.notifiable_sql', []);
    if (!Hooks\is_string_list($conditions)) {
        throw new \UnexpectedValueException('post.notifiable_sql must return a list of SQL conditions.');
    }
    $columns = orphaned_marker_columns();
    if ($columns !== []) {
        foreach (array_intersect($columns, \Lamb\Bootstrap\post_columns()) as $column) {
            $conditions[] = "$column IS NULL OR $column = ''";
        }
    }
    if ($conditions === []) {
        return ' 1 ';
    }

    return ' (' . implode(') AND (', $conditions) . ') ';
}

/**
 * Post columns that mark a row as someone else's content, by the module that
 * declares them: the feed reader's `feed_name`.
 *
 * While the module is loaded it keeps those rows out of notifications itself,
 * through `post.notifiable` and `post.notifiable_sql`. When it is removed, its
 * rows stay in the table as ordinary posts, but core still keeps them out of
 * Webmention and WebSub by this column, so publishing an old feed draft never
 * notifies the site it came from (DECISIONS.md, 2026-11-29).
 */
const THIRD_PARTY_MARKER_COLUMNS = ['feed_name'];

/**
 * The THIRD_PARTY_MARKER_COLUMNS whose module is not loaded: no `db.schema`
 * callback declares them on `post`.
 *
 * @return list<string> Column names.
 */
function orphaned_marker_columns(): array
{
    $declared = \Lamb\Bootstrap\schema()['post'] ?? [];

    return array_values(array_diff(THIRD_PARTY_MARKER_COLUMNS, array_keys($declared)));
}

/**
 * Returns true when a post is not yet publicly visible: a draft, or
 * scheduled for the future. Deleted is deliberately not part of this — a
 * trashed post is a separate state from "not published yet".
 *
 * @param OODBBean $post The post to inspect.
 * @return bool
 */
function is_unpublished(OODBBean $post): bool
{
    return is_draft($post) || is_scheduled($post);
}

/**
 * Returns true when a post is soft-deleted. The in-memory counterpart to
 * SQL_NOT_DELETED: an unset column is not deleted, matching the SQL listings.
 *
 * @param OODBBean $post The post to inspect.
 * @return bool
 */
function is_deleted(OODBBean $post): bool
{
    return ($post->deleted ?? null) == 1;
}

/**
 * Returns true when a post may be shown for a direct permalink request
 * (/status/<id> or a slug URL).
 *
 * Deleted posts are never visible. Drafts and posts scheduled for the future
 * are visible only to the logged-in author, so they can preview their own
 * work by permalink; anonymous visitors get a 404. This is the single-post
 * counterpart to visible_clause() (the SQL allow-list for listings), with the
 * added logged-in preview exception.
 *
 * @param OODBBean $post The post to inspect (an unsaved/missing bean has id 0).
 * @return bool
 */
function is_viewable(OODBBean $post): bool
{
    if (empty($post->id) || is_deleted($post)) {
        return false;
    }
    if (isset($_SESSION[SESSION_LOGIN])) {
        return true;
    }
    return !is_draft($post) && !is_scheduled($post);
}

/**
 * Returns true for a post an anonymous visitor may see: not draft, not
 * deleted, and not scheduled for the future. The in-memory counterpart to
 * visible_clause() (the SQL allow-list for listings), for callers that
 * already have a loaded bean.
 *
 * Deliberately has no logged-in exception, unlike is_viewable(): it's for
 * request paths where the caller's identity isn't the site's own logged-in
 * session (an inbound webmention POST, /_cron) — a session cookie that
 * happens to be present must not leak a hidden post's existence to whichever
 * party is actually making the request.
 *
 * @param OODBBean $post The post to inspect (an unsaved/missing bean has id 0).
 * @return bool
 */
function is_publicly_visible(OODBBean $post): bool
{
    if (empty($post->id) || is_deleted($post) || is_draft($post)) {
        return false;
    }
    return !is_scheduled($post);
}

/**
 * Returns true when the supplied preview token grants access to an
 * unpublished post's permalink.
 *
 * Micropub createCallback appends ?preview=<token> to the Location header for
 * draft/scheduled posts so the creating client can show the post it just made
 * without a Lamb session (see issue #285). Tokens are random per-post secrets
 * with an expiry; deleted posts never match.
 *
 * @param OODBBean    $post  The post to inspect.
 * @param string|null $token The supplied preview token (e.g. $_GET['preview']).
 * @return bool
 */
function preview_token_valid(OODBBean $post, ?string $token): bool
{
    if (empty($post->id) || is_deleted($post)) {
        return false;
    }
    if (empty($post->preview_token) || $token === null || $token === '') {
        return false;
    }
    if (empty($post->preview_token_expires) || strtotime($post->preview_token_expires) < time()) {
        return false;
    }

    return hash_equals((string) $post->preview_token, $token);
}

/**
 * Issues a preview token on a draft or scheduled post when it has none, or
 * when the existing one has expired. Published posts are left untouched.
 *
 * Shared by every way a draft can be made — Micropub createCallback and the
 * web editor's create/edit handlers — so all unpublished posts get a working
 * ?preview= link (see issues #285 and #373). The caller stores the bean.
 *
 * @param OODBBean $post The post to (maybe) stamp with a token.
 * @return void
 */
function ensure_preview_token(OODBBean $post): void
{
    if (!is_unpublished($post)) {
        return;
    }
    $expires = $post->preview_token_expires ?? '';
    if (!empty($post->preview_token) && !empty($expires) && strtotime($expires) >= time()) {
        return;
    }
    $post->preview_token         = bin2hex(random_bytes(16));
    $post->preview_token_expires = date('Y-m-d H:i:s', time() + 86400);
}

/**
 * Checks if a post with the given slug exists in the database and may be
 * routed for the current request: published posts for everyone, drafts and
 * scheduled posts for the logged-in author (matching is_viewable()) or via a
 * valid preview token.
 *
 * @param string $lookup The slug of the post to look up.
 *
 * @return string|null The slug of the post if it exists, otherwise null.
 */
function post_has_slug(string $lookup): string|null
{
    $post = R::findOne('post', ' slug = ? ', [$lookup]);
    if ($post === null || $post->id === 0) {
        return null;
    }
    if (!is_viewable($post) && !preview_token_valid($post, Http\request_string($_GET['preview'] ?? null))) {
        return null;
    }

    return $post->slug;
}

/**
 * The published post slugged `home`, which `/` shows above the timeline, or
 * null when there is none. A draft, scheduled or trashed one does not count,
 * unless the request carries its valid preview token (like any permalink).
 *
 * @param string|null $preview_token The supplied preview token (e.g. $_GET['preview']).
 * @return OODBBean|null The home post bean.
 */
function find_home_post(?string $preview_token = null): ?OODBBean
{
    $visible = visible_clause();
    $home    = R::findOne('post', ' slug = ? AND ' . $visible['sql'], array_merge([HOME_SLUG], $visible['params']));
    if ($home !== null || $preview_token === null) {
        return $home;
    }

    $unpublished = R::findOne('post', ' slug = ? ', [HOME_SLUG]);

    return $unpublished !== null && preview_token_valid($unpublished, $preview_token) ? $unpublished : null;
}

/**
 * Resolves a permalink path to the post it points at.
 *
 * Recognises the permalink shapes the app mints: `/status/<id>` for status
 * posts, `/<slug>` for page-like posts and `/` for the home post. Shared by
 * the Micropub and Webmention endpoints, which both map externally supplied
 * URLs back to posts (each applies its own host policy before/after calling
 * this).
 *
 * @param string $path The URL path (e.g. from parse_url(..., PHP_URL_PATH)).
 * @return OODBBean|null The matching post bean, or null when none exists.
 */
function find_post_by_path(string $path): ?OODBBean
{
    if (preg_match('#^/status/(\d+)$#', $path, $matches)) {
        $bean = R::load('post', (int) $matches[1]);
        return $bean->id ? $bean : null;
    }

    // The path comes from a URL, so its slug is percent-encoded (permalink_path()
    // encodes it); the column holds the decoded text.
    $slug = rawurldecode(trim($path, '/'));

    // The root has no slug of its own: it is the home post's permalink.
    return R::findOne('post', ' slug = ? ', [$slug === '' ? HOME_SLUG : $slug]);
}

/**
 * Returns all automatic DB redirects sorted by from_slug.
 *
 * @return array<int, array{from_slug:string, to_url:string}>
 */
function get_all_redirects(): array
{
    $beans = R::findAll('redirect', ' ORDER BY from_slug ASC ');
    $out = [];
    foreach ($beans as $bean) {
        $out[] = [
            'from_slug' => (string) $bean->from_slug,
            'to_url'    => (string) $bean->to_url,
        ];
    }
    return $out;
}

/**
 * Deletes any redirect stored in the DB for the given slug.
 *
 * @param string $slug The from_slug to remove.
 * @return void
 */
function delete_redirect_for_slug(string $slug): void
{
    $existing = R::findOne('redirect', ' from_slug = ? ', [$slug]);
    if ($existing !== null) {
        R::trash($existing);
    }
}

/**
 * Returns the redirect destination for a given slug, or null if none exists.
 *
 * Checks manual redirections from config first, then automatic redirects stored in the DB.
 *
 * @param string $slug The URL path segment to look up.
 * @return string|null The destination URL, or null if no redirect is configured.
 */
function find_redirect(string $slug): ?string
{
    global $config;

    $redirections = $config['redirections'] ?? [];
    if (isset($redirections[$slug])) {
        $dest = $redirections[$slug];
        if (str_starts_with($dest, 'http') || str_starts_with($dest, '/')) {
            return $dest;
        }
        return '/' . $dest;
    }

    $redirect = R::findOne('redirect', ' from_slug = ? ', [$slug]);
    if ($redirect !== null) {
        return $redirect->to_url;
    }

    return null;
}

/**
 * Returns the bare slug a redirect target points at when it can chain to another
 * redirect's `from_slug`, or null when the target is terminal.
 *
 * Only an internal, single-segment target (`/slug`) can chain. External URLs,
 * multi-segment paths (`/a/b`), and the root (`/`) are terminal destinations.
 *
 * @param string $to_url The redirect's stored destination.
 * @return string|null The chainable target slug, or null when terminal.
 */
function redirect_target_slug(string $to_url): ?string
{
    if (!str_starts_with($to_url, '/')) {
        return null;
    }
    // Stored encoded (permalink_path()); slugs and from_slug values are not.
    $slug = rawurldecode(ltrim($to_url, '/'));
    if ($slug === '' || str_contains($slug, '/')) {
        return null;
    }

    return $slug;
}

/**
 * Flattens stored redirect chains so each hop points straight at its final
 * destination, breaks loops, and drops redirects whose destination no longer
 * resolves to a post. Intended to run as periodic maintenance from `/_cron`.
 *
 * - A chain `a → /b`, `b → /c` is rewritten so `a → /c` (one 301 instead of two).
 * - A loop (`a → /b`, `b → /a`) cannot resolve, so its rows are deleted.
 * - A redirect whose final single-segment destination has no post is deleted,
 *   unless a soft-deleted (trashed) post still holds that slug — it may be
 *   restored, so the redirect is kept.
 *
 * @return int The number of redirect rows rewritten or deleted.
 */
function flatten_redirects(): int
{
    $redirects = R::findAll('redirect');

    /** @var array<string, \RedBeanPHP\OODBBean> $by_from */
    $by_from = [];
    foreach ($redirects as $redirect) {
        if (is_string($redirect->from_slug) && $redirect->from_slug !== '') {
            $by_from[$redirect->from_slug] = $redirect;
        }
    }

    $delete  = [];
    $changes = 0;

    // 1. Resolve each redirect to its final destination, collecting loop members.
    foreach ($by_from as $from => $redirect) {
        $path  = [];
        $index = [];
        $node  = $from;
        $final = $redirect->to_url;
        $loop  = null;

        while (true) {
            $index[$node] = count($path);
            $path[]       = $node;
            $final        = $by_from[$node]->to_url;

            $target = redirect_target_slug((string) $by_from[$node]->to_url);
            if ($target === null || !isset($by_from[$target])) {
                break;
            }
            if (isset($index[$target])) {
                $loop = $target;
                break;
            }
            $node = $target;
        }

        if ($loop !== null) {
            for ($i = $index[$loop]; $i < count($path); $i++) {
                $delete[$path[$i]] = $by_from[$path[$i]];
            }
            continue;
        }

        if ($final !== $redirect->to_url) {
            $redirect->to_url = $final;
            R::store($redirect);
            $changes++;
        }
    }

    // 2. Drop redirects whose final destination resolves to no post, keeping
    //    those whose slug is still held by a trashed (restorable) post.
    foreach ($by_from as $from => $redirect) {
        if (isset($delete[$from])) {
            continue;
        }
        $target = redirect_target_slug((string) $redirect->to_url);
        if ($target === null) {
            continue;
        }
        if (R::findOne('post', ' slug = ? ', [$target]) === null) {
            $delete[$from] = $redirect;
        }
    }

    foreach ($delete as $redirect) {
        R::trash($redirect);
        $changes++;
    }

    return $changes;
}
