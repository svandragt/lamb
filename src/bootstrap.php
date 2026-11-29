<?php

namespace Lamb\Bootstrap;

use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use RuntimeException;
use RedBeanPHP\OODBBean;
use RedBeanPHP\R;
use RedBeanPHP\RedException\SQL;

use function Lamb\ensure_preview_token;
use function Lamb\get_option;
use function Lamb\Http\apply_dns_resolve_timeout;
use function Lamb\Post\populate_bean;
use function Lamb\Post\save;
use function Lamb\set_option;
use function Lamb\with_write_transaction;

/**
 * Loads the project's .env file into the process environment for the dev server.
 *
 * The PHP built-in server (`composer serve`) does not read .env, so
 * LAMB_LOGIN_PASSWORD would be unset and every login would fail. This pulls it
 * in via getenv() (the Putenv adapter — phpdotenv populates only $_ENV/$_SERVER
 * by default). Loading is immutable, so a real environment variable always wins
 * over the file; production deployments set LAMB_LOGIN_PASSWORD directly and are
 * never affected. phpdotenv is a dev dependency, so this no-ops when it is absent
 * (e.g. a `--no-dev` production install).
 *
 * @param string $root Directory containing the .env file (project root).
 * @return void
 */
function load_dotenv(string $root): void
{
    if (!class_exists(Dotenv::class)) {
        return;
    }

    $repository = RepositoryBuilder::createWithDefaultAdapters()
        ->addAdapter(PutenvAdapter::class)
        ->immutable()
        ->make();

    Dotenv::create($repository, $root)->safeLoad();
}

/**
 * Reports whether the database file exists and belongs to a uid other than
 * the one running this process.
 *
 * WAL sidecars inherit the uid of whoever opens the database, and a
 * read-only connection cannot checkpoint them away, so a CLI run under the
 * wrong user leaves files behind that break every later web request. The uid
 * is a parameter rather than read here so this stays a pure predicate.
 *
 * @param string $db_path Absolute path to lamb.db.
 * @param int|null $current_uid The running process's uid, or null when it
 *                              cannot be determined.
 * @return bool True only when the file exists and another uid owns it.
 */
function db_owned_by_another_user(string $db_path, ?int $current_uid): bool
{
    if ($current_uid === null || !file_exists($db_path)) {
        return false;
    }
    $owner_uid = fileowner($db_path);
    return $owner_uid !== false && $owner_uid !== $current_uid;
}

/**
 * The directory holding this install's mutable state: the SQLite database, the
 * session files, the SimplePie cache and the /_cron lock.
 *
 * `LAMB_DATA_DIR` moves all of it (the release-verify workflow and the
 * acceptance suite both do), so anything writing under `data/` has to ask here
 * rather than hardcode the default. A hardcoded `../data` was how the /_cron
 * lock ended up in a directory that, on an install with LAMB_DATA_DIR set, does
 * not exist at all — the lock could never be opened, and every run reported
 * "Already running" forever.
 *
 * The default is relative to the web root, which is the working directory of a
 * request (php-fpm and `php -S -t src` both chdir there). CLI entry points pass
 * their own absolute path via $cli_base, whose data dir is "$cli_base/data" —
 * relative to the repo root rather than to src/, which is why the two defaults
 * must stay distinct.
 *
 * @param string|null $cli_base Absolute base path for a CLI entry point (pass
 *                              __DIR__), or null for a web request.
 * @return string The data directory path.
 */
function data_dir(?string $cli_base = null): string
{
    $env = getenv('LAMB_DATA_DIR');
    if ($env !== false && $env !== '') {
        return $env;
    }

    return $cli_base !== null ? $cli_base . '/data' : '../data';
}

/**
 * The per-install login credential: a base64-encoded bcrypt hash of the admin
 * password, read from LAMB_LOGIN_PASSWORD.
 *
 * response.php's LOGIN_PASSWORD constant and should_start_session()'s marker
 * verification both go through this single resolver.
 *
 * @return string The bcrypt hash (base64-encoded), or '' when unset.
 */
function login_password(): string
{
    return (string) (getenv('LAMB_LOGIN_PASSWORD') ?: '');
}

/**
 * Initializes the database by configuring the SQLite connection and setting up the writer cache.
 *
 * Also applies the DNS resolver timeout (see Http\apply_dns_resolve_timeout()) as
 * the first thing any entry point does: glibc's resolver only honours a RES_OPTIONS
 * change made *before* the process's first hostname lookup, and this runs before
 * index.php/bin/lamb do anything else network-shaped, so it wins that race no
 * matter which code ends up resolving a host first later in the process's life.
 *
 * The first query is where an install with unwritable WAL sidecars or data
 * directory fails (SQLite error 8, "attempt to write a readonly database", even
 * for reads: readers map -shm read-write too), so that call alone is wrapped to
 * turn the bare stack trace into recovery steps (see readonly_database_message()).
 * It stays fatal: a degraded read-only mode is not possible, and schema
 * problems are meant to be loud (#796).
 *
 * Building a new database also records that its welcome draft is pending. This
 * function saves no post: src/index.php saves the draft once a request has booted
 * completely (see seed_welcome_draft()).
 *
 * @param string $data_dir The directory path where the database file will be stored.
 * @return void
 * @throws RuntimeException If the specified directory cannot be created, or the
 *                          database is read-only (unwritable WAL sidecars or data directory).
 * @throws SQL For any other database error on the first query.
 */
function bootstrap_db(string $data_dir): void
{
    apply_dns_resolve_timeout();

    if (!is_dir($data_dir)) {
        // 0750, not 0777: this directory holds lamb.db and the session files, so
        // only the web-server user has any business reading it. Under a permissive
        // umask 0777 would leave the database world-readable and replaceable.
        ensure_directory($data_dir, 0750);
    }
    R::setup(sprintf("sqlite:%s/lamb.db", $data_dir));
    try {
        ensure_wal_journal_mode();
    } catch (SQL $e) {
        if (!is_readonly_database_error($e)) {
            throw $e;
        }
        throw new RuntimeException(readonly_database_message($data_dir), 0, $e);
    }
    R::useWriterCache(true);

    ensure_schema();
    migrate_post_table();

    // Frozen mode rejects a write to any column not declared in schema() instead
    // of silently adding it (RedBeanPHP's default fluid behaviour) — a typo'd
    // or forgotten column becomes a thrown exception at write time rather than
    // a schema drift nobody notices. Must come after ensure_schema() and
    // migrate_post_table(), which are themselves schema changes and would be
    // refused too.
    R::freeze(true);
}

/**
 * Whether a query failure is SQLite's "attempt to write a readonly database".
 *
 * The primary result code is 8 for SQLITE_READONLY; the extended variants
 * (READONLY_RECOVERY 264, READONLY_CANTINIT 1288, READONLY_DIRECTORY 1544)
 * share it, so the code is masked before comparing.
 *
 * @param SQL $e The exception thrown by a RedBeanPHP query.
 * @return bool True for SQLITE_READONLY or one of its extended codes.
 */
function is_readonly_database_error(SQL $e): bool
{
    return primary_sqlite_result_code($e) === 8;
}

/**
 * The operator-facing explanation for SQLite's "attempt to write a readonly
 * database" on a data directory.
 *
 * Two causes raise that error and need different fixes, so the message follows
 * the cause: an existing WAL sidecar this process can't write (left by a
 * wrong-user run, #831) needs its owner changed, while an unwritable directory
 * or lamb.db has no sidecars to fix and needs its permissions corrected. The
 * sidecars are never to be deleted: a WAL a wrong-user run left can hold
 * committed writes (a whole import, say) that lamb.db does not have yet.
 *
 * @param string $data_dir The directory holding lamb.db.
 * @return string The message, naming the files or the directory to act on.
 */
