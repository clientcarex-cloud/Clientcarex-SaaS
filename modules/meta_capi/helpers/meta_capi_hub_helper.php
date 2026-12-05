<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Meta Conversions — "Connect with Facebook" hub.
 *
 * One Meta app (owned by the platform, ClientCareX) serves every tenant:
 *
 *   - The app credentials are saved ONCE, on the master instance, and tenants
 *     read them from the master options table. A tenant admin never sees them.
 *   - Meta only allows a fixed list of OAuth redirect URIs and ONE webhook URL
 *     per app, so both point at the master ({master}/meta_capi/hub/…). The
 *     master hands each OAuth code back to the tenant that started the login,
 *     and forwards each new-lead webhook to the tenant(s) that connected that
 *     Facebook Page. Tenant code never runs inside a master request: every
 *     tenant fetches and saves its own leads in its own normal request, so all
 *     lead hooks (SHRA, Meta events, notifications) fire as usual.
 *   - Master ↔ tenant messages are signed with a key derived from the app
 *     secret (HMAC-SHA256 + timestamp), so nobody else can inject leads or
 *     register a Page.
 *
 * Without perfex_saas (a plain install) the instance is its own master.
 */

function meta_capi_is_master()
{
    return !function_exists('perfex_saas_is_tenant') || !perfex_saas_is_tenant();
}

function meta_capi_hub_option_keys()
{
    return ['meta_capi_hub_app_id', 'meta_capi_hub_app_secret', 'meta_capi_hub_config_id', 'meta_capi_hub_verify_token', 'meta_capi_hub_base'];
}

/** App credentials + master base URL; secret decrypted. Cached per request. */
function meta_capi_hub_config($fresh = false)
{
    static $cfg = null;
    if ($cfg !== null && !$fresh) {
        return $cfg;
    }

    $keys = meta_capi_hub_option_keys();
    $raw  = [];

    if (meta_capi_is_master()) {
        foreach ($keys as $key) {
            $raw[$key] = $fresh ? meta_capi_opt_fresh($key) : (string) get_option($key);
        }
    } elseif (function_exists('perfex_saas_get_options')) {
        try {
            $raw = (array) perfex_saas_get_options($keys);
        } catch (Throwable $e) {
            log_message('error', 'Meta CAPI hub: cannot read master options: ' . $e->getMessage());
        }
    }

    $base = trim((string) ($raw['meta_capi_hub_base'] ?? ''));
    if ($base === '' && meta_capi_is_master()) {
        $base = base_url();
    }

    $cfg = [
        'app_id'       => trim((string) ($raw['meta_capi_hub_app_id'] ?? '')),
        'secret'       => trim(meta_capi_decrypt((string) ($raw['meta_capi_hub_app_secret'] ?? ''))),
        'config_id'    => trim((string) ($raw['meta_capi_hub_config_id'] ?? '')),
        'verify_token' => trim(meta_capi_decrypt((string) ($raw['meta_capi_hub_verify_token'] ?? ''))),
        'base'         => $base === '' ? '' : rtrim($base, '/') . '/',
    ];

    return $cfg;
}

/** Enough to run the Connect button. */
function meta_capi_hub_ready()
{
    $c = meta_capi_hub_config();

    return $c['app_id'] !== '' && $c['secret'] !== '' && $c['config_id'] !== '' && $c['base'] !== '';
}

function meta_capi_hub_url($endpoint)
{
    return meta_capi_hub_config()['base'] . 'meta_capi/hub/' . ltrim($endpoint, '/');
}

/** Where this instance receives forwarded leads from the master hub. */
function meta_capi_hub_inbox_url()
{
    return rtrim(base_url(), '/') . '/meta_capi/hub_in/leadgen';
}

/* ─────────────────────────────── Signing ─────────────────────────────── */

/** Never the raw app secret: a key derived from it, for our own messages. */
function meta_capi_hub_key()
{
    $secret = meta_capi_hub_config()['secret'];

    return $secret === '' ? '' : hash_hmac('sha256', 'clientcarex-meta-hub-v1', $secret);
}

