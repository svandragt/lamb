<?php

namespace Lamb\StandardSite;

use RedBeanPHP\OODBBean;
use RedBeanPHP\R;

use function Lamb\get_option;
use function Lamb\is_deleted;
use function Lamb\is_notifiable;
use function Lamb\is_publicly_visible;
use function Lamb\is_scheduled;
use function Lamb\now;
use function Lamb\permalink_path;
use function Lamb\set_option;

const PUBLICATION = 'site.standard.publication';
const DOCUMENT = 'site.standard.document';
const CONNECTION_OPTION = 'standardsite_connection';
const SYNC_BATCH_SIZE = 10;
const REMOTE_WRITE_PENDING = 2;

/**
 * @param array<string, mixed> $fields
 * @return array<string, mixed>
 */
function settings_fields(array $fields): array
{
    $fields['standardsite_enabled'] = [
        'type' => \Lamb\Config\SETTING_CHECKBOX,
        'label' => 'Publish new posts to Standard.site',
        'group' => 'Standard.site',
        'help' => '<a href="/standard-site/account">Connect your AT Protocol account and check sync status</a>.',
        'ini' => 'standardsite_enabled = false',
    ];
    return $fields;
}

function record_key(): string
{
    $alphabet = '234567abcdefghijklmnopqrstuvwxyz';
    $value = ((int) (microtime(true) * 1_000_000) << 10) | random_int(0, 1023);
    $key = '';
    for ($digit = 0; $digit < 13; $digit++) {
        $key = $alphabet[$value & 31] . $key;
        $value >>= 5;
    }
    return $key;
}

/** @param array<string, mixed> $context */
function queue_save(OODBBean $post, array $context, bool $enabled): void
{
    if (!empty($post->standardsite_key)) {
        mark_pending((string) $post->standardsite_key);
        return;
    }

    if ($enabled && empty($post->id) && !empty($context['notify'])) {
        $key = record_key();
        $job = R::dispense('standardsitejob');
        $job->record_key = $key;
        $job->revision = 1;
        R::store($job);
        $post->standardsite_key = $key;
    }
}

function queue_visibility_change(int $id): void
{
    $key = R::getCell('SELECT standardsite_key FROM post WHERE id = ?', [$id]);
    if (is_string($key) && $key !== '') {
        mark_pending($key);
    }
}

function mark_pending(string $key): void
{
    R::exec('UPDATE standardsitejob SET revision = revision + 1 WHERE record_key = ?', [$key]);
}

/** @return array<string, mixed> */
function connection(): array
{
    $value = json_decode((string) get_option(CONNECTION_OPTION, '')->value, true);
    return is_array($value) ? $value : [];
}

/** @param array<string, mixed> $connection */
function save_connection(array $connection): void
{
    set_option(get_option(CONNECTION_OPTION, ''), json_encode($connection, JSON_THROW_ON_ERROR));
}

/** @param array<string, mixed> $connection */
function publication_uri(array $connection): ?string
{
    if (empty($connection['publication']) || empty($connection['did']) || empty($connection['key'])) {
        return null;
    }
    return 'at://' . $connection['did'] . '/' . PUBLICATION . '/' . $connection['key'];
}

/** @return array<string, mixed> */
function publication_record(string $url, string $title): array
{
    return [
        '$type' => PUBLICATION,
        'url' => rtrim($url, '/'),
        'name' => clip($title, 500, 5000),
        'preferences' => ['showInDiscover' => true],
    ];
}

/** @return array<string, string> */
function document_record(OODBBean $post, string $publication): array
{
    $description = trim((string) $post->description);
    $title = trim((string) $post->title);
    $title = $title !== '' ? $title : $description;
    $record = [
        '$type' => DOCUMENT,
        'site' => $publication,
        'path' => permalink_path($post),
        'title' => clip($title !== '' ? $title : 'Untitled', 500, 5000),
        'publishedAt' => (new \DateTimeImmutable((string) $post->created))->format(DATE_ATOM),
    ];
    if ($description !== '') {
        $record['description'] = clip($description, 3000, 30000);
    }
    if (!empty($post->updated) && $post->updated > $post->created) {
        $record['updatedAt'] = (new \DateTimeImmutable((string) $post->updated))->format(DATE_ATOM);
    }
    return $record;
}

