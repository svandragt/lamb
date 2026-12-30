<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function Lamb\Bootstrap\code_marker;
use function Lamb\Bootstrap\db_owned_by_another_user;
use function Lamb\Import\get_source;
use function Lamb\Import\register_source;
use function Lamb\Import\source_names;
use function Lamb\Cron\acquire_cron_lock;
use function Lamb\Cron\cron_lock_path;

/**
 * Covers the importer registry (Import\register_source / get_source /
 * source_names) and bin/lamb, the single CLI driver that replaced the
 * hand-rolled bootstrap each import-*.php script used to repeat.
 */
class BinLambTest extends TestCase
{
    private string $tmp_dir;

    private const SAMPLE_WXR = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"
    xmlns:content="http://purl.org/rss/1.0/modules/content/"
    xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
    <item>
        <title>Hello World</title>
        <link>https://oldsite.example/blog/hello-world/</link>
        <guid isPermaLink="false">https://oldsite.example/?p=42</guid>
        <pubDate>Mon, 03 Mar 2024 10:00:00 +0000</pubDate>
        <content:encoded><![CDATA[<p>Hello world.</p>]]></content:encoded>
        <wp:post_date>2024-03-03 11:00:00</wp:post_date>
        <wp:post_id>42</wp:post_id>
        <wp:post_name>hello-world</wp:post_name>
        <wp:status>publish</wp:status>
        <wp:post_type>post</wp:post_type>
    </item>
</channel>
</rss>
XML;

    protected function setUp(): void
    {
        $this->tmp_dir = sys_get_temp_dir() . '/lamb_bin_lamb_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmp_dir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->tmp_dir]))->run();
    }

    public function testGetSourceReturnsNullForAnUnregisteredName(): void
    {
        $this->assertNull(get_source('does-not-exist-' . bin2hex(random_bytes(4))));
    }

    public function testRegisterSourceMakesItFindableByName(): void
    {
        $name = 'test-source-' . bin2hex(random_bytes(4));
        register_source([
            'name'        => $name,
            'parse'       => static fn(string $path): string => $path,
            'extract'     => static fn(string $path): array => [],
            'skip_reason' => static fn(array $item): ?string => null,
            'uuid'        => static fn(array $item): string => 'u',
            'import'      => static fn(array $item): ?\RedBeanPHP\OODBBean => null,
        ]);

        $source = get_source($name);
        $this->assertNotNull($source);
        $this->assertSame($name, $source['name']);
        $this->assertContains($name, source_names());
    }

    /**
     * Seeds a fresh, file-backed data dir with the removed `experimental_features = true`
     * setting: the subprocess under test bootstraps its own SQLite file, a distinct
     * connection from this test's in-memory DB.
     */
    private function storeRemovedExperimentalFeaturesSetting(string $data_dir): void
    {
        mkdir($data_dir, 0777, true);
        $root = rtrim(codecept_root_dir(), '/');
        $setup = new Process(
            [
                'php',
                '-r',
                "define('ROOT_DIR', '$root/src'); require '$root/vendor/autoload.php'; "
                // As index.php does, so the modules' columns (feed_name) exist.
                . "\\Lamb\\Hooks\\load_modules('$root/src/modules'); "
                . "\\Lamb\\Bootstrap\\bootstrap_db(getenv('LAMB_DATA_DIR')); "
                . "\\Lamb\\Config\\load(); "
                . "\\Lamb\\Config\\save_ini_text(\"experimental_features = true\\n\");",
            ],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $setup->mustRun();
    }

    /**
     * @group module-wordpress
     */
    public function testUnknownSourceExitsNonZeroListingTheValidSources(): void
    {
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'bogus', "$this->tmp_dir/whatever"],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('wordpress', $process->getErrorOutput());
        $this->assertStringContainsString('known', $process->getErrorOutput());
        $this->assertStringContainsString('lamb', $process->getErrorOutput());
    }

    /**
     * @group module-wordpress
     */
    public function testTheExperimentalFlagEnablesTheImporter(): void
    {
        $wxr = "$this->tmp_dir/export.xml";
        file_put_contents($wxr, self::SAMPLE_WXR);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'wordpress', $wxr, '--dry-run', '--experimental'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('[dry-run] Done. created=1', $process->getOutput());
    }

