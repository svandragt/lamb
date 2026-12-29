<?php

namespace Lamb\Restore;

use BadMethodCallException;
use JsonException;
use Lamb\Post;
use Lamb\Response;
use PharData;
use PharFileInfo;
use RedBeanPHP\OODBBean;
use RuntimeException;
use UnexpectedValueException;
use ZipArchive;

use const Lamb\Export\EXPORT_FORMAT;

// The only archive format this importer reads. An archive naming anything else
// is refused rather than parsed on a guess: a future breaking format bump would
// otherwise be silently half-applied to a live database.
const SUPPORTED_FORMAT = EXPORT_FORMAT;

// Caps on what a single archive may contain, so a hostile (or corrupt) zip
// cannot exhaust the disk or the file table before anything is validated.
// Twenty thousand entries and two gigabytes are both far above a real Lamb
// export and far below "fills the volume".
const MAX_ENTRIES = 20000;
const MAX_UNCOMPRESSED_BYTES = 2147483648; // 2 GiB

/**
 * An archive entry that is present but cannot be read intact: a CRC mismatch or
 * a bad deflate stream. Distinct from an absent entry, which readers return as
 * null, so the restore can tell the user the file is there but damaged.
 */
class DamagedEntry extends RuntimeException
{
}

/**
 * Parses argv into [path, dry_run, replace, site_url].
 *
 * The path and the two flags every importer shares come from
 * {@see \Lamb\Import\parse_import_args}; only `--site-url=`, which no other
 * importer takes, is read here.
 *
 * @param array<int,string> $argv
 * @return array{0: ?string, 1: bool, 2: bool, 3: ?string}
 */
function parse_restore_args(array $argv): array
{
    [$path, $dry_run, $replace] = \Lamb\Import\parse_import_args($argv, ['--site-url=']);
    if ($path === null) {
        return [null, false, false, null];
    }

    $site_url = null;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--site-url=')) {
            $site_url = substr($arg, strlen('--site-url='));
        }
    }

    return [$path, $dry_run, $replace, $site_url];
}

/**
 * Opens a `.zip` archive or an already-unpacked directory for reading.
 *
 * Returns the entry names it contains plus a reader closure that resolves one
 * name to its bytes. The archive is never extracted: nothing downstream ever
 * sees an attacker-chosen path on the filesystem, so there is no zip-slip
 * surface to defend. Destination paths are built later from validated
 * `YYYY/MM/<name>` components instead.
 *
 * A zip is read with ext-zip when it is loaded, and with ext-phar's PharData
 * otherwise. $has_zip and $has_phar default to what this PHP has; tests pass
 * them to reach the branches the running PHP would not take.
 *
 * @param string    $path     A `.zip` archive or an unpacked export directory.
 * @param bool|null $has_zip  Whether ZipArchive may be used; null detects it.
 * @param bool|null $has_phar Whether PharData may be used; null detects it.
 * @return array{0: list<string>, 1: callable(string):?string}
 * @throws RuntimeException When the source cannot be read or exceeds the caps,
 *                          or a zip is given and this PHP has no reader for it.
 */
function open_source(string $path, ?bool $has_zip = null, ?bool $has_phar = null): array
{
    if (is_dir($path)) {
        return open_directory($path);
    }
    if (!is_file($path)) {
        throw new RuntimeException("Cannot read export archive: $path");
    }

    if ($has_zip ?? class_exists(ZipArchive::class)) {
        return open_zip_archive($path);
    }
    if ($has_phar ?? class_exists(PharData::class)) {
        return open_phar_archive($path);
    }

    throw new RuntimeException(
        "This PHP has neither the zip nor the phar extension, so it cannot read $path. "
        . 'Unzip the archive and pass the unpacked directory instead.'
    );
}

/**
 * Reads a zip with ext-zip.
 *
 * The reader returns null for an absent entry and throws {@see DamagedEntry}
 * for one that is present but damaged.
 *
 * @param string $path The `.zip` archive.
 * @return array{0: list<string>, 1: callable(string):?string}
 * @throws RuntimeException When the archive is unreadable or exceeds the caps.
 */
