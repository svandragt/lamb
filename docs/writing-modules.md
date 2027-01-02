---
title: Writing a module
parent: Personal modules
grand_parent: Site customisation
---

# Writing a module

A module is a folder of PHP that adds a feature to Lamb by hooking into it. This page covers how to write one: its files, the hooks Lamb fires, settings, database tables, templates, scheduled work and tests. It ends with a small [worked example](#example-a-reading-list). Where a module lives and how git treats it is on [Personal modules]({{ site.baseurl }}{% link personal-modules.md %}).

You need to know some PHP. Before 1.0 the hooks may change between releases; see [Hooks before 1.0](#hooks-before-10).

## Files

A module is a folder under `src/modules/` that holds a `module.php`. The folder name is the module's name. A typical layout:

```
src/modules/reading/
├── module.php            the entry point: registers the hooks
├── reading.php           the module's functions
└── theme/
    └── parts/
        └── reading.php   a template
tests/Unit/Personal/
└── ReadingTest.php       the module's tests
```

### What module.php must do

`module.php` returns a function, and Lamb calls that function once per request to register the module's hooks:

```php
<?php

namespace Lamb\Reading;

use Lamb\Hooks;

require_once __DIR__ . '/reading.php';

return static function (): void {
    Hooks\add_unique('routes.register', __NAMESPACE__ . '\\register_routes');
};
```

* **Only register hooks.** Lamb loads modules before it opens the database, so `module.php` and the function it returns must not read or write the database, print anything or fetch anything over the network. Do that work in the hook callbacks.
* **Keep the functions in another file** and `require_once` it, as above. The unit tests load the PHP files directly in the module folder (`src/modules/<name>/*.php`), except `module.php`, so your tests can call the functions in them. Files in subfolders, such as templates, are not loaded.
* **Give the module its own namespace**, such as `Lamb\Reading`, so its function names never clash with Lamb's or another module's.
* Modules load in folder-name order. A module that throws while it loads, or does not return a function, is logged and skipped, and any hooks it registered are removed, so the rest of the site keeps working.

### Actions and filters

There are two kinds of hook:

* An **action** runs your callback for its side effect: `Hooks\add_action('post.published', $callback)`.
* A **filter** passes a value through your callback, which returns it changed: `Hooks\add_filter('http.link_headers', $callback)`. Always return the value, even when you leave it alone.

`Hooks\add_unique()` registers a callback of either kind unless it is already registered, which keeps a callback from running twice when the same wiring runs twice (in tests, for example). It can only recognise a callback it has seen when you pass the same value again, so give it a function name, such as `__NAMESPACE__ . '\\register_routes'`, not an inline `fn` or `function`: each of those is a new callback every time. The snippets below show the registration, then the function it names, which belongs in the module's functions file. Each of these functions takes an optional third argument, the priority: callbacks run from the lowest number up, and the default is 10.

## Hooks Lamb fires

These are all the hooks Lamb fires. The "Hooks fired by core" list in [`src/modules/README.md`](https://github.com/svandragt/lamb/blob/main/src/modules/README.md#hooks-fired-by-core) is the reference: it gives each hook's arguments and rules, and a test fails when this list and that one name different hooks.

| Hook | Kind | Use it to |
|------|------|-----------|
| `post.saving` | action | Set fields on a post as it is saved, inside the save's database transaction. |
| `post.trashing` | action | Act on a post being moved to the trash, inside that transaction. |
| `post.restoring` | action | Act on a post being restored from the trash, inside that transaction. |
| `post.created` | action | React to a new post after it is saved. |
| `post.updated` | action | React to an edited post after it is saved. |
| `post.published` | action | React to a save that announces the post (a publish, or an edit of a published post). |
| `post.notifiable` | filter | Say that a post must not notify other sites (Webmention, WebSub), for example someone else's content. |
| `post.notifiable_sql` | filter | The same rule as `post.notifiable`, as SQL conditions. |
| `post.attribution` | filter | Credit a post's source, as HTML that themes print. |
| `routes.register` | action | Add pages, such as `/reading`. |
| `http.link_headers` | filter | Add `Link:` response headers. |
| `http.well_known_document` | filter | Serve an additional document under `/.well-known/`. |
| `theme.head` | action | Print tags inside each page's `<head>`. |
| `theme.after_content` | action | Print something after the main content of each page. |
| `theme.after_home_post` | action | Print something right after the home page post. |
| `content.timestamp` | filter | Report when the module's own content last changed. |
| `theme.after_entry_content` | action | Print something after each post's body in a post list. |
| `theme.part_dirs` | filter | Ship templates in the module's folder. |
| `admin.toolbar_links` | filter | Add links to the toolbar the logged-in author sees. |
| `feed.hubs` | filter | Add WebSub hubs to the Atom and JSON feeds. |
| `render.code_block` | filter | Change how a fenced code block in a post renders. |
| `export.post_fields` | filter | Add the module's own post fields to a Lamb export. |
| `restore.post` | action | Write the module's post fields back when a Lamb export is restored. |
| `import.sources` | action | Add a source for `bin/lamb import`. |
| `db.schema` | filter | Declare the module's tables and post columns. |
| `db.post_indexes` | filter | Declare indexes on post columns. |
| `data.migrate` | filter | Run one-time data migrations after an upgrade. |
| `settings.data` | filter | Add data for the module's part of `/settings`. |
| `settings.fields` | filter | Declare the module's settings. |
| `cron.fetch` | action | Do slow work, such as fetching, in each `/_cron` run. |
| `cron.run` | action | Do work in each `/_cron` run, after the fetching. |

Most hooks are fired safely: a callback that throws is logged and skipped, and the page still renders. A few are not, because the work they belong to has to stop when a step fails:

* A callback on `post.saving`, `post.trashing` or `post.restoring` that throws rolls the write back, and the author sees the save fail. These run while the database is locked for writing, so keep them short and never fetch anything over the network in them.
* A callback on `post.notifiable_sql` that throws stops that cron run's notifications. One on `post.notifiable` stops that post's notifications; the save itself goes ahead.
* A callback on `data.migrate` that throws fails the whole migration run.
* A callback on `export.post_fields` that throws fails the export, and one on `restore.post` stops the restore at that post, as a failed save does (the posts before it stay restored), so a backup or a restore never silently drops the module's fields.

## Settings

A module declares its settings on the `settings.fields` filter, keyed by the setting's name in the stored settings. While the module is loaded they appear at `/settings` in a fieldset of their own, their defaults seed a new site, and the module reads the values from `$config` like any other setting:

```php
Hooks\add_unique('settings.fields', __NAMESPACE__ . '\\settings_fields');

function settings_fields(array $fields): array
{
    return [...$fields, 'reading_title' => [
        'group' => 'Reading list',   // the fieldset's legend
        'label' => 'Page title',
        'help'  => 'Shown at the top of /reading.',
        'ini'   => 'reading_title = Reading',   // the default
    ]];
}
```

A setting is a one-line `text` field (the default), a `checkbox`, or a `section`: a box of `label = value` lines, which `$config` holds as an array. Keep the name a plain lower-case word with underscores, and keep it when you rename the setting, because stored settings use it. The callback runs on every settings read, so return the array and do nothing else. When you remove the module its settings leave the form, but the stored values stay, and they apply again if the module comes back.

The developer guide, [`src/modules/README.md`](https://github.com/svandragt/lamb/blob/main/src/modules/README.md#settings), lists every key a declaration takes and the names Lamb refuses.

## Database tables and columns

Lamb freezes its database schema on a live site: writing a column it does not know fails. A module declares what it stores on the `db.schema` filter, and Lamb creates the tables and columns at start-up:

```php
Hooks\add_unique('db.schema', __NAMESPACE__ . '\\add_schema');

function add_schema(array $schema): array
{
    return [
        'readinglog' => ['title' => 'TEXT', 'url' => 'TEXT', 'finished' => 'INTEGER'],
        'post'       => ['reading_url' => 'TEXT'],
    ];
}
```

* Return only your own tables and columns, as table => column => type. The types are `TEXT`, `INTEGER` and `REAL`.
* A column core already has keeps core's type, and a name that is not a plain identifier is skipped.
* `db.post_indexes` adds indexes on post columns, as index name => column: `['idx_post_reading_url' => 'reading_url']`.
* Removing the module leaves its tables, columns and data in place. A new site without the module never gets them, so code outside the module must not assume they exist.

### Data migrations

To change data the module stored earlier, return a report line from the `data.migrate` filter:

```php
Hooks\add_unique('data.migrate', __NAMESPACE__ . '\\migrate_data');

function migrate_data(array $lines, bool $dry_run): array
{
    $count = 0; // ...count, and unless $dry_run, change the rows...

    return [...$lines, 'reading: ' . ($dry_run ? 'would fix' : 'fixed') . " $count row(s)"];
}
```

Lamb runs the migrations after any change to its code, including a change to a `.php` file at the top of a module's folder: `bin/lamb migrate` runs them, and so does the first `/_cron` run afterwards. They run again after every later change, so a migration must find nothing to do once it has done its work. With `$dry_run` it reports what it would change and writes nothing. A migration that throws fails the run. [Upgrading]({{ site.baseurl }}{% link upgrading.md %}#data-migrations) has more on when migrations run.

## Templates

A module ships its templates in its own folder, laid out like a theme (`theme/parts/<name>.php`), and adds that folder on the `theme.part_dirs` filter:

```php
Hooks\add_unique('theme.part_dirs', __NAMESPACE__ . '\\add_part_dir');

function add_part_dir(array $dirs): array
{
    return [...$dirs, __DIR__ . '/theme'];   // __DIR__ is the module folder
}
```

Lamb looks for a template in the active theme first, then in the base theme, then in the modules' folders. A theme therefore overrides a module's template by shipping a part with the same name.

A page the module adds through `routes.register` renders the template named after its route: the `/reading` route renders `parts/reading.php`. The route's function returns an array, which the template reads as `$data`.

To add to pages Lamb already renders, print from the hooks the themes fire: `theme.head`, `theme.after_content`, `theme.after_home_post` and `theme.after_entry_content`. Lamb buffers the output of `theme.after_content`, `theme.after_home_post` and `theme.after_entry_content`, so a callback on them that throws prints nothing. `theme.head` is not buffered: a callback that throws there is logged and skipped, but whatever it printed before it threw stays in the page, so build the markup first and print it at the end. A theme with its own `html.php`, `parts/home.php` or `parts/_items.php` has to fire the same hooks there, or the module's output does not appear; [Themes]({{ site.baseurl }}{% link themes.md %}#theme-documentation) shows the calls.

A theme cannot load a stylesheet from a module. Use the classes the theme already styles, or print a few rules in a `<style>` tag from `theme.head`.

## Scheduled work

Two actions run in each [`/_cron` run]({{ site.baseurl }}{% link cron-scheduled-tasks.md %}): `cron.fetch` first, for slow work such as fetching from other sites, then `cron.run`. Each callback gets a function that writes a line to the run's reply:

```php
Hooks\add_unique('cron.run', __NAMESPACE__ . '\\cron_step');

function cron_step(callable $output): void
{
    $output('reading: nothing to do');
}
```

How often they run depends on how often your site's `/_cron` is called, and Lamb allows at most one run a minute.

Lamb answers anonymous repeat visitors with "not modified" until the newest post or the settings change. If your module's content changes on its own, for example from a cron job, return the time of the change from the `content.timestamp` filter, so visitors see it:

```php
Hooks\add_unique('content.timestamp', __NAMESPACE__ . '\\content_timestamp');

function content_timestamp(int $timestamp): int
{
    return max($timestamp, last_fetched());   // your module's own time of change
}
```

## Tests

Put a personal module's tests in `tests/Unit/Personal/`. Git ignores that folder, as it ignores your module, and Lamb's test runner includes it:

```bash
vendor/bin/codecept run Unit Personal   # only your tests
vendor/bin/codecept run Unit            # Lamb's tests and yours
```

Tag each test of the module with `@group module-<name>`. Lamb's own tests use the same tags, so you can check that Lamb still works with your module deleted: move the module folder out of `src/modules/`, run `vendor/bin/codecept run Unit --skip-group module-<name>`, and move it back. Lamb's own CI does this for every module it ships.

The test runner restores `$config` after each test, so a test can set the settings it needs.

## Example: a reading list

This module adds a `/reading` page that lists the books in a setting.

`src/modules/reading/module.php`:

```php
<?php

/**
 * Reading list: a /reading page that lists the books in the `[reading]` setting.
 */

namespace Lamb\Reading;

use Lamb\Hooks;

require_once __DIR__ . '/reading.php';

return static function (): void {
    Hooks\add_unique('settings.fields', __NAMESPACE__ . '\\settings_fields');
    Hooks\add_unique('routes.register', __NAMESPACE__ . '\\register_routes');
    Hooks\add_unique('theme.part_dirs', __NAMESPACE__ . '\\add_part_dir');
};
```

`src/modules/reading/reading.php`:

```php
<?php

namespace Lamb\Reading;

use Lamb\Route;

function settings_fields(array $fields): array
{
    return [...$fields, 'reading' => [
        'type'  => 'section',
        'group' => 'Reading list',
        'label' => 'Books',
        'help'  => 'One per line, written as <code>Title = URL</code>.',
        'ini'   => ';Piranesi = https://example.com/piranesi',
    ]];
}

function register_routes(): void
{
    Route\register_route('reading', __NAMESPACE__ . '\\respond_reading');
}

function respond_reading(): array
{
    global $config;

    return ['title' => 'Reading', 'books' => $config['reading'] ?? []];
}

function add_part_dir(array $dirs): array
{
    return [...$dirs, __DIR__ . '/theme'];
}
```

`src/modules/reading/theme/parts/reading.php`:

```php
<?php

global $data;

use function Lamb\Theme\escape;
use function Lamb\Theme\page_title;

echo page_title();
?>
<ul>
<?php foreach ($data['books'] as $title => $url) : ?>
    <li><a href="<?= escape($url) ?>"><?= escape($title) ?></a></li>
<?php endforeach; ?>
</ul>
```

`tests/Unit/Personal/ReadingTest.php`:

```php
<?php

namespace Tests\Unit\Personal;

use PHPUnit\Framework\TestCase;

use function Lamb\Reading\respond_reading;

/**
 * @group module-reading
 */
class ReadingTest extends TestCase
{
    public function testTheReadingPageListsTheBooksFromSettings(): void
    {
        global $config;
        $config['reading'] = ['Piranesi' => 'https://example.com/piranesi'];

        $this->assertSame(['Piranesi' => 'https://example.com/piranesi'], respond_reading()['books']);
    }
}
```

With the files in place, open `/settings`, add your books in the **Reading list** fieldset and save. `/reading` now lists them. To link the page from your site's navigation, add it to your [menu items]({{ site.baseurl }}{% link menu-items.md %}).

## Hooks before 1.0

Before Lamb 1.0, a hook may be renamed, removed or change its arguments in any release, without a deprecation period first. Each such change is marked as breaking in the release notes and says what a module has to change, so read them before you upgrade a site that runs a module of your own.

If your module needs a hook that Lamb doesn't fire yet, say so in the [feedback discussion](https://github.com/svandragt/lamb/discussions/1001).

## Related

* [Personal modules]({{ site.baseurl }}{% link personal-modules.md %}): where a module lives and how git treats it.
* [Themes]({{ site.baseurl }}{% link themes.md %}): a theme can override a module's templates, and a custom theme fires the hooks modules print from.
* [Theme Functions]({{ site.baseurl }}{% link theme-functions.md %}): the helpers a module's templates can call.
* [Cron Scheduled Tasks]({{ site.baseurl }}{% link cron-scheduled-tasks.md %}): how `/_cron` runs, which `cron.fetch` and `cron.run` join.
* [Upgrading]({{ site.baseurl }}{% link upgrading.md %}#data-migrations): when data migrations run.
