<?php

namespace Lamb\StandardSite;

use Gimucco\Atproto\ClientConfig;
use Gimucco\Atproto\ClientMetadataBuilder;
use Gimucco\Atproto\OAuthClient;
use Gimucco\Atproto\Session;
use Gimucco\Atproto\SessionStoreInterface;
use Gimucco\Atproto\Storage\FileSessionStore;
use Gimucco\Atproto\Storage\InMemorySessionStore;
use Gimucco\Atproto\StoredSession;
use Nyholm\Psr7\Factory\Psr17Factory;

use function Lamb\Bootstrap\data_dir;
use function Lamb\Bootstrap\ensure_directory;
use function Lamb\Config\canonical_site_url;
use function Lamb\Http\request_string;
use function Lamb\Response\redirect_uri;
use function Lamb\Response\respond_404;
use function Lamb\Security\require_csrf;
use function Lamb\Security\require_login;
use function Lamb\Theme\escape;

const OAUTH_SCOPE = 'atproto repo:site.standard.publication repo:site.standard.document';

function oauth_config(bool $initialize = false): ?ClientConfig
{
    global $config;
    $site = canonical_site_url($config);
    if ($site === null || !str_starts_with($site, 'https://')) {
        return null;
    }

    $dir = data_dir() . '/standardsite';
    $file = $dir . '/client.pem';
    if ($initialize && !is_file($file)) {
        ensure_directory($dir, 0700);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('Could not generate Standard.site client key.');
        }
        $temporary = tempnam($dir, 'client-');
        if ($temporary === false) {
            throw new \RuntimeException('Could not create Standard.site client key file.');
        }
        try {
            if (file_put_contents($temporary, $pem) !== strlen($pem) || (!@link($temporary, $file) && !is_file($file))) {
                throw new \RuntimeException('Could not store Standard.site client key.');
            }
        } finally {
            unlink($temporary);
        }
    }
    $key = is_file($file) ? file_get_contents($file) : false;
    if ($key === false || $key === '') {
        return null;
    }

    return new ClientConfig(
        clientId: $site . '/standard-site/client-metadata.json',
        redirectUri: $site . '/standard-site/callback',
        scope: OAUTH_SCOPE,
        clientName: 'Lamb Standard.site',
        clientUri: $site,
        privateKey: $key,
    );
}

function session_store(ClientConfig $config): FileSessionStore
{
    $dir = data_dir() . '/standardsite/sessions';
    ensure_directory($dir, 0700);
    $key = $config->privateKey;
    if (!is_string($key)) {
        throw new \RuntimeException('Expected a PEM key for Standard.site session storage.');
    }
    return new FileSessionStore($dir, $key);
}

function oauth_client(ClientConfig $config, ?SessionStoreInterface $store = null): OAuthClient
{
    $factory = new Psr17Factory();
    return new OAuthClient(
        config: $config,
        sessionStore: $store ?? session_store($config),
        stateStore: new OwnerOAuthState(),
        httpClient: new GuardedOAuthHttpClient(),
        requestFactory: $factory,
        streamFactory: $factory,
    );
}

/**
 * @param array<int, string|false|null> $args
 * @return array<string, mixed>
 */
