---
title: Personal modules
parent: Site customisation
has_children: true
---

# Personal modules

A personal module adds a feature to your own site without changing Lamb for anyone else. Typical uses are a page that shows data from elsewhere, such as your GitHub releases, or a list under your [home page]({{ site.baseurl }}{% link post-types.md %}#home-page).

## Where it lives

Put the module in its own folder under `src/modules/`, for example `src/modules/releases/`. Lamb loads every folder there that holds a `module.php`.

Git ignores every folder under `src/modules/` except the modules Lamb ships, just as it ignores custom themes. Your module therefore never shows in `git status`, and pulling a new Lamb release leaves it alone. Keep your own copy of it, for example in a separate repository, because it is not part of your Lamb clone's history.

Tests for a personal module go in `tests/Unit/Personal/`, which git also ignores. `vendor/bin/codecept run Unit` runs them with Lamb's own tests.

## What a module can do

A module registers callbacks on the hooks Lamb fires: it can add pages, settings, database tables, templates and scheduled work. [Writing a module]({{ site.baseurl }}{% link writing-modules.md %}) lists every hook and walks through a small example.

## Tell us what's missing

Personal modules are new, and so is this set of hooks. If your module needs a hook that Lamb doesn't fire yet, or something else a module can't do today, say so in the [feedback discussion](https://github.com/svandragt/lamb/discussions/1001). We'd like to hear what you want to build.

## Related

* [Writing a module]({{ site.baseurl }}{% link writing-modules.md %}): the hooks, settings, tables, templates and tests of a module, with an example.
* [Themes]({{ site.baseurl }}{% link themes.md %}): change how pages look; a theme can override a module's templates.
* [Post types]({{ site.baseurl }}{% link post-types.md %}#home-page): the home page post a module can add to.
