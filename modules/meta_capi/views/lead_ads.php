<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $mcx_own = trim(meta_capi_decrypt(get_option('meta_capi_page_token'))); $mcx_edit = meta_capi_can('edit'); ?>
<div id="wrapper">
    <div class="content">
        <div class="mcx-wrap">
            <?php $active = 'lead_ads'; include __DIR__ . '/_nav.php'; ?>

            <?= form_open(admin_url('meta_capi/save_import'), ['autocomplete' => 'off']); ?>
            <div class="mcx-split">
                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-file-arrow-down"></i> Import Instant-Form leads from your Facebook Page</h3></div>
                        <div class="mcx-card-body">
                            <p class="mcx-hint">Pulls every new lead-form submission straight from Meta into the CRM — with the Meta lead ID that the
                               Conversions API needs to tie each stage back to the ad. No Google Sheet in between. If you already import through
                               Lead Sync, you can leave this off: Lead Sync now passes the sheet's Meta lead ID along too.</p>

                            <div class="mcx-field">
                                <label class="mcx-check">
                                    <input type="checkbox" name="meta_capi_import_enabled" value="1" <?= meta_capi_opt('meta_capi_import_enabled') === '1' ? 'checked' : ''; ?>>
                                    <span><strong>Import new leads automatically</strong> (runs on the CRM cron)</span>
                                </label>
                            </div>

                            <div class="mcx-grid-2">
                                <div class="mcx-field">
                                    <label class="mcx-label">Facebook Page ID</label>
                                    <input type="text" name="meta_capi_page_id" class="mcx-input" inputmode="numeric" value="<?= html_escape(meta_capi_opt('meta_capi_page_id')); ?>">
                                    <div class="mcx-hint">Page → About → Page transparency, or Business settings → Pages.</div>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Check every (minutes)</label>
                                    <input type="number" min="1" max="1440" name="meta_capi_import_interval" class="mcx-input" value="<?= html_escape(meta_capi_opt('meta_capi_import_interval')); ?>">
                                </div>
                            </div>

                            <div class="mcx-field">
                                <label class="mcx-label">Lead-retrieval token <span class="mcx-muted">(optional)</span></label>
                                <input type="password" name="meta_capi_page_token" class="mcx-input" autocomplete="new-password"
                                       placeholder="<?= $mcx_own !== '' ? html_escape(meta_capi_mask($mcx_own)) . ' — leave blank to keep' : 'Blank = use the Conversions API token from Settings'; ?>">
                                <div class="mcx-hint">A system-user (or Page) token with <code>leads_retrieval</code>, <code>pages_show_list</code>,
                                    <code>pages_read_engagement</code>, <code>pages_manage_metadata</code> and the Page assigned to it. Also make sure the
                                    Page's <em>Leads access</em> settings allow that system user / app.</div>
                                <?php if ($mcx_own !== '') { ?><label class="mcx-check mcx-small"><input type="checkbox" name="meta_capi_page_token_clear" value="1"> <span>Remove this token</span></label><?php } ?>
                            </div>

                            <div class="mcx-grid-2">
                                <div class="mcx-field">
                                    <label class="mcx-label">New leads get status</label>
                                    <select name="meta_capi_import_status" class="mcx-select">
                                        <option value="0">— New (default) —</option>
                                        <?php foreach ($statuses as $mcx_id => $mcx_name) { ?><option value="<?= (int) $mcx_id; ?>" <?= (int) meta_capi_opt('meta_capi_import_status') === $mcx_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?></option><?php } ?>
                                    </select>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Lead source</label>
                                    <select name="meta_capi_import_source" class="mcx-select">
                                        <option value="0">— Facebook / Instagram (by platform) —</option>
                                        <?php foreach ($sources as $mcx_id => $mcx_name) { ?><option value="<?= (int) $mcx_id; ?>" <?= (int) meta_capi_opt('meta_capi_import_source') === $mcx_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?></option><?php } ?>
                                    </select>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Assign to</label>
                                    <select name="meta_capi_import_assigned" class="mcx-select">
                                        <option value="0">— Nobody —</option>
                                        <?php foreach ($staff as $mcx_id => $mcx_name) { ?><option value="<?= (int) $mcx_id; ?>" <?= (int) meta_capi_opt('meta_capi_import_assigned') === $mcx_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?></option><?php } ?>
                                    </select>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Tags</label>
                                    <input type="text" name="meta_capi_import_tags" class="mcx-input" value="<?= html_escape(get_option('meta_capi_import_tags')); ?>">
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Ignore leads before</label>
                                    <input type="date" name="meta_capi_import_since" class="mcx-input" value="<?= html_escape(meta_capi_opt('meta_capi_import_since')); ?>">
                                    <div class="mcx-hint">Blank = the last 30 days on the first run.</div>
                                </div>
                            </div>
                            <p class="mcx-hint">A lead whose e-mail or phone is already in the CRM is not duplicated — the Meta lead ID is attached to the existing lead instead.</p>
                        </div>
                    </div>

                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3>Lead forms on the Page</h3>
                            <?php if ($mcx_edit) { ?><div class="mcx-card-actions">
                                <button type="button" class="mcx-btn mcx-btn-sm" data-mcx-post="<?= admin_url('meta_capi/sync_forms'); ?>" data-mcx-reload="1"><i class="fa fa-rotate"></i> Refresh forms</button>
                                <button type="button" class="mcx-btn mcx-btn-sm mcx-btn-primary" data-mcx-post="<?= admin_url('meta_capi/import_now'); ?>" data-mcx-reload="1"><i class="fa fa-download"></i> Import now</button>
                            </div><?php } ?>
                        </div>
                        <div class="mcx-card-body">
                            <?php if (!count($forms)) { ?>
                                <p class="mcx-muted">No forms loaded yet. Save the Page ID and token, then <em>Refresh forms</em>.</p>
                            <?php } else { ?>
                                <table class="mcx-table">
                                    <thead><tr><th>Import</th><th>Form</th><th>Meta status</th><th class="mcx-num">Imported</th><th>Read up to</th><th>Last checked</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($forms as $mcx_f) { ?>
                                        <tr>
                                            <td><input type="hidden" name="form_active[<?= html_escape($mcx_f->form_id); ?>]" value="0">
                                                <input type="checkbox" name="form_active[<?= html_escape($mcx_f->form_id); ?>]" value="1" <?= (int) $mcx_f->active ? 'checked' : ''; ?>></td>
                                            <td class="mcx-strong"><?= html_escape($mcx_f->name); ?><div class="mcx-muted mcx-small"><?= html_escape($mcx_f->form_id); ?></div>
                                                <?php if ($mcx_f->last_error) { ?><div class="mcx-small mcx-err"><?= html_escape($mcx_f->last_error); ?></div><?php } ?></td>
                                            <td><?= html_escape(ucfirst(strtolower($mcx_f->meta_status))); ?></td>
                                            <td class="mcx-num"><?= (int) $mcx_f->imported; ?></td>
                                            <td class="mcx-small"><?= (int) $mcx_f->cursor_time ? html_escape(_dt(date('Y-m-d H:i:s', (int) $mcx_f->cursor_time))) : '—'; ?></td>
                                            <td class="mcx-small"><?= html_escape(meta_capi_time_ago($mcx_f->last_polled_at)); ?></td>
                                        </tr>
                                    <?php } ?>
                                    </tbody>
                                </table>
                            <?php } ?>
                            <p class="mcx-hint">Last import: <strong><?= html_escape(meta_capi_time_ago(meta_capi_opt_fresh('meta_capi_last_import'))); ?></strong>
                                <?php $mcx_msg = meta_capi_opt_fresh('meta_capi_last_import_msg'); if ($mcx_msg !== '') { ?> — <?= html_escape($mcx_msg); ?><?php } ?></p>
                        </div>
                    </div>

                    <?php if ($mcx_edit) { ?><button type="submit" class="mcx-btn mcx-btn-primary"><i class="fa fa-check"></i> Save import settings</button><?php } ?>
                </div>

                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-key"></i> Getting a token that can read leads</h3></div>
                        <div class="mcx-card-body mcx-small">
                            <ol class="mcx-steps">
                                <li>Business settings → Users → <strong>System users</strong> → Add (Admin).</li>
                                <li><em>Assign assets</em>: your Page (full control), the ad account, and the CRM dataset.</li>
                                <li><em>Generate new token</em> for your business app with: <code>ads_management</code>, <code>leads_retrieval</code>,
                                    <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_metadata</code>, <code>business_management</code>.</li>
                                <li>Page → Settings → <strong>Leads access</strong>: make sure the system user (or CRM) is allowed.</li>
                                <li>Paste the token in Settings (one token can serve both sending and importing).</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
            <?= form_close(); ?>
        </div>
    </div>
</div>
<?php init_tail(); ?>
</body>
</html>
