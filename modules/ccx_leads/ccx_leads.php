<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: CCX Leads
Description: A modern leads management system (Perfex Leads Clone with Modern UI)
Version: 1.0.0
Requires at least: 2.3.*
*/

define('CCX_LEADS_MODULE_NAME', 'ccx_leads');
define('CCX_LEADS_VERSION', '1.0.2');

hooks()->add_action('admin_init', 'ccx_leads_module_init_menu_items');
hooks()->add_action('app_admin_head', 'ccx_leads_add_head_components');
hooks()->add_action('app_admin_footer', 'ccx_leads_load_js');
hooks()->add_action('admin_init', 'ccx_leads_ensure_default_statuses');

/**
 * Pre-defined lead statuses every CRM gets. They live in the core
 * leads_status table, so every module (CCX Leads, Kanban, Meta / Lead Sync
 * imports, web-to-lead, reports) sees the same list.
 */
function ccx_leads_default_statuses()
{
    return [
        ['name' => 'New', 'color' => '#3b82f6', 'statusorder' => 1],
        ['name' => 'Qualified', 'color' => '#10b981', 'statusorder' => 2],
    ];
}

/**
 * Adds any missing pre-defined status (matched by name, case-insensitive).
 * Runs once per CRM (flag option) so a status the admin later deletes or
 * renames is not re-created.
 */
function ccx_leads_ensure_default_statuses()
{
    $flag = 'ccx_leads_default_statuses_v1';
    if (get_option($flag) === '1') {
        return;
    }

    $CI    = &get_instance();
    $table = db_prefix() . 'leads_status';
    if (!$CI->db->table_exists($table)) {
        return;
    }

    $existing = [];
    foreach ($CI->db->select('name')->get($table)->result() as $row) {
        $existing[mb_strtolower(trim($row->name))] = true;
    }

    foreach (ccx_leads_default_statuses() as $status) {
        if (!isset($existing[mb_strtolower($status['name'])])) {
            $CI->db->insert($table, $status);
        }
    }

    if (get_option($flag) === '') {
        add_option($flag, '1', 0);
    } else {
        update_option($flag, '1');
    }
}

/**
 * Register activation module hook
 */
register_activation_hook(CCX_LEADS_MODULE_NAME, 'ccx_leads_module_activation_hook');

function ccx_leads_module_activation_hook()
{
    $CI = &get_instance();
    require_once(__DIR__ . '/install.php');
}

/**
 * Register language files, must be registered if the module is using languages
 */
register_language_files(CCX_LEADS_MODULE_NAME, [CCX_LEADS_MODULE_NAME]);

/**
 * Init module menu items in setup in admin_init hook
 * @return null
 */
function ccx_leads_module_init_menu_items()
{
    $CI = &get_instance();

    if (has_permission('leads', '', 'view')) {
        $CI->app_menu->add_sidebar_menu_item('ccx-leads', [
            'name' => 'CCX Leads',
            'href' => admin_url('ccx_leads'),
            'icon' => 'fa-solid fa-users-viewfinder', // Modern icon
            'position' => 30, // Position near standard leads
        ]);
    }
}

/**
 * Add head components
 */
function ccx_leads_add_head_components()
{
    $CI = &get_instance();
    $view = $CI->router->fetch_class();
    if ($view == 'ccx_leads') {
        echo '<link href="' . module_dir_url(CCX_LEADS_MODULE_NAME, 'assets/css/ccx_leads.css') . '?v=' . CCX_LEADS_VERSION . '"  rel="stylesheet" type="text/css" />';
    }
}

/**
 * Load module JS
 */
function ccx_leads_load_js()
{
    $CI = &get_instance();
    $view = $CI->router->fetch_class();
    if ($view == 'ccx_leads') {
        echo '<script src="' . module_dir_url(CCX_LEADS_MODULE_NAME, 'assets/js/ccx_leads.js') . '?v=' . CCX_LEADS_VERSION . '"></script>';
    }
}
