# Decision Log

Architectural and product decisions for the Lamb project.

Entries marked **[deduced]** were reconstructed from code and history rather than recorded at the time.

---

## 2026-11-29 — The feed reader owns the edit lock column

**Status:** Accepted
**Context:** After #1056 and #1064, `feed_locked` was the last feed column in core's `SCHEMA` and in core's export and restore. Only the feed reader writes it (its `post.saving` callback, on an author's edit) and only its crawl reads it, so on a site without the module the column protected nothing. The entry below kept it in core as the author's takeover record.

**Decision:** The feed reader declares `feed_locked` in its `db.schema` and carries it through its `export.post_fields` and `restore.post` callbacks, beside `feed_name` and `feeditem_uuid`. Core no longer names it. Module fields sit after `post_version`, so with the feed reader loaded `feed_locked` moves from before `post_version` to the first module field. The keys and values are unchanged. We rejected a hook for placing module fields anywhere in the entry: a JSON object's key order means nothing to the Lamb restore, which reads by key, nor to any JSON parser, so keeping the old bytes was not worth a positional API.

**Consequences:** A new site without the feed reader has no `feed_locked` column, and an existing one keeps it and its values. Without the module an export has no `feed_locked` key and a restore leaves the column alone, so an archive taken there and restored on a site with the feed reader reads every post as unlocked. A tool that compared export manifests byte for byte sees `feed_locked` move once.

---

## 2026-11-29 — The feed reader carries its columns through export and restore

**Status:** Accepted
**Context:** After #1053 and #1056, the Lamb export and restore were the last core code that named `feed_name` and `feeditem_uuid`, apart from the notification fallback. The feed-columns entry below kept them there on purpose. That way a site that removed the feed reader would still export the values its table kept, and a restore with `--replace` would still overwrite them. Core can only keep doing that by naming the columns, or by a fallback like `THIRD_PARTY_MARKER_COLUMNS`, which brings back the coupling.

**Decision:** Core fires an `export.post_fields` filter for each post's manifest entry and a `restore.post` action when it applies an entry, before the save. The feed reader answers both. Core places module fields between `post_version` and `source_url`, where the feed fields always sat, so with the feed reader loaded an export is byte for byte what it was. Core skips a field that would replace a core key or a key the restore sets on the entry (`damaged`), has an unsafe name or holds a non-scalar, INF or NAN value. Neither hook is fired safely, so a throwing callback fails the export, or stops the restore run at that post as a failed save does, instead of silently dropping the module's state. `feed_locked` stays in core's export and restore: it is core's column, the author's takeover record. (Reversed above: the feed reader now owns `feed_locked` too.)

**Consequences:** This reverses the feed-columns entry's choice for export and restore. A site without the feed reader exports no `feed_name`/`feeditem_uuid` keys, even when its table still holds values, and a restore there leaves those columns as they are rather than clearing stale values. Core's one remaining mention of a feed column is `THIRD_PARTY_MARKER_COLUMNS`.

---

## 2026-11-29 — The WordPress/Known identity migration is removed

**Status:** Accepted
**Context:** `backfill_imported_post_identity()` moved posts that the WordPress and Known importers stamped with `feed_name`/`feeditem_uuid` before 0.13.0 onto `import_uuid`. The feed-columns entry below kept it in core so it would still run on a site that removed the feed reader. It was the last core code that wrote the feed columns outside export and restore. It shipped in 0.13.0 and 0.14.0, which ran it on every boot, and in 0.15.0 and 0.16.0 behind `bin/lamb migrate`. The upgrade floor is 0.14.0 (`docs/upgrading.md`): a database older than that must stop there first. The importers have written `import_uuid` since 0.13.0, and the export shipped in 0.13.0, so an archive exported from a database that passed the 0.14.0 floor carries no unmigrated row. An archive from a database that skipped the floor can, since export and restore carry `feed_name`/`feeditem_uuid` as they are.

**Decision:** Remove the migration and its `bin/lamb migrate` line. Every database at or past the upgrade floor has already run it, so it has nothing left to do. The deprecation policy assumes users are on the latest release, so it needs no grace period. Leave its `option` marker row alone, because nothing reads it.

**Consequences:** This reverses the feed-columns entry's reason for keeping the migration in core. Core's remaining feed-column code is the export and restore fields and `THIRD_PARTY_MARKER_COLUMNS`. A database that skipped the 0.14.0 floor, or a restore from its archive, keeps such rows as feed items. Running 0.16.0's `bin/lamb migrate` once fixes them.

---

## 2026-11-29 — Hooks may change before 1.0, with a breaking changelog entry

