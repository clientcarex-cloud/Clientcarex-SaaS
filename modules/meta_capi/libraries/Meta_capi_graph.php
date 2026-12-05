<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Thin Graph API client — just the calls this module makes, over cURL.
 *
 * Every call returns ['ok' => bool, 'code' => http, 'data' => array|null,
 * 'error' => string, 'error_code' => int, 'fbtrace_id' => string].
 * Tokens travel in the POST body / Authorization header, never logged.
 */
class Meta_capi_graph
{
    private $version;
    private $timeout;

    public function __construct($version = null, $timeout = null)
    {
        $version = trim((string) ($version ?? meta_capi_opt('meta_capi_api_version')));
        $this->version = preg_match('/^v\d+\.\d+$/', $version) ? $version : 'v24.0';
        $this->timeout = max(5, min(120, (int) ($timeout ?? meta_capi_opt('meta_capi_http_timeout'))));
    }

    public function url($path)
    {
        // META_CAPI_GRAPH_BASE lets a local test point at a mock server.
        $base = getenv('META_CAPI_GRAPH_BASE') ?: 'https://graph.facebook.com/';

        return rtrim($base, '/') . '/' . $this->version . '/' . ltrim($path, '/');
    }

    /* ────────────────────────── Conversions API ────────────────────────── */

    /** POST /{dataset_id}/events */
    public function send_events($dataset_id, $token, array $events, $test_event_code = '')
    {
        $body = [
            'data' => json_encode(array_values($events), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
        if ($test_event_code !== '') {
            $body['test_event_code'] = $test_event_code;
        }
        $body['partner_agent'] = 'clientcarex-crm';

        return $this->request('POST', rawurlencode($dataset_id) . '/events', $token, $body);
    }

    /** Validate the dataset and token together. */
    public function dataset($dataset_id, $token)
    {
        return $this->request('GET', rawurlencode($dataset_id), $token, ['fields' => 'id,name,last_fired_time,is_unavailable']);
    }

    /* ─────────────────────────────── Lead Ads ──────────────────────────── */

    /**
     * Lead retrieval wants a Page token. A system-user / user token that manages
     * the Page can mint one; a token that already IS a Page token cannot, and
     * is used as it is.
     */
    public function page_token($page_id, $token)
    {
        $res = $this->request('GET', rawurlencode($page_id), $token, ['fields' => 'id,name,access_token']);

        if ($res['ok'] && !empty($res['data']['access_token'])) {
            return ['ok' => true, 'token' => $res['data']['access_token'], 'name' => $res['data']['name'] ?? ''];
        }
        if ($res['ok']) {
            return ['ok' => true, 'token' => $token, 'name' => $res['data']['name'] ?? ''];
        }

        return ['ok' => false, 'token' => '', 'name' => '', 'error' => $res['error']];
    }

    public function forms($page_id, $page_token)
    {
        $out  = [];
        $path = rawurlencode($page_id) . '/leadgen_forms';
        $args = ['fields' => 'id,name,status,leads_count', 'limit' => 100];

        for ($guard = 0; $guard < 20; $guard++) {
            $res = $this->request('GET', $path, $page_token, $args);
            if (!$res['ok']) {
                return ['ok' => false, 'forms' => $out, 'error' => $res['error']];
            }
            foreach ((array) ($res['data']['data'] ?? []) as $form) {
                $out[] = $form;
            }
            $after = $res['data']['paging']['cursors']['after'] ?? '';
            if (empty($res['data']['paging']['next']) || $after === '') {
                break;
            }
            $args['after'] = $after;
        }

        return ['ok' => true, 'forms' => $out, 'error' => ''];
    }

    /**
     * Leads on one form created after $since (unix), oldest first is not
     * guaranteed by Meta, so the caller sorts.
     */
    public function leads($form_id, $page_token, $since, $max = 500)
    {
        $out  = [];
        $path = rawurlencode($form_id) . '/leads';
        $args = [
            'fields' => 'id,created_time,field_data,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,platform,is_organic',
            'limit'  => 100,
        ];
        if ($since > 0) {
            $args['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => (int) $since]]);
        }

        for ($guard = 0; $guard < 50 && count($out) < $max; $guard++) {
            $res = $this->request('GET', $path, $page_token, $args);
            if (!$res['ok']) {
                return ['ok' => false, 'leads' => $out, 'error' => $res['error']];
            }
            foreach ((array) ($res['data']['data'] ?? []) as $lead) {
                $out[] = $lead;
            }
            $after = $res['data']['paging']['cursors']['after'] ?? '';
            if (empty($res['data']['paging']['next']) || $after === '') {
                break;
            }
            $args['after'] = $after;
        }

        return ['ok' => true, 'leads' => $out, 'error' => ''];
    }

    /* ────────────────────────────── Transport ──────────────────────────── */

    public function request($method, $path, $token, array $params = [])
    {
        $url = $this->url($path);
        $ch  = curl_init();

        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];

        if ($method === 'GET') {
            if (count($params)) {
                $url .= '?' . http_build_query($params);
            }
        } else {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        }

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => strncmp($url, 'https://', 8) === 0,
            CURLOPT_USERAGENT      => 'ClientCareX-CRM-MetaCAPI/1.0',
        ]);

        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'error' => 'Network error: ' . $err, 'error_code' => 0, 'fbtrace_id' => ''];
        }

        $data = json_decode((string) $raw, true);

        if ($code >= 200 && $code < 300 && is_array($data) && !isset($data['error'])) {
            return ['ok' => true, 'code' => $code, 'data' => $data, 'error' => '', 'error_code' => 0, 'fbtrace_id' => (string) ($data['fbtrace_id'] ?? '')];
        }

        $e       = is_array($data) ? (array) ($data['error'] ?? []) : [];
        $message = trim((string) ($e['error_user_msg'] ?? '')) ?: trim((string) ($e['message'] ?? ''));
        if ($message === '') {
            $message = 'HTTP ' . $code . ': ' . mb_substr(strip_tags((string) $raw), 0, 300);
        } elseif (!empty($e['error_user_title'])) {
            $message = $e['error_user_title'] . ' — ' . $message;
        }

        return [
            'ok'         => false,
            'code'       => $code,
            'data'       => $data,
            'error'      => $message,
            'error_code' => (int) ($e['code'] ?? 0),
            'fbtrace_id' => (string) ($e['fbtrace_id'] ?? ''),
        ];
    }
}
