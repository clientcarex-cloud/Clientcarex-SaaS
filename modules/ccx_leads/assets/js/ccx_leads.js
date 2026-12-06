
function ccx_switch_view(view) {
    if (view === 'list') {
        $('#ccx_kanban_view').addClass('hide');
        $('#ccx_list_view').removeClass('hide');
        // Update ARIA on view buttons
        $('.btn-group[aria-label="View mode"] button[aria-label="List view"]').attr('aria-pressed', 'true');
        $('.btn-group[aria-label="View mode"] button[aria-label="Kanban view"]').attr('aria-pressed', 'false');
    } else {
        $('#ccx_list_view').addClass('hide');
        $('#ccx_kanban_view').removeClass('hide');
        // Update ARIA on view buttons
        $('.btn-group[aria-label="View mode"] button[aria-label="List view"]').attr('aria-pressed', 'false');
        $('.btn-group[aria-label="View mode"] button[aria-label="Kanban view"]').attr('aria-pressed', 'true');
    }
}


function ccx_lead_profile(id) {
    // Use a unique modal ID (#ccx-lead-modal) so the core Perfex CRM JS
    // (which owns #lead-modal) cannot intercept or replace our content.
    if ($('#ccx-lead-modal').length === 0) {
        $('body').append(
            '<div class="modal fade" id="ccx-lead-modal" tabindex="-1" role="dialog">' +
            '<div class="modal-dialog modal-lg" role="document">' +
            '<div class="modal-content"></div>' +
            '</div></div>'
        );
    } else {
        // Ensure LG sizing when reusing existing modal
        $('#ccx-lead-modal .modal-dialog').removeClass('modal-xl modal-xxl').addClass('modal-lg');
    }
    // Load module's own lead modal — completely independent from core Perfex CRM
    requestGet('ccx_leads/lead_modal/' + id).done(function (html) {
        $('#ccx-lead-modal .modal-content').html(html);
        $('#ccx-lead-modal').modal('show');
    }).fail(function (error) {
        alert_float('danger', error.responseText || 'Failed to load lead data.');
    });
}

function ccx_close_slideover() {
    $('#ccx_lead_slideover').removeClass('open');
    setTimeout(function () {
        $('#ccx_slideover_body').html('');
    }, 300);
}

function ccx_leads_new_lead() {
    // Use module's own independent new lead form (not core init_lead)
    if ($('#ccx-lead-modal').length === 0) {
        $('body').append(
            '<div class="modal fade" id="ccx-lead-modal" tabindex="-1" role="dialog">' +
            '<div class="modal-dialog modal-xxl" role="document">' +
            '<div class="modal-content"></div>' +
            '</div></div>'
        );
    } else {
        // Ensure XXL sizing when reusing existing modal
        $('#ccx-lead-modal .modal-dialog').removeClass('modal-lg modal-xl').addClass('modal-xxl');
    }

    requestGet('ccx_leads/new_lead').done(function (html) {
        $('#ccx-lead-modal .modal-content').html(html);
        $('#ccx-lead-modal').modal('show');

        // Initialize Perfex UI components
        init_selectpicker();
        init_datepicker();
        init_color_pickers();

        // Bind the form submission handler
        var $form = $('#ccx_new_lead_form');
        $form.off('submit').on('submit', function (e) {
            e.preventDefault();
            var $btn = $form.find('.ccx-new-lead-save-btn');
            $btn.addClass('disabled').attr('disabled', true);

            $.post($form.attr('action'), $form.serialize())
                .done(function (response) {
                    response = JSON.parse(response);
                    if (response.success) {
                        alert_float('success', response.message);
                        $('#ccx-lead-modal').modal('hide');

                        // Reload DataTable if visible
                        if (typeof ccx_leads_table !== 'undefined' && $.fn.DataTable.isDataTable('.table-ccx-leads')) {
                            ccx_leads_table.ajax.reload(null, false);
                        }
                    } else {
                        alert_float('danger', response.message || 'Failed to create lead.');
                    }
                    $btn.removeClass('disabled').attr('disabled', false);
                })
                .fail(function (error) {
                    alert_float('danger', error.responseText || 'An error occurred.');
                    $btn.removeClass('disabled').attr('disabled', false);
                });
            return false;
        });
    }).fail(function (error) {
        alert_float('danger', error.responseText || 'Failed to load new lead form.');
    });
}

function delete_lead(id) {
    if (confirm_delete()) {
        requestGetJSON('leads/delete/' + id).done(function (response) {
            if ($.fn.DataTable.isDataTable('.table-ccx-leads')) {
                ccx_leads_table.ajax.reload(null, false);
            } else {
                window.location.reload();
            }
            ccx_close_slideover();
        }).fail(function () {
            window.location.reload();
        });
    }
}

