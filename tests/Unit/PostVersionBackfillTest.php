<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;

use function Lamb\Bootstrap\backfill_post_version;

/**
 * Covers backfill_post_version(), the one-time post-table migration that used
 * to run from migrate_post_table() on every boot and now runs only from
 * `bin/lamb migrate` (#811).
 */
class PostVersionBackfillTest extends TestCase
{
    protected function setUp(): void
    {
        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();
        R::exec('CREATE TABLE post (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT)');
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return array_column(R::getAll('PRAGMA table_info(post)'), 'name');
    }

    /**
     * The write statements a callable issues.
     *
     * SQLite takes a write lock for an UPDATE even when no row matches it, and
     * writers serialise — so a migration that ran unconditionally on every
     * boot made every request a writer and every read wait behind any
     * concurrent write (up to PDO's 60-second busy timeout) instead of
     * sharing a read lock. What matters is therefore not just the resulting
     * rows but whether anything was written at all.
     *
     * @return list<string>
     */
    private function writesDuring(callable $fn): array
    {
        R::debug(true, \RedBeanPHP\Logger\RDefault::C_LOGGER_ARRAY);
        try {
            $fn();
            $logs = R::getDatabaseAdapter()->getDatabase()->getLogger()->getLogs();
        } finally {
            R::debug(false);
        }

        return array_values(array_filter(
            $logs,
            fn ($line) => is_string($line) && preg_match('/^\s*(UPDATE|INSERT|DELETE|ALTER)\b/i', $line) === 1
        ));
    }

    public function testTheVersionStampWritesOnlyWhenAPostNeedsIt(): void
    {
        R::exec('ALTER TABLE post ADD COLUMN version INTEGER');
        R::exec("INSERT INTO post (body, version) VALUES ('body', NULL)");

        $writes = $this->writesDuring(fn () => backfill_post_version($this->columns()));
        $this->assertCount(1, $writes);
        $this->assertStringContainsString('version', $writes[0]);
        $this->assertSame(1, (int) R::getCell('SELECT version FROM post LIMIT 1'));

        // Stamped: the next call's probe finds nothing and records that (one
        // write, the marker row) — see issue #811.
        $this->writesDuring(fn () => backfill_post_version($this->columns()));
        // Only the call after that is truly silent.
        $this->assertSame([], $this->writesDuring(fn () => backfill_post_version($this->columns())));
    }

    public function testTheVersionStampIsSkippedWhenTheColumnDoesNotExist(): void
    {
        // A post table predating the version column has nothing to stamp, and
        // naming a missing column in an UPDATE is an error rather than a no-op.
        R::exec("INSERT INTO post (body) VALUES ('body')");

        $this->assertSame([], $this->writesDuring(fn () => backfill_post_version($this->columns())));
    }
}
