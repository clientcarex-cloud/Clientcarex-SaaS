<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Public endpoints of the platform's Meta app. Master instance only.
 *
 *   GET|POST /meta_capi/hub/webhook        Meta webhooks (Page → leadgen)
 *   GET      /meta_capi/hub/oauth          OAuth redirect URI → back to the tenant
 *   POST     /meta_capi/hub/register       tenant tells us which Page it connected
 *   POST     /meta_capi/hub/deauthorize    Meta: someone removed the app
 *   POST     /meta_capi/hub/data_deletion  Meta: data deletion request
 *   GET      /meta_capi/hub/deletion       data-deletion instructions / status page
 *
 * See helpers/meta_capi_hub_helper.php for the design.
 */
class Meta_capi_hub extends App_Controller
{
    public function __construct()
    {
        parent::__construct();

        if (!defined('META_CAPI_MODULE_NAME') || !meta_capi_is_master()) {
            show_404();
        }
        meta_capi_hub_ensure_schema_once();
    }

    /* ═══════════════════════════════ Webhook ═════════════════════════════ */

    public function webhook()
    {
        $cfg = meta_capi_hub_config();

        // Subscription handshake when the callback URL is saved in the app.
        if ($this->method() === 'GET') {
            $mode      = (string) $this->input->get('hub_mode');
            $token     = (string) $this->input->get('hub_verify_token');
            $challenge = (string) $this->input->get('hub_challenge');
            // PHP turns "hub.mode" into "hub_mode"; read the raw query too.
            if ($mode === '') {
                parse_str((string) $this->input->server('QUERY_STRING'), $q);
                $mode      = (string) ($q['hub_mode'] ?? '');
                $token     = (string) ($q['hub_verify_token'] ?? '');
                $challenge = (string) ($q['hub_challenge'] ?? '');
            }
            if ($mode === 'subscribe' && $cfg['verify_token'] !== '' && hash_equals($cfg['verify_token'], $token)) {
                meta_capi_hub_log('webhook', 'Webhook subscription verified by Meta.');

                return $this->output->set_content_type('text/plain')->set_output($challenge);
            }
            meta_capi_hub_log('webhook', 'Rejected a webhook verification (wrong verify token).', 'error');

            return $this->output->set_status_header(403)->set_output('Forbidden');
        }

        $body = (string) file_get_contents('php://input');
        if (!meta_capi_hub_verify_meta($body, (string) $this->input->server('HTTP_X_HUB_SIGNATURE_256'))) {
            meta_capi_hub_log('webhook', 'Dropped a webhook with a bad signature.', 'error');

            return $this->output->set_status_header(403)->set_output('Bad signature');
        }

        $payload = json_decode($body, true);
        $jobs    = [];
        if (is_array($payload) && ($payload['object'] ?? '') === 'page') {
            foreach ((array) ($payload['entry'] ?? []) as $entry) {
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    if (($change['field'] ?? '') !== 'leadgen' || !is_array($change['value'] ?? null)) {
                        continue;
                    }
                    $v = $change['value'];
                    $jobs[] = [
                        'page_id'      => (string) ($v['page_id'] ?? $entry['id'] ?? ''),
                        'leadgen_id'   => (string) ($v['leadgen_id'] ?? ''),
                        'form_id'      => (string) ($v['form_id'] ?? ''),
                        'ad_id'        => (string) ($v['ad_id'] ?? ''),
                        'created_time' => (int) ($v['created_time'] ?? 0),
                    ];
                }
            }
        }