function readonly_database_message(string $data_dir): string
{
    foreach (['lamb.db-wal', 'lamb.db-shm'] as $sidecar) {
        if (file_exists("$data_dir/$sidecar") && !is_writable("$data_dir/$sidecar")) {
            return sprintf(
                'SQLite cannot write to the database in "%1$s": its WAL files are owned by another user. '
                . 'Change their owner to the user PHP runs as, then reload, for example '
                . '`chown www-data "%1$s/lamb.db-wal" "%1$s/lamb.db-shm"` (www-data is only an example).',
                $data_dir
            );
        }
    }

    return sprintf(
        'SQLite cannot write to the database in "%s": the directory and lamb.db must be writable by the user PHP runs as.',
        $data_dir
    );
}

/** How many times a booting request tries to switch a locked database to WAL. */
const WAL_SWITCH_ATTEMPTS = 20;

/** The pause in microseconds between those tries. */
const WAL_SWITCH_RETRY_MICROSECONDS = 50000;

/**
 * Switches the connection to WAL journal mode, unless it is already there.
 *
 * WAL lets a writer commit without waiting for concurrent readers. Without
 * it, the login throttle's reserve_login_attempt() COMMIT takes an EXCLUSIVE
 * lock that any page-render read holds off, so an ordinary concurrent visitor
 * could make a correct-password login stall or fail. Under WAL that
 * reservation only ever contends with another writer, keeping its lock hold
 * to the microseconds of a counter update.
 * ponytail: WAL needs a local filesystem; self-hosted installs on NFS would
 * fall back to the slower rollback journal and lose this guarantee.
 *
 * Gated on a read first, same reasoning as ensure_post_indexes(): setting the
 * journal mode is a write even when it changes nothing, and this runs on
 * every boot, so an unconditional PRAGMA journal_mode=WAL made every
 * anonymous page view a writer forever after the first boot (issue #831).
 * WAL is a persisted property of the file, so once the first boot sets it,
 * every later boot sees "wal" on this read and skips the write.
 *
 * Two requests booting the same new data directory at once can collide here:
 * the one that loses gets SQLITE_BUSY. It re-reads the mode, which is now WAL
 * if the other request won, and otherwise retries for about a second before
 * throwing the error from the last attempt.
 *
 * @return void
 * @throws SQL When the switch still fails after the retries, or fails for any reason but a lock.
 */
function ensure_wal_journal_mode(): void
{
    $attempt = 0;
    while (true) {
        $attempt++;
        try {
            if (!is_wal_journal_mode()) {
                R::exec('PRAGMA journal_mode=WAL');
            }
            return;
        } catch (SQL $e) {
            // Changing the mode needs an exclusive lock, and SQLite reports
            // SQLITE_BUSY for it at once, without waiting on the busy timeout,
            // while another request boots the same new database. That request
            // is usually setting WAL itself, so the next attempt reads again first.
            if (!is_busy_database_error($e) || $attempt >= WAL_SWITCH_ATTEMPTS) {
                throw $e;
            }
            usleep(WAL_SWITCH_RETRY_MICROSECONDS);
        }
    }
}

/**
 * Whether the connection's database file is already in WAL journal mode.
 *
 * @return bool True when `PRAGMA journal_mode` reports "wal".
 */
function is_wal_journal_mode(): bool
{
    return strtolower((string) R::getCell('PRAGMA journal_mode')) === 'wal';
}

/**
 * Whether a query failure is SQLite's "database is locked" (SQLITE_BUSY).
 *
 * The low byte is the primary result code, 5; the extended variants (such as
 * BUSY_RECOVERY 261) share it, so the code is masked before comparing.
 *
 * @param SQL $e The exception thrown by a RedBeanPHP query.
 * @return bool True for SQLITE_BUSY or one of its extended codes.
 */
function is_busy_database_error(SQL $e): bool
{
    return primary_sqlite_result_code($e) === 5;
}

/**
 * The primary SQLite result code of a query failure.
 *
 * RedBeanPHP wraps the PDOException in RedException\SQL and keeps the driver
 * code in the driver details. The low byte is the primary code; the higher
 * bytes extend it, so callers compare this masked value.
 *
 * @param SQL $e The exception thrown by a RedBeanPHP query.
 * @return int The primary result code, 0 when the driver gave none.
 */
function primary_sqlite_result_code(SQL $e): int
{
    return (int) ($e->getDriverDetails()[1] ?? 0) & 0xFF;
}

/**
 * Every table Lamb writes to, and the columns each one declares beyond the
 * implicit `id INTEGER PRIMARY KEY AUTOINCREMENT`.
 *
 * This is what ensure_schema() creates tables from and R::freeze(true) (see
 * bootstrap_db()) enforces against: a write naming a column not listed here
 * throws instead of RedBeanPHP's default of silently adding it.
 *
 * Column types are advisory — SQLite is dynamically typed regardless of what
 * a column is declared as — and are named for readability, matching what
 * fluid mode would otherwise have inferred from the first value written.
 */
const SCHEMA = [
    'post' => [
        'body' => 'TEXT',
        'slug' => 'TEXT',
        'title' => 'TEXT',
        'description' => 'TEXT',
        'transformed' => 'TEXT',
        'created' => 'TEXT',
        'updated' => 'TEXT',
        'version' => 'INTEGER',
        'feed_name' => 'TEXT',
        'feeditem_uuid' => 'TEXT',
        'import_uuid' => 'TEXT',
        'source_url' => 'TEXT',
        'in_reply_to' => 'TEXT',
        'syndicated_to' => 'TEXT',
        'draft' => 'INTEGER',
        'deleted' => 'INTEGER',
        'deleted_at' => 'TEXT',
        'feed_locked' => 'INTEGER',
        'preview_token' => 'TEXT',
        'preview_token_expires' => 'TEXT',
        'webmentions_pending' => 'INTEGER',
    ],
    'option' => [
        'name' => 'TEXT',
        'value' => 'TEXT',
        'updated' => 'TEXT',
    ],
    'redirect' => [
        'from_slug' => 'TEXT',
        'to_url' => 'TEXT',
    ],
    'webmention' => [
        'source' => 'TEXT',
        'target' => 'TEXT',
        'post_id' => 'INTEGER',
        'type' => 'TEXT',
        'author' => 'TEXT',
        'content' => 'TEXT',
        'status' => 'TEXT',
        'created' => 'TEXT',
        'verified_at' => 'TEXT',
    ],
    'webmentionoutbox' => [
        'post_id' => 'INTEGER',
        'source' => 'TEXT',
        'target' => 'TEXT',
        'endpoint' => 'TEXT',
        'status' => 'TEXT',
        'attempts' => 'INTEGER',
        'created' => 'TEXT',
        'processed_at' => 'TEXT',
        'resend' => 'INTEGER',
    ],
];

/**
 * Column types a module may declare through `db.schema`.
 */
const MODULE_COLUMN_TYPES = ['TEXT', 'INTEGER', 'REAL'];

/**
 * Core's tables plus the ones modules declare through the `db.schema` hook.
 *
 * Each `db.schema` callback returns only its own additions, `table => [column =>
 * type]`, and they are merged here, so two modules adding columns to one table
 * both keep theirs. Core's columns always win, and a name or type that is not
 * safe in DDL is logged and skipped (see is_module_identifier()).
 *
 * @return array<string, array<string, string>> Table => column => SQL type.
 */
