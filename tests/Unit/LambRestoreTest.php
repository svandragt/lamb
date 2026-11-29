<?php

namespace Tests\Unit;

use Lamb\Restore\DamagedEntry;
use PHPUnit\Framework\TestCase;
use RedBeanPHP\R;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

use function Lamb\Bootstrap\ensure_schema;
use function Lamb\Export\build_export_archive;
use function Lamb\Import\run_import;
use function Lamb\Restore\apply_manifest_state;
use function Lamb\Restore\import_post;
use function Lamb\Restore\item_skip_reason;
use function Lamb\Restore\manifest_items;
use function Lamb\Restore\open_source;
use function Lamb\Restore\origin_id;
use function Lamb\Restore\parse_restore_args;
use function Lamb\Restore\read_entry;
use function Lamb\Restore\restore_assets;
use function Lamb\Restore\read_manifest;
use function Lamb\Restore\restore_uuid;
use function Lamb\Restore\safe_entry_path;

use const Lamb\Restore\MAX_ENTRIES;

/**
 * Covers the Lamb export importer: archive reading and validation, the
 * manifest → post restore, and asset restoration.
 */
class LambRestoreTest extends TestCase
{
    private string $tmp_dir;

    /** @var array<string, array<int, list<callable>>> */
    private array $hooks = [];

