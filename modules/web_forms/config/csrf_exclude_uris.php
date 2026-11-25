<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * CSRF exclusions: the website posts submissions server-to-server with no
 * session; the X-Web-Forms-Key header is the credential. Both the short route
 * and the long HMVC form are listed (patterns match the pre-routing URI).
 */
return [
    'web_forms/capture',
    'web_forms/web_forms_capture(/index)?',
];
