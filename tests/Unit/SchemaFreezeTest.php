<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * bootstrap_db() declares every table/column up front (Bootstrap\schema(): core's
 * SCHEMA plus the modules' `db.schema` tables) and
 * ends by calling R::freeze(true), so an accidental column is rejected
 * instead of silently created (issue tracked in the explicit-schema-freeze
 * work). Both halves of that guarantee need a real R::setup() connection,
 * which bootstrap_db() creates itself — running it here would clobber the
 * shared :memory: connection the rest of the Unit suite depends on, so it
 * runs in a subprocess (mirrors LoginThrottleTest's WAL check).
 */
class SchemaFreezeTest extends TestCase
{
    public function testFrozenSchemaAcceptsEveryCoreColumnAndRejectsAnUndeclaredOne(): void
    {
        $this->assertFrozenSchemaAccepts([
            'post' => [
                'body' => 'b', 'slug' => 's', 'title' => 't', 'description' => 'd',
                'transformed' => 'x', 'created' => '2024-01-01', 'updated' => '2024-01-01',
                'version' => 1, 'import_uuid' => 'i', 'source_url' => 'url', 'in_reply_to' => 'r',
                'syndicated_to' => 'y', 'draft' => 0, 'deleted' => 0,
                'deleted_at' => '2024-01-01', 'feed_locked' => 0,
                'preview_token' => 'tok', 'preview_token_expires' => '2024-01-01',
            ],
            'option' => ['name' => 'n', 'value' => 'v', 'updated' => '2024-01-01 00:00:00'],
            'redirect' => ['from_slug' => 'a', 'to_url' => 'b'],
        ]);
    }

    /**
     * @group module-webmention
     */
    public function testFrozenSchemaAcceptsTheWebmentionTables(): void
    {
        $this->assertFrozenSchemaAccepts([
            'webmention' => [
                'source' => 's', 'target' => 't', 'post_id' => 1, 'type' => 'like',
                'author' => 'a', 'content' => 'c', 'status' => 'verified',
                'created' => '2024-01-01', 'verified_at' => '2024-01-01',
            ],
            'webmentionoutbox' => [
                'post_id' => 1, 'source' => 's', 'target' => 't', 'endpoint' => 'e',
                'status' => 'pending', 'attempts' => 0, 'created' => '2024-01-01',
                'processed_at' => '2024-01-01', 'resend' => 0,
            ],
        ]);
    }

    /**
     * @group module-network
     */
    public function testFrozenSchemaAcceptsTheFeedReadersColumnsAndTable(): void
    {
        $this->assertFrozenSchemaAccepts([
            'post' => ['slug' => 'f', 'feed_name' => 'f', 'feeditem_uuid' => 'u'],
            'feedstatus' => [
                'feedkey' => 'k', 'name' => 'n', 'url' => 'u', 'last_success' => 1,
                'last_item_date' => 1, 'last_attempt' => 1, 'last_error' => 0,
                'item_count' => 0, 'error_message' => 'e',
            ],
        ]);
    }

    /**
     * Boots a new data directory as index.php does (modules first, so their tables
     * exist), stores and reloads each bean, then checks that the frozen schema
     * refuses an undeclared column.
     *
     * @param array<string, array<string, scalar>> $beans Table => column => value.
     */
    private function assertFrozenSchemaAccepts(array $beans): void
    {
        $dir = sys_get_temp_dir() . '/lamb_schema_freeze_test_' . uniqid();

        $script = <<<'PHP'
        use RedBeanPHP\R;

        require "vendor/autoload.php";
        \Lamb\Hooks\load_modules("src/modules");
        \Lamb\Bootstrap\bootstrap_db($argv[1]);

        $beans = json_decode($argv[2], true);

        foreach ($beans as $type => $columns) {
            $bean = R::dispense($type);
            foreach ($columns as $name => $value) {
                $bean->$name = $value;
            }
            $id = R::store($bean);
            $loaded = R::load($type, $id);
            foreach ($columns as $name => $value) {
                if ($loaded->$name != $value) {
                    fwrite(STDERR, "MISMATCH $type.$name\n");
                    exit(1);
                }
            }
        }

        try {
            $bean = R::dispense('post');
            $bean->slug = 'ok';
            $bean->this_column_does_not_exist = 'nope';
            R::store($bean);
            fwrite(STDERR, "UNDECLARED COLUMN WAS ACCEPTED\n");
            exit(1);
        } catch (\RedBeanPHP\RedException\SQL $e) {
            // Expected: frozen mode refuses the undeclared column.
        }

        echo "OK\n";
        PHP;

        $boot = new Process(['php', '-r', $script, $dir, json_encode($beans, JSON_THROW_ON_ERROR)]);
        $boot->run();
        $this->removeDataDir($dir);

        $this->assertSame(
            "OK\n",
            $boot->getOutput(),
            "stdout:\n" . $boot->getOutput() . "\nstderr:\n" . $boot->getErrorOutput()
        );
    }

    /**
     * Boots a data directory in a child process, with every module or every one
     * but the feed reader (network), then runs $body. $argv[2] is $arg.
     */
    private function boot(string $dir, bool $with_network, string $body, string $arg = ''): Process
    {
        $modules = $with_network
            ? '\Lamb\Hooks\load_modules("src/modules");'
            : 'foreach (glob("src/modules/*/module.php") as $file) {
                if (basename(dirname($file)) !== "network") {
                    (require $file)();
                }
            }';
        $script = "use RedBeanPHP\\R;\nrequire 'vendor/autoload.php';\n$modules\n\\Lamb\\Bootstrap\\bootstrap_db(\$argv[1]);\n$body";
        $process = new Process(['php', '-r', $script, $dir, $arg]);
        $process->run();

        return $process;
    }

    private function removeDataDir(string $dir): void
    {
        foreach (['/lamb.db', '/lamb.db-wal', '/lamb.db-shm'] as $file) {
            @unlink($dir . $file);
        }
        if (is_dir($dir . '/sessions')) {
            @rmdir($dir . '/sessions');
        }
        @rmdir($dir);
    }

    /**
     * @group module-network
     */
    public function testRemovingTheFeedReaderKeepsAnExistingSitesFeedPosts(): void
    {
        $dir = sys_get_temp_dir() . '/lamb_schema_freeze_test_' . uniqid();
        try {
            $write = $this->boot($dir, true, <<<'PHP'
                $bean = R::dispense('post');
                $bean->body = 'From a feed';
                $bean->feed_name = 'example';
                $bean->feeditem_uuid = 'abc123';
                echo R::store($bean);
                PHP);
            $id = trim($write->getOutput());
            $this->assertMatchesRegularExpression('/^\d+$/', $id, $write->getErrorOutput());

            $read = $this->boot($dir, false, <<<'PHP'
                $bean = R::load('post', (int) $argv[2]);
                // Frozen: storing a row that holds the module's columns still works.
                $bean->body = 'Edited';
                R::store($bean);
                // The row keeps the feed columns, but the export carries a module's
                // fields only while the module is loaded.
                $post = \Lamb\Export\collect_posts()[0];
                echo json_encode([$post['body'], $post['module_fields'], R::load('post', (int) $argv[2])->feeditem_uuid]);
                PHP, $id);
        } finally {
            $this->removeDataDir($dir);
        }

        $this->assertSame('["Edited",[],"abc123"]', $read->getOutput(), $read->getErrorOutput());
    }

    public function testANewSiteWithoutTheFeedReaderHasNoFeedColumns(): void
    {
        $dir = sys_get_temp_dir() . '/lamb_schema_freeze_test_' . uniqid();
        try {
            $boot = $this->boot($dir, false, <<<'PHP'
                $columns = array_column(R::getAll('PRAGMA table_info(post)'), 'name');
                $bean = R::dispense('post');
                $bean->body = 'Mine';
                R::store($bean);
                $post = \Lamb\Export\collect_posts()[0];
                echo json_encode([
                    in_array('feed_name', $columns, true) || in_array('feeditem_uuid', $columns, true),
                    $post['module_fields'],
                    \Lamb\Bootstrap\backfill_imported_post_identity($columns),
                ]);
                PHP);
        } finally {
            $this->removeDataDir($dir);
        }

        $this->assertSame('[false,[],0]', $boot->getOutput(), $boot->getErrorOutput());
    }
}
