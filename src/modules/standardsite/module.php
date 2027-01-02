<?php

namespace Lamb\StandardSite;

use Lamb\Hooks;
use RedBeanPHP\OODBBean;

require_once __DIR__ . '/publishing.php';
require_once __DIR__ . '/GuardedOAuthHttpClient.php';
require_once __DIR__ . '/OwnerOAuthState.php';
require_once __DIR__ . '/oauth.php';

return static function (): void {
    Hooks\add_filter('db.schema', static function (array $schema): array {
        $schema['post']['standardsite_key'] = 'TEXT';
        $schema['standardsitejob'] = [
            'record_key' => 'TEXT',
            'revision' => 'INTEGER',
            'synced' => 'INTEGER',
            'present' => 'INTEGER',
            'attempted' => 'INTEGER',
        ];
        return $schema;
    });
    Hooks\add_filter('db.post_indexes', static fn(array $indexes): array => ['idx_post_standardsite_key' => 'standardsite_key']);
    Hooks\add_unique('settings.fields', __NAMESPACE__ . '\\settings_fields');
    Hooks\add_action('routes.register', static function (mixed $action, mixed $lookup): void {
        // The root path remains available to posts and redirects from older installs.
        if ($action === 'standard-site' && in_array($lookup, ['account', 'client-metadata.json', 'callback'], true)) {
            \Lamb\Route\register_route($action, __NAMESPACE__ . '\\respond_standard_site', $lookup);
        }
    });
    Hooks\add_filter('theme.part_dirs', static function (array $dirs): array {
        $dirs[] = __DIR__ . '/theme';
        return $dirs;
    });

    Hooks\add_action('post.saving', static function (OODBBean $post, array $context): void {
        $enabled = empty($post->id) && publishing_enabled() && !empty(connection()['did']);
        queue_save($post, $context, $enabled);
    });
    Hooks\add_action('post.trashing', __NAMESPACE__ . '\\queue_visibility_change');
    Hooks\add_action('post.restoring', __NAMESPACE__ . '\\queue_visibility_change');
    Hooks\add_action('cron.run', __NAMESPACE__ . '\\sync_on_cron');
    Hooks\add_action('theme.head', __NAMESPACE__ . '\\render_verification_links');
    Hooks\add_filter('http.well_known_document', static function (?array $document, string $path): ?array {
        if ($document !== null || !str_starts_with($path, '/.well-known/' . PUBLICATION)) {
            return $document;
        }
        return verification_document($path, connection());
    });
};

function publishing_enabled(): bool
{
    global $config;
    return filter_var($config['standardsite_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
}

function sync_on_cron(callable $output): void
{
    global $config;
    if (!publishing_enabled()) {
        return;
    }
    $connection = connection();
    if (empty($connection['did'])) {
        return;
    }

    $status = \Lamb\get_option('standardsite_sync_failed', false);
    try {
        $client = oauth_config();
        $lock = acquire_session_lock();
        if ($lock === null) {
            return;
        }
        if ($lock === false) {
            throw new \RuntimeException('Standard.site session could not be locked.');
        }
        $session = $client === null ? null : oauth_client($client)->restoreSession((string) $connection['did']);
        if ($session === null) {
            throw new \RuntimeException('AT Protocol session is unavailable.');
        }
        sync(
            $connection,
            publication_record(ROOT_URL, (string) $config['site_title']),
            static fn(string $collection, string $key, ?array $record) => write_record($session, $collection, $key, $record)
        );
        if ($status->value) {
            \Lamb\set_option($status, false);
        }
    } catch (\Throwable) {
        if (!$status->value) {
            \Lamb\set_option($status, true);
        }
        $output('Standard.site sync failed.' . PHP_EOL);
    }
}

function render_verification_links(): void
{
    global $data, $template;
    if (!in_array($template, ['home', 'status'], true)) {
        return;
    }
    $connection = connection();
    $publication = publication_uri($connection);
    if ($publication === null) {
        return;
    }
    if ($template === 'home' && \Lamb\Http\requested_path() === '') {
        echo '<link rel="' . PUBLICATION . '" href="' . \Lamb\Theme\escape($publication) . '">' . PHP_EOL;
    }
    $post = $template === 'home' ? ($data['home_post'] ?? null) : ($data['posts'][0] ?? null);
    if (!$post instanceof OODBBean) {
        return;
    }
    $canonicalPath = trim((string) parse_url(\Lamb\permalink($post), PHP_URL_PATH), '/');
    if (\Lamb\Http\requested_path() !== $canonicalPath) {
        return;
    }
    $uri = document_uri($post, $connection);
    if ($uri !== null) {
        echo '<link rel="' . DOCUMENT . '" href="' . \Lamb\Theme\escape($uri) . '">' . PHP_EOL;
    }
}