function schema(): array
{
    $schema = SCHEMA;
    foreach (module_additions('db.schema') as $table => $columns) {
        if (!is_module_identifier($table) || !is_array($columns)) {
            error_log(sprintf('db.schema: skipped an invalid table %s.', var_export($table, true)));
            continue;
        }
        foreach ($columns as $name => $type) {
            if (!is_module_identifier($name) || $name === 'id' || !in_array($type, MODULE_COLUMN_TYPES, true)) {
                error_log(sprintf('db.schema: skipped invalid column %s on %s.', var_export($name, true), $table));
                continue;
            }
            $schema[$table][$name] ??= $type;
        }
    }

    return $schema;
}

/**
 * Runs each callback on a hook with an empty array and merges what they return,
 * two levels deep, the first callback winning a clash. A callback that throws or
 * returns a non-array is logged and skipped.
 *
 * @param string $hook The hook name.
 * @return array<array-key, mixed> The merged additions.
 */
function module_additions(string $hook): array
{
    $merged = [];
    foreach (\Lamb\Hooks\callbacks($hook) as $callback) {
        try {
            $added = $callback([]);
        } catch (\Throwable $e) {
            \Lamb\Hooks\log_failure($hook, $e);
            continue;
        }
        if (!is_array($added)) {
            error_log(sprintf('%s callback returned %s; skipped.', $hook, get_debug_type($added)));
            continue;
        }
        foreach ($added as $key => $value) {
            $merged[$key] = is_array($value) && is_array($merged[$key] ?? null) ? $merged[$key] + $value : ($merged[$key] ?? $value);
        }
    }

    return $merged;
}

/**
 * Whether a module-supplied name is safe as a table, column or index name: a
 * lowercase letter or underscore then letters, digits or underscores, and not
 * SQLite's reserved `sqlite_` prefix. DDL also quotes every name, so SQL keywords
 * (`order`, `group`) are fine.
 *
 * @param mixed $name The name.
 * @return bool True when safe.
 */
function is_module_identifier(mixed $name): bool
{
    return is_string($name) && preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) === 1 && !str_starts_with($name, 'sqlite_');
}

/**
 * Creates every table in SCHEMA that does not exist yet, and ALTER-adds any
 * declared column an existing table is missing.
 *
 * The ALTER-add is what lets an installation that has been running in fluid
 * mode upgrade to a frozen one: CREATE TABLE IF NOT EXISTS only helps a
 * brand-new database. An existing lamb.db already has these tables, built one
 * column at a time by fluid mode, and may be missing a column a later Lamb
 * release added that no bean on this install has written yet. Skipping the
 * ALTER and freezing anyway would turn that column's next write into a thrown
 * exception where fluid mode would have quietly added it.
 *
 * The CREATE is gated on a read of sqlite_master first, same reasoning as
 * ensure_post_indexes(): DDL takes a write lock even when IF NOT EXISTS makes
 * it a no-op, and this runs on every boot, so an unconditional CREATE made
 * every anonymous page view a writer forever after the schema was already
 * current (issue #831). The read still leaves IF NOT EXISTS on the CREATE so
 * two requests racing a fresh install both succeed. PRAGMA table_info is
 * already a read, so the per-table ALTER path needs no equivalent change.
 *
 * A database with none of the SCHEMA tables is a new install. create_new_database()
 * builds all of it, so nothing else runs for it. An upgrade never takes that path.
 *
 * Must run before R::freeze(true): CREATE TABLE and ALTER TABLE ADD COLUMN
 * are themselves schema changes, which a frozen connection also refuses.
 *
 * @return void
 */
function ensure_schema(): void
{
    $existing_tables = R::getCol("SELECT name FROM sqlite_master WHERE type='table'");
    // Core's tables decide a new install, so adding a module never counts as one.
    if (array_intersect(array_keys(SCHEMA), $existing_tables) === []) {
        create_new_database();

        return;
    }
    ensure_tables(schema(), $existing_tables);
}

/**
 * Creates the missing tables and ALTER-adds the missing columns of $schema.
 *
 * A failure on a core table or column is thrown, as before. One on a module's
 * (anything outside SCHEMA) is logged and skipped, so a bad module declaration
 * cannot stop every request.
 *
 * @param array<string, array<string, string>> $schema          Table => column => type.
 * @param array<string>                        $existing_tables Tables the database has.
 * @return void
 */
function ensure_tables(array $schema, array $existing_tables): void
{
    foreach ($schema as $table => $columns) {
        try {
            if (!in_array($table, $existing_tables, true)) {
                create_table($table, $columns);
            }

            $existing = array_column(R::getAll(sprintf('PRAGMA table_info("%s")', $table)), 'name');
            foreach ($columns as $name => $type) {
                if (in_array($name, $existing, true)) {
                    continue;
                }
                try {
                    R::exec(sprintf('ALTER TABLE "%s" ADD COLUMN "%s" %s', $table, $name, $type));
                } catch (SQL $e) {
                    if (isset(SCHEMA[$table][$name])) {
                        throw $e;
                    }
                    error_log(sprintf('db.schema: could not add column %s to %s: %s', $name, $table, $e->getMessage()));
                }
            }
        } catch (SQL $e) {
            if (isset(SCHEMA[$table])) {
                throw $e;
            }
            error_log(sprintf('db.schema: could not create table %s: %s', $table, $e->getMessage()));
        }
    }
}

/**
 * Creates a table from its SCHEMA columns, unless it exists.
 *
 * @param string                $table   Table name, one of the SCHEMA keys.
 * @param array<string, string> $columns Column names and types, beyond the implicit id.
 * @return void
 */
function create_table(string $table, array $columns): void
{
    $definitions = [];
    foreach ($columns as $name => $type) {
        $definitions[] = sprintf('"%s" %s', $name, $type);
    }
    R::exec(sprintf(
        'CREATE TABLE IF NOT EXISTS "%s" (id INTEGER PRIMARY KEY AUTOINCREMENT, %s)',
        $table,
        implode(', ', $definitions)
    ));
}

/**
 * Builds a database that has none of the SCHEMA tables, and records that its
 * welcome draft is pending, in one write transaction.
 *
 * See DECISIONS.md, 2026-11-20.
 *
 * @return void
 * @throws SQL When a write fails or the transaction does not begin or end.
 */
function create_new_database(): void
{
    with_write_transaction(static function (): void {
        foreach (SCHEMA as $table => $columns) {
            create_table($table, $columns);
        }
        set_option(get_option(WELCOME_DRAFT_PENDING, ''), '1');
    });
    // Modules' tables and columns after, isolated, so a bad one cannot undo the
    // new install. All of schema(), not only new tables: a module may add a
    // column to a core table (a no-op ALTER check for core's own columns).
    ensure_tables(schema(), array_keys(SCHEMA));
}

/**
 * Option row that records a new database has not had its welcome draft saved yet.
 */
const WELCOME_DRAFT_PENDING = 'welcome_draft_pending';

/**
 * The markdown of the draft a new install starts with.
 *
 * The owner publishes the draft by removing its `draft: true` line, so the rest
 * is what the public reads and has to be true of a published post. It links the
 * maintainer's "Do you run Lamb?" post, so publishing it queues a webmention to
 * that post through the normal publish path.
 *
 * @return string Front matter and the one sentence the draft says.
 */
