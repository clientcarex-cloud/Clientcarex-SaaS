<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Public endpoints of the "Connect with Facebook" hub (see
 * helpers/meta_capi_hub_helper.php). HMVC reads this file when the first URI
 * segment is "meta_capi" and resolves targets as "meta_capi/<value>".
 *
 *   /meta_capi/hub/{webhook|oauth|register|deauthorize|data_deletion|deletion}  (master)
 *   /meta_capi/hub_in/leadgen                                                   (every CRM)
 */
$route['meta_capi/hub/(:any)']   = 'meta_capi_hub/$1';
$route['meta_capi/hub_in/(:any)'] = 'meta_capi_hub_in/$1';
