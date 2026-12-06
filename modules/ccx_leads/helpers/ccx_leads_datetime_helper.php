<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Date / time display format for the CCX Leads module (Settings → Date & Time).
 *
 * Display only. Date *inputs* (date pickers) keep the CRM's global format,
 * because the CRM parses submitted dates with that format (to_sql_date).
 */

define('CCX_LEADS_DATETIME_OPTION', 'ccx_leads_datetime');

/** PHP date() format => label. 'system' = follow Setup → Settings → Localization. */
function ccx_leads_date_formats()
{
    return [
        'system' => 'Use CRM setting',
        'd-m-Y'  => 'DD-MM-YYYY',
        'd/m/Y'  => 'DD/MM/YYYY',
        'd.m.Y'  => 'DD.MM.YYYY',
        'm-d-Y'  => 'MM-DD-YYYY',
        'm/d/Y'  => 'MM/DD/YYYY',
        'Y-m-d'  => 'YYYY-MM-DD',
        'd M Y'  => 'DD Mon YYYY',
        'M d, Y' => 'Mon DD, YYYY',
    ];
}

function ccx_leads_time_formats()
{
    return [
        'system' => 'Use CRM setting',
        '12'     => '12 hours (02:30 PM)',
        '24'     => '24 hours (14:30)',
    ];
}

/** Saved choice, validated against the lists above. Cached per request. */
function ccx_leads_datetime_settings($fresh = false)
{
    static $s = null;
    if ($s !== null && !$fresh) {
        return $s;
    }
    $saved = json_decode((string) get_option(CCX_LEADS_DATETIME_OPTION), true);
    $saved = is_array($saved) ? $saved : [];

    $date = $saved['date_format'] ?? 'system';
    $time = (string) ($saved['time_format'] ?? 'system');

    return $s = [
        'date_format' => isset(ccx_leads_date_formats()[$date]) ? $date : 'system',
        'time_format' => isset(ccx_leads_time_formats()[$time]) ? $time : 'system',
    ];
}

/** PHP format strings actually used, resolving 'system' to the CRM's options. */
function ccx_leads_datetime_php_formats()
{
    $s    = ccx_leads_datetime_settings();
    $date = $s['date_format'] !== 'system' ? $s['date_format'] : str_replace('%', '', get_current_date_format(true));
    $time = $s['time_format'] !== 'system' ? $s['time_format'] : (get_option('time_format') == 24 ? '24' : '12');

    return ['date' => $date, 'time' => $time === '24' ? 'H:i' : 'h:i A'];
}

function ccx_leads_is_empty_date($value)
{
    return $value === null || $value === '' || strpos((string) $value, '0000-00-00') === 0;
}

/** Date + time, e.g. "06-12-2026 02:30 PM". */
function ccx_dt($value)
{
    if (ccx_leads_is_empty_date($value)) {
        return '';
    }
    $s = ccx_leads_datetime_settings();
    if ($s['date_format'] === 'system' && $s['time_format'] === 'system') {
        return _dt($value); // unchanged CRM behaviour
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return (string) $value;
    }
    $f = ccx_leads_datetime_php_formats();

    return date($f['date'] . ' ' . $f['time'], $ts);
}

/** Date only, e.g. "06-12-2026". */
function ccx_d($value)
{
    if (ccx_leads_is_empty_date($value)) {
        return '';
    }
    if (ccx_leads_datetime_settings()['date_format'] === 'system') {
        return _d($value);
    }
    $ts = strtotime($value);

    return $ts === false ? (string) $value : date(ccx_leads_datetime_php_formats()['date'], $ts);
}
