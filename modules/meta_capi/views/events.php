<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $mcx_more = count($events) > 50; $recent = array_slice($events, 0, 50); ?>
<div id="wrapper">
    <div class="content">
        <div class="mcx-wrap">
            <?php $active = 'events'; include __DIR__ . '/_nav.php'; ?>

            <div class="mcx-card">
                <div class="mcx-card-head">
                    <h3>Events sent to Meta</h3>
                    <div class="mcx-card-actions">
                        <?php foreach (['' => 'All', 'sent' => 'Sent', 'pending' => 'Waiting', 'failed' => 'Failed', 'skipped' => 'Skipped'] as $mcx_k => $mcx_l) { ?>
                            <a href="<?= admin_url('meta_capi/events' . ($mcx_k !== '' ? '?status=' . $mcx_k : '')); ?>" class="mcx-btn mcx-btn-sm <?= $status === $mcx_k ? 'mcx-btn-primary' : ''; ?>"><?= $mcx_l; ?></a>
                        <?php } ?>
                    </div>
                </div>
                <div class="mcx-card-body">
                    <?php if (!count($recent)) { ?>
                        <p class="mcx-muted">No events<?= $status ? ' with this status' : ''; ?>.</p>
                    <?php } else { include __DIR__ . '/_events_table.php'; } ?>

                    <div class="mcx-pager">
                        <?php if ($page > 1) { ?><a class="mcx-btn mcx-btn-sm" href="<?= admin_url('meta_capi/events?status=' . $status . '&page=' . ($page - 1)); ?>">&larr; Newer</a><?php } ?>
                        <?php if ($mcx_more) { ?><a class="mcx-btn mcx-btn-sm" href="<?= admin_url('meta_capi/events?status=' . $status . '&page=' . ($page + 1)); ?>">Older &rarr;</a><?php } ?>
                    </div>
                    <p class="mcx-hint">"Skipped" events were never sent — usually a lead with no Meta lead ID while Settings → "Which leads" is set to Meta leads only, or an event older than Meta's 7-day window.</p>
                </div>
            </div>
        </div>
    </div>
</div>
<?php init_tail(); ?>
</body>
</html>