function welcome_draft_body(): string
{
    return sprintf(
        <<<'MD'
        ---
        title: Hello from Lamb
        draft: true
        ---

        Hello! This is the first post on my new site, which runs on [Lamb](%s).
        MD,
        DO_YOU_RUN_LAMB_URL
    );
}

/**
 * Saves the welcome draft a new database is waiting for, if it is.
 *
 * Called by src/index.php for a logged-in request. The save rolls back, and the
 * pending row is dropped, when the site already has a post or another request
 * took the row first. A failure is logged and drops the row too, and if that
 * delete fails the next request tries again. See DECISIONS.md, 2026-11-20.
 *
 * @return void
 */
function seed_welcome_draft(): void
{
    if (empty(get_option(WELCOME_DRAFT_PENDING, '')->id)) {
        return;
    }

    $settled = false;
    try {
        $bean = populate_bean(welcome_draft_body());
        ensure_preview_token($bean);
        save($bean, [
            'finalize_slug' => true,
            'extra_writes' => static function (OODBBean $draft) use (&$settled): void {
                // Under the write lock, so a post that committed while this request waited counts.
                if (R::getCell('SELECT 1 FROM post WHERE id <> ? LIMIT 1', [$draft->id])) {
                    $settled = true;
                    throw new RuntimeException('The site already has a post');
                }
                // The affected-row count is the claim, which set_option() cannot report.
                if (R::exec('DELETE FROM option WHERE name = ?', [WELCOME_DRAFT_PENDING]) === 0) {
                    $settled = true;
                    throw new RuntimeException('Another request took the pending welcome draft');
                }
            },
        ]);
    } catch (\Throwable $e) {
        if (!$settled) {
            error_log('Could not save the welcome draft: ' . $e->getMessage());
        }
        try {
            withdraw_welcome_draft();
        } catch (\Throwable $cleanup) {
            // The failure that stopped the save can stop this delete too. The next request tries both again.
            error_log('Could not withdraw the pending welcome draft: ' . $cleanup->getMessage());
        }
    }
}

/**
 * Drops the pending welcome draft, so none is saved.
 *
 * @return void
 * @throws SQL When the delete fails.
 */
function withdraw_welcome_draft(): void
{
    R::exec('DELETE FROM option WHERE name = ?', [WELCOME_DRAFT_PENDING]);
}

/**
 * Indexes the post table.
 *
 * Must be called after ensure_schema(), which is what guarantees the table and
 * every SCHEMA column exist. The post table's one-time row migrations
 * (backfill_post_version(), backfill_imported_post_identity()) used to also
 * run from here, on every boot; they now run only from `bin/lamb migrate`,
 * so restoring an old `lamb.db` backup needs that command run once — see
 * docs/upgrading.md (#811).
 *
 * @return void
 */
function migrate_post_table(): void
{
    $columns = array_column(R::getAll('PRAGMA table_info(post)'), 'name');
    ensure_post_indexes($columns);
}

/**
 * The single-column indexes the post table is queried through, and the column
 * each one covers.
 *
 * RedBeanPHP's fluid mode creates columns but never indexes, so every one of
 * these lookups was a full table scan of `post` on every request that ran it:
 *
 * - `slug`      — index.php resolves the request path against it before any
 *                 route runs, and Micropub/Webmention map a URL back to a post
 *                 the same way. finalize_slug() also probes it once per save.
 * - `updated`   — latest_content_timestamp() takes the newest row by it for the
 *                 conditional-GET validator, on every anonymous page view, and
 *                 the feeds order by it.
 * - `draft`,
 *   `deleted`   — the admin toolbar's drafts/trash counts, on every logged-in
 *                 page render.
 * - `webmentions_pending` — enqueue_pending_posts() asks for the marked rows on
 *                 every /_cron run. Almost every post is unmarked, so without
 *                 the index each run would scan the whole table for none.
 *
 * `version` and `feed_name` are deliberately absent, both removed alongside
 * their backfills moving to `bin/lamb migrate` (#811):
 *
 * - `version` existed only to make backfill_post_version()'s probe cheap.
 *   One other SQL predicate names it — upgrade_all_posts() (response.php)
 *   pages through `WHERE version < ?` — but that runs from `bin/lamb migrate`
 *   and `bin/lamb upgrade-posts`, never from a render (#814), so a one-shot
 *   scan there does not justify an index every write has to maintain.
 * - `feed_name` has one live SQL consumer, ping_scheduled_publishes()
 *   (websub.php): `feed_name IS NULL OR feed_name = ''`. That predicate has
 *   near-zero selectivity (almost every post matches it), so SQLite picked a
 *   multi-index OR plan that measured ~2x *slower* than the plain table scan
 *   it replaced (1.775ms → 3.517ms on 20,000 rows) — the index helped nothing.
 *
 * `created` is deliberately absent too: it would serve the listings' `ORDER BY
 * created DESC`, but SQLite then also picks it for the search page's `body
 * LIKE` queries, where an index scan plus a row lookup per row is slower than
 * the table scan it replaces. Measured on 30,000 posts, that trade cost the
 * search page about as much as it saved the home page.
 */
const POST_INDEXES = [
    'idx_post_slug'      => 'slug',
    'idx_post_updated'   => 'updated',
    'idx_post_draft'     => 'draft',
    'idx_post_deleted'   => 'deleted',
    'idx_post_webmentions_pending' => 'webmentions_pending',
];

/**
 * Core's post indexes plus the ones modules declare through `db.post_indexes`
 * (index name => post column). Core's names win; unsafe names are skipped.
 *
 * @return array<string, string> Index name => column.
 */
function post_indexes(): array
{
    $indexes = POST_INDEXES;
    foreach (module_additions('db.post_indexes') as $name => $column) {
        if (!is_module_identifier($name) || !is_module_identifier($column)) {
            error_log(sprintf('db.post_indexes: skipped an invalid index %s.', var_export($name, true)));
            continue;
        }
        $indexes[$name] ??= $column;
    }

    return $indexes;
}

/**
 * Creates any missing index from post_indexes().
 *
 * Gated on a read of sqlite_master rather than issuing `CREATE INDEX IF NOT
 * EXISTS` unconditionally: DDL takes a write lock even when it changes nothing,
 * and writers serialise, so the unconditional form would make every request —
 * an anonymous page view included — queue behind whatever else holds the lock
 * (the same reasoning as backfill_post_version()'s probe). The statement still
 * carries IF NOT EXISTS so two requests racing on a fresh upgrade both succeed.
 *
 * A column the install does not have yet is skipped; fluid mode adds it on the
 * first write that needs it, and the next boot indexes it.
 *
 * @param list<string> $columns Column names of the post table.
 * @return void
 */
function ensure_post_indexes(array $columns): void
{
    $existing = R::getCol("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='post'");
    // Every other schema object's name, so a module index cannot clash with a
    // table or another table's index (which would fail, or never count as done).
    $taken = R::getCol("SELECT name FROM sqlite_master WHERE NOT (type='index' AND tbl_name='post')");
    foreach (post_indexes() as $name => $column) {
        if (in_array($name, $existing, true) || !in_array($column, $columns, true)) {
            continue;
        }
        if (in_array($name, $taken, true)) {
            error_log(sprintf('db.post_indexes: skipped %s, a name already in use.', $name));
            continue;
        }
        R::exec(sprintf('CREATE INDEX IF NOT EXISTS "%s" ON post("%s")', $name, $column));
    }
}

