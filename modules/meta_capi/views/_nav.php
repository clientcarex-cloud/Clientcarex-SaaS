<?php defined('BASEPATH') or exit('No direct script access allowed');
/** Shared header + tabs. Expects $active in: overview | events | lead_ads | settings */
$mcx_nav = [
    'overview' => ['url' => admin_url('meta_capi'),          'icon' => 'fa-solid fa-gauge-high',        'label' => _l('meta_capi_overview')],
    'events'   => ['url' => admin_url('meta_capi/events'),   'icon' => 'fa-solid fa-paper-plane',       'label' => _l('meta_capi_events')],
    'lead_ads' => ['url' => admin_url('meta_capi/lead_ads'), 'icon' => 'fa-solid fa-file-arrow-down',   'label' => _l('meta_capi_lead_ads')],
    'settings' => ['url' => admin_url('meta_capi/settings'), 'icon' => 'fa-solid fa-sliders',           'label' => _l('meta_capi_settings')],
];
?>
<div class="mcx-header">
    <h1 class="mcx-title"><i class="fa-brands fa-meta"></i> <?= _l('meta_capi'); ?></h1>

    <div class="mcx-tabs">
        <?php foreach ($mcx_nav as $mcx_key => $mcx_tab) { ?>
            <a href="<?= $mcx_tab['url']; ?>" class="mcx-tab <?= ($active ?? '') === $mcx_key ? 'active' : ''; ?>">
                <i class="<?= $mcx_tab['icon']; ?>"></i> <?= $mcx_tab['label']; ?>
            </a>
        <?php } ?>
    </div>

    <div class="mcx-header-actions">
        <?php if (meta_capi_sending_on()) { ?>
            <span class="mcx-badge ok"><i class="fa fa-circle"></i> Sending to Meta</span>
        <?php } elseif (!meta_capi_is_configured()) { ?>
            <span class="mcx-badge warn"><i class="fa fa-plug"></i> Not connected</span>
        <?php } else { ?>
            <span class="mcx-badge bad"><i class="fa fa-pause"></i> Sending is off</span>
        <?php } ?>
        <?php if (meta_capi_opt('meta_capi_test_event_code') !== '') { ?>
            <span class="mcx-badge info" title="Events go to Test events only while a test code is set"><i class="fa fa-flask"></i> Test mode</span>
        <?php } ?>
    </div>
</div>
