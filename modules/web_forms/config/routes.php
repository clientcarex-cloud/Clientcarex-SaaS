<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Module routes (read by HMVC when the first URI segment is "web_forms").
 * Public, server-to-server capture endpoint:
 *
 *   POST /web_forms/capture
 */
$route['web_forms/capture'] = 'web_forms_capture/index';
