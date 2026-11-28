<?php

/**
 * The feed reader: crawls the feeds in the `[feeds]` setting on each /_cron run
 * and turns their items into posts. The `[feeds]` and `feeds_draft` settings
 * still live in core config.
 */

namespace Lamb\Network;

foreach (['network', 'sources', 'json_feed', 'ingest', 'status'] as $file) {
    require_once __DIR__ . "/$file.php";
}

return static function (): void {
    register_hooks();
};
