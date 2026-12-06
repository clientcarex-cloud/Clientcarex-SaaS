<?php

defined('BASEPATH') or exit('No direct script access allowed');

$aColumns = [
    '1', // Bulk actions
    db_prefix() . 'leads.id as id',
    db_prefix() . 'leads.name as name',
    db_prefix() . 'leads.email as email',
    db_prefix() . 'leads.phonenumber as phonenumber',
    db_prefix() . 'leads.assigned as assigned',
    db_prefix() . 'leads.status as status',
    db_prefix() . 'leads.lastcontact as lastcontact',
    db_prefix() . 'leads.dateadded as dateadded',
];

$sIndexColumn = 'id';
$sTable = db_prefix() . 'leads';

$where = [];

if ($this->ci->input->post('custom_view')) {
    $custom_view = $this->ci->input->post('custom_view');

    if ($custom_view == 'tat_overdue') {
        $tat_cond = ccx_leads_tat_overdue_sql();
        array_push($where, 'AND junk = 0 AND lost = 0 AND ' . ($tat_cond !== '' ? $tat_cond : '0 = 1'));
    } elseif ($custom_view == 'junk') {
        array_push($where, 'AND junk = 1');
    } elseif ($custom_view == 'lost') {
        array_push($where, 'AND lost = 1');
    } elseif (strpos($custom_view, 'source_') === 0) {
        $source_id = intval(str_replace('source_', '', $custom_view));
        array_push($where, 'AND ' . db_prefix() . 'leads.source = ' . $source_id);
        array_push($where, 'AND junk = 0 AND lost = 0');
    } elseif (is_numeric($custom_view)) {
        array_push($where, 'AND ' . db_prefix() . 'leads.status = ' . $custom_view);
        // Exclude junk and lost when filtering by a specific status
        array_push($where, 'AND junk = 0 AND lost = 0');
    } elseif ($custom_view == 'all' || $custom_view == '') {
        // Default "All" behaviour: show all leads EXCEPT junk and lost
        array_push($where, 'AND junk = 0 AND lost = 0');
    }
} else {
    // Initial load default: exclude junk and lost
    array_push($where, 'AND junk = 0 AND lost = 0');
}

$result = data_tables_init($aColumns, $sIndexColumn, $sTable, [], $where, [
    // Additional columns to fetch but not display
    'junk',
    'lost',
    'source',
    db_prefix() . 'leads.addedfrom as addedfrom',
    db_prefix() . 'leads.last_status_change as last_status_change',
    db_prefix() . 'leads.last_lead_status as last_lead_status',
]);

$output = $result['output'];
$rResult = $result['rResult'];

// Call-log TAT: one query for the whole page
$tat_now   = time();
$tat_stats = ccx_leads_tat_note_stats(array_column($rResult, 'id'));

foreach ($rResult as $aRow) {
    $row = [];
    $tat = ccx_leads_tat_state($aRow, $tat_stats[(int) $aRow['id']] ?? null, $tat_now);

    // Bulk actions
    $row[] = '<div class="checkbox"><input type="checkbox" value="' . $aRow['id'] . '"><label></label></div>';

    $row[] = $aRow['id'];

    // Name
    $nameRow = '<a href="#" onclick="ccx_lead_profile(' . $aRow['id'] . '); return false;">' . $aRow['name'] . '</a>';
    $nameRow .= '<div class="row-options">';
    $nameRow .= '<a href="#" onclick="ccx_lead_profile(' . $aRow['id'] . '); return false;">' . _l('view') . '</a>';
    $nameRow .= ' | <a href="#" onclick="ccx_lead_profile(' . $aRow['id'] . '); return false;">' . _l('edit') . '</a>';
    $nameRow .= '</div>';
    if ($tat) {
        $nameRow .= '<div class="ccx-tat-line">' . ccx_leads_tat_badge($tat) . '</div>';
    }
    $row[] = $nameRow;

    $row[] = ($aRow['email'] != '' ? '<a href="mailto:' . $aRow['email'] . '">' . $aRow['email'] . '</a>' : '');
    $row[] = ($aRow['phonenumber'] != '' ? '<a href="tel:' . $aRow['phonenumber'] . '">' . $aRow['phonenumber'] . '</a>' : '');

    // Assigned
    $assignedOutput = '';
    if ($aRow['assigned'] != 0) {
        $full_name = get_staff_full_name($aRow['assigned']);
        $assignedOutput = '<a href="' . admin_url('profile/' . $aRow['assigned']) . '">' . staff_profile_image($aRow['assigned'], [
            'staff-profile-image-small',
        ]) . '</a>';
        // Add line break for split view
        $assignedOutput .= '<br /><a href="' . admin_url('profile/' . $aRow['assigned']) . '">' . $full_name . '</a>';
    }
    $row[] = $assignedOutput;

    // Status (click to change)
    static $ccxStatuses = null;
    if ($ccxStatuses === null) {
        $ccxStatuses = get_instance()->leads_model->get_status();
    }
    $row[] = ccx_leads_status_dropdown($aRow['id'], $aRow['status'], $ccxStatuses, ccx_leads_can_change_status($aRow['id'], $aRow['assigned'], $aRow['addedfrom']), 'table', [
        'lost'        => (int) $aRow['lost'] === 1,
        'junk'        => (int) $aRow['junk'] === 1,
        'last_status' => $aRow['last_lead_status'],
    ]);

    $row[] = ($aRow['lastcontact'] ? '<span class="text-has-action" data-toggle="tooltip" data-title="' . ccx_dt($aRow['lastcontact']) . '">' . time_ago($aRow['lastcontact']) . '</span><br /><span class="text-muted">' . ccx_dt($aRow['lastcontact']) . '</span>' : '');

    $row[] = ($aRow['dateadded'] ? '<span class="text-has-action" data-toggle="tooltip" data-title="' . ccx_dt($aRow['dateadded']) . '">' . time_ago($aRow['dateadded']) . '</span><br /><span class="text-muted">' . ccx_dt($aRow['dateadded']) . '</span>' : '');

    if ($tat) {
        $row['DT_RowClass'] = 'ccx-tat-row ccx-tat-' . $tat['state'];
    }

    $output['aaData'][] = $row;
}
