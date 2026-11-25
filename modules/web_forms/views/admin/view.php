<?php defined('BASEPATH') or exit('No direct script access allowed');
init_head();
$wf_h = function ($v) { return html_escape((string) $v); };
?>
<div id="wrapper">
<div class="content wf-wrap">
    <?php $this->load->view('admin/_nav'); ?>

    <div class="wf-crumbs">
        <a href="<?php echo admin_url('web_forms'); ?>"><i class="fa-solid fa-arrow-left"></i> All submissions</a>
        <span class="wf-pn">
            <?php if ($next) { ?><a class="btn btn-default btn-sm" href="<?php echo admin_url('web_forms/view/' . $next); ?>" title="Newer"><i class="fa-solid fa-chevron-left"></i></a><?php } ?>
            <?php if ($prev) { ?><a class="btn btn-default btn-sm" href="<?php echo admin_url('web_forms/view/' . $prev); ?>" title="Older"><i class="fa-solid fa-chevron-right"></i></a><?php } ?>
        </span>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="wf-card">
                <div class="wf-card-head">
                    <div>
                        <span class="wf-form"><?php echo $wf_h($row->form_label); ?></span>
                        <h4 style="margin-top:6px"><?php echo $wf_h($row->name ?: ($row->email ?: 'Website visitor')); ?><?php if ($row->company) { ?> <small class="text-muted">· <?php echo $wf_h($row->company); ?></small><?php } ?></h4>
                    </div>
                    <div class="wf-quick">
                        <?php if ($row->email) { ?><a class="btn btn-success btn-sm" href="mailto:<?php echo $wf_h($row->email); ?>?subject=<?php echo rawurlencode('Re: your ' . strtolower($row->form_label)); ?>"><i class="fa-solid fa-reply"></i> Reply</a><?php } ?>
                        <?php if ($row->phone) { $tel = preg_replace('/[^0-9+]/', '', $row->phone); ?>
                            <a class="btn btn-default btn-sm" href="tel:<?php echo $wf_h($tel); ?>"><i class="fa-solid fa-phone"></i> Call</a>
                            <a class="btn btn-default btn-sm" target="_blank" rel="noopener" href="https://wa.me/<?php echo $wf_h(ltrim($tel, '+')); ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                        <?php } ?>
                    </div>
                </div>
                <div class="wf-card-body">
                    <dl class="wf-kv">
                        <?php foreach ($fields as $fl) { if ($fl['value'] === '') { continue; } $v = $fl['value']; ?>
                            <dt><?php echo $wf_h($fl['label']); ?></dt>
                            <dd><?php
                                if (filter_var($v, FILTER_VALIDATE_EMAIL)) {
                                    echo '<a href="mailto:' . $wf_h($v) . '">' . $wf_h($v) . '</a>';
                                } elseif (preg_match('#^https?://#i', $v)) {
                                    echo '<a href="' . $wf_h($v) . '" target="_blank" rel="noopener nofollow">' . $wf_h($v) . '</a>';
                                } else {
                                    echo nl2br($wf_h($v));
                                }
                            ?></dd>
                        <?php } ?>
                    </dl>
                </div>
            </div>

            <div class="wf-card">
                <div class="wf-card-head"><h4><i class="fa-regular fa-note-sticky"></i> Internal notes</h4></div>
                <div class="wf-card-body">
                    <?php echo form_open(admin_url('web_forms/notes/' . $row->id)); ?>
                        <textarea name="notes" rows="4" class="form-control" placeholder="Call outcome, next step… (only staff see this)" <?php echo web_forms_can('edit') ? '' : 'disabled'; ?>><?php echo $wf_h($row->notes); ?></textarea>
                        <?php if (web_forms_can('edit')) { ?><button class="btn btn-primary btn-sm mtop10">Save notes</button><?php } ?>
                    <?php echo form_close(); ?>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="wf-card">
                <div class="wf-card-head"><h4>Status</h4><?php echo web_forms_status_badge($row->status); ?></div>
                <div class="wf-card-body">
                    <?php if (web_forms_can('edit')) { ?>
                    <?php echo form_open(admin_url('web_forms/status/' . $row->id), ['class' => 'wf-inline']); ?>
                        <select name="status" class="form-control">
                            <?php foreach (web_forms_statuses() as $k => $s) { ?><option value="<?php echo $k; ?>" <?php echo $row->status === $k ? 'selected' : ''; ?>><?php echo $s['label']; ?></option><?php } ?>
                        </select>
                        <button class="btn btn-primary">Update</button>
                    <?php echo form_close(); ?>
                    <?php } ?>

                    <div class="wf-side-actions">
                        <?php if ($row->lead_id) { ?>
                            <a class="btn btn-default btn-block" href="<?php echo admin_url('leads/index/' . (int) $row->lead_id); ?>"><i class="fa-solid fa-user-check"></i> Open lead #<?php echo (int) $row->lead_id; ?></a>
                        <?php } elseif (web_forms_can('edit') && (is_admin() || staff_can('create', 'leads'))) { ?>
                            <?php echo form_open(admin_url('web_forms/convert/' . $row->id)); ?>
                                <button class="btn btn-info btn-block"><i class="fa-solid fa-user-plus"></i> Convert to lead</button>
                            <?php echo form_close(); ?>
                        <?php } ?>
                        <?php echo form_open(admin_url('web_forms/unread/' . $row->id)); ?>
                            <button class="btn btn-default btn-block"><i class="fa-regular fa-envelope"></i> Mark as unread</button>
                        <?php echo form_close(); ?>
                        <?php if (web_forms_can('delete')) { ?>
                            <?php echo form_open(admin_url('web_forms/delete/' . $row->id), ['onsubmit' => "return confirm('Delete this submission permanently?')"]); ?>
                                <button class="btn btn-default btn-block text-danger"><i class="fa-regular fa-trash-can"></i> Delete</button>
                            <?php echo form_close(); ?>
                        <?php } ?>
                    </div>
                </div>
            </div>

            <div class="wf-card">
                <div class="wf-card-head"><h4>Email alert</h4><?php echo web_forms_alert_badge($row); ?></div>
                <div class="wf-card-body">
                    <dl class="wf-kv wf-kv-sm">
                        <?php if ($row->alert_sent_at) { ?><dt>Sent</dt><dd><?php echo web_forms_datetime($row->alert_sent_at); ?></dd><?php } ?>
                        <dt>Attempts</dt><dd><?php echo (int) $row->alert_attempts; ?></dd>
                        <dt>Website email</dt><dd><?php echo $row->site_mailed === null ? '—' : ((int) $row->site_mailed ? 'Sent by website' : 'Not sent by website'); ?></dd>
                    </dl>
                    <?php if ($row->alert_status === 'failed' && $row->alert_error) { ?><div class="wf-err"><?php echo $wf_h($row->alert_error); ?></div><?php } ?>
                    <?php echo form_open(admin_url('web_forms/resend/' . $row->id)); ?>
                        <button class="btn btn-default btn-block mtop10"><i class="fa-regular fa-paper-plane"></i> <?php echo $row->alert_status === 'sent' ? 'Send alert again' : 'Send alert now'; ?></button>
                    <?php echo form_close(); ?>
                </div>
            </div>

            <div class="wf-card">
                <div class="wf-card-head"><h4>Details</h4></div>
                <div class="wf-card-body">
                    <dl class="wf-kv wf-kv-sm">
                        <dt>Submitted</dt><dd><?php echo web_forms_datetime($row->submitted_at); ?></dd>
                        <?php if ($row->read_at) { ?><dt>First opened</dt><dd><?php echo web_forms_datetime($row->read_at); ?><?php echo $reader ? ' by ' . $wf_h($reader) : ''; ?></dd><?php } ?>
                        <?php if ($row->page_url) { ?><dt>Page</dt><dd class="wf-break"><?php echo $wf_h($row->page_url); ?></dd><?php } ?>
                        <?php if ($row->referrer) { ?><dt>Came from</dt><dd class="wf-break"><?php echo $wf_h($row->referrer); ?></dd><?php } ?>
                        <?php if ($row->ip) { ?><dt>IP</dt><dd><?php echo $wf_h($row->ip); ?></dd><?php } ?>
                        <?php if ($row->user_agent) { ?><dt>Browser</dt><dd class="wf-break wf-muted"><?php echo $wf_h($row->user_agent); ?></dd><?php } ?>
                        <dt>Received via</dt><dd><?php echo $row->source === 'log' ? 'Website log (sync)' : 'Live from website'; ?></dd>
                        <dt>Ref</dt><dd class="wf-muted"><?php echo $wf_h($row->ref); ?></dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>
</div>
</div>
<?php init_tail(); ?>
</body>
</html>