function open_zip_archive(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException("Not a readable zip archive: $path");
    }

    if ($zip->numFiles > MAX_ENTRIES) {
        $zip->close();
        throw new RuntimeException("Archive has more than " . MAX_ENTRIES . " entries: $path");
    }

    $names = [];
    $bytes = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false || str_ends_with((string) $stat['name'], '/')) {
            continue;
        }
        $names[] = (string) $stat['name'];
        $bytes += (int) $stat['size'];
    }
    if ($bytes > MAX_UNCOMPRESSED_BYTES) {
        $zip->close();
        throw new RuntimeException("Archive unpacks to more than " . MAX_UNCOMPRESSED_BYTES . " bytes: $path");
    }

    // $zip stays referenced by the closure, so the handle lives as long as the
    // reader does.
    /**
     * @param string $name The entry to read.
     * @return ?string The entry's bytes, or null when it is absent.
     * @throws DamagedEntry When the entry is present but cannot be read intact.
     */
    $reader = static function (string $name) use ($zip): ?string {
        // Stat first: a missing name costs no decompression.
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }

        // Silenced like the PharData reader: a damaged entry warns on newer
        // libzip, and the restore reports it as a skip instead.
        $contents = @$zip->getFromName($name);
        if ($contents === false) {
            throw new DamagedEntry("Damaged archive entry: $name");
        }

        // getFromName() does not verify the CRC, unlike PharData, so check it
        // here. Masked so a 32-bit PHP compares both as unsigned.
        if ((crc32($contents) & 0xFFFFFFFF) !== ($stat['crc'] & 0xFFFFFFFF)) {
            throw new DamagedEntry("Damaged archive entry: $name");
        }

        return $contents;
    };

    return [$names, $reader];
}

/**
 * Reads a zip with ext-phar, for a PHP without ext-zip.
 *
 * Same caps and the same no-extraction rule as {@see open_zip_archive}: PharData
 * only looks entries up inside the archive, it never writes one to disk.
 * PharData refuses a file name with no extension, which ZipArchive does not.
 * The reader returns null for an absent entry and throws {@see DamagedEntry}
 * for one that is present but damaged.
 *
 * @param string $path The `.zip` archive.
 * @return array{0: list<string>, 1: callable(string):?string}
 * @throws RuntimeException When the archive is unreadable or exceeds the caps.
 */
function open_phar_archive(string $path): array
{
    try {
        $phar = new PharData($path);
    } catch (UnexpectedValueException) {
        throw new RuntimeException("Not a readable zip archive: $path. Without ext-zip the file name also needs an extension, such as .zip.");
    }

    if (count($phar) > MAX_ENTRIES) {
        throw new RuntimeException("Archive has more than " . MAX_ENTRIES . " entries: $path");
    }

    $prefix = 'phar://' . $phar->getPath() . '/';
    $names = [];
    $bytes = 0;
    foreach (new \RecursiveIteratorIterator($phar) as $file) {
        if (!$file instanceof PharFileInfo || $file->isDir()) {
            continue;
        }
        $names[] = substr($file->getPathname(), strlen($prefix));
        $bytes += $file->getSize();
    }
    if ($bytes > MAX_UNCOMPRESSED_BYTES) {
        throw new RuntimeException("Archive unpacks to more than " . MAX_UNCOMPRESSED_BYTES . " bytes: $path");
    }

    /**
     * @param string $name The entry to read.
     * @return ?string The entry's bytes, or null when it is absent.
     * @throws DamagedEntry When the entry is present but cannot be read intact.
     */
    $reader = static function (string $name) use ($phar): ?string {
        if (!isset($phar[$name]) || $phar[$name]->isDir()) {
            return null;
        }

        // A damaged entry throws (a CRC mismatch) and raises a notice (a bad
        // deflate stream); the notice is silenced and the restore reports the
        // entry as damaged.
        try {
            return @$phar[$name]->getContent();
        } catch (BadMethodCallException | UnexpectedValueException $e) {
            throw new DamagedEntry("Damaged archive entry: $name", 0, $e);
        }
    };

    return [$names, $reader];
}