function meta_capi_hub_sign($body, $time = null)
{
    $time = $time ?? time();

    return 't=' . $time . ',s=' . hash_hmac('sha256', $time . '.' . $body, meta_capi_hub_key());
}

function meta_capi_hub_verify($body, $header, $max_age = 300)
{
    $key = meta_capi_hub_key();
    if ($key === '' || !preg_match('/^t=(\d+),s=([a-f0-9]{64})$/', trim((string) $header), $m)) {
        return false;
    }
    if (abs(time() - (int) $m[1]) > $max_age) {
        return false;
    }

    return hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $key), $m[2]);
}

/** Meta's own webhook signature: X-Hub-Signature-256: sha256=<hmac(body, app secret)>. */
function meta_capi_hub_verify_meta($body, $header)
{
    $secret = meta_capi_hub_config()['secret'];
    if ($secret === '' || strncmp((string) $header, 'sha256=', 7) !== 0) {
        return false;
    }

    return hash_equals(hash_hmac('sha256', $body, $secret), substr((string) $header, 7));
}

function meta_capi_b64url_encode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function meta_capi_b64url_decode($data)
{
    return (string) base64_decode(strtr((string) $data, '-_', '+/'), true);
}

/**
 * OAuth state: which tenant callback to return to, plus a nonce the tenant
 * keeps in its session. Signed, so the master cannot be used as an open
 * redirect and nobody can bounce a code to a URL of their choosing.
 */
function meta_capi_hub_state_make($callback, $nonce)
{
    $payload = meta_capi_b64url_encode(json_encode(['cb' => $callback, 'n' => $nonce, 't' => time()], JSON_UNESCAPED_SLASHES));

    return $payload . '.' . meta_capi_b64url_encode(hash_hmac('sha256', $payload, meta_capi_hub_key(), true));
}

/** Returns ['cb' => …, 'n' => …, 't' => …] or null. */
function meta_capi_hub_state_read($state, $max_age = 1800)
{
    $parts = explode('.', (string) $state);
    if (count($parts) !== 2 || meta_capi_hub_key() === '') {
        return null;
    }
    $expected = meta_capi_b64url_encode(hash_hmac('sha256', $parts[0], meta_capi_hub_key(), true));
    if (!hash_equals($expected, $parts[1])) {
        return null;
    }
    $data = json_decode(meta_capi_b64url_decode($parts[0]), true);
    if (!is_array($data) || empty($data['cb']) || empty($data['n']) || abs(time() - (int) ($data['t'] ?? 0)) > $max_age) {
        return null;
    }
    if (!preg_match('#^https?://[^\s]+/meta_capi/oauth_callback$#', (string) $data['cb'])) {
        return null;
    }

    return $data;
}

/** POST a signed JSON message (master → tenant inbox, tenant → master register). */
function meta_capi_hub_post($url, array $payload, $timeout = 15)
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $ch   = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-CCX-Hub-Signature: ' . meta_capi_hub_sign($body)],
        CURLOPT_USERAGENT      => 'ClientCareX-MetaHub/1.0',
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    $data = is_string($raw) ? json_decode($raw, true) : null;

    return [
        'ok'    => $raw !== false && $code >= 200 && $code < 300 && is_array($data) && !empty($data['ok']),
        'code'  => $code,
        'data'  => is_array($data) ? $data : null,
        'error' => $raw === false ? ('Network error: ' . $err) : (is_array($data) ? (string) ($data['message'] ?? $data['error'] ?? '') : ('HTTP ' . $code)),
    ];
}

/* ─────────────────────────── Master registry ─────────────────────────── */