/**
 * One-time migration: mark pre-versioning posts as version 1.
 *
 * `transformed` is already populated for these posts (parse_bean() ran at
 * creation/edit time); only the version column needs stamping so
 * upgrade_posts() never writes them again.
 *
 * Used to run on every boot, probing with a SELECT before writing because
 * SQLite takes a write lock for an UPDATE even when no row matches it — an
 * unconditional UPDATE would have made every anonymous page view a writer.
 * It now runs only from `bin/lamb migrate` (#811), which pays that COUNT
 * either way to report how many rows it touched (or would, under
 * `--dry-run`), so the cheap-probe shape is no longer load-bearing — kept
 * anyway because backfill_marker_done()/mark_backfill_done() make a repeat
 * run (e.g. from `bin/upgrade`'s nightly cron) skip the scan once nothing is
 * left to find. The marker latches: once set, this function returns before
 * both the count AND the UPDATE, so a database that somehow gains `version
 * IS NULL` rows afterwards — a restored old backup, a direct write — will
 * not be migrated. Delete the marker row from `option` to arm it again.
 *
 * Skipped when the column is absent, so the function is safe to call against a
 * `post` table predating it: naming a missing column in an UPDATE is an error
 * rather than a no-op. ensure_schema() declares `version`, so the guard never
 * fires when called from `bin/lamb migrate` — it is what keeps this callable
 * in isolation (see the tests).
 *
 * @param list<string> $columns Column names of the post table.
 * @param bool $dry_run When true, report the row count but write nothing.
 * @return int Number of rows stamped (or that dry-run would stamp).
 */
function backfill_post_version(array $columns, bool $dry_run = false): int
{
    if (!in_array('version', $columns, true)) {
        return 0;
    }
    if (backfill_marker_done('backfill_post_version')) {
        return 0;
    }
    $count = (int) R::getCell('SELECT COUNT(*) FROM post WHERE version IS NULL');
    if ($count === 0) {
        if (!$dry_run) {
            mark_backfill_done('backfill_post_version');
        }
        return 0;
    }
    if ($dry_run) {
        return $count;
    }

    R::exec('UPDATE post SET version = 1 WHERE version IS NULL');
    return $count;
}

/**
 * One-time migration: the WordPress and Known importers used to stamp migrated
 * posts as feed items, which made every one of them render "Via wordpress" and
 * barred them from webmentions and WebSub forever. Move them onto import_uuid.
 *
 * The `source_url IS NULL` guard is what keeps a genuinely subscribed feed
 * literally named `wordpress` or `known` out of the migration: feed ingestion
 * records the item permalink in source_url (src/post.php), the importers never
 * did. bootstrap_db() runs before Config\load(), so the configured feed names
 * are not available here — the guard is the only discriminator there is.
 *
 * Rows whose uuid is already claimed by another post's import_uuid are left
 * alone rather than duplicated. Idempotent, so running it more than once is
 * correct. Now runs only from `bin/lamb migrate` (#811), same as
 * backfill_post_version() — see that function's docblock for why the count
 * is still probed before writing, and what the completion marker buys once
 * this has nothing left to migrate.
 *
 * @param list<string> $columns Column names of the post table.
 * @param bool $dry_run When true, report the row count but write nothing.
 * @return int Number of rows moved onto import_uuid (or that dry-run would move).
 */
function backfill_imported_post_identity(array $columns, bool $dry_run = false): int
{
    if (!in_array('feed_name', $columns, true) || !in_array('feeditem_uuid', $columns, true)) {
        return 0;
    }
    if (backfill_marker_done('backfill_imported_post_identity')) {
        return 0;
    }
    $source_url = in_array('source_url', $columns, true) ? ' AND source_url IS NULL' : '';
    // One predicate, used by the count and the update, so the two cannot
    // disagree about which rows this migration is for.
    $where = "feed_name IN ('wordpress', 'known') AND feeditem_uuid IS NOT NULL" . $source_url
        . ' AND NOT EXISTS (SELECT 1 FROM post other WHERE other.import_uuid = post.feeditem_uuid)';

    $count = (int) R::getCell('SELECT COUNT(*) FROM post WHERE ' . $where);
    if ($count === 0) {
        if (!$dry_run) {
            mark_backfill_done('backfill_imported_post_identity');
        }
        return 0;
    }
    if ($dry_run) {
        return $count;
    }

    R::exec('UPDATE post SET import_uuid = feeditem_uuid, feeditem_uuid = NULL, feed_name = NULL WHERE ' . $where);
    return $count;
}

/**
 * One-time migration: deletes the `experimental_gate_version` option row.
 *
 * The removed `experimental_features` gate stamped it on every config read, so
 * every database that ever read config holds one. Nothing reads it any more.
 * Deletes every row of that name, so a duplicate goes too. Idempotent: with no
 * row there is nothing to delete.
 *
 * @param bool $dry_run When true, report the row count but delete nothing.
 * @return int Number of rows deleted (or that dry-run would delete).
 * @throws SQL When the option table cannot be read or written.
 */
function drop_experimental_gate_stamp(bool $dry_run = false): int
{
    $stamps = R::find('option', ' name = ? ', ['experimental_gate_version']);
    if (!$dry_run) {
        R::trashAll($stamps);
    }

    return count($stamps);
}

/**
 * Option row that records the code the stored data was last migrated for.
 */
const DATA_MIGRATED_FOR_OPTION = 'data_migrated_for';

/**
 * Runs the one-time data migrations, in the order they depend on, and reports
 * each step as one line.
 *
 * `bin/lamb migrate` and `/_cron` both call this, so the two cannot drift. Needs
 * the global `$config` loaded and the timezone applied, as both callers do.
 *
 * upgrade_all_posts() runs last: backfill_post_version() is what gives a
 * pre-versioning post a `version`, so the upgrade's `WHERE version < ?` sees it
 * in the same pass instead of on a second run.
 *
 * @param bool $dry_run When true, report what would change and write nothing.
 * @return list<string> One line per step, without a trailing newline.
 * @throws \Throwable When a step fails; steps before it have already written.
 */
function migrate_data(bool $dry_run = false): array
{
    $prefix = $dry_run ? '[dry-run] ' : '';
    $columns = array_column(R::getAll('PRAGMA table_info(post)'), 'name');
    $lines = [];

    $count = backfill_post_version($columns, $dry_run);
    $lines[] = "{$prefix}backfill_post_version: " . ($dry_run ? 'would stamp' : 'stamped') . " version=1 on $count post(s)";

    $count = backfill_imported_post_identity($columns, $dry_run);
    $lines[] = "{$prefix}backfill_imported_post_identity: " . ($dry_run ? 'would move' : 'moved') . " $count post(s) onto import_uuid";

    // Modules' own migrations (the feed reader's). Not fired safely on purpose: a
    // migration that throws must fail the run, as a core step does.
    $module_lines = \Lamb\Hooks\apply_filters('data.migrate', [], $dry_run);
    if (!\Lamb\Hooks\is_string_list($module_lines)) {
        throw new RuntimeException('A data.migrate callback returned something other than a list of strings.');
    }
    foreach ($module_lines as $line) {
        $lines[] = $prefix . $line;
    }

    $count = drop_experimental_gate_stamp($dry_run);
    $lines[] = "{$prefix}drop_experimental_gate_stamp: " . ($dry_run ? 'would delete' : 'deleted') . " $count unused option row(s)";

    $marked = rerender_for_module_change($dry_run);
    $lines[] = "{$prefix}rerender_for_module_change: " . ($dry_run ? 'would mark' : 'marked') . " $marked post(s) for re-rendering";

    [$needing_upgrade, $upgraded] = \Lamb\Response\upgrade_all_posts($dry_run);
    // A dry run leaves the marked posts at POST_VERSION, so count them here.
    $count = $dry_run ? $needing_upgrade + $marked : $upgraded;
    $lines[] = "{$prefix}upgrade_all_posts: " . ($dry_run ? 'would upgrade' : 'upgraded') . " $count post(s) to version " . POST_VERSION;

    return $lines;
}