/**
 * The directory equivalent of {@see open_source}: a partially recovered backup
 * is often already unpacked, and unpacking is not the importer's business.
 *
 * @return array{0: list<string>, 1: callable(string):?string}
 * @throws RuntimeException When the tree exceeds the entry cap.
 */
function open_directory(string $root): array
{
    $names = [];
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file instanceof \SplFileInfo || !$file->isFile()) {
            continue;
        }
        $names[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        if (count($names) > MAX_ENTRIES) {
            throw new RuntimeException("Source has more than " . MAX_ENTRIES . " entries: $root");
        }
    }

    $reader = static function (string $name) use ($root): ?string {
        // Only names this function itself listed are ever asked for, but the
        // read still goes through safe_entry_path() so a manifest-supplied name
        // cannot walk out of the tree.
        if (safe_entry_path($name) === null) {
            return null;
        }
        $contents = @file_get_contents("$root/$name");

        return $contents === false ? null : $contents;
    };

    return [$names, $reader];
}

/**
 * Reads one entry's bytes, or null when it is absent or damaged.
 *
 * @param callable(string):?string $reader
 * @param string                   $name
 * @param bool                     $damaged Set to true when the entry is present
 *                                          but damaged, false otherwise.
 * @return ?string
 */
function read_entry(callable $reader, string $name, bool &$damaged = false): ?string
{
    $damaged = false;
    try {
        return $reader($name);
    } catch (DamagedEntry) {
        $damaged = true;

        return null;
    }
}

/**
 * Validates an in-archive entry name, returning it unchanged when it is one of
 * the three shapes an export contains, and null otherwise.
 *
 * This is the single gate for every name that comes out of an archive or a
 * manifest. Names are matched whole against the layout build_export_archive()
 * writes, so traversal, absolute paths, nested directories, dotfiles and
 * unexpected extensions are all refused by construction rather than by
 * spotting the dangerous cases.
 */
function safe_entry_path(string $name): ?string
{
    if ($name === 'manifest.json') {
        return $name;
    }

    $stem = '[A-Za-z0-9_-][A-Za-z0-9._-]*';
    // The D modifier: without it `$` also matches before a trailing newline, so
    // "assets/2026/07/photo.jpg\n" would pass a gate that exists to be exact.
    if (preg_match('#^posts/\d{4}/\d{2}/' . $stem . '\.md$#D', $name) === 1) {
        return $name;
    }
    if (preg_match('#^assets/\d{4}/\d{2}/' . $stem . '$#D', $name) === 1) {
        return $name;
    }

    return null;
}

/**
 * Reads and validates the archive's manifest.
 *
 * @param callable(string):?string $reader
 * @return array<string, mixed>
 * @throws RuntimeException When it is missing, damaged, unparseable, or a format this importer does not read.
 */
function read_manifest(callable $reader): array
{
    $damaged = false;
    $json = read_entry($reader, 'manifest.json', $damaged);
    if ($damaged) {
        throw new RuntimeException('manifest.json in the archive is damaged and cannot be read.');
    }
    if ($json === null) {
        throw new RuntimeException('Archive has no manifest.json — is this a Lamb export?');
    }

    try {
        $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('manifest.json is not valid JSON: ' . $e->getMessage());
    }
    if (!is_array($manifest)) {
        throw new RuntimeException('manifest.json is not a JSON object.');
    }

    $format = (string) ($manifest['format'] ?? '');
    if ($format !== SUPPORTED_FORMAT) {
        throw new RuntimeException("Unsupported export format '$format' (this importer reads " . SUPPORTED_FORMAT . ').');
    }

    /** @var array<string, mixed> $manifest */
    return $manifest;
}

/**
 * The identity a restored post's dedup uuid is namespaced by.
 *
 * Post ids are only unique within the site that issued them, so two archives
 * from different sites both carry an id 7. The origin keeps them apart.
 * ROOT_URL is not used: it is host-derived, so the same install reached on two
 * hostnames would mint two origins for one site.
 *
 * @param array<string, mixed> $manifest
 */
