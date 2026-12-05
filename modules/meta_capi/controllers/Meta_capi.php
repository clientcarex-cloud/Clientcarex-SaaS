<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Meta Conversions — admin area: overview, events log, Lead Ads import and
 * settings, plus the small AJAX endpoints the lead-modal panel uses.
 */
class Meta_capi extends AdminController
{
    public function __construct()
    {
        parent::__construct();

        meta_capi_maybe_upgrade_schema();
        $this->load->model('meta_capi/meta_capi_model');

        if (!meta_capi_can('view')) {
            access_denied('Meta Conversions');
        }
    }

    private function require_edit()
    {
        if (!meta_capi_can('edit')) {
            access_denied('Meta Conversions');
        }
    }

    private function require_post()
    {
        if (strtoupper((string) $this->input->server('REQUEST_METHOD')) !== 'POST') {
            show_404();
        }
    }

    /* ═══════════════════════════════ Screens ═════════════════════════════ */

    public function index()
    {
        $data['stats']   = $this->meta_capi_model->stats();
        $data['recent']  = $this->meta_capi_model->events([], 10);
        $data['log']     = $this->meta_capi_model->log_entries(12);
        $data['title']   = _l('meta_capi');
        $this->load->view('dashboard', $data);
    }

    public function events()
    {
        $status = (string) $this->input->get('status');
        $status = in_array($status, ['pending', 'sent', 'failed', 'skipped', 'sending'], true) ? $status : '';
        $page   = max(1, (int) $this->input->get('page'));

        $data['status'] = $status;
        $data['page']   = $page;
        $data['events'] = $this->meta_capi_model->events(['status' => $status], 51, ($page - 1) * 50);
        $data['title']  = _l('meta_capi_events');
        $this->load->view('events', $data);
    }

    public function lead_ads()
    {
        $data['forms']    = $this->meta_capi_model->forms();
        $data['statuses'] = meta_capi_statuses();
        $data['sources']  = meta_capi_sources();
        $data['staff']    = meta_capi_staff();
        $data['title']    = _l('meta_capi_lead_ads');
        $this->load->view('lead_ads', $data);
    }

    public function settings()
    {
        if ($this->input->post()) {
            $this->require_edit();
            $this->save_settings($this->input->post(null, false));
            set_alert('success', _l('meta_capi_settings_saved'));

            return redirect(admin_url('meta_capi/settings'));
        }

        $data['statuses']      = meta_capi_statuses();
        $data['stage_map']     = meta_capi_stage_map();
        $data['custom_fields'] = meta_capi_custom_fields();
        $data['title']         = _l('meta_capi_settings');
        $this->load->view('settings', $data);
    }