    protected function setUp(): void
    {
        // As in production with the feed reader: its module declares feed_name and
        // feeditem_uuid and restores them through restore.post. Without the module
        // (the without-module CI job) the restore must work without them.
        $this->hooks = \hooks_snapshot();
        if (\module_present('network')) {
            \Lamb\Hooks\add_unique('db.schema', '\Lamb\Network\add_schema');
            \Lamb\Hooks\add_unique('restore.post', '\Lamb\Network\restore_fields');
        }

        $this->tmp_dir = sys_get_temp_dir() . '/lamb_restore_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmp_dir, 0777, true);

        if (!R::testConnection()) {
            R::setup('sqlite::memory:');
        }
        R::freeze(false);
        R::nuke();

        global $config;
        $config = $config ?? [];

        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        \hooks_restore($this->hooks);
        $this->removeTree($this->tmp_dir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "$dir/$entry";
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * Writes a zip of `entry name => contents` and returns its path.
     *
     * @param array<string, string> $entries
     */
    private function zip(array $entries, string $name = 'archive.zip'): string
    {
        $path = "$this->tmp_dir/$name";
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();

        return $path;
    }

    /**
     * Writes the same entries as an unpacked directory and returns its path.
     *
     * @param array<string, string> $entries
     */
    private function tree(array $entries, string $name = 'unpacked'): string
    {
        $root = "$this->tmp_dir/$name";
        foreach ($entries as $entry => $contents) {
            $dir = dirname("$root/$entry");
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents("$root/$entry", $contents);
        }

        return $root;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function manifest(array $overrides = []): array
    {
        return $overrides + [
            'format'      => 'lamb-export/1',
            'generator'   => 'lamb',
            'exported_at' => '2026-07-29T10:00:00+00:00',
            'site'        => ['title' => 'Notes', 'url' => 'https://example.test'],
            'posts'       => [],
            'assets'      => [],
        ];
    }

    /**
     * @return list<string>
     */
    private function postColumns(): array
    {
        return array_column(R::getAll('PRAGMA table_info(post)'), 'name');
    }

    public function testEnsureSchemaAddsTheImportUuidColumn(): void
    {
        R::exec('CREATE TABLE post (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT)');
        $this->assertNotContains('import_uuid', $this->postColumns());

        // migrate_post_table() used to ALTER this column in itself; adding every
        // declared column to an existing table is ensure_schema()'s job now.
        ensure_schema();

        $this->assertContains('import_uuid', $this->postColumns());
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<int, mixed>          $extra Trailing run_import() arguments,
     *                                           replacing the default import_uuid lookup.
     */
    private function captureImport(array $items, callable $import, array $extra = []): string
    {
        $extra = $extra ?: [static fn(string $uuid): ?\RedBeanPHP\OODBBean => R::findOne('post', ' import_uuid = ? ', [$uuid])];
        ob_start();
        run_import(
            $items,
            static fn(array $item): ?string => $item['skip'] ?? null,
            static fn(array $item): string => (string) $item['uuid'],
            $import,
            false,
            ...$extra
        );

        return (string) ob_get_clean();
    }

    public function testRunImportCountsAnAlreadyImportedItemAsExisting(): void
    {
        $existing = R::dispense('post');
        $existing->body = 'Already here.';
        $existing->import_uuid = 'u1';
        R::store($existing);

        $output = $this->captureImport(
            [['uuid' => 'u1', 'title' => 'One']],
            static fn(): ?\RedBeanPHP\OODBBean => null,
        );

        $this->assertStringContainsString('created=0 existed=1 skipped=0 total=1', $output);
        $this->assertSame(1, R::count('post'));
    }

    public function testRunImportReportsAConversionFailureForAnItemWithoutATitle(): void
    {
        $output = $this->captureImport(
            [['uuid' => 'u1']],
            static fn(): ?\RedBeanPHP\OODBBean => null,
        );

        $this->assertStringContainsString('skipped (conversion failed):', $output);
        $this->assertStringContainsString('created=0 existed=0 skipped=1 total=1', $output);
    }

    public function testRunImportReplacesThroughAnInjectedLookup(): void
    {
        $existing = R::dispense('post');
        $existing->body = 'Old body.';
        $existing->import_uuid = 'u1';
        R::store($existing);

        $seen = null;
        $output = $this->captureImport(
            [['uuid' => 'u1', 'title' => 'One']],
            static function (array $item, callable $downloader, bool $dry_run, ?\RedBeanPHP\OODBBean $bean = null) use (&$seen): ?\RedBeanPHP\OODBBean {
                $seen = $bean;
                $bean->body = 'New body.';
                R::store($bean);
                return $bean;
            },
            [static fn(string $uuid): ?\RedBeanPHP\OODBBean => R::findOne('post', ' import_uuid = ? ', [$uuid]), true],
        );

        $this->assertNotNull($seen);
        $this->assertStringContainsString('replaced=1', $output);
        $this->assertSame(1, R::count('post'));
        $this->assertSame('New body.', R::load('post', $existing->id)->body);
    }

    public function testRunImportKeepsTheSummaryUnchangedWhenReplaceIsOff(): void
    {
        $output = $this->captureImport(
            [['uuid' => 'u1', 'title' => 'One']],
            static function (array $item): \RedBeanPHP\OODBBean {
                return R::dispense('post');
            },
        );

        $this->assertStringNotContainsString('replaced=', $output);
    }

    public function testSafeEntryPathAcceptsTheExportLayout(): void
    {
        $this->assertSame('manifest.json', safe_entry_path('manifest.json'));
        $this->assertSame('posts/2026/07/hello-world.md', safe_entry_path('posts/2026/07/hello-world.md'));
        $this->assertSame('assets/2026/07/photo.webp', safe_entry_path('assets/2026/07/photo.webp'));
    }

    /**
     * @return list<array{0: string}>
     */
    public static function unsafeEntryPaths(): array
    {
        return [
            ['posts/../../evil.md'],
            ['assets/2026/07/../../x.php'],
            ['assets/2026/07/..'],
            ['/etc/passwd'],
            ['posts/2026/07/.hidden.md'],
            ['posts/2026/7/short-month.md'],
            ['posts/2026/07/nested/deep.md'],
            ['posts/2026/07/notes.txt'],
            ['README.md'],
            ['assets/2026/07/'],
            ["assets/2026/07/photo.jpg\n"],
            ["posts/2026/07/hello.md\n"],
        ];
    }

    /**
     * @dataProvider unsafeEntryPaths
     */
    public function testSafeEntryPathRefusesAnythingElse(string $name): void
    {
        $this->assertNull(safe_entry_path($name));
    }

    public function testOpenSourceListsAndReadsZipEntries(): void
    {
        [$names, $reader] = open_source($this->zip([
            'manifest.json'              => '{}',
            'posts/2026/07/hello.md'     => 'Hello.',
            'assets/2026/07/photo.webp'  => 'bytes',
        ]));

        sort($names);
        $this->assertSame(
            ['assets/2026/07/photo.webp', 'manifest.json', 'posts/2026/07/hello.md'],
            $names
        );
        $this->assertSame('Hello.', read_entry($reader, 'posts/2026/07/hello.md'));
        $this->assertNull(read_entry($reader, 'posts/2026/07/absent.md'));
    }

    public function testOpenSourceReadsAnUnpackedDirectory(): void
    {
        [$names, $reader] = open_source($this->tree([
            'manifest.json'          => '{}',
            'posts/2026/07/hello.md' => 'Hello.',
        ]));

        sort($names);
        $this->assertSame(['manifest.json', 'posts/2026/07/hello.md'], $names);
        $this->assertSame('Hello.', read_entry($reader, 'posts/2026/07/hello.md'));
    }

    public function testOpenSourceRejectsAnUnreadableSource(): void
    {
        $this->expectException(RuntimeException::class);
        open_source("$this->tmp_dir/nope.zip");
    }

    public function testOpenSourceRejectsAnArchiveWithTooManyEntries(): void
    {
        $entries = [];
        for ($i = 0; $i <= MAX_ENTRIES; $i++) {
            $entries["posts/2026/07/post-$i.md"] = '';
        }

        $this->expectExceptionMessageMatches('/more than ' . MAX_ENTRIES . ' entries/');
        open_source($this->zip($entries, 'huge.zip'));
    }

    public function testOpenSourceReadsAZipWithoutExtZip(): void
    {
        $path = $this->zip([
            'manifest.json'             => '{}',
            'posts/2026/07/hello.md'    => 'Hello.',
            'assets/2026/07/photo.webp' => 'bytes',
        ]);
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addEmptyDir('posts/2026/08');
        $zip->close();

        [$names, $reader] = open_source($path, false);

        sort($names);
        $this->assertSame(
            ['assets/2026/07/photo.webp', 'manifest.json', 'posts/2026/07/hello.md'],
            $names
        );
        $this->assertSame('Hello.', read_entry($reader, 'posts/2026/07/hello.md'));
        $this->assertNull(read_entry($reader, 'posts/2026/07/absent.md'));
        $this->assertNull(read_entry($reader, 'posts/2026/07'));
    }

    /**
     * @return array<string, array{0: ?bool}>
     */
    public static function zipReaders(): array
    {
        return [
            'ext-zip'  => [null],
            'ext-phar' => [false],
        ];
    }

    /**
     * @dataProvider zipReaders
     */
    public function testAnEntryThatCannotBeInflatedIsSkippedAndTheRestoreContinues(?bool $has_zip): void
    {
        [, $reader] = open_source($this->zipWithDamagedFirstEntry(true), $has_zip);

        $items = manifest_items([
            'posts' => [
                ['id' => 1, 'path' => 'posts/2026/07/bad.md'],
                ['id' => 2, 'path' => 'posts/2026/07/good.md'],
            ],
        ], $reader, 'https://example.test');

        $this->assertSame('damaged entry', item_skip_reason($items[0]));
        $this->assertNull(item_skip_reason($items[1]));
    }

    /**
     * @dataProvider zipReaders
     */
    public function testAnAbsentEntryIsStillReportedAsMissing(?bool $has_zip): void
    {
        [, $reader] = open_source($this->zipWithDamagedFirstEntry(true), $has_zip);

        $items = manifest_items([
            'posts' => [['id' => 1, 'path' => 'posts/2026/07/absent.md']],
        ], $reader, 'https://example.test');

        $this->assertSame('missing file', item_skip_reason($items[0]));
    }

    /**
     * @dataProvider zipReaders
     */
    public function testAnEntryWithABadChecksumIsSkippedAndTheRestoreContinues(?bool $has_zip): void
    {
        // ZipArchive::getFromName() does not check the CRC; both readers must
        // still treat the entry as unreadable.
        [, $reader] = open_source($this->zipWithDamagedFirstEntry(false), $has_zip);

        $items = manifest_items([
            'posts' => [
                ['id' => 1, 'path' => 'posts/2026/07/bad.md'],
                ['id' => 2, 'path' => 'posts/2026/07/good.md'],
            ],
        ], $reader, 'https://example.test');

        $this->assertSame('damaged entry', item_skip_reason($items[0]));
        $this->assertNull(item_skip_reason($items[1]));
        $this->assertSame('Good body.', read_entry($reader, 'posts/2026/07/good.md'));
    }

    /**
     * Writes a zip whose first entry, posts/2026/07/bad.md, is deflated and
     * then damaged: its compressed stream is garbled, or only the CRC the
     * archive recorded for it is wrong. The second entry is intact.
     */
    private function zipWithDamagedFirstEntry(bool $garble_stream): string
    {
        $path = $this->zip([
            'posts/2026/07/bad.md'  => str_repeat('Deflate me again and again. ', 40),
            'posts/2026/07/good.md' => 'Good body.',
        ]);
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->setCompressionName('posts/2026/07/bad.md', ZipArchive::CM_DEFLATE);
        $zip->close();

        // The first entry's local header is at offset 0 and its central
        // directory record is the first "PK\x01\x02".
        $bytes = (string) file_get_contents($path);
        $this->assertSame("PK\x03\x04", substr($bytes, 0, 4));
        if ($garble_stream) {
            $lengths = unpack('vname/vextra', substr($bytes, 26, 4));
            $this->assertIsArray($lengths);
            $start = 30 + $lengths['name'] + $lengths['extra'];
            $bytes = substr_replace($bytes, str_repeat("\xFF", 6), $start, 6);
        } else {
            $central = strpos($bytes, "PK\x01\x02");
            $this->assertIsInt($central);
            $bytes = substr_replace($bytes, "\x00\x00\x00\x00", 14, 4);
            $bytes = substr_replace($bytes, "\x00\x00\x00\x00", $central + 16, 4);
        }
        file_put_contents($path, $bytes);

        return $path;
    }

    public function testOpenSourceWithoutExtZipRejectsAnArchiveWithTooManyEntries(): void
    {
        $entries = [];
        for ($i = 0; $i <= MAX_ENTRIES; $i++) {
            $entries["posts/2026/07/post-$i.md"] = '';
        }

        $this->expectExceptionMessageMatches('/more than ' . MAX_ENTRIES . ' entries/');
        open_source($this->zip($entries, 'huge.zip'), false);
    }

    public function testOpenSourceWithoutExtZipRejectsAFileThatIsNotAZip(): void
    {
        $path = "$this->tmp_dir/corrupt.zip";
        file_put_contents($path, 'not a zip at all');

        $this->expectExceptionMessageMatches('/Not a readable zip archive/');
        open_source($path, false);
    }

    public function testOpenSourceWithoutExtZipExplainsAZipWithoutAnExtension(): void
    {
        $path = $this->zip(['manifest.json' => '{}'], 'export');

        $this->expectExceptionMessageMatches('/needs an extension/');
        open_source($path, false);
    }

    public function testOpenSourceWithoutAnyZipReaderAsksForTheUnpackedDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/cannot read .*archive\.zip.* Unzip the archive and pass the unpacked directory/');
        open_source($this->zip(['manifest.json' => '{}']), false, false);
    }

    public function testOpenSourceReadsADirectoryWithoutAnyZipReader(): void
    {
        [$names] = open_source($this->tree(['manifest.json' => '{}']), false, false);

        $this->assertSame(['manifest.json'], $names);
    }

    public function testReadManifestReturnsTheDecodedDocument(): void
    {
        [, $reader] = open_source($this->zip([
            'manifest.json' => (string) json_encode($this->manifest()),
        ]));

        $this->assertSame('lamb-export/1', read_manifest($reader)['format']);
    }

    public function testReadManifestRejectsAnUnsupportedFormat(): void
    {
        [, $reader] = open_source($this->zip([
            'manifest.json' => (string) json_encode($this->manifest(['format' => 'lamb-export/2'])),
        ]));

        $this->expectException(RuntimeException::class);
        read_manifest($reader);
    }

    public function testReadManifestRejectsInvalidJson(): void
    {
        [, $reader] = open_source($this->zip(['manifest.json' => 'not json']));

        $this->expectException(RuntimeException::class);
        read_manifest($reader);
    }

    public function testReadManifestRejectsAnArchiveWithoutOne(): void
    {
        [, $reader] = open_source($this->zip(['posts/2026/07/hello.md' => 'Hello.']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Archive has no manifest.json');
        read_manifest($reader);
    }

    public function testReadManifestReportsADamagedManifestAsDamagedNotAbsent(): void
    {
        $reader = static fn(string $name): ?string => throw new DamagedEntry("Damaged archive entry: $name");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('manifest.json in the archive is damaged');
        read_manifest($reader);
    }

    public function testOriginIdPrefersTheOverrideAndNormalises(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('https://example.test', origin_id($manifest, null));
        $this->assertSame('https://other.test', origin_id($manifest, 'HTTPS://Other.test/'));
        $this->assertSame('', origin_id($this->manifest(['site' => []]), null));
    }

    public function testRestoreUuidIsStablePerOriginAndId(): void
    {
        $this->assertSame(md5('lamb-https://example.test#7'), restore_uuid('https://example.test', 7));
        $this->assertNotSame(
            restore_uuid('https://example.test', 7),
            restore_uuid('https://other.test', 7)
        );
    }

    public function testAManifestSuppliedImportUuidIsIgnored(): void
    {
        $manifest = $this->manifest([
            'posts' => [
                ['path' => 'posts/2026/07/hello.md', 'id' => 7, 'import_uuid' => 'attacker-chosen'],
            ],
        ]);
        [, $reader] = open_source($this->zip([
            'manifest.json'          => (string) json_encode($manifest),
            'posts/2026/07/hello.md' => "Hello.\n",
        ], 'forged-uuid.zip'));

        $items = manifest_items($manifest, $reader, 'https://example.test');

        $this->assertSame(restore_uuid('https://example.test', 7), $items[0]['import_uuid']);
    }

    public function testAManifestSuppliedBodyIsIgnored(): void
    {
        $manifest = $this->manifest([
            'posts' => [
                ['path' => 'posts/2026/07/gone.md', 'id' => 1, 'body' => 'Injected body.'],
            ],
        ]);
        [, $reader] = open_source($this->zip([
            'manifest.json' => (string) json_encode($manifest),
        ], 'forged-body.zip'));

        $items = manifest_items($manifest, $reader, 'https://example.test');

        $this->assertNull($items[0]['body']);
        $this->assertSame('missing file', item_skip_reason($items[0]));
    }

    /**
     * The post shape build_export_archive() consumes, matching collect_posts().
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function post(array $overrides = []): array
    {
        return $overrides + [
            'id'            => 1,
            'slug'          => 'hello-world',
            'body'          => "---\ntitle: Hello World\nslug: hello-world\n---\n\nBody text.\n",
            'created'       => '2026-07-14 09:30:00',
            'updated'       => '2026-07-15 11:00:00',
            'draft'         => false,
            'deleted'       => false,
            'deleted_at'    => null,
            'version'       => 3,
            'source_url'    => null,
            'module_fields' => ['feed_locked' => false, 'feed_name' => null, 'feeditem_uuid' => null],
        ];
    }

    /**
     * The posts the round-trip exercises: every state the manifest records.
     *
     * @return list<array<string, mixed>>
     */
    private function samplePosts(): array
    {
        return [
            $this->post(),
            $this->post([
                'id'   => 2,
                'slug' => 'work-in-progress',
                'body' => "---\ntitle: Work in progress\nslug: work-in-progress\n---\n\nNot done.\n",
                'draft' => true,
            ]),
            $this->post([
                'id'   => 3,
                'slug' => 'regrets',
                'body' => "---\ntitle: Regrets\nslug: regrets\n---\n\nBinned.\n",
                'deleted' => true,
                'deleted_at' => '2026-07-20 08:00:00',
            ]),
            $this->post([
                'id'   => 4,
                'slug' => '',
                'body' => "Just a status.\n",
            ]),
            $this->post([
                'id'   => 5,
                'slug' => 'with-a-photo',
                'body' => "---\nslug: with-a-photo\n---\n\n![](/assets/2026/07/photo.png)\n",
            ]),
            $this->post([
                'id'            => 6,
                'slug'          => 'taken-over',
                'body'          => "---\ntitle: Taken over\nslug: taken-over\n---\n\nMy words now.\n",
                'module_fields' => ['feed_locked' => true, 'feed_name' => 'example', 'feeditem_uuid' => 'abc123'],
                'source_url'    => 'https://example.test/post',
            ]),
        ];
    }

    /**
     * An uploads tree holding the one asset samplePosts() references.
     */
    private function assetsRoot(): string
    {
        $root = "$this->tmp_dir/assets_src";
        if (!is_dir("$root/2026/07")) {
            mkdir("$root/2026/07", 0777, true);
        }
        $image = imagecreatetruecolor(4, 3);
        imagepng($image, "$root/2026/07/photo.png");

        return $root;
    }

    /**
     * @param list<array<string, mixed>>|null $posts
     */
    private function buildArchive(
        ?array $posts = null,
        string $url = 'https://example.test',
        string $name = 'export.zip',
        string $exported_at = '2026-07-29T10:00:00+00:00'
    ): string {
        $path = "$this->tmp_dir/$name";
        build_export_archive(
            $posts ?? $this->samplePosts(),
            $this->assetsRoot(),
            $path,
            $exported_at,
            ['title' => 'Notes', 'url' => $url],
        );

        return $path;
    }

    /**
     * Runs the importer over an archive the way `bin/lamb import lamb` does.
     */
    private function importArchive(string $path, bool $replace = false, ?string $site_url = null): string
    {
        [, $reader] = open_source($path);
        $manifest = read_manifest($reader);
        $items = manifest_items($manifest, $reader, origin_id($manifest, $site_url));

        ob_start();
        run_import(
            $items,
            item_skip_reason(...),
            static fn(array $item): string => (string) $item['import_uuid'],
            import_post(...),
            false,
            static fn(string $uuid): ?\RedBeanPHP\OODBBean => R::findOne('post', ' import_uuid = ? ', [$uuid]),
            $replace,
        );

        return (string) ob_get_clean();
    }

    public function testRoundTripRestoresEveryPostState(): void
    {
        $this->importArchive($this->buildArchive());

        $this->assertSame(6, R::count('post'));

        $hello = R::findOne('post', ' slug = ? ', ['hello-world']);
        $this->assertNotNull($hello);
        $this->assertSame("---\ntitle: Hello World\nslug: hello-world\n---\n\nBody text.\n", $hello->body);
        $this->assertSame('2026-07-14 09:30:00', $hello->created);
        $this->assertSame('2026-07-15 11:00:00', $hello->updated);
        $this->assertSame(0, (int) $hello->draft);
        $this->assertSame(0, (int) $hello->deleted);

        $draft = R::findOne('post', ' slug = ? ', ['work-in-progress']);
        $this->assertSame(1, (int) $draft->draft);

        $trashed = R::findOne('post', ' slug = ? ', ['regrets']);
        $this->assertSame(1, (int) $trashed->deleted);
        $this->assertSame('2026-07-20 08:00:00', $trashed->deleted_at);

        $status = R::findOne('post', ' body LIKE ? ', ['%Just a status%']);
        $this->assertNotNull($status);
        $this->assertSame('', (string) $status->slug);

        $photo = R::findOne('post', ' slug = ? ', ['with-a-photo']);
        $this->assertStringContainsString('/assets/2026/07/photo.png', (string) $photo->body);
        $this->assertNotNull(R::findOne('post', ' slug = ? ', ['taken-over']));
        $this->assertEmpty($hello->feed_locked);
    }

    /**
     * @group module-network
     */
    public function testRoundTripKeepsAFeedPostsProvenance(): void
    {
        $this->importArchive($this->buildArchive());

        // feed_locked has to travel with feeditem_uuid: the uuid is what the
        // next crawl matches the post on, and feed_locked is the only thing
        // stopping that crawl overwriting the author's own edits.
        $taken_over = R::findOne('post', ' slug = ? ', ['taken-over']);
        $this->assertNotNull($taken_over);
        $this->assertSame('abc123', (string) $taken_over->feeditem_uuid);
        $this->assertSame(1, (int) $taken_over->feed_locked);
    }

    public function testWithoutTheNetworkModuleARestoreDropsTheFeedProvenance(): void
    {
        \Lamb\Hooks\reset('db.schema');
        \Lamb\Hooks\reset('restore.post');
        ensure_schema();
        $archive = $this->buildArchive();
        // Frozen, as in production: a write naming an undeclared column throws.
        R::freeze(true);
        try {
            $this->importArchive($archive);
        } finally {
            R::freeze(false);
        }

        $this->assertSame(6, R::count('post'));
        $taken_over = R::findOne('post', ' slug = ? ', ['taken-over']);
        $this->assertNotNull($taken_over);
        $this->assertSame('https://example.test/post', $taken_over->source_url);
        $columns = array_column(R::getAll('PRAGMA table_info(post)'), 'name');
        $this->assertNotContains('feeditem_uuid', $columns);
        $this->assertNotContains('feed_locked', $columns);
    }

    /**
     * @group module-network
     */
    public function testAReplaceWithoutTheNetworkModuleLeavesTheFeedColumnsTheTableHas(): void
    {
        // A site that ran the feed reader and then removed it keeps the columns,
        // but only the module restores them (DECISIONS.md, 2026-11-29), so a
        // replace leaves what the row held.
        ensure_schema();
        $this->importArchive($this->buildArchive());
        $posts = $this->samplePosts();
        $posts[5]['module_fields'] = ['feed_locked' => false, 'feed_name' => null, 'feeditem_uuid' => null];
        $archive = $this->buildArchive($posts, name: 'cleared.zip');

        \Lamb\Hooks\reset('db.schema');
        \Lamb\Hooks\reset('restore.post');
        R::freeze(true);
        try {
            $this->importArchive($archive, true);
        } finally {
            R::freeze(false);
        }

        $taken_over = R::findOne('post', ' slug = ? ', ['taken-over']);
        $this->assertNotNull($taken_over);
        $this->assertSame('example', $taken_over->feed_name);
        $this->assertSame('abc123', $taken_over->feeditem_uuid);
        $this->assertSame(1, (int) $taken_over->feed_locked);
    }

    public function testReimportingTheSameArchiveChangesNothing(): void
    {
        $archive = $this->buildArchive();
        $this->importArchive($archive);
        $output = $this->importArchive($archive);

        $this->assertSame(6, R::count('post'));
        $this->assertStringContainsString('created=0 existed=6', $output);
    }

    public function testReplaceOverwritesLocalEditsAndRestoresTrashState(): void
    {
        $archive = $this->buildArchive();
        $this->importArchive($archive);

        $edited = R::findOne('post', ' slug = ? ', ['hello-world']);
        $edited->body = "---\ntitle: Hello World\nslug: hello-world\n---\n\nLocally edited.\n";
        R::store($edited);
        $untrashed = R::findOne('post', ' slug = ? ', ['regrets']);
        $untrashed->deleted = 0;
        $untrashed->deleted_at = null;
        R::store($untrashed);

        $output = $this->importArchive($archive, true);

        $this->assertStringContainsString('replaced=6', $output);
        $this->assertSame(6, R::count('post'));
        $this->assertSame(
            "---\ntitle: Hello World\nslug: hello-world\n---\n\nBody text.\n",
            R::load('post', $edited->id)->body
        );
        $this->assertSame(1, (int) R::load('post', $untrashed->id)->deleted);
        $this->assertSame('2026-07-20 08:00:00', R::load('post', $untrashed->id)->deleted_at);
    }

    public function testArchivesFromDifferentSitesDoNotCollide(): void
    {
        $posts = [$this->post()];
        $this->importArchive($this->buildArchive($posts, 'https://example.test', 'a.zip'));
        $this->importArchive($this->buildArchive($posts, 'https://other.test', 'b.zip'));

        $this->assertSame(2, R::count('post'));
    }

    public function testAnArchiveWithoutASiteUrlStillImportsAndDedupes(): void
    {
        $archive = $this->buildArchive([$this->post()], '', 'no-site.zip');
        $this->importArchive($archive);
        $this->importArchive($archive);

        $this->assertSame(1, R::count('post'));
    }

    public function testTwoArchivesWithoutASiteUrlDoNotCollide(): void
    {
        $posts = [$this->post()];
        $this->importArchive($this->buildArchive($posts, '', 'no-site-a.zip', '2026-07-29T10:00:00+00:00'));
        $this->importArchive($this->buildArchive($posts, '', 'no-site-b.zip', '2026-06-01T08:00:00+00:00'));

        $this->assertSame(2, R::count('post'));
    }

    public function testTheSiteUrlOverrideNamespacesTheImport(): void
    {
        $archive = $this->buildArchive([$this->post()], '', 'no-site.zip');
        $this->importArchive($archive);
        $this->importArchive($archive, false, 'https://restored.test');

        $this->assertSame(2, R::count('post'));
    }

    public function testASlugCollisionRewritesTheSlugWithoutRedatingThePost(): void
    {
        // finalize_slug() suffixes the slug and rewrites the body's front
        // matter, so save() stores a second time. The
        // manifest's dates must survive that store, not be re-stamped.
        $local = R::dispense('post');
        $local->slug = 'hello-world';
        $local->body = "---\nslug: hello-world\n---\n\nMine.\n";
        R::store($local);

        $this->importArchive($this->buildArchive([$this->post()], 'https://example.test', 'clash.zip'));

        $restored = R::findOne('post', ' import_uuid IS NOT NULL ');
        $this->assertNotNull($restored);
        $this->assertSame('hello-world-' . $restored->id, $restored->slug);
        $this->assertStringContainsString('slug: hello-world-' . $restored->id, (string) $restored->body);
        $this->assertSame('2026-07-14 09:30:00', $restored->created);
        $this->assertSame('2026-07-15 11:00:00', $restored->updated);
    }

    public function testAManifestPathWithNoArchiveEntryIsSkipped(): void
    {
        $manifest = $this->manifest([
            'posts' => [
                ['path' => 'posts/2026/07/gone.md', 'id' => 1, 'slug' => 'gone', 'created' => '2026-07-01 00:00:00'],
                ['path' => 'posts/../../evil.md', 'id' => 2],
                ['path' => 'posts/2026/07/blank.md', 'id' => 3],
            ],
        ]);
        $archive = $this->zip([
            'manifest.json'            => (string) json_encode($manifest),
            'posts/2026/07/blank.md'   => "   \n",
        ]);

        $output = $this->importArchive($archive);

        $this->assertSame(0, R::count('post'));
        $this->assertStringContainsString('1' . "\t" . 'missing file', $output);
        $this->assertStringContainsString('1' . "\t" . 'bad path', $output);
        $this->assertStringContainsString('1' . "\t" . 'empty body', $output);
    }

    public function testAnUnpackedDirectoryImportsLikeTheZip(): void
    {
        $zip = new ZipArchive();
        $zip->open($this->buildArchive());
        $zip->extractTo("$this->tmp_dir/unpacked");
        $zip->close();

        $this->importArchive("$this->tmp_dir/unpacked");

        $this->assertSame(6, R::count('post'));
        $this->assertSame('2026-07-14 09:30:00', R::findOne('post', ' slug = ? ', ['hello-world'])->created);
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, string> $entries In-archive asset path => bytes.
     * @return array{0: array{restored:int,skipped:int,rejected:int}, 1: string}
     */
    private function restoreAssets(array $entries, bool $dry_run = false): array
    {
        $manifest = $this->manifest(['assets' => array_keys($entries)]);
        [, $reader] = open_source($this->zip(
            ['manifest.json' => (string) json_encode($manifest)] + $entries,
            'assets-' . bin2hex(random_bytes(4)) . '.zip'
        ));
        $root = "$this->tmp_dir/assets_dest";

        return [restore_assets($manifest, $root, $reader, $dry_run), $root];
    }

    public function testRestoreAssetsWritesFilesUnderTheirDatedDirectory(): void
    {
        $bytes = $this->pngBytes();
        [$tally, $root] = $this->restoreAssets(['assets/2026/07/photo.png' => $bytes]);

        $this->assertSame(['restored' => 1, 'skipped' => 0, 'rejected' => 0], $tally);
        $this->assertSame($bytes, file_get_contents("$root/2026/07/photo.png"));
    }

    public function testRestoreAssetsRefusesAnExecutableExtension(): void
    {
        [$tally, $root] = $this->restoreAssets(['assets/2026/07/shell.php' => '<?php echo 1;']);

        $this->assertSame(1, $tally['rejected']);
        $this->assertFalse(is_file("$root/2026/07/shell.php"));
    }

    public function testRestoreAssetsRefusesContentThatDoesNotMatchItsExtension(): void
    {
        [$tally, $root] = $this->restoreAssets([
            'assets/2026/07/evil.png' => '<html><body><script>alert(1)</script></body></html>',
        ]);

        $this->assertSame(1, $tally['rejected']);
        $this->assertFalse(is_file("$root/2026/07/evil.png"));
        $this->assertSame([], glob("$root/2026/07/*") ?: []);
    }

    public function testRestoreAssetsRefusesAPathOutsideTheAssetLayout(): void
    {
        $manifest = $this->manifest(['assets' => ['assets/2026/07/../../x.php']]);
        [, $reader] = open_source($this->zip([
            'manifest.json' => (string) json_encode($manifest),
        ], 'traversal.zip'));
        $root = "$this->tmp_dir/assets_dest";

        $tally = restore_assets($manifest, $root, $reader, false);

        $this->assertSame(1, $tally['rejected']);
        $this->assertFalse(is_file("$this->tmp_dir/x.php"));
    }

    public function testRestoreAssetsNeverOverwritesAnExistingFile(): void
    {
        $root = "$this->tmp_dir/assets_dest";
        mkdir("$root/2026/07", 0777, true);
        file_put_contents("$root/2026/07/photo.png", 'keep me');

        [$tally] = $this->restoreAssets(['assets/2026/07/photo.png' => $this->pngBytes()]);

        $this->assertSame(1, $tally['skipped']);
        $this->assertSame('keep me', file_get_contents("$root/2026/07/photo.png"));
    }

    public function testRestoreAssetsSkipsAnAssetMissingFromTheArchive(): void
    {
        $manifest = $this->manifest(['assets' => ['assets/2026/07/gone.png']]);
        [, $reader] = open_source($this->zip([
            'manifest.json' => (string) json_encode($manifest),
        ], 'no-assets.zip'));

        $tally = restore_assets($manifest, "$this->tmp_dir/assets_dest", $reader, false);

        $this->assertSame(['restored' => 0, 'skipped' => 1, 'rejected' => 0], $tally);
    }

    /**
     * The tally is the only account an operator gets of a restore, so it has to
     * describe what reached disk. A failed rename left the bytes at the .part
     * name, where nothing serves them and nothing cleans them up, and still
     * counted as restored.
     */
    public function testRestoreAssetsDoesNotCountARestoreTheRenameFailed(): void
    {
        $root = "$this->tmp_dir/assets_dest";
        // A directory where the asset belongs: the staged write succeeds and the
        // rename onto it cannot.
        mkdir("$root/2026/07/photo.png", 0777, true);

        $manifest = $this->manifest(['assets' => ['assets/2026/07/photo.png']]);
        [, $reader] = open_source($this->zip([
            'manifest.json'             => (string) json_encode($manifest),
            'assets/2026/07/photo.png'  => $this->pngBytes(),
        ], 'rename-fails.zip'));

        // Silenced deliberately: rename() onto a directory raises E_WARNING, and
        // Codeception turns PHP errors into exceptions. The warning is the
        // condition under test, not a surprise.
        $tally = @restore_assets($manifest, $root, $reader, false);

        $this->assertSame(['restored' => 0, 'skipped' => 1, 'rejected' => 0], $tally);
        $this->assertFalse(is_file("$root/2026/07/photo.png"));
        $this->assertFileDoesNotExist("$root/2026/07/photo.png.part");
    }

    public function testRestoreAssetsWritesNothingOnADryRun(): void
    {
        [$tally, $root] = $this->restoreAssets(['assets/2026/07/photo.png' => $this->pngBytes()], true);

        $this->assertSame(1, $tally['restored']);
        $this->assertFalse(is_dir($root));
    }

    public function testRestoreAssetsRejectsMismatchedContentOnADryRunToo(): void
    {
        [$tally, $root] = $this->restoreAssets([
            'assets/2026/07/evil.jpg' => '<html><body><script>alert(1)</script></body></html>',
        ], true);

        $this->assertSame(['restored' => 0, 'skipped' => 0, 'rejected' => 1], $tally);
        $this->assertFalse(is_dir($root));
    }

    public function testTheDriverRefusesWithoutTheExperimentalFlag(): void
    {
        $archive = $this->buildArchive();

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'lamb', $archive, '--dry-run'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('experimental', $process->getErrorOutput());
    }

    public function testTheDriverRefusesAnArchiveItCannotRead(): void
    {
        // bin/lamb opens the source only after the experimental gate, so the
        // gate has to be open for the exit(1) here to be the unreadable-path
        // check rather than the refusal covered by the test above.
        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'lamb', "$this->tmp_dir/absent.zip", '--experimental'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringNotContainsString('experimental', $process->getErrorOutput());
    }

    public function testTheDriverRunsAnArchiveEndToEndViaTheRegisteredLambSource(): void
    {
        $archive = $this->buildArchive();

        $process = new Process(
            ['php', codecept_root_dir('bin/lamb'), 'import', 'lamb', $archive, '--dry-run', '--experimental'],
            codecept_root_dir(),
            ['LAMB_DATA_DIR' => "$this->tmp_dir/data"] + getenv(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('[dry-run] Done. created=6', $process->getOutput());
        $this->assertStringContainsString('Assets: restored=1', $process->getOutput());
    }

    public function testParseRestoreArgsReadsTheFlags(): void
    {
        $this->assertSame(
            ['backup.zip', true, true, 'https://example.test'],
            parse_restore_args([
                'lamb',
                'backup.zip',
                '--dry-run',
                '--replace',
                '--site-url=https://example.test',
            ])
        );
        $this->assertSame(['backup.zip', false, false, null], parse_restore_args(['x', 'backup.zip']));
        $this->assertSame([null, false, false, null], parse_restore_args(['x', '--help']));
    }
    public function testApplyManifestStateFlattensASeparatorInTheSlug(): void
    {
        // An archive from an older Lamb can carry a slug with a separator in
        // it; the router serves a post at one path segment, so restoring it
        // verbatim would put the post at a URL that 404s.
        $bean = R::dispense('post');
        apply_manifest_state($bean, ['slug' => 'archive/2024', 'created' => '2024-01-01 00:00:00']);

        $this->assertSame('archive-2024', $bean->slug);
    }

    /**
     * A manifest date is untrusted like the rest of the archive. Stored
     * verbatim, one that is not a date sorted above every real date, so
     * visible_clause() read the restored post as scheduled and it never
     * appeared in a listing.
     *
     * @dataProvider unusableManifestDateProvider
     */
    public function testApplyManifestStateFallsBackWhenTheManifestDateIsNotADate(mixed $created): void
    {
        $bean = R::dispense('post');
        $bean->created = '2024-01-01 00:00:00';

        apply_manifest_state($bean, ['created' => $created, 'updated' => $created]);

        $this->assertSame('2024-01-01 00:00:00', $bean->created, 'the settled date must survive');
        $this->assertSame('2024-01-01 00:00:00', $bean->updated);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableManifestDateProvider(): array
    {
        return [
            'unparseable text' => ['not a date'],
            'letters only'     => ['zzzz'],
            'trailing markup'  => ['2019-04-05T10:11:12+00:00 <script>'],
            'an array'         => [['2019-04-05']],
            'a boolean'        => [true],
            'empty string'     => [''],
        ];
    }

    public function testApplyManifestStateKeepsAUsableManifestDate(): void
    {
        $bean = R::dispense('post');
        $bean->created = '2024-01-01 00:00:00';

        apply_manifest_state($bean, [
            'created' => '2019-04-05 10:11:12',
            'updated' => '2020-01-02 03:04:05',
        ]);

        $this->assertSame('2019-04-05 10:11:12', $bean->created);
        $this->assertSame('2020-01-02 03:04:05', $bean->updated);
    }

    /**
     * purge_deleted_posts() hard-deletes a trashed post 30 days after its
     * deleted_at stamp, so a manifest value sorting below that cutoff purged
     * the post on the very next /_cron — destroying, during a restore, the data
     * the restore exists to recover. NULL is the safe answer: the purge already
     * backfills it for rows trashed before it tracked this.
     *
     * @dataProvider unusableDeletedAtProvider
     */
    public function testApplyManifestStateDropsADeletedAtItCannotJustify(mixed $deletedAt): void
    {
        $bean = R::dispense('post');

        apply_manifest_state($bean, [
            'created'    => '2026-08-20 09:00:00',
            'deleted'    => true,
            'deleted_at' => $deletedAt,
        ]);

        $this->assertNull($bean->deleted_at);
        $this->assertSame(1, $bean->deleted, 'the post is still trashed, only its stamp is dropped');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unusableDeletedAtProvider(): array
    {
        return [
            'unparseable text'    => ['not a date'],
            'sorts below any date' => ['!'],
            'a zero date'         => ['0000-00-00'],
            'before the post existed' => ['2019-01-01 00:00:00'],
            'an array'            => [['2026-08-20']],
        ];
    }

    public function testApplyManifestStateKeepsARealDeletedAt(): void
    {
        $bean = R::dispense('post');

        apply_manifest_state($bean, [
            'created'    => '2026-08-01 09:00:00',
            'deleted'    => true,
            'deleted_at' => '2026-08-19 12:00:00',
        ]);

        $this->assertSame('2026-08-19 12:00:00', $bean->deleted_at);
    }
}