function origin_id(array $manifest, ?string $override): string
{
    $site = $manifest['site'] ?? [];
    $url = $override ?? (is_array($site) ? (string) ($site['url'] ?? '') : '');

    return rtrim(strtolower(trim($url)), '/');
}

/**
 * The origin to namespace by, with a stand-in for an archive that names no site.
 *
 * An empty origin is not an identity: every siteless archive would share one
 * namespace, so restoring a second one would count all of its posts as already
 * present and silently drop them. The manifest's own export stamp and counts
 * stand in — stable across a re-import of the same archive, different for two
 * different ones. Not a substitute for --site-url, which is what makes the
 * namespace match a later archive from the same site.
 *
 * @param array<string, mixed> $manifest
 */
function namespaced_origin(array $manifest, string $origin): string
{
    if ($origin !== '') {
        return $origin;
    }

    return 'archive:' . md5(serialize([$manifest['exported_at'] ?? '', $manifest['counts'] ?? []]));
}

/**
 * The dedup key stored on a restored post's import_uuid column.
 */
function restore_uuid(string $origin, int $id): string
{
    return md5('lamb-' . $origin . '#' . $id);
}

/**
 * Turns the manifest's post entries into the items run_import() walks.
 *
 * Each item carries the manifest's own fields, the body read out of the
 * archive (null when the entry is absent or damaged; `damaged` says which) and
 * the dedup uuid, namespaced by $origin — or, when that is empty, by
 * namespaced_origin()'s stand-in. `title` is the in-archive path: it is only
 * ever used for the progress line, and the path is what identifies a post to
 * someone watching a restore.
 *
 * The manifest is part of the untrusted archive, so a `path` it names is
 * validated before anything is read and cross-checked against what the archive
 * actually contains — a path the reader cannot resolve is reported as a missing
 * file rather than restored as an empty post.
 *
 * @param array<string, mixed>     $manifest
 * @param callable(string):?string $reader
 * @return list<array<string, mixed>>
 */
function manifest_items(array $manifest, callable $reader, string $origin): array
{
    $items = [];
    $posts = $manifest['posts'] ?? [];
    if (!is_array($posts)) {
        return [];
    }
    $site_url = \Lamb\Config\normalize_site_url(origin_id($manifest, null) ?: $origin);
    $origin = namespaced_origin($manifest, $origin);

    foreach ($posts as $post) {
        if (!is_array($post)) {
            continue;
        }
        // Before UUIDs, both feeds used the archive site's permalink, including the original status ID.
        if (!isset($post['uuid']) && $site_url !== null && (int) ($post['id'] ?? 0) > 0) {
            $post['uuid'] = Post\new_uuid();
            $post['legacy_feed_id'] = $site_url . \Lamb\post_path((string) ($post['slug'] ?? ''), (int) $post['id']);
        }
        $path = (string) ($post['path'] ?? '');
        $safe = safe_entry_path($path);
        $damaged = false;
        $body = $safe === null ? null : read_entry($reader, $safe, $damaged);
        // array_merge(), not `+`: the manifest is untrusted, so its own
        // `import_uuid` or `body` must never win over the computed ones.
        $items[] = array_merge($post, [
            'title'       => $path,
            'path'        => $path,
            'body'        => $body,
            'damaged'     => $damaged,
            'import_uuid' => restore_uuid($origin, (int) ($post['id'] ?? 0)),
        ]);
    }

    return $items;
}

/**
 * Explains why a manifest entry cannot be restored, or null when it can.
 *
 * @param array<string, mixed> $item
 */
function item_skip_reason(array $item): ?string
{
    if (safe_entry_path((string) ($item['path'] ?? '')) === null) {
        return 'bad path';
    }
    $body = $item['body'] ?? null;
    if ($body === null) {
        return ($item['damaged'] ?? false) ? 'damaged entry' : 'missing file';
    }
    if (trim((string) $body) === '') {
        return 'empty body';
    }

    return null;
}

