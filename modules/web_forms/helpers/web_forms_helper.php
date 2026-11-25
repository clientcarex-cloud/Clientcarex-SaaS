<?php

defined('BASEPATH') or exit('No direct script access allowed');

/* ══════════════════════════════ Access ══════════════════════════════ */

/**
 * Web Forms belongs to the MASTER account only (it is the inbox for the
 * ClientcareX marketing site). On a SaaS tenant every entry point — menu,
 * permissions, cron, admin pages, capture endpoint — is switched off, and the
 * module is hidden from the SaaS package/marketplace module lists.
 */
function web_forms_is_tenant()
{
    return function_exists('perfex_saas_is_tenant') && perfex_saas_is_tenant();
}

function web_forms_can($capability = 'view')
{
    if (web_forms_is_tenant()) {
        return false;
    }
    if (is_admin()) {
        return true;
    }

    return staff_can($capability, 'web_forms');
}

/** Unread submissions, for the sidebar badge. Cheap, and never fatal. */
function web_forms_unread_count()
{
    static $count = null;
    if ($count !== null) {
        return $count;
    }
    $CI = &get_instance();
    $t  = db_prefix() . 'web_forms_submissions';
    try {
        $count = (int) $CI->db->where('read_at IS NULL', null, false)->where('status !=', 'spam')->count_all_results($t);
    } catch (Throwable $e) {
        $CI->db->reset_query();
        $count = 0;
    }

    return $count;
}

/* ══════════════════════════════ Lookups ═════════════════════════════ */

function web_forms_statuses()
{
    return [
        'new'       => ['label' => 'New',       'tone' => 'blue'],
        'contacted' => ['label' => 'Contacted', 'tone' => 'amber'],
        'qualified' => ['label' => 'Qualified', 'tone' => 'green'],
        'closed'    => ['label' => 'Closed',    'tone' => 'muted'],
        'spam'      => ['label' => 'Spam',      'tone' => 'red'],
    ];
}

function web_forms_status_badge($status)
{
    $all = web_forms_statuses();
    $s   = $all[$status] ?? ['label' => ucfirst((string) $status), 'tone' => 'muted'];

    return '<span class="wf-badge wf-badge-' . $s['tone'] . '">' . html_escape($s['label']) . '</span>';
}

function web_forms_alert_badge($row)
{
    $map = [
        'sent'    => ['Alert sent', 'green', 'fa-solid fa-check'],
        'pending' => ['Alert pending', 'amber', 'fa-regular fa-clock'],
        'failed'  => ['Alert failed', 'red', 'fa-solid fa-triangle-exclamation'],
        'skipped' => ['No alert', 'muted', 'fa-solid fa-minus'],
    ];
    $s = $map[$row->alert_status] ?? $map['pending'];

    return '<span class="wf-badge wf-badge-' . $s[1] . '" title="' . html_escape((string) $row->alert_error) . '"><i class="' . $s[2] . '"></i> ' . $s[0] . '</span>';
}

/** Friendly names for the website's known forms; anything else is humanised. */
function web_forms_form_label($form, $given = '')
{
    $given = trim((string) $given);
    if ($given !== '') {
        return $given;
    }
    $known = [
        'contact'      => 'Contact enquiry',
        'growth-audit' => 'Growth audit application',
    ];

    return $known[$form] ?? web_forms_humanize($form);
}

function web_forms_humanize($key)
{
    return ucfirst(trim(preg_replace('/[_\-\s]+/', ' ', (string) $key)));
}

/** 12-hour date-time, matching the rest of the Clientcarex modules. */
function web_forms_datetime($dt, $with_year = true)
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);

    return date($with_year ? 'd M Y, g:i A' : 'd M, g:i A', $ts);
}

function web_forms_ago($dt)
{
    $s = time() - strtotime((string) $dt);
    if ($s < 60) {
        return 'just now';
    }
    if ($s < 3600) {
        return floor($s / 60) . ' min ago';
    }
    if ($s < 86400) {
        return floor($s / 3600) . ' h ago';
    }
    if ($s < 86400 * 7) {
        return floor($s / 86400) . ' d ago';
    }

    return date('d M Y', strtotime((string) $dt));
}

function web_forms_capture_url()
{
    return site_url('web_forms/capture');
}

/** Alert recipients from settings, validated and de-duplicated. */
function web_forms_alert_recipients()
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string) get_option('web_forms_alert_emails')) as $e) {
        $e = strtolower(trim($e));
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $out[$e] = $e;
        }
    }

    return array_values($out);
}

/* ═════════════════════════ Field normalisation ══════════════════════ */

/**
 * Turn whatever the sender posted into an ordered [{key,label,value}] list.
 * Accepts the website's own shape ([{key,label,value}, …]) or a plain
 * key => value object (what most no-code tools send).
 */
