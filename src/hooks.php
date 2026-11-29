<?php

/**
 * The hook API: the one seam optional features plug into.
 *
 * Two kinds of hook share a registry:
 *  - an action runs callbacks for their side effects (do_action());
 *  - a filter threads a value through callbacks and returns the result
 *    (apply_filters()).
 *
 * Callbacks run by ascending priority, then registration order. Core code
 * fires hooks; modules (src/modules/<name>/module.php) only register them, so
 * removing a module's directory removes the feature without touching core.
 *
 * Hooks fired by core:
 *  - post.saving (action, OODBBean $bean, array $context) — inside the save's
 *    transaction, before the first store; set fields written with the row.
 *    finalize_slug() may still change the slug and body after it. $context is
 *    Post\save()'s: `notify` for a save that announces the post, `author_edit`
 *    for one the author made through the edit form.
 *  - post.trashing, post.restoring (action, int $post_id) — inside the trash
 *    or restore transaction, after the row is stored.
 *    These three are NOT fired safely: a callback that throws rolls the write
 *    back, and the caller sees a failed write (RedException\SQL). They run
 *    while the database write lock is held: keep them short, no network I/O.
 *  - post.created, post.updated, post.published (action, OODBBean $bean)
 *  - post.notifiable (filter, bool $notifiable, OODBBean $post) — whether a
 *    post that is not a draft may notify others (Webmention, WebSub); return
 *    false for someone else's content (the feed reader's feed items). Read by
 *    Lamb\is_notifiable(). The bean may carry only some columns, so add the
 *    same rule to post.notifiable_sql. A callback that throws is logged and
 *    the post is not notified; the save itself goes ahead.
 *  - post.notifiable_sql (filter, list<string> $conditions, called with []) —
 *    post.notifiable as SQL conditions without bound parameters, ANDed by
 *    Lamb\notifiable_clause(). Name a column only while the table has it.
 *    Not fired safely: a callback that throws fails the query (the WebSub
 *    and Webmention cron steps log it), so nothing is notified.
 *  - post.attribution (filter, string $html, OODBBean $bean, called with '') —
 *    escaped HTML crediting the post's source, which Theme\attribution() prints
 *    (the feed reader's "Via <feed>"). Fired safely.
 *  - routes.register (action, $action, $lookup, $sublookup) — call
 *    Route\register_route() here to add routes.
 *  - http.link_headers (filter, list<string> $links) — `Link:` header values.
 *  - theme.head (action) — fired inside each theme's <head> with
 *    do_action_safely(); echo extra tags (the micropub module's discovery link).
 *  - theme.after_content (action) — fired after the main content in each theme
 *    with render_safely(); echo what follows it (Webmention's received mentions).
 *  - theme.after_home_post (action, OODBBean $home_post) — fired by the base
 *    theme's home part right after the post slugged `home` (first page only)
 *    with render_safely(); echo what follows it.
 *  - content.timestamp (filter, int $timestamp) — the newest content change, for
 *    the anonymous pages' ETag/Last-Modified; return a later one when a module's
 *    own content changed. Fired safely; a lower value is ignored.
 *  - theme.after_entry_content (action, OODBBean $bean) — fired after each
 *    post's e-content in each theme's post list with render_safely(); echo
 *    what follows the post body (Micropub's "Also on" syndication links).
 *  - theme.part_dirs (filter, list<string> $dirs, called with []) — directories
 *    laid out like a theme (`<dir>/parts/<name>.php`) that Theme\part() searches
 *    after the active and base themes, so a module ships its own templates and
 *    a theme overrides one by shipping a part of the same name. Fired safely.
 *  - admin.toolbar_links (filter, list<string> $links) — escaped HTML links for
 *    the logged-in admin toolbar.
 *  - feed.hubs (filter, list<string> $hubs, array $config) — WebSub hub URLs
 *    advertised in the Atom and JSON feeds.
 *  - render.code_block (filter, string $html) — one fenced code block of a post
 *    being rendered, as `<pre><code …>…</code></pre>` HTML.
 *  - export.post_fields (filter, array<string, scalar|null> $fields,
 *    OODBBean $post, called with []) — a module's own fields for the post's
 *    entry in a Lamb export manifest (the feed reader's feed_locked,
 *    feed_name and feeditem_uuid). They sit between `post_version` and `source_url`; a
 *    field named like a core key, with an unsafe name or a non-scalar, INF or
 *    NAN value is
 *    logged and skipped. Not fired safely: a callback that throws fails the
 *    export.
 *  - restore.post (action, OODBBean $post, array $item) — a Lamb restore
 *    (or --replace) applying a manifest entry, after core set its own fields
 *    and before the save; write your columns from what export.post_fields
 *    exported, clearing them when $item lacks them. $item is untrusted. Not
 *    fired safely: a callback that throws stops the restore run before that
 *    post is saved, as a failed save does; earlier posts stay restored.
 *  - import.sources (action) — fired by bin/lamb only; call
 *    Import\register_source() here to add a `bin/lamb import` source.
 *  - db.schema (filter, called with []) — return only your own tables or columns,
 *    table => [column => TEXT|INTEGER|REAL]; Bootstrap\schema() merges them,
 *    core's columns win. Modules load before the database is opened, so a
 *    module must not touch it at load.
 *  - db.post_indexes (filter, called with []) — return index name => post column.
 *  - data.migrate (filter, list<string> $lines, bool $dry_run) — a module's data
 *    migrations; return one report line per step. Not fired safely: a
 *    migration that throws fails the run.
 *  - settings.data (filter, array $data) — the /settings template data; add
 *    keys for a module's panel. Fired safely.
 *  - settings.fields (filter, array<string, array> $fields) — add your own
 *    settings, INI key => declaration (`type` text|checkbox|section, `label`,
 *    `help` HTML, `group` fieldset legend, `ini` default text, `placeholder`,
 *    `inputmode`, `rows`). They join the default INI, the config shape schema
 *    and the /settings form; see Config\module_settings() and
 *    modules/README.md. Fired safely, on every config read: no I/O.
 *  - cron.fetch (action, callable(string): void $output) — the slow part of a
 *    /_cron run (the feed crawl), before the run watermark; fired safely.
 *  - cron.run (action, callable(string): void $output) — work for each /_cron
 *    run, after the feeds are crawled; write result lines to $output.
 */

