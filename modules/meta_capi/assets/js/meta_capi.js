/* Meta Conversions — admin buttons that POST and report back. */
(function ($) {
    'use strict';

    $(document).on('click', '[data-mcx-post]', function (e) {
        e.preventDefault();
        var $b = $(this);
        var ask = $b.data('mcx-confirm');
        if (ask && !window.confirm(ask)) {
            return;
        }
        var label = $b.html();
        $b.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Working…');

        $.post($b.data('mcx-post'), {}).done(function (r) {
            r = typeof r === 'string' ? JSON.parse(r) : r;
            alert_float(r.ok ? 'success' : 'warning', r.message || 'Done', 8000);
            if (r.ok && $b.data('mcx-reload')) {
                setTimeout(function () { window.location.reload(); }, 1600);
            }
        }).fail(function (x) {
            alert_float('danger', 'Request failed (' + x.status + ')');
        }).always(function () {
            $b.prop('disabled', false).html(label);
        });
    });
})(jQuery);

/* Settings: "Another dataset ID…" reveals a text box. */
(function ($) {
    'use strict';
    $(document).on('change', '.mcx-dataset', function () {
        $(this).closest('.mcx-field').find('.mcx-dataset-other').toggle($(this).val() === '__other');
    });
})(jQuery);