/** Master-only tables: which tenant inbox receives which Page's leads. */
function meta_capi_hub_ensure_schema()
{
    if (!meta_capi_is_master()) {
        return;
    }
    $CI      = &get_instance();
    $p       = db_prefix();
    $tail    = "ENGINE=InnoDB DEFAULT CHARSET={$CI->db->char_set} COLLATE={$CI->db->dbcollat}";

    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_hub_pages` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `page_id` VARCHAR(32) NOT NULL,
        `page_name` VARCHAR(191) NOT NULL DEFAULT '',
        `tenant` VARCHAR(100) NOT NULL DEFAULT '',
        `inbox_url` VARCHAR(500) NOT NULL,
        `last_delivery_at` DATETIME NULL DEFAULT NULL,
        `last_delivery_ok` TINYINT(1) NOT NULL DEFAULT 0,
        `last_error` VARCHAR(500) NOT NULL DEFAULT '',
        `deliveries` INT(11) NOT NULL DEFAULT 0,
        `created_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `page_inbox` (`page_id`, `inbox_url`(191)),
        KEY `page_id` (`page_id`)
    ) {$tail}");

    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_hub_log` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `type` VARCHAR(20) NOT NULL,
        `level` VARCHAR(10) NOT NULL DEFAULT 'info',
        `message` TEXT NOT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `created_at` (`created_at`)
    ) {$tail}");

    unset($CI->db->data_cache['table_names']);
}

function meta_capi_hub_log($type, $message, $level = 'info')
{
    $CI = &get_instance();
    if (!meta_capi_is_master() || !$CI->db->table_exists(db_prefix() . 'meta_capi_hub_log')) {
        return;
    }
    $CI->db->insert(db_prefix() . 'meta_capi_hub_log', [
        'type'       => substr((string) $type, 0, 20),
        'level'      => $level,
        'message'    => mb_substr((string) $message, 0, 2000),
        'created_at' => date('Y-m-d H:i:s'),
    ]);
}

/** Add or remove a Page → inbox route (master side). */
function meta_capi_hub_route($action, $page_id, $inbox_url, $tenant = '', $page_name = '')
{
    $CI = &get_instance();
    $t  = db_prefix() . 'meta_capi_hub_pages';
    $page_id = preg_replace('/\D+/', '', (string) $page_id);
    if ($page_id === '' || !preg_match('#^https?://\S+/meta_capi/hub_in/leadgen$#', (string) $inbox_url)) {
        return false;
    }

    if ($action === 'remove') {
        $CI->db->where('page_id', $page_id)->where('inbox_url', $inbox_url)->delete($t);
        meta_capi_hub_log('route', 'Removed Page ' . $page_id . ' → ' . ($tenant ?: $inbox_url));

        return true;
    }

    $now = date('Y-m-d H:i:s');
    $row = $CI->db->where('page_id', $page_id)->where('inbox_url', $inbox_url)->get($t)->row();
    $data = ['page_name' => mb_substr((string) $page_name, 0, 191), 'tenant' => mb_substr((string) $tenant, 0, 100), 'updated_at' => $now];
    if ($row) {
        $CI->db->where('id', $row->id)->update($t, $data);
    } else {
        $CI->db->insert($t, $data + ['page_id' => $page_id, 'inbox_url' => $inbox_url, 'created_at' => $now]);
        meta_capi_hub_log('route', 'Page ' . $page_id . ($page_name !== '' ? ' (' . $page_name . ')' : '') . ' → ' . ($tenant ?: $inbox_url));
    }

    return true;
}

/**
 * Tell the master which Page this instance now receives leads for. On the
 * master itself this is a direct table write; a tenant sends a signed POST.
 */
function meta_capi_hub_register($action, $page_id, $page_name = '')
{
    $tenant = function_exists('perfex_saas_tenant_slug') ? (string) perfex_saas_tenant_slug() : '';
    $inbox  = meta_capi_hub_inbox_url();

    if (meta_capi_is_master()) {
        meta_capi_hub_ensure_schema();
        $ok = meta_capi_hub_route($action, $page_id, $inbox, $tenant ?: 'master', $page_name);

        return ['ok' => $ok, 'error' => $ok ? '' : 'Invalid Page or inbox URL.'];
    }

    return meta_capi_hub_post(meta_capi_hub_url('register'), [
        'action'    => $action === 'remove' ? 'remove' : 'add',
        'page_id'   => (string) $page_id,
        'page_name' => (string) $page_name,
        'tenant'    => $tenant,
        'inbox_url' => $inbox,
    ]);
}

function meta_capi_hub_ensure_schema_once()
{
    static $done = false;
    if (!$done) {
        $done = true;
        if (!get_instance()->db->table_exists(db_prefix() . 'meta_capi_hub_pages')) {
            meta_capi_hub_ensure_schema();
        }
    }
}
