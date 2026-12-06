<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Meta Conversions — shared options, schema, hashing and CRM lookups.
 *
 * Required from the module bootstrap because the admin screens, the lead hooks
 * (which fire from anywhere: the Leads screen, web-to-lead forms, Lead Sync,
 * SHRA, cron) and the cron flush all need the same helpers.
 */

/* ═══════════════════════════════ Access ═══════════════════════════════ */

function meta_capi_can($capability = 'view')
{
    return is_admin() || has_permission('meta_capi', '', $capability);
}

/* ═══════════════════════════════ Options ══════════════════════════════ */

function meta_capi_default_options()
{
    return [
        // Conversions API (CRM dataset)
        'meta_capi_enabled'            => '0',
        'meta_capi_dataset_id'         => '',
        'meta_capi_access_token'       => '',
        'meta_capi_api_version'        => 'v24.0',
        'meta_capi_test_event_code'    => '',
        'meta_capi_crm_name'           => '',
        // Which leads Meta hears about: 'meta' = only leads that carry a Meta
        // lead ID (lead ads), 'all' = every lead with an e-mail or phone.
        'meta_capi_scope'              => 'meta',
        'meta_capi_send_on_create'     => '1',
        'meta_capi_created_event'      => 'Lead',
        'meta_capi_stage_map'          => '',
        'meta_capi_lost_event'         => 'Lost',
        'meta_capi_junk_event'         => 'Junk',
        'meta_capi_converted_event'    => 'Converted',
        'meta_capi_phone_country_code' => '91',
        'meta_capi_lead_id_field'      => '0',
        'meta_capi_capture_web'        => '1',
        // Lead Ads import (Graph API polling)
        'meta_capi_import_enabled'     => '0',
        'meta_capi_page_id'            => '',
        'meta_capi_page_token'         => '',
        'meta_capi_import_status'      => '0',
        'meta_capi_import_source'      => '0',
        'meta_capi_import_assigned'    => '0',
        'meta_capi_import_tags'        => 'Meta Lead Ads',
        'meta_capi_import_interval'    => '5',
        'meta_capi_import_since'       => '',
        'meta_capi_last_import'        => '',
        'meta_capi_last_import_msg'    => '',
        'meta_capi_last_cron'          => '',
        // Connect with Facebook (platform app, see meta_capi_hub_helper.php)
        'meta_capi_auth_mode'          => 'manual',
        'meta_capi_fb_name'            => '',
        'meta_capi_fb_type'            => '',
        'meta_capi_fb_scopes'          => '',
        'meta_capi_fb_expires'         => '',
        'meta_capi_fb_connected_at'    => '',
        'meta_capi_fb_assets'          => '',
        'meta_capi_page_name'          => '',
        'meta_capi_page_subscribed'    => '0',
        'meta_capi_log_retention_days' => '90',
        'meta_capi_http_timeout'       => '20',
    ];
}

function meta_capi_opt($name)
{
    $value = get_option($name);

    if ($value === '' || $value === false || $value === null) {
        $defaults = meta_capi_default_options();

        return $defaults[$name] ?? '';
    }

    return (string) $value;
}

/**
 * Read an option straight from the table. get_option() is a per-request cache
 * that update_option() never refreshes, so anything read back in the same
 * request it was written (cron bookkeeping, the import cursor) comes from here.
 */
function meta_capi_opt_fresh($name)
{
    $row = get_instance()->db->select('value')->where('name', $name)->get(db_prefix() . 'options')->row();

    return $row ? (string) $row->value : '';
}

function meta_capi_set($name, $value)
{
    if (!update_option($name, $value)) {
        // update_option() is false both on "no such row" and "nothing changed";
        // add_option() only inserts when the row is missing, so this is safe.
        add_option($name, $value, 0);
    }

    // get_option() serves autoloaded options from a per-request cache that
    // update_option() never refreshes. Remember what we wrote, so the rest of
    // this request (e.g. "connect, then subscribe the Page") reads it back.
    $written = &meta_capi_written();
    $written[$name] = (string) $value;
}

function &meta_capi_written()
{
    static $written = [];

    return $written;
}

/** get_option filter: our own writes in this request win over the stale cache. */
function meta_capi_option_filter($value, $name)
{
    if (strncmp((string) $name, 'meta_capi_', 10) === 0) {
        $written = &meta_capi_written();
        if (array_key_exists($name, $written)) {
            return $written[$name];
        }
    }

    return $value;
}

/* ═══════════════════════════ Secret storage ═══════════════════════════ */

