<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$mcx_checks = [
    ['ok' => meta_capi_opt('meta_capi_dataset_id') !== '', 'label' => 'CRM dataset ID entered', 'link' => 'settings'],
    ['ok' => meta_capi_token() !== '', 'label' => 'Conversions API access token saved', 'link' => 'settings'],
    ['ok' => meta_capi_opt('meta_capi_enabled') === '1', 'label' => 'Sending lead events is switched on', 'link' => 'settings'],
    ['ok' => $stats['meta_leads'] > 0, 'label' => 'Leads carry a Meta lead ID (Lead Ads import, Lead Sync or manual)', 'link' => 'lead_ads'],
    ['ok' => $stats['sent'] > 0, 'label' => 'Meta has received events', 'link' => 'events'],
    ['ok' => meta_capi_opt('meta_capi_last_cron') !== '' && time() - strtotime(meta_capi_opt_fresh('meta_capi_last_cron')) < 3600, 'label' => 'CRM cron is running (retries + Lead Ads polling)', 'link' => ''],
];
?>
<div id="wrapper">
    <div class="content">
        <div class="mcx-wrap">
            <?php $active = 'overview'; include __DIR__ . '/_nav.php'; ?>

            <div class="mcx-tiles">
                <div class="mcx-tile"><div class="mcx-tile-value"><?= (int) $stats['sent_24h']; ?></div><div class="mcx-tile-label">Events sent · 24 h</div></div>
                <div class="mcx-tile"><div class="mcx-tile-value"><?= (int) $stats['sent']; ?></div><div class="mcx-tile-label">Events sent · total</div></div>
                <div class="mcx-tile"><div class="mcx-tile-value"><?= (int) $stats['pending'] + (int) $stats['sending']; ?></div><div class="mcx-tile-label">Waiting to send</div></div>
                <div class="mcx-tile"><div class="mcx-tile-value <?= $stats['failed'] ? 'mcx-bad' : ''; ?>"><?= (int) $stats['failed']; ?></div><div class="mcx-tile-label">Failed</div></div>
                <div class="mcx-tile"><div class="mcx-tile-value"><?= (int) $stats['meta_leads']; ?></div><div class="mcx-tile-label">Leads with a Meta lead ID</div></div>
            </div>

            <div class="mcx-split">
                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3>Recent events</h3>
                            <div class="mcx-card-actions"><a href="<?= admin_url('meta_capi/events'); ?>" class="mcx-btn mcx-btn-sm">All events</a></div>
                        </div>
                        <div class="mcx-card-body">
                            <?php if (!count($recent)) { ?>
                                <div class="mcx-empty"><i class="fa-solid fa-paper-plane"></i><h4>Nothing reported yet</h4>
                                    <p class="mcx-muted">Once sending is on, every new lead and every status change lands here and goes to Meta within seconds.</p></div>
                            <?php } else { include __DIR__ . '/_events_table.php'; } ?>
                        </div>
                    </div>

                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3>Activity</h3></div>
                        <div class="mcx-card-body">
                            <?php if (!count($log)) { ?><p class="mcx-muted">No activity yet.</p><?php } ?>
                            <?php foreach ($log as $mcx_entry) { ?>
                                <div class="mcx-log-row <?= html_escape($mcx_entry->level); ?>">
                                    <span class="mcx-muted mcx-small"><?= html_escape(_dt($mcx_entry->created_at)); ?></span>
                                    <span class="mcx-badge <?= $mcx_entry->level === 'error' ? 'bad' : ($mcx_entry->level === 'warn' ? 'warn' : 'info'); ?>"><?= html_escape($mcx_entry->type); ?></span>
                                    <span><?= html_escape($mcx_entry->message); ?></span>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-list-check"></i> Setup checklist</h3></div>
                        <div class="mcx-card-body">
                            <ul class="mcx-checklist">
                                <?php foreach ($mcx_checks as $mcx_check) { ?>
                                    <li class="<?= $mcx_check['ok'] ? 'ok' : ''; ?>">
                                        <i class="fa <?= $mcx_check['ok'] ? 'fa-circle-check' : 'fa-circle'; ?>"></i>
                                        <?php if ($mcx_check['link'] !== '') { ?><a href="<?= admin_url('meta_capi/' . $mcx_check['link']); ?>"><?= html_escape($mcx_check['label']); ?></a><?php } else { echo html_escape($mcx_check['label']); } ?>
                                    </li>
                                <?php } ?>
                            </ul>
                        </div>
                    </div>

                    <?php if (meta_capi_can('edit')) { ?>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3>Actions</h3></div>
                        <div class="mcx-card-body mcx-actions">
                            <button class="mcx-btn" data-mcx-post="<?= admin_url('meta_capi/test'); ?>"><i class="fa-solid fa-plug-circle-check"></i> Test connection</button>
                            <button class="mcx-btn" data-mcx-post="<?= admin_url('meta_capi/flush_now'); ?>" data-mcx-reload="1"><i class="fa-solid fa-paper-plane"></i> Send waiting events now</button>
                            <button class="mcx-btn" data-mcx-post="<?= admin_url('meta_capi/retry_failed'); ?>" data-mcx-reload="1"><i class="fa-solid fa-rotate"></i> Retry failed</button>
                            <button class="mcx-btn" data-mcx-post="<?= admin_url('meta_capi/backfill'); ?>" data-mcx-reload="1"
                                    data-mcx-confirm="Report every lead added or moved in the last 7 days to Meta? (Meta accepts nothing older.) Stages already reported are not sent twice."><i class="fa-solid fa-clock-rotate-left"></i> Send last 7 days</button>
                            <div class="mcx-hint">Last cron pass: <strong><?= html_escape(meta_capi_time_ago(meta_capi_opt_fresh('meta_capi_last_cron'))); ?></strong></div>
                        </div>
                    </div>
                    <?php } ?>

                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-circle-info"></i> How it works</h3></div>
                        <div class="mcx-card-body mcx-small">
                            <p>Meta's lead ads only know a form was filled. This module tells Meta what happened next —
                               <em>Contacted, Qualified, Site visit, Converted, Lost</em> — keyed on the Meta lead ID, so the
                               campaign can optimise for <strong>quality leads</strong> ("Conversion leads" goal) instead of cheap form fills.</p>
                            <ol class="mcx-steps">
                                <li>Leads arrive with their Meta lead ID (Lead Ads import tab, or Lead Sync from a sheet).</li>
                                <li>Your team works them in the CRM as usual.</li>
                                <li>Every stage change is sent to your CRM dataset through the Conversions API.</li>
                                <li>In Events Manager, pick the stage that matters as the optimisation event.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php init_tail(); ?>
</body>
</html>
