<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Web Forms — schema and default settings.
 * Idempotent: runs on activation and again from the version self-heal.
 * Nothing is guarded by table_exists() (CI caches the table list per request).
 */

// Master account only: never create anything inside a tenant's database.
if (function_exists('perfex_saas_is_tenant') && perfex_saas_is_tenant()) {
    return;
}

$CI = &get_instance();
$p  = db_prefix();

$CI->db->query("CREATE TABLE IF NOT EXISTS `{$p}web_forms_submissions` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `ref` VARCHAR(64) NOT NULL COMMENT 'submission id from the website, or log-<sha1> for log imports',
    `form` VARCHAR(60) NOT NULL DEFAULT 'contact',
    `form_label` VARCHAR(120) DEFAULT NULL,
    `name` VARCHAR(191) DEFAULT NULL,
    `email` VARCHAR(191) DEFAULT NULL,
    `phone` VARCHAR(60) DEFAULT NULL,
    `company` VARCHAR(191) DEFAULT NULL,
    `message` TEXT DEFAULT NULL,
    `fields` LONGTEXT DEFAULT NULL COMMENT 'JSON [{key,label,value}] — every field as submitted',
    `page_url` VARCHAR(500) DEFAULT NULL,
    `referrer` VARCHAR(500) DEFAULT NULL,
    `ip` VARCHAR(64) DEFAULT NULL,
    `user_agent` VARCHAR(500) DEFAULT NULL,
    `source` VARCHAR(10) NOT NULL DEFAULT 'push' COMMENT 'push | log',
    `site_mailed` TINYINT(1) DEFAULT NULL COMMENT 'did the website send its own email (null = unknown)',
    `status` VARCHAR(20) NOT NULL DEFAULT 'new' COMMENT 'new | contacted | qualified | closed | spam',
    `read_at` DATETIME DEFAULT NULL,
    `read_by` INT(11) DEFAULT NULL,
    `alert_status` VARCHAR(10) NOT NULL DEFAULT 'pending' COMMENT 'pending | sent | failed | skipped',
    `alert_attempts` INT(11) NOT NULL DEFAULT 0,
    `alert_error` TEXT DEFAULT NULL,
    `alert_sent_at` DATETIME DEFAULT NULL,
    `lead_id` INT(11) DEFAULT NULL,
    `notes` TEXT DEFAULT NULL,
    `submitted_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `ref` (`ref`),
    KEY `form` (`form`),
    KEY `status` (`status`),
    KEY `submitted_at` (`submitted_at`),
    KEY `alert_status` (`alert_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");


$defaults = [
    'web_forms_api_key'      => bin2hex(random_bytes(20)),
    // The addresses the website's own enquiry mail has always gone to.
    'web_forms_alert_emails' => 'care@clientcarex.com, digicarelynx@gmail.com',
    'web_forms_notify_staff' => '1',
    // The marketing site lives in /homepage of the master install.
    'web_forms_log_path'     => rtrim(FCPATH, '/\\') . '/homepage/storage/enquiries.log',
    'web_forms_log_sync'     => '1',
    'web_forms_log_offset'   => '0',
    'web_forms_log_last_sync' => '',
];
foreach ($defaults as $name => $value) {
    // add_option() never overwrites an existing value. autoload=0: these are
    // read rarely, and the offset must never be served from the request cache.
    add_option($name, $value, 0);
}

// Hand the website its connection file (url + key) — no manual step.
if (function_exists('web_forms_write_site_config')) {
    web_forms_write_site_config();
}
