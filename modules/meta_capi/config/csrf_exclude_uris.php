<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Server-to-server endpoints with their own signatures (Meta's X-Hub-Signature
 * or the hub's X-CCX-Hub-Signature / signed_request), so no CSRF token. Both the
 * short route and the long HMVC form are listed; patterns match the full
 * pre-routing uri_string. See modules/lead_sync/config/csrf_exclude_uris.php.
 */
return [
    'meta_capi/hub/(webhook|register|deauthorize|data_deletion)',
    'meta_capi/meta_capi_hub/(webhook|register|deauthorize|data_deletion)',
    'meta_capi/hub_in/leadgen',
    'meta_capi/meta_capi_hub_in/leadgen',
];
