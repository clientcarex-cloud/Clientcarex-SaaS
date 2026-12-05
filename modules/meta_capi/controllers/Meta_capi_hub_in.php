<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Inbox for leads the master hub forwards to this CRM.
 *
 *   POST /meta_capi/hub_in/leadgen
 *
 * Body: {"type":"leadgen","page_id":…,"leadgen_id":…,"form_id":…,…}, signed by
 * the master (X-CCX-Hub-Signature). The webhook only says "lead X arrived";
 * this CRM then fetches the lead from Meta with its own token and saves it in
 * its own request, so every lead hook runs exactly as for a manual import.
 */
class Meta_capi_hub_in extends App_Controller
{
    public function __construct()
    {
        parent::__construct();

        if (!defined('META_CAPI_MODULE_NAME')) {
            show_404();
        }
        meta_capi_maybe_upgrade_schema();
        $this->load->model('meta_capi/meta_capi_model');
    }

    public function leadgen()
    {
        if (strtoupper((string) $this->input->server('REQUEST_METHOD')) !== 'POST') {
            return $this->reply(405, ['ok' => false, 'message' => 'POST only.']);
        }
        $body = (string) file_get_contents('php://input');
        if (!meta_capi_hub_verify($body, (string) $this->input->server('HTTP_X_CCX_HUB_SIGNATURE'))) {
            return $this->reply(403, ['ok' => false, 'message' => 'Bad signature.']);
        }

        $p       = json_decode($body, true) ?: [];
        $page_id = preg_replace('/\D+/', '', (string) ($p['page_id'] ?? ''));
        $lead_id = preg_replace('/\D+/', '', (string) ($p['leadgen_id'] ?? ''));

        if ($page_id === '' || $lead_id === '') {
            return $this->reply(422, ['ok' => false, 'message' => 'page_id and leadgen_id are required.']);
        }
        if ($page_id !== meta_capi_opt('meta_capi_page_id')) {
            // Stale route (the CRM switched Page): tell the hub to forget it.
            meta_capi_hub_register('remove', $page_id);

            return $this->reply(409, ['ok' => false, 'message' => 'This CRM is not connected to Page ' . $page_id . ' any more.']);
        }
        if (meta_capi_opt('meta_capi_import_enabled') !== '1') {
            return $this->reply(200, ['ok' => true, 'message' => 'Lead import is switched off in this CRM; ignored.']);
        }

        $result = $this->meta_capi_model->import_by_leadgen_id($lead_id, preg_replace('/\D+/', '', (string) ($p['form_id'] ?? '')));

        // Send the new "Lead" event after the hub has its answer.
        if (meta_capi_sending_on()) {
            register_shutdown_function('meta_capi_shutdown_flush');
        }

        return $this->reply($result['ok'] ? 200 : 502, $result);
    }

    private function reply($status, array $data)
    {
        $this->output->set_status_header($status)->set_content_type('application/json')->set_output(json_encode($data));
    }
}
