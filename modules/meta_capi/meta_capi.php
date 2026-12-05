<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: Meta Conversions (CAPI for CRM)
Description: Connects the CRM to Meta's Conversions API. Imports Instant-Form leads from your Facebook Page with their Meta lead ID, and reports every lead stage (Lead, Qualified, Converted, Lost…) back to Meta so lead ads can optimise for quality leads instead of form fills.
Version: 1.1.0
Requires at least: 2.3.*
*/

define('META_CAPI_MODULE_NAME', 'meta_capi');
define('META_CAPI_MODULE_VERSION', '1.1.0');

require_once __DIR__ . '/helpers/meta_capi_helper.php';
require_once __DIR__ . '/helpers/meta_capi_hub_helper.php';

hooks()->add_filter('get_option', 'meta_capi_option_filter', 10, 2);

register_language_files(META_CAPI_MODULE_NAME, [META_CAPI_MODULE_NAME]);

/* ─────────────────────────── Install / upgrade ──────────────────────────── */

register_activation_hook(META_CAPI_MODULE_NAME, 'meta_capi_module_activation_hook');

function meta_capi_module_activation_hook()
{
    require(__DIR__ . '/install.php');
}

function meta_capi_maybe_upgrade_schema()
{
    if (get_option('meta_capi_schema_version') === META_CAPI_MODULE_VERSION) {
        return;
    }
    require(__DIR__ . '/install.php');
    meta_capi_set('meta_capi_schema_version', META_CAPI_MODULE_VERSION);
}

function meta_capi_ready()
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_instance()->db->table_exists(db_prefix() . 'meta_capi_events');
    }

    return $ready;
}

function meta_capi_model()
{
    $CI = &get_instance();
    if (!isset($CI->meta_capi_model)) {
        $CI->load->model('meta_capi/meta_capi_model');
    }

    return $CI->meta_capi_model;
}

/* ──────────────────────────── Admin UI hooks ────────────────────────────── */

hooks()->add_action('admin_init', 'meta_capi_module_permissions');
hooks()->add_action('admin_init', 'meta_capi_module_init_menu_items');
hooks()->add_action('app_admin_head', 'meta_capi_add_head_components');
hooks()->add_action('app_admin_footer', 'meta_capi_add_footer_components');
hooks()->add_filter('module_meta_capi_action_links', 'meta_capi_module_action_links');
hooks()->add_action('lead_modal_profile_bottom', 'meta_capi_lead_panel');

function meta_capi_module_permissions()
{
    register_staff_capabilities('meta_capi', [
        'capabilities' => [
            'view' => _l('permission_view') . '(' . _l('permission_global') . ')',
            'edit' => _l('permission_edit'),
        ],
    ], _l('meta_capi'));
}

function meta_capi_module_init_menu_items()
{
    meta_capi_maybe_upgrade_schema();

    if (!meta_capi_can('view')) {
        return;
    }

    get_instance()->app_menu->add_sidebar_menu_item('meta_capi', [
        'name'     => _l('meta_capi'),
        'href'     => admin_url('meta_capi'),
        'icon'     => 'fa-brands fa-meta',
        'position' => 47,
    ]);
}

function meta_capi_module_action_links($actions)
{
    $actions[] = '<a href="' . admin_url('meta_capi') . '">' . _l('meta_capi_overview') . '</a>';
    $actions[] = '<a href="' . admin_url('meta_capi/settings') . '">' . _l('meta_capi_settings') . '</a>';

    return $actions;
}

function meta_capi_asset($relative)
{
    $path = module_dir_path(META_CAPI_MODULE_NAME, $relative);

    return module_dir_url(META_CAPI_MODULE_NAME, $relative) . '?v=' . META_CAPI_MODULE_VERSION . '.' . (is_file($path) ? filemtime($path) : 0);
}

function meta_capi_add_head_components()
{
    // Also on the leads screens: the lead modal carries the Meta panel.
    $class = get_instance()->router->fetch_class();
    if (in_array($class, ['meta_capi', 'leads', 'ccx_leads', 'shra_leads'], true)) {
        echo '<link href="' . meta_capi_asset('assets/css/meta_capi.css') . '" rel="stylesheet" type="text/css" />';
    }
}

function meta_capi_add_footer_components()
{
    if (get_instance()->router->fetch_class() === 'meta_capi') {
        echo '<script src="' . meta_capi_asset('assets/js/meta_capi.js') . '"></script>';
    }
}

/** Compact Meta status block inside the lead modal. */
function meta_capi_lead_panel($lead_id)
{
    $lead_id = (int) $lead_id;
    if (!$lead_id || !meta_capi_can('view') || !meta_capi_ready()) {
        return;
    }

    $model  = meta_capi_model();
    $meta   = $model->meta_row($lead_id);
    $events = $model->events(['lead_id' => $lead_id], 10);

    get_instance()->load->view('meta_capi/lead_panel', [
        'lead_id' => $lead_id,
        'meta'    => $meta,
        'events'  => $events,
    ]);
}