function clip(string $text, int $graphemes, int $bytes): string
{
    $prefix = mb_strcut($text, 0, $bytes, 'UTF-8');
    preg_match('/^(?:\X){0,' . $graphemes . '}/u', $prefix, $matches);
    return $matches[0] ?? '';
}

/**
 * @param array<string, mixed> $connection
 * @param array<string, mixed> $publication
 * @param callable(string, string, ?array<string, mixed>): void $write
 */
function sync(array $connection, array $publication, callable $write): void
{
    if (($connection['publication'] ?? null) !== $publication) {
        $write(PUBLICATION, (string) $connection['key'], $publication);
        $connection['publication'] = $publication;
        \Lamb\with_write_transaction(static function () use ($connection): void {
            save_connection($connection);
            \Lamb\Response\bump_content_timestamp();
        });
    }
    $uri = publication_uri($connection);
    if ($uri === null) {
        return;
    }

    $rows = R::getAll('SELECT job.*, post.id AS post_id FROM standardsitejob job
        LEFT JOIN post ON post.standardsite_key = job.record_key
        WHERE post.id IS NULL OR (job.revision > COALESCE(job.synced, 0)
            AND (post.created <= ? OR post.draft = 1 OR post.deleted = 1 OR job.present > 0))
        ORDER BY COALESCE(job.attempted, 0), job.id LIMIT ' . SYNC_BATCH_SIZE, [now()]);
    foreach ($rows as $row) {
        $jobId = (int) $row['id'];
        $key = (string) $row['record_key'];
        R::exec('UPDATE standardsitejob SET attempted = ? WHERE id = ?', [time(), $jobId]);
        $post = R::load('post', (int) $row['post_id']);
        $mayExistRemotely = !empty($row['present']);
        if (empty($post->id)) {
            if ($mayExistRemotely) {
                $write(DOCUMENT, $key, null);
            }
            R::exec('DELETE FROM standardsitejob WHERE id = ?', [$jobId]);
            continue;
        }

        $notifiable = is_notifiable($post);
        $public = $notifiable && is_publicly_visible($post);
        $scheduled = $notifiable && !is_deleted($post) && is_scheduled($post);
        if ($public) {
            // A lost reply can leave a record on the PDS before its local verification link exists.
            R::exec(
                'UPDATE standardsitejob SET present = ? WHERE id = ? AND COALESCE(present, 0) = 0',
                [REMOTE_WRITE_PENDING, $jobId]
            );
        }
        if ($public || $mayExistRemotely) {
            $write(DOCUMENT, $key, $public ? document_record($post, $uri) : null);
        }

        $revision = (int) ($scheduled ? $row['synced'] : $row['revision']);
        \Lamb\with_write_transaction(static function () use ($jobId, $revision, $public): void {
            R::exec('UPDATE standardsitejob SET synced = ?, present = ? WHERE id = ?', [$revision, (int) $public, $jobId]);
            \Lamb\Response\bump_content_timestamp();
        });
    }
}

/** @param array<string, mixed> $connection */
function document_uri(OODBBean $post, array $connection): ?string
{
    if (publication_uri($connection) === null || empty($post->standardsite_key)) {
        return null;
    }
    if (!is_publicly_visible($post) || !is_notifiable($post)) {
        return null;
    }
    $present = R::getCell('SELECT present FROM standardsitejob WHERE record_key = ?', [$post->standardsite_key]);
    if ((int) $present !== 1) {
        return null;
    }
    return 'at://' . $connection['did'] . '/' . DOCUMENT . '/' . $post->standardsite_key;
}

/**
 * @param array<string, mixed> $connection
 * @return array{body: string, type: string, modified: int}|null
 */
function verification_document(string $path, array $connection): ?array
{
    $uri = publication_uri($connection);
    $originPath = parse_url((string) ($connection['publication']['url'] ?? ''), PHP_URL_PATH);
    $expected = '/.well-known/' . PUBLICATION . rtrim((string) $originPath, '/');
    return $uri !== null && $path === $expected
        ? ['body' => $uri, 'type' => 'text/plain; charset=utf-8', 'modified' => 0]
        : null;
}