    /**
     * @group module-wordpress
     */
    public function testTheDriverRefusesWithoutTheExperimentalFlag(): void
    {
        $wxr = "$this->tmp_dir/export.xml";
        file_put_contents($wxr, self::SAMPLE_WXR);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'wordpress', $wxr, '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('experimental', $process->getErrorOutput());
    }

    /**
     * @group module-wordpress
     */
    public function testARefusedImportDoesNotTouchTheDataDirectory(): void
    {
        $wxr = "$this->tmp_dir/export.xml";
        file_put_contents($wxr, self::SAMPLE_WXR);
        $data_dir = "$this->tmp_dir/untouched";

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'wordpress', $wxr],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('--experimental', $process->getErrorOutput());
        $this->assertDirectoryDoesNotExist($data_dir);
    }

    /**
     * @group module-wordpress
     */
    public function testTheMissingPathUsageLineMentionsTheExperimentalFlag(): void
    {
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'wordpress'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('bin/lamb import wordpress <path> [--dry-run] [--replace] [--experimental]', $process->getErrorOutput());
    }

    /**
     * @group module-wordpress
     */
    public function testTheRemovedExperimentalFeaturesSettingNoLongerEnablesTheImporter(): void
    {
        $wxr = "$this->tmp_dir/export.xml";
        file_put_contents($wxr, self::SAMPLE_WXR);
        $data_dir = "$this->tmp_dir/data";
        $this->storeRemovedExperimentalFeaturesSetting($data_dir);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'wordpress', $wxr, '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('experimental', $process->getErrorOutput());
    }

    /**
    /**
     * #831: a CLI run against a database owned by someone else leaves WAL
     * sidecars that a read-only connection can never checkpoint away, so
     * every later web request dies in ensure_schema(). The predicate takes
     * the uid as a parameter, so these cases need no second real account
     * and no test-only override inside bin/lamb.
     *
     * @return void
     */
    public function testDbOwnedByAnotherUserDetectsAMismatchedOwner(): void
    {
        $db = "$this->tmp_dir/lamb.db";
        touch($db);
        $owner = fileowner($db);
        $this->assertIsInt($owner);

        $this->assertTrue(
            db_owned_by_another_user($db, $owner + 1),
            'a different uid must be refused',
        );
        $this->assertFalse(
            db_owned_by_another_user($db, $owner),
            'the owning uid must be allowed through',
        );
    }

    /**
     * A database that isn't there yet is the normal first run, and an
     * undeterminable uid (no posix extension) must not block a legitimate
     * run — an unnecessary refusal costs an import, a missed one costs a
     * 500 the operator can recover from by deleting two files.
     *
     * @return void
     */
    public function testDbOwnedByAnotherUserAllowsMissingFileAndUnknownUid(): void
    {
        $db = "$this->tmp_dir/absent.db";
        $this->assertFalse(db_owned_by_another_user($db, 12345));

        touch($db);
        $this->assertFalse(db_owned_by_another_user($db, null));
    }

    /**
     * Whether this environment can chown a file to another real user without
     * a password prompt, which is what simulating the #831 mismatch for real
     * (rather than via db_owned_by_another_user()'s injectable uid) needs.
     * True on GitHub Actions' ubuntu runners (see .github/workflows/release-verify.yml
     * for the existing precedent) and on this dev sandbox; not guaranteed
     * everywhere, so the test that needs it skips rather than fails when absent.
     */
    private static function canChownToAnotherUser(): bool
    {
        return (new Process(['sudo', '-n', 'true']))->run() === 0;
    }

    /**
     * #811: bin/upgrade must tell "bin/lamb refused before touching the
     * database" apart from "a migration genuinely failed" to decide whether
     * to fail the upgrade or just warn and continue. That distinction is
     * carried entirely by open_data_dir()'s $refusal_exit_code parameter —
     * this pins that migrate is wired to 3 while every other command stays
     * on the original 1, against a real ownership mismatch rather than the
     * injectable-uid unit tests above, so the shared seam can't regress
     * silently for one command without the others noticing.
     */
    public function testMigrateExitsThreeOnOwnershipRefusalWhileOtherCommandsExitOne(): void
    {
        if (!self::canChownToAnotherUser()) {
            $this->markTestSkipped('Requires passwordless sudo to chown a file to another real user.');
        }

        $data_dir = "$this->tmp_dir/data";
        mkdir($data_dir, 0777, true);
        $db = "$data_dir/lamb.db";
        touch($db);
        (new Process(['sudo', '-n', 'chown', 'nobody:nogroup', $db]))->mustRun();

        $migrate = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $migrate->run();
        $this->assertSame(3, $migrate->getExitCode(), $migrate->getErrorOutput());

        $upgradePosts = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'upgrade-posts', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $upgradePosts->run();
        $this->assertSame(1, $upgradePosts->getExitCode(), $upgradePosts->getErrorOutput());
    }

    /**
     * Dispenses and stores a post bean directly in $data_dir's lamb.db, in a
     * subprocess: the version and body a bin/lamb upgrade-posts test needs to
     * seed are set before this test process's own bootstrap runs, so a
     * separate connection (this file-backed db) never crosses the in-memory
     * one other tests in this suite use.
     */
    /**
     * @param array<string, int|string> $columns Extra columns to set on the post.
     */
    private function seedPost(string $data_dir, int $version, string $body, array $columns = []): int
    {
        $root = rtrim(codecept_root_dir(), '/');
        $process = new Process(
            [
                'php',
                '-r',
                "define('ROOT_DIR', '$root/src'); require '$root/vendor/autoload.php'; "
                . "\\Lamb\\Hooks\\load_modules('$root/src/modules'); "
                . "\\Lamb\\Bootstrap\\bootstrap_db(getenv('LAMB_DATA_DIR')); "
                . '$bean = \RedBeanPHP\R::dispense("post"); '
                . '$bean->body = getenv("SEED_BODY"); '
                . '$bean->version = (int) getenv("SEED_VERSION"); '
                . 'foreach (json_decode(getenv("SEED_COLUMNS"), true) as $column => $value) { $bean->$column = $value; } '
                . 'echo \RedBeanPHP\R::store($bean);',
            ],
            codecept_root_dir(),
            [
                'LAMB_DATA_DIR' => $data_dir,
                'SEED_BODY' => $body,
                'SEED_VERSION' => (string) $version,
                'SEED_COLUMNS' => json_encode($columns, JSON_THROW_ON_ERROR),
            ] + getenv(),
        );
        $process->mustRun();

        return (int) trim($process->getOutput());
    }

    /**
     * Reads back a stored post's `version` column, in its own subprocess for
     * the same connection-isolation reason as seedPost().
     */
    private function storedPostVersion(string $data_dir, int $id): int
    {
        $root = rtrim(codecept_root_dir(), '/');
        $process = new Process(
            [
                'php',
                '-r',
                "define('ROOT_DIR', '$root/src'); require '$root/vendor/autoload.php'; "
                . "\\Lamb\\Hooks\\load_modules('$root/src/modules'); "
                . "\\Lamb\\Bootstrap\\bootstrap_db(getenv('LAMB_DATA_DIR')); "
                . 'echo (int) \RedBeanPHP\R::load("post", (int) getenv("SEED_ID"))->version;',
            ],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir, 'SEED_ID' => (string) $id] + getenv(),
        );
        $process->mustRun();

        return (int) trim($process->getOutput());
    }

    /**
     * Reads back a stored post's `body`, in its own subprocess for the same
     * connection-isolation reason as seedPost().
     */
    private function storedPostBody(string $data_dir, int $id): string
    {
        $root = rtrim(codecept_root_dir(), '/');
        $process = new Process(
            [
                'php',
                '-r',
                "define('ROOT_DIR', '$root/src'); require '$root/vendor/autoload.php'; "
                . "\\Lamb\\Hooks\\load_modules('$root/src/modules'); "
                . "\\Lamb\\Bootstrap\\bootstrap_db(getenv('LAMB_DATA_DIR')); "
                . 'echo \RedBeanPHP\R::load("post", (int) getenv("SEED_ID"))->body;',
            ],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir, 'SEED_ID' => (string) $id] + getenv(),
        );
        $process->mustRun();

        return $process->getOutput();
    }

    public function testUpgradePostsCommandUpgradesEveryPostBelowPostVersion(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'upgrade-posts'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('needs_upgrade=1 upgraded=1', $process->getOutput());
        $this->assertSame(POST_VERSION, $this->storedPostVersion($data_dir, $id));
    }

    public function testUpgradePostsDryRunChangesNothing(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'upgrade-posts', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('[dry-run] Done. needs_upgrade=1 upgraded=0', $process->getOutput());
        $this->assertSame(1, $this->storedPostVersion($data_dir, $id));
    }

    public function testUpgradePostsCommandLeavesAnAlreadyCurrentPostAlone(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, POST_VERSION, 'plain body');

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'upgrade-posts'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('needs_upgrade=0 upgraded=0', $process->getOutput());
        $this->assertSame(POST_VERSION, $this->storedPostVersion($data_dir, $id));
    }

    /**
     * #814: `bin/lamb migrate` now covers the post upgrade too, so an
     * operator restoring an old backup has one command for every
     * outstanding data migration instead of two.
     */
    public function testMigrateCommandAlsoUpgradesStalePosts(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('upgrade_all_posts:', $process->getOutput());
        $this->assertSame(POST_VERSION, $this->storedPostVersion($data_dir, $id));
    }

    public function testDryRunDoesNotFixTheFeedIdToAPreviewHost(): void
    {
        $data_dir = "$this->tmp_dir/data";
        mkdir($data_dir);
        $db = new \PDO("sqlite:$data_dir/lamb.db");
        $db->exec('CREATE TABLE post (id INTEGER PRIMARY KEY, slug TEXT, body TEXT, version INTEGER)');
        $db->exec("INSERT INTO post (slug, body, version) VALUES ('original', 'Body', " . POST_VERSION . ")");
        foreach (['migrate', 'upgrade-posts'] as $command) {
            $process = new Process(
                ['php', codecept_root_dir('bin/lamb'), $command, '--dry-run'],
                codecept_root_dir(),
                ['LAMB_DATA_DIR' => $data_dir, 'LAMB_SITE_URL' => 'https://preview.example'] + getenv(),
            );
            $process->mustRun();
            $this->assertNull($db->query('SELECT legacy_feed_id FROM post')->fetchColumn());
            $this->assertNull($db->query('SELECT uuid FROM post')->fetchColumn());
        }
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir, 'LAMB_SITE_URL' => false] + getenv(),
        );
        $process->mustRun();
        $this->assertSame('/original', $db->query('SELECT legacy_feed_id FROM post')->fetchColumn());
    }

    public function testMigrateDryRunDoesNotUpgradeStalePosts(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('upgrade_all_posts:', $process->getOutput());
        $this->assertSame(1, $this->storedPostVersion($data_dir, $id));
    }

    /**
     * #924: a feed draft stored before ingestion wrote `draft: true` into its
     * front matter is published by the next edit, so migrate adds the line.
     *
     * @group module-network
     */
    public function testMigrateCommandAddsDraftTrueToAFeedDraft(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, POST_VERSION, "---\ntitle: Hello\n---\n\nFeed content", ['draft' => 1, 'feed_name' => 'TestBlog']);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('migrate_feed_drafts: added draft: true to 1 feed draft(s)', $process->getOutput());
        $this->assertStringContainsString("draft: true\n", $this->storedPostBody($data_dir, $id));
    }

    /**
     * @group module-network
     */
    public function testMigrateDryRunDoesNotChangeAFeedDraft(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $body = "---\ntitle: Hello\n---\n\nFeed content";
        $id = $this->seedPost($data_dir, POST_VERSION, $body, ['draft' => 1, 'feed_name' => 'TestBlog']);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('[dry-run] migrate_feed_drafts: would add draft: true to 1 feed draft(s)', $process->getOutput());
        $this->assertSame($body, $this->storedPostBody($data_dir, $id));
    }

    /**
     * Runs PHP against the data dir's database in its own subprocess, for the
     * same connection-isolation reason as seedPost().
     *
     * @param string $code PHP to run once the database is bootstrapped; may echo a result.
     */
    private function inDatabase(string $data_dir, string $code, array $env = []): string
    {
        $root = rtrim(codecept_root_dir(), '/');
        $process = new Process(
            [
                'php',
                '-r',
                "define('ROOT_DIR', '$root/src'); require '$root/vendor/autoload.php'; "
                . "\\Lamb\\Hooks\\load_modules('$root/src/modules'); "
                . "\\Lamb\\Bootstrap\\bootstrap_db(getenv('LAMB_DATA_DIR')); " . $code,
            ],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + $env + getenv(),
        );
        $process->mustRun();

        return $process->getOutput();
    }

    private function seedGateStamp(string $data_dir): void
    {
        $this->inDatabase(
            $data_dir,
            '$bean = \RedBeanPHP\R::dispense("option"); $bean->name = "experimental_gate_version"; '
            . '$bean->value = "1"; \RedBeanPHP\R::store($bean);'
        );
    }

    private function gateStampCount(string $data_dir): int
    {
        return (int) $this->inDatabase(
            $data_dir,
            'echo \RedBeanPHP\R::count("option", " name = ? ", ["experimental_gate_version"]);'
        );
    }

    /**
     * The removed experimental_features gate left an `experimental_gate_version`
     * row in every database that read config; nothing reads it any more.
     */
    public function testMigrateCommandDeletesTheUnusedExperimentalGateRow(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedGateStamp($data_dir);
        $this->assertSame(1, $this->gateStampCount($data_dir));

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('drop_experimental_gate_stamp: deleted 1 unused option row(s)', $process->getOutput());
        $this->assertSame(0, $this->gateStampCount($data_dir));
    }

    public function testMigrateCommandDeletesEveryDuplicateExperimentalGateRow(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedGateStamp($data_dir);
        $this->seedGateStamp($data_dir);
        $this->assertSame(2, $this->gateStampCount($data_dir));

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('drop_experimental_gate_stamp: deleted 2 unused option row(s)', $process->getOutput());
        $this->assertSame(0, $this->gateStampCount($data_dir));
    }

    public function testMigrateDryRunKeepsTheUnusedExperimentalGateRow(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedGateStamp($data_dir);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate', '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('[dry-run] drop_experimental_gate_stamp: would delete 1 unused option row(s)', $process->getOutput());
        $this->assertSame(1, $this->gateStampCount($data_dir));
    }

    private function storedDataMarker(string $data_dir): string
    {
        return $this->inDatabase(
            $data_dir,
            'echo \RedBeanPHP\R::getCell("SELECT value FROM option WHERE name = ?", ["data_migrated_for"]);'
        );
    }

    /**
     * A manual run counts as the migration for the code it ran with, so the
     * next /_cron request does not repeat it.
     */
    public function testMigrateCommandRecordsTheCodeItMigratedFor(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');
        $this->assertSame('', $this->storedDataMarker($data_dir));

        $this->runMigrate($data_dir);

        $this->assertSame(code_marker(), $this->storedDataMarker($data_dir));
    }

    /**
     * bin/upgrade reads this line, as it reads the one /_cron prints, to learn whether a
     * migration ran for the new code. A rerun for the same code still runs the idempotent steps.
     */
    public function testMigrateSaysWhetherItMigratedOrFoundTheDataCurrent(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');

        $first = $this->runMigrate($data_dir);
        $second = $this->runMigrate($data_dir);

        $this->assertStringContainsString("Data migrations: migrated\n", $first->getOutput());
        $this->assertStringNotContainsString('Data migrations: already current', $first->getOutput());
        $this->assertStringContainsString("Data migrations: already current\n", $second->getOutput());
        $this->assertStringNotContainsString('Data migrations: migrated', $second->getOutput());
        $this->assertStringContainsString('upgrade_all_posts:', $second->getOutput());
    }

    public function testMigrateDryRunReportsNoMigrationResult(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');

        $process = $this->runMigrate($data_dir, ['--dry-run']);

        $this->assertStringNotContainsString('Data migrations:', $process->getOutput());
    }

    public function testMigrateDryRunDoesNotRecordTheMarker(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');

        $this->runMigrate($data_dir, ['--dry-run']);

        $this->assertSame('', $this->storedDataMarker($data_dir));
    }

    /**
     * /_cron and `bin/lamb migrate` share the cron lock, so they never migrate at once. Exit 3
     * is the code bin/upgrade reads as "this command did not run the migrations".
     */
    public function testMigrateCommandRefusesWhileAnotherRunHoldsTheLock(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');
        $lock = acquire_cron_lock(cron_lock_path($data_dir));
        $this->assertIsResource($lock);

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();
        fclose($lock);

        $this->assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('holds the lock', $process->getErrorOutput());
        $this->assertSame(1, $this->storedPostVersion($data_dir, $id));
        $this->assertSame('', $this->storedDataMarker($data_dir));
    }

    private function runMarker(string $data_dir, string ...$args): Process
    {
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'marker', ...$args],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        return $process;
    }

    /**
     * bin/upgrade reads the stored marker before it replaces the code, and the new code's marker
     * after, to know whether the data needed a migration during the upgrade. The code marker needs
     * no database.
     */
    public function testMarkerCodePrintsTheMarkerOfTheRunningCodeWithoutOpeningADatabase(): void
    {
        $data_dir = "$this->tmp_dir/data";

        $process = $this->runMarker($data_dir, 'code');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(code_marker() . "\n", $process->getOutput());
        $this->assertDirectoryDoesNotExist($data_dir);
    }

    public function testMarkerStoredPrintsWhatTheLastMigrationRecorded(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');
        $this->runMigrate($data_dir);

        $process = $this->runMarker($data_dir, 'stored');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(code_marker() . "\n", $process->getOutput());
    }

    /**
     * Reading the marker must not create a database or change one. The sidecar files of a
     * database in WAL mode would be left behind by a reader that did not close cleanly.
     */
    public function testMarkerStoredIsEmptyWithoutADatabaseAndOpensNone(): void
    {
        $data_dir = "$this->tmp_dir/data";
        mkdir($data_dir, 0777, true);

        $process = $this->runMarker($data_dir, 'stored');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("\n", $process->getOutput());
        $this->assertSame([], array_values(array_diff(scandir($data_dir) ?: [], ['.', '..'])));
    }

    public function testMarkerStoredLeavesTheDatabaseAndItsFolderAlone(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');
        $files = scandir($data_dir) ?: [];
        $digest = md5_file("$data_dir/lamb.db");

        $process = $this->runMarker($data_dir, 'stored');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("\n", $process->getOutput(), 'nothing has been migrated yet');
        $this->assertSame($files, scandir($data_dir));
        $this->assertSame($digest, md5_file("$data_dir/lamb.db"));
    }

    /**
     * Without the posix extension the uid is unknown, so ownership cannot be checked, and the
     * database is not opened. disable_functions makes function_exists() false for posix_geteuid().
     */
    public function testMarkerStoredExitsThreeWhenTheUserIsUnknown(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, POST_VERSION, 'plain body');
        $this->runMigrate($data_dir);
        $files = scandir($data_dir) ?: [];

        $process = new Process(
            ['php', '-d', 'disable_functions=posix_geteuid', codecept_root_dir('bin/lamb'), 'marker', 'stored'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertSame($files, scandir($data_dir), 'the database was not opened');
    }

    public function testMarkerWithoutAKnownKindIsAUsageError(): void
    {
        $process = $this->runMarker("$this->tmp_dir/data", 'nonsense');

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Usage: bin/lamb marker stored|code', $process->getErrorOutput());
    }

    /**
     * A user who does not own the database never opens it, not even to read: SQLite would create
     * WAL sidecar files owned by that user, which is what the ownership guard exists to prevent.
     */
    public function testMarkerStoredExitsThreeForADatabaseOfAnotherUser(): void
    {
        if (!self::canChownToAnotherUser()) {
            $this->markTestSkipped('Requires passwordless sudo to chown a file to another real user.');
        }
        $data_dir = "$this->tmp_dir/data";
        mkdir($data_dir, 0777, true);
        touch("$data_dir/lamb.db");
        (new Process(['sudo', '-n', 'chown', 'nobody:nogroup', "$data_dir/lamb.db"]))->mustRun();

        $process = $this->runMarker($data_dir, 'stored');

        $this->assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertSame(['lamb.db'], array_values(array_diff(scandir($data_dir) ?: [], ['.', '..'])));
    }

    /**
     * A lock file the CLI user cannot open means no migration ran, the same as a held lock, so
     * bin/upgrade hands the migrations to /_cron instead of reporting a partly migrated database.
     */
    public function testMigrateCommandExitsThreeWhenItCannotOpenTheLockFile(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $id = $this->seedPost($data_dir, 1, 'plain body');
        symlink("$this->tmp_dir/no-such-directory/cron.lock", cron_lock_path($data_dir));

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();

        $this->assertSame(3, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('cannot take the lock', $process->getErrorOutput());
        $this->assertStringContainsString('no migration ran', $process->getErrorOutput());
        $this->assertSame(1, $this->storedPostVersion($data_dir, $id));
        $this->assertSame('', $this->storedDataMarker($data_dir));
    }

    /**
     * The marker names the code that ran the migrations, so it is computed before the first
     * step, as /_cron does. Computed after, a file replaced while the steps ran would be
     * recorded as migrated for.
     */
    public function testMigrateComputesTheMarkerBeforeItRunsTheSteps(): void
    {
        $source = (string) file_get_contents(codecept_root_dir('bin/lamb'));

        $marker = strpos($source, 'code_marker()');
        $steps = strpos($source, 'migrate_data($dry_run)');

        $this->assertNotFalse($marker);
        $this->assertNotFalse($steps);
        $this->assertLessThan($steps, $marker, 'code_marker() must come before the migrate_data() call');
    }

    public function testMigrateDryRunDoesNotNeedTheLock(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->seedPost($data_dir, 1, 'plain body');
        $lock = acquire_cron_lock(cron_lock_path($data_dir));
        $this->assertIsResource($lock);

        $process = $this->runMigrate($data_dir, ['--dry-run']);
        fclose($lock);

        $this->assertStringContainsString('upgrade_all_posts: would upgrade 1 post(s)', $process->getOutput());
    }

    private function storeSettings(string $data_dir, string $ini): void
    {
        $this->inDatabase(
            $data_dir,
            '\Lamb\Config\load(); \Lamb\Config\save_ini_text(getenv("SEED_INI"));',
            ['SEED_INI' => $ini]
        );
    }

    private function storedSettings(string $data_dir): string
    {
        return $this->inDatabase($data_dir, 'echo \Lamb\Config\get_ini_text();');
    }

    private function runMigrate(string $data_dir, array $args = []): Process
    {
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'migrate', ...$args],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => $data_dir] + getenv(),
        );
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process;
    }

    private const STORED_WITH_REMOVED_SETTINGS = "posts_per_page = 5\nexperimental_features = false\nmystery_key = kept\n\n"
        . "[preconnect]\nfonts = https://fonts.googleapis.com\n";

    public function testMigrateCommandReportsRemovedSettingsInUseWithoutChangingTheStoredSettings(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->storeSettings($data_dir, self::STORED_WITH_REMOVED_SETTINGS);

        $output = $this->runMigrate($data_dir)->getOutput();

        $this->assertStringContainsString('check_removed_settings: `posts_per_page` was removed and is ignored; saving the settings page drops it. Replacement: None. Lamb uses 10 posts per page.', $output);
        $this->assertStringContainsString('check_removed_settings: `[preconnect]` was removed', $output);
        // The seeded default `experimental_features = false` goes without a line.
        $this->assertStringNotContainsString('`experimental_features`', $output);
        $this->assertSame(self::STORED_WITH_REMOVED_SETTINGS, $this->storedSettings($data_dir));
    }

    public function testMigrateDryRunReportsTheSameRemovedSettings(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $this->storeSettings($data_dir, self::STORED_WITH_REMOVED_SETTINGS);

        $output = $this->runMigrate($data_dir, ['--dry-run'])->getOutput();

        $this->assertStringContainsString('[dry-run] check_removed_settings: `posts_per_page` was removed', $output);
        $this->assertSame(self::STORED_WITH_REMOVED_SETTINGS, $this->storedSettings($data_dir));
    }

    public function testMigrateSaysWhenItCannotCheckForRemovedSettings(): void
    {
        $data_dir = "$this->tmp_dir/data";
        $broken = "[unclosed\n=== not ini ===\nposts_per_page = 5\n";
        $this->storeSettings($data_dir, $broken);

        $output = $this->runMigrate($data_dir)->getOutput();

        $this->assertStringContainsString('check_removed_settings: the stored settings do not parse, so removed settings could not be checked', $output);
        $this->assertStringNotContainsString('`posts_per_page`', $output);
        $this->assertSame($broken, $this->storedSettings($data_dir));
    }
}