function respond_standard_site(array $args): array
{
    header('Cache-Control: no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $operation = $args[0] ?? null;
    if ($operation === 'client-metadata.json') {
        $config = oauth_config();
        if ($config === null || !in_array($method, ['GET', 'HEAD'], true)) {
            return respond_404();
        }
        header('Content-Type: application/json');
        echo json_encode(ClientMetadataBuilder::fromConfig($config), JSON_THROW_ON_ERROR);
        exit;
    }
    if ($operation === 'callback' && $method === 'GET') {
        confirm_callback();
    }

    require_login();
    if ($operation === 'callback' && $method === 'POST') {
        complete_connection();
    }
    if ($operation !== 'account') {
        return respond_404();
    }
    if ($method === 'POST') {
        require_csrf();
        begin_connection();
    }
    return ['title' => 'Standard.site', 'standardsite' => connection()];
}

function begin_connection(): never
{
    $handle = trim(request_string($_POST['handle'] ?? null) ?? '');
    try {
        $config = oauth_config(true);
        if ($config === null || $handle === '') {
            throw new \RuntimeException('A public HTTPS site URL and account handle are required.');
        }
        redirect_uri(oauth_client($config)->beginAuthorization($handle));
    } catch (\Throwable) {
        $_SESSION['flash'][] = 'Could not connect to AT Protocol. Check the handle and your HTTPS site URL.';
        redirect_uri('/standard-site/account');
    }
}

function confirm_callback(): never
{
    // The redirect from the authorization server cannot carry Lamb's Strict
    // session cookie. A same-origin form submission can use the owner's session.
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Connect to Standard.site</title>';
    echo '<form method="post" action="' . escape(ROOT_URL . '/standard-site/callback') . '">';
    foreach (['code', 'state', 'iss'] as $field) {
        $value = request_string($_GET[$field] ?? null) ?? '';
        echo '<input type="hidden" name="' . $field . '" value="' . escape($value) . '">';
    }
    echo '<p>Finish connecting your AT Protocol account to Lamb.</p><button>Finish connecting</button></form></html>';
    exit;
}

function complete_connection(): never
{
    try {
        $config = oauth_config();
        if ($config === null) {
            throw new \RuntimeException('The Standard.site client is not configured.');
        }
        $lock = acquire_session_lock();
        if (!is_resource($lock)) {
            throw new \RuntimeException('AT Protocol sync is in progress.');
        }
        // The SDK saves the token exchange result before returning it for validation.
        $pending = new InMemorySessionStore();
        $client = oauth_client($config, $pending);
        $session = $client->completeAuthorization(
            request_string($_POST['code'] ?? null) ?? '',
            request_string($_POST['state'] ?? null) ?? '',
            request_string($_POST['iss'] ?? null) ?? '',
        );
        $connection = connection();
        if (isset($connection['did']) && $connection['did'] !== $session->did) {
            $client->revokeSession($session);
            throw new \RuntimeException('Reconnect using the original AT Protocol account.');
        }
        $candidate = $pending->findByDid($session->did);
        if ($candidate === null) {
            throw new \RuntimeException('The OAuth session is unavailable.');
        }
        persist_granted_session($candidate, session_store($config));
        save_connection($connection + ['did' => $session->did, 'key' => record_key()]);
        $_SESSION['flash'][] = 'AT Protocol account connected. Enable publishing in Settings.';
    } catch (\Throwable) {
        $_SESSION['flash'][] = 'Could not connect. Try again with the original account and grant publishing access.';
    }
    redirect_uri('/standard-site/account');
}

function persist_granted_session(StoredSession $candidate, SessionStoreInterface $store): void
{
    if (array_diff(explode(' ', OAUTH_SCOPE), explode(' ', $candidate->scope)) !== []) {
        throw new \RuntimeException('The account did not grant document and publication access.');
    }
    $store->save($candidate);
}

/** @return resource|false|null */
function acquire_session_lock()
{
    return \Lamb\Cron\acquire_cron_lock(data_dir() . '/standardsite/session.lock');
}

/** @param array<string, mixed>|null $record */
function write_record(Session $session, string $collection, string $key, ?array $record): void
{
    $method = $record === null ? 'deleteRecord' : 'putRecord';
    $body = ['repo' => $session->did, 'collection' => $collection, 'rkey' => $key];
    if ($record !== null) {
        $body['record'] = $record;
    }

    $url = rtrim($session->pdsUrl, '/') . '/xrpc/com.atproto.repo.' . $method;
    $response = $session->authenticatedRequest('POST', $url, $body);
    if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
        throw new \RuntimeException('AT Protocol record write failed.');
    }
}