/**
 * Option row that holds the modules the stored post HTML was rendered with, as
 * the comma-separated names Hooks\render_modules() returns.
 */
const RENDER_MODULES_OPTION = 'render_modules';

/**
 * The render modules that match HTML stored before the option existed: core
 * highlighted code itself until the highlight module took that over.
 */
const LEGACY_RENDER_MODULES = 'highlight';

/**
 * Marks every current post for re-rendering when the set of modules that change
 * rendering (they register a `render.*` hook) has changed since the posts were
 * rendered. Other modules (websub, importers) never trigger it.
 *
 * A module can change rendering (the highlight module's `render.code_block`
 * filter), and each post caches its HTML in `transformed`. Adding or removing a
 * module changes the code marker, so migrate_data() runs and this sets the
 * posts' version one below POST_VERSION, so upgrade_all_posts() right after it
 * re-renders them. Posts rendered before the option existed count as rendered
 * with LEGACY_RENDER_MODULES, so a site that runs without the highlight module
 * from the start is still re-rendered.
 *
 * @param bool $dry_run When true, report the row count but write nothing.
 * @return int Number of posts marked (or that dry-run would mark).
 */
function rerender_for_module_change(bool $dry_run = false): int
{
    $current = implode(',', \Lamb\Hooks\render_modules());
    $option = get_option(RENDER_MODULES_OPTION, null);
    $stored = $option->id === 0 ? LEGACY_RENDER_MODULES : (string) $option->value;
    if ($option->id !== 0 && $stored === $current) {
        return 0;
    }
    $count = $stored === $current ? 0 : (int) R::getCell('SELECT COUNT(*) FROM post WHERE version = ?', [POST_VERSION]);
    if ($dry_run) {
        return $count;
    }
    if ($count > 0) {
        R::exec('UPDATE post SET version = ? WHERE version = ?', [POST_VERSION - 1, POST_VERSION]);
    }
    set_option($option, $current);

    return $count;
}

/**
 * Option row that holds when a data migration last started without finishing, because it
 * failed or the request died, and for which marker, as "<unix time> <marker>".
 */
const DATA_MIGRATION_FAILED_OPTION = 'data_migration_failed';

/**
 * The line that opens a /_cron reply and says what became of the data migrations.
 *
 * `bin/upgrade` reads it, so its words are part of the contract: `migrated` and
 * `already current` mean the data matches the code, `busy` means nothing ran and
 * a later request can, and `failed` comes with HTTP 500.
 *
 * @param string $result One of `migrated`, `already current`, `failed` or `busy`.
 * @return string
 */
function data_migration_result_line(string $result): string
{
    return 'Data migrations: ' . $result;
}

/**
 * Runs the data migrations when the running code differs from the code the data
 * was last migrated for, and records the new marker once they succeed.
 *
 * The caller must hold the cron lock. Any failure, a database error while reading
 * the option included, is logged and returned as `failed`, not thrown, and leaves
 * the marker alone. The retry rules are in src/cron/README.md ("Data migrations
 * after an upgrade").
 *
 * @param int|null $now Unix time; null means now.
 * @return array{result: string, lines: list<string>} The result for
 *         data_migration_result_line() and the lines to print after it.
 */
function run_pending_data_migrations(?int $now = null): array
{
    $now ??= time();
    $marker = '';
    $failure = null;
    try {
        $marker = code_marker();
        $migrated_for = get_option(DATA_MIGRATED_FOR_OPTION, '');
        if ((string) $migrated_for->value === $marker) {
            return ['result' => 'already current', 'lines' => []];
        }

        $failure = get_option(DATA_MIGRATION_FAILED_OPTION, '');
        [$failed_at, $failed_marker] = array_pad(explode(' ', (string) $failure->value, 2), 2, '');
        if ($failed_marker === $marker && !\Lamb\Cron\cron_run_due((int) $failed_at, $now)) {
            return ['result' => 'failed', 'lines' => ['The last data migration failed, see the error log. The next attempt is due after a minute.']];
        }

        // A fatal error (time or memory limit) skips the catch below, so the attempt is
        // recorded first and the retry delay applies to it too.
        remember_data_migration_failure($failure, $marker, $now);
        $lines = migrate_data();
        set_option($migrated_for, $marker);
        clear_data_migration_failure($failure);

        return ['result' => 'migrated', 'lines' => $lines];
    } catch (\Throwable $e) {
        error_log('Data migration failed: ' . $e->getMessage());
        remember_data_migration_failure($failure, $marker, $now);

        return ['result' => 'failed', 'lines' => ['Data migration failed, see the error log.']];
    }
}

/**
 * Records when a migration started or failed, and for which marker, so a retry waits.
 *
 * A write that fails too is swallowed: the database is then failing for more than
 * this, and the request has already logged the cause.
 *
 * @param OODBBean|null $failure The DATA_MIGRATION_FAILED_OPTION bean, or null when it could not be read.
 * @param string $marker The marker that failed.
 * @param int $now Unix time.
 * @return void
 */
function remember_data_migration_failure(?OODBBean $failure, string $marker, int $now): void
{
    try {
        set_option($failure ?? get_option(DATA_MIGRATION_FAILED_OPTION, ''), $now . ' ' . $marker);
    } catch (\Throwable $e) {
        // See docblock.
    }
}

/**
 * Deletes the failure record once a migration has succeeded.
 *
 * A record that stays is harmless, because it names a marker that is now current,
 * so a delete that fails is swallowed instead of turning a success into a failure.
 *
 * @param OODBBean $failure The DATA_MIGRATION_FAILED_OPTION bean.
 * @return void
 */
function clear_data_migration_failure(OODBBean $failure): void
{
    try {
        if ($failure->id) {
            R::trash($failure);
        }
    } catch (\Throwable $e) {
        // See docblock.
    }
}

/**
 * Whether a one-time backfill has already recorded its probe as empty, via a
 * hidden row in the `option` table.
 *
 * Any failure to read — most notably a fresh install, or an upgrade from
 * before this marker existed, where the row (or the whole `option` table)
 * does not exist yet — is treated as "not done": the caller falls back to
 * probing, exactly as every boot did before this existed.
 *
 * @param string $name Marker key, e.g. "backfill_post_version".
 * @return bool
 */
