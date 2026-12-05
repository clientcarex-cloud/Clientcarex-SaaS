<?php defined('BASEPATH') or exit('No direct script access allowed');
/**
 * "Connect with Facebook" card (every CRM) and, on the master, the platform-app
 * card. Lives outside the main settings form: it has forms of its own.
 * Expects: $fb_assets, $hub, $hub_routes, $hub_log, $mcx_edit.
 */
$mcx_hub_ready  = meta_capi_hub_ready();
$mcx_connected  = meta_capi_opt('meta_capi_auth_mode') === 'facebook' && meta_capi_token() !== '';
$mcx_page_id    = meta_capi_opt('meta_capi_page_id');
$mcx_dataset_id = meta_capi_opt('meta_capi_dataset_id');
$mcx_pages      = (array) ($fb_assets['pages'] ?? []);
$mcx_datasets   = (array) ($fb_assets['datasets'] ?? []);
if ($mcx_page_id !== '' && !isset($mcx_pages[$mcx_page_id])) {
    $mcx_pages[$mcx_page_id] = meta_capi_opt('meta_capi_page_name') ?: $mcx_page_id;
}
$mcx_show_master = meta_capi_is_master() && is_admin();
?>
<div class="mcx-split mcx-even">
    <div>
        <div class="mcx-card">
            <div class="mcx-card-head"><h3><i class="fa-brands fa-facebook"></i> Facebook connection</h3>
                <?php if ($mcx_connected) { ?><span class="mcx-badge ok"><i class="fa fa-check"></i> Connected</span><?php } ?>
            </div>
            <div class="mcx-card-body">
            <?php if (!$mcx_hub_ready) { ?>
                <p class="mcx-hint">
                    <?php if ($mcx_show_master) { ?>
                        Fill in the <strong>Platform app</strong> card first; then every CRM on this platform gets a <em>Connect with Facebook</em> button here.
                    <?php } else { ?>
                        One-click Facebook connection is not switched on for this platform yet. You can still paste an access token in <em>Conversions API connection</em> below.
                    <?php } ?>
                </p>
            <?php } elseif (!$mcx_connected) { ?>
                <p>Connect your Facebook business once. The CRM then:</p>
                <ul class="mcx-small mcx-bullets">
                    <li>receives every <strong>Instant Form lead</strong> within seconds of submission, with its Meta lead ID;</li>
                    <li>reports each lead's <strong>stage</strong> (qualified, site visit, converted…) back to your CRM dataset, so Meta can find more leads like your best ones.</li>
                </ul>
                <p class="mcx-hint">Facebook asks you to pick the business, the Page with your lead forms, the ad account and the dataset. Nothing else is shared, and you can disconnect at any time.</p>
                <?php if ($mcx_edit) { ?>
                    <a href="<?= admin_url('meta_capi/connect'); ?>" class="mcx-btn mcx-btn-primary mcx-fb-btn"><i class="fa-brands fa-facebook"></i> Connect with Facebook</a>
                <?php } ?>
                <?php if (meta_capi_token() !== '') { ?>
                    <p class="mcx-hint" style="margin-top:10px">A manually pasted token is in use now; connecting replaces it.</p>
                <?php } ?>
            <?php } else { ?>
                <p class="mcx-small">
                    Connected<?= meta_capi_opt('meta_capi_fb_name') !== '' ? ' as <strong>' . html_escape(meta_capi_opt('meta_capi_fb_name')) . '</strong>' : ''; ?>
                    · <?= html_escape(meta_capi_time_ago(meta_capi_opt('meta_capi_fb_connected_at'))); ?>
                    <?php if (meta_capi_opt('meta_capi_fb_expires') !== '') { ?>
                        · <span class="mcx-badge warn">token expires <?= html_escape(_d(meta_capi_opt('meta_capi_fb_expires'))); ?></span>
                    <?php } else { ?>
                        · <span class="mcx-muted">token does not expire</span>
                    <?php } ?>
                </p>

                <?= form_open(admin_url('meta_capi/fb_apply')); ?>
                <div class="mcx-grid-2">
                    <div class="mcx-field">
                        <label class="mcx-label">Facebook Page (lead forms)</label>
                        <select name="page_id" class="mcx-select" <?= $mcx_edit ? '' : 'disabled'; ?>>
                            <option value="">— Choose a Page —</option>
                            <?php foreach ($mcx_pages as $mcx_id => $mcx_name) { ?>
                                <option value="<?= html_escape($mcx_id); ?>" <?= (string) $mcx_id === $mcx_page_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?> (<?= html_escape($mcx_id); ?>)</option>
                            <?php } ?>
                        </select>
                        <div class="mcx-hint">
                            <?php if ($mcx_page_id !== '' && meta_capi_opt('meta_capi_page_subscribed') === '1') { ?>
                                <i class="fa fa-bolt"></i> Instant delivery is on for this Page.
                            <?php } elseif ($mcx_page_id !== '') { ?>
                                Leads arrive through the scheduled import (every <?= (int) meta_capi_opt('meta_capi_import_interval'); ?> min).
                            <?php } else { ?>
                                Not listed? Click <em>Refresh</em>, or reconnect and tick the Page.
                            <?php } ?>
                        </div>
                    </div>
                    <div class="mcx-field">
                        <label class="mcx-label">CRM dataset (events)</label>
                        <select name="dataset_id" class="mcx-select mcx-dataset" <?= $mcx_edit ? '' : 'disabled'; ?>>
                            <option value="">— Keep: <?= html_escape($mcx_dataset_id ?: 'none'); ?> —</option>
                            <?php foreach ($mcx_datasets as $mcx_id => $mcx_name) { ?>
                                <option value="<?= html_escape($mcx_id); ?>" <?= (string) $mcx_id === $mcx_dataset_id ? 'selected' : ''; ?>><?= html_escape($mcx_name); ?> (<?= html_escape($mcx_id); ?>)</option>
                            <?php } ?>
                            <option value="__other">Another dataset ID…</option>
                        </select>
                        <input type="text" name="dataset_other" class="mcx-input mcx-dataset-other" inputmode="numeric" placeholder="Dataset ID" style="display:none;margin-top:6px">
                    </div>
                </div>
                <?php if ($mcx_edit) { ?>
                    <div class="mcx-row-actions">
                        <button type="submit" class="mcx-btn mcx-btn-primary"><i class="fa fa-check"></i> Save Page &amp; dataset</button>
                        <button type="button" class="mcx-btn" data-mcx-post="<?= admin_url('meta_capi/fb_refresh'); ?>" data-mcx-reload="1"><i class="fa fa-rotate"></i> Refresh</button>
                        <a href="<?= admin_url('meta_capi/connect'); ?>" class="mcx-btn"><i class="fa-brands fa-facebook"></i> Reconnect</a>
                        <button type="button" class="mcx-btn mcx-btn-danger" data-mcx-post="<?= admin_url('meta_capi/fb_disconnect'); ?>" data-mcx-reload="1"
                                data-mcx-confirm="Disconnect Facebook? The token is deleted and lead import stops."><i class="fa fa-link-slash"></i> Disconnect</button>
                    </div>
                <?php } ?>
                <?= form_close(); ?>
            <?php } ?>
            </div>
        </div>
    </div>

    <div>
    <?php if ($mcx_show_master) { ?>
        <div class="mcx-card">
            <div class="mcx-card-head"><h3><i class="fa-solid fa-building-shield"></i> Platform app <span class="mcx-muted">(all CRMs — super admin only)</span></h3></div>
            <div class="mcx-card-body">
                <?= form_open(admin_url('meta_capi/hub_settings'), ['autocomplete' => 'off']); ?>
                <div class="mcx-grid-2">
                    <div class="mcx-field">
                        <label class="mcx-label">App ID</label>
                        <input type="text" name="meta_capi_hub_app_id" class="mcx-input" inputmode="numeric" value="<?= html_escape($hub['app_id']); ?>">
                    </div>
                    <div class="mcx-field">
                        <label class="mcx-label">Login for Business configuration ID</label>
                        <input type="text" name="meta_capi_hub_config_id" class="mcx-input" inputmode="numeric" value="<?= html_escape($hub['config_id']); ?>">
                    </div>
                </div>
                <div class="mcx-field">
                    <label class="mcx-label">App secret</label>
                    <input type="password" name="meta_capi_hub_app_secret" class="mcx-input" autocomplete="new-password"
                           placeholder="<?= $hub['secret'] !== '' ? html_escape(meta_capi_mask($hub['secret'])) . ' — leave blank to keep' : 'App settings → Basic → App secret'; ?>">
                    <div class="mcx-hint">Stored encrypted on the master. Tenants use it server-side only and never see it.</div>
                </div>
                <div class="mcx-field">
                    <label class="mcx-label">Webhook verify token</label>
                    <input type="text" class="mcx-input" readonly value="<?= html_escape($hub['verify_token']); ?>" placeholder="Generated when you save" onclick="this.select()">
                    <label class="mcx-check mcx-small"><input type="checkbox" name="regenerate_verify_token" value="1"> <span>Generate a new one</span></label>
                </div>
                <button type="submit" class="mcx-btn mcx-btn-primary"><i class="fa fa-check"></i> Save platform app</button>
                <?= form_close(); ?>

                <?php $mcx_base = $hub['base'] !== '' ? $hub['base'] : base_url(); ?>
                <h4 class="mcx-subhead">Paste these into the Meta app</h4>
                <table class="mcx-table mcx-small">
                    <tr><td>Valid OAuth redirect URI</td><td><code><?= html_escape($mcx_base . 'meta_capi/hub/oauth'); ?></code></td></tr>
                    <tr><td>Webhooks → Page → callback URL</td><td><code><?= html_escape($mcx_base . 'meta_capi/hub/webhook'); ?></code> (field: <code>leadgen</code>)</td></tr>
                    <tr><td>Deauthorize callback URL</td><td><code><?= html_escape($mcx_base . 'meta_capi/hub/deauthorize'); ?></code></td></tr>
                    <tr><td>Data deletion request URL</td><td><code><?= html_escape($mcx_base . 'meta_capi/hub/data_deletion'); ?></code></td></tr>
                    <tr><td>Data deletion instructions</td><td><code><?= html_escape($mcx_base . 'meta_capi/hub/deletion'); ?></code></td></tr>
                </table>

                <h4 class="mcx-subhead">Connected Pages (<?= count($hub_routes); ?>)</h4>
                <?php if (!$hub_routes) { ?>
                    <p class="mcx-hint">None yet. A Page appears here when a CRM connects it.</p>
                <?php } else { ?>
                    <table class="mcx-table mcx-small">
                        <thead><tr><th>Page</th><th>CRM</th><th>Last delivery</th></tr></thead>
                        <tbody>
                        <?php foreach ($hub_routes as $mcx_r) { ?>
                            <tr>
                                <td><?= html_escape($mcx_r->page_name ?: $mcx_r->page_id); ?><br><span class="mcx-muted"><?= html_escape($mcx_r->page_id); ?></span></td>
                                <td><?= html_escape($mcx_r->tenant); ?></td>
                                <td><?= $mcx_r->last_delivery_at ? (($mcx_r->last_delivery_ok ? '<span class="mcx-badge ok">OK</span> ' : '<span class="mcx-badge bad" title="' . html_escape($mcx_r->last_error) . '">Failed</span> ') . html_escape(meta_capi_time_ago($mcx_r->last_delivery_at))) : '<span class="mcx-muted">never</span>'; ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                <?php } ?>

                <?php if ($hub_log) { ?>
                    <h4 class="mcx-subhead">Hub activity</h4>
                    <?php foreach ($hub_log as $mcx_l) { ?>
                        <div class="mcx-log-row <?= html_escape($mcx_l->level); ?>"><span class="mcx-muted"><?= html_escape(meta_capi_time_ago($mcx_l->created_at)); ?></span> <span><?= html_escape($mcx_l->message); ?></span></div>
                    <?php } ?>
                <?php } ?>
            </div>
        </div>
    <?php } else { ?>
        <div class="mcx-card">
            <div class="mcx-card-head"><h3><i class="fa-solid fa-circle-info"></i> How it works</h3></div>
            <div class="mcx-card-body mcx-small">
                <ol class="mcx-steps">
                    <li>Click <strong>Connect with Facebook</strong> and log in as an admin of your business.</li>
                    <li>Tick the Page that runs your lead ads, your ad account and your CRM dataset.</li>
                    <li>Back here, check the Page and dataset, and save.</li>
                    <li>Below, map each CRM status to a Meta event name and turn on <em>Send lead events to Meta</em>.</li>
                </ol>
            </div>
        </div>
    <?php } ?>
    </div>
</div>
