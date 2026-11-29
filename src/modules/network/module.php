<?php

/**
 * The feed reader: crawls the feeds in the `[feeds]` setting on each /_cron run
 * and turns their items into posts. It declares the `[feeds]` and `feeds_draft`
 * settings (add_settings_fields()).
 */

namespace Lamb\Network;

require_once __DIR__ . '/network.php';
require_once __DIR__ . '/sources.php';
require_once __DIR__ . '/json_feed.php';
require_once __DIR__ . '/ingest.php';
require_once __DIR__ . '/status.php';

return static function (): void {
    register_hooks();
};