function backfill_marker_done(string $name): bool
{
    try {
        return (bool) R::getCell('SELECT 1 FROM option WHERE name = ? AND value = ?', [$name, '1']);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Records that a backfill's probe came back empty, so later boots can skip it
 * via backfill_marker_done() instead of running a SELECT against `post`
 * forever.
 *
 * Never called before the probe has run and found nothing — a failed write
 * here must not be mistaken for the migration itself having failed. Any
 * exception (a read-only database, most plausibly, since bootstrap_db() runs
 * on every request including anonymous ones) is swallowed rather than
 * surfaced: worst case, the next boot probes again, which is what happened on
 * every boot before this existed.
 *
 * @param string $name Marker key, matching backfill_marker_done()'s argument.
 * @return void
 */
function mark_backfill_done(string $name): void
{
    try {
        $bean = R::findOneOrDispense('option', ' name = ? ', [$name]);
        $bean->name = $name;
        $bean->value = '1';
        R::store($bean);
    } catch (\Throwable $e) {
        // See docblock: a boot that cannot write here just probes again.
    }
}

/**
 * Configures session security settings without starting the session.
 *
 * This hardens the session by enabling strict mode, making cookies inaccessible
 * via JavaScript, ensuring secure transmission over HTTPS, and setting a SameSite
 * attribute to mitigate CSRF. It also disables PHP's session cache limiter so that
 * starting a session does not emit no-cache headers — the application manages cache
 * headers itself (see cache_headers()).
 *
 * The cookie is Secure when `$secure` is true (see Http\is_https()).
 *
 * @param bool $secure Whether the request counts as HTTPS (the IS_HTTPS constant).
 * @return void
 */
function configure_session(bool $secure): void
{
    // Make cookies inaccessible via JavaScript (XSS).
    ini_set("session.cookie_httponly", 1);
    ini_set("session.cookie_secure", $secure ? 1 : 0);
    ini_set("session.use_strict_mode", 1);

    // Remember the login for a week: persist the server-side session that long so
    // GC doesn't reap it, and give the session cookie a matching lifetime so it
    // survives a browser restart instead of dying as a session cookie.
    ini_set("session.gc_maxlifetime", (string) REMEMBER_LIFETIME);

    // Prevent the browser from sending cookies along with cross-site requests (CSRF)
    $cookie_params = [
        'lifetime' => REMEMBER_LIFETIME,
        'samesite' => 'Strict',
        'path' => '/',
        'httponly' => true,
    ];
    if ($secure) {
        $cookie_params['secure'] = true;
    }
    session_set_cookie_params($cookie_params);
    session_name('LAMBSESSID');

    // We manage Cache-Control ourselves (cache_headers()). Without this, session_start()
    // would emit no-store/no-cache on every page that has a session, defeating caching.
    session_cache_limiter('');
}

/**
 * Builds the signed value for the lamb_logged_in marker cookie: a random id
 * with an HMAC tag so the server can later confirm it issued the cookie without
 * touching session storage.
 *
 * The key is the per-install bcrypt login hash (LAMB_LOGIN_PASSWORD): high
 * entropy, never sent to the client, and one-way HMAC means the cookie leaks
 * nothing about it. Changing the password rotates the key and invalidates
 * outstanding markers (logs the author out everywhere).
 *
 * @param string $id     Random opaque identifier.
 * @param string $secret HMAC key (the bcrypt login hash).
 * @return string Signed marker value "<id>.<hmac>".
 */
function sign_login_marker(string $id, string $secret): string
{
    return $id . '.' . hash_hmac('sha256', $id, $secret);
}

/**
 * Verifies a lamb_logged_in marker cookie's HMAC in constant time. A missing,
 * malformed, tampered, or wrong-key value is rejected — so a forged cookie costs
 * nothing beyond this check and never reaches session_start().
 *
 * @param string $value  The cookie value to verify.
 * @param string $secret HMAC key (the bcrypt login hash).
 * @return bool
 */
function valid_login_marker(string $value, string $secret): bool
{
    if ($secret === '') {
        return false;
    }
    $dot = strrpos($value, '.');
    if ($dot === false) {
        return false;
    }
    $id = substr($value, 0, $dot);
    $sig = substr($value, $dot + 1);
    if ($id === '' || $sig === '') {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $id, $secret), $sig);
}

/**
 * Decides whether a request should resume/start a PHP session.
 *
 * A session is only warranted when the request carries a lamb_logged_in marker
 * cookie whose HMAC validates — evidence the server itself issued it at login.
 * Bare cookie presence (a forged marker, or any LAMBSESSID value) is NOT enough:
 * starting a session on unvalidated input lets an attacker flood the server with
 * junk cookies and force a new session file per request (resource-exhaustion DoS).
 * Anonymous visitors get no session — and therefore no Set-Cookie and no no-cache
 * headers — so their pages remain cacheable (issue #116).
 *
 * @param array<string, mixed> $cookies Typically $_COOKIE.
 * @return bool
 */
function should_start_session(array $cookies): bool
{
    $marker = $cookies['lamb_logged_in'] ?? null;
    if (!is_string($marker)) {
        return false;
    }
    return valid_login_marker($marker, login_password());
}

/**
 * Starts the session if one is not already active. Idempotent.
 *
 * Routes that need a session for an otherwise-anonymous request (the login page,
 * CSRF-protected POSTs, setting a flash before redirecting) call this explicitly.
 * configure_session() must have run first.
 *
 * @return void
 */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_start();
}

/**
 * Points PHP's session storage at a dedicated directory under the app's data dir.
 *
 * The default save_path is usually shared with every other PHP app on the host.
 * Because PHP's GC sweeps the whole save_path against the running request's
 * gc_maxlifetime, Lamb's week-long lifetime would otherwise spare other apps'
 * short-lived sessions (they linger), and their shorter GC would reap Lamb's
 * week-long sessions early. A dedicated directory isolates Lamb's GC to its own
 * files in both directions, and putting it under the persistent data dir means
 * a deploy or container restart that wipes ephemeral storage no longer logs the
 * author out before the marker cookie expires.
 *
 * @param string $data_dir The app data directory (same one that holds lamb.db).
 * @return void
 * @throws RuntimeException If the sessions directory cannot be created.
 */
function configure_session_save_path(string $data_dir): void
{
    $path = $data_dir . '/sessions';
    if (!is_dir($path)) {
        // 0700: only the web-server/PHP user should read session files.
        // ensure_directory() throws when the directory cannot be created: an
        // ini_set() pointing at a directory that was never created would silently
        // degrade every session to "starts, never persists" rather than fail loudly.
        ensure_directory($path, 0700);
    }
    ini_set('session.save_path', $path);
}

/**
 * Creates a directory (and parents) unless it already exists.
 *
 * The warning from mkdir() is suppressed because it would print before the page or
 * the session headers, including for a request that loses a race to create the same
 * directory. The is_dir() re-check separates that case from a real failure, and the
 * exception carries the warning's reason instead.
 *
 * @param string $dir The directory to create.
 * @param int $mode Permissions for newly created directories.
 * @return void
 * @throws RuntimeException If the directory does not exist and cannot be created.
 */
function ensure_directory(string $dir, int $mode): void
{
    if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
        $reason = (string) preg_replace('/^mkdir\(\): /', '', error_get_last()['message'] ?? '');
        throw new RuntimeException(sprintf(
            'Directory "%s" was not created%s',
            $dir,
            $reason !== '' ? ': ' . $reason : ''
        ));
    }
}

/**
 * Initializes and secures a session, starting it only for (previously) logged-in users.
 *
 * @param string $data_dir The app data directory (same one that holds lamb.db).
 * @param bool   $secure   Whether the request counts as HTTPS (the IS_HTTPS constant).
 * @return void
 */
function bootstrap_session(string $data_dir, bool $secure): void
{
    configure_session($secure);
    configure_session_save_path($data_dir);
    if (should_start_session($_COOKIE)) {
        start_session();
    }
}

/**
 * Returns the Cache-Control headers to emit for the current request.
 *
 * Logged-in responses are private and uncacheable; anonymous responses are
 * cacheable so a CDN/reverse-proxy/browser can serve them without hitting PHP.
 *
 * Vary: Cookie tells shared caches to key on the request cookies, so a cached
 * anonymous page is never served to a logged-in user (who always carries the
 * session/login cookie) and vice versa.
 *
 * @param bool $logged_in Whether the current visitor is logged in.
 * @return string[] Header strings ready to pass to header().
 */
