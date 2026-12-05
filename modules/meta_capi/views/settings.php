<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $mcx_token = meta_capi_token(); $mcx_edit = meta_capi_can('edit'); ?>
<div id="wrapper">
    <div class="content">
        <div class="mcx-wrap">
            <?php $active = 'settings'; include __DIR__ . '/_nav.php'; ?>

            <?php include __DIR__ . '/_connect.php'; ?>

            <?= form_open(admin_url('meta_capi/settings'), ['autocomplete' => 'off']); ?>
            <input type="hidden" name="meta_capi_form_capi" value="1">
            <div class="mcx-split">
                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-plug"></i> Conversions API connection</h3></div>
                        <div class="mcx-card-body">
                            <div class="mcx-field">
                                <label class="mcx-check">
                                    <input type="checkbox" name="meta_capi_enabled" value="1" <?= meta_capi_opt('meta_capi_enabled') === '1' ? 'checked' : ''; ?>>
                                    <span><strong>Send lead events to Meta</strong><br>
                                        <span class="mcx-hint">Master switch. Off = nothing is queued or sent; settings are kept.</span></span>
                                </label>
                            </div>

                            <div class="mcx-grid-2">
                                <div class="mcx-field">
                                    <label class="mcx-label">CRM dataset ID</label>
                                    <input type="text" name="meta_capi_dataset_id" class="mcx-input" inputmode="numeric" placeholder="e.g. 1234567890123456"
                                           value="<?= html_escape(meta_capi_opt('meta_capi_dataset_id')); ?>">
                                    <div class="mcx-hint">Events Manager → your CRM dataset → Settings → Dataset ID.</div>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">Graph API version</label>
                                    <input type="text" name="meta_capi_api_version" class="mcx-input" value="<?= html_escape(meta_capi_opt('meta_capi_api_version')); ?>">
                                </div>
                            </div>

                            <div class="mcx-field">
                                <label class="mcx-label">Access token</label>
                                <input type="password" name="meta_capi_access_token" class="mcx-input" autocomplete="new-password"
                                       placeholder="<?= $mcx_token !== '' ? html_escape(meta_capi_mask($mcx_token)) . ' — leave blank to keep' : 'Paste the Conversions API access token'; ?>">
                                <div class="mcx-hint">Stored encrypted. Generate it in Events Manager → dataset → Settings → Conversions API → <em>Generate access token</em>,
                                    or use a Business Manager system-user token with <code>ads_management</code>
                                    (add <code>leads_retrieval</code>, <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_metadata</code> to also use it for the Lead Ads import).</div>
                                <?php if ($mcx_token !== '') { ?>
                                    <label class="mcx-check mcx-small"><input type="checkbox" name="meta_capi_access_token_clear" value="1"> <span>Remove the saved token</span></label>
                                <?php } ?>
                            </div>

                            <div class="mcx-grid-2">
                                <div class="mcx-field">
                                    <label class="mcx-label">Test event code <span class="mcx-muted">(optional)</span></label>
                                    <input type="text" name="meta_capi_test_event_code" class="mcx-input" placeholder="TEST12345"
                                           value="<?= html_escape(meta_capi_opt('meta_capi_test_event_code')); ?>">
                                    <div class="mcx-hint">While set, <strong>every</strong> event goes to Events Manager → Test events only. Clear it to go live.</div>
                                </div>
                                <div class="mcx-field">
                                    <label class="mcx-label">CRM name reported to Meta</label>
                                    <input type="text" name="meta_capi_crm_name" class="mcx-input" placeholder="<?= html_escape(meta_capi_crm_name()); ?>"
                                           value="<?= html_escape(get_option('meta_capi_crm_name')); ?>">
                                    <div class="mcx-hint">Sent as <code>lead_event_source</code>.</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-diagram-next"></i> Funnel stages → Meta events</h3></div>
                        <div class="mcx-card-body">
                            <p class="mcx-hint">Each CRM lead status is reported to Meta under the event name on its right. Leave a box empty to keep that stage private.
                               Use the same names for the life of the integration — Meta builds the funnel from them and you choose the optimisation stage in Events Manager.</p>

                            <div class="mcx-field">
                                <label class="mcx-check">
                                    <input type="checkbox" name="meta_capi_send_on_create" value="1" <?= meta_capi_opt('meta_capi_send_on_create') === '1' ? 'checked' : ''; ?>>
                                    <span><strong>Report every new lead</strong> as
                                        <input type="text" name="meta_capi_created_event" class="mcx-input mcx-inline" value="<?= html_escape(meta_capi_opt('meta_capi_created_event')); ?>"></span>
                                </label>
                            </div>

                            <table class="mcx-table mcx-map">
                                <thead><tr><th>CRM status</th><th>Meta event name</th></tr></thead>
                                <tbody>
                                <?php foreach ($statuses as $mcx_id => $mcx_name) { ?>
                                    <tr><td class="mcx-strong"><?= html_escape($mcx_name); ?></td>
                                        <td><input type="text" name="stage_map[<?= (int) $mcx_id; ?>]" class="mcx-input" maxlength="50" value="<?= html_escape($stage_map[$mcx_id] ?? ''); ?>"></td></tr>
                                <?php } ?>
                                <tr><td class="mcx-strong">Marked as lost</td><td><input type="text" name="meta_capi_lost_event" class="mcx-input" maxlength="50" value="<?= html_escape(get_option('meta_capi_lost_event')); ?>"></td></tr>
                                <tr><td class="mcx-strong">Marked as junk</td><td><input type="text" name="meta_capi_junk_event" class="mcx-input" maxlength="50" value="<?= html_escape(get_option('meta_capi_junk_event')); ?>"></td></tr>
                                <tr><td class="mcx-strong">Converted to customer</td><td><input type="text" name="meta_capi_converted_event" class="mcx-input" maxlength="50" value="<?= html_escape(get_option('meta_capi_converted_event')); ?>">
                                    <div class="mcx-hint">Carries the lead value and base currency when the lead has one.</div></td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php if ($mcx_edit) { ?><button type="submit" class="mcx-btn mcx-btn-primary"><i class="fa fa-check"></i> Save settings</button><?php } ?>
                </div>

                <div>
                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-user-check"></i> Matching</h3></div>
                        <div class="mcx-card-body">
                            <div class="mcx-field">
                                <label class="mcx-label">Which leads Meta hears about</label>
                                <select name="meta_capi_scope" class="mcx-select">
                                    <option value="meta" <?= meta_capi_opt('meta_capi_scope') === 'meta' ? 'selected' : ''; ?>>Only leads from Meta lead ads (have a Meta lead ID) — recommended</option>
                                    <option value="all" <?= meta_capi_opt('meta_capi_scope') === 'all' ? 'selected' : ''; ?>>Every lead with an e-mail or phone (hashed)</option>
                                </select>
                                <div class="mcx-hint">E-mail, phone, name and city are always SHA-256 hashed before they leave the CRM; the Meta lead ID is sent as is.</div>
                            </div>
                            <div class="mcx-field">
                                <label class="mcx-label">Default phone country code</label>
                                <input type="text" name="meta_capi_phone_country_code" class="mcx-input" value="<?= html_escape(meta_capi_opt('meta_capi_phone_country_code')); ?>">
                                <div class="mcx-hint">Added to 10-digit numbers saved without one (91 = India).</div>
                            </div>
                            <div class="mcx-field">
                                <label class="mcx-label">Custom field holding the Meta lead ID <span class="mcx-muted">(optional)</span></label>
                                <select name="meta_capi_lead_id_field" class="mcx-select">
                                    <option value="0">— None —</option>
                                    <?php foreach ($custom_fields as $mcx_id => $mcx_name) { ?>
                                        <option value="<?= (int) $mcx_id; ?>" <?= (int) meta_capi_opt('meta_capi_lead_id_field') === $mcx_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?></option>
                                    <?php } ?>
                                </select>
                                <div class="mcx-hint">If another tool (Zapier, Make, an agency) writes the Meta lead ID into a lead custom field, pick it here. A "Lead ID: …" line in the lead description is detected automatically.</div>
                            </div>
                            <div class="mcx-field">
                                <label class="mcx-check">
                                    <input type="checkbox" name="meta_capi_capture_web" value="1" <?= meta_capi_opt('meta_capi_capture_web') === '1' ? 'checked' : ''; ?>>
                                    <span>Capture click ID, browser and IP on web-to-lead forms<br><span class="mcx-hint">Improves match quality for leads that did not come from an Instant Form.</span></span>
                                </label>
                            </div>
                            <div class="mcx-field">
                                <label class="mcx-label">Keep activity log for (days)</label>
                                <input type="number" min="7" max="730" name="meta_capi_log_retention_days" class="mcx-input" value="<?= html_escape(meta_capi_opt('meta_capi_log_retention_days')); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="mcx-card">
                        <div class="mcx-card-head"><h3><i class="fa-solid fa-route"></i> Meta setup, step by step</h3></div>
                        <div class="mcx-card-body mcx-small">
                            <ol class="mcx-steps">
                                <li>Events Manager → <strong>Connect data</strong> → <strong>CRM</strong> → name it → choose the ad account → <strong>Conversions API</strong> → <em>Set up manually</em>.</li>
                                <li>Copy the <strong>Dataset ID</strong> here; generate an <strong>access token</strong> on the dataset's Settings tab and paste it here.</li>
                                <li>Optional: Test events tab → copy the test code here → <em>Test connection</em> on Overview → see it arrive → clear the code.</li>
                                <li>Turn on <em>Send lead events to Meta</em>, then Overview → <em>Send last 7 days</em>.</li>
                                <li>Back in Events Manager, map your funnel stages (it lists the event names above as they arrive) and pick the stage to optimise for.</li>
                                <li>In Ads Manager, a new lead campaign can then use the <strong>Conversion leads</strong> performance goal.</li>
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
