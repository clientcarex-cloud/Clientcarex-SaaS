<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<div class="modal-header">
    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
        <span aria-hidden="true">&times;</span>
    </button>
    <div class="tw-flex tw-justify-between tw-items-center">
        <h4 class="modal-title tw-flex tw-items-center">
            <?php if (isset($lead)) { ?>
                <?php $name = !empty($lead->name) ? $lead->name : (!empty($lead->company) ? $lead->company : _l('lead')); ?>
                #<?= $lead->id; ?> -
                <?= e($name); ?>
                <div class="tw-ml-3 -tw-mt-px">
                    <?php if ($lead->lost == 1) { ?>
                        <span class="label label-danger"><?= _l('lead_lost'); ?></span>
                    <?php } elseif ($lead->junk == 1) { ?>
                        <span class="label label-warning"><?= _l('lead_junk'); ?></span>
                    <?php } elseif (total_rows(db_prefix() . 'clients', ['leadid' => $lead->id])) { ?>
                        <span class="label label-success"><?= _l('lead_is_client'); ?></span>
                    <?php } ?>
                </div>
            <?php } else { ?>
                <?= _l('add_new', _l('lead_lowercase')); ?>
            <?php } ?>
        </h4>
    </div>

</div>
<div class="modal-body">
    <div class="row">
        <div class="col-md-12">
            <?php if (isset($lead)) {
                echo form_hidden('leadid', $lead->id);
            } ?>
            <div class="top-lead-menu">
                <?php if (isset($lead)) { ?>
                    <div class="horizontal-scrollable-tabs tw-mb-10">
                        <div class="scroller arrow-left"><i class="fa fa-angle-left"></i></div>
                        <div class="scroller arrow-right"><i class="fa fa-angle-right"></i></div>
                        <div class="horizontal-tabs">
                            <ul class="nav nav-tabs nav-tabs-horizontal nav-tabs-segmented<?= !isset($lead) ? ' lead-new' : '' ?>"
                                role="tablist">
                                <li role="presentation" class="active">
                                    <a href="#tab_lead_profile" aria-controls="tab_lead_profile" role="tab"
                                        data-toggle="tab">
                                        <i class="fa-regular fa-user menu-icon"></i>
                                        <?= _l('lead_profile'); ?>
                                    </a>
                                </li>
                                <?php if (isset($lead)) { ?>
                                    <li role="presentation">
                                        <a href="#lead_notes" aria-controls="lead_notes" role="tab" data-toggle="tab">
                                            <i class="fa-solid fa-phone menu-icon"></i>
                                            Call Logs<?php
                                            if ($total_notes > 0) {
                                                echo ' <span class="badge">' . $total_notes . '</span>';
                                            }
                                            ?>
                                        </a>
                                    </li>
                                    <li role="presentation">
                                        <a href="#lead_reminders"
                                            onclick="initDataTable('.table-reminders-leads', admin_url + 'misc/get_reminders/' + <?= e($lead->id); ?> + '/' + 'lead', undefined, undefined,undefined,[1, 'asc']);"
                                            aria-controls="lead_reminders" role="tab" data-toggle="tab">
                                            <i class="fa-regular fa-bell menu-icon"></i>
                                            <?= _l('leads_reminders_tab');
                                            if ($total_reminders > 0) {
                                                echo ' <span class="badge">' . $total_reminders . '</span>';
                                            }
                                            ?>
                                        </a>
                                    </li>
                                    <li role="presentation">
                                        <a href="#attachments" aria-controls="attachments" role="tab" data-toggle="tab">
                                            <i class="fa-solid fa-paperclip menu-icon"></i>
                                            <?= _l('lead_attachments');
                                            if ($total_attachments > 0) {
                                                echo ' <span class="badge">' . $total_attachments . '</span>';
                                            }
                                            ?>
                                        </a>
                                    </li>
                                    <li role="presentation">
                                        <a href="#lead_activity" aria-controls="lead_activity" role="tab" data-toggle="tab">
                                            <i class="fa-solid fa-grip-lines-vertical menu-icon"></i>
                                            <?= _l('lead_add_edit_activity'); ?>
                                        </a>
                                    </li>
                                    <?php if (count($mail_activity) > 0 || isset($show_email_activity) && $show_email_activity) { ?>
                                        <li role="presentation">
                                            <a href="#tab_email_activity" aria-controls="tab_email_activity" role="tab"
                                                data-toggle="tab">
                                                <i class="fa-regular fa-envelope menu-icon"></i>
                                                <?= hooks()->apply_filters('lead_email_activity_subject', _l('lead_email_activity')); ?>
                                            </a>
                                        </li>
                                    <?php } ?>
                                    <?php if (is_gdpr() && (get_option('gdpr_enable_lead_public_form') == '1' || get_option('gdpr_enable_consent_for_leads') == '1')) { ?>
                                        <li role="presentation">
                                            <a href="#gdpr" aria-controls="gdpr" role="tab" data-toggle="tab">
                                                <i class="fa-solid fa-gavel menu-icon"></i>
                                                <?= _l('gdpr_short'); ?>
                                            </a>
                                        </li>
                                    <?php } ?>
                                <?php } ?>
                                <?php hooks()->do_action('after_lead_lead_tabs', $lead ?? null); ?>
                            </ul>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <!-- Tab panes -->
            <div class="tab-content">
                <!-- from leads modal -->
                <div role="tabpanel" class="tab-pane active" id="tab_lead_profile">
                    <?php $this->load->view('ccx_leads/lead_profile'); ?>
                </div>
                <?php if (isset($lead)) { ?>
                    <div role="tabpanel" class="tab-pane" id="lead_notes">
                        <?= form_open(admin_url('ccx_leads/add_call_log'), ['id' => 'lead-notes']); ?>
                        <input type="hidden" name="lead_id" value="<?= (int) $lead->id; ?>">
                        <?php if (ccx_leads_can_change_status($lead->id, $lead->assigned, $lead->addedfrom)) {
                            $ccx_is_customer = total_rows(db_prefix() . 'clients', ['leadid' => $lead->id]) > 0;
                            $ccx_cur_name = '-';
                            if ($lead->lost == 1) {
                                $ccx_cur_name = _l('lead_lost');
                            } elseif ($lead->junk == 1) {
                                $ccx_cur_name = _l('lead_junk');
                            } else {
                                foreach ($statuses as $ccx_st) {
                                    if ((int) $ccx_st['id'] === (int) $lead->status) {
                                        $ccx_cur_name = $ccx_st['name'];
                                    }
                                }
                            } ?>
                            <div class="form-group ccx-calllog-status">
                                <label for="ccx_calllog_status" class="control-label">Update lead status <span class="text-muted">(optional)</span></label>
                                <select id="ccx_calllog_status" name="status" class="form-control">
                                    <option value="">Keep current status — <?= e($ccx_cur_name); ?></option>
                                    <?php foreach ($statuses as $ccx_st) {
                                        if ($lead->lost != 1 && $lead->junk != 1 && (int) $ccx_st['id'] === (int) $lead->status) {
                                            continue;
                                        } ?>
                                        <option value="<?= (int) $ccx_st['id']; ?>"><?= e($ccx_st['name']); ?></option>
                                    <?php } ?>
                                    <?php if ($lead->lost == 1 || $lead->junk == 1) { ?>
                                        <?php $ccx_prev = '';
                                        foreach ($statuses as $ccx_st) {
                                            if ((int) $ccx_st['id'] === (int) $lead->last_lead_status) {
                                                $ccx_prev = $ccx_st['name'];
                                            }
                                        } ?>
                                        <option value="restore">Restore<?= $ccx_prev !== '' ? ' to ' . e($ccx_prev) : ''; ?> (unmark <?= $lead->lost == 1 ? 'lost' : 'junk'; ?>)</option>
                                    <?php } elseif (!$ccx_is_customer) { ?>
                                        <option value="lost"><?= _l('lead_lost'); ?></option>
                                        <option value="junk"><?= _l('lead_junk'); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        <?php } ?>
                        <div class="form-group">
                            <?php $this->load->view('ccx_leads/_call_log_presets', ['target' => 'lead_note_description']); ?>
                            <textarea id="lead_note_description" name="call_log" class="form-control"
                                rows="4" placeholder="Pick a quick answer above or type the call notes…"></textarea>
                        </div>
                        <div class="lead-select-date-contacted">
                            <?= render_datetime_input('custom_contact_date', 'lead_add_edit_datecontacted', _dt(date('Y-m-d H:i:s')), ['data-date-end-date' => date('Y-m-d')]); ?>
                        </div>
                        <?php /* Every call log counts as "I got in touch" (sets last contact). */ ?>
                        <button type="submit"
                            class="btn btn-primary pull-right"><?= _l('lead_add_edit_add_note'); ?></button>
                        <?= form_close(); ?>
                        <div class="clearfix"></div>
                        <hr />
                        <?php
                        $len = count($notes);
                        $i = 0;

                        foreach ($notes as $note) { ?>
                            <div class="media lead-note">
                                <a href="<?= admin_url('profile/' . $note['addedfrom']); ?>" target="_blank">
                                    <?= staff_profile_image($note['addedfrom'], ['staff-profile-image-small', 'pull-left mright10']); ?>
                                </a>
                                <div class="media-body">
                                    <?php if ($note['addedfrom'] == get_staff_user_id() || is_admin()) { ?>
                                        <a href="#" class="pull-right text-muted"
                                            onclick="ccx_delete_lead_note(this,<?= e($note['id']); ?>, <?= e($lead->id); ?>);return false;">
                                            <i class="fa-regular fa-trash-can"></i>
                                        </a>

                                        <a href="#" class="pull-right text-muted tw-mr-3"
                                            onclick="toggle_edit_note(<?= e($note['id']); ?>);return false;">
                                            <i class="fa-regular fa-pen-to-square"></i>
                                        </a>
                                    <?php } ?>

                                    <a href="<?= admin_url('profile/' . $note['addedfrom']); ?>" target="_blank">
                                        <h5 class="media-heading tw-font-semibold tw-mb-0">
                                            <?php if (!empty($note['date_contacted'])) { ?>
                                                <span data-toggle="tooltip" data-title="<?= e(ccx_dt($note['date_contacted'])); ?>">
                                                    <i class="fa fa-phone-square text-success" aria-hidden="true"></i>
                                                </span>
                                            <?php } ?>
                                            <?= e(get_staff_full_name($note['addedfrom'])); ?>
                                        </h5>
                                        <span class="tw-text-sm tw-text-neutral-500">
                                            <?= e(_l('lead_note_date_added', ccx_dt($note['dateadded']))); ?>
                                        </span>
                                    </a>

                                    <div data-note-description="<?= e($note['id']); ?>"
                                        class="text-muted tw-leading-relaxed mtop10">
                                        <?= process_text_content_for_display($note['description']); ?>
                                    </div>
                                    <div data-note-edit-textarea="<?= e($note['id']); ?>" class="hide mtop15">
                                        <?= render_textarea('note', '', $note['description']); ?>
                                        <div class="text-right">
                                            <button type="button" class="btn btn-default"
                                                onclick="toggle_edit_note(<?= e($note['id']); ?>);return false;">
                                                <?= _l('cancel'); ?>
                                            </button>
                                            <button type="button" class="btn btn-primary"
                                                onclick="edit_note(<?= e($note['id']); ?>);">
                                                <?= _l('update_note'); ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <?php if ($i >= 0 && $i != $len - 1) {
                                    echo '<hr />';
                                }
                                ?>
                            </div>
                            <?php $i++;
                        } ?>
                    </div>
                    <div role="tabpanel" class="tab-pane" id="lead_reminders">
                        <a href="#" data-toggle="modal" class="btn btn-primary"
                            data-target=".reminder-modal-lead-<?= e($lead->id); ?>"><i class="fa-regular fa-bell"></i>
                            <?= _l('lead_set_reminder_title'); ?></a>
                        <hr />
                        <?php render_datatable([_l('reminder_description'), _l('reminder_date'), _l('reminder_staff'), _l('reminder_is_notified')], 'reminders-leads'); ?>
                    </div>
                    <div role="tabpanel" class="tab-pane" id="attachments">
                        <?= form_open('admin/leads/add_lead_attachment', ['class' => 'dropzone mtop15 mbot15', 'id' => 'lead-attachment-upload']); ?>
                        <?= form_close(); ?>
                        <?php if (get_option('dropbox_app_key') != '') { ?>
                            <hr />
                            <div class=" pull-left">
                                <?php if (count($lead->attachments) > 0) { ?>
                                    <a href="<?= admin_url('leads/download_files/' . $lead->id); ?>" class="bold">
                                        <?= _l('download_all'); ?>
                                        (.zip)
                                    </a>
                                <?php } ?>
                            </div>
                            <div class="tw-flex tw-justify-end tw-items-center tw-space-x-2">
                                <button class="gpicker">
                                    <i class="fa-brands fa-google" aria-hidden="true"></i>
                                    <?= _l('choose_from_google_drive'); ?>
                                </button>
                                <div id="dropbox-chooser-lead"></div>
                            </div>
                            <div class=" clearfix"></div>
                        <?php } ?>
                        <?php if (count($lead->attachments) > 0) { ?>
                            <div class="mtop20" id="lead_attachments">
                                <?php $this->load->view('ccx_leads/leads_attachments_template', ['attachments' => $lead->attachments]); ?>
                            </div>
                        <?php } ?>
                    </div>
                    <div role="tabpanel" class="tab-pane" id="lead_activity">
                        <div>
                            <div class="activity-feed">
                                <?php foreach ($activity_log as $log) { ?>
                                    <div class="feed-item">
                                        <div class="date">
                                            <span class="text-has-action" data-toggle="tooltip"
                                                data-title="<?= e(ccx_dt($log['date'])); ?>">
                                                <?= e(time_ago($log['date'])); ?>
                                            </span>
                                        </div>
                                        <div class="text">
                                            <?php if ($log['staffid'] != 0) { ?>
                                                <a href="<?= admin_url('profile/' . $log['staffid']); ?>">
                                                    <?= staff_profile_image($log['staffid'], ['staff-profile-xs-image pull-left mright5']);
                                                    ?>
                                                </a>
                                                <?php
                                            }
                                            $additional_data = '';
                                            if (!empty($log['additional_data'])) {
                                                $additional_data = unserialize($log['additional_data']);
                                                echo ($log['staffid'] == 0) ? _l($log['description'], $additional_data) : e($log['full_name']) . ' - ' . _l($log['description'], $additional_data);
                                            } else {
                                                echo e($log['full_name']) . ' - ';

                                                if ($log['custom_activity'] == 0) {
                                                    echo e(_l($log['description']));
                                                } else {
                                                    echo process_text_content_for_display(_l($log['description'], '', false));
                                                }
                                            }
                                            ?>
                                        </div>
                                    </div>
                                <?php } ?>
                            </div>
                            <div class="col-md-12">
                                <?= render_textarea('lead_activity_textarea', '', '', ['placeholder' => _l('enter_activity')], [], 'mtop15'); ?>
                                <div class="text-right">
                                    <button id="lead_enter_activity" class="btn btn-primary"><?= _l('submit'); ?></button>
                                </div>
                            </div>
                            <div class="clearfix"></div>
                        </div>
                    </div>
                    <?php if (count($mail_activity) > 0 || isset($show_email_activity) && $show_email_activity) { ?>
                        <div role="tabpanel" class="tab-pane" id="tab_email_activity">
                            <?php hooks()->do_action('before_lead_email_activity', ['lead' => $lead, 'email_activity' => $mail_activity]); ?>
                            <?php foreach ($mail_activity as $_mail_activity) { ?>
                                <div class="lead-email-activity">
                                    <div class="media-left">
                                        <i class="fa-regular fa-envelope"></i>
                                    </div>
                                    <div class="media-body">
                                        <h4 class="bold no-margin lead-mail-activity-subject">
                                            <?= e($_mail_activity['subject']); ?>
                                            <br />
                                            <small
                                                class="text-muted display-block mtop5 font-medium-xs"><?= e(ccx_dt($_mail_activity['dateadded'])); ?></small>
                                        </h4>
                                        <div class="lead-mail-activity-body">
                                            <hr />
                                            <?= process_text_content_for_display($_mail_activity['body']); ?>
                                        </div>
                                        <hr />
                                    </div>
                                </div>
                                <div class="clearfix"></div>
                            <?php } ?>
                            <?php hooks()->do_action('after_lead_email_activity', ['lead_id' => $lead->id, 'emails' => $mail_activity]); ?>
                        </div>
                    <?php } ?>
                    <?php if (is_gdpr() && (get_option('gdpr_enable_lead_public_form') == '1' || get_option('gdpr_enable_consent_for_leads') == '1' || (get_option('gdpr_data_portability_leads') == '1') && is_admin())) { ?>
                        <div role="tabpanel" class="tab-pane" id="gdpr">
                            <?php if (get_option('gdpr_enable_lead_public_form') == '1') { ?>
                                <a href="<?= e($lead->public_url); ?>" target="_blank" class="mtop5">
                                    <?= _l('view_public_form'); ?>
                                </a>
                            <?php } ?>
                            <?php if (get_option('gdpr_data_portability_leads') == '1' && is_admin()) { ?>
                                <?php
                                if (get_option('gdpr_enable_lead_public_form') == '1') {
                                    echo ' | ';
                                }
                                ?>
                                <a href="<?= admin_url('leads/export/' . $lead->id); ?>">
                                    <?= _l('dt_button_export'); ?>
                                </a>
                            <?php } ?>
                            <?php if (get_option('gdpr_enable_lead_public_form') == '1' || (get_option('gdpr_data_portability_leads') == '1' && is_admin())) { ?>
                                <hr class="-tw-mx-3.5" />
                            <?php } ?>
                            <?php if (get_option('gdpr_enable_consent_for_leads') == '1') { ?>
                                <h4 class="no-mbot">
                                    <?= _l('gdpr_consent'); ?>
                                </h4>
                                <?php $this->load->view('admin/gdpr/lead_consent'); ?>
                                <hr />
                            <?php } ?>
                        </div>
                    <?php } ?>
                <?php } ?>
                <?php hooks()->do_action('after_lead_tabs_content', $lead ?? null); ?>
            </div>
        </div>
    </div>
    <?php
    // Panels other modules add here (e.g. Meta Conversions) are often floated
    // col-md-12 blocks. Keep them inside the modal body, in a row that clears
    // its floats, or they spill out under the white pop-up.
    ob_start();
    hooks()->do_action('lead_modal_profile_bottom', (isset($lead) ? $lead->id : ''));
    $ccx_modal_extras = trim(ob_get_clean());
    if ($ccx_modal_extras !== '') { ?>
        <div class="row ccx-lead-modal-extras clearfix"><?= $ccx_modal_extras; ?></div>
    <?php } ?>
</div>