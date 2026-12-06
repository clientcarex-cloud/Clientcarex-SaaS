<?php defined('BASEPATH') or exit('No direct script access allowed');
/* Quick-answer dropdown for a call log textarea. Needs $target (textarea id). */
$ccx_presets = ccx_leads_call_presets();
if ($ccx_presets) { ?>
    <div class="ccx-calllog-presets">
        <select class="form-control ccx-calllog-preset" data-target="<?= e($target); ?>" aria-label="Quick answer">
            <option value="">Quick answer…</option>
            <?php foreach ($ccx_presets as $ccx_preset) { ?>
                <option value="<?= e($ccx_preset); ?>"><?= e($ccx_preset); ?></option>
            <?php } ?>
        </select>
    </div>
<?php } ?>