function meta_capi_encrypt($value)
{
    $value = (string) $value;
    if ($value === '') {
        return '';
    }

    $CI = &get_instance();
    $CI->load->library('encryption');

    return 'enc:' . $CI->encryption->encrypt($value);
}

function meta_capi_decrypt($value)
{
    $value = (string) $value;
    if (strncmp($value, 'enc:', 4) !== 0) {
        return $value;
    }

    $CI = &get_instance();
    $CI->load->library('encryption');

    return (string) $CI->encryption->decrypt(substr($value, 4));
}

function meta_capi_token()
{
    return trim(meta_capi_decrypt(get_option('meta_capi_access_token')));
}

/** Lead-retrieval token: its own if given, otherwise the CAPI token. */
function meta_capi_page_token()
{
    $own = trim(meta_capi_decrypt(get_option('meta_capi_page_token')));

    return $own !== '' ? $own : meta_capi_token();
}

function meta_capi_mask($secret)
{
    $secret = (string) $secret;
    if ($secret === '') {
        return '';
    }

    return str_repeat('•', 12) . substr($secret, -4);
}

/* ═══════════════════════════════ Context ══════════════════════════════ */

function meta_capi_crm_name()
{
    $name = trim(meta_capi_opt('meta_capi_crm_name'));
    if ($name !== '') {
        return $name;
    }
    $company = trim((string) get_option('companyname'));

    return $company !== '' ? $company . ' CRM' : 'ClientCareX CRM';
}

function meta_capi_is_configured()
{
    return meta_capi_opt('meta_capi_dataset_id') !== '' && meta_capi_token() !== '';
}

function meta_capi_sending_on()
{
    return meta_capi_opt('meta_capi_enabled') === '1' && meta_capi_is_configured();
}

/* ═══════════════════════════════ Schema ═══════════════════════════════ */

function meta_capi_ensure_schema()
{
    $CI      = &get_instance();
    $p       = db_prefix();
    $charset = $CI->db->char_set;
    $collate = $CI->db->dbcollat;
    $tail    = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collate}";

    // One row per CRM lead that Meta knows something about.
    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_leads` (
        `lead_id` INT(11) NOT NULL,
        `meta_lead_id` VARCHAR(32) NOT NULL DEFAULT '',
        `origin` VARCHAR(20) NOT NULL DEFAULT '',
        `page_id` VARCHAR(32) NOT NULL DEFAULT '',
        `form_id` VARCHAR(32) NOT NULL DEFAULT '',
        `form_name` VARCHAR(191) NOT NULL DEFAULT '',
        `ad_id` VARCHAR(32) NOT NULL DEFAULT '',
        `ad_name` VARCHAR(191) NOT NULL DEFAULT '',
        `adset_name` VARCHAR(191) NOT NULL DEFAULT '',
        `campaign_id` VARCHAR(32) NOT NULL DEFAULT '',
        `campaign_name` VARCHAR(191) NOT NULL DEFAULT '',
        `platform` VARCHAR(20) NOT NULL DEFAULT '',
        `is_organic` TINYINT(1) NOT NULL DEFAULT 0,
        `fbc` VARCHAR(255) NOT NULL DEFAULT '',
        `fbp` VARCHAR(255) NOT NULL DEFAULT '',
        `client_ip` VARCHAR(64) NOT NULL DEFAULT '',
        `client_ua` VARCHAR(500) NOT NULL DEFAULT '',
        `source_url` VARCHAR(500) NOT NULL DEFAULT '',
        `meta_created_at` DATETIME NULL DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        PRIMARY KEY (`lead_id`),
        KEY `meta_lead_id` (`meta_lead_id`)
    ) {$tail}");

    // The outbox. One row per (lead, stage): a lead that bounces back into a
    // stage it already reported is not reported twice.
    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_events` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `lead_id` INT(11) NOT NULL,
        `event_name` VARCHAR(100) NOT NULL,
        `event_key` VARCHAR(140) NOT NULL,
        `event_id` VARCHAR(140) NOT NULL,
        `event_time` INT(11) NOT NULL,
        `trigger_type` VARCHAR(20) NOT NULL DEFAULT '',
        `status` VARCHAR(12) NOT NULL DEFAULT 'pending',
        `attempts` INT(11) NOT NULL DEFAULT 0,
        `next_attempt_at` DATETIME NULL DEFAULT NULL,
        `last_error` TEXT NULL,
        `fbtrace_id` VARCHAR(64) NOT NULL DEFAULT '',
        `matched_on` VARCHAR(100) NOT NULL DEFAULT '',
        `test` TINYINT(1) NOT NULL DEFAULT 0,
        `claim` VARCHAR(16) NOT NULL DEFAULT '',
        `created_at` DATETIME NOT NULL,
        `sent_at` DATETIME NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `event_key` (`event_key`),
        KEY `lead_id` (`lead_id`),
        KEY `status` (`status`, `next_attempt_at`)
    ) {$tail}");

    // Instant forms on the connected Page and how far each has been read.
    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_forms` (
        `form_id` VARCHAR(32) NOT NULL,
        `page_id` VARCHAR(32) NOT NULL DEFAULT '',
        `name` VARCHAR(191) NOT NULL DEFAULT '',
        `meta_status` VARCHAR(20) NOT NULL DEFAULT '',
        `active` TINYINT(1) NOT NULL DEFAULT 1,
        `cursor_time` INT(11) NOT NULL DEFAULT 0,
        `imported` INT(11) NOT NULL DEFAULT 0,
        `last_polled_at` DATETIME NULL DEFAULT NULL,
        `last_error` VARCHAR(500) NOT NULL DEFAULT '',
        PRIMARY KEY (`form_id`)
    ) {$tail}");

    $CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}meta_capi_log` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `type` VARCHAR(20) NOT NULL,
        `level` VARCHAR(10) NOT NULL DEFAULT 'info',
        `message` TEXT NOT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `created_at` (`created_at`)
    ) {$tail}");

    // table_exists() caches the table list on first use; drop it so anything
    // later in this request sees the tables just created.
    unset($CI->db->data_cache['table_names']);
}