    private function save_settings(array $post)
    {
        $text = [
            'meta_capi_dataset_id'         => '/^\d{0,25}$/',
            'meta_capi_api_version'        => '/^v\d+\.\d+$/',
            'meta_capi_test_event_code'    => '/^[A-Za-z0-9_-]{0,40}$/',
            'meta_capi_phone_country_code' => '/^\d{0,4}$/',
        ];
        foreach ($text as $key => $pattern) {
            if (!array_key_exists($key, $post)) {
                continue;
            }
            $value = trim((string) $post[$key]);
            if ($key === 'meta_capi_api_version' && $value === '') {
                $value = 'v24.0';
            }
            if (preg_match($pattern, $value)) {
                meta_capi_set($key, $value);
            }
        }

        foreach (['meta_capi_crm_name', 'meta_capi_created_event', 'meta_capi_lost_event', 'meta_capi_junk_event', 'meta_capi_converted_event'] as $key) {
            if (array_key_exists($key, $post)) {
                $value = $key === 'meta_capi_crm_name' ? mb_substr(trim(strip_tags((string) $post[$key])), 0, 100) : meta_capi_clean_event_name(strip_tags((string) $post[$key]));
                meta_capi_set($key, $value);
            }
        }

        if (array_key_exists('meta_capi_scope', $post)) {
            meta_capi_set('meta_capi_scope', $post['meta_capi_scope'] === 'all' ? 'all' : 'meta');
        }
        if (array_key_exists('meta_capi_lead_id_field', $post)) {
            meta_capi_set('meta_capi_lead_id_field', (string) (int) $post['meta_capi_lead_id_field']);
        }
        if (array_key_exists('meta_capi_log_retention_days', $post)) {
            meta_capi_set('meta_capi_log_retention_days', (string) max(7, min(730, (int) $post['meta_capi_log_retention_days'])));
        }

        // Checkboxes: only touched when the form carrying them was posted.
        if (!empty($post['meta_capi_form_capi'])) {
            foreach (['meta_capi_enabled', 'meta_capi_send_on_create', 'meta_capi_capture_web'] as $key) {
                meta_capi_set($key, !empty($post[$key]) ? '1' : '0');
            }
        }

        // Secrets: a blank field keeps the stored value; "clear" removes it.
        foreach (['meta_capi_access_token', 'meta_capi_page_token'] as $key) {
            if (!empty($post[$key . '_clear'])) {
                meta_capi_set($key, '');
            } elseif (isset($post[$key]) && trim((string) $post[$key]) !== '') {
                meta_capi_set($key, meta_capi_encrypt(preg_replace('/\s+/', '', (string) $post[$key])));
            }
        }

        if (isset($post['stage_map']) && is_array($post['stage_map'])) {
            $map = [];
            foreach (meta_capi_statuses() as $id => $name) {
                $map[(string) $id] = meta_capi_clean_event_name(strip_tags((string) ($post['stage_map'][$id] ?? '')));
            }
            meta_capi_set('meta_capi_stage_map', json_encode($map));
        }
    }

    /** Lead Ads import settings (separate form on the Lead Ads screen). */
    public function save_import()
    {
        $this->require_post();
        $this->require_edit();
        $post = $this->input->post(null, false);

        $page_id = trim((string) ($post['meta_capi_page_id'] ?? ''));
        if (preg_match('/^\d{0,25}$/', $page_id)) {
            meta_capi_set('meta_capi_page_id', $page_id);
        }
        meta_capi_set('meta_capi_import_enabled', !empty($post['meta_capi_import_enabled']) ? '1' : '0');
        foreach (['meta_capi_import_status', 'meta_capi_import_source', 'meta_capi_import_assigned'] as $key) {
            meta_capi_set($key, (string) (int) ($post[$key] ?? 0));
        }
        meta_capi_set('meta_capi_import_interval', (string) max(1, min(1440, (int) ($post['meta_capi_import_interval'] ?? 5))));
        meta_capi_set('meta_capi_import_tags', mb_substr(trim(strip_tags((string) ($post['meta_capi_import_tags'] ?? ''))), 0, 191));

        $since = trim((string) ($post['meta_capi_import_since'] ?? ''));
        meta_capi_set('meta_capi_import_since', preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) ? $since : '');

        if (!empty($post['meta_capi_page_token_clear'])) {
            meta_capi_set('meta_capi_page_token', '');
        } elseif (trim((string) ($post['meta_capi_page_token'] ?? '')) !== '') {
            meta_capi_set('meta_capi_page_token', meta_capi_encrypt(preg_replace('/\s+/', '', (string) $post['meta_capi_page_token'])));
        }

        foreach ((array) ($post['form_active'] ?? []) as $form_id => $on) {
            $this->db->where('form_id', (string) $form_id)->update(db_prefix() . 'meta_capi_forms', ['active' => (int) (bool) $on]);
        }

