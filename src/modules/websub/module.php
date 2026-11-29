<?php

/**
 * WebSub: pings the configured hubs when a post is published and advertises
 * them in the Atom and JSON feeds. It declares the `websub_hubs` setting
 * (settings_fields()).
 */

namespace Lamb\Websub;

use Lamb\Hooks;

require_once __DIR__ . '/websub.php';

return static function (): void {
    Hooks\add_unique('settings.fields', __NAMESPACE__ . '\\settings_fields');
    Hooks\add_action('post.published', __NAMESPACE__ . '\\ping_for_post');
    Hooks\add_filter(
        'feed.hubs',
        /**
         * @param list<string>         $hubs
         * @param array<string, mixed> $config
         * @return list<string>
         */
        static fn(array $hubs, array $config): array => [...$hubs, ...hub_urls($config)]
    );
    Hooks\add_action('cron.run', static function (callable $output): void {
        // Always run the ping step: it advances the watermark even with no hub.
        $output(scheduled_ping_line(ping_scheduled_publishes(), hub_urls()));
    });
};
