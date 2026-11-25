<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Public capture endpoint — server-to-server, no session.
 *
 *   POST /web_forms/capture
 *   Header  X-Web-Forms-Key: <key from Web Forms → Settings>
 *   Body    JSON:
 *     {
 *       "ref": "a1b2c3…",              // unique per submission, makes retries safe
 *       "form": "contact",             // short form id
 *       "form_label": "Contact enquiry",
 *       "fields": [{"key":"name","label":"Name","value":"…"}, …]   // or {"name":"…", …}
 *       "page_url": "…", "referrer": "…", "ip": "…", "user_agent": "…",
 *       "submitted_at": "2026-11-25T10:00:00+05:30",
 *       "site_mailed": false
 *     }
 *
 * The row is stored first and the answer goes back straight away; the alert
 * email is sent after the response is flushed, so a slow mail server never
 * makes the website wait. If that send fails, cron retries it.
 */
class Web_forms_capture extends App_Controller
{
    public function __construct()
    {
        parent::__construct();
        if (web_forms_is_tenant()) {
            show_404(); // master account only
        }
        if (function_exists('web_forms_maybe_upgrade_schema')) {
            web_forms_maybe_upgrade_schema();
        }
        $this->load->model('web_forms/web_forms_model');
    }

    public function index()
    {
        if (strtoupper((string) $this->input->server('REQUEST_METHOD')) !== 'POST') {
            return $this->reply(405, ['ok' => false, 'error' => 'POST a JSON body to this URL.']);
        }

        $key      = (string) get_option('web_forms_api_key');
        $given    = (string) ($this->input->get_request_header('X-Web-Forms-Key', true) ?: '');
        $raw      = (string) file_get_contents('php://input');
        $payload  = json_decode($raw, true);
        if (!is_array($payload)) {
            $payload = $this->input->post(null, true) ?: [];
        }
        if ($given === '' && isset($payload['key'])) {
            $given = (string) $payload['key'];
        }
        unset($payload['key']);

        if ($key === '' || !hash_equals($key, $given)) {
            return $this->reply(401, ['ok' => false, 'error' => 'Invalid key.']);
        }
        if (empty($payload['fields']) || !is_array($payload['fields'])) {
            return $this->reply(422, ['ok' => false, 'error' => 'No fields in the submission.']);
        }

        try {
            $res = $this->web_forms_model->capture($payload, 'push', true);
        } catch (Throwable $e) {
            log_activity('Web Forms capture failed: ' . $e->getMessage());

            return $this->reply(500, ['ok' => false, 'error' => 'Could not store the submission.']);
        }

        $this->reply(200, ['ok' => true, 'id' => $res['id'], 'duplicate' => $res['duplicate']], false);

        // Response is out — now send the alert.
        if (!$res['duplicate']) {
            ignore_user_abort(true);
            @set_time_limit(60);
            $this->web_forms_model->send_alert($res['id']);
        }
    }

    private function reply($status, array $body, $stop = true)
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('Content-Length: ' . strlen($json));
        header('Connection: close');
        echo $json;

        // Hand the answer to the client now (PHP-FPM / LiteSpeed), keep running.
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        if ($stop) {
            exit;
        }
    }
}