/**
 * Restores one manifest entry as a post.
 *
 * The body goes through the ordinary post pipeline, so a restored post is
 * rendered, tagged and slugged exactly as one written today. The manifest state
 * is applied *after* populate_bean(), which stamps created/updated with now()
 * and can rewrite created from front matter — a restore that re-dates every
 * post to the moment it ran is not a restore.
 *
 * $bean is the row to overwrite under --replace; without it a new post is
 * created. No webmentions or WebSub pings: restored posts are not new
 * publications.
 *
 * @param array<string, mixed>     $item
 * @param callable(string,string):?string $_downloader Unused: an archive carries its own assets.
 */
function import_post(array $item, callable $_downloader, bool $dry_run = false, ?OODBBean $bean = null): OODBBean
{
    if ($dry_run) {
        return $bean ?? \RedBeanPHP\R::dispense('post');
    }

    $bean = Post\populate_bean((string) ($item['body'] ?? ''), $bean);
    apply_manifest_state($bean, $item);
    if (!$bean->id) {
        restore_identity($bean, $item);
    }
    Post\save($bean, ['finalize_slug' => true]);

    return $bean;
}

/** @param array<string, mixed> $item */
function restore_identity(OODBBean $bean, array $item): void
{
    $uuid = $item['uuid'] ?? null;
    if (!is_string($uuid) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid)) {
        return;
    }
    if (\RedBeanPHP\R::getCell('SELECT 1 FROM post WHERE uuid = ?', [$uuid])) {
        return;
    }
    $bean->uuid = $uuid;
    $legacy = $item['legacy_feed_id'] ?? null;
    if (!is_string($legacy) || preg_match('/[\x00-\x20\x7f]/', $legacy)) {
        return;
    }
    if (!\Lamb\Http\is_valid_http_url($legacy)) {
        return;
    }
    // The CLI cannot tell which host a local path will use until the site has a configured URL.
    $path = parse_url($legacy, PHP_URL_PATH);
    if (!\RedBeanPHP\R::getCell('SELECT 1 FROM post WHERE legacy_feed_id IN (?, ?)', [$legacy, $path])) {
        $bean->legacy_feed_id = $legacy;
    }
}

/**
 * Overwrites everything on the bean that the manifest describes.
 *
 * This is deliberately total rather than additive: a restore that leaves a post
 * published when the backup says it was trashed, or dated today when the backup
 * says 2019, has not restored anything. The manifest slug wins only when it is
 * non-empty — a slugless status post keeps the empty slug and its
 * /status/<id> permalink.
 *
 * Then `restore.post` lets each module write its own columns from the entry
 * (the fields its `export.post_fields` callback exported). A site without the
 * module leaves those columns as they are.
 *
 * Total does not mean unquestioning: the three date columns drive visibility
 * and the trash purge, so a value the manifest cannot justify is dropped rather
 * than written into a comparison it would break.
 *
 * @param array<string, mixed> $item
 */