function meta_capi_log($type, $message, $level = 'info')
{
    $CI = &get_instance();
    if (!$CI->db->table_exists(db_prefix() . 'meta_capi_log')) {
        return;
    }
    $CI->db->insert(db_prefix() . 'meta_capi_log', [
        'type'       => substr((string) $type, 0, 20),
        'level'      => $level,
        'message'    => mb_substr((string) $message, 0, 2000),
        'created_at' => date('Y-m-d H:i:s'),
    ]);
}

/* ══════════════════════════ Meta normalisation ════════════════════════ */

/**
 * Meta's customer-information parameters must be normalised then SHA-256'd.
 * https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/customer-information-parameters
 */
function meta_capi_hash($value)
{
    $value = (string) $value;

    return $value === '' ? '' : hash('sha256', $value);
}

function meta_capi_norm_email($email)
{
    $email = strtolower(trim((string) $email));

    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

/** Digits only, with country code. A bare national number gets the default code. */
function meta_capi_norm_phone($phone, $country_code = null)
{
    $raw    = preg_replace('/^p:\s*/i', '', trim((string) $phone)); // Meta export prefix
    $digits = preg_replace('/\D+/', '', $raw);

    if (strlen($digits) < 7) {
        return '';
    }
    if (strncmp($digits, '00', 2) === 0) {
        $digits = substr($digits, 2);
    }

    $code = preg_replace('/\D+/', '', (string) ($country_code ?? meta_capi_opt('meta_capi_phone_country_code')));

    if ($raw[0] === '+' || $code === '') {
        return $digits;
    }

    // A national number, possibly with a trunk 0 ("098765 43210"): add the
    // default country code. Anything longer already carries one ("91987…").
    $national = ltrim($digits, '0');

    return strlen($national) === 10 ? $code . $national : $digits;
}

function meta_capi_norm_name($name)
{
    $name = mb_strtolower(trim((string) $name), 'UTF-8');
    // Meta: lowercase, no punctuation; UTF-8 letters are fine.
    $name = preg_replace('/[\p{P}\p{S}]+/u', '', $name);

    return trim(preg_replace('/\s+/u', ' ', $name));
}

function meta_capi_norm_city($city)
{
    return preg_replace('/[^\p{L}]+/u', '', mb_strtolower(trim((string) $city), 'UTF-8'));
}

function meta_capi_norm_zip($zip)
{
    return preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string) $zip)));
}

/** A 15–20 digit Meta lead ID (Meta exports prefix it with "l:"), or ''. */
function meta_capi_clean_lead_id($value)
{
    $value = trim((string) $value);
    $value = preg_replace('/^(l|id|lead)\s*:\s*/i', '', $value);

    return preg_match('/^\d{14,20}$/', $value) ? $value : '';
}

/**
 * Find a Meta lead ID written into free text — the "Lead ID: 123…" line some
 * importers (Zapier, Make, older Lead Sync) leave in the lead description.
 */
function meta_capi_lead_id_from_text($text)
{
    $text = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string) $text)));

    if (preg_match('/^\s*(?:meta|facebook|fb)?\s*(?:lead\s*(?:gen)?)?[\s_]*id\s*[:=]\s*(?:l:)?(\d{14,20})\s*$/im', $text, $m)) {
        return $m[1];
    }

    return '';
}

