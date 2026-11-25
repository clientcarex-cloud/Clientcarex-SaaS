<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: Web Forms
Description: Every website form submission (contact, growth audit, any other form) lands in the CRM — stored permanently, searchable, exportable, with an instant email + in-app alert that is retried until it is delivered. Submissions arrive in real time from the website and are also re-read from the website's own enquiry log on cron, so nothing is ever lost.
Version: 1.0.0
Requires at least: 2.3.*
*/

define('WEB_FORMS_MODULE_NAME', 'web_forms');
define('WEB_FORMS_MODULE_VERSION', '1.0.0');

// Needed by the admin screens, the public capture endpoint and the cron alike.
require_once __DIR__ . '/helpers/web_forms_helper.php';

register_language_files(WEB_FORMS_MODULE_NAME, [WEB_FORMS_MODULE_NAME]);

/* ─────────────────────────── Install / upgrade ──────────────────────────── */

register_activation_hook(WEB_FORMS_MODULE_NAME, 'web_forms_module_activation_hook');

function web_forms_module_activation_hook()
{
    // require, not require_once: install.php declares nothing and is idempotent,
    // and it may run twice in one request (self-heal + SaaS remote activation).
    require(__DIR__ . '/install.php');
}

/** Bring an existing install up to the current schema without a migration. */
function web_forms_maybe_upgrade_schema()
{
    if (web_forms_is_tenant()) {
        return;
    }
    if (get_option('web_forms_schema_version') === WEB_FORMS_MODULE_VERSION) {
        return;
    }

    require(__DIR__ . '/install.php');
    update_option('web_forms_schema_version', WEB_FORMS_MODULE_VERSION);
}

/* ──────────────────────────────── Hooks ─────────────────────────────────── */

// Never offered to tenants: drop it from the SaaS package / marketplace
// module pickers on the master, so it cannot be assigned to a plan.
hooks()->add_filter('perfex_saas_module_list_filter', 'web_forms_hide_from_tenant_packages');

function web_forms_hide_from_tenant_packages($modules)
{
    if (is_array($modules)) {
        unset($modules[WEB_FORMS_MODULE_NAME]);
    }

    return $modules;
}

// Master account only. On a tenant (even if the module was somehow assigned
// to its plan) nothing below is registered: no menu, no permission, no cron.
if (web_forms_is_tenant()) {
    return;
}

hooks()->add_action('admin_init', 'web_forms_module_permissions');
hooks()->add_action('admin_init', 'web_forms_module_init_menu_items');
hooks()->add_action('app_admin_head', 'web_forms_add_head_components');
hooks()->add_filter('module_web_forms_action_links', 'web_forms_module_action_links');

// Safety net + alert retries ride the core cron.
hooks()->add_action('after_cron_run', 'web_forms_cron');

function web_forms_module_permissions()
{
    if (web_forms_is_tenant()) {
        return;
    }
    register_staff_capabilities('web_forms', [
        'capabilities' => [
            'view'   => _l('permission_view') . ' (' . _l('permission_global') . ')',
            'edit'   => _l('permission_edit'),
            'delete' => _l('permission_delete'),
        ],
    ], _l('web_forms'));
}

function web_forms_module_init_menu_items()
{
    if (web_forms_is_tenant()) {
        return;
    }
    web_forms_maybe_upgrade_schema();

    // Self-heal the website's connection file (a read + compare when current).
    if (is_admin()) {
        web_forms_write_site_config();
    }

    if (!web_forms_can('view')) {
        return;
    }

    $CI     = &get_instance();
    $unread = web_forms_unread_count();

    $CI->app_menu->add_sidebar_menu_item('web_forms', [
        'name'     => _l('web_forms'),
        'href'     => admin_url('web_forms'),
        'icon'     => 'fa-solid fa-envelope-open-text',
        'position' => 47, // just under Leads
        'badge'    => $unread > 0 ? ['value' => $unread, 'type' => 'danger'] : [],
    ]);
}

function web_forms_add_head_components()
{
    $CI = &get_instance();
    if ($CI->router->fetch_module() !== WEB_FORMS_MODULE_NAME) {
        return;
    }
    $rel  = 'assets/web_forms.css';
    $path = module_dir_path(WEB_FORMS_MODULE_NAME, $rel);
    echo '<link href="' . module_dir_url(WEB_FORMS_MODULE_NAME, $rel) . '?v=' . WEB_FORMS_MODULE_VERSION . '.'
        . (is_file($path) ? filemtime($path) : 0) . '" rel="stylesheet" type="text/css" />';
}

function web_forms_module_action_links($actions)
{
    $actions[] = '<a href="' . admin_url('web_forms') . '">Submissions</a>';
    $actions[] = '<a href="' . admin_url('web_forms/settings') . '">Settings</a>';

    return $actions;
}

/* ────────────────────────────────── Cron ────────────────────────────────── */

/**
 * 1. Import any website submission that never reached the capture endpoint,
 *    straight from the website's own enquiry log (same server).
 * 2. Retry alert emails that failed.
 * Never throws: a problem here must not break the rest of the core cron.
 */
function web_forms_cron()
{
    if (web_forms_is_tenant()) {
        return;
    }
    try {
        $CI = &get_instance();
        if (!$CI->db->table_exists(db_prefix() . 'web_forms_submissions')) {
            return;
        }
        web_forms_write_site_config();
        $CI->load->model('web_forms/web_forms_model');
        if (get_option('web_forms_log_sync') === '1') {
            $CI->web_forms_model->import_log();
        }
        $CI->web_forms_model->retry_alerts();
    } catch (Throwable $e) {
        log_activity('Web Forms cron failed: ' . $e->getMessage());
    }
}
