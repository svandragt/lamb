---
title: Personal modules
parent: Site customisation
---

# Personal modules

A personal module adds a feature to your own site without changing Lamb for anyone else. Typical uses are a page that shows data from elsewhere, such as your GitHub releases, or a list under your [home page]({{ site.baseurl }}{% link post-types.md %}#home-page).

## Where it lives

Put the module in its own folder under `src/modules/`, for example `src/modules/releases/`. Lamb loads every folder there that holds a `module.php`.

Git ignores every folder under `src/modules/` except the modules Lamb ships, just as it ignores custom themes. Your module therefore never shows in `git status`, and pulling a new Lamb release leaves it alone. Keep your own copy of it, for example in a separate repository, because it is not part of your Lamb clone's history.

Tests for a personal module go in `tests/Unit/Personal/`, which git also ignores. `vendor/bin/codecept run Unit` runs them with Lamb's own tests.

## What a module can do

A module registers callbacks on the hooks Lamb fires. The developer guide, `src/modules/README.md`, shows the shape of a module, and the docblock at the top of `src/hooks.php` lists every hook. These are the ones a personal page usually needs:

* `routes.register`: add a page, such as `/releases`.
* `theme.part_dirs`: ship the page's templates in the module folder.
* `theme.head`: add tags to the page's `<head>`, such as a feed link or a few style rules.
* `theme.after_home_post`: add something right after the home page post. A theme with its own `parts/home.php` has to fire this hook there itself, or the module's output does not appear.
* `content.timestamp`: report when the module's own content last changed. Lamb answers anonymous repeat visitors with "not modified" until the newest post or the settings change, so without this hook they would not see the new content.

## Tell us what's missing

Personal modules are new, and so is this set of hooks. If your module needs a hook that Lamb doesn't fire yet, or something else a module can't do today, say so in the [feedback discussion](https://github.com/svandragt/lamb/discussions/1001). We'd like to hear what you want to build.

## Related

* [Themes]({{ site.baseurl }}{% link themes.md %}): change how pages look; a theme can override a module's templates.
* [Post types]({{ site.baseurl }}{% link post-types.md %}#home-page): the home page post that `theme.after_home_post` follows.
