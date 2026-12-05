<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<div class="mcx-table-scroll">
    <table class="mcx-table">
        <thead><tr><th>Lead</th><th>Event</th><th>Why</th><th>Status</th><th>Matched on</th><th>Event time</th><th>Sent</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $mcx_ev) { ?>
            <tr>
                <td><a href="<?= admin_url('leads/index/' . (int) $mcx_ev->lead_id); ?>" target="_blank">#<?= (int) $mcx_ev->lead_id; ?> <?= html_escape($mcx_ev->lead_name ?: '(deleted)'); ?></a>
                    <?php if (!empty($mcx_ev->meta_lead_id)) { ?><div class="mcx-muted mcx-small">Meta <?= html_escape($mcx_ev->meta_lead_id); ?></div><?php } ?></td>
                <td class="mcx-strong"><?= html_escape($mcx_ev->event_name); ?><?php if ((int) $mcx_ev->test) { ?> <span class="mcx-badge info">test</span><?php } ?></td>
                <td class="mcx-muted"><?= html_escape($mcx_ev->trigger_type); ?></td>
                <td><?= meta_capi_status_badge($mcx_ev->status); ?>
                    <?php if ($mcx_ev->last_error) { ?><div class="mcx-small mcx-err"><?= html_escape($mcx_ev->last_error); ?></div><?php } ?>
                    <?php if ($mcx_ev->status === 'pending' && (int) $mcx_ev->attempts) { ?><div class="mcx-small mcx-muted">attempt <?= (int) $mcx_ev->attempts; ?>, next <?= html_escape(_dt($mcx_ev->next_attempt_at)); ?></div><?php } ?></td>
                <td class="mcx-small"><?= html_escape($mcx_ev->matched_on); ?></td>
                <td class="mcx-small"><?= html_escape(_dt(date('Y-m-d H:i:s', (int) $mcx_ev->event_time))); ?></td>
                <td class="mcx-small"><?= $mcx_ev->sent_at ? html_escape(_dt($mcx_ev->sent_at)) : '—'; ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
</div>
