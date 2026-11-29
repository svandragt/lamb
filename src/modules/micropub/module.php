<?php

/**
 * Micropub: the /micropub and /micropub-media endpoints (create, update,
 * delete and media uploads from Micropub clients), their discovery links and
 * the IndieAuth endpoints they rely on. It declares the IndieAuth and
 * `[syndicate_to]` settings (indieauth.php) and renders the "Also on" links of
 * posts that record `syndicated-to` targets (syndication.php). The endpoint
 * code loads only on a Micropub request.
 */

namespace Lamb\Micropub;

use Lamb\Hooks;
use Lamb\Route;

require_once __DIR__ . '/indieauth.php';
require_once __DIR__ . '/syndication.php';

return static function (): void {
    Hooks\add_unique('settings.fields', __NAMESPACE__ . '\\settings_fields', SETTINGS_PRIORITY);
    Hooks\add_action('routes.register', static function (bool|string $action): void {
        if ($action === 'micropub' || $action === 'micropub-media') {
            require_once __DIR__ . '/micropub.php';
        }
        Route\register_route('micropub', __NAMESPACE__ . '\\respond_micropub');
        Route\register_route('micropub-media', __NAMESPACE__ . '\\respond_micropub_media');
    });
    Hooks\add_filter('http.link_headers', __NAMESPACE__ . '\\add_link_headers');
    Hooks\add_action('theme.head', __NAMESPACE__ . '\\the_discovery_links');
    Hooks\add_filter('theme.indieauth_metadata', __NAMESPACE__ . '\\indieauth_metadata_link');
    Hooks\add_filter('theme.syndication_links', __NAMESPACE__ . '\\syndication_links');
};
