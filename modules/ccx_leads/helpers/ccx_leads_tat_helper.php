<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Call-log TAT (turnaround time) rules for CCX Leads.
 *
 *  - "First call" rule:  a lead in one of the configured statuses (default "New")
 *    must get its first call log within N minutes (default 15) of being received.
 *  - "Follow-up" rule:   a lead in one of the configured statuses (default "Qualified")
 *    must get a call log at least every N hours (default 8). The clock starts when the
 *    lead moved into the status, and restarts on every call log.
 *
 * A "call log" is a lead note (tblnotes, rel_type = 'lead'); the Call Logs tab of the
 * lead pop-up writes there. All times are compared in PHP, never against SQL NOW(),
 * because the app timezone and the DB server timezone can differ.
 */

define('CCX_LEADS_TAT_OPTION', 'ccx_leads_tat');

/** Status ids whose name matches one of $names (case-insensitive). */
function ccx_leads_tat_status_ids_by_name(array $names)
{
    static $statuses = null;
    if ($statuses === null) {
        $statuses = get_instance()->db->select('id, name')->get(db_prefix() . 'leads_status')->result_array();
    }
    $names = array_map('mb_strtolower', $names);
    $ids   = [];
    foreach ($statuses as $s) {
        if (in_array(mb_strtolower(trim($s['name'])), $names, true)) {
            $ids[] = (int) $s['id'];
        }
    }

    return $ids;
}

function ccx_leads_tat_defaults()
{
    return [
        'enabled'             => 1,
        'new_status_ids'      => ccx_leads_tat_status_ids_by_name(['new']),
        'new_minutes'         => 15,
        'followup_status_ids' => ccx_leads_tat_status_ids_by_name(['qualified']),
        'followup_hours'      => 8,
    ];
}

/** Saved settings merged over defaults, normalised. Cached per request. */
function ccx_leads_tat_settings($fresh = false)
{
    static $settings = null;
    if ($settings !== null && !$fresh) {
        return $settings;
    }

    $saved = json_decode((string) get_option(CCX_LEADS_TAT_OPTION), true);
    $s     = array_merge(ccx_leads_tat_defaults(), is_array($saved) ? $saved : []);

    $s['enabled']             = (int) !empty($s['enabled']);
    $s['new_status_ids']      = array_values(array_filter(array_map('intval', (array) $s['new_status_ids'])));
    $s['followup_status_ids'] = array_values(array_filter(array_map('intval', (array) $s['followup_status_ids'])));
    $s['new_minutes']         = max(1, (int) $s['new_minutes']);
    $s['followup_hours']      = max(1, (int) $s['followup_hours']);

    return $settings = $s;
}

/**
 * First / last call-log time for each lead id.
 *
 * @return array [lead_id => ['first' => 'Y-m-d H:i:s', 'last' => 'Y-m-d H:i:s']]
 */
function ccx_leads_tat_note_stats(array $lead_ids)
{
    $lead_ids = array_values(array_unique(array_filter(array_map('intval', $lead_ids))));
    if (!$lead_ids) {
        return [];
    }

    $rows = get_instance()->db
        ->select('rel_id, MIN(dateadded) as first_at, MAX(dateadded) as last_at')
        ->where('rel_type', 'lead')
        ->where_in('rel_id', $lead_ids)
        ->group_by('rel_id')
        ->get(db_prefix() . 'notes')
        ->result_array();

    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['rel_id']] = ['first' => $r['first_at'], 'last' => $r['last_at']];
    }

    return $out;
}

/** "7m", "2h 05m", "3d 4h" */
function ccx_leads_tat_duration($seconds)
{
    $m = (int) floor(abs($seconds) / 60);
    if ($m < 60) {
        return $m . 'm';
    }
    $h = (int) floor($m / 60);
    if ($h < 24) {
        return $h . 'h ' . str_pad($m % 60, 2, '0', STR_PAD_LEFT) . 'm';
    }

    return floor($h / 24) . 'd ' . ($h % 24) . 'h';
}

/**
 * TAT state of one lead.
 *
 * @param array $lead  needs id, status, dateadded, last_status_change, junk, lost
 * @param array $stats row from ccx_leads_tat_note_stats() for this lead, or null
 *
 * @return array|null null when no rule applies; otherwise
 *   rule      'new' | 'followup'
 *   state     'overdue' | 'due' | 'ok' | 'late'
 *   remaining seconds to the deadline (negative = overdue), null once the rule is settled
 *   window    rule length in seconds
 *   text      short label
 */
