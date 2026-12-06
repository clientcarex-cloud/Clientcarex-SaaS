<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Meta Conversions — the outbox, the payload builder and the Lead Ads import.
 *
 * Flow:
 *   CRM hook (lead created / status changed / lost / junk / converted)
 *     → queue()          one row per (lead, Meta event name), INSERT IGNORE
 *     → flush()          end of the same request, and every cron pass
 *     → build_event()    lead + Meta identifiers → Conversions API event
 *     → POST /{dataset}/events, batched; failures retried with back-off.
 *
 * Events are built at send time, not queue time: by then whatever created the
 * lead (Lead Sync, this module's own import, a web form) has finished writing
 * the Meta lead ID, so the queue order of hooks does not matter.
 */
class Meta_capi_model extends App_Model
{
    const MAX_ATTEMPTS = 6;
    const MAX_AGE      = 604800; // Meta rejects server events older than 7 days

    private $p;

    public function __construct()
    {
        parent::__construct();
        $this->p = db_prefix();
    }

    private function graph()
    {
        require_once module_dir_path(META_CAPI_MODULE_NAME, 'libraries/Meta_capi_graph.php');

        return new Meta_capi_graph();
    }

    /* ═══════════════════════ Meta identifiers per lead ═══════════════════ */

    public function meta_row($lead_id)
    {
        return $this->db->where('lead_id', (int) $lead_id)->get($this->p . 'meta_capi_leads')->row();
    }

    /**
     * Upsert what we know about a lead on Meta's side. Empty values never
     * overwrite filled ones, so a later, poorer source cannot erase the
     * Meta lead ID an earlier one supplied.
     */
    public function save_meta($lead_id, array $data, $origin = '')
    {
        $lead_id = (int) $lead_id;
        if (!$lead_id) {
            return;
        }

        $allowed = ['meta_lead_id', 'page_id', 'form_id', 'form_name', 'ad_id', 'ad_name', 'adset_name',
            'campaign_id', 'campaign_name', 'platform', 'is_organic', 'fbc', 'fbp', 'client_ip', 'client_ua',
            'source_url', 'meta_created_at'];
        $limits = ['client_ua' => 500, 'source_url' => 500, 'fbc' => 255, 'fbp' => 255];

        $clean = [];
        foreach ($allowed as $key) {
            if (!isset($data[$key]) || $data[$key] === '' || $data[$key] === null) {
                continue;
            }
            $value       = $key === 'is_organic' ? (int) (bool) $data[$key] : (string) $data[$key];
            $clean[$key] = is_string($value) ? mb_substr($value, 0, $limits[$key] ?? 191) : $value;
        }
        if (isset($clean['meta_lead_id'])) {
            $clean['meta_lead_id'] = meta_capi_clean_lead_id($clean['meta_lead_id']);
            if ($clean['meta_lead_id'] === '') {
                unset($clean['meta_lead_id']);
            }
        }

        $now      = date('Y-m-d H:i:s');
        $existing = $this->meta_row($lead_id);

        if ($existing) {
            if (!count($clean)) {
                return;
            }
            if ($existing->origin === '' && $origin !== '') {
                $clean['origin'] = $origin;
            }
            $clean['updated_at'] = $now;
            $this->db->where('lead_id', $lead_id)->update($this->p . 'meta_capi_leads', $clean);

            return;
        }

        if (!count($clean)) {
            return;
        }
        $clean['lead_id']    = $lead_id;
        $clean['origin']     = $origin;
        $clean['created_at'] = $now;
        $clean['updated_at'] = $now;
        $this->db->insert($this->p . 'meta_capi_leads', $clean);
    }

    public function lead_by_meta_id($meta_lead_id)
    {
        $meta_lead_id = meta_capi_clean_lead_id($meta_lead_id);
        if ($meta_lead_id === '') {
            return 0;
        }
        $row = $this->db->select('m.lead_id')
            ->from($this->p . 'meta_capi_leads m')
            ->join($this->p . 'leads l', 'l.id = m.lead_id', 'inner')
            ->where('m.meta_lead_id', $meta_lead_id)
            ->get()->row();

        return $row ? (int) $row->lead_id : 0;
    }

    /**
     * Fill in a Meta lead ID from wherever this CRM may already hold it — the
     * custom field picked in settings, or a "Lead ID: …" line in the notes.
     */
    public function discover_lead_id($lead)
    {
        $field = (int) meta_capi_opt('meta_capi_lead_id_field');
        if ($field) {
            $row = $this->db->select('value')->where(['relid' => (int) $lead->id, 'fieldid' => $field, 'fieldto' => 'leads'])
                ->get($this->p . 'customfieldsvalues')->row();
            if ($row && ($id = meta_capi_clean_lead_id($row->value)) !== '') {
                return [$id, 'custom_field'];
            }
        }

        $id = meta_capi_lead_id_from_text($lead->description ?? '');

        return $id !== '' ? [$id, 'description'] : ['', ''];
    }

    /** Browser identifiers from a public web-to-lead submission. */
    public function capture_web_context($lead_id)
    {
        if (meta_capi_opt('meta_capi_capture_web') !== '1' || is_cli() || is_staff_logged_in()) {
            return;
        }

        $fbc     = trim((string) ($_COOKIE['_fbc'] ?? ''));
        $fbp     = trim((string) ($_COOKIE['_fbp'] ?? ''));
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $url     = (string) ($this->input->get('url') ?: $referer);

        if ($fbc === '') {
            $fbclid = (string) $this->input->get('fbclid');
            if ($fbclid === '' && $url !== '') {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $fbclid = (string) ($q['fbclid'] ?? '');
            }
            if ($fbclid !== '' && preg_match('/^[A-Za-z0-9_-]{10,500}$/', $fbclid)) {
                $fbc = 'fb.1.' . round(microtime(true) * 1000) . '.' . $fbclid;
            }
        }

        $this->save_meta($lead_id, [
            'fbc'        => $fbc,
            'fbp'        => $fbp,
            'client_ip'  => (string) $this->input->ip_address(),
            'client_ua'  => (string) $this->input->user_agent(),
            'source_url' => $url,
        ], 'web_form');
    }

    /* ═══════════════════════════════ Queue ═══════════════════════════════ */

    /**
     * Put one event in the outbox. Returns the row id, or 0 when the event was
     * already reported (same lead, same Meta event name) or nothing was queued.
     *
     * $force = re-send a stage that was already reported (manual "Send again").
     */
    public function queue($lead_id, $event_name, $trigger, $event_time = null, $force = false)
    {
        $lead_id    = (int) $lead_id;
        $event_name = meta_capi_clean_event_name($event_name);

        if (!$lead_id || $event_name === '' || !$this->db->table_exists($this->p . 'meta_capi_events')) {
            return 0;
        }

        $key  = $lead_id . '|' . meta_capi_slug($event_name);
        $time = (int) ($event_time ?: time());
        $now  = date('Y-m-d H:i:s');

        $existing = $this->db->where('event_key', $key)->get($this->p . 'meta_capi_events')->row();
        if ($existing) {
            if (!$force) {
                return 0;
            }
            $this->db->where('id', $existing->id)->update($this->p . 'meta_capi_events', [
                'status'          => 'pending',
                'event_time'      => $time,
                'trigger_type'    => $trigger,
                'attempts'        => 0,
                'next_attempt_at' => null,
                'last_error'      => null,
                'claim'           => '',
            ]);

            return (int) $existing->id;
        }

        $this->db->insert($this->p . 'meta_capi_events', [
            'lead_id'      => $lead_id,
            'event_name'   => $event_name,
            'event_key'    => $key,
            // Stable per lead + stage, so a retry Meta already received is
            // de-duplicated on its side rather than counted twice.
            'event_id'     => 'crm.' . $lead_id . '.' . meta_capi_slug($event_name),
            'event_time'   => $time,
            'trigger_type' => $trigger,
            'status'       => 'pending',
            'created_at'   => $now,
        ]);

        meta_capi_request_flush();

        return (int) $this->db->insert_id();
    }

    /* ─────────────────────────── Hook handlers ─────────────────────────── */

    public function on_lead_created($lead_id, $web_form = false)
    {
        $lead = $this->lead($lead_id);
        if (!$lead) {
            return;
        }

        if ($web_form) {
            $this->capture_web_context($lead->id);
        }

        $meta = $this->meta_row($lead->id);
        if (!$meta || $meta->meta_lead_id === '') {
            [$id, $origin] = $this->discover_lead_id($lead);
            if ($id !== '') {
                $this->save_meta($lead->id, ['meta_lead_id' => $id], $origin);
            }
        }

        if (meta_capi_opt('meta_capi_enabled') === '1' && meta_capi_opt('meta_capi_send_on_create') === '1') {
            $this->queue($lead->id, meta_capi_opt('meta_capi_created_event'), 'created', strtotime($lead->dateadded) ?: time());
        }
    }

    public function on_status_changed($lead_id, $new_status)
    {
        if (meta_capi_opt('meta_capi_enabled') !== '1') {
            return;
        }
        // Leads_model::update() passes the status id, but update_lead_status()
        // (kanban drag, "mark as" menu) passes the status *name*.
        if (!is_numeric($new_status)) {
            $new_status = (int) array_search(mb_strtolower(trim((string) $new_status)), array_map('mb_strtolower', meta_capi_statuses()), true);
        }
        $map  = meta_capi_stage_map();
        $name = $map[(int) $new_status] ?? '';
        if ($name !== '') {
            $this->queue($lead_id, $name, 'status');
        }
    }

    public function on_outcome($lead_id, $outcome)
    {
        if (meta_capi_opt('meta_capi_enabled') !== '1') {
            return;
        }
        $name = meta_capi_opt('meta_capi_' . $outcome . '_event');
        if (trim($name) !== '') {
            $this->queue($lead_id, $name, $outcome);
        }
    }

    /* ═══════════════════════════════ Send ════════════════════════════════ */

    /**
     * Send what is due. Rows are claimed with a conditional UPDATE first, so the
     * end-of-request flush and a cron pass running at the same moment can never
     * send the same row twice.
     */
    public function flush($limit = 200)
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        if (!meta_capi_sending_on() || !$this->db->table_exists($this->p . 'meta_capi_events')) {
            return $result;
        }

        $now   = date('Y-m-d H:i:s');
        $table = $this->p . 'meta_capi_events';

        // A claim older than 10 minutes belongs to a request that died mid-send.
        $this->db->where('status', 'sending')->where('next_attempt_at <', date('Y-m-d H:i:s', time() - 600))
            ->update($table, ['status' => 'pending', 'claim' => '']);

        $ids = array_map('intval', array_column($this->db->select('id')->from($table)
            ->where('status', 'pending')
            ->group_start()->where('next_attempt_at IS NULL', null, false)->or_where('next_attempt_at <=', $now)->group_end()
            ->order_by('id', 'asc')->limit((int) $limit)->get()->result_array(), 'id'));

        if (!count($ids)) {
            return $result;
        }

        $claim = bin2hex(random_bytes(8));
        $this->db->where_in('id', $ids)->where('status', 'pending')
            ->update($table, ['status' => 'sending', 'claim' => $claim, 'next_attempt_at' => $now]);

        $rows = $this->db->where('claim', $claim)->where('status', 'sending')->order_by('id', 'asc')->get($table)->result();

        $batch = [];
        foreach ($rows as $row) {
            [$event, $why, $matched] = $this->build_event($row);
            if ($event === null) {
                $this->finish($row, 'skipped', $why);
                $result['skipped']++;
                continue;
            }
            $batch[] = ['row' => $row, 'event' => $event, 'matched' => $matched];
        }

        foreach (array_chunk($batch, 500) as $chunk) {
            $this->send_chunk($chunk, $result);
        }

        return $result;
    }

    private function send_chunk(array $chunk, array &$result)
    {
        $graph = $this->graph();
        $test  = trim(meta_capi_opt('meta_capi_test_event_code'));
        $res   = $graph->send_events(meta_capi_opt('meta_capi_dataset_id'), meta_capi_token(), array_column($chunk, 'event'), $test);

        if ($res['ok']) {
            foreach ($chunk as $item) {
                $this->finish($item['row'], 'sent', '', $res['fbtrace_id'], $item['matched'], $test !== '');
                $result['sent']++;
            }
            if (!empty($res['data']['messages'])) {
                meta_capi_log('send', 'Meta notes: ' . implode(' | ', array_map('strval', (array) $res['data']['messages'])), 'warn');
            }

            return;
        }

        // One malformed event fails the whole batch. Split it once to find the
        // bad ones, but not on errors that would fail every event the same way
        // (bad token, missing permission, unknown dataset).
        $global = in_array($res['error_code'], [1, 2, 4, 10, 17, 32, 102, 190, 200, 368, 613], true) || $res['code'] === 0 || $res['code'] >= 500;
        if (count($chunk) > 1 && !$global) {
            foreach ($chunk as $item) {
                $this->send_chunk([$item], $result);
            }

            return;
        }

        foreach ($chunk as $item) {
            $this->fail($item['row'], $res['error'], $res['fbtrace_id']);
            $result['failed']++;
        }
        meta_capi_log('send', 'Conversions API rejected ' . count($chunk) . ' event(s): ' . $res['error'], 'error');
    }

    private function finish($row, $status, $error = '', $trace = '', $matched = '', $test = false)
    {
        $this->db->where('id', $row->id)->update($this->p . 'meta_capi_events', [
            'status'          => $status,
            'attempts'        => (int) $row->attempts + ($status === 'skipped' ? 0 : 1),
            'last_error'      => $error !== '' ? mb_substr($error, 0, 2000) : null,
            'fbtrace_id'      => substr((string) $trace, 0, 64),
            'matched_on'      => substr((string) $matched, 0, 100),
            'test'            => $test ? 1 : 0,
            'sent_at'         => $status === 'sent' ? date('Y-m-d H:i:s') : null,
            'next_attempt_at' => null,
            'claim'           => '',
        ]);
    }

    private function fail($row, $error, $trace = '')
    {
        $attempts = (int) $row->attempts + 1;
        $final    = $attempts >= self::MAX_ATTEMPTS || ((int) $row->event_time < time() - self::MAX_AGE);

        $this->db->where('id', $row->id)->update($this->p . 'meta_capi_events', [
            'status'          => $final ? 'failed' : 'pending',
            'attempts'        => $attempts,
            'last_error'      => mb_substr((string) $error, 0, 2000),
            'fbtrace_id'      => substr((string) $trace, 0, 64),
            // 5, 20, 45, 80, 125 minutes
            'next_attempt_at' => $final ? null : date('Y-m-d H:i:s', time() + 300 * $attempts * $attempts),
            'claim'           => '',
        ]);
    }

    /**
     * Outbox row → Conversions API event, or [null, reason] when it must not
     * be sent. Returns [event|null, skip reason, "matched on" summary].
     */
    public function build_event($row)
    {
        $lead = $this->lead($row->lead_id);
        if (!$lead) {
            return [null, 'The lead was deleted.', ''];
        }
        if ((int) $row->event_time < time() - self::MAX_AGE + 60) {
            return [null, 'Older than 7 days — Meta no longer accepts it.', ''];
        }

        $meta = $this->meta_row($lead->id);
        if ((!$meta || $meta->meta_lead_id === '')) {
            [$found, $origin] = $this->discover_lead_id($lead);
            if ($found !== '') {
                $this->save_meta($lead->id, ['meta_lead_id' => $found], $origin);
                $meta = $this->meta_row($lead->id);
            }
        }

        $user    = [];
        $matched = [];

        if ($meta && $meta->meta_lead_id !== '') {
            // Not hashed: Meta matches lead ads on the raw ID.
            $user['lead_id'] = (int) $meta->meta_lead_id;
            $matched[]       = 'lead ID';
        }

        if (($em = meta_capi_norm_email($lead->email)) !== '') {
            $user['em'] = [meta_capi_hash($em)];
            $matched[]  = 'email';
        }
        if (($ph = meta_capi_norm_phone($lead->phonenumber, null)) !== '') {
            $user['ph'] = [meta_capi_hash($ph)];
            $matched[]  = 'phone';
        }

        if (meta_capi_opt('meta_capi_scope') === 'meta' && !isset($user['lead_id'])) {
            return [null, 'No Meta lead ID on this lead (Settings → "Which leads" is set to Meta leads only).', ''];
        }
        if (!count($user)) {
            return [null, 'No Meta lead ID, e-mail or phone to match the lead on.', ''];
        }

        $parts = preg_split('/\s+/u', trim((string) $lead->name), 2);
        if (!empty($parts[0]) && ($fn = meta_capi_norm_name($parts[0])) !== '') {
            $user['fn'] = [meta_capi_hash($fn)];
        }
        if (!empty($parts[1]) && ($ln = meta_capi_norm_name($parts[1])) !== '') {
            $user['ln'] = [meta_capi_hash($ln)];
        }
        if (($ct = meta_capi_norm_city($lead->city)) !== '') {
            $user['ct'] = [meta_capi_hash($ct)];
        }
        if (($zp = meta_capi_norm_zip($lead->zip)) !== '') {
            $user['zp'] = [meta_capi_hash($zp)];
        }
        if (!empty($lead->country_iso2)) {
            $user['country'] = [meta_capi_hash(strtolower($lead->country_iso2))];
        }
        $user['external_id'] = [meta_capi_hash('crm-lead-' . $lead->id)];

        if ($meta) {
            foreach (['fbc' => 'fbc', 'fbp' => 'fbp', 'client_ip' => 'client_ip_address', 'client_ua' => 'client_user_agent'] as $col => $param) {
                if ((string) $meta->$col !== '') {
                    $user[$param] = (string) $meta->$col;
                }
            }
        }

        $custom = [
            'event_source'      => 'crm',
            'lead_event_source' => meta_capi_crm_name(),
        ];
        if ($row->trigger_type === 'converted' && (float) $lead->lead_value > 0) {
            $currency = get_base_currency();
            $custom['value']    = round((float) $lead->lead_value, 2);
            $custom['currency'] = $currency ? strtoupper($currency->name) : 'INR';
        }

        $event = [
            'event_name'    => $row->event_name,
            'event_time'    => (int) $row->event_time,
            'event_id'      => $row->event_id,
            'action_source' => 'system_generated',
            'user_data'     => $user,
            'custom_data'   => $custom,
        ];

        return [hooks()->apply_filters('meta_capi_event', $event, $lead), '', implode(', ', $matched)];
    }

    public function lead($lead_id)
    {
        return $this->db->select('l.*, c.iso2 AS country_iso2')
            ->from($this->p . 'leads l')
            ->join($this->p . 'countries c', 'c.country_id = l.country', 'left')
            ->where('l.id', (int) $lead_id)->get()->row();
    }

    /* ═══════════════════════ Admin actions ═══════════════════════════════ */

    /** Check the dataset + token; send one test event when a test code is set. */
    public function test_connection()
    {
        if (!meta_capi_is_configured()) {
            return ['ok' => false, 'message' => 'Enter the Dataset ID and access token first.'];
        }

        $graph   = $this->graph();
        $dataset = meta_capi_opt('meta_capi_dataset_id');
        $res     = $graph->dataset($dataset, meta_capi_token());

        // A token generated in Events Manager may only *send* events: reading the
        // dataset answers "(#100) Missing Permission" / #200 / #10. That is fine
        // for this integration, so prove the token by sending a test event.
        $read_denied = !$res['ok'] && in_array($res['error_code'], [10, 100, 200], true) && stripos($res['error'], 'permission') !== false;

        if (!$res['ok'] && !$read_denied) {
            meta_capi_log('test', 'Connection test failed: ' . $res['error'], 'error');

            return ['ok' => false, 'message' => 'Meta refused the dataset/token: ' . $res['error']];
        }

        $message = $res['ok']
            ? 'Connected to dataset "' . ($res['data']['name'] ?? $res['data']['id']) . '".'
            : 'Token accepted for dataset ' . $dataset . ' (it can send events but not read dataset details, which is normal for an Events Manager token).';

        $code     = trim(meta_capi_opt('meta_capi_test_event_code'));
        $own_code = $code !== '';
        if (!$own_code && $read_denied) {
            // Marked as a test event: shown under Test events only, never used
            // for attribution or optimisation.
            $code = 'TEST' . random_int(10000, 99999);
        }

        if ($code !== '') {
            $event = [
                'event_name'    => meta_capi_opt('meta_capi_created_event') ?: 'Lead',
                'event_time'    => time(),
                'event_id'      => 'crm.test.' . time(),
                'action_source' => 'system_generated',
                'user_data'     => ['lead_id' => 100000000000000 + random_int(1, 899999999999999), 'em' => [meta_capi_hash('test@example.com')]],
                'custom_data'   => ['event_source' => 'crm', 'lead_event_source' => meta_capi_crm_name()],
            ];
            $send = $graph->send_events($dataset, meta_capi_token(), [$event], $code);
            if (!$send['ok']) {
                meta_capi_log('test', 'Test event failed: ' . $send['error'], 'error');

                return ['ok' => false, 'message' => 'The test event was rejected: ' . $send['error']];
            }
            $received = (int) ($send['data']['events_received'] ?? 0);
            if ($read_denied) {
                $message = 'Connected: Meta accepted a test event for dataset ' . $dataset . ' (events received: ' . $received . ').';
            } else {
                $message .= ' A test event was accepted (events received: ' . $received . ').';
            }
            $message .= $own_code
                ? ' Check Events Manager → Test events (code ' . $code . ').'
                : ' It was marked as a test event, so it does not count toward your ads.';
        }

        meta_capi_log('test', $message);

        return ['ok' => true, 'message' => $message];
    }

    /**
     * Report what Meta can still accept: leads added (and stages reached) in
     * the last $days days, which is how a new integration gets a funnel to
     * learn from on day one.
     */
    public function backfill($days = 7)
    {
        $days  = max(1, min(7, (int) $days));
        $from  = date('Y-m-d H:i:s', time() - $days * 86400 + 300);
        $map   = meta_capi_stage_map();
        $count = 0;

        $leads = $this->db->select('id, status, dateadded, last_status_change, lost, junk')
            ->where('dateadded >=', $from)->or_where('last_status_change >=', $from)
            ->get($this->p . 'leads')->result();

        foreach ($leads as $lead) {
            if (meta_capi_opt('meta_capi_send_on_create') === '1' && $lead->dateadded >= $from) {
                $count += $this->queue($lead->id, meta_capi_opt('meta_capi_created_event'), 'backfill', strtotime($lead->dateadded)) ? 1 : 0;
            }
            $changed = (string) $lead->last_status_change;
            if ($changed === '' || $changed < $from) {
                continue;
            }
            if ((int) $lead->lost) {
                $name = meta_capi_opt('meta_capi_lost_event');
            } elseif ((int) $lead->junk) {
                $name = meta_capi_opt('meta_capi_junk_event');
            } else {
                $name = $map[(int) $lead->status] ?? '';
            }
            if ($name !== '') {
                $count += $this->queue($lead->id, $name, 'backfill', strtotime($changed)) ? 1 : 0;
            }
        }

        meta_capi_log('backfill', 'Queued ' . $count . ' event(s) from the last ' . $days . ' day(s).');

        return $count;
    }

    public function retry_failed()
    {
        $this->db->where('status', 'failed')->where('event_time >=', time() - self::MAX_AGE + 600)
            ->update($this->p . 'meta_capi_events', ['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'claim' => '']);

        return $this->db->affected_rows();
    }

    /** Re-send the lead's current stage now (lead panel button). */
    public function send_current_stage($lead_id)
    {
        $lead = $this->lead($lead_id);
        if (!$lead) {
            return 0;
        }
        if ((int) $lead->lost) {
            $name = meta_capi_opt('meta_capi_lost_event');
            $trigger = 'lost';
        } elseif ((int) $lead->junk) {
            $name = meta_capi_opt('meta_capi_junk_event');
            $trigger = 'junk';
        } else {
            $name    = meta_capi_stage_map()[(int) $lead->status] ?? '';
            $trigger = 'manual';
        }
        if ($name === '') {
            $name    = meta_capi_opt('meta_capi_created_event');
            $trigger = 'manual';
        }

        return $this->queue($lead->id, $name, $trigger, time(), true);
    }

    /* ═══════════════════════════ Reporting ═══════════════════════════════ */

    public function stats()
    {
        $t   = $this->p . 'meta_capi_events';
        $out = ['pending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'sending' => 0, 'sent_24h' => 0, 'meta_leads' => 0, 'leads_7d' => 0];

        foreach ($this->db->select('status, COUNT(*) AS n')->group_by('status')->get($t)->result() as $r) {
            $out[$r->status] = (int) $r->n;
        }
        $out['sent_24h']   = (int) $this->db->where('status', 'sent')->where('sent_at >=', date('Y-m-d H:i:s', time() - 86400))->count_all_results($t);
        $out['meta_leads'] = (int) $this->db->where('meta_lead_id !=', '')->count_all_results($this->p . 'meta_capi_leads');
        $out['leads_7d']   = (int) $this->db->where('dateadded >=', date('Y-m-d H:i:s', time() - 604800))->count_all_results($this->p . 'leads');

        return $out;
    }

    public function events(array $filters = [], $limit = 50, $offset = 0)
    {
        $this->db->select('e.*, l.name AS lead_name, m.meta_lead_id')
            ->from($this->p . 'meta_capi_events e')
            ->join($this->p . 'leads l', 'l.id = e.lead_id', 'left')
            ->join($this->p . 'meta_capi_leads m', 'm.lead_id = e.lead_id', 'left');

        if (!empty($filters['status'])) {
            $this->db->where('e.status', $filters['status']);
        }
        if (!empty($filters['lead_id'])) {
            $this->db->where('e.lead_id', (int) $filters['lead_id']);
        }

        return $this->db->order_by('e.id', 'desc')->limit((int) $limit, (int) $offset)->get()->result();
    }

    public function log_entries($limit = 30)
    {
        return $this->db->order_by('id', 'desc')->limit((int) $limit)->get($this->p . 'meta_capi_log')->result();
    }

    public function purge()
    {
        $days = max(7, (int) meta_capi_opt('meta_capi_log_retention_days'));
        $cut  = date('Y-m-d H:i:s', time() - $days * 86400);
        $this->db->where('created_at <', $cut)->delete($this->p . 'meta_capi_log');
        // Sent/skipped rows double as "already reported" markers; keep the
        // marker semantics by trimming only rows past Meta's window anyway.
        $this->db->where_in('status', ['sent', 'skipped', 'failed'])->where('created_at <', $cut)->delete($this->p . 'meta_capi_events');
    }

    /* ═══════════════════════ Lead Ads import ═════════════════════════════ */

    public function forms()
    {
        return $this->db->order_by('name', 'asc')->get($this->p . 'meta_capi_forms')->result();
    }

    private function resolve_page_token()
    {
        $page_id = trim(meta_capi_opt('meta_capi_page_id'));
        $token   = meta_capi_page_token();
        if ($page_id === '' || $token === '') {
            return ['ok' => false, 'error' => 'Enter the Facebook Page ID and a token first.'];
        }

        return $this->graph()->page_token($page_id, $token) + ['page_id' => $page_id];
    }

    /** Refresh the list of instant forms on the Page. */
    public function sync_forms()
    {
        $page = $this->resolve_page_token();
        if (!$page['ok']) {
            return ['ok' => false, 'message' => 'Could not open the Page: ' . $page['error']];
        }

        $res = $this->graph()->forms($page['page_id'], $page['token']);
        if (!$res['ok']) {
            return ['ok' => false, 'message' => 'Could not list lead forms: ' . $res['error']];
        }

        $seen = [];
        foreach ($res['forms'] as $form) {
            $id     = (string) $form['id'];
            $seen[] = $id;
            $data   = ['page_id' => $page['page_id'], 'name' => mb_substr((string) ($form['name'] ?? $id), 0, 191), 'meta_status' => (string) ($form['status'] ?? '')];
            if ($this->db->where('form_id', $id)->count_all_results($this->p . 'meta_capi_forms')) {
                $this->db->where('form_id', $id)->update($this->p . 'meta_capi_forms', $data);
            } else {
                $this->db->insert($this->p . 'meta_capi_forms', $data + ['form_id' => $id, 'active' => 1]);
            }
        }

        $message = count($seen) . ' lead form(s) found on "' . ($page['name'] ?: $page['page_id']) . '".';
        meta_capi_log('import', $message);

        return ['ok' => true, 'message' => $message];
    }

    /**
     * Pull new leads from every active form. Each form keeps its own cursor
     * (the created_time of the newest lead read), so a quiet form and a busy
     * one never hold each other back.
     */
    public function import_leads($trigger = 'cron')
    {
        if (!$this->db->count_all_results($this->p . 'meta_capi_forms')) {
            $sync = $this->sync_forms();
            if (!$sync['ok']) {
                $this->import_status($sync['message']);

                return $sync;
            }
        }

        $page = $this->resolve_page_token();
        if (!$page['ok']) {
            $this->import_status('Could not open the Page: ' . $page['error']);

            return ['ok' => false, 'message' => 'Could not open the Page: ' . $page['error']];
        }

        $graph   = $this->graph();
        $since   = trim(meta_capi_opt('meta_capi_import_since'));
        $floor   = $since !== '' ? (int) strtotime($since) : time() - 30 * 86400;
        $created = $linked = $errors = 0;
        $last_error = '';

        $lock = $this->lock(30);
        try {
        foreach ($this->db->where('active', 1)->get($this->p . 'meta_capi_forms')->result() as $form) {
            $cursor = max((int) $form->cursor_time, $floor);
            $res    = $graph->leads($form->form_id, $page['token'], $cursor);
            $newest = (int) $form->cursor_time;

            $leads = $res['leads'];
            $hidden = 0;
            if ($res['ok'] && !count($leads) && !(int) $form->imported) {
                $hidden = $this->hidden_lead_count($graph, $form->form_id, $page['token']);
            }
            usort($leads, function ($a, $b) {
                return strcmp((string) $a['created_time'], (string) $b['created_time']);
            });

            $imported = 0;
            foreach ($leads as $item) {
                try {
                    $outcome = $this->import_one($item, $form);
                } catch (Throwable $e) {
                    $outcome    = 'error';
                    $last_error = $e->getMessage();
                }
                if ($outcome === 'error') {
                    $errors++;
                    break; // keep the cursor before this lead so it is retried
                }
                $created += $outcome === 'created' ? 1 : 0;
                $linked  += $outcome === 'linked' ? 1 : 0;
                $imported += $outcome === 'created' ? 1 : 0;
                $newest = max($newest, (int) strtotime((string) $item['created_time']));
            }

            $update = [
                'last_polled_at' => date('Y-m-d H:i:s'),
                'cursor_time'    => $newest,
                'imported'       => (int) $form->imported + $imported,
                'last_error'     => $res['ok'] ? '' : mb_substr($res['error'], 0, 500),
            ];
            if ($hidden) {
                $warning = 'Meta counts ' . $hidden . ' lead(s) on this form but returned none to the CRM. '
                    . 'Meta withholds leads when the app\'s leads_retrieval permission has only Standard access '
                    . '(App Review not approved yet) and the token belongs to someone without a role on the app, '
                    . 'or when the app is in Development mode, or when the Page\'s Leads access settings block it. '
                    . 'Until App Review is approved, paste a Page token generated by an app admin in "Page token for lead retrieval".';
                $update['last_error'] = $warning;
                $errors++;
                $last_error = $warning;
            }
            if (!$res['ok']) {
                $errors++;
                $last_error = $res['error'];
            }
            $this->db->where('form_id', $form->form_id)->update($this->p . 'meta_capi_forms', $update);
        }
        } finally {
            $this->unlock($lock);
        }

        $parts = [];
        $parts[] = $created ? $created . ' new lead(s)' : 'No new leads';
        if ($linked) {
            $parts[] = $linked . ' matched to existing leads';
        }
        if ($errors) {
            $parts[] = $errors . ' error(s): ' . $last_error;
        }
        $message = implode(' · ', $parts);
        $this->import_status($message);
        if ($created || $linked || $errors || $trigger === 'manual') {
            meta_capi_log('import', ucfirst($trigger) . ' import: ' . $message, $errors ? 'error' : 'info');
        }

        return ['ok' => !$errors, 'message' => $message, 'created' => $created];
    }

    /**
     * Leads Meta says the form holds when /leads came back empty. Meta does not
     * error when it withholds leads (app in Development mode, Leads access
     * blocked); it just returns an empty list, which looked like "no new leads".
     */
    private function hidden_lead_count($graph, $form_id, $token)
    {
        $res = $graph->form($form_id, $token);

        return $res['ok'] ? max(0, (int) ($res['data']['leads_count'] ?? 0)) : 0;
    }

    private function import_status($message)
    {
        meta_capi_set('meta_capi_last_import', date('Y-m-d H:i:s'));
        meta_capi_set('meta_capi_last_import_msg', mb_substr($message, 0, 500));
    }

    /** One Graph lead → 'created' | 'linked' | 'known' | 'error'. */
    private function import_one(array $item, $form)
    {
        $meta_id = meta_capi_clean_lead_id($item['id'] ?? '');
        if ($meta_id === '') {
            return 'known';
        }
        if ($this->lead_by_meta_id($meta_id)) {
            return 'known';
        }

        $fields = $this->map_fields((array) ($item['field_data'] ?? []));
        $meta   = [
            'meta_lead_id'    => $meta_id,
            'page_id'         => (string) $form->page_id,
            'form_id'         => (string) $form->form_id,
            'form_name'       => (string) $form->name,
            'ad_id'           => (string) ($item['ad_id'] ?? ''),
            'ad_name'         => (string) ($item['ad_name'] ?? ''),
            'adset_name'      => (string) ($item['adset_name'] ?? ''),
            'campaign_id'     => (string) ($item['campaign_id'] ?? ''),
            'campaign_name'   => (string) ($item['campaign_name'] ?? ''),
            'platform'        => (string) ($item['platform'] ?? ''),
            'is_organic'      => !empty($item['is_organic']),
            'meta_created_at' => date('Y-m-d H:i:s', (int) strtotime((string) ($item['created_time'] ?? 'now'))),
        ];

        // The same person may already be in the CRM (an earlier enquiry, or a
        // copy imported by Lead Sync): attach the Meta ID instead of a duplicate.
        $existing = $this->find_existing($fields['email'], $fields['phonenumber']);
        if ($existing) {
            $current = $this->meta_row($existing);
            if (!$current || $current->meta_lead_id === '') {
                $this->save_meta($existing, $meta, 'meta_import');
                $this->load->model('leads_model');
                $this->leads_model->log_lead_activity($existing, 'Matched to Meta lead ' . $meta_id . ' (form "' . $form->name . '").', true);

                return 'linked';
            }
        }

        $lead_id = $this->create_lead($fields, $meta, $form);
        if (!$lead_id) {
            return 'error';
        }

        return 'created';
    }

    private function map_fields(array $field_data)
    {
        $out = ['name' => '', 'first' => '', 'last' => '', 'email' => '', 'phonenumber' => '', 'city' => '', 'state' => '',
            'zip' => '', 'country' => '', 'address' => '', 'company' => '', 'title' => '', 'notes' => []];

        $known = [
            'full_name' => 'name', 'first_name' => 'first', 'last_name' => 'last',
            'email' => 'email', 'work_email' => 'email',
            'phone_number' => 'phonenumber', 'work_phone_number' => 'phonenumber',
            'city' => 'city', 'state' => 'state', 'province' => 'state', 'zip_code' => 'zip', 'post_code' => 'zip',
            'country' => 'country', 'street_address' => 'address', 'company_name' => 'company', 'job_title' => 'title',
        ];

        foreach ($field_data as $f) {
            $key   = strtolower((string) ($f['name'] ?? ''));
            $value = trim(implode(', ', array_map('strval', (array) ($f['values'] ?? []))));
            if ($key === '' || $value === '') {
                continue;
            }
            if (isset($known[$key]) && $out[$known[$key]] === '') {
                $out[$known[$key]] = $value;
                continue;
            }
            $label          = ucfirst(trim(str_replace('_', ' ', $key)));
            $out['notes'][] = $label . ': ' . str_replace('_', ' ', $value);
        }

        if ($out['name'] === '') {
            $out['name'] = trim($out['first'] . ' ' . $out['last']);
        }

        return $out;
    }

    private function find_existing($email, $phone)
    {
        $email = meta_capi_norm_email($email);
        if ($email !== '') {
            $row = $this->db->select('id')->where('LOWER(email)', $email)->order_by('id', 'desc')->limit(1)->get($this->p . 'leads')->row();
            if ($row) {
                return (int) $row->id;
            }
        }

        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($digits) >= 7) {
            $tail = substr($digits, -10);
            $rows = $this->db->select('id, phonenumber')->like('phonenumber', substr($tail, -6), 'before')
                ->order_by('id', 'desc')->limit(25)->get($this->p . 'leads')->result();
            foreach ($rows as $row) {
                if (substr(preg_replace('/\D+/', '', (string) $row->phonenumber), -10) === $tail) {
                    return (int) $row->id;
                }
            }
        }

        return 0;
    }

    private function create_lead(array $f, array $meta, $form)
    {
        $now      = date('Y-m-d H:i:s');
        $added    = min($now, $meta['meta_created_at']);
        $assigned = (int) meta_capi_opt('meta_capi_import_assigned');
        if ($assigned && !isset(meta_capi_staff()[$assigned])) {
            $assigned = 0;
        }

        $status = (int) meta_capi_opt('meta_capi_import_status');
        if (!$status || !isset(meta_capi_statuses()[$status])) {
            $status = meta_capi_default_import_status();
        }

        $notes = $f['notes'];
        $notes[] = 'Form: ' . $form->name;
        if ($meta['campaign_name'] !== '') {
            $notes[] = 'Campaign: ' . $meta['campaign_name'];
        }
        if ($meta['ad_name'] !== '') {
            $notes[] = 'Ad: ' . $meta['ad_name'];
        }
        $notes[] = 'Meta lead ID: ' . $meta['meta_lead_id'];

        $data = [
            'hash'               => app_generate_hash(),
            'name'               => mb_substr($f['name'] !== '' ? $f['name'] : ($f['email'] ?: ($f['phonenumber'] ?: 'Meta lead ' . $meta['meta_lead_id'])), 0, 191),
            'title'              => mb_substr($f['title'], 0, 100),
            'company'            => mb_substr($f['company'], 0, 191),
            'description'        => nl2br(html_escape(implode("\n", $notes))),
            'country'            => $this->resolve_country($f['country']),
            'zip'                => mb_substr($f['zip'], 0, 15),
            'city'               => mb_substr($f['city'], 0, 100),
            'state'              => mb_substr($f['state'], 0, 50),
            'address'            => mb_substr($f['address'], 0, 100),
            'assigned'           => $assigned,
            'dateadded'          => $added,
            'from_form_id'       => 0,
            'status'             => $status,
            'source'             => $this->resolve_source($meta['platform']),
            'lastcontact'        => null,
            'dateassigned'       => $assigned ? date('Y-m-d') : null,
            'last_status_change' => $added,
            'addedfrom'          => 0,
            'email'              => mb_substr(strtolower($f['email']), 0, 100),
            'website'            => '',
            'leadorder'          => 1,
            'phonenumber'        => mb_substr(preg_replace('/^p:\s*/i', '', $f['phonenumber']), 0, 50),
            'lost'               => 0,
            'junk'               => 0,
            'is_public'          => 0,
            'default_language'   => '',
            'client_id'          => 0,
            'lead_value'         => 0,
        ];

        $data = hooks()->apply_filters('meta_capi_before_lead_added', $data, $meta);

        $this->db->insert($this->p . 'leads', $data);
        $lead_id = (int) $this->db->insert_id();
        if (!$lead_id) {
            return 0;
        }

        // Before lead_created fires, so every listener (this module included)
        // already sees the Meta lead ID.
        $this->save_meta($lead_id, $meta, 'meta_import');

        $field = (int) meta_capi_opt('meta_capi_lead_id_field');
        if ($field && isset(meta_capi_custom_fields()[$field])) {
            $this->db->insert($this->p . 'customfieldsvalues', ['relid' => $lead_id, 'fieldid' => $field, 'fieldto' => 'leads', 'value' => $meta['meta_lead_id']]);
        }

        $tags = trim(meta_capi_opt('meta_capi_import_tags'));
        if ($tags !== '') {
            handle_tags_save($tags, $lead_id, 'lead');
        }

        $this->load->model('leads_model');
        $this->leads_model->log_lead_activity($lead_id, 'Imported from Meta Lead Ads (form "' . $form->name . '").', true);
        if ($assigned) {
            // integration = true: notify even with no staff session (cron).
            $this->leads_model->lead_assigned_member_notification($lead_id, $assigned, true);
        }

        hooks()->do_action('lead_created', $lead_id);
        hooks()->do_action('meta_capi_lead_imported', ['lead_id' => $lead_id, 'meta_lead_id' => $meta['meta_lead_id']]);

        return $lead_id;
    }

    private function resolve_source($platform)
    {
        $chosen = (int) meta_capi_opt('meta_capi_import_source');
        if ($chosen && isset(meta_capi_sources()[$chosen])) {
            return $chosen;
        }

        $name = strtolower($platform) === 'ig' ? 'Instagram' : 'Facebook';
        foreach (meta_capi_sources() as $id => $label) {
            if (strcasecmp($label, $name) === 0) {
                return $id;
            }
        }

        $this->db->insert($this->p . 'leads_sources', ['name' => $name]);
        $id    = (int) $this->db->insert_id();
        $cache = &meta_capi_cache();
        unset($cache['sources']);

        return $id;
    }

    private function resolve_country($name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            return 0;
        }
        $row = $this->db->select('country_id')->group_start()
            ->where('short_name', $name)->or_where('iso2', strtoupper($name))->or_where('long_name', $name)
            ->group_end()->limit(1)->get($this->p . 'countries')->row();

        return $row ? (int) $row->country_id : 0;
    }

    /* ═════════════════════ Import lock (webhook vs. cron) ════════════════ */

    /**
     * The webhook and the scheduled poll can see the same new lead at the same
     * moment; a named MySQL lock per CRM keeps them from both creating it.
     */
    private function lock($wait = 15)
    {
        $name = 'mcx_import_' . substr(md5($this->db->database . '|' . $this->p), 0, 16);
        $row  = $this->db->query('SELECT GET_LOCK(' . $this->db->escape($name) . ', ' . (int) $wait . ') AS l')->row();

        return $row && (int) $row->l === 1 ? $name : '';
    }

    private function unlock($name)
    {
        if ($name !== '') {
            $this->db->query('SELECT RELEASE_LOCK(' . $this->db->escape($name) . ')');
        }
    }

    /* ═════════════════════ Webhook: one lead by its ID ═══════════════════ */

    public function import_by_leadgen_id($leadgen_id, $form_id = '')
    {
        $leadgen_id = meta_capi_clean_lead_id($leadgen_id);
        if ($leadgen_id === '') {
            return ['ok' => false, 'message' => 'Invalid lead ID.'];
        }
        if ($this->lead_by_meta_id($leadgen_id)) {
            return ['ok' => true, 'message' => 'Already in the CRM.', 'outcome' => 'known'];
        }

        $page = $this->resolve_page_token();
        if (!$page['ok']) {
            meta_capi_log('import', 'Webhook lead ' . $leadgen_id . ': could not open the Page: ' . $page['error'], 'error');

            return ['ok' => false, 'message' => 'Could not open the Page: ' . $page['error']];
        }

        $res = $this->graph()->lead($leadgen_id, $page['token']);
        if (!$res['ok']) {
            meta_capi_log('import', 'Webhook lead ' . $leadgen_id . ': Meta refused to return it: ' . $res['error'], 'error');

            return ['ok' => false, 'message' => 'Meta refused to return the lead: ' . $res['error']];
        }
        $item    = $res['data'];
        $form_id = (string) ($item['form_id'] ?? $form_id);
        $form    = $form_id !== '' ? $this->db->where('form_id', $form_id)->get($this->p . 'meta_capi_forms')->row() : null;

        if (!$form && $form_id !== '') {
            $info = $this->graph()->form($form_id, $page['token']);
            $this->db->insert($this->p . 'meta_capi_forms', [
                'form_id'     => $form_id,
                'page_id'     => $page['page_id'],
                'name'        => mb_substr((string) ($info['data']['name'] ?? $form_id), 0, 191),
                'meta_status' => (string) ($info['data']['status'] ?? ''),
                'active'      => 1,
            ]);
            $form = $this->db->where('form_id', $form_id)->get($this->p . 'meta_capi_forms')->row();
        }
        if (!$form) {
            $form = (object) ['form_id' => $form_id, 'page_id' => $page['page_id'], 'name' => 'Instant form', 'active' => 1, 'imported' => 0];
        }
        if (empty($form->active)) {
            return ['ok' => true, 'message' => 'Form "' . $form->name . '" is switched off for import; ignored.', 'outcome' => 'skipped'];
        }

        $lock = $this->lock();
        try {
            $outcome = $this->import_one($item, $form);
        } finally {
            $this->unlock($lock);
        }

        if ($outcome === 'created' && $form_id !== '') {
            $this->db->set('imported', 'imported + 1', false)->where('form_id', $form_id)->update($this->p . 'meta_capi_forms');
        }
        $labels  = ['created' => 'New lead created', 'linked' => 'Matched to an existing lead', 'known' => 'Already in the CRM', 'error' => 'Could not save the lead'];
        $message = ($labels[$outcome] ?? $outcome) . ' (Meta lead ' . $leadgen_id . ', form "' . $form->name . '").';
        if ($outcome !== 'known') {
            meta_capi_log('import', 'Instant: ' . $message, $outcome === 'error' ? 'error' : 'info');
        }

        return ['ok' => $outcome !== 'error', 'message' => $message, 'outcome' => $outcome];
    }

    /* ═════════════════════ Connect with Facebook ═════════════════════════ */

    /**
     * Finish the login: exchange the code, keep the token, list what the
     * business granted. Returns ['ok', 'message'].
     */
    public function fb_finish($code)
    {
        $cfg   = meta_capi_hub_config();
        $graph = $this->graph();

        $res = $graph->exchange_code($cfg['app_id'], $cfg['secret'], meta_capi_hub_url('oauth'), $code);
        if (!$res['ok'] || empty($res['data']['access_token'])) {
            return ['ok' => false, 'message' => 'Facebook did not issue a token: ' . ($res['error'] ?: 'no token in the answer')];
        }
        $token   = (string) $res['data']['access_token'];
        $expires = (int) ($res['data']['expires_in'] ?? 0);

        // A business-integration system-user token does not expire. If the
        // login configuration hands out a user token instead, stretch it.
        if ($expires > 0 && $expires < 7 * 86400) {
            $long = $graph->long_lived($cfg['app_id'], $cfg['secret'], $token);
            if ($long['ok'] && !empty($long['data']['access_token'])) {
                $token   = (string) $long['data']['access_token'];
                $expires = (int) ($long['data']['expires_in'] ?? 0);
            }
        }

        $info = $graph->debug_token($cfg['app_id'], $cfg['secret'], $token);
        $data = $info['ok'] ? (array) ($info['data']['data'] ?? []) : [];
        $me   = $graph->me($token);

        meta_capi_set('meta_capi_access_token', meta_capi_encrypt($token));
        meta_capi_set('meta_capi_page_token', ''); // one token for both jobs
        meta_capi_set('meta_capi_auth_mode', 'facebook');
        meta_capi_set('meta_capi_fb_name', mb_substr((string) ($me['data']['name'] ?? ''), 0, 191));
        meta_capi_set('meta_capi_fb_type', (string) ($data['type'] ?? ''));
        meta_capi_set('meta_capi_fb_scopes', implode(',', (array) ($data['scopes'] ?? [])));
        meta_capi_set('meta_capi_fb_expires', $expires > 0 ? date('Y-m-d H:i:s', time() + $expires) : '');
        meta_capi_set('meta_capi_fb_connected_at', date('Y-m-d H:i:s'));

        $assets = $this->fb_discover($token, (array) ($data['granular_scopes'] ?? []));
        $msg    = 'Connected to Facebook' . ($me['ok'] ? ' as ' . ($me['data']['name'] ?? '') : '') . ': '
            . count($assets['pages']) . ' Page(s), ' . count($assets['datasets']) . ' dataset(s) available.';
        meta_capi_log('connect', $msg);

        return ['ok' => true, 'message' => $msg, 'assets' => $assets];
    }

    /** Pages and datasets the token can use; saved for the picker. */
    public function fb_discover($token = null, array $granular = [])
    {
        $token = $token ?? meta_capi_token();
        $graph = $this->graph();
        $pages = $datasets = [];

        $res = $graph->pages($token);
        foreach ($res['items'] as $page) {
            $pages[(string) $page['id']] = (string) ($page['name'] ?? $page['id']);
        }

        $res = $graph->ad_accounts($token);
        foreach ($res['items'] as $account) {
            foreach ((array) ($account['adspixels']['data'] ?? []) as $pixel) {
                $datasets[(string) $pixel['id']] = (string) ($pixel['name'] ?? $pixel['id']);
            }
        }

        // Granted assets the listings missed (e.g. a Page without a role edge).
        foreach ($granular as $scope) {
            if (in_array($scope['scope'] ?? '', ['leads_retrieval', 'pages_manage_metadata', 'pages_show_list'], true)) {
                foreach ((array) ($scope['target_ids'] ?? []) as $id) {
                    $id = (string) $id;
                    if (!isset($pages[$id])) {
                        $pages[$id] = $graph->node_name($id, $token) ?: $id;
                    }
                }
            }
        }

        $assets = ['pages' => $pages, 'datasets' => $datasets, 'at' => date('Y-m-d H:i:s')];
        meta_capi_set('meta_capi_fb_assets', json_encode($assets));

        return $assets;
    }

    public function fb_assets()
    {
        $assets = json_decode(meta_capi_opt_fresh('meta_capi_fb_assets'), true);

        return is_array($assets) ? $assets + ['pages' => [], 'datasets' => []] : ['pages' => [], 'datasets' => []];
    }

    /**
     * Use this Page for lead import (subscribe it to the app's webhook and
     * tell the hub) and this dataset for events.
     */
    public function fb_apply($page_id, $dataset_id)
    {
        $page_id    = preg_replace('/\D+/', '', (string) $page_id);
        $dataset_id = preg_replace('/\D+/', '', (string) $dataset_id);
        $assets     = $this->fb_assets();
        $notes      = [];
        $ok         = true;

        if ($dataset_id !== '') {
            meta_capi_set('meta_capi_dataset_id', $dataset_id);
            $notes[] = 'Events go to dataset ' . ($assets['datasets'][$dataset_id] ?? $dataset_id) . '.';
        }

        $old_page = meta_capi_opt('meta_capi_page_id');
        if ($page_id === '') {
            return ['ok' => true, 'message' => implode(' ', $notes) ?: 'Nothing to change.'];
        }

        if ($old_page !== '' && $old_page !== $page_id) {
            $this->fb_release_page($old_page);
        }

        meta_capi_set('meta_capi_page_id', $page_id);
        meta_capi_set('meta_capi_page_name', mb_substr((string) ($assets['pages'][$page_id] ?? ''), 0, 191));
        meta_capi_set('meta_capi_import_enabled', '1');

        $page = $this->resolve_page_token();
        if (!$page['ok']) {
            return ['ok' => false, 'message' => 'Could not open the Page: ' . $page['error']];
        }

        $sub = $this->graph()->subscribe_page($page_id, $page['token']);
        if ($sub['ok']) {
            meta_capi_set('meta_capi_page_subscribed', '1');
            $reg = meta_capi_hub_register('add', $page_id, $page['name'] ?? '');
            if ($reg['ok']) {
                $notes[] = 'New leads from "' . ($page['name'] ?: $page_id) . '" now arrive instantly.';
            } else {
                $ok = false;
                $notes[] = 'The Page is subscribed, but the platform hub did not register it (' . $reg['error'] . '); leads still arrive through the scheduled import.';
            }
        } else {
            meta_capi_set('meta_capi_page_subscribed', '0');
            $notes[] = 'Instant delivery is off (' . $sub['error'] . '); leads arrive through the scheduled import every ' . meta_capi_opt('meta_capi_import_interval') . ' min.';
        }

        $sync = $this->sync_forms();
        $notes[] = $sync['message'];

        meta_capi_log('connect', implode(' ', $notes), $ok ? 'info' : 'error');

        return ['ok' => $ok, 'message' => implode(' ', $notes)];
    }

    private function fb_release_page($page_id)
    {
        try {
            $token = meta_capi_page_token();
            if ($token !== '') {
                $pt = $this->graph()->page_token($page_id, $token);
                if ($pt['ok']) {
                    $this->graph()->unsubscribe_page($page_id, $pt['token']);
                }
            }
            meta_capi_hub_register('remove', $page_id);
        } catch (Throwable $e) {
            log_message('error', 'Meta CAPI release page: ' . $e->getMessage());
        }
    }

    public function fb_disconnect()
    {
        $page_id = meta_capi_opt('meta_capi_page_id');
        if ($page_id !== '') {
            $this->fb_release_page($page_id);
        }
        foreach (['meta_capi_access_token', 'meta_capi_page_token', 'meta_capi_fb_name', 'meta_capi_fb_type', 'meta_capi_fb_scopes',
                     'meta_capi_fb_expires', 'meta_capi_fb_connected_at', 'meta_capi_fb_assets', 'meta_capi_page_subscribed'] as $key) {
            meta_capi_set($key, '');
        }
        meta_capi_set('meta_capi_auth_mode', 'manual');
        meta_capi_set('meta_capi_import_enabled', '0');
        meta_capi_log('connect', 'Disconnected from Facebook; the token was deleted and lead import switched off.');

        return ['ok' => true, 'message' => 'Disconnected. The Facebook token was deleted from this CRM.'];
    }
}