function web_forms_normalize_fields($raw)
{
    $out = [];
    if (!is_array($raw)) {
        return $out;
    }
    $is_list = array_keys($raw) === range(0, count($raw) - 1);
    foreach ($raw as $k => $item) {
        if ($is_list && is_array($item) && (isset($item['key']) || isset($item['label']))) {
            $key   = (string) ($item['key'] ?? $item['label']);
            $label = (string) ($item['label'] ?? web_forms_humanize($key));
            $value = $item['value'] ?? '';
        } else {
            $key   = (string) $k;
            $label = web_forms_humanize($key);
            $value = $item;
        }
        if (is_array($value)) {
            $value = implode(', ', array_map('strval', array_filter($value, 'is_scalar')));
        }
        $key = substr(preg_replace('/[^A-Za-z0-9_\-]/', '_', $key), 0, 60);
        if ($key === '') {
            continue;
        }
        $out[] = [
            'key'   => $key,
            'label' => mb_substr(trim(strip_tags($label)), 0, 120),
            'value' => mb_substr(str_replace("\r\n", "\n", trim((string) $value)), 0, 10000),
        ];
    }

    return $out;
}

/** Pull the headline contact fields out of the field list by key. */
function web_forms_extract_contact(array $fields)
{
    $by = [];
    foreach ($fields as $f) {
        $by[strtolower($f['key'])] = $f['value'];
    }
    $pick = static function (array $keys) use ($by) {
        foreach ($keys as $k) {
            if (isset($by[$k]) && trim($by[$k]) !== '') {
                return trim($by[$k]);
            }
        }

        return '';
    };

    $name = $pick(['name', 'full_name', 'fullname', 'founder_name', 'your_name', 'contact_name']);
    if ($name === '') {
        $name = trim($pick(['first_name', 'firstname']) . ' ' . $pick(['last_name', 'lastname']));
    }

    return [
        'name'    => mb_substr($name, 0, 191),
        'email'   => mb_substr($pick(['email', 'work_email', 'email_address', 'your_email']), 0, 191),
        'phone'   => mb_substr($pick(['phone', 'mobile', 'phone_number', 'whatsapp', 'tel']), 0, 60),
        'company' => mb_substr($pick(['company', 'company_name', 'business', 'business_name', 'organisation', 'organization']), 0, 191),
        'message' => $pick(['message', 'notes', 'description', 'comments', 'enquiry', 'details']),
    ];
}

/* ═══════════════════════════════ Email ══════════════════════════════ */

/** The alert body: every submitted field, a reply button and a CRM link. */
function web_forms_alert_html($row, array $fields)
{
    $h     = static fn ($s) => html_escape((string) $s);
    $rows  = '';
    $i     = 0;
    foreach ($fields as $f) {
        if ($f['value'] === '') {
            continue;
        }
        $v = $f['value'];
        if (filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $cell = '<a href="mailto:' . $h($v) . '" style="color:#065845;font-weight:600;text-decoration:none">' . $h($v) . '</a>';
        } elseif (preg_match('#^https?://#i', $v)) {
            $cell = '<a href="' . $h($v) . '" style="color:#065845;text-decoration:none">' . $h($v) . '</a>';
        } elseif (in_array(strtolower($f['key']), ['phone', 'mobile', 'whatsapp', 'tel', 'phone_number'], true)) {
            $cell = '<a href="tel:' . $h(preg_replace('/[^0-9+]/', '', $v)) . '" style="color:#065845;font-weight:600;text-decoration:none">' . $h($v) . '</a>';
        } else {
            $cell = nl2br($h($v));
        }
        $bg = $i++ % 2 === 0 ? '#f6f8fb' : '#ffffff';
        $rows .= '<tr><td style="padding:10px 14px;background:' . $bg . ';border-bottom:1px solid #eef2f7;font-size:13px;color:#64748b;font-weight:600;width:38%;vertical-align:top">' . $h($f['label']) . '</td>'
            . '<td style="padding:10px 14px;background:' . $bg . ';border-bottom:1px solid #eef2f7;font-size:14px;color:#0f172a;vertical-align:top">' . $cell . '</td></tr>';
    }

    $btns = '<a href="' . admin_url('web_forms/view/' . $row->id) . '" style="display:inline-block;background:#0a1733;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 22px;border-radius:999px;margin:0 6px 6px 0">Open in CRM</a>';
    if ($row->email) {
        $btns .= '<a href="mailto:' . $h($row->email) . '" style="display:inline-block;background:#16a34a;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 22px;border-radius:999px;margin:0 6px 6px 0">Reply to ' . $h($row->name ?: $row->email) . '</a>';
    }

    $meta = [];
    if ($row->page_url) {
        $meta[] = 'Page: ' . $h($row->page_url);
    }
    if ($row->ip) {
        $meta[] = 'IP: ' . $h($row->ip);
    }
    $meta[] = 'Ref: ' . $h($row->ref);

    return '<div style="font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;max-width:640px;margin:0 auto">'
        . '<div style="background:#0a1733;border-radius:12px 12px 0 0;padding:20px 22px">'
        . '<div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#93c5fd;font-weight:700">' . $h($row->form_label) . '</div>'
        . '<div style="font-size:20px;color:#fff;font-weight:700;margin-top:4px">New website form submission</div>'
        . '<div style="font-size:13px;color:rgba(255,255,255,.7);margin-top:5px">Submitted ' . web_forms_datetime($row->submitted_at) . '</div></div>'
        . '<div style="border:1px solid #e5e7eb;border-top:0;border-radius:0 0 12px 12px;padding:20px 22px;background:#fff">'
        . '<table style="width:100%;border-collapse:collapse;border:1px solid #eef2f7">' . $rows . '</table>'
        . '<div style="margin-top:18px">' . $btns . '</div>'
        . '<p style="margin:16px 0 0;font-size:12px;color:#94a3b8;line-height:1.6">' . implode(' · ', $meta) . '</p>'
        . '</div></div>';
}