namespace Lamb\Hooks;

const DEFAULT_PRIORITY = 10;

/**
 * The hook registry: hook name => priority => list of callbacks.
 *
 * @return array<string, array<int, list<callable>>> The mutable registry.
 */
function &registry(): array
{
    static $hooks = [];

    return $hooks;
}

/**
 * Registers a callback on a hook.
 *
 * @param string   $hook     The hook name.
 * @param callable $callback The callback.
 * @param int      $priority Lower runs earlier.
 * @return void
 */
function add(string $hook, callable $callback, int $priority = DEFAULT_PRIORITY): void
{
    $hooks = &registry();
    $hooks[$hook][$priority][] = $callback;
    ksort($hooks[$hook]);
}

/**
 * Registers a callback unless it is already on the hook, so wiring that may run
 * twice (a test, a second entry point) never doubles a callback.
 *
 * @param string   $hook     The hook name.
 * @param callable $callback The callback.
 * @param int      $priority Lower runs earlier.
 * @return void
 */
function add_unique(string $hook, callable $callback, int $priority = DEFAULT_PRIORITY): void
{
    if (!in_array($callback, callbacks($hook), true)) {
        add($hook, $callback, $priority);
    }
}

/**
 * Registers an action callback. Alias of add(), named for the call site.
 *
 * @param string   $hook     The hook name.
 * @param callable $callback fn(mixed ...$args): void.
 * @param int      $priority Lower runs earlier.
 * @return void
 */
function add_action(string $hook, callable $callback, int $priority = DEFAULT_PRIORITY): void
{
    add($hook, $callback, $priority);
}

