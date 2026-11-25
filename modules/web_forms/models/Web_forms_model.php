<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Web_forms_model extends App_Model
{
    /** Alert retries stop after this many tries, or once a row is this old. */
    const MAX_ALERT_ATTEMPTS = 6;
    const ALERT_RETRY_HOURS  = 72;
    /** Log rows newer than this, that the website failed to email, get a CRM alert on import. */
    const LOG_ALERT_HOURS    = 48;

    private $t;

    public function __construct()
    {
        parent::__construct();
        $this->t = db_prefix() . 'web_forms_submissions';
    }

    /* ═════════════════════════════ Capture ══════════════════════════════ */

    /**
     * Store one submission. Idempotent on `ref`: a retried delivery, or the
     * log import seeing a row the website already pushed, returns the
     * existing id instead of creating a duplicate.
     *
     * @param array  $in     ref, form, form_label, fields, page_url, referrer, ip,
     *                       user_agent, submitted_at, site_mailed
     * @param string $source push | log
     * @param bool   $alert  queue an alert for this row
     * @return array{id: int, duplicate: bool}
     */
    public function capture(array $in, $source = 'push', $alert = true)
    {
        $ref = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($in['ref'] ?? ''));
        $ref = $ref !== '' ? substr($ref, 0, 64) : 'wf-' . bin2hex(random_bytes(10));

        $existing = $this->db->select('id')->where('ref', $ref)->get($this->t)->row();
        if ($existing) {
            return ['id' => (int) $existing->id, 'duplicate' => true];
        }

        $fields  = web_forms_normalize_fields($in['fields'] ?? []);
        $contact = web_forms_extract_contact($fields);
        $form    = substr(preg_replace('/[^a-z0-9_\-]/', '-', strtolower(trim((string) ($in['form'] ?? 'contact')))), 0, 60) ?: 'contact';
        $now     = date('Y-m-d H:i:s');

        $submitted = $now;
        if (!empty($in['submitted_at']) && ($ts = strtotime((string) $in['submitted_at'])) !== false) {
            // Never in the future, whatever clock the sender has.
            $submitted = date('Y-m-d H:i:s', min($ts, time()));
        }

        $site_mailed = null;
        if (array_key_exists('site_mailed', $in) && $in['site_mailed'] !== null && $in['site_mailed'] !== '') {
            $site_mailed = filter_var($in['site_mailed'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }

        $cut = static fn ($v, $n) => mb_substr(trim((string) $v), 0, $n);

        $row = [
            'ref'          => $ref,
            'form'         => $form,
            'form_label'   => $cut(web_forms_form_label($form, $in['form_label'] ?? ''), 120),
            'name'         => $contact['name'] ?: null,
            'email'        => $contact['email'] ?: null,
            'phone'        => $contact['phone'] ?: null,
            'company'      => $contact['company'] ?: null,
            'message'      => $contact['message'] !== '' ? $contact['message'] : null,
            'fields'       => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'page_url'     => $cut($in['page_url'] ?? '', 500) ?: null,
            'referrer'     => $cut($in['referrer'] ?? '', 500) ?: null,
            'ip'           => $cut($in['ip'] ?? '', 64) ?: null,
            'user_agent'   => $cut($in['user_agent'] ?? '', 500) ?: null,
            'source'       => $source === 'log' ? 'log' : 'push',
            'site_mailed'  => $site_mailed,
            'status'       => 'new',
            'alert_status' => $alert ? 'pending' : 'skipped',
            'submitted_at' => $submitted,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        if (!$this->db->insert($this->t, $row)) {
            // Lost a race against a parallel delivery of the same ref.
            $existing = $this->db->select('id')->where('ref', $ref)->get($this->t)->row();
            if ($existing) {
                return ['id' => (int) $existing->id, 'duplicate' => true];
            }
            throw new RuntimeException('Could not store the submission.');
        }
        $id = (int) $this->db->insert_id();

        if ($alert) {
            $this->notify_staff($id);
        }

        return ['id' => $id, 'duplicate' => false];
    }

    /* ═════════════════════════════ Alerts ═══════════════════════════════ */

    /** Email the alert for one row and record the outcome. */
    public function send_alert($id)
    {
        $row = $this->get($id);
        if (!$row) {
            return [false, 'Submission not found.'];
        }
        $fields = $this->fields($row);

        $subject = 'New ' . $row->form_label . ' — ' . ($row->name ?: ($row->email ?: 'website visitor'))
            . ($row->company ? ' (' . $row->company . ')' : '');

        [$ok, $err] = web_forms_send_email(
            web_forms_alert_recipients(),
            $subject,
            web_forms_alert_html($row, $fields),
            (string) $row->email
        );

        $this->db->set('alert_attempts', 'alert_attempts + 1', false)
            ->where('id', (int) $id)
            ->update($this->t, [
                'alert_status'  => $ok ? 'sent' : 'failed',
                'alert_error'   => $ok ? null : $err,
                'alert_sent_at' => $ok ? date('Y-m-d H:i:s') : $row->alert_sent_at,
            ]);

        return [$ok, $err];
    }

    /** Cron: deliver pending alerts and retry failed ones (bounded). */
    public function retry_alerts($limit = 20)
    {
        $since = date('Y-m-d H:i:s', time() - self::ALERT_RETRY_HOURS * 3600);
        // A push sends its own alert right after answering; give it a minute
        // before cron treats the row as stuck, so the two never double-send.
        $settle = date('Y-m-d H:i:s', time() - 60);

        $rows = $this->db->select('id')
            ->where_in('alert_status', ['pending', 'failed'])
            ->where('alert_attempts <', self::MAX_ALERT_ATTEMPTS)
            ->where('created_at >=', $since)
            ->where('created_at <=', $settle)
            ->order_by('id', 'ASC')
            ->limit($limit)
            ->get($this->t)->result();

        $sent = 0;
        foreach ($rows as $r) {
            [$ok] = $this->send_alert($r->id);
            $sent += $ok ? 1 : 0;
        }

        return $sent;
    }

    /** In-app (bell) notification to admins and staff who can see Web Forms. */
    private function notify_staff($id)
    {
        if (get_option('web_forms_notify_staff') !== '1') {
            return;
        }
        $row = $this->get($id);
        if (!$row) {
            return;
        }
        $msg   = 'New ' . $row->form_label . ': ' . ($row->name ?: ($row->email ?: 'website visitor')) . ($row->company ? ' (' . $row->company . ')' : '');
        $staff = $this->db->select('staffid, admin')->where('active', 1)->get(db_prefix() . 'staff')->result();
        $ids   = [];
        foreach ($staff as $s) {
            if ((int) $s->admin === 1 || staff_can('view', 'web_forms', (int) $s->staffid)) {
                if (add_notification([
                    'description' => $msg,
                    'touserid'    => (int) $s->staffid,
                    'fromcompany' => 1,
                    'fromuserid'  => 0,
                    'link'        => 'web_forms/view/' . $id,
                ])) {
                    $ids[] = (int) $s->staffid;
                }
            }
        }
        if (count($ids) && function_exists('pusher_trigger_notification')) {
            pusher_trigger_notification($ids);
        }
    }

    /* ═══════════════════════════ Log import ═════════════════════════════ */

    /**
     * Import the website's own enquiry log (one JSON object per line).
     *
     * The website appends every submission to this file whether or not its
     * mail or the push to this CRM worked, so reading it closes every gap.
     * Reading resumes from a stored byte offset; a file that shrank (rotated
     * or replaced) is read again from the top — `ref` de-duplication makes
     * that harmless.
     *
     * @return array{imported: int, skipped: int, error: string}
     */
    public function import_log($path = null)
    {
        $path = $path ?? trim((string) get_option('web_forms_log_path'));
        $out  = ['imported' => 0, 'skipped' => 0, 'error' => ''];

        if ($path === '') {
            $out['error'] = 'No log file path is set.';

            return $out;
        }
        if (!is_file($path) || !is_readable($path)) {
            $out['error'] = 'Log file not found or not readable: ' . $path;

            return $out;
        }

        $size   = (int) filesize($path);
        $offset = (int) get_option('web_forms_log_offset');
        if ($offset > $size) {
            $offset = 0;
        }

        $fh = fopen($path, 'rb');
        if (!$fh) {
            $out['error'] = 'Could not open ' . $path;

            return $out;
        }
        fseek($fh, $offset);

        $max = 500; // keep one cron run short; the next run continues
        while ($max-- > 0 && ($line = fgets($fh)) !== false) {
            if (substr($line, -1) !== "\n") {
                break; // half-written last line: leave it for the next run
            }
            $offset += strlen($line);
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $data = json_decode($line, true);
            if (!is_array($data)) {
                $out['skipped']++;
                continue;
            }
            $res = $this->import_log_row($data, $line);
            $res ? $out['imported']++ : $out['skipped']++;
        }
        fclose($fh);

        update_option('web_forms_log_offset', (string) $offset, 0);
        update_option('web_forms_log_last_sync', date('Y-m-d H:i:s'), 0);

        return $out;
    }

    /** @return bool true when a new row was created */
    private function import_log_row(array $data, $line)
    {
        // Log bookkeeping, not form answers. Visitor details sit under 'meta'
        // because a form may well have its own field called "referrer".
        $skip = ['ref', 'form', 'form_label', 'mailed', 'via', 'to', 'at', 'mail_error', 'crm', 'crm_error', 'labels', 'meta'];
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        $labels = is_array($data['labels'] ?? null) ? $data['labels'] : [];
        $fields = [];
        foreach ($data as $k => $v) {
            if (in_array($k, $skip, true)) {
                continue;
            }
            $fields[] = ['key' => $k, 'label' => $labels[$k] ?? web_forms_humanize($k), 'value' => is_array($v) ? implode(', ', $v) : (string) $v];
        }

        $at     = !empty($data['at']) ? strtotime((string) $data['at']) : false;
        $mailed = array_key_exists('mailed', $data) ? (bool) $data['mailed'] : null;
        // Alert only for recent rows nobody was told about: history imported
        // on the first sync, or rows the website already emailed, stay quiet.
        $alert = $mailed === false && $at && $at >= time() - self::LOG_ALERT_HOURS * 3600;

        $res = $this->capture([
            'ref'          => !empty($data['ref']) ? (string) $data['ref'] : 'log-' . sha1($line),
            'form'         => (string) ($data['form'] ?? 'contact'),
            'form_label'   => (string) ($data['form_label'] ?? ''),
            'fields'       => $fields,
            'page_url'     => (string) ($meta['page_url'] ?? ''),
            'referrer'     => (string) ($meta['referrer'] ?? ''),
            'ip'           => (string) ($meta['ip'] ?? ''),
            'user_agent'   => (string) ($meta['user_agent'] ?? ''),
            'submitted_at' => $at ? date('Y-m-d H:i:s', $at) : null,
            'site_mailed'  => $mailed,
        ], 'log', $alert);

        // No push is racing a log row, so there is nothing to wait for.
        if ($alert && !$res['duplicate']) {
            $this->send_alert($res['id']);
        }

        return !$res['duplicate'];
    }

    /* ═════════════════════════════ Reading ══════════════════════════════ */

    public function get($id)
    {
        return $this->db->where('id', (int) $id)->get($this->t)->row();
    }

    /** Field list for display; falls back to the headline columns. */
    public function fields($row)
    {
        $f = json_decode((string) $row->fields, true);
        if (is_array($f) && count($f)) {
            return $f;
        }
        $out = [];
        foreach (['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'company' => 'Company', 'message' => 'Message'] as $k => $l) {
            if (!empty($row->$k)) {
                $out[] = ['key' => $k, 'label' => $l, 'value' => $row->$k];
            }
        }

        return $out;
    }

    private function apply_filters(array $f)
    {
        if (!empty($f['form'])) {
            $this->db->where('form', $f['form']);
        }
        if (!empty($f['status'])) {
            if ($f['status'] === 'unread') {
                $this->db->where('read_at IS NULL', null, false)->where('status !=', 'spam');
            } elseif ($f['status'] === 'alert_failed') {
                $this->db->where('alert_status', 'failed');
            } else {
                $this->db->where('status', $f['status']);
            }
        } else {
            $this->db->where('status !=', 'spam');
        }
        if (!empty($f['from'])) {
            $this->db->where('submitted_at >=', date('Y-m-d 00:00:00', strtotime($f['from'])));
        }
        if (!empty($f['to'])) {
            $this->db->where('submitted_at <=', date('Y-m-d 23:59:59', strtotime($f['to'])));
        }
        if (!empty($f['q'])) {
            $q = $f['q'];
            $this->db->group_start()
                ->like('name', $q)->or_like('email', $q)->or_like('phone', $q)
                ->or_like('company', $q)->or_like('message', $q)->or_like('fields', $q)->or_like('ref', $q)
                ->group_end();
        }
    }

    public function count_list(array $f)
    {
        $this->apply_filters($f);

        return (int) $this->db->count_all_results($this->t);
    }

    public function get_list(array $f, $limit = 25, $offset = 0)
    {
        $this->apply_filters($f);

        return $this->db->order_by('submitted_at', 'DESC')->order_by('id', 'DESC')
            ->limit($limit, $offset)->get($this->t)->result();
    }

    public function forms()
    {
        return $this->db->select('form, MAX(form_label) AS form_label, COUNT(*) AS n', false)
            ->group_by('form')->order_by('n', 'DESC')->get($this->t)->result();
    }

    public function stats()
    {
        $today = date('Y-m-d 00:00:00');
        $week  = date('Y-m-d 00:00:00', strtotime('-6 days'));
        $month = date('Y-m-01 00:00:00');
        $r = $this->db->query(
            "SELECT
                SUM(status != 'spam') AS total,
                SUM(read_at IS NULL AND status != 'spam') AS unread,
                SUM(submitted_at >= ? AND status != 'spam') AS today,
                SUM(submitted_at >= ? AND status != 'spam') AS week,
                SUM(submitted_at >= ? AND status != 'spam') AS month,
                SUM(alert_status = 'failed') AS alert_failed
             FROM {$this->t}",
            [$today, $week, $month]
        )->row_array();

        return array_map('intval', $r ?: []);
    }

    /* ═════════════════════════════ Writing ══════════════════════════════ */

    public function mark_read($id, $staff_id)
    {
        $this->db->where('id', (int) $id)->where('read_at IS NULL', null, false)
            ->update($this->t, ['read_at' => date('Y-m-d H:i:s'), 'read_by' => (int) $staff_id]);
    }

    public function mark_unread($id)
    {
        $this->db->where('id', (int) $id)->update($this->t, ['read_at' => null, 'read_by' => null]);
    }

    public function update_fields($id, array $data)
    {
        $data['updated_at'] = date('Y-m-d H:i:s');

        return $this->db->where('id', (int) $id)->update($this->t, $data);
    }

    public function delete($id)
    {
        return $this->db->where('id', (int) $id)->delete($this->t);
    }

    /**
     * Create a core CRM lead from a submission (staff session required, as
     * Leads_model::add() stamps addedfrom from it). Fires `lead_created`, so
     * modules listening on new leads pick it up too.
     */
    public function convert_to_lead($id)
    {
        $row = $this->get($id);
        if (!$row) {
            return [false, 'Submission not found.'];
        }
        if ($row->lead_id && $this->db->where('id', (int) $row->lead_id)->count_all_results(db_prefix() . 'leads')) {
            return [true, (int) $row->lead_id];
        }

        $status = (int) get_option('leads_default_status');
        if (!$status) {
            $s      = $this->db->select('id')->order_by('statusorder', 'ASC')->limit(1)->get(db_prefix() . 'leads_status')->row();
            $status = $s ? (int) $s->id : 0;
        }
        $source = (int) get_option('leads_default_source');
        if (!$source) {
            $s      = $this->db->select('id')->order_by('id', 'ASC')->limit(1)->get(db_prefix() . 'leads_sources')->row();
            $source = $s ? (int) $s->id : 0;
        }
        if (!$status || !$source) {
            return [false, 'Set up at least one lead status and lead source first (Setup → Leads).'];
        }

        // Every field goes into the description so nothing is lost in the move.
        $lines = [$row->form_label . ' — submitted ' . web_forms_datetime($row->submitted_at), ''];
        foreach ($this->fields($row) as $f) {
            if ($f['value'] !== '') {
                $lines[] = $f['label'] . ': ' . $f['value'];
            }
        }
        $website = '';
        foreach ($this->fields($row) as $f) {
            if (in_array(strtolower($f['key']), ['company_website', 'website_url', 'url'], true) && $f['value'] !== '') {
                $website = $f['value'];
            }
        }

        $this->load->model('leads_model');
        $lead_id = $this->leads_model->add([
            'name'        => $row->name ?: ($row->email ?: 'Website visitor'),
            'email'       => (string) $row->email,
            'phonenumber' => (string) $row->phone,
            'company'     => (string) $row->company,
            'website'     => $website,
            'description' => implode("\n", $lines),
            'address'     => '',
            'status'      => $status,
            'source'      => $source,
            'assigned'    => get_staff_user_id(),
        ]);
        if (!$lead_id) {
            return [false, 'The lead could not be created.'];
        }

        $this->update_fields($id, ['lead_id' => (int) $lead_id, 'status' => $row->status === 'new' ? 'qualified' : $row->status]);

        return [true, (int) $lead_id];
    }
}
