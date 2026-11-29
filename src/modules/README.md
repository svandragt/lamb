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

The hooks core fires are listed in the `src/hooks.php` docblock.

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

Keep markup that needs styling to elements and classes a theme already styles,
or put the rules in the theme's stylesheet only when they are generic: a theme
cannot load a stylesheet from a module.

## Not yet supported

Module settings. A module's settings (for example WebSub's `websub_hubs`) still
live in core config (`src/config.php`) and the settings form. Letting a module
declare its own settings, so they move with it, is planned for a later PR.
