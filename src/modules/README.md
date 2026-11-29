# Modules

Optional features that plug into core through the hook API (`src/hooks.php`).
Core fires hooks; a module only registers callbacks, so deleting a module's
directory removes the feature without touching core.

## Shape

```
src/modules/<name>/module.php
```

`module.php` returns a callable that registers the module's hooks.
`Hooks\load_modules()` runs it once per request, before the database is
opened, in directory-name order.

```php
<?php

namespace Lamb\Modules\Example;

use Lamb\Hooks;
use Lamb\Route;

return static function (): void {
    Hooks\add_action('routes.register', static function (): void {
        Route\register_route('hello', __NAMESPACE__ . '\\respond_hello');
    });
    Hooks\add_filter('http.link_headers', static fn(array $links): array =>
        [...$links, '<https://example.com/hub>; rel="hub"']);
    Hooks\add_action('post.published', static function ($bean): void {
        // Side effect for a save that requests notification (edits too).
    });
};
```

The hooks core fires are listed under [Hooks fired by core](#hooks-fired-by-core).

## Posts from elsewhere

A module that brings in someone else's content keeps what that means in the
module, and core reads none of its columns for it. Core keeps only a fallback:
`Lamb\THIRD_PARTY_MARKER_COLUMNS` keeps a removed feed reader's items out of
notifications by their `feed_name`. The feed reader is the example
(`network/README.md`):

- build the bean with `Post\populate_bean()`, then set your own columns
  (declared through `db.schema`);
- credit the source through `post.attribution`, which theme templates can
  print with `Theme\attribution()` (each theme decides where, and for whom);
- keep the post out of Webmention and WebSub through `post.notifiable` and its
  SQL twin `post.notifiable_sql`;
- react to the author's edit through `post.saving` and the `author_edit`
  context flag.

## Templates

A module that renders HTML keeps its templates in its own directory, laid out
like a theme, and adds that directory through the `theme.part_dirs` filter:

```
src/modules/<name>/theme/parts/<part>.php
```

```php
Hooks\add_filter('theme.part_dirs', static fn(array $dirs): array =>
    [...$dirs, __DIR__ . '/theme']);
```

`Theme\part('<part>')` then looks in the active theme, the base theme, and
the module directories, in that order. A theme overrides a module's template by
shipping `parts/<part>.php` itself. Render the part from a hook the themes
fire, such as `theme.after_content`, or as the template of a route the module
registers (`/mentions` renders `parts/mentions.php`), so the core themes never
name the module. The webmention module is the example.

For a fragment inside a part rather than a whole part, echo it from a hook
the part fires: the post lists fire `theme.after_entry_content` with each
post, where the micropub module prints the "Also on" links. Without the
module the hook prints nothing.

Keep markup that needs styling to elements and classes a theme already styles,
or put the rules in the theme's stylesheet only when they are generic: a theme
cannot load a stylesheet from a module.

## Settings

A module declares its settings on the `settings.fields` filter, keyed by INI
key. Core then treats them like its own while the module is loaded:

- the `ini` text joins the default INI (`Config\get_default_ini_text()`), so a
  first boot seeds it and its values are the defaults `$config` falls back to;
- the default INI is also the shape schema, so a `section` is always read as
  `label => value` pairs and a `text` or `checkbox` as one value;
- the /settings form shows each setting in the fieldset its `group` names
  (after core's Identity links fieldset), validates it like core's fields
  (one line for text, `label = value` lines for a section) and saves it.

```php
Hooks\add_unique('settings.fields', static fn(array $fields): array => [
    ...$fields,
    'example_hubs' => [
        'group' => 'Feeds',              // fieldset legend; default "Modules"
        'label' => 'Example hubs',
        'help'  => 'Optional. Separate several with commas.', // HTML
        'ini'   => ";; Example hubs, comma separated.\n;example_hubs = https://hub.example/",
    ],
    'example_draft' => [
        'type'  => 'checkbox',           // saved as `true` or `false`
        'group' => 'Feeds',
        'label' => 'Save as drafts',
        'ini'   => 'example_draft = true', // the box's default
    ],
    'example_links' => [
        'type'  => 'section',            // a `[example_links]` section
        'label' => 'Example links',
        'help'  => 'One per line, written as <code>label = URL</code>.',
        'ini'   => ';home = https://example.com/', // core writes the header
    ],
]);
```

`type` defaults to `text`. A text field also takes `placeholder` and
`inputmode`, and a section `rows`. Read the values from `$config` as usual.

The rules:

- Keep the key a plain name (`[a-z][a-z0-9_]*`). Core's own keys, the
  removed settings, the form's own field names and `theme_*` are refused, and
  the declaration is skipped and logged.
- A setting's `ini` may set only its own key. Text that sets anything else, or
  does not parse, is left out of the default INI (and logged), and the field
  stays.
- The filter runs on every config read and settings render, so return the
  array and do nothing else.
- Keep the key when you rename a setting: stored INI must keep working.

When a module is deleted, its settings leave the defaults and the form, but
whatever the author stored stays in the INI. Saving the form carries those
keys over unchanged, like any key the form does not own, so they apply again
if the module comes back.

Validation beyond the shape checks above (say, that a value is a URL) is not
supported yet: read the value defensively, as `Websub\hub_urls()` does.

## Hooks fired by core

- `post.saving` (action, OODBBean $bean, array $context) — inside the save's
  transaction, before the first store; set fields written with the row.
  finalize_slug() may still change the slug and body after it. $context is
  Post\save()'s: `notify` for a save that announces the post, `author_edit`
  for one the author made through the edit form.
- `post.trashing`, `post.restoring` (action, int $post_id) — inside the trash
  or restore transaction, after the row is stored.
  `post.saving`, `post.trashing` and `post.restoring` are not fired safely: a callback that throws rolls the write
  back, and the caller sees a failed write (RedException\SQL). They run
  while the database write lock is held: keep them short, no network I/O.
- `post.created`, `post.updated`, `post.published` (action, OODBBean $bean)
- `post.notifiable` (filter, bool $notifiable, OODBBean $post) — whether a
  post that is not a draft may notify others (Webmention, WebSub); return
  false for someone else's content (the feed reader's feed items). Read by
  Lamb\is_notifiable(). The bean may carry only some columns, so add the
  same rule to post.notifiable_sql. A callback that throws is logged and
  the post is not notified; the save itself goes ahead.
- `post.notifiable_sql` (filter, list<string> $conditions, called with []) —
  post.notifiable as SQL conditions without bound parameters, ANDed by
  Lamb\notifiable_clause(). Name a column only while the table has it.
  Not fired safely: a callback that throws fails the query (the WebSub
  and Webmention cron steps log it), so nothing is notified.
- `post.attribution` (filter, string $html, OODBBean $bean, called with '') —
  escaped HTML crediting the post's source, which Theme\attribution() prints
  (the feed reader's "Via <feed>"). Fired safely.
- `routes.register` (action, $action, $lookup, $sublookup) — call
  Route\register_route() here to add routes.
- `http.link_headers` (filter, list<string> $links) — `Link:` header values.
- `theme.head` (action) — fired inside each theme's `<head>` with
  do_action_safely(); echo extra tags (the micropub module's discovery link).
- `theme.after_content` (action) — fired after the main content in each theme
  with render_safely(); echo what follows it (Webmention's received mentions).
- `theme.after_entry_content` (action, OODBBean $bean) — fired after each
  post's e-content in each theme's post list with render_safely(); echo
  what follows the post body (Micropub's "Also on" syndication links).
- `theme.part_dirs` (filter, list<string> $dirs, called with []) — directories
  laid out like a theme (`<dir>/parts/<name>.php`) that Theme\part() searches
  after the active and base themes, so a module ships its own templates and
  a theme overrides one by shipping a part of the same name. Fired safely.
- `admin.toolbar_links` (filter, list<string> $links) — escaped HTML links for
  the logged-in admin toolbar.
- `feed.hubs` (filter, list<string> $hubs, array $config) — WebSub hub URLs
  advertised in the Atom and JSON feeds.
- `render.code_block` (filter, string $html) — one fenced code block of a post
  being rendered, as `<pre><code …>…</code></pre>` HTML.
- `import.sources` (action) — fired by bin/lamb only; call
  Import\register_source() here to add a `bin/lamb import` source.
- `db.schema` (filter, called with []) — return only your own tables or columns,
  table => [column => TEXT|INTEGER|REAL]; Bootstrap\schema() merges them,
  core's columns win. Modules load before the database is opened, so a
  module must not touch it at load.
- `db.post_indexes` (filter, called with []) — return index name => post column.
- `data.migrate` (filter, list<string> $lines, bool $dry_run) — a module's data
  migrations; return one report line per step. Not fired safely: a
  migration that throws fails the run.
- `settings.data` (filter, array $data) — the /settings template data; add
  keys for a module's panel. Fired safely.
- `settings.fields` (filter, array<string, array> $fields) — add your own
  settings, INI key => declaration (`type` text|checkbox|section, `label`,
  `help` HTML, `group` fieldset legend, `ini` default text, `placeholder`,
  `inputmode`, `rows`). They join the default INI, the config shape schema
  and the /settings form; see Config\module_settings() and
  [Settings](#settings). Fired safely, on every config read: no I/O.
- `cron.fetch` (action, callable(string): void $output) — the slow part of a
  /_cron run (the feed crawl), before the run watermark; fired safely.
- `cron.run` (action, callable(string): void $output) — work for each /_cron
  run, after the feeds are crawled; write result lines to $output.
