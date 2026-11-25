<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Web Forms desk — admin/web_forms/...
 *
 *   index              submissions list, filters, stats
 *   view/{id}          one submission: every field, status, notes, alert, lead
 *   status/{id}        POST status change
 *   notes/{id}         POST internal notes
 *   unread/{id}        POST mark as unread
 *   resend/{id}        POST send the alert email again
 *   convert/{id}       POST create a CRM lead
 *   delete/{id}        POST
 *   sync               POST import the website's enquiry log now
 *   settings           alert recipients, key, log path
 *   test_alert         POST send a sample alert
 *   export             CSV of the filtered list
 */
class Web_forms extends AdminController
{
    public function __construct()
    {
        parent::__construct();
        if (web_forms_is_tenant()) {
            show_404(); // master account only
        }
        web_forms_maybe_upgrade_schema();
        if (!web_forms_can('view')) {
            access_denied('web_forms');
        }
        $this->load->model('web_forms/web_forms_model', 'wf');
    }

    private function filters()
    {
        $f = [];
        foreach (['form', 'status', 'from', 'to', 'q'] as $k) {
            $v = trim((string) $this->input->get($k, true));
            if ($v !== '') {
                $f[$k] = $v;
            }
        }

        return $f;
    }

    private function must_post()
    {
        if (strtoupper((string) $this->input->server('REQUEST_METHOD')) !== 'POST') {
            show_404();
        }
    }

    private function back($id = 0)
    {
        redirect(admin_url($id ? 'web_forms/view/' . (int) $id : 'web_forms'));
    }

    /* ═══════════════════════════════ List ════════════════════════════════ */

    public function index()
    {
        $f     = $this->filters();
        $per   = 25;
        $page  = max(1, (int) $this->input->get('page'));
        $total = $this->wf->count_list($f);

        $this->load->view('admin/index', [
            'title'  => _l('web_forms'),
            'active' => 'list',
            'rows'   => $this->wf->get_list($f, $per, ($page - 1) * $per),
            'stats'  => $this->wf->stats(),
            'forms'  => $this->wf->forms(),
            'f'      => $f,
            'page'   => $page,
            'pages'  => max(1, (int) ceil($total / $per)),
            'total'  => $total,
        ]);
    }

    public function view($id = 0)
    {
        $row = $this->wf->get($id);
        if (!$row) {
            set_alert('warning', 'Submission not found.');
            $this->back();
        }
        $this->wf->mark_read($row->id, get_staff_user_id());

        $reader = $row->read_by ? get_staff_full_name($row->read_by) : '';
        $prev   = $this->db->select('id')->where('id <', $row->id)->order_by('id', 'DESC')->limit(1)->get(db_prefix() . 'web_forms_submissions')->row();
        $next   = $this->db->select('id')->where('id >', $row->id)->order_by('id', 'ASC')->limit(1)->get(db_prefix() . 'web_forms_submissions')->row();

        $this->load->view('admin/view', [
            'title'  => $row->form_label . ' — ' . ($row->name ?: $row->email ?: '#' . $row->id),
            'active' => 'list',
            'row'    => $row,
            'fields' => $this->wf->fields($row),
            'reader' => $reader,
            'prev'   => $prev ? (int) $prev->id : 0,
            'next'   => $next ? (int) $next->id : 0,
        ]);
    }

    /* ═════════════════════════════ Actions ═══════════════════════════════ */

    public function status($id = 0)
    {
        $this->must_post();
        if (!web_forms_can('edit')) {
            access_denied('web_forms');
        }
        $status = (string) $this->input->post('status');
        if (isset(web_forms_statuses()[$status]) && $this->wf->get($id)) {
            $this->wf->update_fields($id, ['status' => $status]);
            set_alert('success', 'Status updated.');
        }
        $this->back($id);
    }

    public function notes($id = 0)
    {
        $this->must_post();
        if (!web_forms_can('edit')) {
            access_denied('web_forms');
        }
        if ($this->wf->get($id)) {
            $this->wf->update_fields($id, ['notes' => mb_substr(trim((string) $this->input->post('notes')), 0, 10000)]);
            set_alert('success', 'Notes saved.');
        }
        $this->back($id);
    }

    public function unread($id = 0)
    {
        $this->must_post();
        $this->wf->mark_unread($id);
        set_alert('success', 'Marked as unread.');
        $this->back();
    }

    public function resend($id = 0)
    {
        $this->must_post();
        [$ok, $err] = $this->wf->send_alert($id);
        set_alert($ok ? 'success' : 'danger', $ok ? 'Alert email sent to ' . implode(', ', web_forms_alert_recipients()) . '.' : 'Alert email failed: ' . $err);
        $this->back($id);
    }

    public function convert($id = 0)
    {
        $this->must_post();
        if (!web_forms_can('edit') || !(is_admin() || staff_can('create', 'leads'))) {
            access_denied('leads');
        }
        [$ok, $res] = $this->wf->convert_to_lead($id);
        if ($ok) {
            set_alert('success', 'Lead created.');
            redirect(admin_url('leads/index/' . $res));
        }
        set_alert('danger', $res);
        $this->back($id);
    }

    public function delete($id = 0)
    {
        $this->must_post();
        if (!web_forms_can('delete')) {
            access_denied('web_forms');
        }
        $this->wf->delete($id);
        set_alert('success', 'Submission deleted.');
        $this->back();
    }

    public function sync()
    {
        $this->must_post();
        $r = $this->wf->import_log();
        if ($r['error'] !== '') {
            set_alert('danger', $r['error']);
        } else {
            set_alert('success', $r['imported'] . ' new submission' . ($r['imported'] === 1 ? '' : 's') . ' imported from the website log.');
        }
        redirect(admin_url($this->input->post('return') === 'settings' ? 'web_forms/settings' : 'web_forms'));
    }

