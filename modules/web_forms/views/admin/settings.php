<?php defined('BASEPATH') or exit('No direct script access allowed');
init_head();
?>
<div id="wrapper">
<div class="content wf-wrap">
    <?php $this->load->view('admin/_nav'); ?>

    <div class="row">
        <div class="col-md-7">
            <?php if ($mail_protocol !== 'smtp') { ?>
            <div class="alert alert-danger">
                <b><i class="fa-solid fa-triangle-exclamation"></i> Alerts are probably not reaching anyone.</b>
                The CRM sends mail with PHP <code>mail()</code>, not SMTP. That only hands the message to this server's local mail queue and always reports "sent" — the server itself is not set up to deliver it, so alerts show <i>Alert sent</i> but never arrive.
                Fix: <a href="<?php echo admin_url('settings?group=email'); ?>">Setup → Settings → Email</a> → choose <b>SMTP</b> and enter the mailbox details (Hostinger: <code>smtp.hostinger.com</code>, port <code>465</code>, encryption <code>SSL</code>, username + password of <b><?php echo html_escape($smtp_email ?: 'the sender mailbox'); ?></b>). Then press <b>Send test alert</b> below.
            </div>
            <?php } ?>
            <?php echo form_open(admin_url('web_forms/settings')); ?>
            <div class="wf-card">
                <div class="wf-card-head"><h4><i class="fa-regular fa-bell"></i> Alerts</h4></div>
                <div class="wf-card-body">
                    <div class="form-group">
                        <label for="alert_emails">Send an email alert for every submission to</label>
                        <textarea id="alert_emails" name="alert_emails" rows="2" class="form-control" placeholder="care@clientcarex.com, sales@clientcarex.com"><?php echo html_escape($emails); ?></textarea>
                        <p class="help-block">Comma-separated. Sent through the CRM's own mail settings (Setup → Settings → Email, sender <b><?php echo html_escape($smtp_email ?: 'not set'); ?></b>). Reply-To is set to the visitor, so hitting Reply answers them directly. A failed alert is retried automatically by cron.</p>
                    </div>
                    <div class="checkbox checkbox-primary">
                        <input type="checkbox" id="notify_staff" name="notify_staff" value="1" <?php echo $notify ? 'checked' : ''; ?>>
                        <label for="notify_staff">Also show an in-app notification (bell) to admins and staff who can view Web Forms</label>
                    </div>
                </div>
            </div>

            <div class="wf-card">
                <div class="wf-card-head"><h4><i class="fa-solid fa-shield-halved"></i> Safety net — website enquiry log</h4></div>
                <div class="wf-card-body">
                    <p class="text-muted">The website writes every submission to its own log file before anything else. On every cron run the CRM imports any line it does not have yet, so a submission still lands here even if the live delivery failed. The first sync also imports past submissions (without sending alerts for them).</p>
                    <div class="checkbox checkbox-primary">
                        <input type="checkbox" id="log_sync" name="log_sync" value="1" <?php echo $log_sync ? 'checked' : ''; ?>>
                        <label for="log_sync">Import from the website log on cron</label>
                    </div>
                    <div class="form-group">
                        <label for="log_path">Log file path on this server</label>
                        <input type="text" id="log_path" name="log_path" class="form-control" value="<?php echo html_escape($log_path); ?>">
                        <p class="help-block">
                            <?php if ($log_path === '') { ?>Not set.<?php } elseif ($log_ok) { ?><span class="text-success"><i class="fa-solid fa-check"></i> File found.</span><?php } else { ?><span class="text-warning"><i class="fa-solid fa-triangle-exclamation"></i> File not found yet — it is created by the first website submission.</span><?php } ?>
                            Last sync: <?php echo $last_sync ? web_forms_datetime($last_sync) : 'never'; ?>.
                        </p>
                    </div>
                </div>
            </div>

            <button class="btn btn-primary"><i class="fa-regular fa-floppy-disk"></i> Save settings</button>
            <?php echo form_close(); ?>

            <?php echo form_open(admin_url('web_forms/test_alert'), ['style' => 'display:inline-block;margin-left:6px']); ?>
                <button class="btn btn-default"><i class="fa-regular fa-paper-plane"></i> Send test alert</button>
            <?php echo form_close(); ?>
        </div>

        <div class="col-md-5">
            <div class="wf-card">
                <div class="wf-card-head"><h4><i class="fa-solid fa-plug"></i> Website connection</h4></div>
                <div class="wf-card-body">
                    <p class="text-muted">The website posts each submission here the moment it is sent.</p>
                    <label>Endpoint</label>
                    <div class="wf-copy"><code><?php echo html_escape(web_forms_capture_url()); ?></code></div>
                    <label class="mtop10">Key (header <code>X-Web-Forms-Key</code>)</label>
                    <div class="wf-copy">
                        <code id="wf-key" class="wf-secret"><?php echo html_escape($key); ?></code>
                        <button type="button" class="btn btn-default btn-xs" onclick="var k=document.getElementById('wf-key');k.classList.toggle('wf-secret')">Show</button>
                        <button type="button" class="btn btn-default btn-xs" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.getElementById('wf-key').textContent);this.textContent='Copied'">Copy</button>
                    </div>
                    <p class="help-block mtop10">
                        <?php if ($site['ok']) { ?>
                            <span class="text-success"><i class="fa-solid fa-check"></i> Connected automatically</span> — the CRM keeps the website's copy of this key in <code><?php echo html_escape($site['path']); ?></code>. Nothing to set up.
                        <?php } else { ?>
                            <span class="text-warning"><i class="fa-solid fa-triangle-exclamation"></i> <?php echo html_escape($site['error']); ?></span>
                        <?php } ?>
                    </p>
                    <?php echo form_open(admin_url('web_forms/settings'), ['onsubmit' => "return confirm('Generate a new key? The website connection file is updated automatically.')"]); ?>
                        <input type="hidden" name="regenerate_key" value="1">
                        <button class="btn btn-default btn-sm"><i class="fa-solid fa-key"></i> Generate new key</button>
                    <?php echo form_close(); ?>
                    <hr>
                    <p class="text-muted" style="margin:0">Any other form can post here too — send <code>form</code>, <code>form_label</code> and <code>fields</code> (an object of name → value) as JSON with the key header.</p>
                </div>
            </div>
        </div>
    </div>
</div>
</div>
<?php init_tail(); ?>
</body>
</html>