/**
 * Registers a filter callback. Alias of add(), named for the call site.
 *
 * @param string   $hook     The hook name.
 * @param callable $callback fn(mixed $value, mixed ...$args): mixed.
 * @param int      $priority Lower runs earlier.
 * @return void
 */
function add_filter(string $hook, callable $callback, int $priority = DEFAULT_PRIORITY): void
{
    add($hook, $callback, $priority);
}

/**
 * Returns a hook's callbacks in the order they run.
 *
 * @param string $hook The hook name.
 * @return list<callable> The callbacks.
 */
function callbacks(string $hook): array
{
    $by_priority = registry()[$hook] ?? [];

    return $by_priority === [] ? [] : array_merge(...array_values($by_priority));
}

/**
 * Whether any callback is registered on a hook.
 *
 * @param string $hook The hook name.
 * @return bool True when at least one callback is registered.
 */
function has(string $hook): bool
{
    return isset(registry()[$hook]);
}

/**
 * Runs every callback on an action hook.
 *
 * @param string $hook    The hook name.
 * @param mixed  ...$args Passed to each callback.
 * @return void
 */
function do_action(string $hook, mixed ...$args): void
{
    foreach (callbacks($hook) as $callback) {
        $callback(...$args);
    }
}

/**
 * Runs every callback on an action hook, logging and skipping any that throw
 * (a broken module file included), so one module cannot stop the others or
 * the caller.
 *
 * @param string $hook    The hook name.
 * @param mixed  ...$args Passed to each callback.
 * @return int The number of callbacks that threw.
 */
function do_action_safely(string $hook, mixed ...$args): int
{
    $failures = 0;
    foreach (callbacks($hook) as $callback) {
        try {
            $callback(...$args);
        } catch (\Throwable $e) {
            $failures++;
            log_failure($hook, $e);
        }
    }

    return $failures;
}

/**
 * Runs every callback on an action hook that prints HTML, buffering each one: a
 * callback that throws is logged and whatever it printed is discarded, so it
 * cannot leave half-written markup in the page.
 *
 * @param string $hook    The hook name.
 * @param mixed  ...$args Passed to each callback.
 * @return void
 */
function render_safely(string $hook, mixed ...$args): void
{
    foreach (callbacks($hook) as $callback) {
        $level = ob_get_level();
        ob_start();
        try {
            $callback(...$args);
        } catch (\Throwable $e) {
            // Any buffers the callback opened and left open go too.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            log_failure($hook, $e);
            continue;
        }
        while (ob_get_level() > $level) {
            ob_end_flush();
        }
    }
}

/**
 * Threads a value through every callback on a filter hook, skipping a callback
 * that throws or returns a value $is_valid rejects. The value then passes on as
 * that callback received it, so one broken module cannot undo the others.
 *
 * @param string   $hook     The hook name.
 * @param mixed    $value    The value to filter.
 * @param callable $is_valid fn(mixed $value): bool, true for an acceptable result.
 * @param mixed    ...$args  Extra context passed to each callback.
 * @return mixed The filtered value.
 */
function apply_filters_safely(string $hook, mixed $value, callable $is_valid, mixed ...$args): mixed
{
    foreach (callbacks($hook) as $callback) {
        try {
            $filtered = $callback($value, ...$args);
        } catch (\Throwable $e) {
            log_failure($hook, $e);
            continue;
        }
        if (!$is_valid($filtered)) {
            error_log(sprintf('%s callback returned an invalid %s; skipped.', $hook, get_debug_type($filtered)));
            continue;
        }
        $value = $filtered;
    }

    return $value;
}

/**
 * Whether a value is a list of strings, the shape list-valued filters return.
 *
 * @param mixed $value The value to check.
 * @return bool True for a list of strings.
 */
function is_string_list(mixed $value): bool
{
    return is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value;
}

/**
 * Logs a hook callback that threw.
 *
 * @param string     $hook The hook name.
 * @param \Throwable $e    What it threw.
 * @return void
 */
