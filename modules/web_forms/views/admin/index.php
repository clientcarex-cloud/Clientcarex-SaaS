<?php defined('BASEPATH') or exit('No direct script access allowed');
init_head();
$qs = function (array $over = []) use ($f) {
    $q = http_build_query(array_filter(array_merge($f, $over), function ($v) { return $v !== '' && $v !== null; }));

    return $q !== '' ? '?' . $q : '';
};
?>
<div id="wrapper">
<div class="content wf-wrap">
    <?php $this->load->view('admin/_nav'); ?>

    <div class="wf-stats">
        <a class="wf-stat<?php echo $stats['unread'] ? ' hot' : ''; ?>" href="<?php echo admin_url('web_forms?status=unread'); ?>"><small>Unread</small><b><?php echo $stats['unread']; ?></b></a>
        <div class="wf-stat"><small>Today</small><b><?php echo $stats['today']; ?></b></div>
        <div class="wf-stat"><small>Last 7 days</small><b><?php echo $stats['week']; ?></b></div>
        <div class="wf-stat"><small>This month</small><b><?php echo $stats['month']; ?></b></div>
        <div class="wf-stat"><small>All time</small><b><?php echo $stats['total']; ?></b></div>
        <?php if ($stats['alert_failed']) { ?>
            <a class="wf-stat bad" href="<?php echo admin_url('web_forms?status=alert_failed'); ?>"><small>Alerts failed</small><b><?php echo $stats['alert_failed']; ?></b></a>
        <?php } ?>
    </div>

    <div class="wf-card">
        <div class="wf-card-body">
            <form method="get" action="<?php echo admin_url('web_forms'); ?>" class="wf-filters">
                <div class="form-group" style="flex:1;min-width:220px"><label>Search</label>
                    <input type="text" name="q" class="form-control" value="<?php echo html_escape($f['q'] ?? ''); ?>" placeholder="Name, email, phone, company, any answer…"></div>
                <div class="form-group"><label>Form</label>
                    <select name="form" class="form-control">
                        <option value="">All forms</option>
                        <?php foreach ($forms as $fm) { ?><option value="<?php echo html_escape($fm->form); ?>" <?php echo ($f['form'] ?? '') === $fm->form ? 'selected' : ''; ?>><?php echo html_escape($fm->form_label); ?> (<?php echo (int) $fm->n; ?>)</option><?php } ?>
                    </select></div>
                <div class="form-group"><label>Status</label>
                    <select name="status" class="form-control">
                        <option value="">All (except spam)</option>
                        <option value="unread" <?php echo ($f['status'] ?? '') === 'unread' ? 'selected' : ''; ?>>Unread</option>
                        <?php foreach (web_forms_statuses() as $k => $s) { ?><option value="<?php echo $k; ?>" <?php echo ($f['status'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $s['label']; ?></option><?php } ?>
                        <option value="alert_failed" <?php echo ($f['status'] ?? '') === 'alert_failed' ? 'selected' : ''; ?>>Alert failed</option>
                    </select></div>
                <div class="form-group"><label>From</label><input type="date" name="from" class="form-control" value="<?php echo html_escape($f['from'] ?? ''); ?>"></div>
                <div class="form-group"><label>To</label><input type="date" name="to" class="form-control" value="<?php echo html_escape($f['to'] ?? ''); ?>"></div>
                <button class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
                <?php if (count($f)) { ?><a href="<?php echo admin_url('web_forms'); ?>" class="btn btn-default">Reset</a><?php } ?>
                <a href="<?php echo admin_url('web_forms/export' . $qs()); ?>" class="btn btn-default" style="margin-left:auto"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
            </form>
        </div>
    </div>

    <div class="wf-card">
        <div class="wf-card-head"><h4><?php echo $total; ?> submission<?php echo $total === 1 ? '' : 's'; ?></h4></div>
        <?php if (!count($rows)) { ?>
            <div class="wf-empty"><i class="fa-solid fa-inbox"></i><?php echo count($f) ? 'Nothing matches these filters.' : 'No submissions yet. They appear here the moment someone sends a form on the website.'; ?></div>
        <?php } else { ?>
        <div class="table-responsive">
            <table class="wf-table">
                <thead><tr><th>Submitted</th><th>Form</th><th>Name</th><th>Contact</th><th>Message</th><th>Status</th><th>Alert</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r) { $url = admin_url('web_forms/view/' . $r->id); ?>
                    <tr class="<?php echo $r->read_at ? '' : 'unread'; ?>" onclick="if(!event.target.closest('a'))location.href='<?php echo $url; ?>'">
                        <td><a href="<?php echo $url; ?>" class="wf-when"><?php echo web_forms_datetime($r->submitted_at, false); ?></a><span class="sub"><?php echo web_forms_ago($r->submitted_at); ?></span></td>
                        <td><span class="wf-form"><?php echo html_escape($r->form_label); ?></span></td>
                        <td><b class="wf-name"><?php echo html_escape($r->name ?: '—'); ?></b><?php if ($r->company) { ?><span class="sub"><?php echo html_escape($r->company); ?></span><?php } ?></td>
                        <td><?php if ($r->email) { ?><a href="mailto:<?php echo html_escape($r->email); ?>"><?php echo html_escape($r->email); ?></a><?php } ?>
                            <?php if ($r->phone) { ?><span class="sub"><a href="tel:<?php echo html_escape(preg_replace('/[^0-9+]/', '', $r->phone)); ?>"><?php echo html_escape($r->phone); ?></a></span><?php } ?></td>
                        <td class="wf-msg"><?php echo html_escape(mb_strimwidth((string) $r->message, 0, 90, '…')); ?></td>
                        <td><?php echo web_forms_status_badge($r->status); ?><?php if ($r->lead_id) { ?><span class="sub"><i class="fa-solid fa-user-check"></i> Lead</span><?php } ?></td>
                        <td><?php echo web_forms_alert_badge($r); ?></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1) { ?>
        <div class="wf-pager">
            <?php if ($page > 1) { ?><a class="btn btn-default btn-sm" href="<?php echo admin_url('web_forms' . $qs(['page' => $page - 1])); ?>">&larr; Previous</a><?php } ?>
            <span class="btn btn-link btn-sm disabled">Page <?php echo $page; ?> of <?php echo $pages; ?></span>
            <?php if ($page < $pages) { ?><a class="btn btn-default btn-sm" href="<?php echo admin_url('web_forms' . $qs(['page' => $page + 1])); ?>">Next &rarr;</a><?php } ?>
        </div>
        <?php } ?>
        <?php } ?>
    </div>
</div>
</div>
<?php init_tail(); ?>
</body>
</html>
