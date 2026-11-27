$(document).ready(function () {
    var URL = 'ajax/php/equipment-stock-movement-report.php';

    function iso(d) {
        return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    }
    function num(n) {
        n = parseFloat(n) || 0;
        return n % 1 === 0 ? n.toLocaleString() : n.toLocaleString(undefined, { maximumFractionDigits: 2 });
    }
    function esc(s) {
        return $('<div>').text(s == null ? '' : s).html();
    }
    function fmtDate(d) {
        if (!d) return '-';
        var p = d.split('-');
        return p[2] + '/' + p[1] + '/' + p[0];
    }

    // "Days" fills From / To, ending today.
    function setDays(n) {
        n = parseInt(n, 10);
        if (!n || n < 1) return;
        var to = new Date(), from = new Date();
        from.setDate(to.getDate() - (n - 1));
        $('#from_date').val(iso(from));
        $('#to_date').val(iso(to));
        $('#days').val(n);
    }
    setDays(30);

    $('#days').on('input', function () { setDays(this.value); });
    $('#from_date, #to_date').on('change', function () { $('#days').val(''); });
    $('.btn-days').on('click', function () { setDays($(this).data('days')); load(); });
    $('#btn-filter').on('click', load);
    $('#category_id, #show').on('change', load);
    $('.sm-card').on('click', function () { $('#show').val($(this).data('show')); load(); });

    var statusBadge = {
        'in': '<span class="badge bg-success">All in yard</span>',
        'partial': '<span class="badge bg-warning text-dark">Partly out</span>',
        'out': '<span class="badge bg-danger">All out</span>'
    };

    var table = $('#smTable').DataTable({
        data: [],
        pageLength: 50,
        order: [[5, 'desc']],
        dom: '<"row"<"col-sm-12 col-md-4"l><"col-sm-12 col-md-4 text-center"B><"col-sm-12 col-md-4"f>>t<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
        buttons: [
            { extend: 'excelHtml5', title: function () { return 'Stock Movement ' + $('#from_date').val() + ' to ' + $('#to_date').val(); },
              exportOptions: { columns: ':not(:last-child)', orthogonal: 'export' }, className: 'btn btn-sm btn-success' },
            { extend: 'csvHtml5', exportOptions: { columns: ':not(:last-child)', orthogonal: 'export' }, className: 'btn btn-sm btn-secondary' }
        ],
        columns: [
            { data: null, render: function (d, t, r, meta) { return meta.row + 1; } },
            { data: 'code', render: function (d) { return '<b>' + esc(d) + '</b>'; } },
            { data: 'item_name', render: esc },
            { data: 'category', render: esc },
            { data: 'total_qty', className: 'text-end', render: function (d, t) { return t === 'display' ? num(d) : d; } },
            { data: 'out_qty', className: 'text-end', render: function (d, t, r) {
                if (t !== 'display') return d;
                if (!d) return '<span class="text-muted">-</span>';
                return '<b class="text-danger">' + num(d) + '</b><div class="sub">' + r.out_bills + ' bill' + (r.out_bills == 1 ? '' : 's') + '</div>';
            } },
            { data: 'in_qty', className: 'text-end', render: function (d, t) {
                if (t !== 'display') return d;
                return d ? '<b class="text-success">' + num(d) + '</b>' : '<span class="text-muted">-</span>';
            } },
            { data: 'now_out', className: 'text-end', render: function (d, t) {
                if (t !== 'display') return d;
                return d ? '<b class="text-primary">' + num(d) + '</b>' : '<span class="text-muted">0</span>';
            } },
            { data: 'in_yard', className: 'text-end', render: function (d, t) { return t === 'display' ? num(d) : d; } },
            { data: 'status', render: function (d, t) {
                if (t !== 'display') return { 'in': 'All in yard', 'partial': 'Partly out', 'out': 'All out' }[d] || d;
                return statusBadge[d] || esc(d);
            } },
            { data: 'max_days_out', className: 'text-end', render: function (d, t, r) {
                if (t === 'sort') return d === null ? -1 : d;
                if (t !== 'display') return d === null ? '' : d + ' / ' + r.avg_days_out;
                if (d === null) return '<span class="text-muted">-</span>';
                var cls = d >= 90 ? 'bg-danger' : (d >= 30 ? 'bg-warning text-dark' : 'bg-light text-dark');
                return '<span class="badge ' + cls + '">' + d + '</span> <span class="sub">avg ' + r.avg_days_out + '</span>';
            } },
            { data: 'last_move', render: function (d, t, r) {
                if (t === 'sort') return d || '';
                if (t !== 'display') return d ? d + ' (' + r.last_type + ')' : 'Never';
                if (!d) return '<span class="text-muted">Never</span>';
                var cls = r.last_type === 'IN' ? 'text-success' : 'text-danger';
                return fmtDate(d) + ' <span class="sub ' + cls + '">' + r.last_type + '</span>';
            } },
            { data: 'idle_days', className: 'text-end', render: function (d, t) {
                if (t === 'sort') return d === null ? 99999 : d;
                if (t !== 'display') return d === null ? '' : d;
                if (d === null) return '<span class="text-muted">-</span>';
                var cls = d >= 90 ? 'bg-danger' : (d >= 30 ? 'bg-warning text-dark' : 'bg-light text-dark');
                return '<span class="badge ' + cls + '">' + d + '</span>';
            } },
            { data: null, orderable: false, className: 'no-print text-center', render: function (d, t, r) {
                return '<button type="button" class="btn btn-sm btn-outline-primary btn-details" data-id="' + r.id + '" data-name="' + esc(r.code + ' - ' + r.item_name) + '"><i class="uil uil-eye"></i></button>';
            } }
        ]
    });

    function params(extra) {
        return $.extend({
            from_date: $('#from_date').val(),
            to_date: $('#to_date').val(),
            category_id: $('#category_id').val(),
            show: $('#show').val()
        }, extra || {});
    }

    function load() {
        $.post(URL, params({ action: 'list' }), function (res) {
            if (res.status !== 'success') {
                alert(res.message || 'Failed to load report');
                return;
            }
            $('#from_date').val(res.from);
            $('#to_date').val(res.to);
            $('#sm-period').text(fmtDate(res.from) + ' → ' + fmtDate(res.to) + ' (' + res.days + ' days)');
            $('#t-out').text(num(res.totals.out_qty));
            $('#t-in').text(num(res.totals.in_qty));
            $('#t-now-out').text(num(res.totals.now_out));
            $('#t-in-yard').text(num(res.totals.in_yard));
            $('#t-idle').text(num(res.totals.idle));
            var show = $('#show').val();
            $('.sm-card').removeClass('active').filter('[data-show="' + show + '"]').addClass('active');
            table.clear().rows.add(res.data).draw();
        }, 'json').fail(function (xhr) {
            alert('Failed to load report: ' + xhr.status);
        });
    }

    $('#smTable').on('click', '.btn-details', function () {
        var name = $(this).data('name');
        $('#smDetailsTitle').text(name + ' · ' + $('#sm-period').text());
        $('#smDetailsBody').html('<tr><td colspan="10" class="text-center text-muted">Loading...</td></tr>');
        new bootstrap.Modal(document.getElementById('smDetailsModal')).show();

        $.post(URL, params({ action: 'details', equipment_id: $(this).data('id') }), function (res) {
            if (res.status !== 'success' || !res.data.length) {
                $('#smDetailsBody').html('<tr><td colspan="10" class="text-center text-muted">No rent movements for this period.</td></tr>');
                return;
            }
            var html = '';
            $.each(res.data, function (i, r) {
                var cls = r.state === 'Returned' ? 'bg-success' : (r.state === 'Out' ? 'bg-danger' : 'bg-warning text-dark');
                html += '<tr>' +
                    '<td>' + esc(r.bill_number) + '</td>' +
                    '<td>' + esc(r.customer) + (r.mobile ? '<div class="small text-muted">' + esc(r.mobile) + '</div>' : '') + '</td>' +
                    '<td>' + esc(r.sub_code || '-') + '</td>' +
                    '<td>' + fmtDate(r.rental_date) + '</td>' +
                    '<td class="text-end">' + num(r.qty) + '</td>' +
                    '<td class="text-end">' + num(r.returned) + '</td>' +
                    '<td class="text-end"><b>' + num(r.pending) + '</b></td>' +
                    '<td>' + fmtDate(r.last_return) + '</td>' +
                    '<td class="text-end">' + r.days_out + '</td>' +
                    '<td><span class="badge ' + cls + '">' + r.state + '</span></td>' +
                    '</tr>';
            });
            $('#smDetailsBody').html(html);
        }, 'json');
    });

    load();
});