$(function () {
    // Kanban card click - open lead in the core Perfex CRM lead modal
    $('body').on('click', '.kanban-card', function () {
        var id = $(this).data('lead-id');
        if (id) {
            ccx_lead_profile(id);
        }
    });

    // Custom edit toggle for CCX lead modal (replaces core [lead-edit] handler)
    $('body').on('click', '[ccx-lead-edit]', function (e) {
        e.preventDefault();
        var $modal = $('#ccx-lead-modal');
        var $leadEdit = $modal.find('.lead-edit');
        $modal.find('.lead-view').toggleClass('hide');
        $leadEdit.toggleClass('hide');

        // Initialize UI components when entering edit mode
        if (!$leadEdit.hasClass('hide')) {
            init_selectpicker();
            init_datepicker();
            init_tags_inputs();
            init_color_pickers();
            validate_lead_form();

            var $address = $modal.find('#address');
            if ($address.length > 0 && $address.is('textarea')) {
                var scrollHeight = $address[0].scrollHeight;
                $address.height(0).height(scrollHeight - 15);
                $address.css('padding-top', '9px');
            }
        }
    });

    // Auto-populate Company field from Name field and hide Company field
    $('body').on('shown.bs.modal', '#ccx-lead-modal', function (e) {
        // Check if we are in the CCX Leads module context
        if ($('.table-ccx-leads').length > 0 || $('#ccx_leads_view_wrapper').length > 0) {
            var $companyInput = $('#ccx-lead-modal input[name="company"]');
            var $nameInput = $('#ccx-lead-modal input[name="name"]');

            if ($companyInput.length > 0) {
                // Hide the company input wrapper (usually .form-group)
                $companyInput.closest('.form-group').addClass('hide');

                // If creating new lead (company might be empty), sync it with name
                if ($nameInput.length > 0) {
                    // Initial sync if name already has value
                    if ($nameInput.val() && !$companyInput.val()) {
                        $companyInput.val($nameInput.val());
                    }

                    // Sync on change
                    $nameInput.on('input blur change', function () {
                        $companyInput.val($(this).val());
                    });
                }
            }
        }

        // Initialize Perfex UI components for the loaded modal content
        init_selectpicker();
        init_datepicker();
        init_tags_inputs();
        init_color_pickers();

    });

    // Keyboard support for status filter (Enter / Space)
    $('body').on('keydown', '.ccx-status-filter-item', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            $(this).trigger('click');
        }
    });
});

/**
 * Change a lead's status from the table column, the pop-up status badge or
 * the pop-up "More" menu. Updates every visible badge for that lead and
 * refreshes the table (and its status counters) without reopening the pop-up.
 */
function ccx_lead_change_status(leadId, statusId, el) {
    var inProfile = $(el).closest('#ccx-lead-modal').length > 0;
    var payload = {
        lead_id: leadId,
        status: statusId,
        context: inProfile ? 'profile' : 'table'
    };
    // The CRM rejects POSTs without the CSRF token (empty 200 reply).
    if (typeof csrfData !== 'undefined' && csrfData.token_name) {
        payload[csrfData.token_name] = csrfData.hash;
    }
    $.post(admin_url + 'ccx_leads/update_status', payload).done(function (res) {
        try { res = typeof res === 'string' ? JSON.parse(res) : res; } catch (e) { res = {}; }
        if (!res.success) {
            alert_float('danger', res.message || 'Could not change status.');
            return;
        }
        // Pop-up badge + More menu checkmarks
        if ($('#ccx-lead-modal').length) {
            $('#ccx-lead-modal .ccx-status-dd[data-lead-id="' + leadId + '"]').each(function () {
                $(this).replaceWith(res.html.replace('dropdown-menu dropdown-menu-right', 'dropdown-menu'));
            });
            $('#ccx-lead-modal .ccx-more-status').removeClass('active')
                .filter('[data-status-id="' + statusId + '"]').addClass('active');
        }
        // Table cell
        $('.table-ccx-leads .ccx-status-dd[data-lead-id="' + leadId + '"]').each(function () {
            $(this).replaceWith(res.html.replace('class="dropdown-menu"', 'class="dropdown-menu dropdown-menu-right"'));
        });
        alert_float('success', res.message);
        if ($.fn.DataTable && $.fn.DataTable.isDataTable('.table-ccx-leads')) {
            $('.table-ccx-leads').DataTable().ajax.reload(null, false);
        }
    }).fail(function (xhr) {
        var msg = 'Could not change status.';
        try { msg = JSON.parse(xhr.responseText).message || msg; } catch (e) {}
        alert_float('danger', msg);
    });
}


/* ---------- Call-log TAT: keep badges counting without a reload ---------- */
function ccx_tat_duration(sec) {
    var m = Math.floor(Math.abs(sec) / 60);
    if (m < 60) return m + 'm';
    var h = Math.floor(m / 60);
    if (h < 24) return h + 'h ' + ('0' + (m % 60)).slice(-2) + 'm';
    return Math.floor(h / 24) + 'd ' + (h % 24) + 'h';
}

