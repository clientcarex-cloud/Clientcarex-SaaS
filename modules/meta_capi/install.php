<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Meta Conversions — schema and options. Idempotent: it is the activation hook
 * and also re-runs by itself whenever META_CAPI_MODULE_VERSION moves on, which
 * is how every SaaS tenant picks up schema changes without a migration.
 */

meta_capi_ensure_schema();

foreach (meta_capi_default_options() as $meta_capi_option => $meta_capi_value) {
    // Secrets and bookkeeping are read in the same request they are written,
    // so they skip the autoload cache.
    $meta_capi_autoload = in_array($meta_capi_option, ['meta_capi_access_token', 'meta_capi_page_token', 'meta_capi_last_cron', 'meta_capi_last_import', 'meta_capi_last_import_msg'], true) ? 0 : 1;
    add_option($meta_capi_option, $meta_capi_value, $meta_capi_autoload);
}