        set_alert('success', _l('meta_capi_settings_saved'));
        redirect(admin_url('meta_capi/lead_ads'));
    }

    /* ═══════════════════════════════ Actions ═════════════════════════════ */

    public function test()
    {
        $this->require_post();
        $this->require_edit();
        $this->json($this->meta_capi_model->test_connection());
    }

    public function sync_forms()
    {
        $this->require_post();
        $this->require_edit();
        $this->json($this->meta_capi_model->sync_forms());
    }

    public function import_now()
    {
        $this->require_post();
        $this->require_edit();
        $result = $this->meta_capi_model->import_leads('manual');
        $this->meta_capi_model->flush(500);
        $this->json($result);
    }

    public function flush_now()
    {
        $this->require_post();
        $this->require_edit();
        if (!meta_capi_sending_on()) {
            return $this->json(['ok' => false, 'message' => 'Sending is off or the dataset/token is missing (Settings).']);
        }
        $r = $this->meta_capi_model->flush(1000);
        $this->json(['ok' => true, 'message' => "Sent {$r['sent']}, failed {$r['failed']}, skipped {$r['skipped']}."]);
    }

    public function retry_failed()
    {
        $this->require_post();
        $this->require_edit();
        $n = $this->meta_capi_model->retry_failed();
        $r = $this->meta_capi_model->flush(1000);
        $this->json(['ok' => true, 'message' => "{$n} event(s) re-queued. Sent {$r['sent']}, failed {$r['failed']}, skipped {$r['skipped']}."]);
    }

    public function backfill()
    {
        $this->require_post();
        $this->require_edit();
        if (meta_capi_opt('meta_capi_enabled') !== '1') {
            return $this->json(['ok' => false, 'message' => 'Turn on "Send lead events to Meta" in Settings first.']);
        }
        $n = $this->meta_capi_model->backfill(7);
        $r = $this->meta_capi_model->flush(1000);
        $this->json(['ok' => true, 'message' => "{$n} event(s) queued from the last 7 days. Sent {$r['sent']}, failed {$r['failed']}, skipped {$r['skipped']}."]);
    }

    /* ─────────────────────────── Lead panel AJAX ───────────────────────── */

    public function lead_meta_id($lead_id = 0)
    {
        $this->require_post();
        $this->require_edit();
        $lead_id = (int) $lead_id;
        if (!$this->meta_capi_model->lead($lead_id)) {
            return $this->json(['ok' => false, 'message' => 'Lead not found.']);
        }

        $raw = trim((string) $this->input->post('meta_lead_id'));
        $id  = meta_capi_clean_lead_id($raw);
        if ($raw !== '' && $id === '') {
            return $this->json(['ok' => false, 'message' => 'A Meta lead ID is 15–17 digits.']);
        }
        $other = $id !== '' ? $this->meta_capi_model->lead_by_meta_id($id) : 0;
        if ($other && $other !== $lead_id) {
            return $this->json(['ok' => false, 'message' => 'That Meta lead ID is already on lead #' . $other . '.']);
        }

        if ($id === '') {
            $this->db->where('lead_id', $lead_id)->update(db_prefix() . 'meta_capi_leads', ['meta_lead_id' => '', 'updated_at' => date('Y-m-d H:i:s')]);
        } else {
            $this->meta_capi_model->save_meta($lead_id, ['meta_lead_id' => $id], 'manual');
        }

        $this->json(['ok' => true, 'message' => $id === '' ? 'Meta lead ID removed.' : 'Meta lead ID saved.']);
    }

    public function lead_send($lead_id = 0)
    {
        $this->require_post();
        $this->require_edit();
        if (!meta_capi_sending_on()) {
            return $this->json(['ok' => false, 'message' => 'Sending to Meta is off (Meta Conversions → Settings).']);
        }
        $id = $this->meta_capi_model->send_current_stage((int) $lead_id);
        if (!$id) {
            return $this->json(['ok' => false, 'message' => 'Nothing to send for this lead.']);
        }
        $this->meta_capi_model->flush(50);
        $row = $this->db->where('id', $id)->get(db_prefix() . 'meta_capi_events')->row();

        $this->json([
            'ok'      => $row && $row->status === 'sent',
            'message' => $row ? ('"' . $row->event_name . '": ' . $row->status . ($row->last_error ? ' — ' . $row->last_error : '')) : 'Queued.',
        ]);
    }

    private function json(array $data)
    {
        $this->output->set_content_type('application/json')->set_output(json_encode($data));
    }
}