function ccx_tat_tick() {
    var now = Date.now();
    $('.ccx-tat-badge[data-tat-remaining]').each(function () {
        var $b = $(this);
        if (!$b.data('tatT0')) {
            $b.data('tatT0', now);
        }
        var remaining = parseInt($b.attr('data-tat-remaining'), 10) - Math.floor((now - $b.data('tatT0')) / 1000);
        var windowSec = parseInt($b.attr('data-tat-window'), 10);
        var rule = $b.attr('data-tat-rule');
        var state, text;

        if (rule === 'new') {
            state = remaining > 0 ? 'due' : 'overdue';
            text = remaining > 0 ? 'Call within ' + ccx_tat_duration(remaining) : 'No call · ' + ccx_tat_duration(remaining) + ' late';
        } else if (remaining <= 0) {
            state = 'overdue';
            text = 'Call overdue ' + ccx_tat_duration(remaining);
        } else if (remaining <= windowSec / 4) {
            state = 'due';
            text = 'Call due in ' + ccx_tat_duration(remaining);
        } else {
            state = 'ok';
            text = 'Next call in ' + ccx_tat_duration(remaining);
        }

        var cls = 'ccx-tat-overdue ccx-tat-due ccx-tat-ok ccx-tat-late';
        $b.removeClass(cls).addClass('ccx-tat-' + state);
        $b.find('.ccx-tat-text').text(text);
        if (state === 'overdue') {
            $b.find('i').first().attr('class', 'fa-solid fa-triangle-exclamation');
        }
        $b.closest('tr.ccx-tat-row, .kanban-card.ccx-tat-card').removeClass(cls).addClass('ccx-tat-' + state);
    });
}

$(function () {
    ccx_tat_tick();
    setInterval(ccx_tat_tick, 30000);
    $('body').on('draw.dt', '.table-ccx-leads', ccx_tat_tick);
});


/* ---------- Call logs inside the CCX lead pop-up ----------
 * Core Perfex only turns #lead-notes into an AJAX form inside its own
 * #lead-modal; in #ccx-lead-modal the browser did a plain POST and showed
 * the raw JSON. Core's delete_lead_note() also re-opened the core pop-up. */
function ccx_reload_lead_modal(id, tab) {
    return requestGet('ccx_leads/lead_modal/' + id).done(function (html) {
        $('#ccx-lead-modal .modal-content').html(html);
        if (tab) {
            $('#ccx-lead-modal a[href="#' + tab + '"]').tab('show');
        }
        if (typeof ccx_leads_table !== 'undefined' && $.fn.DataTable.isDataTable('.table-ccx-leads')) {
            ccx_leads_table.ajax.reload(null, false); // refresh call-log TAT colours
        }
    });
}

$(document).on('submit', '#ccx-lead-modal #lead-notes', function (e) {
    e.preventDefault();
    var $form = $(this);
    var leadId = $('#ccx-lead-modal input[name="leadid"]').val();
    var $btn = $form.find('[type="submit"]').prop('disabled', true);

    if ($.trim($form.find('#lead_note_description').val()) === '') {
        alert_float('warning', 'Please write the call notes first');
        $btn.prop('disabled', false);
        return false;
    }

    $.post($form.attr('action'), $form.serialize())
        .done(function () {
            alert_float('success', 'Call log added');
            ccx_reload_lead_modal(leadId, 'lead_notes');
        })
        .fail(function (xhr) {
            alert_float('danger', xhr.responseText || 'Could not add the call log');
            $btn.prop('disabled', false);
        });
    return false;
});

function ccx_delete_lead_note(wrapper, id, leadId) {
    if (!confirm_delete()) {
        return;
    }
    requestGetJSON('leads/delete_note/' + id + '/' + leadId).done(function (response) {
        if (response.success === true || response.success == 'true') {
            alert_float('success', 'Call log deleted');
            ccx_reload_lead_modal(leadId, 'lead_notes');
        }
    }).fail(function (xhr) {
        alert_float('danger', xhr.responseText || 'Could not delete the call log');
    });
}


/* ---------- Call log quick answers ----------
 * Picking an answer writes it into the call notes (or adds it on a new line
 * if notes were already typed), then resets the dropdown so it can be reused. */
$(document).on('change', '.ccx-calllog-preset', function () {
    var text = $(this).val();
    if (!text) {
        return;
    }
    var $t = $('#' + $(this).data('target'));
    var current = $.trim($t.val());
    $t.val(current === '' ? text : current + '\n' + text).trigger('input').focus();
    var el = $t.get(0);
    if (el && el.setSelectionRange) {
        el.setSelectionRange(el.value.length, el.value.length);
    }
    $(this).val('');
});
