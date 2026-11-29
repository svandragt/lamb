<?php

/**
 * Webmention: receives and verifies webmentions at /webmention and shows them
 * to the logged-in author, and sends webmentions for published posts from
 * /_cron. Its tables and the post's `webmentions_pending` column come with it.
 */

namespace Lamb\Webmention;

require_once __DIR__ . '/webmention.php';

return static function (): void {
    register_hooks();
};