/** Event names Meta accepts: up to 50 chars; keep them readable. */
function meta_capi_clean_event_name($name)
{
    $name = trim(preg_replace('/\s+/u', ' ', (string) $name));

    return mb_substr($name, 0, 50);
}

function meta_capi_slug($value)
{
    $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', (string) $value));

    return trim($slug, '_') ?: 'event';
}

/* ═══════════════════════════ CRM lookups ══════════════════════════════ */

function &meta_capi_cache()
{
    static $cache = [];

    return $cache;
}

function meta_capi_statuses()
{
    $cache = &meta_capi_cache();
    if (!isset($cache['statuses'])) {
        $cache['statuses'] = [];
        foreach (get_instance()->db->order_by('statusorder', 'asc')->get(db_prefix() . 'leads_status')->result() as $row) {
            $cache['statuses'][(int) $row->id] = $row->name;
        }
    }

    return $cache['statuses'];
}

/**
 * Status for imported leads when none is chosen: the one named "New", else the
 * first status that is not the core "converted to customer" status (isdefault=1).
 */
function meta_capi_default_import_status()
{
    $rows = get_instance()->db->order_by('statusorder', 'asc')->get(db_prefix() . 'leads_status')->result();
    foreach ($rows as $row) {
        if (mb_strtolower(trim($row->name)) === 'new') {
            return (int) $row->id;
        }
    }
    foreach ($rows as $row) {
        if (empty($row->isdefault)) {
            return (int) $row->id;
        }
    }

    return count($rows) ? (int) $rows[0]->id : 0;
}

function meta_capi_sources()
{
    $cache = &meta_capi_cache();
    if (!isset($cache['sources'])) {
        $cache['sources'] = [];
        foreach (get_instance()->db->order_by('name', 'asc')->get(db_prefix() . 'leads_sources')->result() as $row) {
            $cache['sources'][(int) $row->id] = $row->name;
        }
    }

    return $cache['sources'];
}

function meta_capi_staff()
{
    $cache = &meta_capi_cache();
    if (!isset($cache['staff'])) {
        $cache['staff'] = [];
        $rows = get_instance()->db->select('staffid, firstname, lastname')->where('active', 1)
            ->order_by('firstname', 'asc')->get(db_prefix() . 'staff')->result();
        foreach ($rows as $row) {
            $cache['staff'][(int) $row->staffid] = trim($row->firstname . ' ' . $row->lastname);
        }
    }

    return $cache['staff'];
}

function meta_capi_custom_fields()
{
    $cache = &meta_capi_cache();
    if (!isset($cache['custom_fields'])) {
        $cache['custom_fields'] = [];
        $rows = get_instance()->db->where('fieldto', 'leads')->where('active', 1)
            ->order_by('field_order', 'asc')->get(db_prefix() . 'customfields')->result();
        foreach ($rows as $row) {
            $cache['custom_fields'][(int) $row->id] = $row->name;
        }
    }

    return $cache['custom_fields'];
}

/** status id => Meta event name ('' = do not report that stage). */
function meta_capi_stage_map()
{
    $saved = json_decode((string) get_option('meta_capi_stage_map'), true);
    $saved = is_array($saved) ? $saved : null;
    $map   = [];

    foreach (meta_capi_statuses() as $id => $name) {
        if ($saved !== null && array_key_exists((string) $id, $saved)) {
            $map[$id] = meta_capi_clean_event_name($saved[(string) $id]);
        } else {
            $map[$id] = meta_capi_clean_event_name($name); // default: report every stage under its own name
        }
    }

    return $map;
}

function meta_capi_time_ago($datetime)
{
    $datetime = (string) $datetime;
    if ($datetime === '' || $datetime === '0000-00-00 00:00:00') {
        return 'never';
    }
    $seconds = time() - strtotime($datetime);
    if ($seconds < 60) {
        return 'just now';
    }
    if ($seconds < 3600) {
        return floor($seconds / 60) . ' min ago';
    }
    if ($seconds < 86400) {
        return floor($seconds / 3600) . ' h ago';
    }

    return floor($seconds / 86400) . ' d ago';
}

function meta_capi_status_badge($status)
{
    $map = ['sent' => 'ok', 'pending' => 'info', 'failed' => 'bad', 'skipped' => 'warn'];

    return '<span class="mcx-badge ' . ($map[$status] ?? 'info') . '">' . html_escape(ucfirst((string) $status)) . '</span>';
}
