<?php defined('BASEPATH') or exit('No direct script access allowed');
/* Asked whenever a status is changed from the leads table: the status only changes once a call log is saved. */ ?>
<div class="modal fade" id="ccx-status-calllog-modal" tabindex="-1" role="dialog" aria-labelledby="ccx-sc-title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <form id="ccx-status-calllog-form" autocomplete="off">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="ccx-sc-title">Change status to <strong class="ccx-sc-status"></strong></h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted tw-mb-3">A call log is required to change the lead status.</p>
                    <input type="hidden" name="lead_id" value="">
                    <input type="hidden" name="status" value="">
                    <div class="form-group">
                        <label for="ccx_sc_note" class="control-label"><small class="req text-danger">* </small>Call log</label>
                        <?php $this->load->view('ccx_leads/_call_log_presets', ['target' => 'ccx_sc_note']); ?>
                        <textarea id="ccx_sc_note" name="call_log" class="form-control" rows="4"
                            placeholder="Pick a quick answer above or type the call notes…"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="ccx_sc_contact_date" class="control-label"><?= _l('lead_add_edit_datecontacted'); ?></label>
                        <div class="input-group date">
                            <input type="text" id="ccx_sc_contact_date" name="custom_contact_date" class="form-control datetimepicker"
                                data-date-end-date="<?= date('Y-m-d'); ?>" value="" placeholder="Now (leave blank)">
                            <div class="input-group-addon"><i class="fa-regular fa-calendar calendar-icon"></i></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?= _l('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary">Save call log &amp; change status</button>
                </div>
            </form>
        </div>
    </div>
</div>
