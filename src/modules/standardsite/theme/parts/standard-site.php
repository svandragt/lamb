<?php

use function Lamb\StandardSite\publishing_enabled;
use function Lamb\Theme\csrf_token;
use function Lamb\Theme\escape;

global $data;

$connection = $data['standardsite'] ?? [];
?>
<h1>Standard.site</h1>
<?php if (!empty($connection['did'])) : ?>
    <p>Connected to <?= escape((string) $connection['did']) ?>.</p>
    <?php if (!publishing_enabled()) : ?>
        <p>Publishing is off. Enable it in Settings to sync new posts.</p>
    <?php elseif (\Lamb\get_option('standardsite_sync_failed', false)->value) : ?>
        <p>The last sync failed. Lamb retries when cron runs. Reconnect if publishing access has expired.</p>
    <?php elseif (empty($connection['publication'])) : ?>
        <p>Lamb creates the publication on the next cron run.</p>
    <?php endif; ?>
<?php endif; ?>
<form method="post" action="/standard-site/account" class="settings-form">
    <label for="standardsite-handle">AT Protocol handle</label>
    <input id="standardsite-handle" name="handle" type="text"
           autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="your-handle.bsky.social" required>
    <input type="hidden" name="<?= HIDDEN_CSRF_NAME ?>" value="<?= escape(csrf_token()) ?>">
    <button><?= empty($connection['did']) ? 'Connect account' : 'Reconnect account' ?></button>
</form>
<p><a href="/settings">Back to Settings</a></p>
