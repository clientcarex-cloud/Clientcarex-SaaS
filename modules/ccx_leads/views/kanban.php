<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<div class="echo-kanban-container" style="display:flex; overflow-x:auto; padding-bottom:20px;">
    <?php foreach ($statuses as $status) { ?>
        <div class="kanban-column" style="border-top: 3px solid <?php echo $status['color']; ?>;">
            <div class="kanban-column-header mbot15">
                <h4 style="font-size:14px; font-weight:bold; margin-top:5px;">
                    <?php echo $status['name']; ?>
                    <!-- Optional: Count badge -->
                </h4>
            </div>

            <div class="kanban-column-body">
                <?php
                // Fetch leads for this status
                // Note: In a real complex app, we'd ajax load this column by column or pages
                // For this modern clone, we use the controller's logic
                $this->load->model('ccx_leads/ccx_leads_model');
                $leads = $this->ccx_leads_model->do_kanban_query($status['id']);
                ?>

                <?php if (empty($leads)) { ?>
                    <p class="text-muted text-center">
                        <?php echo _l('no_leads_found'); ?>
                    </p>
                <?php } else { ?>
                    <?php
                    $tat_stats = ccx_leads_tat_note_stats(array_column($leads, 'id'));
                    foreach ($leads as $lead) {
                        $this->load->view('ccx_leads/_kan_ban_card', [
                            'lead' => $lead,
                            'tat'  => ccx_leads_tat_state($lead, $tat_stats[(int) $lead['id']] ?? null) ?: false, // false = no rule (CI caches view vars)
                        ]);
                    }
                    ?>
                <?php } ?>
            </div>
        </div>
    <?php } ?>
</div>