<?php

/**
 * The "Also on: …" links under a post that records `syndicated-to` targets,
 * labelled from the module's `[syndicate_to]` setting. Loaded on every
 * request, unlike micropub.php.
 */

namespace Lamb\Micropub;

use RedBeanPHP\OODBBean;

use function Lamb\Http\is_valid_http_url;
use function Lamb\Theme\escape;

/**
 * The `theme.syndication_links` callback: "Also on: <a u-syndication>" links
 * for the post's `syndicated_to` targets, appended to $html.
 *
 * A target named in `[syndicate_to]` shows that name, any other its host.
 *
 * @param string   $html The links other callbacks returned, usually ''.
 * @param OODBBean $bean The post bean.
 * @return string $html, followed by the links when the post records any.
 */
function syndication_links(string $html, OODBBean $bean): string
{
    $raw = (string) ($bean->syndicated_to ?? '');
    if ($raw === '') {
        return $html;
    }
    global $config;
    // A config read without this module's settings schema leaves a stored `syndicate_to = x` a string.
    $targets = is_array($config['syndicate_to'] ?? null) ? $config['syndicate_to'] : [];
    $links = [];
    foreach (preg_split('/\s+/', trim($raw)) ?: [] as $uid) {
        // escape() doesn't cover URL schemes, and syndicated_to can be set by a
        // Micropub client holding just `create` scope. See theme/README.md
        // ("Escaping is per-context").
        if ($uid === '' || !is_valid_http_url($uid)) {
            continue;
        }
        $name = $targets[$uid] ?? (parse_url($uid, PHP_URL_HOST) ?: $uid);
        $links[] = '<a class="u-syndication" href="' . escape($uid) . '" rel="syndication">'
            . escape((string) $name) . '</a>';
    }
    if (empty($links)) {
        return $html;
    }
    return $html . '<small>Also on: ' . implode(', ', $links) . '</small>';
}