        // Meta wants a fast 200; deliver to tenants after the response is gone.
        $this->output->set_content_type('text/plain')->set_output('EVENT_RECEIVED');
        if ($jobs) {
            $hub = $this;
            register_shutdown_function(function () use ($hub, $jobs) {
                $hub->_deliver($jobs);
            });
        }
    }

    /** Shutdown callback; the leading underscore keeps CodeIgniter from routing it. */
    public function _deliver(array $jobs)
    {
        try {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $t = db_prefix() . 'meta_capi_hub_pages';
            foreach ($jobs as $job) {
                if ($job['page_id'] === '' || $job['leadgen_id'] === '') {
                    continue;
                }
                $routes = $this->db->where('page_id', $job['page_id'])->get($t)->result();
                if (!$routes) {
                    meta_capi_hub_log('webhook', 'Lead ' . $job['leadgen_id'] . ' for Page ' . $job['page_id'] . ': no CRM has connected this Page.', 'warn');
                    continue;
                }
                foreach ($routes as $route) {
                    $res = meta_capi_hub_post($route->inbox_url, ['type' => 'leadgen'] + $job, 20);
                    $this->db->where('id', $route->id)->update($t, [
                        'last_delivery_at' => date('Y-m-d H:i:s'),
                        'last_delivery_ok' => $res['ok'] ? 1 : 0,
                        'last_error'       => $res['ok'] ? '' : mb_substr($res['error'], 0, 500),
                        'deliveries'       => (int) $route->deliveries + 1,
                    ]);
                    meta_capi_hub_log(
                        'deliver',
                        'Lead ' . $job['leadgen_id'] . ' → ' . ($route->tenant ?: $route->inbox_url) . ': ' . ($res['ok'] ? (string) ($res['data']['message'] ?? 'delivered') : 'failed — ' . $res['error'] . ' (the CRM\'s scheduled import will pick it up)'),
                        $res['ok'] ? 'info' : 'error'
                    );
                }
            }
        } catch (Throwable $e) {
            log_message('error', 'Meta CAPI hub deliver: ' . $e->getMessage());
        }
    }

    /* ════════════════════════════ OAuth redirect ═════════════════════════ */

    /**
     * The one registered redirect URI. Checks the signed state and sends the
     * browser (with the one-time code) back to the tenant that started the
     * login; the tenant exchanges the code itself.
     */
    public function oauth()
    {
        $state = meta_capi_hub_state_read((string) $this->input->get('state'));
        if (!$state) {
            return $this->page('Connection link expired', 'This Facebook connection link is invalid or has expired. Go back to the CRM and click <strong>Connect with Facebook</strong> again.', 400);
        }

        $args = ['state' => (string) $this->input->get('state')];
        foreach (['code', 'error', 'error_reason', 'error_description'] as $key) {
            $value = (string) $this->input->get($key);
            if ($value !== '') {
                $args[$key] = $value;
            }
        }

        redirect($state['cb'] . '?' . http_build_query($args));
    }

    /* ═════════════════════════════ Registration ══════════════════════════ */

    public function register()
    {
        if ($this->method() !== 'POST') {
            return $this->json(405, ['ok' => false, 'message' => 'POST only.']);
        }
        $body = (string) file_get_contents('php://input');
        if (!meta_capi_hub_verify($body, (string) $this->input->server('HTTP_X_CCX_HUB_SIGNATURE'))) {
            return $this->json(403, ['ok' => false, 'message' => 'Bad signature.']);
        }
        $p  = json_decode($body, true) ?: [];
        $ok = meta_capi_hub_route(
            ($p['action'] ?? '') === 'remove' ? 'remove' : 'add',
            (string) ($p['page_id'] ?? ''),
            (string) ($p['inbox_url'] ?? ''),
            (string) ($p['tenant'] ?? ''),
            (string) ($p['page_name'] ?? '')
        );

        return $this->json($ok ? 200 : 422, ['ok' => $ok, 'message' => $ok ? 'Registered.' : 'Invalid Page or inbox URL.']);
    }

    /* ═══════════════════════ Meta platform callbacks ════════════════════ */

    public function deauthorize()
    {
        $data = $this->signed_request();
        meta_capi_hub_log('meta', 'Deauthorize callback' . ($data ? ' for app-scoped user ' . ($data['user_id'] ?? '?') : ' (unsigned, ignored)') . '.');

        return $this->json(200, ['ok' => true]);
    }

    /**
     * Data deletion request. The platform stores no Facebook profile data keyed
     * by the Facebook user: tokens belong to each CRM and are removed there with
     * "Disconnect". We acknowledge with a confirmation code and a status page.
     */
    public function data_deletion()
    {
        $data = $this->signed_request();
        if (!$data) {
            return $this->json(400, ['error' => 'Invalid signed_request']);
        }
        $code = strtoupper(substr(hash('sha256', ($data['user_id'] ?? '') . '|' . microtime(true)), 0, 12));
        meta_capi_hub_log('meta', 'Data deletion request ' . $code . ' for app-scoped user ' . ($data['user_id'] ?? '?') . '.');

        return $this->json(200, [
            'url'               => meta_capi_hub_url('deletion') . '?code=' . $code,
            'confirmation_code' => $code,
        ]);
    }

    public function deletion()
    {
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $this->input->get('code')));
        $html = '';
        if ($code !== '') {
            $html .= '<p class="ok">Request <strong>' . html_escape($code) . '</strong> received. ClientCareX keeps no Facebook profile data about you outside the CRM workspaces you connected; any access tokens are removed when the workspace disconnects or when you remove the app.</p>';
        }
        $html .= '<h2>How to delete your data</h2>
            <ol>
              <li>In your ClientCareX CRM, open <strong>Meta Conversions → Settings</strong> and click <strong>Disconnect Facebook</strong>. This deletes the stored access token and stops all lead imports and event sending.</li>
              <li>On Facebook, open <strong>Settings &amp; privacy → Settings → Business integrations</strong> (or Meta Business Suite → Settings → Integrations → Connected apps), find <strong>ClientCareX CRM</strong> and click <strong>Remove</strong>.</li>
              <li>To remove leads already imported into a CRM, ask that business (the CRM owner) or write to the address below.</li>
            </ol>
            <p>Questions: contact ClientCareX AI Private Limited through <a href="https://clientcarex.com">clientcarex.com</a>.</p>';

        return $this->page('Data deletion — ClientCareX CRM', $html);
    }

    /* ═══════════════════════════════ Helpers ═════════════════════════════ */

    /** Meta's signed_request: base64url(sig).base64url(json), HMAC-SHA256 with the app secret. */
    private function signed_request()
    {
        $sr     = (string) $this->input->post('signed_request');
        $secret = meta_capi_hub_config()['secret'];
        if ($sr === '' || $secret === '' || strpos($sr, '.') === false) {
            return null;
        }
        [$sig, $payload] = explode('.', $sr, 2);
        if (!hash_equals(hash_hmac('sha256', $payload, $secret, true), meta_capi_b64url_decode($sig))) {
            return null;
        }
        $data = json_decode(meta_capi_b64url_decode($payload), true);

        return is_array($data) ? $data : null;
    }

    private function method()
    {
        return strtoupper((string) $this->input->server('REQUEST_METHOD'));
    }

    private function json($status, array $data)
    {
        $this->output->set_status_header($status)->set_content_type('application/json')->set_output(json_encode($data));
    }

    private function page($title, $html, $status = 200)
    {
        $this->output->set_status_header($status)->set_content_type('text/html')->set_output(
            '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . html_escape($title) . '</title>'
            . '<style>body{font-family:-apple-system,Segoe UI,Roboto,sans-serif;max-width:680px;margin:48px auto;padding:0 20px;color:#1f2937;line-height:1.6}h1{font-size:22px}h2{font-size:17px;margin-top:28px}.ok{background:#ecfdf5;border:1px solid #a7f3d0;padding:12px 14px;border-radius:8px}</style>'
            . '</head><body><h1>' . html_escape($title) . '</h1>' . $html . '</body></html>'
        );
    }
}

