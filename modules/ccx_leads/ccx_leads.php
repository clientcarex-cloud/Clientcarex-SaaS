<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: CCX Leads
Description: A modern leads management system (Perfex Leads Clone with Modern UI)
Version: 1.0.0
Requires at least: 2.3.*
*/

define('CCX_LEADS_MODULE_NAME', 'ccx_leads');
define('CCX_LEADS_VERSION', '1.0.12');

require_once __DIR__ . '/helpers/ccx_leads_tat_helper.php';
require_once __DIR__ . '/helpers/ccx_leads_description_helper.php';
require_once __DIR__ . '/helpers/ccx_leads_datetime_helper.php';

hooks()->add_action('admin_init', 'ccx_leads_module_init_menu_items');
hooks()->add_action('app_admin_head', 'ccx_leads_add_head_components');
hooks()->add_action('app_admin_footer', 'ccx_leads_load_js');
hooks()->add_action('admin_init', 'ccx_leads_ensure_default_statuses');

/** Lead is assigned to, or was added by, the logged-in staff member. */
function ccx_leads_staff_owns_lead($lead_id, $assigned = null, $addedfrom = null)
{
    if ($assigned === null || $addedfrom === null) {
        $row = get_instance()->db->select('assigned, addedfrom')->where('id', (int) $lead_id)->get(db_prefix() . 'leads')->row();
        if (!$row) {
            return false;
        }
        $assigned  = $row->assigned;
        $addedfrom = $row->addedfrom;
    }
    $me = (int) get_staff_user_id();

    return (int) $assigned === $me || (int) $addedfrom === $me;
}

/**
 * Who may change a lead's status (table badge, lead pop-up, update_status endpoint):
 * admins, staff with Leads "Edit" or Leads "View" (global) permission, and the
 * lead's assignee / creator. "View" counts because anyone with it sees and works
 * every lead in CCX Leads, and a status change always needs a call log, which is
 * recorded against the staff member who made it.
 */
function ccx_leads_can_change_status($lead_id, $assigned = null, $addedfrom = null)
{
    return is_admin()
        || staff_can('edit', 'leads')
        || staff_can('view', 'leads')
        || ccx_leads_staff_owns_lead($lead_id, $assigned, $addedfrom);
}

/**
 * Status badge that opens a "change status" dropdown (used in the leads table
 * and the lead pop-up). Falls back to a plain badge when the user cannot edit.
 */
function ccx_leads_status_dropdown($lead_id, $status_id, $statuses, $can_change = true, $context = 'table', $flags = [])
{
    $lost     = !empty($flags['lost']);
    $junk     = !empty($flags['junk']);
    $last_id  = (int) ($flags['last_status'] ?? 0);
    $customer = !empty($flags['customer']);

    $find = function ($id) use ($statuses) {
        foreach ($statuses as $s) {
            if ((int) $s['id'] === (int) $id) {
                return $s;
            }
        }

        return null;
    };

    $current = $find($status_id);
    $prev    = ($lost || $junk) ? $find($last_id) : null;
    if ($lost) {
        $name  = _l('lead_lost');
        $color = '#ef4444';
    } elseif ($junk) {
        $name  = _l('lead_junk');
        $color = '#9ca3af';
    } else {
        $name  = $current ? $current['name'] : '-';
        $color = ($current && !empty($current['color'])) ? $current['color'] : '#757575';
    }
    $style   = 'color:' . e($color) . ';border:1px solid ' . adjust_hex_brightness($color, 0.4) . ';background:' . adjust_hex_brightness($color, 0.04) . ';';
    $lead_id = (int) $lead_id;
    // Lost / junk leads: also show the status they had before
    $sub = $prev ? '<div class="ccx-status-prev text-muted">was ' . e($prev['name']) . '</div>' : '';

    if (!$can_change) {
        return '<span class="label ccx-lead-status-badge" style="' . $style . '">' . e($name) . '</span>' . $sub;
    }

    $item = function ($value, $label, $dot, $active = false) use ($lead_id) {
        return '<li' . ($active ? ' class="active"' : '') . '><a href="#" onclick="ccx_lead_change_status(' . $lead_id . ',\'' . e($value) . '\',this); return false;">'
            . '<span style="display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:8px;background:' . e($dot) . '"></span>'
            . e($label) . ($active ? ' <i class="fa fa-check pull-right tw-mt-1"></i>' : '') . '</a></li>';
    };

    $html  = '<div class="dropdown inline-block ccx-status-dd" data-lead-id="' . $lead_id . '">';
    $html .= '<a href="#" class="dropdown-toggle label ccx-lead-status-badge tw-inline-flex tw-items-center tw-gap-1 hover:tw-opacity-80" style="' . $style . '"'
        . ' data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="Change status (needs a call log)">'
        . '<span class="ccx-status-name">' . e($name) . '</span> <i class="fa fa-caret-down"></i></a>';
    $html .= '<ul class="dropdown-menu' . ($context === 'table' ? ' dropdown-menu-right' : '') . '">';
    foreach ($statuses as $s) {
        $html .= $item((int) $s['id'], $s['name'], !empty($s['color']) ? $s['color'] : '#757575', !$lost && !$junk && (int) $s['id'] === (int) $status_id);
    }
    $html .= '<li role="separator" class="divider"></li>';
    if ($lost || $junk) {
        $html .= $item('restore', 'Restore' . ($prev ? ' (' . $prev['name'] . ')' : ''), '#10b981');
    } elseif (!$customer) {
        $html .= $item('lost', _l('lead_lost'), '#ef4444');
        $html .= $item('junk', _l('lead_junk'), '#9ca3af');
    }
    $html .= '</ul></div>' . $sub;

    return $html;
}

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