**Status:** Accepted
**Context:** Personal modules (#1057) made the hooks core fires a public API: an author's module, outside the repository, registers callbacks on them, and a renamed hook or a changed argument silently stops it or makes it throw. AGENTS.md already let theme-facing APIs change before 1.0 without a deprecation cycle, provided the change is noted as breaking. The hook API had no rule. Holding hooks to the one-version deprecation cycle was considered: every rename would need the old hook fired alongside the new one for a release, with a runtime notice, while the set of hooks is still being shaped by the first personal modules and their feedback (#1001). The hook list was also only in the `src/hooks.php` docblock, which module authors outside the code do not read, and a copy in the docs would drift.

**Decision:** Before 1.0 the hook API follows the theme-API rule. A hook may be renamed, removed, moved or given different arguments, and the registration functions may change, without a deprecation cycle; each change gets a `changelog.d/` fragment opening with "Breaking for modules:" that says what a module has to change. Adding a hook is not breaking. `docs/writing-modules.md` is the user guide and lists every hook with its kind; the `src/hooks.php` docblock stays the reference for arguments and rules. `DocsHookListGuardTest` fails when the two lists name different hooks or kinds, or when the docblock names a hook no core file mentions. `src/modules/README.md` stays the contributor guide and links the user page.

**Consequences:** The hooks can still be reshaped cheaply before 1.0, and authors learn of each change from the release notes rather than from a broken site. A personal module can break on any `0.y` upgrade, which the guide says. Adding or renaming a hook means editing the docblock and the docs table in the same change. The guard checks names and kinds, not the descriptions, so a changed argument still relies on review to reach the docs. At 1.0 the hook API comes under the normal deprecation rule.

---

## 2026-11-29 — CI deletes each module and runs the suites without it

**Status:** Accepted
**Context:** `src/modules/README.md` promises that deleting a module's directory removes the feature without touching core, but nothing checked it: a core file could call a module function or a core test could depend on one, and only a hand run would notice. Tests of a module's own feature fail without the module, so they need excluding. Two ways were considered. A test that skips itself when the module directory is absent needs the same check in every such test, and a missing check still runs and fails, while a check on the wrong test silently hides a core failure in every job. A list of test files per module kept in the workflow would go stale as tests move.

**Decision:** A `without-module` job in `ci.yml` lists `src/modules/*/` and, per module, deletes the directory and runs Unit and Acceptance with `--skip-group module-<name>`. A test of the module's feature carries `@group module-<name>` (Codeception reads the docblock for Cests and PHPUnit test cases), on the class or the methods. The Unit bootstrap and core tests that set a module up register its callbacks only when its directory exists (`module_present()`), so a present module with a renamed callback still fails. A test that checks core and a module at once is split, so its core half keeps running without the module. The job joins the `ci` gate. One PHP version (8.5), no coverage.

**Consequences:** A new module gets its own job without a workflow change. A new module test without the tag fails that module's job, which names the test, so a missing tag is loud rather than silent; a wrong tag only drops a test from one job, and the main `test` job still runs it. A core coupling to a module shows up as a failing untagged test in that module's job. The job does not cover the Functional suite or `bin/lamb` paths without tests. An `all` entry, added later the same day, deletes every module at once and skips every module group, so core is also checked with no module at all; it covers removing several modules at once only in that extreme, not every combination.

---

## 2026-11-29 — What a feed item means lives in the feed reader

**Status:** Accepted
**Context:** After the feed reader declared its columns (#1053), core still held its rules: `Post\populate_bean()` took a feed item and name and set the feed columns, slug prefix and draft state; `Theme\link_source()` built "Via <feed>" from `[feeds]`; `Post\save()`'s `lock_if_feed_sourced` flag set `feed_locked`; and `Lamb\is_notifiable()` and `not_feed_item_clause()` named `feed_name` for WebSub and Webmention. Two shapes were rejected. A filter on bean population would run on every save to serve one caller, the crawl, which can call core and then set its fields. A filter deciding whether a post may be edited does not match the behaviour: the lock never blocks an edit, the edit sets it.

**Decision:** The feed reader owns these rules. `Network\populate_feed_bean()` wraps `Post\populate_bean($text, $bean)`. The theme function `link_source()` becomes `Theme\attribution()`, named for what it prints rather than for feeds, and returns the safely fired `post.attribution` filter; theme APIs may break before 1.0, so there is no alias (changelog, breaking). `Post\save()` takes a generic `author_edit` flag, which reaches `post.saving`, where the feed reader sets `feed_locked`. `is_notifiable()` asks `post.notifiable` and `Lamb\notifiable_clause()` ANDs the `post.notifiable_sql` conditions. Both fail closed: a `post.notifiable` callback that throws is logged and the post is not notified, because `Webmention\mark_pending()` asks inside the save's transaction and an exception there would roll back the author's save; a `post.notifiable_sql` callback that throws fails the notification query. `[feeds]` parsing (`feed_urls()`) moved into the module.

#1053 kept a removed feed reader's items out of WebSub and Webmention by checking the physical column, so publishing an old feed draft never notifies the site it was copied from. That is kept: `Lamb\THIRD_PARTY_MARKER_COLUMNS` names `feed_name`, and core applies it only while no loaded module declares that column (`orphaned_marker_columns()`), so with the feed reader loaded its own hooks decide. This is core's one remaining mention of a feed column.

**Consequences:** With the feed reader loaded, behaviour is unchanged. Without it, feed items left in the table are ordinary posts except for notifications: no "Via" line (their body still opens with "Originally written on …"), and an edit locks nothing. This reverses the 2026-11-29 settings entry's choice to keep the "Via" link in core. The webmention sweep no longer loads `feed_name`: its query already applied the SQL twin, so a `post.notifiable` callback must not rely on a column the sweep does not load. Export, restore and `backfill_imported_post_identity()` still name the feed columns, for the reasons in the 2026-11-29 columns entry.

---

## 2026-11-29 — Micropub renders the syndication links; core keeps the column

**Status:** Accepted
**Context:** After the settings moved into their modules, core's `Theme\syndication_links()` still read Micropub's `[syndicate_to]` to label the "Also on" links, and `Theme\the_indieauth_metadata()` read its `indieauth_metadata`. The module already printed the metadata tag from `theme.head`, so the second helper served only custom themes. Before 1.0, theme-facing APIs may change without a deprecation cycle (AGENTS.md, Deprecations). The post's `syndicated_to` column and `syndicated-to` front-matter key could have moved into the module through `db.schema`, as the feed reader's columns did.

**Decision:** Both helpers are removed. The bundled post lists fire a `theme.after_entry_content` action with each post, right where they called `syndication_links()`, and the micropub module prints the same HTML from it. Like `theme.after_content`, the hook is generic, so the themes name no module. Two shapes were rejected. Keeping the helpers as wrappers over filters would leave core API that exists only for custom themes. Keeping the markup in core with the module supplying only the target names would leave a Micropub feature's markup in core. The column and the front-matter key stay in core. The value is a copy of front matter core parses anyway, and an author can write it by hand without Micropub. Kept in core, a site that removes Micropub and adds it back shows the links again at once. Moved, the rows saved while the module was gone would lack the value until each post was saved again, and the move would need a new parse hook and optional-column checks in the parse and restore paths for no visible gain.

**Consequences:** A custom theme that called either helper fails until it fires the hook instead (changelog). With Micropub removed, posts keep their `syndicated-to` targets but show no "Also on" links. Before, they showed links labelled by host name. A future POSSE module can print from the same `theme.after_entry_content` action and read the same column. `MicropubModuleTest` fails when a core file reads one of Micropub's settings.

---

## 2026-11-29 — Modules declare their settings through a filter

**Status:** Accepted
**Context:** The modules (feed reader, WebSub, Micropub) still had their settings in core: the default INI, the form's key lists and the /settings template named `[feeds]`, `feeds_draft`, `websub_hubs`, the IndieAuth endpoints and `[syndicate_to]`. Deleting a module left dead fields on the form, and core read its settings. Stored INI must keep working unchanged, because it is the author's data and Lamb never migrates it. Two shapes were rejected. A `settings.php` per module, like a theme's, would need a second loader and would not cover sections or checkboxes. A schema without INI text would have core generate the default INI, losing the comments a first boot writes for the author.

**Decision:** A `settings.fields` filter, fired safely, returns INI key => declaration (`type` text, checkbox or section, `label`, `help`, `group`, `ini` default text). `Config\module_settings()` validates the declarations, and core folds them into the places its own settings live: the default INI (core's values, the modules' values, core's sections, the modules' sections), which is also the defaults and the shape schema, and the form's field lists, prefill, validation, save and template. Keys stay the same and in the same sections, so stored INI reads exactly as before, and with the shipped modules a first boot seeds INI that parses to the same values. A declaration cannot take a core key, and its `ini` text may set only its own key, so a module cannot change core's defaults. The filter's priority orders the fieldsets: Micropub registers at 20 so IndieWeb still follows Feeds. Micropub's IndieAuth discovery links moved with its settings, from `index.php` and the bundled `html.php` files to `http.link_headers` and `theme.head`. `[me]`, `site_url` and `following_url` stay in core: rel="me", the canonical URL and SocialSpec do not depend on a module.

**Consequences:** Without a module its settings leave the defaults and the form, but stored values stay in the INI and the form carries them over like an author's own keys, so they return with the module. A core reader of a module's setting (`feed_urls()` for the "Via" link) must accept a value of either shape, because without the module there is no schema to coerce it. A custom `html.php` that hard-codes the IndieAuth links now prints them twice until the lines are removed (changelog). No module-specific validation hook yet; modules read their values defensively.

---

## 2026-11-29 — A module ships its own templates; themes override them by name

**Status:** Accepted
**Context:** The webmention module moved into `src/modules/webmention/` (PRs #1050/#1051), but its two templates, `parts/_webmentions.php` and `parts/mentions.php`, stayed in the base theme, and `_webmentions.php` called a module function. Deleting the module left dead templates in core and a part that would fatal if anything rendered it. Two shapes were rejected. Markup built in a PHP string inside the module would remove the theme's way to change it. A new hook per template (`webmention.render`) would need every theme to know about the module.

**Decision:** `Theme\part()` searches the active theme, then the base theme, then the directories modules add through the `theme.part_dirs` filter, each laid out like a theme (`<dir>/parts/<name>.php`). The webmention module adds `src/modules/webmention/theme` and keeps both templates there, unchanged, so the HTML is the same. It still renders `_webmentions` from `theme.after_content`, and `/mentions` still renders `mentions` as its route template. A theme overrides either by shipping a part of the same name, as before. Module directories come after the base theme, so a module cannot replace a core part, and the filter runs only when neither theme has the part.

The templates use plain elements and the classes `webmentions`, `mentions` and `webmention-author`. Neither built-in stylesheet has a rule for them; the general `article`, `ul` and `h6` rules style them. A theme cannot load a module's stylesheet, so a module adds no CSS of its own.

**Consequences:** The core themes name no module, which `ThemeWebmentionsPartTest` checks. Other modules can ship templates the same way (`src/modules/README.md`). A part that no theme or module provides still throws, so a module's route template disappears with the module, along with the route.

---

## 2026-11-29 — The feed reader declares its post columns

**Status:** Accepted
**Context:** Core's `SCHEMA` declared `feed_name` and `feeditem_uuid`, which only the feed reader (`src/modules/network/`) writes. Webmention had already moved its post column into its module's `db.schema`. Moving these two means a site without the feed reader builds no such columns, while an existing database keeps them and their rows.

**Decision:** The feed reader's `add_schema()` declares both columns, with no post index. Code outside the module treats them as optional. SQL names `feed_name` only when the table has it (`Bootstrap\post_columns()`, read from the table rather than `schema()`, so a site that removed the module still keeps its old feed items out of WebSub and Webmention). A bean write names them only when `schema()` declares them or the table has them, so the Lamb restore still overwrites them on a site that removed the module and drops them on one that never had it. `backfill_imported_post_identity()` stays in core rather than moving to the feed reader's `data.migrate`: it fixes posts the WordPress and Known importers wrote, moves them onto core's `import_uuid`, and must still run on a site that removed the feed reader. It already checks that the columns exist, and its raw SQL is not subject to the frozen schema.

**Consequences:** The export keeps its `feed_name`/`feeditem_uuid` keys, null without the module. Restoring an archive on a site that never had the feed reader loses those two values, and a post's `feed_locked` then protects nothing.

---

## 2026-11-21 — Data migrations run from /_cron after the code changes

**Status:** Accepted
**Context:** `bin/upgrade` runs as the deploy user, and `bin/lamb migrate` exits 3 when `data/lamb.db` belongs to another user, usually the web server user. `bin/upgrade` then only warned, so the site served new code on old data until someone ran `sudo -u www-data bin/lamb migrate`. Tarball and Docker upgrades had the same gap. Three shapes were rejected. `bin/upgrade` running `sudo -u` needs a sudoers entry that Lamb cannot assume. Migrating on an ordinary page request adds a check to every request, and it would run the migrations inside a visitor's request. Per-request migration also needs its own retry throttle.

**Decision:** `/_cron` already runs as the web server user and takes the cron lock, so it runs the migrations. Inside the lock and before the `cron_run_due()` gate, it compares the `data_migrated_for` option with `Bootstrap\code_marker()` and, when they differ, runs `Bootstrap\migrate_data()` (the steps `bin/lamb migrate` runs) and stores the marker. The marker is `code_digest()`, an md5 over the PHP files and `vendor/composer/installed.json`, and not `code_stamp()`: migrations live in PHP files, a commit that changes none needs none, and the commit is not always readable by the web server user, so `bin/lamb migrate` and `/_cron` could compute different markers. The digest has no constant to bump and works in a checkout, a tarball and the Docker image. Composer writes `installed.json` last, so a request that migrates during `composer install` is followed by one more migration once the install finishes. The digest skips a file the running user cannot read, because `md5_file()` would log a warning on each request.

The reply carries the outcome, because `/_cron` also answers 200 when it was busy or had nothing to do, and `bin/upgrade` would otherwise report a migration that did not run. It opens with `Data migrations: migrated|already current|busy|failed`. `busy` means the lock is held. `failed` answers 500 and stops the run, so the feed cycle does not ingest into half-migrated data. A failure, including a database error while reading the option, is logged and leaves the marker. An attempt row (`data_migration_failed`, time and marker) is written before the steps run and deleted when they succeed, so a failure or a fatal error, which no `catch` sees, makes the same marker wait for the cron interval, while a new marker migrates at once. Without that row every anonymous request would rerun a failing migration, since the check sits before the rate-limit gate. `process_feeds()` sends `Cache-Control: no-store`, because `index.php` marks an anonymous response cacheable for five minutes. A request that migrated ends its response after the migration step when `fastcgi_finish_request()` exists, and `GET /_cron?migrations` runs only the migration step and ends the request whatever the result, so `bin/upgrade` never waits for a feed cycle that can run 30 minutes. A plain `/_cron` keeps the feed output.

`bin/lamb migrate` takes the cron lock, computes the marker before the steps, as `/_cron` does, records it and prints the same result line. It exits 3 when it ran nothing: the ownership guard refused, the lock is held, or the lock file cannot be opened or locked. `acquire_cron_lock()` opens the lock file read-only when it cannot open it for writing, because `flock()` needs no write access, and treats only `flock()`'s "would block" answer as "busy", so a filesystem that cannot lock gives an error and not a permanent "busy", so a lock file created by the CLI as another user never keeps the web server out and nothing has to align its mode or group. `bin/lamb marker stored|code` prints a marker and changes nothing, and `stored` exits 3 without opening the database for another user's database and when the uid is unknown. On exit 3 `bin/upgrade` waits `LAMB_UPGRADE_HEALTH_RETRY_DELAY`, requests `${SITE_URL}/_cron?migrations` with `curl -L` and without `-f`, asks again on `busy`, and reads the result line. It streams the output of `bin/lamb migrate` through `tee`. A timeout, a 502 or 504, or a reply without the result line warns that the migration may still be running or may have failed, and goes on to the health check, because the next `/_cron` request retries. Without `SITE_URL` or `curl` it prints `sudo -u <owner> bin/lamb migrate` as a hint and never runs sudo.

`bin/upgrade` never prints a rollback hint for the migration step. Migrations only move forward, and one request can time out (curl's 300 s, or a proxy's 60 s read timeout) after the migration succeeded, so a hint would put old code on migrated data. A failure of `/_cron` exits 1 and points to the error log. A failure of `bin/lamb migrate` exits 1, says that the data may be partly migrated, points to the error output above and tells the operator to fix the cause and run `bin/lamb migrate` again as the database owner. After a failed health check the hint is printed only when `bin/upgrade` can show that no migration was needed. "Already current" does not show that, because a scheduled `/_cron` can migrate during `composer install` or the wait. So `bin/upgrade` reads the stored marker before it changes anything and compares it with the new code's marker after the install, and prints the hint only when they are equal and the migration step answered `already current`. The read is `bin/lamb marker stored`, a CLI command, and not a request to `/_cron`: the code that answers before the reset may be an old release that runs a whole feed cycle for any query string, and `?migrations` migrates, so it is not a read. The command does not open a database of another user, even read-only, because SQLite creates WAL sidecar files owned by the reader (#831). For that user, and for the first upgrade to a release that has the command, the marker is unknown, and unknown counts as migrated, so those upgrades print no rollback hint. Most upgrades change a PHP file and so print none either, which is the cost of the rule.

Three shapes were considered and not built. One transaction around `migrate_data()` would make a failure leave no half-migrated data, but each step is idempotent and a retry finishes the work, while one transaction would hold the write lock, and so block every site write, for the whole upgrade of a large archive. A stored version or the commit as the marker: the hash of the PHP files costs about 5 ms per `/_cron` request, needs no number bumped by hand, and gives the CLI and the web server the same value. A check of OPcache's script timestamps before migrating: it needs `opcache_get_status()`, which a restricted API hides, and it cannot cover `validate_timestamps=0`, so it was more code for a partial answer.

**Consequences:** A site that never calls `/_cron` migrates only through `bin/lamb migrate`, as before. The migration runs in a cron request, whose output is public, so it reports counts and the name of a failure, not the error. The marker moves on a release that changes a PHP file and stays put for one that changes none, and the migrations are safe to repeat. Right after a reset the first request can run the old migration code and record the marker of the new code, when OPcache serves old opcodes: with `opcache.validate_timestamps=0`, or an `opcache.revalidate_freq` longer than the wait of `bin/upgrade`. Reloading PHP-FPM after an upgrade avoids it, and Lamb does not check for it. The built-in server keeps the `/_cron` connection open until the run ends.

---

## 2026-11-20 — A new install starts with a welcome draft

**Status:** Accepted
**Context:** Issue #1004 (Seed a welcome draft on a fresh install that links to a "Do you run Lamb?" post): a new Lamb site starts empty, and the maintainer has no way to learn that it exists. Two shapes were considered and rejected. A published seed post would announce every install, including test sites and sites the owner is not ready to make public. An opt-in "I run Lamb" setting needs a setting, and new sending code beside the webmention queue Lamb already has.

**Decision:** A new database gets one draft, "Hello from Lamb", on the owner's first logged-in request. It says "Hello! This is the first post on my new site, which runs on Lamb", and "Lamb" links to the maintainer's "Do you run Lamb?" post (`DO_YOU_RUN_LAMB_URL`). Removing `draft: true` publishes the body as written, so it makes no claim that is false once public, and the instructions for the owner live in `docs/first-post.md`. The target is a post on the maintainer's Lamb site, because it must accept webmentions and the GitHub Pages docs site does not. Publishing the draft is the owner's opt-in. It goes through the normal publish path, so the outgoing webmention queue sends it, and deleting it sends nothing.

A database is new when `ensure_schema()` finds none of the `SCHEMA` tables. `create_new_database()` then builds all of them, so the rest of `ensure_schema()` does not run, and writes a `welcome_draft_pending` row to `option`, in one write transaction. It saves no post, because `bootstrap_db()` runs before the timezone is applied, the subscribers are registered and the schema is frozen. Requests that boot a new database together each run that transaction.

`src/index.php` saves the draft only for a logged-in request, once it has booted completely. A request from anyone else, such as the release image's health check or a bot, neither saves the draft nor reads the pending row. The first logged-in request saves the draft only on an empty site. A post can arrive before the owner first logs in: a Micropub create, a feed item that `/_cron` ingested, or an import that `bin/lamb` ran. A feed item counts, because the home page and the drafts page list it like any post. A trashed post counts too, because a site with one is not new.

The draft, the empty-site check and the deletion of the pending row are one transaction. Requests that see the row together take the write lock (`BEGIN IMMEDIATE`) in turn, and the checks run after the draft is inserted, under that lock. If `post` holds any row other than the draft, the transaction rolls back, so a post that committed while the request waited for the lock still cancels the draft. The DELETE of the pending row is the claim, because its affected-row count tells the request whether another one took the row first, which `set_option()` cannot report. A request that finds the row gone rolls its draft back too. After either rollback the pending row is deleted in a separate statement, which is harmless when it is already gone. `WelcomeDraftTest` runs child processes against one database while the test holds the write lock, and each child signals just before it asks for the lock, so the test releases the lock only after every child has read the pending row. Two requests that boot a new database together have no such test: they run the same transaction, which creates tables only if missing and writes the pending row through `get_option()`, so a row written after the draft was saved is dropped by the empty-site check.

The draft is optional, so any other failure is logged and the pending row is deleted in a separate statement after the rollback. If that delete fails too, because the failure that stopped the save also stops it, the row stays, and the next logged-in request tries the save again and logs again. Only a completed delete stops the retries.

An existing install has no pending row, and a draft the owner deleted is not saved again because its row went when it was saved, even after the trash is purged. `bin/lamb import` does nothing for the draft: an import that creates posts makes the site non-empty, and the first logged-in request then drops the row. `bin/lamb migrate` leaves the row, so a Docker install that runs `migrate` before its first request still gets the draft.

**Consequences:** No setting and no new sending code. A logged-in request reads the `option` table once for the pending row until the draft is saved or the row is removed. The acceptance suite deletes the database before each test, so each test that logs in starts with the draft. A local or test install that publishes it sends a webmention that fails verification, so nothing is recorded. Existing installs get the ask through issue #1001 (Tell me about your Lamb site) and the release announcement. Changing the target URL needs a release.

---

## 2026-11-20 — Core holds what any Lamb user can use; one-service integrations wait for plugins

**Status:** Accepted
**Context:** #949 (Show Micro.blog replies under posts, fetched server-side) added two tables, a `/_cron` task, a setting and output under every post, all for one company's API. Only a site owner with a Micro.blog account gets anything from it. The feature came from the maintainer's own site, and it would have shipped as core code that most users can never turn on. Everything else Lamb talks to at runtime uses an open standard (Webmention, Micropub, WebSub, IndieAuth, SocialSpec, feeds and sitemaps), so any compatible site can use it. The WordPress and Known importers each read one service's format, but they run only from `bin/lamb import`. They turn the export into ordinary posts and leave no ongoing connection to that service.

**Decision:** Core holds features that any Lamb user can use without an account on another service. A feature that serves one service at runtime does not go into core. It waits for a plugin system, and Lamb has none yet. One-off import commands for a service's export format are allowed, because they convert the export into ordinary posts and add no tables, cron tasks, settings or output tied to that service. A default that points at one service through an open standard, such as the IndieAuth endpoints, is allowed while the user can change it (#944 tracks replacing the current one).

**Consequences:** #949 is closed, and #948 (Conversations.js) stays open until a plugin system exists. Its branch keeps the implementation. A feature request first asks "who besides the maintainer can use this?" A second one-service integration with a real user behind it is the signal to design a plugin system, and that design starts from the hooks such features need: their own tables, a cron task, a setting and output on the page.

---

## 2026-10-29 — SocialSpec files are derived, and the following list is a copy

**Status:** Accepted
**Context:** [SocialSpec](https://socialspec.org/) adds three single-file APIs beside a site's feed: `/.well-known/about.md`, `contact.vcf` and `following.opml`. Lamb already holds most of that data, but not who the author follows. A `[following]` INI section was considered and rejected: it is a second, hand-kept copy of the list the author's feed reader already owns, so it drifts, and Lamb itself would do nothing with it.

**Decision:** No new settings for about and contact. `about.md` is the published post slugged `about` (the slug the default `[menu_items]` already suggests), with Lamb's front matter replaced by a `summary`. `contact.vcf` exists only when `author_email` is set, so nothing personal is published by default. `following.opml` is a copy of the OPML at one new setting, `following_url`, fetched by `/_cron` through `fetch_guarded()` (SSRF-safe), at most every 30 minutes, as a conditional GET. The copy is served from the author's own domain rather than redirecting to the reader, because the spec expects the file on that domain with CORS, and redirect-following by consumers is unspecified. A failed or non-OPML fetch keeps the last good copy; removing `following_url` removes it. The refresh runs after the webmention and WebSub drains so a slow source cannot delay them.

**Consequences:** The source of the following list must publish a public OPML (Dailyfeed: svandragt/dailyfeed#142, #143). Each file is a 404 until its data exists, so the feature ships on by default with nothing to gate. The spec is a v1 draft; each file is small and independent, so a spec change touches one function.

---

## 2026-07-26 — Export format is front-matter Markdown plus a JSON manifest

**Status:** Accepted
**Context:** Issue #440 asked for an own-your-data export and left the format open: WXR, JSON, or a Markdown bundle. The original objection to an export at all — "SQLite is already browsable, and Lamb has no lock-in" — had weakened: Lamb had gained two importers (WordPress, Known) and still no way out, and the only backup path was copying the binary `data/lamb.db` and hoping the RedBean schema still matched on restore.

A "convert everything to a Lamb-specific JSON first, then into the system" intermediate representation was considered. The code turned out to already have an answer: neither importer builds a JSON IR. Both converge on `Import\build_post_body()`, which emits Markdown with YAML front matter — precisely what `Post\parse_matter()` reads back, and precisely what the `post.body` column stores.

**Decision:** The export is a zip of `posts/YYYY/MM/<slug>.md` (each post's stored body, byte-for-byte), `assets/YYYY/MM/…` (only files the posts reference), and a `manifest.json`. Post bodies are written verbatim rather than re-serialised, so the export cannot drift from what an import produces. The Markdown files carry only what `parse_matter()` understands; everything Lamb-internal (id, timestamps, draft/deleted state, feed provenance) lives in the manifest, and the manifest's field list is an explicit allowlist so preview tokens — credentials for unpublished posts — can never travel with an archive. Drafts and trashed posts are exported and flagged.

WXR was rejected: it is WordPress's schema, has no clean home for Lamb's draft/deleted/feed state, and the Known importer had already shown that real-world "WXR" is a partial veneer, so emitting it means choosing which dialect to be wrong in. Conversion to WXR/Hugo/Jekyll belongs in a separate converter that consumes this format. A second flat-JSON export variant was also rejected for now: a programmatic consumer reads `manifest.json` for metadata and the `.md` files for content, and two formats would mean two things to keep in sync.

`ext-zip` is checked at runtime rather than added to `composer.json` require, so an existing install upgrading into this feature cannot fail `composer install` over an extension it never needed.

**Consequences:** The format both importers already emit is now documented (`docs/export.md`) and versioned (`lamb-export/1`) rather than being an internal detail. A future lamb→lamb importer — the actually-missing piece for backup/restore — has a specified input to read. Additive manifest fields stay within version 1; consumers must ignore unknown fields.

---

## 2026-07-29 — Imported posts are your own content, not feed items

**Status:** Accepted
**Context:** The WordPress and Known importers stamped every migrated post with `feed_name = 'wordpress'`/`'known'` and a `feeditem_uuid`, borrowing the feed-ingest columns to get re-run dedup for free. Neither importer sets `source_url`, so `Theme\link_source()` took its plain-text branch and every migrated post publicly read "Via wordpress" / "Via known". Worse, `Webmention\enqueue_for_post()` and `WebSub\ping_for_post()` both bail on a non-empty `feed_name`, and the WebSub ping query excludes those rows — so a migrated post could never send a webmention or a WebSub ping, not even when edited years later. `lock_if_feed_sourced()` would also feed-lock them on first edit: exactly the trap the lamb-export importer had already refused to walk into.

**Decision:** Both importers now write their dedup key to `import_uuid` — the column the lamb-export importer added — and set no feed identity at all. The `'wordpress-'`/`'known-'` prefixes stay, so the three importers keep separate dedup namespaces. Suppressing outbound notifications during an import run is still correct, and still happens the same way: `import_item()` stops at `finalize_and_store_post()`, which never calls `notify_post_subscribers()`. What is no longer true is that the suppression is permanent.

With all three importers supplying their own lookup, `run_import()`'s `$find_existing` parameter became required and its `feeditem_uuid` fallback was deleted — one dedup concept instead of two.

Installs that already ran an import are migrated on boot by `Bootstrap\backfill_imported_post_identity()`. It only touches rows with `source_url IS NULL`, because a user may legitimately subscribe to a feed literally named `wordpress` or `known`: feed ingestion always records the item permalink in `source_url` (`src/post.php`), the importers never did. `bootstrap_db()` runs before `Config\load()`, so the configured feed names cannot be consulted there — the `source_url` guard is the only discriminator available, and mangling someone's real feed posts would be far worse than leaving a cosmetic attribution line in place.

**Consequences:** Migrated posts render without attribution and participate in webmentions and WebSub like any other post. The backfill is idempotent and skips a row whose uuid another post already claims, so it is safe to run on every boot, matching the existing `UPDATE post SET version = 1 WHERE version IS NULL` precedent.

---

## 2026-07-29 — Lamb export import identity via a separate `import_uuid` column

**Status:** Accepted

**Context:** Issue #554 asked for a Lamb-to-Lamb importer that restores a `/export` archive back into the database, idempotently. The two existing importers, for WordPress and Known, dedupe re-runs through `feeditem_uuid`, and reusing that column for restored posts was the obvious first idea — one less column.

We rejected it. `lock_if_feed_sourced()` (`src/response/posts.php:329`) sets `feed_locked` on any post with a non-empty `feeditem_uuid` when you edit it, to stop you hand-editing content a feed will overwrite on the next cron run. A restored local post isn't feed-sourced, and nothing will overwrite it, so giving it a `feeditem_uuid` for free dedupe would also silently feed-lock it. That changes edit behaviour for a post that never subscribed to anything.

**Decision:** Add a dedicated `import_uuid` column through `Bootstrap\ensure_post_columns()` in `src/bootstrap.php`, computed as `md5('lamb-' . $origin . '#' . $source_id)`. `$origin` is the exporting site's URL, taken from the manifest's `site.url` or from `--site-url` when given, rather than `ROOT_URL`. `ROOT_URL` is host-derived, so the same install reached on two hostnames would otherwise mint two origins for one site's posts.

**Consequences:** Restored posts carry an empty `feeditem_uuid` and a populated `import_uuid`, so you can edit them without tripping feed-lock. `run_import()` in `src/import.php` gained an optional `$find_existing` callable, so its shared counter and summary machinery can dedupe on either column without duplicating the loop. (Superseded above: the parameter is now required and the `feeditem_uuid` fallback is gone.)

---

## 2026-08-03 — Private pages and preview links carry their own noindex hint

**Status:** Accepted

**Context:** `robots.txt` was the only thing keeping unlisted pages out of search indexes, and it has two gaps. It disallows by *path*, so it cannot describe a preview link — an ordinary permalink plus `?preview=<token>` (`src/lamb.php: preview_token_valid()`). And it is only consulted by crawlers that fetch it first: a preview link is meant to be handed to someone who is not logged in, which is exactly how an unpublished post gets pasted into a page a crawler already follows.

**Decision:** Keep `robots.txt` as the polite-crawler hint (it gains a `Disallow: /*?preview=` wildcard) and add a per-response one that travels with the page. `Response\should_noindex($action, $_GET)` is true for a route registered via `register_private_route()` or for any request carrying a `preview` parameter; `index.php` calls it before dispatching and `Response\mark_noindex()` sends `X-Robots-Tag: noindex, nofollow`. `Theme\the_robots()` emits the matching `<meta name="robots">` in each theme's `<head>`, because a page saved to disk or re-served by a proxy keeps its markup but loses its headers.

The decision runs on the request's action rather than inside the preview-token check, so a handler that dies with its own body (feeds, the export download) is still covered — by the time `preview_token_valid()` runs, the header may already be too late.

The `preview` parameter counts even when empty or wrong. A bad token never grants access, but the URL is still a duplicate of the canonical permalink and has no business being indexed on its own.

**Consequences:** Private routes are noindexed by registration, not by a second hand-kept list — the same registry `robots.txt` is derived from. A new theme that omits `the_robots()` still gets the header, which is the layer that matters for a live crawl. Public pages emit no robots meta at all, so the default stays "index this".

---

## 2026-08-21 — Module-level developer docs live in `src/<module>/README.md`

**Status:** Accepted

**Context:** Between the whole-project guide (`AGENTS.md`) and per-function docblocks there was no place for a *subsystem's* story. Core files run near 50% comment lines, and the same rationale — the feed-ingestion watermark model is the clearest case — was restated across several docblocks, so the copies drift. The `2026-05-29` decision put contributor docs in root-level files but enumerated a fixed set and did not anticipate a per-module tier. The house authoring rule ("a paragraph-long comment is documentation — put it in a README and leave a one-line pointer") already pointed the way; this records where that README goes.

**Decision:** A subsystem's narrative — how its parts fit, the invariants that span more than one function, the non-obvious design — lives in `src/<module>/README.md`, next to the code it explains. Docblocks keep the **contract** (`@param`/`@return`/`@throws`, still required) plus the *local* why (an invariant or coupling read at the point of change); a paragraph that explains the module rather than the function moves to the README with a one-line pointer left on the symbol. Root-level files (`README.md`, `CONTRIBUTING`, `DECISIONS.md`, `DESIGN.md`, `PRODUCT.md`) keep project-wide and cross-cutting material; `docs/` stays end-user only. First applied to `src/network/` (feed ingestion).

**Consequences:** `AGENTS.md` §Comments is updated to match, so the next contributor does not read "docblocks are deliberately expansive" and re-inflate what was moved out. A design essay lives in one place instead of N drifting copies. The trade-off is deliberate: a module README sits one directory from the code — farther than a docblock — so it is for subsystem-spanning rationale, not per-line why, which stays on the symbol. New modules adopt the pattern as they are touched, not in a big-bang sweep.

---

## 2026-08-22 — The sitemap is cached on disk, keyed on its own ETag inputs

**Status:** Accepted

**Context:** Validating before building already answered a revalidating crawler in 1.8 ms, but a request that legitimately got a 200 still rebuilt the whole document: 88 ms and a 2.6 MB string at 30,000 posts, on every first fetch and after every edit. The sitemap does not have to be assembled per request — it is a function of content that changes a few times a day.

**Decision:** `respond_sitemap()` serves `data/cache/sitemap-<key>.xml`, rendering and storing it only when that key is absent. The key is `md5` of the same inputs the ETag is built from — the newest visible post's `updated` and the config timestamp — plus `ROOT_URL`.

Keying on content rather than on a TTL is the deliberate part. A time-based cache was considered and rejected: the ETag is computed from live content, so serving a body cached under different content would hand the crawler bytes its validator does not describe, and it would then sit on that copy until the *next* change — silently missing everything in between. Content keying means the cache turns over exactly when the validator does, which removes the staleness question rather than answering it.

The cached document is host-independent: `sitemap_urls()` takes the root to build its `<loc>` values from, the cached copy is rendered with a `{ROOT}` placeholder, and `emit_sitemap()` substitutes the current `ROOT_URL` on the way out. This is a security property, not multi-host support — Lamb has never been built for that. An install with no `site_url` (the shipped default: the key is commented out in the seeded INI) derives ROOT_URL from the request's Host header, which index.php already flags as attacker-chosen. Caching a rendered host was confirmed by experiment to be a one-request poisoning: `Host: evil.example` once, and the next ordinary visitor was served a sitemap of evil.example URLs. Keying the cache per host fixes that but introduces a second weakness — an attacker spraying junk Hosts evicts the honest entry and disables the cache — so the root is kept out of the document instead of out of the key. The substituted root is escaped exactly as `render_sitemap()` escaped the surrounding `<loc>`; `htmlspecialchars()` is per-character, so the bytes are identical to escaping the joined URL, which matters because `canonical_site_url()` validates only a scheme and a host and would otherwise let an `&` through raw.

Storage follows the existing `data/cache/` convention (already gitignored, already used by the feed cache). The write is a temp file plus `rename()`, so a concurrent reader cannot see a partial document, and every filesystem call is `@`-suppressed and return-checked — the response is already sent by then, and an unwritable data directory must cost the cache, not the sitemap.

**Consequences:** A 200 sitemap goes from 88 ms to 8.5 ms at 30,000 posts. A hit holds ~5 MB of transient string against the 32 MB the build holds in rows, entries and output at once, so the memory ceiling this endpoint keeps running into is only reached when the document is actually rebuilt. Substituting the root rather than baking it costs ~3 ms of that 8.5 ms; `readfile()` of a pre-rendered document would be 5.5 ms and hold nothing, and was rejected for the poisoning and eviction problems above. A 200-post install is unchanged. One cache entry exists regardless of how many hosts ask, and the cached file is disposable — deleting `data/cache/` costs one rebuild.

---

## 2026-08-22 — A tag scan pages on the rowid; the sitemap validates before it builds

**Status:** Accepted

**Context:** With the post table indexed, `/tag/<tag>` and `/sitemap.xml` were the two endpoints still measured in tens of milliseconds at 30,000 posts. Both spent that time on work the response did not need. The tag scan read its matches with `ORDER BY created DESC LIMIT ? OFFSET ?`: nothing indexes `created`, so every page re-scanned and re-sorted the whole table, and a tag covering 4,000 posts took eight of them — 57 ms of a 63 ms response just to produce a list of ids. `/sitemap.xml` built all 25,000 URLs and a 2.6 MB document and only then called `feed_cache()`, so a crawler revalidating a sitemap it already held paid the full build to be answered 304.

**Decision:** `post_ids_by_tag()` keeps its ordered, early-exiting scan for the limited case (the tag feeds take 20) and delegates the exhaustive case to `all_post_ids_by_tag()`, which pages on the rowid (`id > ?`, which SQLite seeks straight to), walks the table once, and orders the survivors in PHP with a stable `arsort()`. The split is deliberate rather than a unification: ordering in SQL is what lets a limited scan stop after one page — since `updated` is indexed, a tag feed answers in a single query — while an exhaustive scan sees every match regardless and only pays for the ordering. Collapsing the two into one keyset scan was measured and rejected: it made the tag feeds nine times slower for no gain.

`respond_sitemap()` now takes its validator from `newest_visible_update()` — one indexed row — instead of reading it off the finished URL list. The value is the same by construction (the list is ordered by `updated` descending and the home entry inherits the newest post's date), and a unit test pins the two together so they cannot drift.

**Consequences:** Measured end-to-end at 30,000 posts, output byte-identical: `/tag/<tag>` 63 ms → 16 ms, a conditional `/sitemap.xml` 69 ms → 1.8 ms; tag feeds and the full sitemap unchanged, and a 200-post install unchanged throughout. A tie on `created` now resolves to ascending id instead of whatever order SQLite emitted, so which page of a tag a reader finds a post on is no longer arbitrary. The unconditional sitemap is still ~90 ms, three quarters of it `sitemap_date()` calling `strtotime()` and `date('c')` 25,000 times; that is the price of DST-correct formatting and was left alone. The remaining structural cost — the `body LIKE` superset scan every tag lookup depends on — needs a tag index or FTS, not another tweak here.

---

## 2026-08-22 — The post table carries explicit indexes, but not on `created`

**Status:** Accepted

**Context:** RedBeanPHP's fluid mode creates columns but never indexes, so `post` had none beyond its primary key and every lookup was a full table scan. That is invisible on a small blog and quadratic-feeling on a large one: on a 30,000-post install, resolving the request path against `slug` cost ~3 ms, the conditional-GET validator's newest-`updated` row ~5 ms, and the two boot-time migration probes (`version IS NULL`, `feed_name IN ('wordpress','known')`) ~3 ms each — every request, including ones that then answered 304. The probes are the sharpest case: they exist so a finished migration does not take a write lock, and once finished they scan the whole table to prove there is nothing left to do.

**Decision:** `ensure_post_columns()` also ensures a single-column index on `slug`, `updated`, `version`, `feed_name`, `draft` and `deleted` (`Bootstrap\POST_INDEXES`). Creation is gated on a read of `sqlite_master` rather than an unconditional `CREATE INDEX IF NOT EXISTS`, because DDL takes a write lock even when it changes nothing — the same reasoning that turned the backfills into probes. A column the install does not have yet is skipped and indexed on the boot after fluid mode adds it.

`created` is deliberately excluded, though it is the column the listings order by. Adding it does make `ORDER BY created DESC` a seek — measured 7.5 ms → 0.03 ms for a home page at 30,000 posts — but SQLite then also prefers it for the search page's `body LIKE` queries, where scanning the index and fetching each row is slower than the table scan it replaces: 5 ms → 11 ms for a rare term, and the search count 5 ms → 15 ms. A covering `(created, draft, deleted, slug)` index fixes the counts but not that, and over-fits to today's exact `public_posts_clause()`. The listings stay on a scan until there is a cheaper answer for search (a proper full-text index being the obvious one).

**Consequences:** Measured end-to-end at 30,000 posts: home 29 ms → 17 ms, a post permalink 21 ms → 9 ms, `/feed` 16 ms → 2 ms, a 404 11 ms → 2 ms. Writes now maintain six indexes — about +0.2 ms per insert and +0.55 ms per update at 30,000 posts — but the create and edit paths both got faster overall, because `finalize_slug()`'s uniqueness probe on `slug` was itself a scan: measured 4.5 ms → 1.6 ms per post created and 6.1 ms → 4.0 ms per post edited, so imports and feed crawls gain rather than pay. The one-time build costs ~14 ms on the first request after upgrade at 30,000 posts and grows the database ~27% (8.4 MB → 10.7 MB). Existing installs pick the indexes up on their next request; the DDL runs once. Any new hot lookup should be added to `POST_INDEXES` rather than left to a scan — and any candidate on `created` needs the search page measured, not assumed.

---

## 2026-08-22 — Post writes go through one funnel; publication is an event

**Status:** Accepted

**Context:** Nine write sites each decided independently what a save entailed — whether to finalise the slug, whether to notify subscribers, whether to feed-lock — and expressed those choices by which shared helper they called or omitted (`Post\finalize_and_store_post()`, `Lamb\notify_post_subscribers()`). The asymmetry was held only by a comment copied verbatim into two importers, and that is how #685 (notifying subscribers after a failed write) came to be fixed on one save path and not its twin. Separately, "published" was not a thing that happened but a condition two subsystems each re-derived from a different signal (`Webmention` from `is_publicly_visible()`, `WebSub` from a `created > updated` watermark), with nothing structural keeping them in agreement.

**Decision:** All post writes route through `Post\save(OODBBean $bean, array $context = [])`. The context flags carry the behaviours the write sites used to express by omission — `finalize_slug`, `notify`, `lock_if_feed_sourced`, `redirect_on_slug_change` — so a test can assert them instead of a convention holding by hand. Publication is an event: `save()` emits `post.created`/`post.updated`, and `post.published` when `notify` is set; subscribers register through `Post\on()` (`register_default_subscribers()` wires `Webmention\enqueue_for_post` and `Websub\ping_for_post` to `post.published`). Notification lives on the funnel's success path, so #685's fix is structural rather than a per-site habit.

Every save site now calls `save()`, and `finalize_and_store_post()` is deleted. `post.deleted`, `post.restored` and `redirect_on_slug_change` arrived with the sites that needed them. `grep -rn 'notify_post_subscribers\|finalize_and_store_post' src/` finds neither name.

**Consequences:** The flag-to-event matrix is executable (`tests/Unit/PostSaveTest.php`) rather than a comment. Part of #692 / #684 (D1).

---

## 2026-09-06 — Deprecated work is removed in the next published major version

**Status:** Accepted
**Context:** Lamb had accumulated deprecations with no stated expiry. The three `import-*.php` shims said "Kept for one release as a documented entry point; will be removed after that", the runtime notice said "will be removed in a future release", and the docs said "it is removed a release later" — three phrasings of the same vague promise, none of which names a version. The theme `feed.php` / `feed_json.php` override said "for one release" in the code and "in a later release" in the docs. Both shipped in 0.14.0, and nothing recorded that 0.15.0 was therefore the deadline; an audit (#809, #810) is what surfaced them.

The counter-pressure a longer grace period usually answers — users stranded on old versions — does not apply here. Lamb is pre-1.0 with few users, self-hosted from a git checkout, and `bin/upgrade` resets to the upstream of the checked-out branch, so every user can be assumed to be on the most recent published version.

There was also no written mapping from SemVer's "major" to a pre-1.0 project. `RELEASING.md` step 2 said "major = breaking changes" and stopped there, which read as "wait for 1.0" — while the actual practice, across every release from 0.7.0 to 0.14.0, has been a `0.y` bump each time and no patch release ever cut.

**Decision:** A deprecation buys exactly one published major version of grace; the removal is due in the next one.

Pre-1.0, the minor slot *is* the major slot: something deprecated in 0.14.0 comes out in 0.15.0. SemVer 2.0.0 does not dictate this — §4 says only that under `0.y.z` "anything MAY change at any time", which grants more latitude than we want, not less. What makes `0.y` the boundary is the convention package managers encode (`^0.14.0` resolves to `>=0.14.0 <0.15.0`), and it is the one Lamb holds to.

A deprecation must therefore name the version it is removed in rather than "a future release", name its replacement, emit a runtime notice where there is somewhere to emit one (`E_USER_DEPRECATED`, or STDERR for a CLI), and be accompanied by docs that present the replacement as *the* way to do the thing — a deprecated path is never the primary documented one. That last point was not hypothetical: all three import docs led with `php import-known.php` and mentioned `bin/lamb` second, as the "preferred" alternative.

`RELEASING.md` step 2 now carries a check for outstanding deprecations before the version is settled, because the removals are breaking and therefore shape it.

**Consequences:** The grace period is short and predictable, and the deprecation backlog cannot grow silently — a deprecation with no removal version is now a defect. Every removal is a breaking change, so it leads the release notes (see the same release's convention change) and forces a `0.y` bump. The cost is borne by anyone who skips a version: they get a removal with no deprecation window they ever saw. That is an accepted trade at this size, and is what the "upgrade one published version at a time" expectation in `bin/upgrade` already assumes.

---

## 2026-09-13 — Replace Composer with viv for dependency installation

**Status:** Accepted
**Context:** Installing dependencies is repeated constantly: on every CI job, every `bin/upgrade` run, and every fresh devbox or Workshop provision. [viv](https://github.com/svandragt/vivace) is a Composer-compatible dependency installer written in Rust that reads the same `composer.json`/`composer.lock` and installs the same resolved dependency set, without re-resolving anything itself. Installing this project's production dependencies from the same lockfile, with both caches warm, takes 1.90s under Composer and 0.04s under viv. Because viv never re-resolves, there is nothing to gain or lose on the dependency graph.
**Decision:** Every `composer <command>` invocation across the project — CI, `bin/upgrade`, devbox, Workshop, the Docker release build, documentation — is replaced with the equivalent `viv` invocation. `composer.json` and `composer.lock` are untouched: same manifest, same lockfile, same dependencies, only the installer changes. viv requires an explicit `run` for `composer.json` script entries (`viv run lint`, not `viv lint`), and is dist-only and non-interactive, so `--prefer-dist`, `--no-interaction` and `--ignore-platform-reqs` no longer apply anywhere they were passed.
**Consequences:** Contributors and self-hosters must install viv (`cargo binstall --git https://github.com/svandragt/vivace vivace`, or a release binary from <https://github.com/svandragt/vivace/releases>) before installing dependencies or upgrading — this is a breaking change for anyone upgrading an existing install. `bin/upgrade` checks for viv on `PATH` and refuses to run with an actionable error if it is missing, rather than failing later with a bare "command not found". The restricted-network `--prefer-source` fallback in `.claude/hooks/session-start.sh` is gone: viv has no source-install mode to fall back to, so a network policy blocking `api.github.com`/`codeload.github.com` now just leaves `vendor/` incomplete. There is no published viv container image yet, so `.docker/Dockerfile.release`'s vendor stage builds on a stock `php:8.4-cli` image and fetches a checksum-verified viv release binary instead of `FROM composer:2`. viv is pre-1.0 (currently 0.22.0) and its releases are tagged as prereleases, so this project pins an exact version rather than tracking "latest".

---

## 2026-10-27 — Allow Composer as a fallback installer for self-hosters

**Status:** Accepted
**Context:** The 2026-09-13 record made `bin/upgrade` refuse to run without viv. Self-hosters often have Composer and not viv, so the refusal added a step to every upgrade for no gain on their side. Separately, viv before 0.22.0 wrote `vendor/composer/platform_check.php` and `installed.php` as 0600, so a web server running as another user than the one running `bin/upgrade` answered every request with a 500 (fixed in viv 0.22.0, svandragt/vivace#375).
**Decision:** This amends the 2026-09-13 record for `bin/upgrade` only. It picks its installer once, before touching the checkout: viv when it is on `PATH` and reports 0.22.0 or later, otherwise Composer (`composer install --no-dev --no-scripts --no-interaction`). A viv older than 0.22.0 is skipped with a one-line note; if Composer is missing too, the script exits 1 naming both. It prints which installer it uses, and both rollback hints print that installer's command. CI, the Docker release build, devbox, Workshop and the contributor docs stay on viv.
**Consequences:** A self-hoster with Composer has nothing new to install, so the breaking change in the 2026-09-13 record no longer applies to them. `bin/upgrade` now has two paths that must keep installing the same lockfile; `UpgradeScriptTest` covers both with PATH stubs, not a real install. Composer is slower than viv (1.90s against 0.04s with warm caches, per the 2026-09-13 measurement), which is an accepted cost against asking self-hosters to install a second tool. The 0.22.0 floor is a literal in `bin/upgrade`; raise it if a later viv release breaks file modes again.

---

## 2026-05-29 — `docs/` is end-user documentation only

**Status:** Accepted
**Context:** `docs/` is published to GitHub Pages as Lamb's end-user manual. A `contributing.md` page (titled "Milestones") had crept in describing a `gh issue list` + ChatGPT workflow for generating milestone goals — a maintainer task, not something a blog operator needs.
**Decision:** Keep `docs/` scoped to end-user documentation (installation, configuration, features). Contributor- and maintainer-facing material lives in root-level files (`README.md`, `CONTRIBUTING`, `BRANCHES`, `CLAUDE.md`, `DECISIONS.md`, `DESIGN.md`, `PRODUCT.md`). Removed `docs/contributing.md`.
**Consequences:** Clearer audience for the docs site; contributor docs are discoverable in the repo root where they're conventionally expected. New pages added to `docs/` should be evaluated against the end-user scope.

---

## 2026-03-17 — Feed items ingested as drafts by default

**Status:** Accepted
**Context:** Lamb is a single-author writer's blog. Previous behaviour published feed-ingested posts immediately, which prioritised syndication use over authorship. This was the wrong default for a tool aimed at individual writers.
**Decision:** Feed items are now saved as drafts by default. Authors must review and publish them explicitly. Users who want syndication behaviour (publish immediately) can opt out by setting `feeds_draft = false` in the `[feeds]` config section.
**Consequences:** Existing installs with no `feeds_draft` config will silently change behaviour on upgrade — new feed items will land as drafts. Documented in config comments and the docs.

---

## [deduced] SQLite over other databases

**Status:** Accepted
**Context:** Lamb targets self-hosted, single-author use. Ease of setup and portability matter more than scalability.
**Decision:** Use SQLite via RedBeanPHP ORM. No database server required — the database is a single file at `../data/lamb.db`.
**Consequences:** Simple deployment; not suitable for multi-user or high-concurrency scenarios.

---

## [deduced] No MVC framework

**Status:** Accepted
**Context:** Lamb is intentionally minimal. A full MVC framework adds complexity without benefit at this scale.
**Decision:** Use procedural PHP with namespaces. Routing, responses, and views are handled by small namespaced files (`routes.php`, `response.php`, `theme.php`).
**Consequences:** Low overhead; contributors need to understand the custom routing pattern rather than a framework.

---

## [deduced] RedBeanPHP in fluid mode

**Status:** Accepted
**Context:** Schema needs to evolve as the project grows without manual migrations.
**Decision:** Use RedBeanPHP's fluid mode so the SQLite schema evolves automatically as new properties are assigned to beans.
**Consequences:** Convenient during development; schema changes are implicit in code rather than explicit migrations.

---

## [deduced] INI-based configuration stored in the database

**Status:** Accepted
**Context:** Config needs to be editable via the web UI without file system access on the host.
**Decision:** Store raw INI text as a value in the `option` table (key: `site_config_ini`). Parse it on each request.
**Consequences:** No config file management required after initial setup; INI format is human-readable and editable via `/settings`.

---

## [deduced] Feed deduplication via MD5 hash

**Status:** Accepted
**Context:** Feed items must not be re-ingested on subsequent cron runs.
**Decision:** Assign each ingested post a `feeditem_uuid` computed as `md5($feed_name . $item->get_id())`.
**Consequences:** Stable identity across runs; collisions are theoretically possible but negligible in practice for this use case.

---

## [deduced] Slug immutability

**Status:** Accepted
**Context:** Changing a post's slug would silently break existing URLs and incoming links.
**Decision:** Once a slug is set, it is not recalculated even if the post title changes.
**Consequences:** URLs are stable; authors must be deliberate about titles at creation time.

---

## [deduced] PHP 8.4+ with PSR-12

**Status:** Accepted
**Context:** Lamb targets modern PHP for type safety and performance. PSR-12 provides a widely understood coding standard.
**Decision:** Require PHP 8.4+; enforce PSR-12 via PHP_CodeSniffer with PHPCompatibility checks.
**Consequences:** Cannot run on older PHP versions; contributors must run `viv run lint` before committing.

---

## [deduced] Draft posts system

**Status:** Accepted (0.7.0)
**Context:** Authors need a way to work on posts without publishing them, and to review feed-ingested content before it appears publicly.
**Decision:** Add a `draft` column to the `post` table. Posts with `draft = 1` are excluded from the homepage, tag pages, atom feed, and search. Drafts are accessible to logged-in authors at `/drafts`. Draft status can be set via YAML frontmatter (`draft: true`) or automatically for feed-ingested items.
**Consequences:** Adds editorial workflow; requires the draft/publish toggle to be surfaced clearly in the edit UI.
