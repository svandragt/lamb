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

The hooks core fires are listed in the `src/hooks.php` docblock. The user
guide, `docs/writing-modules.md`, lists them again for module authors:
`DocsHookListGuardTest` fails when its table and the docblock name different
hooks or give one a different kind, so a new hook needs both an entry in the
docblock and a row in that table, with the same kind (action or filter). Before 1.0 a hook may change
without a deprecation cycle, but each change gets a breaking changelog
fragment (AGENTS.md, Deprecations).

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
  context flag;
- carry your columns through a Lamb export with `export.post_fields`, and
  write them back on a restore with `restore.post`.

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

## Tests

The `without-module` CI job (`.github/workflows/ci.yml`) checks the promise
above: for each directory under `src/modules/` it deletes that one module and
runs the Unit and Acceptance suites. A test of the module's own feature cannot
pass without it, so it carries `@group module-<name>` and the job runs with
`--skip-group module-<name>`:

```php
/**
 * @group module-example
 */
class ExampleTest extends TestCase
```

Tag the class only when every test in it needs the module, and otherwise the
methods that do. A test that checks core and the module at once is two tests:
split it so the core half stays untagged and runs in the module's job. A test
that needs two modules carries both groups. A data-provider row cannot be
tagged: move it to its own tagged method. A test that wires a module in
`setUp()` or a shared helper does so only when the module's directory exists
(`\module_present('example')` from `tests/Unit/_bootstrap.php`), not when its
function exists, so a renamed callback still fails while the module is there.

When the job fails for one module, decide which side the failing test is on.
It tests the module's feature: add the group. It tests core and fails, warns
or fatals because the module is gone: that is a coupling in core to fix, not a
test to tag. Reproduce one entry locally, here for the WebSub module:

```bash
mv src/modules/websub /tmp/
vendor/bin/codecept run Unit --skip-group module-websub
vendor/bin/codecept run Acceptance --skip-group module-websub
mv /tmp/websub src/modules/
```

A new module needs no workflow change: the job lists the directories itself.

The job's extra `all` entry deletes every module at once and skips every
module's group, so core must also pass with no module at all. Deleting one
module at a time cannot show that while a core test can lean on whichever
module is still there. Reproduce it locally from the repository root. The
subshell stops if the modules cannot be moved aside, and its `EXIT` trap
moves them back however the run ends:

```bash
(
  set -e
  stash=$(mktemp -d)
  trap 'mv "$stash"/*/ src/modules/ && rmdir "$stash"' EXIT
  mv src/modules/*/ "$stash"/
  skip=(); for d in "$stash"/*/; do skip+=(--skip-group "module-$(basename "$d")"); done
  status=0
  vendor/bin/codecept run Unit "${skip[@]}" || status=1
  vendor/bin/codecept run Acceptance "${skip[@]}" || status=1
  exit $status
)
```

No module may be named `all`; the job that lists the modules fails on one.

## Personal modules

`.gitignore` ignores every module directory except the shipped ones, so an
author keeps a personal module in their clone without it showing in
`git status` (and its tests in `tests/Unit/Personal/`). A module Lamb ships
needs a `!src/modules/<name>/` line there. `docs/personal-modules.md` is the
user page, and `docs/writing-modules.md` the user guide to writing a module.