/**
 * Send one email through the core mailer, IMMEDIATELY (send(true) skips the
 * email queue — an alert must not wait for cron). Never throws.
 *
 * @return array{0: bool, 1: string} [sent, error]
 */
function web_forms_send_email(array $to, $subject, $html, $reply_to = '')
{
    if (!count($to)) {
        return [false, 'No alert email addresses are set (Web Forms → Settings).'];
    }
    try {
        $CI = &get_instance();
        $CI->load->config('email');
        $CI->load->library('email');

        $template           = new stdClass();
        $template->message  = get_option('email_header') . $html . get_option('email_footer');
        $template->fromname = get_option('companyname') ?: 'Website';
        $template->subject  = $subject;
        $template           = parse_email_template($template);

        $CI->email->clear(true);
        $CI->email->set_newline(config_item('newline'));
        $CI->email->from(get_option('smtp_email'), $template->fromname);
        $CI->email->to(implode(', ', $to));
        if ($reply_to !== '' && filter_var($reply_to, FILTER_VALIDATE_EMAIL)) {
            $CI->email->reply_to($reply_to);
        }
        $CI->email->subject($template->subject);
        $CI->email->message(check_for_links($template->message));
        $CI->email->set_alt_message(strip_html_tags($template->message, '<br/>, <br>, <br />'));

        if ($CI->email->send(true)) {
            return [true, ''];
        }

        $err = trim(preg_replace('/\s+/', ' ', strip_tags((string) $CI->email->print_debugger(['headers']))));

        return [false, mb_substr($err !== '' ? $err : 'The mail server refused the message.', 0, 1000)];
    } catch (Throwable $e) {
        return [false, mb_substr($e->getMessage(), 0, 1000)];
    }
}

/* ═══════════════════════ Website connection file ════════════════════ */

/**
 * Where the website looks for its CRM connection (first one found wins —
 * same order as crm_config() in the website's app/enquiry.php):
 *   1. clientcarex-crm.php in the folder ABOVE the web root (not web-reachable)
 *   2. homepage/storage/crm.php (blocked from the web by .htaccess)
 */
function web_forms_site_config_paths()
{
    $root = rtrim(FCPATH, '/\\');

    return [
        dirname($root) . '/clientcarex-crm.php',
        $root . '/homepage/storage/crm.php',
    ];
}

/**
 * Write (or refresh) the website's connection file so nobody has to copy the
 * key by hand. The CRM and the website share one server, so the CRM just puts
 * the file where the website reads it. Rewritten only when missing or stale.
 *
 * @return array{ok: bool, path: string, error: string}
 */
function web_forms_write_site_config($force = false)
{
    if (web_forms_is_tenant()) {
        return ['ok' => false, 'path' => '', 'error' => 'Master account only.'];
    }
    $key = (string) get_option('web_forms_api_key');
    if ($key === '') {
        return ['ok' => false, 'path' => '', 'error' => 'No key yet.'];
    }

    $body = "<?php\n"
        . "// Written automatically by the CRM (Web Forms module). Do not edit:\n"
        . "// it is regenerated whenever the key changes in Web Forms → Settings.\n"
        . 'return ' . var_export([
            'url'       => site_url('web_forms/capture'),
            'key'       => $key,
            'site_mail' => 'fallback',
            'timeout'   => 8,
        ], true) . ";\n";

    $paths = web_forms_site_config_paths();

    // The website takes the FIRST file that exists, so keep that one current.
    foreach ($paths as $path) {
        if (is_file($path)) {
            if (!$force && @file_get_contents($path) === $body) {
                return ['ok' => true, 'path' => $path, 'error' => ''];
            }
            if (@file_put_contents($path, $body, LOCK_EX) !== false) {
                @chmod($path, 0600);

                return ['ok' => true, 'path' => $path, 'error' => ''];
            }

            return ['ok' => false, 'path' => $path, 'error' => 'Cannot write ' . $path];
        }
    }

    // None exists yet: create the first one we are allowed to.
    foreach ($paths as $path) {
        $dir = dirname($path);
        if (is_dir($dir) && is_writable($dir) && @file_put_contents($path, $body, LOCK_EX) !== false) {
            @chmod($path, 0600);

            return ['ok' => true, 'path' => $path, 'error' => ''];
        }
    }

    return ['ok' => false, 'path' => '', 'error' => 'No writable location for the website connection file (' . implode(' or ', $paths) . ').'];
}