function apply_manifest_state(OODBBean $bean, array $item): void
{
    // normalize_datetime() rather than the raw manifest value, the same way
    // Micropub's createCallback() reads an untrusted `published`. Stored
    // verbatim, a value that is not a date sorts above every real one, so
    // visible_clause() reads the restored post as scheduled and it never
    // appears in a listing; a non-string value was worse still, the (string)
    // cast warning and storing the literal "Array". Both now fall back to what
    // populate_bean() settled, exactly as an absent date already did.
    $created = \Lamb\normalize_datetime($item['created'] ?? null);
    $updated = \Lamb\normalize_datetime($item['updated'] ?? null);
    if ($created !== null) {
        $bean->created = $created;
    }
    $bean->updated = $updated ?? $bean->created;

    $slug = Post\sanitize_explicit_slug((string) ($item['slug'] ?? ''));
    if ($slug !== '') {
        // Sanitised like any explicit slug: an archive from an older Lamb can
        // carry one with a separator in it, which the router cannot serve.
        $bean->slug = $slug;
    }

    $bean->draft = empty($item['draft']) ? 0 : 1;
    $bean->deleted = empty($item['deleted']) ? 0 : 1;
    // deleted_at drives purge_deleted_posts(), which hard-deletes a trashed post
    // 30 days after this stamp. A value sorting below that cutoff — '0000-00-00'
    // from an older install, or anything that is not a date at all — purged the
    // post on the very next /_cron, destroying during a restore the data the
    // restore exists to recover. Nothing earlier than the post's own created
    // date can be a real deletion time either, so both fall back to NULL, which
    // the purge already backfills for rows trashed before it tracked this.
    $deleted_at = \Lamb\normalize_datetime($item['deleted_at'] ?? null);
    $bean->deleted_at = ($deleted_at !== null && $deleted_at >= (string) $bean->created)
        ? $deleted_at
        : null;
    $bean->source_url = $item['source_url'] ?? null;
    $bean->import_uuid = (string) ($item['import_uuid'] ?? '');

    // Not fired safely: a callback that throws stops the restore run before this
    // post is saved, as a failed save does, rather than saving it without the
    // module's state. Posts restored before it stay. $item is the untrusted manifest.
    \Lamb\Hooks\do_action('restore.post', $bean, $item);
}

/**
 * Writes the archive's assets back under $assets_root.
 *
 * The archive is the same trust boundary as an upload — it is a file the author
 * was handed, possibly by someone else — so every asset clears the same two
 * gates a browser upload does: the extension allowlist, and a content sniff of
 * the bytes themselves. Both run before anything is written, so a rejected
 * asset never exists at a servable path even briefly and --dry-run tallies
 * exactly what a real run would.
 *
 * Destination paths are assembled from the validated `YYYY/MM/<name>` tail, not
 * from the archive's own name, and an existing file is never overwritten: a
 * restore into a live site must not clobber a newer upload that happens to
 * share a filename.
 *
 * @param array<string, mixed>     $manifest
 * @param callable(string):?string $reader
 * @return array{restored:int,skipped:int,rejected:int}
 */
function restore_assets(array $manifest, string $assets_root, callable $reader, bool $dry_run): array
{
    $tally = ['restored' => 0, 'skipped' => 0, 'rejected' => 0];
    $assets = $manifest['assets'] ?? [];
    if (!is_array($assets)) {
        return $tally;
    }

    foreach ($assets as $entry) {
        $name = safe_entry_path((string) $entry);
        if ($name === null || !str_starts_with($name, 'assets/')) {
            $tally['rejected']++;
            continue;
        }
        $relative = substr($name, strlen('assets/'));
        $ext = Response\safe_upload_extension($relative);
        if ($ext === null) {
            $tally['rejected']++;
            continue;
        }

        $dest = "$assets_root/$relative";
        if (is_file($dest)) {
            $tally['skipped']++;
            continue;
        }
        $bytes = read_entry($reader, $name);
        if ($bytes === null) {
            $tally['skipped']++;
            continue;
        }
        // Sniffed in memory, before the dry-run branch, so --dry-run reports the
        // same tally the real run produces.
        if (!Response\upload_content_allowed(Response\sniff_bytes_content_type($bytes), $ext)) {
            $tally['rejected']++;
            continue;
        }
        if ($dry_run) {
            $tally['restored']++;
            continue;
        }

        $dir = dirname($dest);
        // 0755, not 0777: only the user running the import needs to write here.
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $tally['skipped']++;
            continue;
        }
        // Written beside the destination under a non-servable name and only
        // then renamed into place, so a half-written file is never servable.
        $staged = $dest . '.part';
        if (file_put_contents($staged, $bytes) === false) {
            $tally['skipped']++;
            continue;
        }
        // Checked: the tally is the only account an operator gets of a restore,
        // and a rename that failed leaves the bytes at the .part name, where
        // nothing serves them and nothing cleans them up. Counting that as
        // restored reports a recovery that did not happen.
        if (!rename($staged, $dest)) {
            @unlink($staged);
            $tally['skipped']++;
            continue;
        }
        $tally['restored']++;
    }

    return $tally;
}
