<?php defined('BASEPATH') or exit('No direct script access allowed');
/** Module header + tabs. Expects $active: list | settings */
$wf_tabs = ['list' => ['web_forms', 'fa-solid fa-inbox', 'Submissions']];
if (is_admin()) {
    $wf_tabs['settings'] = ['web_forms/settings', 'fa-solid fa-sliders', 'Settings'];
}
?>
<div class="wf-head">
    <h1 class="wf-title"><i class="fa-solid fa-envelope-open-text"></i> Web Forms</h1>
    <div class="wf-tabs">
        <?php foreach ($wf_tabs as $wf_key => $wf_tab) { ?>
            <a class="wf-tab<?php echo ($active ?? '') === $wf_key ? ' active' : ''; ?>" href="<?php echo admin_url($wf_tab[0]); ?>"><i class="<?php echo $wf_tab[1]; ?>"></i><?php echo $wf_tab[2]; ?></a>
        <?php } ?>
    </div>
    <div class="wf-actions">
        <?php echo form_open(admin_url('web_forms/sync'), ['style' => 'display:inline']); ?>
            <input type="hidden" name="return" value="<?php echo ($active ?? '') === 'settings' ? 'settings' : 'list'; ?>">
            <button class="btn btn-default" title="Import anything missing from the website's enquiry log"><i class="fa-solid fa-rotate"></i> Sync now</button>
        <?php echo form_close(); ?>
    </div>
</div>
