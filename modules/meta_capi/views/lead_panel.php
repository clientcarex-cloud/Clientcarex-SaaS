<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php $mcx_edit = meta_capi_can('edit'); ?>
<div class="col-md-12 mcx-lead-panel" data-lead="<?= (int) $lead_id; ?>">
    <hr class="hr-panel-separator" />
    <h4 class="tw-font-semibold tw-text-base tw-mb-2"><i class="fa-brands fa-meta"></i> Meta Conversions</h4>

    <?php if ($meta && ($meta->campaign_name || $meta->form_name || $meta->ad_name)) { ?>
        <p class="text-muted tw-text-sm tw-mb-2">
            <?= html_escape(implode(' · ', array_filter([$meta->platform === 'ig' ? 'Instagram' : ($meta->platform === 'fb' ? 'Facebook' : ''), $meta->campaign_name, $meta->adset_name, $meta->ad_name, $meta->form_name ? 'Form: ' . $meta->form_name : '']))); ?>
        </p>
    <?php } ?>

    <div class="mcx-lp-row">
        <label class="tw-text-sm tw-font-medium">Meta lead ID</label>
        <?php if ($mcx_edit) { ?>
            <input type="text" class="form-control input-sm mcx-lp-id" value="<?= html_escape($meta->meta_lead_id ?? ''); ?>" placeholder="15–17 digits, from Meta">
            <button type="button" class="btn btn-default btn-sm mcx-lp-save" data-url="<?= admin_url('meta_capi/lead_meta_id/' . (int) $lead_id); ?>">Save</button>
            <button type="button" class="btn btn-primary btn-sm mcx-lp-send" data-url="<?= admin_url('meta_capi/lead_send/' . (int) $lead_id); ?>" title="Send this lead's current stage to Meta now"><i class="fa fa-paper-plane"></i> Send stage</button>
        <?php } else { ?>
            <span><?= html_escape(($meta->meta_lead_id ?? '') ?: '—'); ?></span>
        <?php } ?>
    </div>

    <?php if (count($events)) { ?>
        <table class="table table-condensed tw-text-sm tw-mt-2 mcx-lp-events">
            <tbody>
            <?php foreach ($events as $mcx_ev) { ?>
                <tr>
                    <td><strong><?= html_escape($mcx_ev->event_name); ?></strong></td>
                    <td><?= meta_capi_status_badge($mcx_ev->status); ?><?php if ($mcx_ev->last_error) { ?> <span class="text-danger" title="<?= html_escape($mcx_ev->last_error); ?>"><i class="fa fa-circle-exclamation"></i></span><?php } ?></td>
                    <td class="text-muted"><?= html_escape(_dt($mcx_ev->sent_at ?: $mcx_ev->created_at)); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    <?php } else { ?>
        <p class="text-muted tw-text-sm tw-mt-2">No events reported for this lead yet.</p>
    <?php } ?>
</div>
<script>
(function ($) {
    if (!$ || window.mcxLeadPanelBound) { return; }
    window.mcxLeadPanelBound = true;
    function post(btn, data) {
        var $b = $(btn).prop('disabled', true);
        $.post($b.data('url'), data || {}).done(function (r) {
            r = typeof r === 'string' ? JSON.parse(r) : r;
            alert_float(r.ok ? 'success' : 'warning', r.message || 'Done');
        }).fail(function () { alert_float('danger', 'Request failed'); })
          .always(function () { $b.prop('disabled', false); });
    }
    $(document).on('click', '.mcx-lp-save', function () {
        post(this, { meta_lead_id: $(this).closest('.mcx-lead-panel').find('.mcx-lp-id').val() });
    });
    $(document).on('click', '.mcx-lp-send', function () { post(this); });
})(window.jQuery);
</script>
