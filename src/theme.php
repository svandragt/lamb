<?php

/**
 * Theme support functions — core rendering, navigation, forms, and post helpers.
 *
 * Asset loading: theme/assets.php
 * Date/text formatting and escaping: theme/formatting.php
 * OpenGraph/preconnect meta: theme/meta.php
 */

namespace Lamb\Theme;

use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use RuntimeException;

use function Lamb\get_tags;
use function Lamb\Config\author_name;
use function Lamb\Config\is_menu_item;
use function Lamb\Http\is_valid_http_url;
use function Lamb\permalink;
use function Lamb\permalink_path;
use function Lamb\Post\body_has_tag;
use function Lamb\Post\get_tag_search_conditions;
use function Lamb\Response\public_posts_clause;

/**
 * Returns true when the user is authenticated and the bean has an ID.
 *
 * @param OODBBean $bean
 * @return bool
 */
function can_act_on(OODBBean $bean): bool
{
    return isset($bean->id, $_SESSION[SESSION_LOGIN]);
}

/**
 * Returns a delete form for the given post bean, or '' if not logged in.
 *
 * @param OODBBean $bean The post bean to delete.
 * @return string HTML delete form, or '' when the user is not authenticated.
 */
function action_delete(OODBBean $bean): string
{
    if (!can_act_on($bean)) {
        return '';
    }

    return sprintf('<form data-id="%s" class="form-delete" action="/delete/%s" method="post"><input type="submit" value="Delete"/><input type="hidden" name="csrf" value="%s" />
</form>', $bean->id, $bean->id, csrf_token());
}

/**
 * Returns a restore form for the given post bean, or '' if not logged in.
 *
 * @param OODBBean $bean The post bean to restore.
 * @return string HTML restore form, or '' when the user is not authenticated.
 */
function action_restore(OODBBean $bean): string
{
    if (!can_act_on($bean)) {
        return '';
    }

    return sprintf(
        '<form class="form-restore" action="/restore/%s" method="post">'
        . '<input type="submit" value="Restore post"/>'
        . '<input type="hidden" name="csrf" value="%s"/>'
        . '</form>',
        $bean->id,
        csrf_token()
    );
}

/**
 * Returns an edit button for the given post bean, or '' if not logged in.
 *
 * @param OODBBean $bean The post bean to edit.
 * @return string HTML button element, or '' when the user is not authenticated.
 */
function action_edit(OODBBean $bean): string
{
    if (!can_act_on($bean)) {
        return '';
    }

    return sprintf('<button class="button-edit" data-id="%s" type="button">Edit</button>', $bean->id);
}

/**
 * Returns a shareable preview link for an unpublished post, or '' when the
 * user is not logged in or the post has no valid preview token.
 *
 * @param OODBBean $bean The post bean to preview.
 * @return string HTML anchor element, or '' when not applicable.
 */
function action_preview(OODBBean $bean): string
{
    if (!can_act_on($bean)) {
        return '';
    }
    if (!\Lamb\preview_token_valid($bean, (string) $bean->preview_token)) {
        return '';
    }
    if (!\Lamb\is_unpublished($bean)) {
        return '';
    }

    $url = permalink($bean) . '?preview=' . $bean->preview_token;

    return sprintf('<a class="link-preview" href="%s">Preview</a>', escape($url));
}

/**
 * Returns the current session CSRF token, creating one if it does not exist yet.
 *
 * @return string 64-character hex CSRF token (32 random bytes) stored in the session.
 * @throws \Random\RandomException If no cryptographically secure source is available.
 */
function csrf_token(): string
{
    $_SESSION[HIDDEN_CSRF_NAME] = $_SESSION[HIDDEN_CSRF_NAME] ?? bin2hex(random_bytes(32));

    return $_SESSION[HIDDEN_CSRF_NAME];
}

/**
 * Returns an anchor wrapping a <time> element linking to the post permalink, or '' if no created date.
 *
 * @param OODBBean $bean The post bean.
 * @return string HTML anchor/time element, or '' when the bean has no created date.
 */
function date_created(OODBBean $bean): string
{
    if (!isset($bean->created)) {
        return '';
    }

    $human_created = human_time(strtotime($bean->created));

    return sprintf(
        '<a href="%1$s" class="u-url" title="Timestamp: %2$s"><time class="dt-published" datetime="%2$s">%3$s</time></a>',
        escape(permalink_path($bean)),
        escape((string) $bean->created),
        $human_created
    );
}

/**
 * Returns a representative author h-card for the configured author, or '' when
 * no author name is set.
 *
 * Emitted inside each h-entry as its `p-author` so Webmention receivers and
 * other microformats2 parsers can attribute the post to its author. For a
 * single-author blog the author's URL is the site root (ROOT_URL).
 *
 * @return string HTML anchor carrying the `p-author h-card` classes, or ''.
 */
function author_card(): string
{
    global $config;

    $name = author_name($config);
    if ($name === '') {
        return '';
    }

    return sprintf(
        '<a class="p-author h-card" href="%s">%s</a>',
        escape(ROOT_URL),
        escape($name)
    );
}

/**
 * Wraps a title in an escaped <h1> for HTML output, or returns it as plain text.
 *
 * The shared formatting rule behind site_title()/page_title(): escaping only
 * applies on the HTML path, since plain-text callers (e.g. <title>) escape at
 * their own output site.
 *
 * @param string $title The raw title text.
 * @param string $type  Output format: 'html' wraps in <h1>, anything else returns plain text.
 * @return string HTML or plain-text title.
 */
function wrap_title(string $title, string $type): string
{
    if ($type !== 'html') {
        return $title;
    }
    return sprintf('<h1>%s</h1>', escape($title));
}

/**
 * Returns the site title as an <h1> element, or plain text when $type !== 'html'.
 *
 * @param string $type Output format: 'html' (default) wraps in <h1>, anything else returns plain text.
 * @return string HTML or plain-text site title.
 */
function site_title($type = 'html'): string
{
    global $config;

    return wrap_title($config['site_title'], $type);
}

/**
 * Returns the current page title (from $data['title']) as an <h1>, or plain text when $type !== 'html'.
 * Falls back to the site title when no page title is set.
 *
 * @param string $type Output format: 'html' (default) wraps in <h1>, anything else returns plain text.
 * @return string HTML or plain-text page title.
 */
function page_title(string $type = 'html'): string
{
    global $config;
    global $data;

    $title = $config['site_title'];
    if (!empty($data['title'])) {
        $title = $data['title'];
    }

    return wrap_title($title, $type);
}

/**
 * Returns the current page intro (from $data['intro']) wrapped in a <p>, or '' if not set.
 *
 * @return string HTML paragraph containing the intro text, or '' when no intro is available.
 */
function page_intro(): string
{
    global $data;
    if (!isset($data['intro'])) {
        return '';
    }

    return sprintf('<p>%s</p>', $data['intro']);
}

/**
 * Returns posts that share hashtags with the given body text.
 *
 * @param string $body       Post body Markdown text to extract hashtags from.
 * @param int    $exclude_id Post ID to exclude from results.
 * @return array{posts: list<OODBBean>} Associative array with a 'posts' key containing matching OODBBean objects.
 */
function related_posts(string $body, int $exclude_id = 0): array
{
    $tags = get_tags($body);

    return ['posts' => get_posts_by_tags($tags, $exclude_id)];
}

/**
 * How many rows a related-posts lookup reads per query, and how many it will
 * read in total for one tag before giving up.
 *
 * The LIKE condition is a superset of a real tag match — body_has_tag() is what
 * decides — so the query cannot simply LIMIT to the number of posts wanted: a
 * page of rows can be filtered away entirely. It read every matching row
 * instead, which on a common tag meant loading the whole archive to show ten
 * links: 58 MB for one post page at 8,000 posts sharing a tag, and at 20,000 a
 * fatal "Allowed memory size of 134217728 bytes exhausted" against the images'
 * default 128M limit. Reading a page at a time keeps that flat.
 *
 * The scan cap is the same trade OUTBOX_SCAN_LIMIT makes: far more rows than a
 * real tag needs before it has ten survivors, so in practice it is never
 * reached, and a pathological tag costs a bounded read instead of the archive.
 */
const RELATED_TAG_BATCH = 50;
const RELATED_SCAN_LIMIT = 500;

/**
 * Finds all posts that contain at least one of the given tags, ordered by created date descending.
 *
 * @param list<string> $tags List of tag strings to search for.
 * @param int   $exclude_id Post ID to exclude from results (e.g. the current post).
 * @param int   $limit      Maximum number of posts to return.
 * @return list<OODBBean> Unique OODBBean post objects matching any of the tags.
 */
function get_posts_by_tags(array $tags, int $exclude_id = 0, int $limit = 10): array
{
    $related_posts = [];
    foreach ($tags as $tag) {
        $conditions = get_tag_search_conditions($tag);
        // public_posts_clause(), not visible_clause(): related posts appear on
        // public permalinks and must also exclude menu pages.
        $visible = public_posts_clause();
        $sql = '(' . $conditions['sql'] . ') AND' . $visible['sql'];
        $params = array_merge($conditions['params'], $visible['params']);
        if ($exclude_id > 0) {
            $sql .= ' AND id != ?';
            $params[] = $exclude_id;
        }
        $sql .= ' ORDER BY created DESC LIMIT ? OFFSET ?';

        $scanned = 0;
        while (count($related_posts) < $limit && $scanned < RELATED_SCAN_LIMIT) {
            $batch = min(RELATED_TAG_BATCH, RELATED_SCAN_LIMIT - $scanned);
            $tag_posts = R::find('post', $sql, array_merge($params, [$batch, $scanned]));
            if (count($tag_posts) === 0) {
                break;
            }
            $scanned += count($tag_posts);
            foreach ($tag_posts as $tag_post) {
                if (!body_has_tag($tag, (string) $tag_post->body)) {
                    continue;
                }
                $related_posts[$tag_post->id] = $tag_post;
            }
        }
        if (count($related_posts) >= $limit) {
            break;
        }
    }

    // Each tag's own rows arrive created-DESC from SQL, but merging tag by tag
    // leaves the *combined* list ordered by which tag matched first, not by
    // date — a post found only via the second tag lands after every post the
    // first tag matched, however new it is. Re-sort the merged set so the
    // promised created-DESC order holds across tags too.
    $posts = array_values($related_posts);
    usort($posts, static fn(OODBBean $a, OODBBean $b): int => strcmp((string) $b->created, (string) $a->created));

    return array_slice($posts, 0, $limit);
}

/**
 * Returns a linked title anchor for the given post bean, or '' if the bean has no title.
 *
 * @param OODBBean $bean The post bean.
 * @return string HTML anchor element wrapping the post title, or ''.
 */
function title_link(OODBBean $bean): string
{
    if (empty($bean->title)) {
        return '';
    }
    // The permalink carries the slug, which is stored close to verbatim
    // (sanitize_explicit_slug() only strips leading slashes), so escape it like
    // any other value going into an attribute.
    return sprintf(
        '<a class="p-name title-link" href="%s">%s</a>',
        escape(permalink($bean)),
        escape($bean->title)
    );
}

/**
 * Returns a "Via <a>" attribution link for feed-ingested posts, or '' for regular posts.
 * Prefers $bean->source_url; falls back to the feed URL from config.
 *
 * @param OODBBean $bean The post bean.
 * @return string HTML attribution link, or '' when the bean has no feed_name.
 */
function link_source(OODBBean $bean): string
{
    global $config;

    if (!isset($bean->feed_name)) {
        return '';
    }
    // Core, not the feed reader: a feed post keeps its attribution without it.
    $feeds = \Lamb\Config\feed_urls($config ?? []);

    $url = $bean->source_url ?? $feeds[$bean->feed_name] ?? '';

    // escape() doesn't cover URL schemes and source_url is feed-supplied. See
    // theme/README.md ("Escaping is per-context, not per-file").
    if (!is_valid_http_url($url)) {
        return sprintf('Via %s', escape($bean->feed_name));
    }

    return sprintf('Via <a href="%s" title="View %s">%s</a>', escape($url), escape($bean->feed_name), escape($bean->feed_name));
}

/**
 * Returns "Also on: <a u-syndication>" links for posts with syndicated-to targets, or '' when absent.
 *
 * @param OODBBean $bean The post bean.
 * @return string HTML syndication links, or '' when none are recorded.
 */
function syndication_links(OODBBean $bean): string
{
    $raw = (string) ($bean->syndicated_to ?? '');
    if ($raw === '') {
        return '';
    }
    global $config;
    // The micropub module's section: without it, a stored `syndicate_to = x` stays a string.
    $targets = is_array($config['syndicate_to'] ?? null) ? $config['syndicate_to'] : [];
    $links = [];
    foreach (preg_split('/\s+/', trim($raw)) ?: [] as $uid) {
        // Same reasoning as link_source() above: escape() doesn't cover URL
        // schemes, and syndicated_to can be set by a Micropub client holding
        // just `create` scope. See theme/README.md ("Escaping is per-context").
        if ($uid === '' || !is_valid_http_url($uid)) {
            continue;
        }
        $name = $targets[$uid] ?? (parse_url($uid, PHP_URL_HOST) ?: $uid);
        $links[] = '<a class="u-syndication" href="' . escape($uid) . '" rel="syndication">'
            . escape((string) $name) . '</a>';
    }
    if (empty($links)) {
        return '';
    }
    return '<small>Also on: ' . implode(', ', $links) . '</small>';
}

/**
 * Returns true when a post-list row should be hidden for being a menu page —
 * a post pinned in [menu_items] and reachable from the nav instead of the
 * chronological stream.
 *
 * Public listings already exclude menu pages in SQL (public_posts_clause());
 * this is the backstop for owner-only views that deliberately query
 * everything (drafts, trash, scheduled). Never hides on a permalink
 * ($template === 'status'): there the menu page *is* the requested post, so
 * hiding it would render an empty page.
 *
 * The single definition shared by render_post_list() (the 2026 theme) and
 * the base theme's parts/_items.php, which each hand-copied this check
 * before (#731).
 *
 * @param string|null $template The current template name.
 * @param OODBBean    $bean     The post bean being considered for the listing.
 * @return bool
 */
function is_hidden_menu_item(?string $template, OODBBean $bean): bool
{
    return $template !== 'status' && is_menu_item((string) ($bean->slug ?? ''));
}

/**
 * Renders the post-list loop used by the 2026 theme's _items.php.
 *
 * Wraps the posts in <ul>/<li> when there is more than one, skips menu pages
 * outside their own permalink, and prints each post as an h-entry.
 *
 * A stable theme helper: custom themes copied from the 0.16 2024 and 2026
 * themes call it with `false` and `true`, so both behaviours stay.
 *
 * @param bool $hide_author Hide the per-post author visually (the default) instead of showing it inline.
 * @return void
 */
function render_post_list(bool $hide_author = true): void
{
    global $data;
    global $template;

    // Column positions below intentionally mirror the original per-theme
    // _items.php templates: the leading whitespace of any line adjacent to a
    // PHP tag is part of the rendered HTML, so it cannot be re-indented for
    // being nested inside a function without changing the output.
    if (empty($data['posts'])) :
        // Search and tag pages set $data['intro'] ("No results found.") which
        // already states the empty case; skip our own message then so the two
        // don't double up.
        if (empty($data['intro'])) :
            ?><p>Sorry no items found.</p>
    <?php // phpcs:ignore Generic.WhiteSpace.ScopeIndent.Incorrect -- leading whitespace here is literal output, preserved from the pre-extraction template
        endif;
    else :
        // Wrap the list in <ul>/<li> only when there is more than one post, so a
        // single post renders as a bare <article>. Computed once; the menu-item
        // skip below uses `continue`, so this matches the pre-extraction total.
        $is_list = count($data['posts']) > 1;
        if ($is_list) :
            echo '<ul>';
        endif;
        foreach ($data['posts'] as $bean) :
            /** @var \RedBeanPHP\OODBBean $bean */
            if (is_hidden_menu_item($template, $bean)) :
                continue;
            endif;
            if ($is_list) :
                echo '<li>';
            endif;

            ?>

        <article class="h-entry" data-post-id="<?= (int) $bean->id ?>" itemscope itemtype="https://schema.org/BlogPosting">
            <header>
                <?php // On a post page the h1 already shows the title, and the
                      // stylesheet hides this h2 — but the h-entry still needs a
                      // p-name, so the element is emitted and hidden rather than
                      // skipped. Same expression as the base theme.
                ?>
                <?php if (!empty($bean->title)) : ?>
                    <h2><?= $template !== 'status' ? title_link($bean) : '<span class="p-name">' . escape($bean->title) . '</span>' ?></h2>
                <?php endif; ?>
                <div class="meta">
                    <?= ($hide_author
                        ? '<span itemprop="author" class="screen-reader-text">' . author_card() . '</span>'
                        : '<span itemprop="author">' . author_card() . '</span> @') . "\n" ?>
                    <?= date_created($bean) ?>
                </div>
            </header>
            <?= the_reply_context($bean) ?>
            <?php // List view renders the post title at h2, so the body's top heading sits at h3; otherwise h2 under the site h1. ?>
            <div class="e-content"><?= anchor_headings($bean->transformed, ($template !== 'status' && !empty($bean->title)) ? 3 : 2) ?></div>
            <?= syndication_links($bean) ?>

            <?php if (isset($_SESSION[SESSION_LOGIN])) : ?>
                <small><?= link_source($bean) ?> <?= action_preview($bean) ?> <?= action_edit($bean) ?> <?= \Lamb\is_deleted($bean) ? action_restore($bean) : action_delete($bean) ?></small>
            <?php endif; ?>
        </article>
        <?php // phpcs:ignore Generic.WhiteSpace.ScopeIndent.Incorrect -- leading whitespace here is literal output, preserved from the pre-extraction template
            if ($is_list) :
                echo '</li>';
            endif;
        endforeach;
        if ($is_list) :
            echo '</ul>';
        endif;
    endif;
}

/**
 * Includes a theme part file, falling back to the base theme and then to the
 * modules' template directories (see part_path()).
 *
 * @param string $name Part name without extension (e.g. 'home', '_items').
 * @param string $dir  Subdirectory within the theme folder. Defaults to 'parts'. Pass '' for top-level files.
 * @return void
 * @throws RuntimeException When no theme or module provides the part.
 */
function part(string $name, string $dir = 'parts'): void
{
    $filename = part_path($name, $dir, THEME_DIR);
    if ($filename === null) {
        throw new RuntimeException('unreadable part: ' . sanitize_filename($name));
    }

    require $filename;
}

/**
 * Finds a part file: the active theme first, then the base theme (the complete
 * core part library), then each directory a module adds through the
 * `theme.part_dirs` filter, laid out like a theme (`<dir>/parts/<name>.php`).
 *
 * A module's templates come last, so a theme overrides one by shipping a part
 * of the same name.
 *
 * @param string $name      Part name without extension.
 * @param string $dir       Subdirectory within the theme folder, or '' for top-level files.
 * @param string $theme_dir The active theme's directory, with a trailing slash.
 * @return string|null The readable file, or null when nothing provides the part.
 */
function part_path(string $name, string $dir, string $theme_dir): ?string
{
    $name = sanitize_filename($name);
    $dir = $dir === '' ? '' : sanitize_filename($dir) . '/';
    $relative = "$dir$name.php";
    foreach ([rtrim($theme_dir, '/'), __DIR__ . '/themes/base'] as $root) {
        if (is_readable("$root/$relative")) {
            return "$root/$relative";
        }
    }
    $module_dirs = \Lamb\Hooks\apply_filters_safely('theme.part_dirs', [], '\Lamb\Hooks\is_string_list');
    foreach ($module_dirs as $root) {
        if (is_readable(rtrim($root, '/') . "/$relative")) {
            return rtrim($root, '/') . "/$relative";
        }
    }

    return null;
}

/**
 * Returns <li><a> HTML for each label=>url pair, or '' when the array is empty.
 *
 * @param array<string, string> $nav_items
 * @return string Newline-separated HTML list item strings.
 */
function li_items(array $nav_items): string
{
    if (empty($nav_items)) {
        return '';
    }
    $format = '<li><a href="%s">%s</a></li>';
    $items = [];
    foreach ($nav_items as $label => $url) {
        // Any URI with a scheme (http:, https:, mailto:, tel:, ...) or a
        // root-relative path is used as-is; a bare slug gets ROOT_URL prefixed.
        // str_starts_with($url, 'http') alone missed mailto:/tel: links, which
        // footer_items documents as a valid entry ("social links" etc.) — those
        // got ROOT_URL wrongly prefixed onto them, producing a dead link.
        if (parse_url($url, PHP_URL_SCHEME) !== null || str_starts_with($url, '/')) {
            $items[] = sprintf($format, escape($url), escape($label));
        } else {
            $items[] = sprintf($format, ROOT_URL . '/' . escape($url), escape($label));
        }
    }

    return implode(PHP_EOL, $items);
}

/**
 * Returns <li><a> HTML for each item in $config['menu_items'], or '' when none are configured.
 *
 * @return string Newline-separated HTML list item strings.
 */
function li_menu_items(): string
{
    global $config;

    return li_items((array) ($config['menu_items'] ?? []));
}

/**
 * Returns <li><a> HTML for each item in $config['footer_items'], or '' when none are configured.
 *
 * @return string Newline-separated HTML list item strings.
 */
function li_footer_items(): string
{
    global $config;

    return li_items((array) ($config['footer_items'] ?? []));
}

/**
 * Strips any character that is not alphanumeric, a hyphen, or an underscore from a filename string.
 *
 * @param string $filename The filename to sanitize.
 * @return string Sanitized filename safe for use in file paths.
 */
function sanitize_filename($filename): string
{
    $filename = preg_replace('/[^a-zA-Z0-9-_]/', '_', $filename);

    return (string)$filename;
}

/**
 * Themes that no longer ship, each mapped to the theme that renders in its place.
 *
 * Read by resolve_theme().
 */
const RETIRED_THEMES = ['2024' => '2026'];

/**
 * Resolves the configured theme to a name that actually has a directory under `src/themes/`.
 *
 * Falls back to $fallback for anything that doesn't resolve to a real theme
 * directory: no `theme` key (null), a `[theme]` section header (which
 * normalize_config() drops before this is ever called), a typo saved at
 * /settings, or a custom theme whose directory was since deleted. This is a
 * live check rather than a stored migration, so it also covers the historical
 * pre-#289 name (`default`, before `src/themes/default` was renamed to
 * `src/themes/base`) without needing to know that name specifically.
 *
 * A removed theme name (RETIRED_THEMES) resolves to its replacement even when
 * its old directory remains. A tarball upgrade leaves that directory behind,
 * and its stylesheet and parts are out of date and no longer maintained.
 *
 * sanitize_filename() runs first and is what closes the path-traversal and
 * stored-XSS surface (see src/index.php) — this function only adds the
 * existence check on top of it.
 *
 * @param mixed $configured The raw `theme` config value.
 * @param string $fallback The theme to use when $configured names no existing directory.
 * @return string The sanitized name of an existing theme directory.
 */
function resolve_theme(mixed $configured, string $fallback = 'base'): string
{
    $name = is_scalar($configured) ? sanitize_filename((string) $configured) : '';
    $name = RETIRED_THEMES[$name] ?? $name;

    return $name !== '' && is_dir(ROOT_DIR . '/themes/' . $name) ? $name : $fallback;
}

/**
 * Returns the markup for a file-picker control that hands picked files to
 * upload-image.js, which uploads them the same way as a drag-and-drop or
 * paste.
 *
 * The input has no name attribute on purpose: it must never attach its value
 * to the surrounding form's own submission, since JS uploads it separately.
 *
 * accept is a generic wildcard, not a specific extension list: iOS Safari
 * only transcodes an HEIC photo to JPEG when accept is generic, handing over
 * raw HEIC otherwise — which safe_upload_extension() would reject.
 *
 * @param string $id Element id, shared between the label's for and the input
 *                    (distinct per form so two forms on one page don't clash).
 * @return string
 */
function attach_image_control(string $id): string
{
    $id = escape($id);

    return <<<HTML
        <label for="{$id}" class="attach-image">Attach photo</label>
        <input type="file" id="{$id}" class="attach-image-input" multiple accept="image/*,video/*">
        HTML;
}

/**
 * Renders the quick-post entry form. Does nothing when the user is not logged in.
 *
 * @return void
 */
function the_entry_form(): void
{
    if (isset($_SESSION[SESSION_LOGIN])) : ?>
        <section class="entry-form">
            <form id="entry" method="post" action="/" enctype="multipart/form-data">
                <label>
                    <textarea placeholder="What's happening?" name="contents" required><?= preload_text() ?></textarea>
                </label>
                <?= attach_image_control('attach-entry') ?>
                <input type="submit" name="submit" value="<?= SUBMIT_CREATE ?>">
                <input type="hidden" name="<?= HIDDEN_CSRF_NAME ?>" value="<?= csrf_token() ?>"/>
            </form>
        </section>
        <?php
    endif;
}

/**
 * Returns the HTML for the admin toolbar shown to logged-in users.
 * Injected theme-agnostically after <body> via output buffering in index.php.
 *
 * @return string
 */
function admin_toolbar_html(): string
{
    $drafts    = \Lamb\Response\count_drafts();
    $scheduled = \Lamb\Response\count_scheduled();
    $trash     = \Lamb\Response\count_trash();

    $draftsLabel    = 'Drafts'    . ($drafts > 0 ? " ($drafts)" : '');
    $scheduledLabel = 'Scheduled' . ($scheduled > 0 ? " ($scheduled)" : '');
    $trashLabel     = 'Trash'     . ($trash  > 0 ? " ($trash)"  : '');

    $scheduledLink = $scheduled > 0
        ? '<a href="/scheduled">' . escape($scheduledLabel) . '</a>'
        : '';

    // Modules add their own links (Webmention's "Mentions (N)"), as HTML they escape.
    $moduleLinks = implode('', \Lamb\Hooks\apply_filters_safely('admin.toolbar_links', [], \Lamb\Hooks\is_string_list(...)));

    return '<div id="admin-toolbar">'
        . '<a href="/drafts">'   . escape($draftsLabel) . '</a>'
        . $scheduledLink
        . $moduleLinks
        . '<a href="/trash">'    . escape($trashLabel)  . '</a>'
        . '<a href="/settings">Settings</a>'
        . '<a href="' . escape(FEEDBACK_DISCUSSION_URL) . '" target="_blank">Feedback</a>'
        . '<a href="' . DOCS_URL . '" target="_blank">Help</a>'
        . '<a href="/logout">Logout</a>'
        . '</div>'
        . '<style>'
        . '#admin-toolbar{'
        . 'position:sticky;top:0;z-index:9999;'
        . 'display:flex;flex-wrap:wrap;gap:.25rem 1rem;align-items:center;'
        . 'padding:.4rem 1rem;'
        . 'background:#1a1a1a;color:#fff;font-size:.85rem;'
        . '}'
        . '#admin-toolbar a{color:#ccc;text-decoration:none;}'
        . '#admin-toolbar a:hover{color:#fff;}'
        . '#admin-toolbar a:nth-last-child(2){margin-left:auto;}'
        . '</style>';
}
