# AGENTS.md — Lamb Codebase Guide

Lamb is a self-hosted, single-author microblog. It uses PHP 8.4+, SQLite (via RedBeanPHP ORM), and a procedural-with-namespaces architecture. There is no MVC framework — routing, responses, and views are handled by small namespaced PHP files.

## Documentation (End-User)

The end-user documentation lives in `docs/` (tracked in the repository, served via GitHub Pages). It is the end-user manual. When working on user-facing features:

- Check whether a docs page exists for the feature and update it if needed.
- When adding new user-facing behaviour, consider whether a new docs page is warranted.
- Ensure docs pages that are topically related link to each other via a "Related" section.
- Explain each topic fully on one home page. Every other page keeps the one sentence
  its reader needs there and links to the home page, with an anchor where one exists
  (for example, `docs/import-export.md` for the importers' shared steps).
- Describe the behaviour of the release the docs ship in. For a deprecation, write
  "works until 0.N, then …", not the behaviour after removal.
- When a sentence claims behaviour, find the code line that produces it and cite
  `file:line` in the PR body.

The README screenshot (`docs/demo-vandragt.webp`) is refreshed by hand. Its generator script was removed in PR#840 (Clear stale developer tooling) on purpose (issue#816, Stale developer tooling: broken serve:nginx script, personal screenshot script, two docs-preview commands), so do not restore or regenerate it.

GitHub Pages publishes the `release` branch's `docs/` folder, so the live site always matches the latest released version. Docs changes merged to `main` go live when `main` is merged into `release`. Preview the in-development docs locally with `make docs` (serves at http://localhost:4000/lamb/).

## Key Commands

```bash
# Install dependencies
viv install

# Start dev server (PHP built-in, port 8747)
viv run serve

# Lint (PSR-2/PSR-12 + PHPCompatibility for PHP 8.4-8.6)
viv run lint

# Run all tests
vendor/bin/codecept run

# Run only unit tests
vendor/bin/codecept run Unit

# Run acceptance tests (requires SITE_URL in .env)
vendor/bin/codecept run Acceptance

# Run client-side JavaScript unit tests (node:test + jsdom)
pnpm test

# Generate password hash and write .env (warns on STDERR if the password is weak).
# By default the cleartext password is NOT written to .env; the acceptance suite
# opts in via LAMB_WRITE_TEST_PASSWORD=1 to get LAMB_TEST_PASSWORD.
php make-password.php <your-password>
LAMB_WRITE_TEST_PASSWORD=1 php make-password.php <your-password>   # for acceptance tests

# Static analysis
viv run analyse

# Auto-fix coding standard violations
viv run fix

# Install pre-commit hook (one-time, after cloning)
printf '#!/bin/sh\nset -e\nviv run lint\nviv run analyse\n' > .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit

# Take screenshots at mobile/tablet/desktop (requires viv run serve to be running)
PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH=$HOME/.cache/ms-playwright/chromium-1208/chrome-linux64/chrome \
  pnpm run screenshot [/path] [outdir]
# Before/after: git stash → screenshot → git stash pop → screenshot
```

### Screenshot notes
- JS deps: `pnpm install` (not npm); Playwright is `@playwright/test`
- The PHP dev server must be started with `php -S 0.0.0.0:8747 -t src` (no router script argument)
- Chromium executable: `~/.cache/ms-playwright/chromium-1208/chrome-linux64/chrome` (note `chrome-linux64`; version dir may differ per machine — check `ls ~/.cache/ms-playwright/`)
- Script: `scripts/screenshot.mjs [path] [outdir]`

### Worktrees

Run `viv install` inside each git worktree. Don't share or symlink one
checkout's `vendor/` into another: the generated autoloader resolves to
the checkout that created it, so a worktree pointed at another checkout's
`vendor/` silently runs and tests that checkout's `src/`, not the worktree's —
green tests against the wrong code. A per-worktree `viv install` also
registers the PHPCompatibility and PHPCSUtils standards for that checkout
(handled on install by the `phpcodesniffer-composer-installer` plugin), so
`viv run lint` works without any global phpcs config.

Generate each worktree's own `.env` with
`LAMB_WRITE_TEST_PASSWORD=1 php make-password.php <pw>` instead of copying
one. By default the script picks the acceptance port from the checkout's
path, so parallel worktrees almost always run their acceptance servers on
different ports. A copied `.env` carries the other checkout's `LAMB_TEST_PORT`,
and the suite's startup then kills the other worktree's server on that port.
If two worktrees get the same port, set `LAMB_TEST_PORT` when you run
`make-password.php` in one of them.

### Cloud sessions

If the SessionStart hook warns that `viv install` is incomplete (a network that
blocks GitHub downloads but allows git), run `bash .claude/hooks/cloud-fallback.sh`.

## Dependencies

Dependabot (`.github/dependabot.yml`) watches all five ecosystems weekly —
composer, npm, github-actions, docker, devcontainers — and
`dependabot-auto-merge.yml` merges patch and minor bumps once CI is green.
The branch rulesets block merging while a review thread is unresolved, so both
`dependabot-auto-merge.yml` and `dependabot-resolve-bot-threads.yml` run
`scripts/resolve-cubic-threads.sh` on those PRs: the first right after it tries
to enable auto-merge, the second whenever cubic submits a review. Majors are
left for a person.
Dependabot parses `composer.json`/`composer.lock` directly, so the composer
ecosystem is unaffected by installing dependencies with viv instead of
Composer. Vulnerabilities are caught by `viv audit` (quality job) and `pnpm
audit` (js-test job). An advisory only warns on a PR into any branch except
`release`, so an unrelated PR can still merge. It fails the job on a PR into,
or a push to, `release`, so it blocks a release until the dependency is fixed.

Lamb does not publish a prebuilt Docker image. Docker is a documented
self-build path (`docs/docker.md`), so base-image CVEs are the operator's to
manage on their own build; Dependabot's `docker` ecosystem keeps the base image
in `.docker/` current. `release-verify.yml` still builds the release image,
runs `bin/lamb` in it and acceptance-tests it before each release.

Two things that automation deliberately does **not** handle, so they need a
human:

- **Major bumps never auto-merge.** They arrive as individual PRs and will sit
  until someone reviews them, which is how a project quietly ends up on an
  unsupported branch. Check for outstanding majors when cutting a release —
  it's a checklist item in `RELEASING.md` step 1. `viv outdated` and `pnpm
  outdated` list them without needing an install.
- **Hand-written pins and overrides are invisible to Dependabot.** It does not
  update pnpm `overrides`, so a pin added to dodge an advisory becomes a
  permanent *ceiling* that silently holds a package below what its parent
  declares. This already bit us once: an `undici: ^7.28.0` override kept
  resolving undici 7.x after jsdom 30 moved to `^8.7.0`. If you must add one,
  say in a comment why it exists and what would let it go — then remove it as
  soon as the upstream range covers the fix.

The viv release that CI, the Docker release image, `docker compose` and Workshop
download is pinned in four files, and Dependabot does not update them.
`VivVersionPinsGuardTest` fails when the pins differ, so change all four together.

New dependencies are subject to a 3-day supply-chain cooldown (`cooldown` in
`dependabot.yml`, `min-release-age` in `.npmrc`). To pull something newer by
hand — e.g. a same-day security patch — use
`pnpm install --config.minimum-release-age=0`.

### PHP versions

Lamb supports every PHP version in `composer.json`'s `require` (currently
8.4.1 or newer, with 8.6 the newest tested). The defaults stay on 8.5 until
#1026 (Make PHP 8.6 the default runtime once RedBean ships its 8.6 fix). Two kinds of setting, kept apart:

- **Floor (oldest supported):** `composer.json` `require.php` and
  `config.platform.php` (so the lock never picks a dependency the floor can't
  run), `phpcs.xml` `php_version` and the lower end of `testVersion` (its upper
  end is the newest PHP tested), `phpstan.neon` `phpVersion`, and the CI `test`
  matrix's lowest entry.
- **Default runtime:** Docker images, devbox, devcontainer, DDEV, `.workshop`,
  `.nginx` snippet, single-version CI jobs, and doc examples.

When a new PHP ships, add it to the CI matrix, `testVersion` and the
`docs/index.md` requirements line, then move the defaults.
`PhpTestedVersionsGuardTest` fails when those three name different ranges.
Raise the floor only when that version reaches end of life.

## Project Structure

```
lamb/
├── src/                  # Application source (web root)
│   ├── index.php         # Entry point: bootstrap, routing, view dispatch
│   ├── bootstrap.php     # DB init (SQLite via RedBean) + session setup
│   ├── config.php        # INI-based config stored in DB; load/save/validate
│   ├── constants.php     # Static app-wide constants (POST_VERSION, SESSION_LOGIN, …)
│   ├── export.php        # Site export: archive layout, manifest, zip assembly
│   ├── routes.php        # register_route() / call_route() helpers
│   ├── lamb.php          # Core helpers: parse_bean, parse_tags, permalink, visibility clauses, redirects
│   ├── post.php          # Post helpers: populate_bean, parse_matter, slugify, finalize_slug
│   ├── restore.php       # Lamb export importer: archive reader, manifest validation, post/asset restore
│   ├── response.php      # Response helpers: pagination, conditional GET/304, 404, upgrade_posts
│   ├── response/         # Route handlers (respond_*, redirect_*), split by area
│   │   ├── auth.php      # Login/logout/settings
│   │   ├── export.php    # /export download (login required)
│   │   ├── feeds.php     # Home, drafts/trash/scheduled, mentions, search, tag, Atom + JSON feeds
│   │   ├── posts.php     # Status/slug pages, create/edit/delete/restore
│   │   └── upload.php    # Image upload + WebP conversion
│   ├── security.php      # require_login(), require_csrf()
│   ├── theme.php         # Template helpers, part(); more helpers in theme/
│   ├── theme/            # Theme helper split: assets.php (styles/scripts), formatting.php (escape, human_time), meta.php (opengraph, titles)
│   ├── cron.php          # The /_cron run: lock, rate limit, migrations, housekeeping, feed crawl, notification drains
│   ├── cron/             # README.md only: the design of the /_cron run (cron.php)
│   ├── http.php          # get_request_uri(); shared HTTP client: fetch(), parse_status_line()
│   ├── hooks.php         # Hook API (actions, filters, module loader)
│   ├── modules/          # Optional features, one directory each, loaded via Hooks\load_modules(); see modules/README.md
│   │   ├── highlight/    # Syntax highlighting of fenced code blocks (Phiki)
│   │   ├── known/        # Known (RSS export) import source for bin/lamb import
│   │   ├── micropub/     # Micropub endpoint (taproot/micropub-adapter subclass) + media endpoint; indieauth.php: its settings and IndieAuth discovery links; syndication.php: the "Also on" links
│   │   ├── webmention/   # Webmention receiving, /mentions, outbound sending queue (via /_cron), its tables, its templates (theme/parts/)
│   │   ├── network/      # The feed reader: network.php (crawl, hook callbacks), sources.php (config/SimplePie), json_feed.php (JSON Feed), ingest.php (item→post), status.php (feedstatus health bean)
│   │   ├── wordpress/    # WordPress (WXR) import source for bin/lamb import
│   │   └── websub/       # WebSub hub pings on publish, hub links in the feeds
│   ├── highlight.php     # Extracts/restores fenced code blocks around hashtag linking
│   ├── LambDown.php      # Parsedown subclass (restricts heading levels)
│   ├── assets/           # Runtime upload storage (created under YYYY/MM)
│   ├── images/           # Shipped static images (default social embed image)
│   ├── themes/
│   │   ├── base/         # Base theme + fallback library (HTML, parts, feeds, CSS)
│   │   └── 2026/         # "Notes" theme — default for new installs
│   └── scripts/          # JS, loaded by folder: top level, logged_in/, <template>/
├── tests/
│   ├── Unit/             # PHPUnit tests (ConfigTest.php)
│   ├── Acceptance/       # Codeception browser tests
│   ├── Functional/       # Codeception functional tests
│   └── Support/          # Codeception support files
├── composer.json
├── phpcs.xml             # Coding standard config
├── codeception.yml       # Test runner config
├── bin/lamb              # CLI: unified importer driver — `bin/lamb import <source> <path>`
└── make-password.php     # CLI utility: hash password → .env
```

## Architecture Overview

### Entry Point & Routing (`src/index.php`)

`index.php` is the single entry point (PHP built-in server or web server rewrite). It:
1. Loads modules (`Hooks\load_modules()`), which only register hooks, then calls `bootstrap_db('../data')` to set up SQLite at `../data/lamb.db`, including the modules' `db.schema` tables
2. Loads config via `Config\load()`, before the session, because the session cookie follows the configured site URL. On a first boot `Config\load()` writes the default INI, so that write now happens before the session exists
3. Defines `IS_HTTPS` (`Http\is_https($_SERVER, $site_url)`) and calls `bootstrap_session($data_dir, IS_HTTPS)` to configure a hardened session
4. Defines constants: `ROOT_DIR`, `ROOT_URL`, `THEME`, `THEME_DIR`, etc.
5. Registers routes using `Route\register_route($action, $callback, ...$args)`
6. Dispatches via `Route\call_route($action)` where `$action` is the first path segment
7. Falls through to `Theme\part('html', '')` to render the outer shell

Routes are plain strings (`'home'`, `'feed'`, `'tag'`, etc.). Slugged posts get a dynamic route registered when their slug matches the current action.

### Namespaces

Each file declares a namespace; functions are called with the namespace prefix:

| File | Namespace |
|------|-----------|
| `bootstrap.php` | `Lamb\Bootstrap` |
| `config.php` | `Lamb\Config` |
| `cron.php` | `Lamb\Cron` |
| `export.php` | `Lamb\Export` |
| `highlight.php` | `Lamb\Highlight` |
| `http.php` | `Lamb\Http` |
| `lamb.php` | `Lamb` |
| `post.php` | `Lamb\Post` |
| `response.php` + `response/*.php` | `Lamb\Response` |
| `restore.php` | `Lamb\Restore` |
| `routes.php` | `Lamb\Route` |
| `security.php` | `Lamb\Security` |
| `theme.php` + `theme/*.php` | `Lamb\Theme` |
| `hooks.php` | `Lamb\Hooks` |
| `modules/highlight/*.php` | `Lamb\Highlight` |
| `modules/known/*.php` | `Lamb\Known` |
| `modules/micropub/*.php` | `Lamb\Micropub` |
| `modules/network/*.php` | `Lamb\Network` |
| `modules/webmention/*.php` | `Lamb\Webmention` |
| `modules/websub/*.php` | `Lamb\Websub` |
| `modules/wordpress/*.php` | `Lamb\WordPress` |

`response/`, `theme/` and `modules/network/` are namespace splits, not new namespaces: each file inside declares the parent's namespace, so callers don't care which file a function lives in.

`modules/known/known.php` and `modules/wordpress/wordpress.php` are thin sources over `Lamb\Import\import_item()`, which holds the one shared pipeline body (dedup, HTML prep, markdown conversion, save, redirects). A new importer adds a source array of callables (`uuid`, `allowed_types`, `title`, `slug`, `dom_pass`, `markdown`, `tags`, `finalize_markdown`, `store_redirects`) passed to that shared function — never a copy of `import_item()` itself.

### Database

RedBeanPHP on SQLite. Production freezes the schema at the end of `bootstrap_db()` (`R::freeze(true)`), so a write naming a column that `Bootstrap\schema()` does not list throws instead of adding the column. `schema()` is core's `SCHEMA` (in `src/bootstrap.php`) plus what modules add through the `db.schema` filter (table => column => `TEXT`/`INTEGER`/`REAL`; core's columns win, unsafe names are skipped), and post indexes come from `POST_INDEXES` plus `db.post_indexes`. `index.php` and `bin/lamb` load modules before `bootstrap_db()`, so a module must not touch the database when it loads. Unit tests run fluid unless a test freezes the schema. Beans are dispensed/loaded with `R::dispense`, `R::load`, `R::findOne`, `R::find`, `R::findAll`.

**Tables used:**
- `post` — blog posts; columns include `body`, `slug`, `title`, `description`, `transformed`, `created`, `updated`, `version`, `import_uuid`, `source_url`, `in_reply_to`, `syndicated_to` (core keeps it from the `syndicated-to` front matter, though the micropub module renders it from `theme.after_entry_content`, which each theme's post list fires after a post's `e-content`), plus module columns: `feed_name`, `feeditem_uuid` and `feed_locked` from the feed reader (`modules/network/`, through `db.schema`, with an index on `feeditem_uuid` through `db.post_indexes`) and `webmentions_pending` from the webmention module. Without a module a new database lacks its columns and an existing one keeps them and their data, so code outside the module names one only when `Bootstrap\post_columns()` lists it or, for a bean write, `Bootstrap\schema()` declares it. What a feed item means outside the feed reader (its "Via" line, no notifications, the edit lock) goes through the `post.attribution`, `post.notifiable`/`post.notifiable_sql` and `post.saving` hooks (`src/modules/network/README.md`), so core's only mention of a feed column is `feed_name` in `Lamb\THIRD_PARTY_MARKER_COLUMNS`, which keeps a removed feed reader's items out of Webmention and WebSub. The Lamb export and restore carry all three through the `export.post_fields` filter and the `restore.post` action, which the feed reader answers, so without it an export has no `feed_locked`/`feed_name`/`feeditem_uuid` keys and a restore leaves those columns alone.
- `option` — key/value store (e.g. `site_config_ini`, `last_processed_date`, `login_fail_*` throttle counters, `welcome_draft_pending`)
- `redirect` — automatic 301 redirects created when a post slug changes; columns: `from_slug`, `to_url`
- `webmention` — received (inbound) webmentions, added by the webmention module (`modules/webmention/`, through `db.schema`, with `webmentionoutbox` and the `post.webmentions_pending` column); columns: `source`, `target`, `post_id`, `type`, `author`, `content`, `status`, `created`, `verified_at`
- `webmentionoutbox` — outbound webmention queue processed by `/_cron`; columns: `post_id`, `source`, `target`, `endpoint`, `status`, `attempts`, `created`, `processed_at`
- `feedstatus` — per-feed health, added by the feed reader (`modules/network/`, through `db.schema`); columns: `feedkey`, `name`, `url`, `last_success`, `last_item_date`, `last_attempt`, `last_error`, `item_count`, `error_message`

**Post versioning:** startup bootstrapping in `bootstrap_db()` stamps legacy rows with `version = 1` via SQL (`UPDATE post SET version = 1 WHERE version IS NULL`). `upgrade_posts()` in `response.php` is still called on read paths, but it now mainly acts as a safety net for unexpected old rows loaded into memory rather than the primary migration mechanism.

**Data migrations:** `Bootstrap\migrate_data()` runs the one-time migrations (`backfill_post_version()`, the feed reader's `migrate_feed_watermarks()` and `migrate_feed_drafts()` through the `data.migrate` hook, `drop_experimental_gate_stamp()`, `rerender_for_module_change()`, `upgrade_all_posts()`) and returns one report line per step. `bin/lamb migrate` and `/_cron` both call it, so neither carries its own copy of the list. The `option` row `data_migrated_for` holds `Bootstrap\code_marker()`, the code the data was last migrated for: `code_digest()`, an md5 over `src/*.php`, the namespace directories below it, the modules under `src/modules/`, `bin/lamb` and `vendor/composer/installed.json`, skipping files the running user cannot read. It is not `code_stamp()`: migrations live in PHP files, and the commit is not always readable by the web server user, which would give the CLI and `/_cron` different markers. No constant is bumped by hand. `process_feeds()` sends `Cache-Control: no-store` and calls `Bootstrap\run_pending_data_migrations()` inside the cron lock and before the `cron_run_due()` gate, so the first `/_cron` request after a code change migrates even when the feed tasks are not due. That request runs as the web server user, which owns `lamb.db`, so it covers an upgrade by a user for whom `bin/lamb migrate` exits 3 (`bin/upgrade` run by a deploy user, a tarball extract, a Docker rebuild). Every `/_cron` request computes the marker, which hashes the code files (about 5 ms), and compares it with the option. The reply opens with `Data migrations: migrated|already current|busy|failed` (`data_migration_result_line()`), which `bin/upgrade` reads: `failed` answers HTTP 500 and stops the run, so the feed cycle never ingests into half-migrated data, and `busy` means the lock is held. A failure, a database error while reading the option included, is logged with `error_log()` and the response names it without its message, because `/_cron` answers anyone. The `data_migration_failed` row holds the time and marker of the last attempt. It is written before the steps and deleted on success, so after a failure or a fatal error the same marker is retried only after `cron_run_due()` allows it, while a new marker migrates at once. `GET /_cron?migrations` runs only the migration step and ends the request, so a client never waits for the feed cycle. A plain `/_cron` calls `fastcgi_finish_request()` after a run that migrated, if it exists, and keeps the feed output otherwise. OPcache is not checked: with `opcache.validate_timestamps=0`, or a `revalidate_freq` longer than the wait of `bin/upgrade`, the first request after a reset can run the old migration code, and the fix is to reload PHP-FPM. `acquire_cron_lock()` opens the lock file read-only when it cannot open it for writing, so a lock file the CLI created as another user never blocks the web server, and only `flock()`'s would-block answer means `busy`: any other failure returns false (HTTP 500). `bin/lamb migrate` takes the same lock (exit 3 when it is held or cannot be opened or locked, as for the ownership refusal), computes the marker before the steps, records it after a real run, prints the same result line and leaves the marker alone under `--dry-run`. `bin/lamb marker stored|code` prints a marker and changes nothing: `stored` exits 3 for a database of another user, or when the uid is unknown, and never opens it. On exit 3 `bin/upgrade` waits `LAMB_UPGRADE_HEALTH_RETRY_DELAY` (3 s), requests `/_cron?migrations` with `curl -L` and without `-f` (so a 500 body is parsed), asks again up to five times on `busy`, and reads the result line; it streams `bin/lamb migrate` through `tee` to a temp file. It never prints the rollback hint for the migration step, because migrations only move forward and old code on migrated data is worse: `failed` exits 1 and points to the error log, a timeout, a 502/504 or a missing result line warns and goes on to the health check, and a `bin/lamb migrate` exit other than 0 or 3 exits 1 saying the data may be partly migrated. After a failed health check it prints the hint only when the marker read before the reset (`bin/lamb marker stored`) equals the new code's marker (`bin/lamb marker code`) and the step answered `already current`; an unreadable or empty marker counts as migrated. Without `SITE_URL` or `curl` it prints `sudo -u <owner> bin/lamb migrate` as a hint (`setpriv --reuid=<uid> --regid=<gid> --clear-groups bin/lamb migrate`, as root, when the owner has no name: GNU `stat` prints UNKNOWN, BSD `stat` prints the number, and sudo 1.8.30 and later refuses a uid it cannot find) and never runs sudo. `check_removed_settings` stays in `bin/lamb`: its lines name stored settings, which an unauthenticated response must not print. `DECISIONS.md` (2026-11-21) has the reasons.

**Welcome draft:** when `ensure_schema()` finds none of the `SCHEMA` tables, `create_new_database()` builds them and writes a `welcome_draft_pending` row to `option` in one write transaction. `bootstrap_db()` saves no post. `src/index.php` calls `Bootstrap\seed_welcome_draft()` only for a logged-in request (`isset($_SESSION[SESSION_LOGIN])`), after the timezone and the post subscribers are set, so health checks and bots never read the row. It saves the draft, whose published body links `DO_YOU_RUN_LAMB_URL`, through `Post\save()`. In that transaction (`extra_writes`, under the write lock) it rolls back if `post` holds any row other than the draft (a Micropub create, a feed item, an import, a trashed post), and otherwise deletes the pending row, where the DELETE affecting a row is the claim that serialises concurrent requests. After a rollback it deletes the pending row in a separate statement. A failure is logged and deleted the same way, and if that delete fails too the next request retries and logs again. `bin/lamb import` does nothing for the draft, and `bin/lamb migrate` leaves the row. `DECISIONS.md` (2026-11-20) has the reasons. Publishing the draft goes through `Post\save()`, so the webmention queue picks the link up with no code of its own. Every acceptance test starts on a new database, so `/drafts` holds this draft in each test once it has logged in.

### Configuration

Config is stored as raw INI text in the `option` table under key `site_config_ini`. On first run it bootstraps from built-in defaults. Edit it at `/settings` (login required).

Core config keys: `author_email`, `author_name`, `site_title`, `site_url`, `site_description`, `timezone`, `theme`, `following_url`, `[menu_items]`, `[footer_items]`, `[me]`, `[redirections]`. Modules declare their own through the `settings.fields` filter (`Config\module_settings()`; see `src/modules/README.md`): the feed reader `[feeds]` and `feeds_draft`, WebSub `websub_hubs`, Micropub `authorization_endpoint`, `token_endpoint`, `indieauth_metadata` and `[syndicate_to]`. A module's settings join the default INI (so they seed a first boot and are the defaults and shape schema) and the /settings form only while it is loaded; stored values outlive it.

### Post Content Format

Post bodies are Markdown with optional YAML front matter separated by `---`:

```
---
title: My Post Title
---

Post content here. Use #hashtags inline.
```

`parse_matter()` extracts YAML and normalises keys before matching (`normalize_matter_keys()`: lower-cased, underscores → dashes), so `Title`/`title` and `in_reply_to`/`in-reply-to` collapse onto canonical keys — this smooths over mobile auto-capitalisation and the underscore/dash ambiguity. If `title` is present and `slug` is absent, it derives `slug` from `title` via `slugify()`. If `slug` is explicitly present in front matter, that value is used.
`parse_matter()` reads a block that is not valid YAML as no front matter, which drops every field in it (including `draft: true`). So every path that saves text an author wrote — `redirect_created()`, `redirect_edited()` and the Micropub create/update callbacks — calls `Post\front_matter_error()` first and refuses on a message: the web forms flash it and re-render with the typed text (`preload_text()`, `respond_edit()`), Micropub answers 400 `invalid_request`. Feed ingestion and `bin/lamb import` build their own front matter, so they do not call it.
`parse_bean()` runs Markdown → HTML, extracts tags, stores `transformed`, `description`, and front-matter-derived fields on the bean.
`LambDown` extends Parsedown with safe mode on and restricts `#` headings (must be `# ` with a space).

On `main`/`release`, slugs are effectively immutable after creation: editing a post will not overwrite an existing slug from changed front matter or title. New page-like posts get their slug at creation time; status posts keep the numeric `/status/<id>` permalink.

### Theming

`Theme\part($name, $dir)` includes `THEME_DIR/$dir/$name.php`, falling back to `src/themes/base/` and then to the template directories modules add through the `theme.part_dirs` filter. Custom themes only need to override specific parts.

**Theme parts (base):**
- `html.php` — outer HTML shell (includes `parts/home.php`, etc.)
- The Atom and JSON feeds are **not** theme parts — they are rendered in code by `Lamb\Response\render_atom_feed()` / `render_json_feed()` (`response/feeds.php`). A theme cannot override them: a `feed.php` / `feed_json.php` in a theme directory is simply never read.
- `parts/home.php`, `status.php`, `edit.php`, `search.php`, `tag.php`, `login.php`, `settings.php`, `404.php`, `drafts.php`, `scheduled.php`, `trash.php`
- `parts/_items.php` — post list partial
- `parts/_pagination.php` — pagination partial
- `parts/_related.php` — related posts partial

**Module parts:** `src/modules/webmention/theme/parts/_webmentions.php` (received webmentions under a status page, printed from `theme.after_content`) and `mentions.php` (the `/mentions` template). The core themes hold no webmention template, markup or call (`ThemeWebmentionsPartTest` fails on any file under `src/themes/` naming "mention"), so deleting the module leaves them working.

---

## Theme System — Complete Reference

### How themes are selected

`index.php` reads `$config['theme']` (set via the INI config at `/settings`) and resolves it through `Theme\resolve_theme()`, which sanitises the value and falls back to `'base'` when it names no directory under `src/themes/` — a missing key, a malformed `[theme]` section, a typo, or a deleted custom theme all resolve the same way:

```php
define("THEME",     Theme\resolve_theme($config['theme'] ?? null));
define("THEME_DIR", ROOT_DIR . '/themes/' . THEME . '/');   // absolute FS path
define("THEME_URL", 'themes/' . THEME . '/');               // URL prefix (relative)
```

`ROOT_DIR` is `src/`. So `THEME_DIR` for a theme named `news` resolves to `src/themes/news/`.

To activate a theme, pick it in the Theme field at `/settings` (the list is the directories under `src/themes/`), or set `theme = news` in the stored INI.

New installs are seeded with `theme = 2026` (the "Notes" theme) via `Config\get_default_ini_text()`. An install with no `theme` key set falls back to `theme = base` via `Theme\resolve_theme()` at read time — nothing is rewritten in storage.

### Theme settings (`settings.php`)

A theme declares its own settings fields in `src/themes/<name>/settings.php`, which returns `field key => ['label' => …, 'default' => …]`. `Config\theme_settings()` `require`s it for the active theme (`THEME_DIR`) when `/settings` loads, once per request (a file that declares a function would be a fatal error on a second `require`). A missing file, or one that returns a non-array, declares no fields. A file that throws or does not parse also declares none, and the base `parts/settings.php` shows a notice naming the file, because `/settings` is the way back from a broken theme. With fields, that part shows a Theme tab of text inputs named `theme_settings[<key>]`, tied to the Configuration form with the `form` attribute so one save posts both. The tab's save button has `formnovalidate`: the Configuration panel's required fields are hidden while the tab is open, and a browser cannot show its message for a hidden field, so the server's own checks report the problem in the flash. `Config\settings_form_prefill()` returns the values to show (`theme`), by the same posted-or-stored rule as the other fields. `Config\form_to_ini()` rebuilds the active theme's `[theme_<name>]` section from the declared keys the post carries, leaves an empty field out, and keeps everything else: other themes' sections, stored keys the file no longer declares, and declared keys the post lacks. Lamb does not merge the declared defaults into `$config`: the theme reads `$config['theme_<name>']['key'] ?? 'default'`, and the default is the form placeholder. `docs/themes.md` has the example.

### Part resolution (`Theme\part`)

```php
Theme\part($name, $dir = 'parts')
```

1. Looks for `THEME_DIR . $dir . '/' . $name . '.php'`
2. Falls back to `src/themes/base/$dir/$name.php`
3. Falls back to `<module dir>/$dir/$name.php` for each directory the `theme.part_dirs` filter returns (`Theme\part_path()`); the webmention module adds `src/modules/webmention/theme`. A module's templates come last, so a theme overrides one by shipping a part of the same name
4. Throws `RuntimeException` if none exists

`$name` and `$dir` are sanitised (only `[a-zA-Z0-9-_]` allowed — dots and slashes are stripped).

`html.php` is the only file called with an empty `$dir`:

```php
Theme\part('html', '');   // → src/themes/<theme>/html.php
```

Everything else is called as `part($template)` from inside `html.php`, which uses the default `$dir = 'parts'`.

### Render flow

```
index.php
 └─ Theme\part('html', '')          → html.php
     ├─ Theme\part($template)        → parts/<template>.php  (home / status / tag / …)
     │   └─ Theme\part('_items')     → parts/_items.php
     ├─ Theme\part('_related')       → parts/_related.php    (status only)
     └─ Theme\part('_pagination')    → parts/_pagination.php
```

`$template` equals the first URL segment (`home`, `status`, `tag`, `search`, `edit`, `login`, `settings`, `404`, `drafts`). For a slugged post URL it is set to `'status'`.

### Global variables available in every part

| Variable | Type | Contents |
|----------|------|----------|
| `$config` | `array` | Full config: `site_title`, `author_name`, `author_email`, `menu_items`, `feeds`, `theme`, … |
| `$data` | `array` | Route-specific data (see table below) |
| `$template` | `string` | Current template name (`home`, `status`, `tag`, …) |

### `$data` keys by template

| Template | Keys always present | Keys sometimes present |
|----------|--------------------|-----------------------|
| `home` | `posts`, `pagination`, `title` | `home_post` (the published post slugged `home`, first page only; excluded from `posts`; the base theme renders it above the timeline, so a custom `parts/home.php` must render it itself) |
| `status` / slugged post | `posts` (single-item array), `title` | — |
| `tag` | `posts`, `pagination`, `title`, `intro`, `feed_url` | — |
| `search` | `posts`, `pagination`, `title`, `intro` | — |
| `drafts` | `posts`, `pagination`, `title` | — |
| `settings` | `title`, `ini_text` (the stored INI, which the form is prefilled from via `Config\settings_form_prefill()`), `theme_settings` (what `Config\theme_settings()` read from the active theme's `settings.php`), `redirects` | `feed_statuses` (added by the feed reader through `settings.data`), `form_values` (the typed fields, on a refused save) |
| `mentions` | `title`, `mentions` (list of `{mention, post}`: the received webmention bean and the bean of the live post it mentions) | — |
| `404` | `action` | — |

**`$data['posts']`** is an array of RedBeanPHP `OODBBean` objects. Each bean exposes:

| Property | Description |
|----------|-------------|
| `$bean->id` | Integer primary key |
| `$bean->title` | Post title (may be empty for status posts) |
| `$bean->slug` | URL slug for page-style posts; created from front matter/title on first save and preserved on later edits on `main`/`release` |
| `$bean->body` | Raw Markdown source |
| `$bean->transformed` | Pre-rendered HTML (use this in templates — never re-render `body`) |
| `$bean->description` | Plain-text excerpt (auto-generated) |
| `$bean->created` | Datetime string (e.g. `2024-03-01 12:00:00`) |
| `$bean->updated` | Datetime string |
| `$bean->feed_name` | Source feed name (only present for ingested feed items; a feed reader column) |
| `$bean->feeditem_uuid` | MD5 dedup key (only for feed items) |
| `$bean->import_uuid` | MD5 dedup key for posts brought in by an importer (WordPress, Known, lamb export) |
| `$bean->source_url` | Permalink of the original feed item (only for feed items; `Theme\attribution()` links it through the feed reader) |
| `$bean->is_menu_item` | Truthy if the post is pinned as a menu or footer item |

**`$data['pagination']`** shape (when present):

```php
[
  'current'     => int,    // current page number
  'per_page'    => int,    // posts per page
  'total_posts' => int,
  'total_pages' => int,
  'prev_page'   => int|null,
  'next_page'   => int|null,
  'offset'      => int,
]
```

### Theme helper functions (`Lamb\Theme` namespace)

All helpers must be imported with `use function Lamb\Theme\<name>` before use.

| Function | Returns | Description |
|----------|---------|-------------|
| `escape($str)` | `string` | `htmlspecialchars` for HTML5 output — use on every user-supplied value |
| `site_title($type='html')` | `string` | `<h1>` wrapping `$config['site_title']`, or plain text if `$type !== 'html'` |
| `page_title($type='html')` | `string` | `<h1>` wrapping `$data['title']` (falls back to `site_title`) |
| `page_intro()` | `string` | `<p>` wrapping `$data['intro']`, or `''` |
| `li_menu_items()` | `string` | `<li><a>` tags from `$config['menu_items']` |
| `date_created($bean)` | `string` | `<a><time>` linking to the post permalink with human-readable timestamp |
| `attribution($bean)` | `string` | The `post.attribution` filter's HTML, or `''`. The feed reader makes it a "Via <a>" link for a feed item (`$bean->source_url`, falling back to the feed URL from config) |
| `action_edit($bean)` | `string` | Edit button (logged-in only), or `''` |
| `action_delete($bean)` | `string` | Delete form (logged-in only), or `''` |
| `the_entry_form()` | `void` | Renders the quick-post `<form>` (logged-in only) |
| `the_styles()` | `void` | Emits `<link rel="stylesheet">` for `styles/styles.css` in the active theme |
| `the_scripts()` | `void` | Emits `<script defer>` tags for application scripts in `src/scripts/`; logged-in users also get `src/scripts/logged_in/*.js` |
| `the_opengraph()` | `void` | Emits `<meta>` OG/Twitter tags (status template only) |
| `the_robots()` | `void` | Emits `<meta name="robots" content="noindex, nofollow">` when the response is marked noindex (private routes, `?preview=` links); nothing otherwise |
| `the_preconnect()` | `void` | Emits `<link rel="preconnect">` and `dns-prefetch` for up to 3 distinct remote origins in the `src`/`srcset`/`poster` URLs of `$data['posts']` bodies |
| `part($name, $dir='parts')` | `void` | Includes a theme part (see resolution rules above) |
| `part_path($name, $dir, $theme_dir)` | `?string` | The file `part()` would include, or `null` (same resolution rules) |
| `csrf_token()` | `string` | Returns (and creates if needed) the current session CSRF token |
| `related_posts($body)` | `array` | Posts sharing hashtags with `$body`; returns `['posts' => OODBBean[]]` |
| `human_time($timestamp)` | `string` | Human-readable relative time ("3 hours ago", "Monday at 2:15 pm", …) |
| `redirect_to()` | `string` | Sanitised `?redirect_to=` query param value |

Additional helper from `Lamb\Config`:

| Function | Returns | Description |
|----------|---------|-------------|
| `is_menu_item($slugOrId)` | `bool` | True if the value matches a configured menu or footer item slug/id — use to hide those posts from feed lists |

### Constants available in parts

| Constant | Value / Description |
|----------|---------------------|
| `ROOT_URL` | Full base URL, e.g. `https://example.com` |
| `ROOT_DIR` | Absolute path to `src/` |
| `THEME` | Active theme name string |
| `THEME_DIR` | Absolute path to active theme directory (trailing `/`) |
| `THEME_URL` | Relative URL to active theme directory, e.g. `themes/news/` |
| `SESSION_LOGIN` | Session key `'logged_in'` — check `isset($_SESSION[SESSION_LOGIN])` for auth |
| `HIDDEN_CSRF_NAME` | CSRF field name `'csrf'` |
| `SUBMIT_CREATE` | Submit button label `'Create post'` |
| `SUBMIT_EDIT` | Submit button label `'Update post'` |

### CSS asset loading

`the_styles()` takes no arguments and always loads `styles/styles.css` from the active theme. There is no multi-file or concatenation mechanism — put everything in one CSS file per theme.

`Theme\styles_markup()` decides how it is served. When the minified stylesheet is ≤ 20 KB it is **inlined** as a `<style>` tag (minified via `Theme\minify_css()`, with relative `url()` font references rewritten to absolute via `Theme\rewrite_css_urls()`) so first paint isn't blocked on a separate CSS request — the main mobile-PageSpeed win for a single-file theme. Larger or unreadable stylesheets fall back to an external `<link rel="stylesheet">` whose URL is `THEME_URL . 'styles/styles.css'` with a content-hash cache-buster (`?ver=<md5>`). The two preloaded fonts in `html.php` keep their absolute URLs, which match the rewritten `url()` targets, so inlining does not double-fetch them.

### JavaScript asset loading

`the_scripts()` takes no arguments. It does not load scripts from the active theme directory.

It discovers scripts from the folder layout through `Theme\script_groups()`, so there is no list to edit. To add a script, drop a `.js` file into one of these folders:

- `src/scripts/` loads on every page.
- `src/scripts/logged_in/` loads only when the user is logged in.
- `src/scripts/<template>/` loads only on the page whose template has that name, such as `search` or `settings`.

Within a folder, files load in name order, except that `shorthand.js` loads first because every other script calls its `onLoaded()`.

### Upload asset storage

User-uploaded files live under `src/assets/`, not under theme directories.

`respond_upload()` stores files in `src/assets/YYYY/MM/` and returns Markdown image links pointing at those uploaded files. JPEG/PNG uploads are re-encoded to WebP via GD (`Response\convert_to_webp()`, gated by `Response\should_convert_to_webp()`) and downscaled so their longest edge is at most 1600px (`Response\scaled_dimensions()`) — large screenshots are not served at full resolution to phones; GIF/WebP/AVIF are stored unchanged, and any conversion failure falls back to storing the original bytes. The same conversion is applied to Micropub uploads (inline `photo` files and the media endpoint) in `modules/micropub/micropub.php`. Deployment setups that support uploads must ensure `src/assets/` is writable by the web server or PHP-FPM user.

### `.gitignore` exemption

Unknown subdirectories under `src/themes/` are ignored so users can install a custom theme alongside their clone of the repo without it appearing in `git status`. The shipped themes (`base`, `2026`) are explicitly un-ignored at the directory level, so `git add` on their files works normally without `-f`.

To ship a new theme as part of the repo, add one line to `.gitignore`:

```
# in .gitignore
!src/themes/news/
```

After that, `git add` works normally for all files inside the theme.

### Personal modules

`.gitignore` ignores every directory under `src/modules/` except the shipped modules, which it lists one by one, and `tests/Unit/Personal/` for their tests. A new shipped module needs its own `!src/modules/<name>/` line, or `git add` refuses its files; `PersonalModulesGitignoreGuardTest` fails when a tracked module lacks one. Core fires two hooks for them: `theme.after_home_post` (base `parts/home.php`, after the home post; a theme that ships its own `parts/home.php` must fire it there) and `content.timestamp` (folded into `latest_content_timestamp()`, never lowering it). `docs/personal-modules.md` is the user page, and its child `docs/writing-modules.md` the guide to writing a module. That guide's hook table lists the hooks of the "Hooks fired by core" list in `src/modules/README.md`, and `DocsHookListGuardTest` fails when the two name different hooks or kinds, or that list names a hook no core file mentions, so a new hook needs a list entry and a table row of the same kind.

### Minimal new theme checklist

A theme only needs to override the files that differ from `base`. The absolute minimum is a stylesheet:

```
src/themes/<name>/
└── styles/
    └── styles.css     ← required (the_styles() always loads this path)
```

Add `html.php` only if the HTML shell (nav, header, footer) changes. Add individual `parts/*.php` files only for the page templates that differ visually. All other parts fall back to `base` automatically. (The feeds are rendered in code, not a theme part — see above; a `feed.php` in a theme is never read.)

### Typical file set (for a full redesign)

```
src/themes/<name>/
├── html.php                  # header, nav, outer shell, footer
├── styles/
│   └── styles.css
└── parts/
    ├── home.php              # homepage (calls the_entry_form, site_title, part('_items'))
    ├── _items.php            # post list / card grid
    ├── status.php            # single post (usually just delegates to _items)
    ├── tag.php               # tag archive
    └── search.php            # search results
```

Parts you rarely need to override: `edit.php`, `login.php`, `settings.php`, `404.php`, `drafts.php`, `_related.php`, `_pagination.php`.

### Security

- CSRF: token stored in session, verified in `Security\require_csrf()`, consumed after use
- `respond_upload()` (`src/response/upload.php`) and `respond_checkbox()` (`src/response/posts.php`) call `Security\require_login()` but deliberately skip `require_csrf()` — both fire mid-composition/mid-edit, and consuming the single-use token there would break the subsequent form submit's own CSRF check. Their protection rests entirely on `LAMBSESSID`/`lamb_logged_in` being `SameSite=Strict` (a cross-site POST carries neither cookie, so no session, so `require_login()` redirects). That invariant is pinned by `testSessionCookieIsSameSiteStrict()` / `testGetCookieOptionsSameSiteIsStrict()` rather than assumed — see #536
- Login brute-force throttle (#443): after `LOGIN_THROTTLE_MAX_FAILURES` failed `/login` attempts from one client address, further attempts are refused for `LOGIN_THROTTLE_WINDOW` with `429` + `Retry-After`, checked *before* `password_verify()` so a blocked client costs no bcrypt. The counter is a `login_fail_<hmac(ip)>` row in the `option` table (no session exists on `/login` — see #462), cleared on a successful login and lazily pruned on the failure write path. Refused attempts are not counted, so retrying can't extend a block. `client_ip()` reads `REMOTE_ADDR` only — `X-Forwarded-For` is attacker-controlled on a directly-exposed install and would hand out a fresh bucket per request
- Session hardening: `httponly`, `secure` (HTTPS), `SameSite=Strict`, user-agent validation. `index.php` decides once per request whether it is HTTPS and defines `IS_HTTPS`; the session cookie (`Bootstrap\configure_session()`) and the other cookies (`Response\get_cookie_options()`) both read it, so they cannot disagree. Trust model (#995): behind a TLS-terminating proxy the connection Lamb sees is plain HTTP, so `Http\is_https()` also counts a request whose Host (port, case and a trailing dot ignored) is the host of an `https://` canonical site URL (`LAMB_SITE_URL` or `site_url`). The author configured the site URL, so Lamb trusts it. `X-Forwarded-Proto` is not read, because any client can send it and Lamb has no setting that names a trusted proxy. A plain-HTTP request to any other host, such as the same install reached by IP address or a staging copy of the database, is not HTTPS: a browser drops a Secure cookie from an `http://` origin, so the owner could not log in to fix `site_url`. For the same reason `respond_settings()` warns, without blocking the save, when the owner saves an `https://` site URL for the host of a plain-HTTP request
- Auth: password stored as bcrypt hash in env var `LAMB_LOGIN_PASSWORD` (base64-encoded)
- Login sets `$_SESSION[SESSION_LOGIN]` and a `lamb_logged_in` cookie; logout destroys the session and expires both cookies
- Sessions are only started for (previously) logged-in users: `Bootstrap\should_start_session()` checks for the `lamb_logged_in` or `LAMBSESSID` cookie, so anonymous visitors get no `Set-Cookie` and no no-cache headers and their pages stay cacheable. Routes that need a session for an otherwise-anonymous request (the login page, CSRF POSTs, flash-before-redirect) call `Bootstrap\start_session()` explicitly. `Bootstrap\cache_headers()` emits `max-age=300` + `Vary: Cookie` for anonymous responses and private/no-store for logged-in ones (session cache limiter is disabled so it never fights these)
- Conditional GET: anonymous content pages and feeds carry `ETag`/`Last-Modified` validators derived from the most recently updated post **and the last config edit** (`Response\latest_content_timestamp()` takes the `max()` of the latest post `updated` and `Config\config_modified_timestamp()`), and `Response\send_304_if_current()` short-circuits with `304 Not Modified`. `Last-Modified` is the second-resolution `max()` of the two timestamps, but the `ETag` (`Bootstrap\content_etag()`) keeps the timestamps as **distinct components** (`"<content>-<config>-<code>"`) so a settings edit that lands in the same whole second as the latest post still changes the validator and invalidates caches. The code component is `Bootstrap\code_stamp()`: the first 8 characters of an md5 of the checked-out git commit (`.git/HEAD`, following a ref through loose or packed refs; 40- or 64-hex), hashed so the public header does not reveal the running version. With no `.git` (a tarball install) it uses the root package `reference` in `vendor/composer/installed.php`. Git installs therefore follow the checked-out commit even without `bin/upgrade`; tarball installs follow the installed release. `installed.php` alone is not enough because viv's no-op install does not rewrite it when only code changes (svandragt/vivace#408). Known gaps: an unreadable `.git` falls back to `installed.php`; worktree and submodule installs (where `.git` is a file) also fall back; custom-theme edits made in place do not change the commit; and only the `ETag` carries the stamp, so clients that send only `If-Modified-Since` are not covered (`If-None-Match` takes precedence, RFC 9110). The login page and 404 responses are excluded. Feeds use a longer `max-age` (`Response\feed_cache()`). `Config\save_ini_text()` stamps `updated` on the config row so settings changes invalidate cached pages immediately
- Admin-only JS files are conditionally loaded via `asset_loader()`. Asset URLs are cache-busted with a content hash (`Theme\asset_version()` → `md5_file`), so editing a CSS/JS file invalidates the `?ver=` query

### Feed Ingestion (Cron)

`GET /_cron` triggers `Cron\process_feeds()` (`src/cron.php`). After it takes the cron lock, and before the rate-limit check, it runs the data migrations when the code has changed (see Data migrations above). It then reads `[feeds]` from config, fetches each RSS/Atom feed via SimplePie, and creates/updates posts. Rate-limited: minimum 1 minute between full runs, 30 minutes per feed. Feed items get a `feeditem_uuid` (md5 of feed name + item ID) for deduplication. The webmention module's first `cron.fetch` step, before the feed crawl, queues webmentions for posts still marked `webmentions_pending` (`Webmention\enqueue_pending_posts()`, at most `ENQUEUE_SWEEP_LIMIT` per run). `Webmention\mark_pending()`, a `post.saving` callback inside `Post\save()`'s transaction, writes a random token to the column on a `notify` save of a post that sends webmentions (`is_notifiable()`: not a draft, and no `post.notifiable` callback refuses it, as the feed reader does for a feed item), so it commits with the row. Trash and restore queue or cancel deletion re-sends the same way, through `post.trashing` and `post.restoring` inside `change_post_state()`'s transaction. `enqueue_for_post()` clears it, only while the row still holds the token its bean carries, in the same transaction as the rows it queues (`enqueue_outbound()`'s `$claim` callback, which also makes a call with a stale token write nothing), so a `post.published` queueing that failed (a publish or an edit) is retried and a slow queueing of an earlier save cannot clear a later save's mark. The sweep reads only the ids up front and each post just before queueing it. Imports and checkbox toggles do not notify, so they never set it. Its last `cron.run` step, after WebSub's, drains the outbound webmention queue via `Webmention\process_outbound()`.

### IndieWeb Endpoints

- `/micropub` + `/micropub-media` (`modules/micropub/`; the endpoint code in `micropub.php` loads only on those requests) — Micropub create/update/delete/undelete and media uploads, built on `taproot/micropub-adapter` (`LambMicropubAdapter`); tokens are introspected against the configured `token_endpoint`. Both endpoints choose the token through `request_access_token()` (Bearer header, else the trimmed `access_token` form field; both at once is a `400`), and `/micropub` hands the adapter that token via `with_access_token()` because the adapter's own `getAccessToken()` is looser. No function in `modules/micropub/micropub.php` may exceed 60 lines (`MicropubFunctionLengthGuardTest`): split a handler into named steps rather than raising the limit
- `/webmention` (`modules/webmention/`) — receives and verifies inbound webmentions (stored in the `webmention` table, rendered per post by the module's `parts/_webmentions.php`, and across all live posts, newest verified first and bounded by `WEBMENTION_DISPLAY_LIMIT`, by `/mentions` (`respond_mentions()`, login required; `count_webmentions()` feeds the admin toolbar count)); publishing/editing a post enqueues outbound webmentions in `webmentionoutbox`, sent by `/_cron`
- WebSub (`modules/websub/`) — pings the `websub_hubs` configured hubs when a post publishes
- `Link` headers come from the `http.link_headers` filter: the micropub module adds `authorization_endpoint`, `token_endpoint` and `micropub`, the webmention module `webmention`
- The theme `html.php` files fire the `theme.head` action, where the micropub module emits the same endpoints as `<link>` tags, plus `rel="indieauth-metadata"` from the optional `indieauth_metadata` setting. A custom theme must fire `theme.head` to advertise module links

### Pagination

`paginate_posts($source, ...)` in `response.php` handles both array-based and DB-based pagination. It uses the fixed page size `POSTS_PER_PAGE` (10) and `?page=` from query string.

## Coding Standards

- Lamb follows PSR-12 as `phpcs.xml` configures it, not the Human Made
  HM-Minimum standard. Where the `human-made-standards:php-standards` skill
  differs, follow the existing files in `src/`: they use plain file names such
  as `post.php`, not `class-*.php` or `namespace.php`, and no namespace has a
  `bootstrap()` function.
- **PSR-12** with PHPCompatibility checks for PHP 8.4-8.6 (`testVersion` in `phpcs.xml`).
  PHPCompatibility 9.3 only knows PHP up to 8.0, so `composer.json` pins
  `10.0.0-alpha3@alpha` (needs phpcs 4). Drop the `@alpha` flag and the exact pin
  once 10.0.0 is stable. `phpcs.xml` excludes `NewTrimCharactersDefault`, which
  flags every `trim()` call without a character list.
- Line length limit disabled (`Generic.Files.LineLength.TooLong` excluded)
- Side effects with symbols allowed (`PSR1.Files.SideEffects.FoundWithSymbols` excluded)
- Underscore method names allowed in tests
- Every user-visible change adds a fragment file in `changelog.d/` in the same
  commit as the code, named `<issue>.<type>.md` (or `<issue>-<slug>.<type>.md`,
  or `<slug>.<type>.md` with no issue). Don't edit `CHANGELOG.md`: the release
  assembles the fragments into it. Each fragment holds bullets that say what
  the user sees, in plain language, and link the issue as `([#N](url))` when
  there is one. Use the Keep a Changelog types: added, changed, deprecated,
  removed, fixed, security. Internal-only changes (tests, tooling, refactors)
  don't get a fragment. A PR that changes `src/` or `bin/` without one fails CI
  unless it has the `no-changelog` label. See `changelog.d/README.md`.
- Run `viv run lint` before committing

### Comments

**Comment the constraint, not the changelog.**

An inline comment earns its place when reverting the line would look *reasonable*
to a future editor: a coupling across files, a counter-intuitive choice, a guard
whose removal breaks something distant. Write what breaks if the line changes.

Do not narrate the bug a line used to have. That belongs in the commit message,
where `git blame` will find it. Once the code reads correctly on its own, the
comment is noise:

```php
// Noise — archaeology. The line already states this.
// `created` is when the post was published and `updated` when it was last
// changed; the two were wired to the opposite properties, so every scraper
// read a post's edit time as its publication date.
'og:published_time' => $bean->created,

// Earns its place — a coupling the next editor cannot see from here.
// The status is load-bearing: upload-image.js keys on response.ok to tell
// markdown-to-insert from error-to-report.
header('HTTP/1.1 400 Bad Request');
```

Docblocks carry a function's **contract** — `@param`, `@return` and `@throws`
are required (they feed PHPStan and IDE hover) — plus the *local* why: an
invariant, a coupling, a ceiling the next editor will try to remove. Keep that
on the symbol, where it is read at the point of change.

A rationale that runs to a paragraph and explains a *subsystem* rather than a
single function is documentation. Put it in the module's README
(`src/<module>/README.md`) and leave a one-line pointer on the symbol
(`// SSRF model: see modules/network/README.md`), so a design essay lives in one place
instead of being restated across every function it touches. The feed reader
(now `src/modules/network/`) was the first to follow this; see its `README.md`
and the `2026-08-21` decision log entry.

Inline `//` rationale stays scarce — around **8% of non-docblock lines**.

`CommentGuardTest` fails when a PHP comment in `src/` cites an issue number (`#123`)
or a docblock runs past 20 prose lines. Files not yet trimmed are in its
baselines; when you trim one, lower its entry.

## Testing

Tests use **Codeception 5** with PHPUnit underneath.

- **Unit** (`tests/Unit/`): pure PHP, no HTTP. CI runs it in random order and prints `[Seed] N`; reproduce a failure with `vendor/bin/codecept run Unit -o "settings: shuffle: true" --seed N` (`--seed` alone does not shuffle). `tests/Unit/_bootstrap.php` defines `ROOT_URL` once, so a test does not define it. The `RestoreGlobals` extension (`tests/Support/Extension/`) restores `$config`, `$data`, `$template`, `$_SESSION`, `$_GET` and `$_POST` after each Unit test, so a test needs no save and restore of its own for them.
  A route handler that ends in `exit()` (`respond_micropub()`, `respond_micropub_media()`) runs through `Tests\Support\EndpointProbe`, which executes it in a child process and returns the status, headers and body it sent, with a fake token endpoint for the IndieAuth check. `MicropubEndpointTest` and `MicropubMediaEndpointTest` name each test after the micropub.rocks server test it mirrors.
  A request through the front controller (`/_cron`, or any route via the `request` argument) runs through `Tests\Support\CronProbe`, which includes `src/index.php` in a CLI child process over a temporary `LAMB_DATA_DIR`, with `$_SERVER`, `$_POST` and `$_COOKIE` set from the request. Besides the output, it returns the cookies Lamb set through `setcookie()`, the session's `Secure` attribute and `ROOT_URL`. The CLI keeps no response cookies, so it records `setcookie()` calls instead and reads `session_get_cookie_params()` for the `LAMBSESSID` cookie, whose header PHP writes in C. `tests/Unit/_bootstrap.php` also defines `IS_HTTPS` once, as `false`, so a test does not define it. `SecureCookieSiteUrlTest` uses the probe for cookies.
- **Acceptance** (`tests/Acceptance/`): browser-level via PhpBrowser. Requires `SITE_URL` and `LAMB_TEST_PASSWORD` in `.env`. Generate it with `LAMB_WRITE_TEST_PASSWORD=1 php make-password.php <pw>` — `make-password.php` omits the cleartext `LAMB_TEST_PASSWORD` unless that flag is set.
- **Functional** (`tests/Functional/`): Codeception functional tests.

Config in `codeception.yml` reads env from `.env`.

An acceptance test that calls `haveStoredSettings()` writes the SQLite file from the
test process, which fails against the external server `release-verify.yml` tests (it
owns the file). A test that installs a fixture theme into `src/themes/` has the same problem, because
the external server does not see it. Mark such a test `@group seeds-db`, on the method or the class:
`release-verify.yml` passes `--skip-group seeds-db`, and `SeedsDbGroupGuardTest` fails
the build when a test that seeds is not in the group.

The `without-module` CI job deletes one module directory at a time (one matrix
entry per `src/modules/*/`) and runs the Unit and Acceptance suites with
`--skip-group module-<name>`, and one more entry, `all`, deletes every module
at once and skips all their groups, so core must pass with no module. A test
of a module's own feature, Unit or
Acceptance, carries `@group module-<name>` on the method (on the class only when
every test needs the module); core assertions stay untagged, so split a test
that checks both. If that job fails, either tag the test (it tests the
module) or fix core (it breaks without the module). `src/modules/README.md`
("Tests") has the rules and the local command.

Use `#[\Codeception\Attribute\DataProvider('rows')]` or the `@dataProvider`
annotation for data providers. Codeception ignores PHPUnit's
`#[PHPUnit\Framework\Attributes\DataProvider]` and runs the test once with
no rows, so `DataProviderAttributeGuardTest` fails the build when a test imports it.

A change to a handler behind an HTML form needs an Acceptance test that submits the
real form through its route. A Unit test that calls the handler with arguments the
route never passes is not enough. In 0.16 the edit form posted to `/edit` with no id
in the URL, so a Unit test that passed an id hid a bug that loaded post 0.

### JavaScript unit tests

Client-side scripts in `src/scripts/` are unit-tested with Node's built-in test runner (`node:test`) plus `jsdom` — no extra framework. Run them with `pnpm test` (`node --test "tests/js/**/*.test.mjs"`); CI runs the same via the `js-test` job.

The scripts ship as plain `<script>`-tag globals (no module exports), so tests don't import them. Instead `tests/js/helpers.mjs` (`loadScripts()`) concatenates the source(s), evaluates them inside a `jsdom` window (`runScripts: 'outside-only'`), and returns the requested globals — keeping the shipped files untouched. Handlers registered via `onLoaded` (DOMContentLoaded) attach only after you dispatch a `DOMContentLoaded` event, since jsdom finishes parsing before the eval. See `tests/js/paste-link.test.mjs` for the pattern (faking a `paste` event with `clipboardData.getData`).

### Credential-shaped test fixtures

GitGuardian scans every commit in a pull request. A fixture written as a literal
`KEY='value'` line, or a password assigned a literal string, reads to it as a
committed credential and fails the `GitGuardian Security Checks` run. The check
reports nothing useful — just a link to a dashboard you may not be able to open.

Compose those lines instead of spelling them out:

```php
// Trips the scanner
file_put_contents($dir . '/.env', "LAMB_LOGIN_PASSWORD='the-live-one'\n");

// Does not
$line = sprintf("LAMB_LOGIN_PASSWORD='%s'%s", 'live-install-marker', "\n");
file_put_contents($dir . '/.env', $line);
```

If a scan fails on a commit you have already pushed, editing the file is not
enough: the earlier commit stays in the PR's range and keeps failing. Squash the
branch to a single commit so the literal leaves the scanned history.

### Red-Green TDD

Always follow red-green TDD when adding or changing behaviour:

1. **Write the test first** — it must fail (`vendor/bin/codecept run Unit`) before any implementation is written.
2. **Write the minimum implementation** to make the test pass.
3. **Run again** to confirm green.

Never write implementation code before a failing test exists for it.

### After a bugfix

After fixing any bug, always — without being asked:

1. **Sweep related functionality for the same class of bug.** Identify the other call sites, sibling functions, and code paths that share the faulty pattern (the same helper, the same assumption, the same parsing/encoding step) and check each for the same defect. A bug rarely lives alone — e.g. a fix in one save path usually has twins in the other save paths. Add red-green tests for any further bugs found and fix them.
2. **Identify refactoring opportunities.** Note duplication the fix exposed (e.g. the same logic copy-pasted across sites) and consolidate it behind a single shared helper where doing so removes the duplication without adding complexity. Prefer fixes that collapse the duplication that allowed the bug to diverge in the first place; leave well enough alone when sharing would complicate more than it simplifies.

## Environment Setup

Authentication password is stored hashed in the `LAMB_LOGIN_PASSWORD` environment variable:

```bash
php make-password.php mysecretpassword
# writes LAMB_LOGIN_PASSWORD, SITE_URL to .env
```

The app reads `LAMB_LOGIN_PASSWORD` via `getenv()` at runtime. Production deployments
(FrankenPHP, nginx+php-fpm, Docker) set it as a real environment variable. The PHP
built-in dev server (`viv run serve`) does not load `.env`, so `Bootstrap\load_dotenv()`
reads it in — but **only under the `cli-server` SAPI** and **non-overriding** (a real
env var always wins), so production is unaffected. `phpdotenv` is a dev dependency, so
this no-ops on a `--no-dev` install.

### Claude Code on the web

`.claude/hooks/session-start.sh` provisions the toolchain (viv, pnpm, `.env`,
phpcs's `installed_paths`) at session start, so `viv run lint`, `viv run analyse`
and `vendor/bin/codecept run` work without any manual setup. It exits immediately
unless `CLAUDE_CODE_REMOTE=true`, so devbox, the devcontainer and Workshop keep
their own setup paths.

One remote-only quirk it cannot paper over: **`api.github.com`/`codeload.github.com`
may be blocked** by the environment's network policy, which 403s every dist
download. viv is dist-only — unlike Composer it has no `--prefer-source` fallback
to retry with — so a blocked network here leaves `vendor/` incomplete and the hook
logs a warning rather than working around it. Allowing those two hosts in the
environment's network policy is the only fix; see
<https://code.claude.com/docs/en/claude-code-on-the-web>.

## Branching

- `release` — stable branch for end users running a blog; check out this branch if you want the latest released version
- `main` — active development branch for contributors; branch from this for new feature or fix work
- `next` — next major version targeting
- `*-pinned` — pinned reference branches

For contributors: always branch from `main` for new features. Open an issue first; get agreement from maintainers before building features.

## Pull Requests

When a task's work is complete and pushed, open a pull request for it by default — you do not need to be asked first. This overrides the default "do not open a pull request unless explicitly asked" behaviour.

After opening a pull request, watch its activity and automatically fix failing CI checks — diagnose the failure, push a fix, and repeat until the checks pass — without waiting to be asked. Address clear-cut review feedback the same way; check in before acting only when a fix is ambiguous or architecturally significant.

Keep the PR body short enough to read in a minute, about 200 words. Lead with the symptom and the fix in one or two sentences. In **Why this shape**, give the option you rejected and why, in one to three plain sentences: "Considered streaming to disk; dropped it, 50 MB fits in memory." Leave out function names, line numbers and mechanism there; the diff carries those. List evidence as the command and its result, and keep **Not checked** to one bullet per gap.

Before any bulk PR operation — merging, rebasing, or force-pushing across several PRs — check whether the branches are stacked. Branches can be built on each other even when every PR targets `main`, so a diff or a squash can carry a lower branch's content, and a PR's real base may be another feature branch (check `baseRefName`). Merge stacked PRs bottom-up, re-check each remaining PR's mergeable state after every merge (earlier merges turn later ones `DIRTY`), and never force-push a shared branch without confirming the remote tip is what you expect — another session or GitHub's base-retargeting may have moved it. Prefer merging `main` into the branch over rebasing, so the push stays a fast-forward. When resolving the merge, keep the content the stacked branch legitimately owns rather than blindly taking `main`'s side, and run the tests locally before pushing.

## Deprecations

Lamb removes deprecated work in the **next published major version**. Pre-1.0
that means the next `0.y`: something deprecated in 0.14.0 comes out in 0.15.0.
SemVer itself promises nothing under `0.y.z` ("anything MAY change at any
time"), but `0.y` is the boundary package managers encode and the one this
project holds to.

One published version of grace, then it goes. Deliberately short: Lamb is
pre-1.0 with few users, all of whom can be assumed to be on the most recent
published version.

Before 1.0, theme-facing APIs — theme helper functions, parts, and the hooks
themes fire — may change without a deprecation cycle. Such a change is still
breaking: note it in a `changelog.d/` fragment that tells custom-theme authors
what to change.

The hook API follows the same rule before 1.0: a hook core fires may be
renamed, removed, fired at a different point or given different arguments,
and the registration functions in `src/hooks.php` may change, without a
deprecation cycle. Each such change gets its own `changelog.d/` fragment that
opens with "Breaking for modules:" and tells module authors what to change,
and updates the "Hooks fired by core" list in `src/modules/README.md` and the
hook table in `docs/writing-modules.md` together (`DocsHookListGuardTest`). Adding a hook is
not breaking. `DECISIONS.md` (2026-11-29) has the reasons.

When adding a deprecation:

- Say the version it is removed in, not "a future release" — a notice nobody
  can date is a notice nobody acts on. Name the replacement in the same breath.
- Emit something at runtime where there is somewhere to emit it: `E_USER_DEPRECATED`
  for library-level callers, STDERR for a CLI.
- Update `docs/` to document the replacement as the way to do the thing. A
  deprecated path should never be the primary documented one.
- Removing it is a **breaking change**, so it leads the release notes (see
  `RELEASING.md` step 3) and shapes the version (step 2).

## Philosophy (from README)

- Simple over complex
- Opinionated defaults over settings
- Assume success, communicate failure

When adding features, prefer the minimal implementation. Avoid adding configuration options where a sensible default is sufficient.

<!-- headroom:learn:start -->
## Headroom Learned Patterns
*Auto-generated by `headroom learn` on 2026-06-04 — do not edit manually*

### Shell Command Gotchas
*~2,500 tokens/session saved*
- A foreground `sleep N` followed by another command is BLOCKED by the harness (e.g. `sleep 30 && gh pr checks`). To wait on a condition use an until-loop `until <check>; do sleep 2; done`, run it in the background, or use Monitor. This was hit repeatedly across sessions.
- `grep` is proxied to ripgrep (rtk): BRE alternation `\|` and unescaped parens `(` cause `regex parse error: unclosed group`. Use ERE: `grep -E 'a|b'` and escape literal parens as `\(`. `rtk find` also rejects `-exec`/`-not` — call `find` directly for those.

### Running Acceptance Tests
*~1,500 tokens/session saved*
- `vendor/bin/codecept run Acceptance` needs `LAMB_LOGIN_PASSWORD` and `SITE_URL` in the environment. Source `.env` first: `set -a; . ./.env; set +a` then run. CI passes it via the acceptance suite server env (tests/Acceptance.suite.yml).
- The acceptance server listens on `LAMB_TEST_PORT` from `.env`, which by default is not the dev server's 8747, and the suite frees that port before it starts.

### Editing Files
*~1,200 tokens/session saved*
- Edit/Write fail with "File has not been read yet" unless the file was Read in this session — this fired 15+ times, especially on MEMORY.md, docs/*.md, .gitignore, composer.json, and src files. Read the exact target path before the first Edit/Write to it; don't assume a `git mv`/`sed`-touched file is "read".

### Theme Directory Names
*~600 tokens/session saved*
- The base theme directory is `src/themes/base/` (the old `default` was renamed in PR #289). Greps for `src/themes/default` return nothing — search `base` or `2026`.

<!-- headroom:learn:end -->