    /* ═════════════════════════════ Settings ══════════════════════════════ */

    public function settings()
    {
        if (!is_admin()) {
            access_denied('web_forms');
        }

        if ($this->input->post()) {
            if ($this->input->post('regenerate_key')) {
                update_option('web_forms_api_key', bin2hex(random_bytes(20)));
                $w = web_forms_write_site_config(true);
                set_alert($w['ok'] ? 'success' : 'warning', $w['ok']
                    ? 'New key generated and the website connection file updated.'
                    : 'New key generated, but the website file could not be updated: ' . $w['error']);
                redirect(admin_url('web_forms/settings'));
            }

            $emails = [];
            $bad    = [];
            foreach (preg_split('/[\s,;]+/', (string) $this->input->post('alert_emails')) as $e) {
                $e = trim($e);
                if ($e === '') {
                    continue;
                }
                filter_var($e, FILTER_VALIDATE_EMAIL) ? $emails[] = strtolower($e) : $bad[] = $e;
            }
            $path    = trim((string) $this->input->post('log_path'));
            $oldPath = (string) get_option('web_forms_log_path');

            update_option('web_forms_alert_emails', implode(', ', array_unique($emails)), 0);
            update_option('web_forms_notify_staff', $this->input->post('notify_staff') ? '1' : '0', 0);
            update_option('web_forms_log_sync', $this->input->post('log_sync') ? '1' : '0', 0);
            update_option('web_forms_log_path', $path, 0);
            if ($path !== $oldPath) {
                update_option('web_forms_log_offset', '0', 0);
            }

            set_alert($bad ? 'warning' : 'success', $bad ? 'Saved. Ignored invalid addresses: ' . html_escape(implode(', ', $bad)) : 'Settings saved.');
            redirect(admin_url('web_forms/settings'));
        }

        $site = web_forms_write_site_config();
        $path = (string) get_option('web_forms_log_path');
        $this->load->view('admin/settings', [
            'title'      => _l('web_forms') . ' — Settings',
            'active'     => 'settings',
            'key'        => (string) get_option('web_forms_api_key'),
            'emails'     => (string) get_option('web_forms_alert_emails'),
            'notify'     => get_option('web_forms_notify_staff') === '1',
            'log_sync'   => get_option('web_forms_log_sync') === '1',
            'log_path'   => $path,
            'log_ok'     => $path !== '' && is_file($path) && is_readable($path),
            'last_sync'  => (string) get_option('web_forms_log_last_sync'),
            'smtp_email' => (string) get_option('smtp_email'),
            'mail_protocol' => strtolower((string) get_option('email_protocol')),
            'site'       => $site,
        ]);
    }

    public function test_alert()
    {
        $this->must_post();
        if (!is_admin()) {
            access_denied('web_forms');
        }
        $fake = (object) [
            'id' => 0, 'ref' => 'test', 'form_label' => 'Test alert', 'name' => 'Test Visitor', 'email' => '',
            'company' => '', 'page_url' => site_url(), 'ip' => $this->input->ip_address(), 'submitted_at' => date('Y-m-d H:i:s'),
        ];
        $fields = [
            ['key' => 'name', 'label' => 'Name', 'value' => 'Test Visitor'],
            ['key' => 'message', 'label' => 'Message', 'value' => 'This is a test alert from Web Forms. If you can read it, alerts are working.'],
        ];
        [$ok, $err] = web_forms_send_email(web_forms_alert_recipients(), 'Web Forms test alert', web_forms_alert_html($fake, $fields));
        $smtp = strtolower((string) get_option('email_protocol')) === 'smtp';
        set_alert($ok ? ($smtp ? 'success' : 'warning') : 'danger', $ok
            ? ($smtp
                ? 'Test alert sent to ' . implode(', ', web_forms_alert_recipients()) . ' through SMTP.'
                : 'Handed to PHP mail() only — the server queued it but delivery is NOT confirmed. Switch Setup → Settings → Email to SMTP.')
            : 'Test alert failed: ' . $err);
        redirect(admin_url('web_forms/settings'));
    }

    /* ═════════════════════════════ Export ════════════════════════════════ */

    public function export()
    {
        $rows = $this->wf->get_list($this->filters(), 50000, 0);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="web-forms-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8 with a BOM
        fputcsv($out, ['ID', 'Submitted', 'Form', 'Name', 'Email', 'Phone', 'Company', 'Status', 'Message', 'All fields', 'Page', 'IP', 'Alert', 'Lead ID']);
        foreach ($rows as $r) {
            $all = [];
            foreach ($this->wf->fields($r) as $fl) {
                if ($fl['value'] !== '') {
                    $all[] = $fl['label'] . ': ' . $fl['value'];
                }
            }
            fputcsv($out, array_map(fn ($v) => $this->csv_safe($v), [
                $r->id, $r->submitted_at, $r->form_label, $r->name, $r->email, $r->phone, $r->company,
                web_forms_statuses()[$r->status]['label'] ?? $r->status, $r->message, implode(' | ', $all),
                $r->page_url, $r->ip, $r->alert_status, $r->lead_id,
            ]));
        }
        fclose($out);
        exit;
    }

    /** Stop a submitted value like "=HYPERLINK(…)" running as a formula in Excel. */
    private function csv_safe($v)
    {
        $v = (string) $v;

        // "+91 98765 43210" is a phone number, not a formula — only guard
        // + and - when what follows is not purely a number.
        $risky = preg_match('/^[=@\t\r]/', $v) || preg_match('/^[+\-](?![\d\s().\-]+$)/', $v);

        return $risky ? "'" . $v : $v;
    }
}
