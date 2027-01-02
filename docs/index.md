---
title: Lamb
---

# Lamb — Literally Another Micro Blog.

<img src="{{ site.baseurl }}/og-image-lamb.webp" alt="Lamb made out of circuitry" />

Barrier free super simple blogging, self-hosted. [Read about the features](https://github.com/svandragt/lamb/blob/main/README.md).

## Requirements

- PHP 8.4.1 – 8.6. On PHP 8.6, turn `display_errors` off: RedBeanPHP raises a deprecation notice that otherwise appears in the page and can stop logins and redirects working.
- pdo_sqlite, pdo_mysql, gettext, simplexml, mbstring, curl, openssl and sodium extensions (Lamb talks to SQLite through pdo_sqlite; pdo_mysql is also required because RedBeanPHP references a MySQL PDO constant at load time and fatals without it, even though Lamb never connects to MySQL)
- gd extension, recommended: converts image uploads to WebP, see [Media]({{ site.baseurl }}{% link media.md %}#webp-conversion)

## Getting started

There are three ways to install Lamb. All of them track the stable release channel.

### 1. Docker

Build and run the release image from a checkout — no PHP or Composer on the host, just Docker and git. See [Docker]({{ site.baseurl }}{% link docker.md %}#run-the-release-image) for the commands.

### 2. Release tarball

For shared hosting or servers without git/Composer. Download `lamb-<version>.tar.gz` from the [releases page](https://github.com/svandragt/lamb/releases) — it includes all dependencies:

```
mkdir lamb && tar -xzf lamb-<version>.tar.gz --strip-components=1 -C lamb
```

Point your webserver at the `src/` directory ([FrankenPHP]({{ site.baseurl }}{% link frankenphp.md %}) or [Nginx]({{ site.baseurl }}{% link nginx.md %})), make [`data/` and `src/assets/` writable](#writable-directories), and set the login password as [Login security]({{ site.baseurl }}{% link login-security.md %}#setting-the-password) describes.

### 3. Git checkout

Requires git and either [Composer](https://getcomposer.org) or viv, a faster Composer-compatible dependency installer ([Local PHP setup]({{ site.baseurl }}{% link local-php-setup.md %}) shows how to install it):

```
# Checkout project - release branch is stable
git clone --branch release https://github.com/svandragt/lamb.git
cd lamb
composer install --no-dev   # or: viv install --no-dev
```

Then point your webserver at the `src/` directory, make the directories writable and set the login password, as for the tarball.

This route gets you the `bin/upgrade` script for one-command (or cron-driven) upgrades — see [Upgrading]({{ site.baseurl }}{% link upgrading.md %}).

Lamb can be run locally with the builtin PHP webserver, or with other tooling.

## Writable directories

Lamb stores its SQLite database in the data directory and uploaded images and video in `src/assets/`. The data directory is `data/` unless the `LAMB_DATA_DIR` environment variable names another one. The user your webserver or PHP-FPM runs as must be able to write to both. Nothing else needs to be writable at runtime: theme CSS and application JavaScript live elsewhere. The [Nginx]({{ site.baseurl }}{% link nginx.md %}#writable-directories) page shows the commands.

## Verified setups

The well-travelled paths — verified automatically by the acceptance test suite — are the [Docker image]({{ site.baseurl }}{% link docker.md %}) and [Nginx]({{ site.baseurl }}{% link nginx.md %}) (checked before every release by the `release-verify` workflow), [FrankenPHP]({{ site.baseurl }}{% link frankenphp.md %}) (same runtime as the Docker image), and the [built-in PHP webserver]({{ site.baseurl }}{% link local-php-setup.md %}) (checked on every change). [Devbox]({{ site.baseurl }}{% link devbox.md %}) wraps the built-in webserver and is the maintainer's daily development environment, so it is well-travelled too. [DDev]({{ site.baseurl }}{% link ddev.md %}) is a convenience wrapper and is not separately tested.

## Deployment options

Webservers:

1. [FrankenPHP]({{ site.baseurl }}{% link frankenphp.md %})
2. [Nginx]({{ site.baseurl }}{% link nginx.md %})

Containers:

1. [Docker]({{ site.baseurl }}{% link docker.md %})

Devtools / local environments / sandbox:

1. [DDev]({{ site.baseurl }}{% link ddev.md %}) local environments wrapper around Docker. Convenient.
2. [Devbox]({{ site.baseurl }}{% link devbox.md %}) portable, isolated, developer environments. Tidy.
3. [Local PHP setup]({{ site.baseurl }}{% link local-php-setup.md %}) DIY. Control.

## Main Topics

* [Cron Scheduled Tasks]({{ site.baseurl }}{% link cron-scheduled-tasks.md %})
* [Cross-posting]({{ site.baseurl }}{% link cross-posting.md %})
* [Drafts]({{ site.baseurl }}{% link drafts.md %})
* [Export]({{ site.baseurl }}{% link export.md %})
* [Feeds]({{ site.baseurl }}{% link feeds.md %})
* [Known import]({{ site.baseurl }}{% link known-import.md %})
* [Lamb import]({{ site.baseurl }}{% link lamb-import.md %})
* [Login security]({{ site.baseurl }}{% link login-security.md %})
* [Media]({{ site.baseurl }}{% link media.md %})
* [Menu Items]({{ site.baseurl }}{% link menu-items.md %})
* [Micropub]({{ site.baseurl }}{% link micropub.md %})
* [Post Types]({{ site.baseurl }}{% link post-types.md %})
* [Project Goals]({{ site.baseurl }}{% link project-goals.md %})
* [Redirections]({{ site.baseurl }}{% link redirections.md %})
* [Scheduling]({{ site.baseurl }}{% link scheduling.md %})
* [Search]({{ site.baseurl }}{% link search.md %})
* [Search Engines]({{ site.baseurl }}{% link search-engines.md %})
* [Site Configuration]({{ site.baseurl }}{% link site-configuration.md %})
* [Theme Functions]({{ site.baseurl }}{% link theme-functions.md %})
* [Themes]({{ site.baseurl }}{% link themes.md %})
* [Trash]({{ site.baseurl }}{% link trash.md %})
* [Upgrading]({{ site.baseurl }}{% link upgrading.md %})
* [WordPress import]({{ site.baseurl }}{% link wordpress-import.md %})
* [Write your first post]({{ site.baseurl }}{% link first-post.md %})