function cache_headers(bool $logged_in): array
{
    if ($logged_in) {
        return [
            'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma: no-cache',
            'Vary: Cookie',
        ];
    }
    return [
        'Cache-Control: max-age=300',
        'Vary: Cookie',
    ];
}

/**
 * Formats a Unix timestamp as an RFC 7231 HTTP-date (always GMT).
 *
 * @param int $ts Unix timestamp.
 * @return string e.g. "Thu, 01 Jan 1970 00:00:00 GMT".
 */
function http_date(int $ts): string
{
    return gmdate('D, d M Y H:i:s', $ts) . ' GMT';
}

/**
 * Builds a strong ETag from the content and config change timestamps.
 *
 * The two components are kept distinct rather than collapsed to their max(): a
 * settings edit and a post update can land in the same whole second, and a
 * single-timestamp ETag would not change in that case, so the edit would not
 * invalidate cached pages. Folding both in means either source moving (even
 * within the same second) yields a different ETag (issue #279).
 *
 * The code stamp is a third component: an upgrade that changes templates,
 * scripts or rendering code moves neither timestamp, so without it browsers and
 * caches would keep serving stale HTML that links old asset paths.
 *
 * @param int    $contentTs Unix timestamp of the most recent content change (the response's last-modified).
 * @param int    $configTs  Unix timestamp of the last config edit.
 * @param string $codeHash  The code_stamp() value.
 * @return string A quoted ETag value.
 */
function content_etag(int $contentTs, int $configTs, string $codeHash): string
{
    return '"' . dechex($contentTs) . '-' . dechex($configTs) . '-' . $codeHash . '"';
}

/**
 * Opaque 8-character stamp of the installed commit for the ETag, or '' when
 * unknown. Hashed so the public header does not reveal the running version.
 * Sources and known gaps: see AGENTS.md ("Conditional GET").
 *
 * @param string|null $root Repository root; null means this install's own.
 * @return string
 */
function code_stamp(?string $root = null): string
{
    $git = ($root ?? dirname(__DIR__)) . '/.git';
    $sha = '';
    $head = trim((string) @file_get_contents($git . '/HEAD'));
    if (str_starts_with($head, 'ref: ')) {
        $ref = substr($head, 5);
        $sha = trim((string) @file_get_contents($git . '/' . $ref));
        if ($sha === '') {
            foreach (explode("\n", (string) @file_get_contents($git . '/packed-refs')) as $line) {
                $line = rtrim($line);
                if (str_ends_with($line, ' ' . $ref)) {
                    $sha = (string) strtok($line, ' ');
                    break;
                }
            }
        }
    } else {
        $sha = $head;
    }
    if (!preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $sha)) {
        $sha = (string) (\Composer\InstalledVersions::getRootPackage()['reference'] ?? '');
    }
    return $sha === '' ? '' : substr(md5($sha), 0, 8);
}

/**
 * Directories of `src/` that hold no code of Lamb's own: uploads, shipped
 * images, browser scripts and the themes, which an install adds its own to.
 */
const CODE_DIGEST_SKIPPED_DIRECTORIES = ['assets', 'images', 'scripts', 'themes'];

/**
 * The PHP files that make up Lamb: `src/*.php`, the namespace directories one
 * level below it, each module under `src/modules/`, and `bin/lamb`.
 *
 * @param string|null $root Repository root; null means this install's own.
 * @return list<string> Absolute paths, sorted.
 */
function code_digest_files(?string $root = null): array
{
    $root ??= dirname(__DIR__);
    $files = glob($root . '/src/*.php') ?: [];
    foreach (glob($root . '/src/*/*.php') ?: [] as $file) {
        if (!in_array(basename(dirname($file)), CODE_DIGEST_SKIPPED_DIRECTORIES, true)) {
            $files[] = $file;
        }
    }
    array_push($files, ...(glob($root . '/src/modules/*/*.php') ?: []));
    if (is_file($root . '/bin/lamb')) {
        $files[] = $root . '/bin/lamb';
    }
    sort($files);

    return $files;
}

/**
 * Digest of the files code_digest_files() lists, which is where the migrations live,
 * and of `vendor/composer/installed.json` when it exists. Composer writes that file
 * last, so a request that comes while an install is still replacing `vendor/` gets a
 * marker that changes again once the install finishes. Reads a few dozen files.
 *
 * @param string|null $root Repository root; null means this install's own.
 * @return string An md5 hex digest.
 */
function code_digest(?string $root = null): string
{
    $root ??= dirname(__DIR__);
    $files = code_digest_files($root);
    if (is_file($root . '/vendor/composer/installed.json')) {
        $files[] = $root . '/vendor/composer/installed.json';
    }
    $parts = [];
    foreach ($files as $file) {
        // The CLI and the web server may be different users, and both must hash the same set.
        if (!is_readable($file)) {
            continue;
        }
        $parts[] = substr($file, strlen($root)) . ':' . md5_file($file);
    }

    return md5(implode("\n", $parts));
}

/**
 * The marker stored as the code the data was last migrated for.
 *
 * Only the PHP files count, not the commit: migrations live in PHP files, so a
 * commit that changes none needs none. The commit is readable by the user that
 * owns the checkout and not always by the web server user, so counting it would
 * make `bin/lamb migrate` and `/_cron` compute different markers. The digest
 * works the same in a git checkout, a tarball and the Docker image, and needs no
 * number bumped by hand. The prefix keeps a stored all-digit value from being
 * read back as a number by a column with integer affinity.
 *
 * @param string|null $root Repository root; null means this install's own.
 * @return string `code:` and twelve hex characters.
 */
function code_marker(?string $root = null): string
{
    return 'code:' . substr(code_digest($root), 0, 12);
}

/**
 * Decides whether the client already holds the current version of a response,
 * so a 304 Not Modified can be returned instead of a full body.
 *
 * Honours If-None-Match (against the ETag), and If-Modified-Since (against the
 * last-modified timestamp) only when no If-None-Match was sent — RFC 9110
 * §13.1.3: "A recipient MUST ignore If-Modified-Since if the request contains
 * an If-None-Match header field."
 *
 * That precedence is load-bearing here, not pedantry. A browser revalidating
 * sends both, and latest_content_timestamp() is not actually monotonic: it is
 * the newest `updated` among published posts, so trashing the newest post moves
 * it *backwards*. Checking the date after a non-matching ETag therefore answered
 * 304 to a client holding the pre-deletion page — the deleted post stayed in
 * its cache until the timestamp climbed back past where it had been. The ETag
 * had already noticed (it is what #279 added for same-second changes); it just
 * wasn't allowed to decide.
 *
 * @param array<string, mixed> $server          Typically $_SERVER.
 * @param string $etag            The current response ETag.
 * @param int    $lastModifiedTs  The current last-modified Unix timestamp.
 * @return bool
 */
function client_has_current_version(array $server, string $etag, int $lastModifiedTs): bool
{
    $if_none_match = trim($server['HTTP_IF_NONE_MATCH'] ?? '');
    if ($if_none_match !== '') {
        return $if_none_match === $etag;
    }
    $if_modified_since = $server['HTTP_IF_MODIFIED_SINCE'] ?? '';
    if ($if_modified_since !== '') {
        $since = strtotime($if_modified_since);
        if ($since !== false && $lastModifiedTs <= $since) {
            return true;
        }
    }
    return false;
}