function ccx_leads_tat_state(array $lead, $stats = null, $now = null)
{
    $s = ccx_leads_tat_settings();
    if (!$s['enabled'] || !empty($lead['junk']) || !empty($lead['lost'])) {
        return null;
    }

    $now    = $now ?: time();
    $status = (int) $lead['status'];
    $first  = !empty($stats['first']) ? strtotime($stats['first']) : null;
    $last   = !empty($stats['last']) ? strtotime($stats['last']) : null;

    if (in_array($status, $s['new_status_ids'], true)) {
        $window   = $s['new_minutes'] * 60;
        $received = strtotime($lead['dateadded']);
        $deadline = $received + $window;

        if ($first && $first >= $received - 60) {
            $took = $first - $received;

            return $first <= $deadline
                ? ['rule' => 'new', 'state' => 'ok', 'remaining' => null, 'window' => $window, 'text' => 'Called in ' . ccx_leads_tat_duration($took)]
                : ['rule' => 'new', 'state' => 'late', 'remaining' => null, 'window' => $window, 'text' => 'Called after ' . ccx_leads_tat_duration($took)];
        }

        $remaining = $deadline - $now;

        return $remaining > 0
            ? ['rule' => 'new', 'state' => 'due', 'remaining' => $remaining, 'window' => $window, 'text' => 'Call within ' . ccx_leads_tat_duration($remaining)]
            : ['rule' => 'new', 'state' => 'overdue', 'remaining' => $remaining, 'window' => $window, 'text' => 'No call · ' . ccx_leads_tat_duration($remaining) . ' late'];
    }

    if (in_array($status, $s['followup_status_ids'], true)) {
        $window    = $s['followup_hours'] * 3600;
        $entered   = strtotime(!empty($lead['last_status_change']) ? $lead['last_status_change'] : $lead['dateadded']);
        $anchor    = max($entered, (int) $last);
        $remaining = $anchor + $window - $now;

        if ($remaining <= 0) {
            return ['rule' => 'followup', 'state' => 'overdue', 'remaining' => $remaining, 'window' => $window, 'text' => 'Call overdue ' . ccx_leads_tat_duration($remaining)];
        }
        // last quarter of the window = due soon
        if ($remaining <= $window / 4) {
            return ['rule' => 'followup', 'state' => 'due', 'remaining' => $remaining, 'window' => $window, 'text' => 'Call due in ' . ccx_leads_tat_duration($remaining)];
        }

        return ['rule' => 'followup', 'state' => 'ok', 'remaining' => $remaining, 'window' => $window, 'text' => 'Next call in ' . ccx_leads_tat_duration($remaining)];
    }

    return null;
}

/** Badge shown under the lead name (table) and on kanban cards. JS keeps it ticking. */
function ccx_leads_tat_badge($tat)
{
    if (!$tat) {
        return '';
    }
    $icon  = $tat['state'] === 'overdue' ? 'fa-solid fa-triangle-exclamation' : ($tat['rule'] === 'new' ? 'fa-solid fa-phone' : 'fa-regular fa-clock');
    $title = $tat['rule'] === 'new'
        ? 'First call log due within ' . ccx_leads_tat_duration($tat['window']) . ' of receiving the lead'
        : 'A call log is due every ' . ccx_leads_tat_duration($tat['window']);
    $attrs = ' data-tat-rule="' . $tat['rule'] . '" data-tat-window="' . (int) $tat['window'] . '"';
    if ($tat['remaining'] !== null) {
        $attrs .= ' data-tat-remaining="' . (int) $tat['remaining'] . '"';
    }

    return '<span class="ccx-tat-badge ccx-tat-' . $tat['state'] . '"' . $attrs . ' title="' . e($title) . '">'
        . '<i class="' . $icon . '"></i> <span class="ccx-tat-text">' . e($tat['text']) . '</span></span>';
}

/**
 * SQL condition (no leading AND) matching leads whose TAT is overdue right now,
 * or '' when TAT is off / no status is configured. Only ints and PHP-built
 * timestamps are interpolated.
 */
function ccx_leads_tat_overdue_sql($now = null)
{
    $s = ccx_leads_tat_settings();
    if (!$s['enabled']) {
        return '';
    }

    $now   = $now ?: time();
    $l     = db_prefix() . 'leads';
    $n     = db_prefix() . 'notes';
    $parts = [];

    if ($s['new_status_ids']) {
        $cut     = date('Y-m-d H:i:s', $now - $s['new_minutes'] * 60);
        $parts[] = "({$l}.status IN (" . implode(',', $s['new_status_ids']) . ") AND {$l}.dateadded <= '{$cut}'"
            . " AND NOT EXISTS (SELECT 1 FROM {$n} WHERE {$n}.rel_type = 'lead' AND {$n}.rel_id = {$l}.id))";
    }
    if ($s['followup_status_ids']) {
        $cut     = date('Y-m-d H:i:s', $now - $s['followup_hours'] * 3600);
        $parts[] = "({$l}.status IN (" . implode(',', $s['followup_status_ids']) . ")"
            . " AND GREATEST(COALESCE({$l}.last_status_change, {$l}.dateadded),"
            . " COALESCE((SELECT MAX({$n}.dateadded) FROM {$n} WHERE {$n}.rel_type = 'lead' AND {$n}.rel_id = {$l}.id), '1970-01-01')) <= '{$cut}')";
    }

    return $parts ? '(' . implode(' OR ', $parts) . ')' : '';
}

/* ---------- Quick answers for the call log box ---------- */

define('CCX_LEADS_CALL_PRESETS_OPTION', 'ccx_leads_call_presets');

function ccx_leads_call_presets_defaults()
{
    return [
        'Not responding, so I sent my intro on WhatsApp',
        'Busy on another call, so I sent my intro on WhatsApp',
        'Not able to call on international number, chatting on WhatsApp',
        'Asked to call back later, I will follow up',
        'Asked me to share details, I shared them and will follow up',
        'Cut the call, chatting on WhatsApp',
        'Switched off / not reachable, will try again later',
        'Interested, will schedule a site visit',
        'Not interested',
        'Wrong number',
    ];
}

/** Admin-edited list (Settings → Call Mgmt), or the defaults when never saved. */
function ccx_leads_call_presets()
{
    $saved = get_option(CCX_LEADS_CALL_PRESETS_OPTION);
    if ($saved === '' || $saved === null) {
        return ccx_leads_call_presets_defaults();
    }
    $list = json_decode($saved, true);

    return is_array($list) ? $list : ccx_leads_call_presets_defaults();
}

/** Clean a newline-separated list typed in settings: trimmed, de-duplicated, max 50 × 255 chars. */
function ccx_leads_clean_call_presets($text)
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
        $line = trim(preg_replace('/^\s*\d+[.)]\s*/', '', $line)); // drop "1. " numbering
        if ($line !== '' && !in_array($line, $out, true)) {
            $out[] = mb_substr($line, 0, 255);
        }
    }

    return array_slice($out, 0, 50);
}
