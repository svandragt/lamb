<?php

declare(strict_types=1);

// ROOT_URL is a constant, so the first definition wins for the whole process.
// Defining it once here keeps its value independent of which test runs first.
define('ROOT_URL', 'http://localhost');

// index.php defines IS_HTTPS once per request. A plain-HTTP request keeps cookies without Secure.
define('IS_HTTPS', false);

// index.php defines THEME_DIR for every request, and respond_settings() reads it.
define('THEME_DIR', dirname(__DIR__, 2) . '/src/themes/base/');

// Modules are not autoloaded: index.php loads them per request. Load their code
// (not their hook registrations) so module functions are callable from tests.
foreach (glob(dirname(__DIR__, 2) . '/src/modules/*/*.php') ?: [] as $module_file) {
    if (basename($module_file) !== 'module.php') {
        require_once $module_file;
    }
}

/**
 * Whether src/modules/<name>/ exists. The without-module CI job deletes one
 * module's directory; code that wires a module in a test checks this, not
 * function_exists(), so a present module whose callback was renamed still
 * fails loudly instead of being skipped.
 *
 * @param string $name The module's directory name.
 * @return bool
 */
function module_present(string $name): bool
{
    return is_dir(dirname(__DIR__, 2) . '/src/modules/' . $name);
}

/**
 * Registers the modules' `settings.fields` callbacks, as their module.php files
 * do, so config reads and the /settings form see the settings a real request
 * sees. The RestoreGlobals extension calls it before every test; a test that
 * needs a module's settings gone resets the hook itself.
 */
function register_module_settings(): void
{
    // The same strings module.php registers, so add_unique() never doubles one.
    if (module_present('network')) {
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\Network\add_settings_fields');
    }
    if (module_present('standardsite')) {
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\StandardSite\settings_fields');
    }
    if (module_present('websub')) {
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\Websub\settings_fields');
    }
    if (module_present('micropub')) {
        \Lamb\Hooks\add_unique('settings.fields', 'Lamb\Micropub\settings_fields', \Lamb\Micropub\SETTINGS_PRIORITY);
    }
}

/**
 * Registers the Webmention callbacks that run inside the post save, trash and
 * restore transactions (`post.saving`, `post.trashing`, `post.restoring`), as
 * Webmention\register_hooks() does, without the rest of the module's wiring.
 */
function register_webmention_write_hooks(): void
{
    if (!module_present('webmention')) {
        return;
    }
    \Lamb\Hooks\add_unique('post.saving', '\Lamb\Webmention\mark_pending');
    \Lamb\Hooks\add_unique('post.trashing', '\Lamb\Webmention\enqueue_deletion_resends');
    \Lamb\Hooks\add_unique('post.restoring', '\Lamb\Webmention\reconcile_resends_on_restore');
}

/**
 * Registers the feed reader's post hooks (`post.attribution`, `post.notifiable`,
 * `post.notifiable_sql`, `post.saving`), as Network\register_hooks() does,
 * without its cron, settings and schema wiring.
 */
function register_network_post_hooks(): void
{
    if (!module_present('network')) {
        return;
    }
    \Lamb\Hooks\add_unique('post.attribution', 'Lamb\Network\attribution');
    \Lamb\Hooks\add_unique('post.notifiable', 'Lamb\Network\notifiable');
    \Lamb\Hooks\add_unique('post.notifiable_sql', 'Lamb\Network\notifiable_sql');
    \Lamb\Hooks\add_unique('post.saving', 'Lamb\Network\lock_on_author_edit');
}

/**
 * A copy of the hook registry, for a test to restore in tearDown().
 *
 * @return array<string, array<int, list<callable>>>
 */
function hooks_snapshot(): array
{
    return \Lamb\Hooks\registry();
}

/**
 * Puts back a registry copied by hooks_snapshot().
 *
 * @param array<string, array<int, list<callable>>> $snapshot
 */
function hooks_restore(array $snapshot): void
{
    $registry = &\Lamb\Hooks\registry();
    $registry = $snapshot;
}
