// Dashboard "Live Sync Status" card: checks whether the live DB matches the local DB.
jQuery(function ($) {
    var $card = $('#sync_status_card');
    if (!$card.length) {
        return;
    }
    var $body = $('#sync_status_body');
    var $btn = $('#sync_status_check');

    function esc(s) {
        return $('<div>').text(s == null ? '' : String(s)).html();
    }

    function lastSyncHtml(last) {
        if (!last) {
            return '<div class="text-muted small mt-2">No sync has run yet.</div>';
        }
        var badge = last.ok
            ? '<span class="badge bg-soft-success">OK</span>'
            : '<span class="badge bg-soft-danger">ERROR</span>';
        return '<div class="small mt-2">Last sync: <strong>' + esc(last.time) + '</strong> ' + badge +
            '<div class="text-muted text-truncate" title="' + esc(last.message) + '">' + esc(last.message) + '</div></div>';
    }

    function render(res) {
        if (res.status !== 'success') {
            $body.html('<div class="alert alert-danger mb-0">' + esc(res.message) + '</div>' + lastSyncHtml(res.last_sync));
            return;
        }
        var pct = res.total ? Math.floor(res.matched * 100 / res.total) : 100;
        var html;
        if (!res.mismatched.length) {
            html = '<div class="alert alert-success mb-2"><strong>100% match.</strong> All ' + res.total +
                ' tables on live are the same as local.</div>';
        } else {
            html = '<div class="alert alert-warning mb-2"><strong>' + pct + '% match.</strong> ' + res.matched + ' of ' + res.total +
                ' tables match. ' + res.mismatched.length + ' table(s) are different. ' +
                'Changes made in the last minute show here until the next sync sends them, so check again in a minute.</div>' +
                '<div class="table-responsive"><table class="table table-sm table-bordered mb-2">' +
                '<thead><tr><th>Table</th><th class="text-end">Local rows</th><th class="text-end">Live rows</th><th>Problem</th></tr></thead><tbody>';
            $.each(res.mismatched, function (i, r) {
                html += '<tr><td>' + esc(r.table) + '</td><td class="text-end">' + esc(r.local_rows) + '</td><td class="text-end">' +
                    (r.live_rows == null ? '-' : esc(r.live_rows)) + '</td><td>' + esc(r.problem) + '</td></tr>';
            });
            html += '</tbody></table></div>';
        }
        if (res.not_synced.length) {
            html += '<div class="small text-muted">Not synced (no primary key): ' + esc(res.not_synced.join(', ')) + '</div>';
        }
        html += '<div class="small text-muted">Checked at ' + esc(res.checked_at) + '</div>' + lastSyncHtml(res.last_sync);
        $body.html(html);
    }

    function check() {
        $btn.prop('disabled', true);
        $body.html('<span class="text-muted">Checking local and live data...</span>');
        $.ajax({ url: 'ajax/php/sync-status.php', type: 'POST', dataType: 'json', timeout: 300000 })
            .done(render)
            .fail(function (xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Check failed (' + (xhr.status || 'no response') + ')';
                render({ status: 'error', message: msg });
            })
            .always(function () { $btn.prop('disabled', false); });
    }

    $btn.on('click', check);
    check();
});
