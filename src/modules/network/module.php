<?php

/**
 * The feed reader: crawls the feeds in the `[feeds]` setting on each /_cron run
 * and turns their items into posts. Its `feedstatus` table and the post's
 * `feed_name` and `feeditem_uuid` columns come with it, as do the `[feeds]` and
 * `feeds_draft` settings (add_settings_fields()), and what a feed item means to
 * the rest of Lamb: its "Via" line, no notifications, the edit lock (README.md).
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