function log_failure(string $hook, \Throwable $e): void
{
    error_log(sprintf(
        '%s callback failed: %s: %s in %s:%d',
        $hook,
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));
}

/**
 * Threads a value through every callback on a filter hook.
 *
 * @param string $hook    The hook name.
 * @param mixed  $value   The value to filter.
 * @param mixed  ...$args Extra context passed to each callback.
 * @return mixed The filtered value.
 */
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    foreach (callbacks($hook) as $callback) {
        $value = $callback($value, ...$args);
    }

    return $value;
}

/**
 * Clears callbacks: one hook's, or every hook's. For test isolation;
 * production wiring runs once per request.
 *
 * @param string|null $hook The hook to clear, or null for all.
 * @return void
 */
function reset(?string $hook = null): void
{
    $hooks = &registry();
    if ($hook === null) {
        $hooks = [];
        return;
    }
    unset($hooks[$hook]);
}

/**
 * Loads every module under a directory.
 *
 * A module is a directory holding `module.php`, which returns a callable that
 * registers the module's hooks. Modules load in directory-name order, each at
 * most once per process. A module that fails to load is logged and skipped, and
 * any hooks it registered before failing are removed, so one broken module
 * cannot stop the others from loading. Callbacks that throw later are the
 * caller's to contain.
 *
 * @param string $dir The modules directory.
 * @return list<string> The names of the loaded modules.
 */
function load_modules(string $dir): array
{
    $seen = &module_registry();

    $files = glob(rtrim($dir, '/') . '/*/module.php') ?: [];
    usort($files, static fn(string $a, string $b): int => strcmp(basename(dirname($a)), basename(dirname($b))));
    $loaded = [];
    foreach ($files as $file) {
        $key = realpath($file) ?: $file;
        if (array_key_exists($key, $seen)) {
            continue;
        }
        $seen[$key] = null;
        $hooks_before = registry();
        try {
            // In its own scope, so a module's variables cannot overwrite the loader's.
            $register = (static fn(string $module_file): mixed => require $module_file)($file);
            if (!is_callable($register)) {
                error_log(sprintf('Module %s did not return a callable; skipped.', $file));
                continue;
            }
            $render_hooks = render_hook_count();
            $register();
            if (render_hook_count() !== $render_hooks) {
                $renders = &render_module_registry();
                $renders[basename(dirname($file))] = true;
            }
        } catch (\Throwable $e) {
            error_log(sprintf('Module %s failed to load: %s: %s', $file, $e::class, $e->getMessage()));
            $hooks = &registry();
            $hooks = $hooks_before;
            continue;
        }
        $loaded[] = $seen[$key] = basename(dirname($file));
    }

    return $loaded;
}

/**
 * Every module file load_modules() has tried this process, by real path, with
 * the module's name once it loaded (null when it failed).
 *
 * @return array<string, string|null> The mutable registry.
 */
function &module_registry(): array
{
    static $seen = [];

    return $seen;
}

/**
 * The names of the modules that loaded this process, sorted.
 *
 * @return list<string> Module names.
 */
function loaded_modules(): array
{
    $names = array_values(array_filter(module_registry(), 'is_string'));
    sort($names);

    return $names;
}

/**
 * Modules that registered a `render.*` hook while loading, keyed by name.
 *
 * @return array<string, true> The mutable registry.
 */
function &render_module_registry(): array
{
    static $renders = [];

    return $renders;
}

/**
 * The names of the loaded modules that change how posts render (they register
 * a `render.*` hook), sorted. Stored post HTML depends on exactly these.
 *
 * @return list<string> Module names.
 */
function render_modules(): array
{
    $names = array_values(array_intersect(loaded_modules(), array_keys(render_module_registry())));
    sort($names);

    return $names;
}

/**
 * The number of callbacks registered on `render.*` hooks.
 *
 * @return int The callback count.
 */
function render_hook_count(): int
{
    $count = 0;
    foreach (array_keys(registry()) as $hook) {
        if (str_starts_with($hook, 'render.')) {
            $count += count(callbacks($hook));
        }
    }

    return $count;
}