/* ────────────────────────────── CRM hooks ───────────────────────────────── */

hooks()->add_action('lead_created', 'meta_capi_on_lead_created', 20);
hooks()->add_action('lead_status_changed', 'meta_capi_on_lead_status_changed', 20);
hooks()->add_action('lead_marked_as_lost', 'meta_capi_on_lead_lost', 20);
hooks()->add_action('lead_marked_as_junk', 'meta_capi_on_lead_junk', 20);
hooks()->add_action('lead_converted_to_customer', 'meta_capi_on_lead_converted', 20);
// Lead Sync passes the raw sheet row's Meta lead ID / ad names along.
hooks()->add_action('lead_sync_lead_imported', 'meta_capi_on_lead_sync_imported', 5);

/** Core passes an int; web-to-lead and some modules pass ['lead_id' => …]. */
function meta_capi_hook_lead_id($payload)
{
    if (is_array($payload)) {
        return (int) ($payload['lead_id'] ?? $payload['id'] ?? 0);
    }

    return (int) $payload;
}

function meta_capi_guard(callable $fn)
{
    // Reporting to Meta must never break saving a lead.
    try {
        if (meta_capi_ready()) {
            $fn();
        }
    } catch (Throwable $e) {
        log_message('error', 'Meta CAPI: ' . $e->getMessage());
    }
}

function meta_capi_on_lead_created($payload)
{
    meta_capi_guard(function () use ($payload) {
        meta_capi_model()->on_lead_created(meta_capi_hook_lead_id($payload), is_array($payload) && !empty($payload['web_to_lead_form']));
    });
}

function meta_capi_on_lead_status_changed($payload)
{
    meta_capi_guard(function () use ($payload) {
        if (is_array($payload) && !empty($payload['lead_id'])) {
            meta_capi_model()->on_status_changed((int) $payload['lead_id'], $payload['new_status'] ?? 0);
        }
    });
}

function meta_capi_on_lead_lost($payload)
{
    meta_capi_guard(function () use ($payload) {
        meta_capi_model()->on_outcome(meta_capi_hook_lead_id($payload), 'lost');
    });
}

function meta_capi_on_lead_junk($payload)
{
    meta_capi_guard(function () use ($payload) {
        meta_capi_model()->on_outcome(meta_capi_hook_lead_id($payload), 'junk');
    });
}

function meta_capi_on_lead_converted($payload)
{
    meta_capi_guard(function () use ($payload) {
        meta_capi_model()->on_outcome(meta_capi_hook_lead_id($payload), 'converted');
    });
}

function meta_capi_on_lead_sync_imported($payload)
{
    meta_capi_guard(function () use ($payload) {
        if (!is_array($payload) || empty($payload['lead_id']) || empty($payload['meta']) || !is_array($payload['meta'])) {
            return;
        }
        meta_capi_model()->save_meta((int) $payload['lead_id'], $payload['meta'], 'lead_sync');
    });
}

/* ──────────────────────────── Sending ───────────────────────────────────── */

/**
 * Called whenever an event is queued: send it at the very end of this request,
 * after the response has gone to the browser, so a staff member changing a
 * status never waits on Meta. Cron picks up anything this misses.
 */
function meta_capi_request_flush()
{
    static $registered = false;
    if ($registered || !meta_capi_sending_on()) {
        return;
    }
    $registered = true;

    register_shutdown_function('meta_capi_shutdown_flush');
}

function meta_capi_shutdown_flush()
{
    try {
        if (!is_cli() && function_exists('fastcgi_finish_request')) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            fastcgi_finish_request();
        }
        meta_capi_model()->flush(100);
    } catch (Throwable $e) {
        log_message('error', 'Meta CAPI flush: ' . $e->getMessage());
    }
}

/* ────────────────────────────────── Cron ────────────────────────────────── */

hooks()->add_action('after_cron_run', 'meta_capi_cron');

function meta_capi_cron()
{
    try {
        if (!meta_capi_ready()) {
            return;
        }

        $last = meta_capi_opt_fresh('meta_capi_last_cron');
        if ($last !== '' && (time() - strtotime($last)) < 50) {
            return;
        }
        meta_capi_set('meta_capi_last_cron', date('Y-m-d H:i:s'));

        $model = meta_capi_model();

        if (meta_capi_opt('meta_capi_import_enabled') === '1' && meta_capi_opt('meta_capi_page_id') !== '') {
            $interval = max(1, (int) meta_capi_opt('meta_capi_import_interval')) * 60;
            $previous = meta_capi_opt_fresh('meta_capi_last_import');
            if ($previous === '' || time() - strtotime($previous) >= $interval - 30) {
                $model->import_leads('cron');
            }
        }

        $model->flush(1000);

        if (date('G') === '3') {
            $model->purge();
        }
    } catch (Throwable $e) {
        log_activity('Meta Conversions cron error: ' . $e->getMessage());
    }
}
