@extends('layouts.master')

@section('title', 'Cutting - Print Per Machine')

@section('breadcrumb')
    <x-page-header menu-code="ekanban_cutting" />
@endsection

@section('content')
    <style>
        /* Match select2 height with button and datepicker - Smaller size like assy schedule */
        .card-body .select2-container--bootstrap-5 .select2-selection--single,
        .card-body .select2-container--bootstrap-5 .select2-selection {
            height: 31px !important;
            min-height: 31px !important;
            padding: 0.25rem 0.5rem !important;
        }
        .card-body .select2-container--bootstrap-5 .select2-selection__rendered {
            line-height: 1.5 !important;
            padding-left: 0 !important;
            padding-top: 0 !important;
        }
        .card-body .select2-container--bootstrap-5 .select2-selection__arrow {
            height: 29px !important;
        }
        /* Cut Off multi pilihan: tinggi ikut jumlah pilihan, tidak terpotong 31px */
        .card-body .select2-container--bootstrap-5 .select2-selection.select2-selection--multiple {
            height: auto !important;
            min-height: 31px !important;
            padding: 0.125rem 0.5rem !important;
        }
        .card-body .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered {
            display: inline;
        }
        .card-body .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice {
            margin: 0.125rem 0.25rem 0.125rem 0;
            padding: 0 0.4rem;
            font-size: 0.8rem;
        }
        .card-body .select2-container--bootstrap-5 .select2-selection--multiple .select2-search__field {
            margin-top: 0.2rem;
            height: 1.25rem;
        }
        /* Datepicker text align right */
        #filter_date {
            text-align: right;
        }
    </style>
    <div class="container-fluid">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h3 class="card-title mb-0">
                        <i class="fa-solid fa-diagram-project"></i> Cutting
                    </h3>
                    <div class="d-flex align-items-center gap-2">
                        <button class="btn btn-sm btn-success mr-1" id="btn-connect">
                            <i class="fa-solid fa-plug"></i> Connect
                        </button>
                        <button class="btn btn-sm btn-warning mr-2" id="btn-disconnect">
                            <i class="fa-solid fa-unlink"></i> Disconnect
                        </button>
                        <span id="qz-status" class="mr-2">QZ: Idle</span>
                        @if(is_file(config('services.qz.certificate')))
                            <div class="form-check form-switch mb-0 me-1"
                                title="Kirim ke printer per kanban dan simpan status tiap kanban. Nyalakan HANYA di PC yang sudah dipasang sertifikat QZ (installer .bat); tanpa sertifikat popup Allow muncul untuk tiap kanban. Mati = 1 job untuk semua tiket (seperti biasa).">
                                <input class="form-check-input" type="checkbox" id="qz-per-kanban">
                                <label class="form-check-label small text-nowrap" for="qz-per-kanban">Per kanban</label>
                            </div>
                            <a href="{{ route('qz.installer') }}" class="btn btn-sm btn-outline-secondary"
                                title="Unduh installer sertifikat QZ Tray (.bat) untuk IT - jalankan sekali di tiap PC printer">
                                <i class="fa-solid fa-certificate"></i>
                            </a>
                        @endif
                        <button type="button" class="btn btn-info btn-sm" id="btn-refresh">
                            <i class="fa-solid fa-arrows-rotate"></i> Refresh
                        </button>
                        <select class="btn btn-sm" id="printer-select" style="max-width: 200px;" disabled>
                            <option>- Choose Printer -</option>
                        </select>
                        <button type="button" class="btn btn-success btn-sm d-none" id="btn-print-selected">
                            <i class="fa-solid fa-print"></i> Print Selected (<span id="selected-count">0</span>)
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="btn-mark-selected"
                            title="Ubah status kanban yang dicentang menjadi printed TANPA mencetak - untuk tiket yang sudah tercetak tetapi statusnya gagal tersimpan">
                            <i class="fa-solid fa-check-double"></i> Tandai Sudah Print (<span id="mark-selected-count">0</span>)
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <!-- Filters - 4 columns x 2 rows -->
                    <form class="mb-3">
                        <div class="row g-2 mb-2">
                            <div class="col-md-3">
                                <select class="form-select form-select-sm select2" id="filter_type">
                                    <option value="all" selected>- All Type -</option>
                                    @foreach(\App\Enums\CircuitType::cases() as $circuitType)
                                        <option value="{{ $circuitType->value }}">{{ $circuitType->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <select class="form-select form-select-sm select2" id="filter_area">
                                    <option value="">- All Area -</option>
                                    @foreach($areas as $area)
                                        <option value="{{ $area->id }}">{{ $area->area }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <select class="form-select form-select-sm select2" id="filter_machine" required>
                                    <option value="">- Choose Area First -</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <select class="form-select form-select-sm select2" id="filter_print_status">
                                    <option value="all">- All Print Status -</option>
                                    <option value="not_printed" selected>Waiting Print</option>
                                    <option value="printed">Printed</option>
                                </select>
                            </div>
                        </div>
                        <div class="row g-2">
                            <div class="col-md-3">
                                <input type="text" class="form-control form-control-sm" id="filter_date" readonly placeholder="Select date range">
                            </div>
                            <div class="col-md-3">
                                <select class="form-select form-select-sm select2" id="filter_shift" required>
                                    <option value="all">- Semua Shift -</option>
                                    <option value="1" selected>Shift 1</option>
                                    <option value="2">Shift 2</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <select class="form-select form-select-sm" id="filter_cutoff" multiple>
                                    <option value="1">Cut Off 1</option>
                                    <option value="2">Cut Off 2</option>
                                    <option value="3">Cut Off 3</option>
                                    <option value="4">Cut Off 4</option>
                                    <option value="5">Cut Off 5</option>
                                </select>
                            </div>
                            <div class="col-md-3 text-end">
                                <button type="button" class="btn btn-secondary" id="btn-reset" title="Reset Filters" style="padding: 0.25rem 0.5rem; font-size: 0.875rem; height: 31px;">
                                    <i class="fa-solid fa-arrow-rotate-right"></i>
                                </button>
                            </div>
                        </div>
                    </form>

                    <div class="alert alert-light border small py-2 mb-3">
                        <i class="fa-solid fa-circle-info text-primary me-1"></i>
                        <strong>Area</strong> dan <strong>Machine</strong> wajib dipilih; Type boleh dibiarkan <em>All</em>.
                        Pilihan Area &amp; Type menentukan daftar Machine.
                        Cut Off 1 dan Cut Off 2 selalu bisa diprint; tombol Print pada
                        <strong>Cut Off 3, 4, dan 5</strong> baru muncul setelah seluruh kanban Cut Off 1 &amp; 2 selesai diprint. Aturan ini bisa dimatikan per area di Master Area.
                    </div>

                    <div class="table-responsive">
                        <table id="circuit-table" class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th width="3%"><input type="checkbox" id="check-all"></th>
                                    <th width="5%">No</th>
                                    <th>CCT</th>
                                    <th>Shikake</th>
                                    <th>CV</th>
                                    <th>Store</th>
                                    <th>Family</th>
                                    <th>Qty</th>
                                    <th>Issue</th>
                                    <th>Seq</th>
                                    <th>Kanban</th>
                                    <th>Tanggal</th>
                                    <th>CO</th>
                                    <th>#</th>
                                    <th width="12%">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Preview Modal Styles -->
    <style>
        #previewContent #print_stack_ajax {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        #previewContent .ticket {
            transform: scale(0.55);
            transform-origin: top center;
            margin-bottom: -259px; /* compensate 576px * 0.45 wasted space from scale */
        }
        #previewContent .ticket:last-child {
            margin-bottom: 0;
        }
        /* Force borders visible inside preview - override Bootstrap resets */
        #previewContent .ticket-circuit-print {
            border: 2px solid #000 !important;
            overflow: visible !important;
        }
        #previewContent .ticket-circuit-print table {
            border-collapse: collapse !important;
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-circuit-print th,
        #previewContent .ticket-circuit-print td {
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-circuit-print thead th {
            border: 2px solid #000 !important;
        }
        #previewContent .ticket-circuit-print .section-label.black-bg {
            background-color: #000 !important;
            color: #fff !important;
        }
        /* Twist ticket borders */
        #previewContent .ticket-twist-print {
            border: 2px solid #000 !important;
            overflow: visible !important;
        }
        #previewContent .ticket-twist-print table {
            border-collapse: collapse !important;
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-twist-print th,
        #previewContent .ticket-twist-print td {
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-twist-print thead th {
            border: 2px solid #000 !important;
        }
        #previewContent .ticket-twist-print .twist-section-label.black-bg {
            background-color: #000 !important;
            color: #fff !important;
        }
        /* JAM twist ticket borders */
        #previewContent .ticket-jam-print {
            border: 2px solid #000 !important;
            overflow: visible !important;
        }
        #previewContent .ticket-jam-print table {
            border-collapse: collapse !important;
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-jam-print th,
        #previewContent .ticket-jam-print td {
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-jam-print thead th {
            border: 2px solid #000 !important;
        }
        #previewContent .ticket-jam-print .jam-section.black-bg,
        #previewContent .ticket-jam-print .jam-inv {
            background-color: #000 !important;
            color: #fff !important;
        }
        /* Minicoax / Antena Feeder / Battery Cable ticket borders */
        #previewContent .ticket-special-print {
            border: 2px solid #000 !important;
            overflow: visible !important;
        }
        #previewContent .ticket-special-print table {
            border-collapse: collapse !important;
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-special-print th,
        #previewContent .ticket-special-print td {
            border: 1px solid #000 !important;
        }
        #previewContent .ticket-special-print thead th {
            border: 2px solid #000 !important;
        }
        #previewContent .ticket-special-print .sp-section.black-bg,
        #previewContent .ticket-special-print .sp-inv {
            background-color: #000 !important;
            color: #fff !important;
        }
    </style>

    <!-- Preview Modal -->
    <div class="modal fade" id="previewModal" tabindex="-1"  aria-labelledby="previewModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl" >
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="previewModalLabel">Print Preview</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close">
                        
                    </button>
                </div>
                <div class="modal-body" id="previewContent" style="max-height: 70vh; overflow-y: auto;">
                    <div class="text-center">
                        <i class="fa-solid fa-spinner ti-spin" style="font-size: 3rem;"></i>
                        <p>Loading preview...</p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <!-- QZ Tray -->
    <script>
        window.QZ_SECURITY = {
            certificateUrl: @json(route('qz.certificate')),
            signUrl: @json(route('qz.sign'))
        };
    </script>
    <script src="{{ asset('js/qz-tray.js') }}"></script>
    <script src="{{ asset('js/qz-print.js') }}?v={{ filemtime(public_path('js/qz-print.js')) }}"></script>
    <script src="{{ asset('js/kanban-bulk-print.js') }}?v={{ filemtime(public_path('js/kanban-bulk-print.js')) }}"></script>
    <script src="{{ asset('js/crypto-js.min.js') }}"></script>
    <script src="{{ asset('js/html2canvas.min.js') }}"></script>
    <script src="{{ asset('js/print-selection-guard.js') }}?v={{ filemtime(public_path('js/print-selection-guard.js')) }}"></script>

    <script>
        var qz = window.qz;
        var table;
        var isAdmin = @json(auth()->user()->isAdmin());
        // Bulk-print selection - kept independent of the DOM so it survives DataTables
        // redraws (page change, manual refresh rebuild <tr> checkboxes). Ganti filter
        // MENGHAPUS centangan (lihat clearSelection) - kanban yang tidak tampil tidak
        // boleh ikut tercetak / tertandai diam-diam.
        var selectedIds = new Set();
        // group id -> keterangan singkat, untuk menyebut kanban tercentang yang tidak tampil
        var selectionLabels = {};

        // Mode print per kanban - disimpan per PC/browser (localStorage, dipakai bersama
        // halaman print Shikake). Default MATI = semua tiket satu job QZ (seperti biasa),
        // jadi PC yang belum dipasang sertifikat QZ tetap cukup satu popup Allow.
        var PER_KANBAN_KEY = 'ekanban.printPerKanban';
        (function () {
            var el = document.getElementById('qz-per-kanban');
            if (!el) return;
            try { el.checked = localStorage.getItem(PER_KANBAN_KEY) === '1'; } catch (e) {}
            el.addEventListener('change', function () {
                try { localStorage.setItem(PER_KANBAN_KEY, el.checked ? '1' : '0'); } catch (e) {}
            });
        })();
        function printPerKanban() {
            var el = document.getElementById('qz-per-kanban');
            return !!(el && el.checked);
        }

        // Group id baris di halaman tabel yang sedang tampil
        function visibleGroupIds() {
            return table.rows({ page: 'current' }).data().toArray().map(function (r) {
                return String(r.group_id);
            });
        }

        // localStorage key for persisting filters
        var FILTER_STORAGE_KEY = 'ekanban_circuit_print_machine_filters';

        function saveFilters() {
            var filters = {
                area: $('#filter_area').val(),
                machine: $('#filter_machine').val(),
                type: $('#filter_type').val(),
                print_status: $('#filter_print_status').val(),
                date_start: $('#filter_date').data('daterangepicker').startDate.format('YYYY-MM-DD'),
                date_end: $('#filter_date').data('daterangepicker').endDate.format('YYYY-MM-DD'),
                shift: $('#filter_shift').val(),
                cutoff: selectedCutoffs()
            };
            try {
                localStorage.setItem(FILTER_STORAGE_KEY, JSON.stringify(filters));
            } catch (e) {
                console.warn('Failed to save filters:', e);
            }
        }

        // Cut off yang dipilih (multi pilihan) sebagai array; kosong = semua cut off
        function selectedCutoffs() {
            return $('#filter_cutoff').val() || [];
        }

        function loadFilters() {
            try {
                var raw = localStorage.getItem(FILTER_STORAGE_KEY);
                return raw ? JSON.parse(raw) : null;
            } catch (e) {
                console.warn('Failed to load filters:', e);
                return null;
            }
        }

        function clearFilters() {
            try {
                localStorage.removeItem(FILTER_STORAGE_KEY);
            } catch (e) {
                console.warn('Failed to clear filters:', e);
            }
        }

        // Suppress default DataTables error alert (we handle it ourselves)
        $.fn.dataTable.ext.errMode = 'none';

        $(function () {
            // Initialize Select2
            $('.select2').select2({
                allowClear: true,
                theme: 'bootstrap-5'
            });

            // Cut Off: bisa pilih beberapa sekaligus, dropdown tetap terbuka saat memilih
            $('#filter_cutoff').select2({
                theme: 'bootstrap-5',
                placeholder: '- All Cut Off -',
                allowClear: true,
                closeOnSelect: false,
                width: '100%'
            });

            // Force height after initialization
            setTimeout(function() {
                $('.select2-container--bootstrap-5 .select2-selection').css({
                    'height': '38px',
                    'min-height': '38px'
                });
            }, 100);

            // Load saved filters from localStorage
            var savedFilters = loadFilters();

            // Initialize date range picker (restore saved range if present; "date" is
            // the old single-date filter still sitting in some browsers' localStorage)
            var savedStart = savedFilters && (savedFilters.date_start || savedFilters.date);
            var savedEnd = savedFilters && (savedFilters.date_end || savedFilters.date);
            var rangeStart = savedStart ? moment(savedStart, 'YYYY-MM-DD') : moment();
            var rangeEnd = savedEnd ? moment(savedEnd, 'YYYY-MM-DD') : rangeStart.clone();

            $('#filter_date').daterangepicker({
                autoApply: true,
                startDate: rangeStart,
                endDate: rangeEnd,
                locale: {
                    format: 'DD-MM-YYYY'
                }
            });

            // Restore non-machine filters from localStorage (machine restored after AJAX load)
            if (savedFilters) {
                if (savedFilters.area) $('#filter_area').val(savedFilters.area);
                if (savedFilters.type) $('#filter_type').val(savedFilters.type);
                if (savedFilters.shift) $('#filter_shift').val(savedFilters.shift);
                if (savedFilters.cutoff) {
                    // Format lama tersimpan sebagai string ("3" / "1,2"), format baru array
                    var savedCutoffs = Array.isArray(savedFilters.cutoff)
                        ? savedFilters.cutoff
                        : String(savedFilters.cutoff).split(',');
                    $('#filter_cutoff').val(savedCutoffs.filter(function (c) {
                        return /^[1-5]$/.test(String(c).trim());
                    }).map(function (c) { return String(c).trim(); }));
                }
                if (savedFilters.print_status) $('#filter_print_status').val(savedFilters.print_status);
                // Refresh select2 display for restored values
                $('#filter_area, #filter_type, #filter_shift, #filter_cutoff, #filter_print_status').trigger('change.select2');
            }

            // DataTable - Don't load data initially
            table = $('#circuit-table').DataTable({
                processing: true,
                serverSide: true,
                deferLoading: 0, // Don't load data on initialization
                scrollX: true,
                scrollCollapse: true,
                fixedColumns: {
                    leftColumns: 5,  // Freeze: Checkbox, No, Type/CCT, Shikake, CV
                    rightColumns: 1   // Freeze: Action
                },
                ajax: {
                    url: "{{ route('schedule.ekanban-circuit.print-machine') }}",
                    data: function(d) {
                        var dateObj = $('#filter_date').data('daterangepicker');
                        d.area_id = $('#filter_area').val();
                        d.cutoff = selectedCutoffs().join(',');
                        d.machine = $('#filter_machine').val();
                        d.type = $('#filter_type').val();
                        d.date_start = dateObj.startDate.format('YYYY-MM-DD');
                        d.date_end = dateObj.endDate.format('YYYY-MM-DD');
                        d.shift = $('#filter_shift').val();
                        d.print_status = $('#filter_print_status').val();
                    },
                    error: function(xhr, error, thrown) {
                        // Detect session expiry (redirect to login returns HTML)
                        if (xhr.status === 401 || xhr.status === 419 ||
                            (xhr.status === 200 && typeof xhr.responseJSON === 'undefined' &&
                             xhr.responseText && xhr.responseText.indexOf('<html') !== -1)) {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Sesi Berakhir',
                                text: 'Sesi login Anda telah berakhir. Halaman akan dimuat ulang.',
                                timer: 3000,
                                showConfirmButton: false
                            }).then(function() {
                                window.location.reload();
                            });
                            return;
                        }
                        // Show error in table without breaking it
                        var msg = (xhr.responseJSON && xhr.responseJSON.error)
                            ? xhr.responseJSON.error
                            : 'Gagal memuat data (HTTP ' + xhr.status + '). Coba refresh.';
                        $('#circuit-table tbody').html(
                            '<tr><td colspan="15" class="text-center text-danger">' +
                            '<i class="fa-solid fa-triangle-exclamation"></i> ' + msg + '</td></tr>'
                        );
                    }
                },
                columns: [
                    {
                        data: 'group_id',
                        name: 'group_id',
                        orderable: false,
                        searchable: false,
                        width: '3%',
                        className: 'text-center',
                        render: function(data, type, row) {
                            // Locked either because it was already printed (non admin)
                            // or because its cut off still waits on an earlier one
                            var printedLock = row.is_printed && !isAdmin;
                            var cutoffLock = row.can_print === false;
                            var locked = printedLock || cutoffLock;
                            if (locked) {
                                // Row became locked - drop any stale selection for it
                                selectedIds.delete(data);
                            }
                            var title = cutoffLock
                                ? 'Cut Off ' + row.cutoff + ' terkunci - selesaikan print Cut Off ' + row.max_printable_cutoff + ' terlebih dahulu'
                                : 'Hanya admin yang dapat mencetak ulang';
                            selectionLabels[data] = (row.cct_code || '') + (row.cct_code_2 ? ' / ' + row.cct_code_2 : '')
                                + ' · ' + (row.conveyor || '-') + ' · ' + row.date + ' S' + row.shift + ' · CO' + row.cutoff;
                            var checkedAttr = selectedIds.has(data) ? ' checked' : '';
                            return '<input type="checkbox" class="row-check" value="' + data + '"' + checkedAttr + (locked ? ' disabled title="' + title + '"' : '') + '>';
                        }
                    },
                    { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false, width: '4%' },
                    {
                        data: 'type',
                        name: 'type', 
                        width: '14%',
                        render: function(data, type, row) {
                            var badges = {
                                CUTTING_TWIST: '<span class="badge bg-info">TWS</span>',
                                CUTTING_EJ: '<span class="badge bg-success">EJ</span>',
                                CUTTING_JAM: '<span class="badge bg-dark">JAM</span>',
                                CUTTING_MINICOAX: '<span class="badge bg-secondary">MCX</span>',
                                CUTTING_ANTENA_FEEDER: '<span class="badge bg-light text-dark border border-dark">ANT</span>',
                                CUTTING_BATTERY_CABLE: '<span class="badge bg-danger">BC</span>'
                            };
                            var badge = badges[data] || '<span class="badge bg-primary">CCT</span>';
                            // JAM = 1 kanban untuk 2 circuit, tampilkan kedua CCT code
                            var code = (row.cct_code || '') + (row.cct_code_2 ? ' / ' + row.cct_code_2 : '');
                            return badge + ' <span class="text-muted">' + code + '</span>';
                        }
                    },
                    { data: 'shikake_code', name: 'shikake_code', width: '7%' },
                    { data: 'conveyor', name: 'conveyor', width: '7%' },
                    { data: 'to_store', name: 'to_store', width: '9%' },
                    { data: 'family', name: 'family', width: '10%' },
                    { data: 'qty', name: 'qty', width: '4%', className: 'text-end' },
                    { 
                        data: 'issue_count', 
                        name: 'issue_count', 
                        width: '4%',
                        className: 'text-end',
                        orderable: false,
                        render: function(data, type, row) {
                            if (data > 0) {
                                return '<span class="badge bg-secondary fw-bold">' + data + '</span>';
                            } else {
                                return '<span class="badge bg-light text-dark border">0</span>';
                            }
                        }
                    },
                    { 
                        data: 'sequence', 
                        name: 'sequence', 
                        width: '4%',
                        className: 'text-center'
                    },
                    { 
                        data: 'barcodes', 
                        name: 'barcodes', 
                        width: '14%',
                        orderable: false,
                        render: function(data, type, row) {
                            if (data && data !== '-') {
                                var barcodes = data.split(', ');
                                return barcodes.map(function(b) {
                                    return '<code>' + b + '</code>';
                                }).join('<br>');
                            }
                            return '-';
                        }
                    },
                    {
                        data: 'date',
                        name: 'date',
                        width: '7%',
                        className: 'text-center text-nowrap',
                        orderable: false
                    },
                    {
                        data: 'shift',
                        name: 'shift', 
                        width: '4%', 
                        className: 'text-center',
                        render: function(data, type, row) {
                            var colorClass = (row.shift == 1) ? 'bg-primary' : 'bg-danger';
                            return '<span class="badge ' + colorClass + '">' + (row.shift || '-') + '/' + (row.cutoff || '-') + '</span>';
                        }
                    },
                    { 
                        data: 'print_status', 
                        name: 'print_status',
                        width: '4%',
                        className: 'text-center',
                        orderable: false,
                        render: function(data, type, row) {
                            if (row.is_printed) {
                                return '<span class="badge bg-success" title="Printed"><i class="fa-solid fa-print"></i></span>';
                            } else {
                                return '<span class="badge bg-warning" title="Waiting"><i class="fa-solid fa-clock"></i></span>';
                            }
                        }
                    },
                    { data: 'actions', name: 'actions', orderable: false, searchable: false, width: '12%' }
                ],
                ordering: false,
                pageLength: 10,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]]
            });

            // Area, Machine, and Shift are mandatory (Type may stay on "All", and
            // Shift defaults to 1). While one is missing the list is empty on
            // purpose, so name it instead of leaving the bare "No data available"
            // message - an empty list otherwise reads as "there is no kanban"
            // rather than "pick a filter".
            function missingFilters() {
                var missing = [];
                if (!$('#filter_area').val()) missing.push('Area');
                if (!$('#filter_machine').val()) missing.push('Machine');
                if (!$('#filter_shift').val()) missing.push('Shift');
                return missing;
            }

            function setTableMessage(html) {
                // DataTables renders sEmptyTable / sZeroRecords for an empty draw,
                // so swapping them beats writing into <tbody> - a server-side draw
                // would overwrite our own markup as soon as it responds.
                var settings = table.settings()[0];
                settings.oLanguage.sEmptyTable = html;
                settings.oLanguage.sZeroRecords = html;
            }

            function reloadTable(resetPaging) {
                var missing = missingFilters();

                if (missing.length) {
                    setTableMessage(
                        '<i class="fa-solid fa-filter me-1"></i> Pilih <strong>' +
                        missing.join('</strong>, <strong>') +
                        '</strong> terlebih dahulu untuk menampilkan data.'
                    );
                    table.clear().draw();
                    return;
                }

                setTableMessage('Tidak ada kanban untuk filter ini.');
                table.ajax.reload(null, resetPaging !== false);
            }

            // Ganti filter = daftar kanban lain, jadi centangan lama dibuang. Kalau
            // dibiarkan, kanban dari filter sebelumnya ikut tercetak / ikut ditandai
            // "Tandai Sudah Print" tanpa terlihat di layar.
            function clearSelection() {
                selectedIds.clear();
                updateSelectedCount();
            }

            // Area + type together drive the machine list - either change reloads
            // the options and drops any stale machine selection
            $('#filter_area, #filter_type').on('change', function() {
                clearSelection();
                $('#filter_machine').val('').trigger('change.select2');
                loadMachinesForArea($('#filter_area').val(), $('#filter_type').val());
                saveFilters();
                reloadTable();
            });

            // Auto-reload on the remaining filter changes
            $('#filter_machine, #filter_shift, #filter_cutoff, #filter_print_status').on('change', function() {
                clearSelection();
                saveFilters();
                reloadTable();
            });

            // Auto-reload when date changes
            $('#filter_date').on('apply.daterangepicker', function() {
                clearSelection();
                saveFilters();
                reloadTable();
            });

            $('#btn-reset').click(function() {
                // Clear saved filters from localStorage
                clearFilters();
                // Clear bulk-print selection
                selectedIds.clear();
                updateSelectedCount();
                // Reset all filters
                $('#filter_area').val('').trigger('change');
                $('#filter_type').val('all').trigger('change');
                $('#filter_shift').val('1').trigger('change');
                $('#filter_cutoff').val([]).trigger('change');
                $('#filter_print_status').val('not_printed').trigger('change');
                $('#filter_machine').val('').trigger('change');
                $('#filter_date').data('daterangepicker').setStartDate(moment());
                $('#filter_date').data('daterangepicker').setEndDate(moment());
                // Clear table (and say which filter is missing)
                reloadTable();
            });

            // Load machine options for the selected area, narrowed by type when a
            // specific type is chosen. Area is required; "All Type" simply means
            // every machine of that area that has cutting data.
            function loadMachinesForArea(areaId, machineType, opts) {
                opts = opts || {};
                var machineSelect = $('#filter_machine');

                if (!areaId) {
                    machineSelect.empty().append('<option value="">- Choose Area First -</option>');
                    machineSelect.trigger('change.select2');
                    reloadTable();
                    return;
                }

                machineSelect.empty().append('<option value="">- Choose Machine -</option>');

                $.ajax({
                    url: "{{ route('schedule.ekanban-circuit.machines-by-conveyor') }}",
                    type: 'GET',
                    data: { area_id: areaId, type: machineType },
                    success: function(machines) {
                        $.each(machines, function(index, machine) {
                            machineSelect.append('<option value="' + machine.machine + '">' + machine.name + '</option>');
                        });

                        // Restore previously selected machine and auto-load data
                        if (opts.selected && machineSelect.find('option[value="' + opts.selected + '"]').length) {
                            machineSelect.val(opts.selected).trigger('change.select2');
                            if (opts.autoReload) {
                                reloadTable();
                            }
                        } else {
                            machineSelect.trigger('change.select2');
                        }
                    },
                    error: function() {
                        console.error('Failed to load machines');
                    }
                });
            }

            // Load machines for the restored (or empty) area + type when the page loads
            loadMachinesForArea($('#filter_area').val(), $('#filter_type').val(), {
                selected: savedFilters && savedFilters.machine,
                autoReload: true
            });

            $('#btn-refresh').click(function() {
                // Always reload table data
                reloadTable(false);

                // Also refresh printer list if QZ is connected
                if (qz.websocket.isActive()) {
                    qz.printers.find().then(function(printers) {
                        var $select = $('#printer-select');
                        $select.empty();
                        $select.append('<option>- Choose Printer -</option>');
                        printers.forEach(function(printer) {
                            $select.append('<option value="' + printer + '">' + printer + '</option>');
                        });
                        Swal.fire({
                            icon: 'success',
                            title: 'Printer List Refreshed',
                            text: 'Found ' + printers.length + ' printer(s)',
                            timer: 1500,
                            showConfirmButton: false
                        });
                    }).catch(function(err) {
                        Swal.fire('Error', 'Failed to refresh printer list: ' + err, 'error');
                    });
                } else {
                    Swal.fire('Warning', 'Please connect to QZ Tray first', 'warning');
                }
            });

            // Print button handler
            // Kosongkan isi preview saat modal ditutup supaya tiket preview (yang juga
            // memakai id print_stack_ajax) tidak tertinggal di halaman.
            $('#previewModal').on('hidden.bs.modal', function () {
                $('#previewContent').empty();
            });

            $(document).on('click', '.btn-preview', function() {
                var groupId = $(this).data('group-id');
                
                // Show modal with loading indicator
                $('#previewModal').modal('show');
                $('#previewContent').html('<div class="text-center"><i class="fa-solid fa-spinner ti-spin" style="font-size: 3rem;"></i><p>Loading preview...</p></div>');
                
                // Fetch preview HTML
                $.ajax({
                    url: "{{ route('schedule.ekanban-circuit.print-preview') }}",
                    type: 'GET',
                    data: { ids: groupId },
                    success: function(response) {
                        $('#previewContent').html(response);
                    },
                    error: function(xhr, status, error) {
                        $('#previewContent').html('<div class="alert alert-danger">Failed to load preview: ' + error + '</div>');
                    }
                });
            });

            $(document).on('click', '.btn-print', function() {
                var groupId = $(this).data('group-id');
                PrintSelectionGuard.selamaPrint(() => printCircuit(groupId));
            });

            // Re-sync the "check all" checkbox whenever the table redraws (page change,
            // filter, reload). Row checkboxes themselves already re-apply their checked
            // state from `selectedIds` inside the column render() function, so the
            // underlying selection survives the redraw - only the header toggle needs updating.
            table.on('draw', function() {
                syncCheckAllState();
                updateSelectedCount();
            });

            // Header "check all" toggles all selectable row checkboxes on the current page
            $(document).on('change', '#check-all', function() {
                var isChecked = $(this).is(':checked');
                $('#circuit-table tbody .row-check:not(:disabled)').each(function() {
                    $(this).prop('checked', isChecked);
                    var val = $(this).val();
                    if (isChecked) {
                        selectedIds.add(val);
                    } else {
                        selectedIds.delete(val);
                    }
                });
                updateSelectedCount();
            });

            // Individual row checkbox
            $(document).on('change', '.row-check', function() {
                var val = $(this).val();
                if ($(this).is(':checked')) {
                    selectedIds.add(val);
                } else {
                    selectedIds.delete(val);
                }
                syncCheckAllState();
                updateSelectedCount();
            });

            function syncCheckAllState() {
                var total = $('#circuit-table tbody .row-check:not(:disabled)').length;
                var checked = $('#circuit-table tbody .row-check:checked').length;
                $('#check-all').prop('checked', total > 0 && total === checked);
            }

            function updateSelectedCount() {
                $('#selected-count').text(selectedIds.size);
                $('#btn-print-selected').toggleClass('d-none', selectedIds.size === 0);
                $('#mark-selected-count').text(selectedIds.size);
                $('#btn-mark-selected').toggleClass('d-none', selectedIds.size === 0);
            }

            // Bulk print of all checked rows (reads from selectedIds, not the DOM, so a
            // redraw between selecting rows and clicking this button can't drop any of them)
            $('#btn-print-selected').click(async function() {
                var ids = Array.from(selectedIds);
                if (!ids.length) return;
                // Centangan dari halaman lain ikut terbawa - tanyakan dulu, jangan
                // dicetak diam-diam bersama yang tampil.
                ids = await PrintSelectionGuard.confirmScope(ids, visibleGroupIds(), {
                    action: 'Print',
                    labels: selectionLabels
                });
                if (!ids || !ids.length) return;
                PrintSelectionGuard.selamaPrint(() => printCircuit(ids.join(',')));
            });
        });

        // QZ Tray button handlers
        $('#btn-connect').click(function() {
            QZPrint.connect().then(function() {
            }).catch(function(err) {
                console.error('Connection failed:', err);
                Swal.fire('Error!', 'Failed to connect to QZ Tray: ' + err.toString(), 'error');
            });
        });

        $('#btn-disconnect').click(function() {
            QZPrint.disconnect();
        });

        async function printCircuit(ids) {
            if (!QZPrint.isConnected) {
                Swal.fire('Error!', 'QZ Tray is not connected. Please connect first.', 'error');
                return;
            }

            var selectedPrinter = $('#printer-select').val();
            if (!selectedPrinter) {
                Swal.fire('Error!', 'Please select a printer first.', 'warning');
                return;
            }

            // Overlay loading yang memblokir interaksi selama tiket disiapkan dan (mode
            // gabungan) dikirim. Di mode per kanban, KanbanBulkPrint.run menggantinya
            // dengan modal progress; semua jalur error di bawah memanggil Swal.fire lagi.
            const tampilkanProses = () => Swal.fire({
                title: 'Memproses Print...',
                html: 'Menyiapkan data...',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => Swal.showLoading()
            });
            tampilkanProses();
            const setPrintProgress = function (msg) {
                const el = Swal.getHtmlContainer();
                if (el) el.textContent = msg;
            };

            const idList = String(ids).split(',').map(s => s.trim()).filter(Boolean);
            let holder = null;
            let plan;
            let sentToPrinter = false;
            // Izin cetak dilepas lagi bila print batal sebelum ada tiket yang dikirim.
            let izin = false;
            let siapKirim = false;
            const printUrl = "{{ route('schedule.ekanban-circuit.print') }}";
            const csrf = '{{ csrf_token() }}';
            try {
                // Step 0: Authorization pre-check (must happen before any physical printing)
                setPrintProgress('Memeriksa izin cetak...');
                const authData = await PrintSelectionGuard.mintaIzin(printUrl, csrf, ids, tampilkanProses);
                if (authData.dibatalkan) return;
                if (!authData.ok) {
                    if (authData.muat_ulang) {
                        selectedIds.clear();
                        await reloadTableAsync();
                    }
                    Swal.fire('Error!', authData.message || 'Anda tidak diizinkan mencetak ulang kanban ini.', 'error');
                    return;
                }

                izin = true;

                // Step 1: ambil HTML tiket (tidak mengubah data). POST: daftar id batch besar melebihi
                // batas panjang URL Apache (±500 kanban).
                setPrintProgress('Mengambil data kanban...');
                const previewResponse = await fetch("{{ route('schedule.ekanban-circuit.print-preview') }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ ids: ids })
                });
                
                if (!previewResponse.ok) {
                    Swal.fire('Error!', 'Failed to get print data (HTTP ' + previewResponse.status + ')', 'error');
                    return;
                }

                const html = await previewResponse.text();

                if (!html || html.trim() === '') {
                    Swal.fire('Error!', 'No print data returned', 'error');
                    return;
                }

                // Parse HTML and install styles
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, 'text/html');
                
                doc.querySelectorAll('style').forEach(styleEl => {
                    const css = (styleEl.textContent || '').trim();
                    if (!css) return;
                    
                    // Create simple hash signature without btoa
                    let sig = 0;
                    for (let i = 0; i < css.length; i++) {
                        sig = ((sig << 5) - sig) + css.charCodeAt(i);
                        sig = sig & sig;
                    }
                    sig = Math.abs(sig).toString(16);
                    
                    if (document.head.querySelector('style[data-print-style="' + sig + '"]')) return;
                    
                    const s = document.createElement('style');
                    s.type = 'text/css';
                    s.setAttribute('data-print-style', sig);
                    s.textContent = css;
                    document.head.appendChild(s);
                });

                const stack = doc.querySelector('#print_stack_ajax');
                if (!stack) {
                    Swal.fire('Error!', 'Invalid print payload', 'error');
                    return;
                }

                // Inject into page (use offscreen positioning instead of height:0/overflow:hidden
                // so flex/table layouts compute correctly for html2canvas)
                holder = document.getElementById('print_area_ajax_holder');
                if (!holder) {
                    holder = document.createElement('div');
                    holder.id = 'print_area_ajax_holder';
                    holder.style.position = 'fixed';
                    holder.style.left = '-9999px';
                    holder.style.top = '0';
                    holder.style.visibility = 'hidden';
                    holder.style.overflow = 'visible';
                    document.body.appendChild(holder);
                }
                holder.innerHTML = '';
                holder.appendChild(stack);

                // Muat SEMUA gambar tiket (QR, barcode, drawing) ke data URI sebelum capture.
                // Dulu gambar yang gagal dimuat dilewati diam-diam (onerror = lanjut) dan
                // html2canvas mengunduh ulang tiap gambar saat capture, jadi QR kadang hilang
                // dari hasil cetak walau tampil di layar. Sekarang tiap gambar dicoba sampai
                // 3 kali, dan kalau tetap gagal print DIBATALKAN - tiket tanpa kode tidak
                // boleh sampai tercetak dan tertandai "printed".
                setPrintProgress('Memuat gambar QR/barcode...');
                await inlineTicketImages(stack);
                // Allow browser to complete layout before capture
                await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));

                if (!printPerKanban()) {
                    // Mode gabungan (default): semua tiket SATU job QZ - satu popup Allow
                    // walau sertifikat QZ belum terpasang di PC ini - lalu status semua
                    // kanban disimpan sekaligus sesudah job terkirim.
                    const tickets = Array.from(stack.querySelectorAll('.ticket'));
                    const ticketCount = tickets.length;
                    console.log('printCircuit: sending ' + ticketCount + ' ticket(s) to printer for ids=' + ids);
                    setPrintProgress('Mengirim ' + ticketCount + ' tiket ke printer...');
                    const jobs = await buildTicketJobs(tickets);
                    sentToPrinter = true;
                    await sendJobs(selectedPrinter, jobs);
                    holder.innerHTML = '';

                    // Tiket SUDAH keluar dari printer di titik ini, jadi kegagalan simpan
                    // status tidak boleh ditelan diam-diam.
                    setPrintProgress('Menyimpan status print...');
                    const markResult = await saveStatusPrint(ids);

                    // Popup baru muncul SESUDAH tabel selesai dimuat ulang, jadi yang
                    // dilihat operator di layar sudah status terbaru dari database.
                    selectedIds.clear();
                    setPrintProgress('Memuat ulang daftar kanban...');
                    await reloadTableAsync();

                    if (markResult.ok) {
                        Swal.fire('Success!', 'Print completed successfully! (' + ticketCount + ' tiket terkirim ke printer)', 'success');
                    } else {
                        await warnStatusPrintNotSaved(ids, ticketCount, markResult.message);
                    }
                    return;
                }

                // Tiket dikelompokkan per kanban (data-group-id di template tiket).
                // Tiket tanpa kanban yang jelas = statusnya tidak bisa disimpan ke
                // kanban yang benar, jadi print dibatalkan sebelum ada yang dicetak.
                plan = KanbanBulkPrint.groupTickets(stack, idList);
                if (plan.unassigned > 0) {
                    throw new Error(plan.unassigned + ' tiket tidak punya penanda kanban (template tiket lama di server? jalankan php artisan view:clear).');
                }
                if (!plan.groups.length) {
                    throw new Error('Tidak ada tiket untuk kanban yang dipilih.');
                }
                siapKirim = true;
            } catch (err) {
                console.error('Print error:', err);
                if (holder) holder.innerHTML = '';
                if (sentToPrinter) {
                    // Mode gabungan, gagal SESUDAH data dikirim ke printer: sebagian/semua
                    // tiket mungkin sudah keluar, tetapi statusnya belum disimpan. Centangan
                    // dihapus: operator mencentang ulang HANYA kanban yang tiketnya keluar.
                    selectedIds.clear();
                    await reloadTableAsync();
                    Swal.fire({
                        icon: 'warning',
                        title: 'Print Terputus',
                        html: 'Error saat mengirim ke printer: ' + $('<div>').text(err.toString()).html() + '<br><br>'
                            + 'Sebagian tiket <strong>mungkin sudah tercetak</strong>. Cek kertas yang keluar: '
                            + 'kanban yang tiketnya sudah ada, centang lalu klik <strong>Tandai Sudah Print</strong>; '
                            + 'sisanya print ulang.'
                    });
                } else {
                    Swal.fire('Error!', 'Print gagal - <strong>belum ada tiket yang dicetak</strong>, aman untuk print ulang.<br><br>'
                        + '<small>' + $('<div>').text(err.toString()).html() + '</small>', 'error');
                }
                return;
            } finally {
                if (izin && !sentToPrinter && !siapKirim) PrintSelectionGuard.lepasIzin(printUrl, csrf, ids);
            }

            // Kirim PER KANBAN: tiap kanban satu job QZ, lalu status printed kanban itu
            // langsung disimpan. Kalau print terputus di tengah, kanban yang sudah
            // keluar tetap tercatat printed; sisanya dilaporkan di akhir.
            console.log('printCircuit: ' + plan.groups.length + ' kanban, ids=' + ids);
            const result = await KanbanBulkPrint.run({
                groups: plan.groups,
                missing: plan.missing,
                labels: selectionLabels,
                buildJobs: buildTicketJobs,
                send: jobs => sendJobs(selectedPrinter, jobs),
                saveStatus: groupId => saveStatusPrint(groupId)
            });
            holder.innerHTML = '';

            // Centangan yang tersisa hanya kanban yang PASTI belum tercetak (tidak
            // diproses / gagal disiapkan) - bisa langsung diprint ulang. Kanban yang
            // terputus di printer tidak ikut: operator cek kertasnya dulu.
            const S = KanbanBulkPrint.STATUS;
            selectedIds.clear();
            result.items.forEach(function (it) {
                if (it.status === S.SKIPPED || it.status === S.RENDER_FAILED) selectedIds.add(it.id);
            });
            if (selectedIds.size) PrintSelectionGuard.lepasIzin(printUrl, csrf, Array.from(selectedIds).join(','));
            // Laporan muncul SESUDAH tabel dimuat ulang, jadi yang terlihat di layar
            // sudah status terbaru dari database.
            await reloadTableAsync();

            await KanbanBulkPrint.showReport(result, {
                retrySave: groupId => saveStatusPrint(groupId),
                afterRetry: reloadTableAsync
            });
        }

        // Ganti src tiap <img> tiket dengan data URI (diunduh sekali, dengan retry), lalu
        // tunggu sampai benar-benar ter-decode. Melempar Error bila ada gambar yang gagal.
        async function inlineTicketImages(stack) {
            const imgs = Array.from(stack.querySelectorAll('img'));
            const cache = new Map();

            async function toDataUri(url) {
                if (url.startsWith('data:')) return url;
                if (cache.has(url)) return cache.get(url);
                const job = (async () => {
                    let lastErr = null;
                    for (let attempt = 1; attempt <= 3; attempt++) {
                        try {
                            // 'reload' pada percobaan ulang: respons rusak di cache browser tidak dipakai lagi
                            const res = await fetch(url, { cache: attempt === 1 ? 'default' : 'reload' });
                            if (!res.ok) throw new Error('HTTP ' + res.status);
                            const blob = await res.blob();
                            if (!blob.size) throw new Error('file kosong');
                            return await new Promise((resolve, reject) => {
                                const reader = new FileReader();
                                reader.onload = () => resolve(reader.result);
                                reader.onerror = () => reject(new Error('gagal dibaca'));
                                reader.readAsDataURL(blob);
                            });
                        } catch (e) {
                            lastErr = e;
                            await new Promise(r => setTimeout(r, 300 * attempt));
                        }
                    }
                    throw lastErr || new Error('gagal dimuat');
                })();
                cache.set(url, job);
                return job;
            }

            const failed = [];
            await Promise.all(imgs.map(async (img) => {
                const label = img.alt || 'gambar';
                try {
                    const src = img.currentSrc || img.src;
                    const dataUri = await toDataUri(src);
                    await new Promise((resolve, reject) => {
                        img.onload = resolve;
                        img.onerror = () => reject(new Error('gagal ditampilkan'));
                        // QR kanban sudah dikirim server sebagai data URI. Mengisi ulang src
                        // yang sama belum tentu memicu onload lagi (print bisa menggantung),
                        // jadi gambar seperti itu cukup ditunggu sampai selesai dimuat.
                        if (src !== dataUri) {
                            img.src = dataUri;
                        } else if (img.complete) {
                            if (img.naturalWidth) resolve(); else reject(new Error('gagal ditampilkan'));
                        }
                    });
                    if (!img.naturalWidth) throw new Error('gambar kosong');
                } catch (e) {
                    failed.push(label + ' (' + (e && e.message ? e.message : e) + ')');
                }
            }));

            if (failed.length) {
                const uniq = Array.from(new Set(failed));
                throw new Error(
                    failed.length + ' gambar QR/barcode gagal dimuat: ' + uniq.slice(0, 5).join(', ') +
                    '. Print dibatalkan supaya kanban tidak tercetak tanpa kode. Periksa koneksi ke server lalu coba lagi.'
                );
            }
        }

        // Constants from working code
        const TARGET_DOTS = 576;
        const RASTER_SCALE_MODE = 0x00;
        const SCALE_W = (RASTER_SCALE_MODE & 0x01) ? 2 : 1;
        const SCALE_H = (RASTER_SCALE_MODE & 0x02) ? 2 : 1;
        const BASE_DOTS = Math.floor((TARGET_DOTS / SCALE_W) / 8) * 8;
        // Tinggi maksimum data satu perintah GS v 0. JANGAN dinaikkan lagi ke 256.
        // Satu band 256 baris = 72 byte x 256 = 18.432 byte, melebihi image buffer
        // printer. Firmware ESC/POS yang kehabisan buffer MENGABAIKAN perintahnya
        // lalu memperlakukan sisa byte gambar sebagai data teks biasa - itulah
        // karakter acak berlembar-lembar yang keluar di antara tiket yang normal.
        // 256 juga memaksa yH=1 (0x0100), dan sebagian firmware klon hanya membaca
        // yL sehingga panjang band salah dibaca. 64 baris = 4.608 byte, aman.
        const SLICE_ROWS = 64;
        const THRESHOLD = 190;
        const BLANK_AFTER_PAGE_DOTS = 20;
        const CUT_OFFSET_DOTS = 184; // ~23mm feed to pass cutter blade position
        // Tinggi raster kosong "tumbal" di awal tiap tiket - lihat buildTicketJobs.
        // Naikkan kalau strip pertama tiket masih ada yang hilang.
        const WARMUP_DOTS = 16;
        // Bantalan byte 0x00 di depan tiap perintah raster. Kalau ada byte yang
        // hilang di perjalanan (kabel/hub/derau), printer terlanjur menelan
        // sejumlah byte sesudahnya untuk menggenapi payload yang kurang. Kalau
        // yang tertelan bantalan ini, header perintah berikutnya selamat dan
        // aliran pulih sendiri - rusaknya tinggal satu strip tipis, bukan satu
        // band penuh yang tercetak jadi karakter acak. Asumsinya printer
        // mengabaikan 0x00 (didukung foto: data raster yang tercetak sebagai teks
        // keluar jarang-jarang, byte putihnya tidak memunculkan apa pun) sehingga
        // bantalan ini tidak memakan kertas. Kalau ternyata dicetak sebagai spasi
        // dan kertas jadi boros, set ke 0.
        const GUARD_NULS = 256;
        const GUARD_HEX = '00'.repeat(GUARD_NULS);
        const guarded = (hex) => GUARD_NULS > 0 ? GUARD_HEX + hex : hex;

        // Tombol "Tandai Sudah Print": ubah status kanban yang dicentang menjadi printed
        // TANPA mencetak. Untuk tiket yang sudah keluar dari printer tetapi statusnya
        // gagal tersimpan otomatis. Kanban yang sudah printed tidak disentuh.
        $(document).on('click', '#btn-mark-selected', async function() {
            // Tandai tanpa cetak paling berbahaya bila ada centangan yang tidak
            // terlihat: kanban itu jadi "printed" padahal kertasnya tidak pernah ada.
            const ids = await PrintSelectionGuard.confirmScope(Array.from(selectedIds), visibleGroupIds(), {
                action: 'Tandai',
                labels: selectionLabels
            });
            if (!ids || !ids.length) return;

            const confirm = await Swal.fire({
                icon: 'question',
                title: 'Tandai Sudah Print?',
                html: '<strong>' + ids.length + '</strong> kanban yang dicentang akan ditandai '
                    + '<strong>sudah print</strong> tanpa dicetak.<br><br>'
                    + '<span class="text-danger">Gunakan hanya bila tiketnya BENAR-BENAR sudah tercetak '
                    + 'tetapi statusnya masih belum print.</span>',
                showCancelButton: true,
                confirmButtonText: 'Ya, Tandai Sudah Print',
                cancelButtonText: 'Batal',
                focusCancel: true
            });
            if (!confirm.isConfirmed) return;

            Swal.fire({
                title: 'Menyimpan status print...',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: () => Swal.showLoading()
            });

            const result = await saveStatusPrint(ids.join(','), true);
            if (result.ok) {
                selectedIds.clear();
            }
            await reloadTableAsync();

            if (result.ok) {
                Swal.fire('Success!', ids.length + ' kanban sudah tersimpan sebagai printed.', 'success');
            } else {
                Swal.fire('Error!', 'Status print gagal disimpan: ' + (result.message || ''), 'error');
            }
        });

        // table.ajax.reload versi Promise - selesai sesudah data baru tergambar (atau
        // gagal dimuat; batas 15 detik supaya popup tidak tertahan selamanya).
        function reloadTableAsync() {
            return new Promise(function (resolve) {
                if (typeof table === 'undefined') return resolve();
                var done = false;
                var finish = function () { if (!done) { done = true; resolve(); } };
                table.one('xhr.dt', function () { setTimeout(finish, 0); });
                setTimeout(finish, 15000);
                table.ajax.reload(null, false);
            });
        }

        // Simpan status "printed" sesudah tiket tercetak. Dicoba sampai 3 kali (jaringan
        // pabrik kadang putus sesaat); respons non-JSON (sesi habis / error server)
        // dianggap gagal, bukan dilewati.
        async function saveStatusPrint(ids, manual) {
            let lastMessage = 'Tidak diketahui';
            for (let attempt = 1; attempt <= 3; attempt++) {
                try {
                    const res = await fetch("{{ route('schedule.ekanban-circuit.print') }}", {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        },
                        body: JSON.stringify({ ids: ids, mark_only: true, manual: !!manual })
                    });
                    let data = null;
                    try { data = await res.json(); } catch (e) { data = null; }
                    // Sukses hanya bila server sudah membaca ulang database dan
                    // tidak ada lagi kanban grup ini yang tersimpan belum print.
                    if (res.ok && data && data.ok && data.verify
                        && data.verify.rows > 0 && data.verify.unprinted_rows === 0) {
                        return { ok: true, verify: data.verify };
                    }
                    lastMessage = (data && data.message)
                        ? data.message
                        : (res.status === 419 ? 'Sesi login berakhir (HTTP 419)' : 'HTTP ' + res.status);
                    // Kanban memang tidak ada / sesi habis - mengulang tidak akan menolong
                    if (res.status === 404 || res.status === 419 || res.status === 401) break;
                } catch (err) {
                    lastMessage = err.toString();
                }
                console.warn('saveStatusPrint attempt ' + attempt + ' failed:', lastMessage);
                await new Promise(r => setTimeout(r, 1000 * attempt));
            }
            console.error('Failed to update print status for ids=' + ids + ':', lastMessage);
            return { ok: false, message: lastMessage };
        }

        // Tiket sudah tercetak tapi statusnya gagal disimpan (mode gabungan): beri tahu
        // operator dengan jelas dan sediakan tombol simpan ulang - TANPA mencetak ulang.
        async function warnStatusPrintNotSaved(ids, ticketCount, message) {
            while (true) {
                const choice = await Swal.fire({
                    icon: 'warning',
                    title: 'Status Print Belum Tersimpan',
                    html: ticketCount + ' tiket sudah terkirim ke printer, tetapi status '
                        + '<strong>printed</strong> GAGAL disimpan ke server.<br>'
                        + '<small class="text-muted">' + $('<div>').text(message || '').html() + '</small><br><br>'
                        + 'Klik <strong>Simpan Ulang Status</strong> (kertas tidak dicetak ulang). '
                        + 'Jangan print ulang kanban ini.',
                    showCancelButton: true,
                    confirmButtonText: 'Simpan Ulang Status',
                    cancelButtonText: 'Tutup',
                    allowOutsideClick: false,
                    allowEscapeKey: false
                });
                if (!choice.isConfirmed) return;

                Swal.fire({
                    title: 'Menyimpan status print...',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    showConfirmButton: false,
                    didOpen: () => Swal.showLoading()
                });
                const retry = await saveStatusPrint(ids);
                await reloadTableAsync();
                if (retry.ok) {
                    Swal.fire('Success!', 'Status print tersimpan (' + ticketCount + ' tiket).', 'success');
                    return;
                }
                message = retry.message;
            }
        }

        // Data raw printer untuk tiket-tiket yang diberikan: SATU kanban (mode per
        // kanban) atau semua tiket bulk print (mode gabungan); hasilnya dikirim sebagai
        // satu job QZ. Tiket diambil dari stack yang BARU diambil untuk print ini,
        // bukan lewat selector global '#print_stack_ajax': modal preview (ikon mata) juga
        // memuat <div id="print_stack_ajax"> - tiketnya ikut terambil, terbaca 0x0
        // karena modalnya tersembunyi, lalu print gagal "canvas 0x0" (atau tercetak
        // dobel bila modal masih terbuka).
        //
        // QZ tanpa sertifikat terpercaya memunculkan popup Allow untuk TIAP job, jadi
        // mode per kanban hanya dinyalakan di PC yang sudah dipasang sertifikat
        // (override.crt dari installer .bat, lihat QzTrayController::installer).
        async function buildTicketJobs(tickets) {
            if (!tickets.length) {
                throw new Error('No tickets found');
            }

            const jobs = [{ type: 'raw', format: 'command', flavor: 'hex', data: '1B40' }]; // ESC @ init

            for (const t of tickets) {
                const rawCvs = await renderTicketToCanvas(t);
                const cvs = trimCanvasWhitespace(rawCvs);
                const { slices, bpr } = canvasToEscposSlices(cvs);

                // Perintah raster PERTAMA tiap tiket (sesudah ESC @ di awal job,
                // sesudah potong di antar-tiket) SESEKALI gagal diparse printer:
                // perintahnya terlewat lalu datanya tercetak sebagai teks - itulah
                // karakter acak, dan itu sebabnya strip awal tiket hilang. Kirim
                // satu raster KOSONG sebagai tumbal lebih dulu: isinya 0x00 semua,
                // jadi kalau gagal pun tidak mencetak apa pun, dan kalau berhasil
                // cuma keluar WARMUP_DOTS dot kertas kosong.
                if (WARMUP_DOTS > 0) {
                    jobs.push({ type: 'raw', format: 'command', flavor: 'hex', data: guarded(makeBlankRasterHex(bpr, WARMUP_DOTS)) });
                }

                for (const hex of slices) {
                    jobs.push({ type: 'raw', format: 'command', flavor: 'hex', data: guarded(hex) });
                }

                // Blank after page
                if (BLANK_AFTER_PAGE_DOTS > 0) {
                    jobs.push({ type: 'raw', format: 'command', flavor: 'hex', data: guarded(makeBlankRasterHex(bpr, BLANK_AFTER_PAGE_DOTS)) });
                }

                // Feed before cut
                if (CUT_OFFSET_DOTS > 0) {
                    jobs.push({ type: 'raw', format: 'command', flavor: 'hex', data: feedDotsHex(CUT_OFFSET_DOTS) });
                }

                // Cut
                jobs.push({ type: 'raw', format: 'command', flavor: 'hex', data: '1D5600' });
            }

            return jobs;
        }

        // Kirim satu job ke printer. Selesai = data diterima QZ/spooler printer.
        async function sendJobs(printer, jobs) {
            const cfg = qz.configs.create(printer);
            await qz.print(cfg, jobs);
        }

        // Barcode 1D HARUS tercetak seukuran PNG-nya (1 piksel = 1 dot). Kalau CSS
        // tiket memperkecilnya, bar menyatu saat di-threshold hitam-putih dan hasil
        // cetak gagal discan - tanpa error apa pun. Ini pernah terjadi karena view
        // Blade lama masih ter-cache di server sementara gambarnya sudah Code 39,
        // jadi lebih baik print DIBATALKAN dengan pesan jelas daripada mencetak
        // ratusan tiket yang tidak bisa discan.
        function assertBarcodesNotScaled(ticket) {
            for (const img of ticket.querySelectorAll('img[alt^="Barcode"]')) {
                if (!img.naturalWidth) continue; // gambar belum termuat, tidak bisa dicek
                if (img.width !== img.naturalWidth || img.height !== img.naturalHeight) {
                    throw new Error(
                        'Barcode diperkecil (' + img.naturalWidth + 'x' + img.naturalHeight +
                        ' jadi ' + img.width + 'x' + img.height + '), hasil cetak tidak akan bisa discan. ' +
                        'Jalankan "php artisan view:clear" di server lalu refresh halaman ini.'
                    );
                }
            }
        }

        async function renderTicketToCanvas(ticket) {
            const isLandscape = ticket.dataset.orientation === 'landscape';
            assertBarcodesNotScaled(ticket);

            // Save original inline styles
            const saved = {
                w: ticket.style.width,
                h: ticket.style.height,
                b: ticket.style.boxSizing,
                mw: ticket.style.maxWidth,
                ov: ticket.style.overflow
            };

            ticket.style.boxSizing = 'border-box';

            if (isLandscape) {
                // Landscape: wrapper already at 576px via CSS, ensure it's set
                // After rotation: 576px height -> 576 dots width = 1:1 no scaling
                ticket.style.height = BASE_DOTS + 'px';
                ticket.style.maxWidth = 'none';
                ticket.style.overflow = 'visible';
            } else {
                ticket.style.width = BASE_DOTS + 'px';
            }

            const restore = makeVisibleForCapture(ticket, isLandscape);
            let canvas;
            try {
                canvas = await captureTicketCanvas(ticket);
            } finally {
                // finally: gaya tiket selalu dikembalikan walau capture gagal
                restore();

                // Restore all saved inline styles
                ticket.style.width = saved.w;
                ticket.style.height = saved.h;
                ticket.style.boxSizing = saved.b;
                ticket.style.maxWidth = saved.mw;
                ticket.style.overflow = saved.ov;
            }

            let finalCanvas, dstW, dstH, srcW, srcH;

            if (isLandscape) {
                // For landscape: rotate 90° CW so height becomes print-head width
                finalCanvas = rotateCanvas90CW(canvas);
                
                // After rotation: original height -> new width, original width -> new height
                // Scale so that new width (original height) = BASE_DOTS (paper width)
                srcW = finalCanvas.width;  // This was original height
                srcH = finalCanvas.height; // This was original width (can be long)
                
                dstW = BASE_DOTS;
                dstW -= (dstW % 8);
                const scale = dstW / srcW;
                dstH = Math.floor(srcH * scale);
            } else {
                finalCanvas = canvas;
                srcW = finalCanvas.width;
                srcH = finalCanvas.height;
                dstW = Math.min(BASE_DOTS, srcW);
                dstW -= (dstW % 8);
                dstH = Math.floor(srcH * (dstW / srcW));
            }

            if (dstW !== srcW || dstH !== srcH) {
                const out = document.createElement('canvas');
                out.width = dstW;
                out.height = dstH;
                const ctx = out.getContext('2d');
                // Smoothing HARUS off: interpolasi membuat bar barcode tipis jadi
                // abu-abu kabur dan hancur saat di-threshold hitam-putih untuk thermal.
                ctx.imageSmoothingEnabled = false;
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, dstW, dstH);
                ctx.drawImage(finalCanvas, 0, 0, dstW, dstH);
                return out;
            }
            return finalCanvas;
        }

        // Ukuran tiket yang sebenarnya. Di sebagian browser/PC, tiket yang diletakkan di
        // luar layar bisa terbaca 0x0 lewat getBoundingClientRect padahal isinya ada,
        // lalu html2canvas menghasilkan canvas 0x0 ("Cannot rotate empty canvas"). Ambil
        // nilai terbesar dari beberapa sumber ukur, dan kalau tiketnya sendiri terbaca 0
        // jumlahkan lebar anak-anaknya (gambar drawing + tabel + strip punch).
        function measureTicket(ticket) {
            const r = ticket.getBoundingClientRect();
            let w = Math.ceil(Math.max(r.width, ticket.offsetWidth, ticket.scrollWidth));
            let h = Math.ceil(Math.max(r.height, ticket.offsetHeight, ticket.scrollHeight));
            if (w < 2) {
                w = Math.ceil(Array.from(ticket.children).reduce(function (sum, c) {
                    return sum + Math.max(c.getBoundingClientRect().width, c.offsetWidth, c.scrollWidth);
                }, 0));
            }
            return { w: w, h: h };
        }

        // Capture satu tiket ke canvas dengan skala 1:1 (lihat catatan di bawah).
        // Kalau hasilnya 0x0, tunggu layout lalu ulangi SEKALI dengan lebar/tinggi
        // eksplisit. Kalau masih gagal, lempar error yang menyebut tiket & ukuran yang
        // terbaca supaya penyebabnya bisa dilacak, bukan sekadar "empty canvas".
        async function captureTicketCanvas(ticket) {
            // JANGAN naikkan ke 2. Dengan scale 1, canvas hasil rotate lebarnya
            // persis BASE_DOTS (576) sehingga dstW === srcW dan canvas dikembalikan
            // APA ADANYA - nol resampling, piksel 1:1 ke dot printer. Dengan scale 2
            // canvas harus diperkecil 0.5x: bar barcode Code 39 ikut di-blur oleh
            // interpolasi, lalu melebar/menyatu saat di-threshold hitam-putih
            // sehingga barcode mesin tercetak "tebal" dan sulit discan.
            const base = { scale: 1, backgroundColor: '#fff', useCORS: true };

            let canvas = await html2canvas(ticket, base);
            if (canvas.width > 0 && canvas.height > 0) return canvas;

            console.warn('captureTicketCanvas: hasil 0x0, mengulang dengan ukuran eksplisit', measureTicket(ticket));
            await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));
            await new Promise(r => setTimeout(r, 150));

            const size = measureTicket(ticket);
            if (size.w >= 2 && size.h >= 2) {
                ticket.style.width = size.w + 'px';
                canvas = await html2canvas(ticket, Object.assign({}, base, {
                    width: size.w,
                    height: size.h,
                    windowWidth: Math.max(window.innerWidth, size.w),
                    windowHeight: Math.max(window.innerHeight, size.h)
                }));
                if (canvas.width > 0 && canvas.height > 0) return canvas;
            }

            const r = ticket.getBoundingClientRect();
            throw new Error(
                'Tiket gagal di-render (canvas ' + canvas.width + 'x' + canvas.height + '). ' +
                'Tipe=' + (ticket.className || '-') +
                ', ukuran terbaca=' + Math.round(r.width) + 'x' + Math.round(r.height) +
                ', anak=' + Array.from(ticket.children).map(c => Math.round(c.getBoundingClientRect().width)).join('/') +
                ', terpasang di halaman=' + document.body.contains(ticket) +
                ', jendela=' + window.innerWidth + 'x' + window.innerHeight + ' dpr=' + window.devicePixelRatio +
                ', browser=' + navigator.userAgent
            );
        }

        function makeVisibleForCapture(node, isLandscape) {
            const prev = {
                v: node.style.visibility,
                p: node.style.position,
                l: node.style.left,
                t: node.style.top,
                h: node.style.height
            };
            node.style.visibility = 'visible';
            node.style.position = 'absolute';
            node.style.left = '-10000px';
            node.style.top = '0';
            if (!isLandscape) {
                node.style.height = 'auto';
            }
            return () => {
                node.style.visibility = prev.v;
                node.style.position = prev.p;
                node.style.left = prev.l;
                node.style.top = prev.t;
                node.style.height = prev.h;
            };
        }

        function rotateCanvas90CW(canvas) {
            const w = canvas.width;
            const h = canvas.height;
            if (w === 0 || h === 0) {
                throw new Error('Cannot rotate empty canvas (' + w + 'x' + h + '). Element may not be rendered properly.');
            }
            const rotated = document.createElement('canvas');
            rotated.width = h;
            rotated.height = w;
            const ctx = rotated.getContext('2d');
            ctx.translate(h, 0);
            ctx.rotate(Math.PI / 2);
            ctx.drawImage(canvas, 0, 0);
            return rotated;
        }

        // Trim all 4 sides of white/blank space from canvas
        function trimCanvasWhitespace(canvas) {
            const w = canvas.width;
            const h = canvas.height;
            if (w === 0 || h === 0) return canvas;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            const img = ctx.getImageData(0, 0, w, h).data;

            function isRowBlank(y) {
                for (let x = 0; x < w; x++) {
                    const idx = (y * w + x) * 4;
                    if (img[idx] < 245 || img[idx+1] < 245 || img[idx+2] < 245) return false;
                }
                return true;
            }
            function isColBlank(x) {
                for (let y = 0; y < h; y++) {
                    const idx = (y * w + x) * 4;
                    if (img[idx] < 245 || img[idx+1] < 245 || img[idx+2] < 245) return false;
                }
                return true;
            }

            let top = 0, bottom = h - 1, left = 0, right = w - 1;

            while (top < h && isRowBlank(top)) top++;
            while (bottom > top && isRowBlank(bottom)) bottom--;
            while (left < w && isColBlank(left)) left++;
            while (right > left && isColBlank(right)) right--;

            // If all white, return as-is
            if (top > bottom || left > right) return canvas;

            // 2px padding to avoid border clipping
            top    = Math.max(0,     top    - 2);
            bottom = Math.min(h - 1, bottom + 2);
            left   = Math.max(0,     left   - 2);
            right  = Math.min(w - 1, right  + 2);

            const cropW = right - left + 1;
            const cropH = bottom - top + 1;

            // Only crop if there's meaningful blank to remove (>4px)
            if (cropH >= h - 4 && cropW >= w - 4) return canvas;

            const cropped = document.createElement('canvas');
            cropped.width = cropW;
            cropped.height = cropH;
            const cctx = cropped.getContext('2d');
            cctx.fillStyle = '#fff';
            cctx.fillRect(0, 0, cropW, cropH);
            cctx.drawImage(canvas, left, top, cropW, cropH, 0, 0, cropW, cropH);
            return cropped;
        }

        function canvasToEscposSlices(canvas) {
            const w = canvas.width;
            const h = canvas.height;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            const img = ctx.getImageData(0, 0, w, h).data;
            const bpr = Math.ceil(w / 8);
            const out = [];
            const m = RASTER_SCALE_MODE & 0xFF;

            for (let y0 = 0; y0 < h; y0 += SLICE_ROWS) {
                // Clamp 255 supaya yH selalu 0, apa pun nilai SLICE_ROWS di atas.
                const sH = Math.min(SLICE_ROWS, 255, h - y0);
                const band = new Uint8Array(bpr * sH);
                
                for (let y = 0; y < sH; y++) {
                    for (let xb = 0; xb < bpr; xb++) {
                        let b = 0;
                        for (let bit = 0; bit < 8; bit++) {
                            const x = xb * 8 + bit;
                            if (x >= w) break;
                            const idx = ((y0 + y) * w + x) * 4;
                            const r = img[idx];
                            const g = img[idx + 1];
                            const bl = img[idx + 2];
                            const lum = 0.299 * r + 0.587 * g + 0.114 * bl;
                            if (lum < THRESHOLD) b |= (0x80 >> bit);
                        }
                        band[y * bpr + xb] = b;
                    }
                }
                
                const xL = bpr & 0xFF;
                const xH = (bpr >> 8) & 0xFF;
                const yL = sH & 0xFF;
                const yH = (sH >> 8) & 0xFF;
                const header = new Uint8Array([0x1D, 0x76, 0x30, m, xL, xH, yL, yH]);
                const pkt = new Uint8Array(header.length + band.length);
                pkt.set(header, 0);
                pkt.set(band, header.length);
                out.push(u8ToHex(pkt));
            }
            
            return { slices: out, bpr: bpr };
        }

        function makeBlankRasterHex(bpr, dots) {
            const rows = Math.max(1, Math.ceil(dots / ((RASTER_SCALE_MODE & 0x02) ? 2 : 1)));
            const band = new Uint8Array(bpr * rows);
            const m = RASTER_SCALE_MODE & 0xFF;
            const xL = bpr & 0xFF;
            const xH = (bpr >> 8) & 0xFF;
            const yL = rows & 0xFF;
            const yH = (rows >> 8) & 0xFF;
            const header = new Uint8Array([0x1D, 0x76, 0x30, m, xL, xH, yL, yH]);
            const pkt = new Uint8Array(header.length + band.length);
            pkt.set(header, 0);
            pkt.set(band, header.length);
            return u8ToHex(pkt);
        }

        function feedDotsHex(n) {
            n = Math.max(0, Math.min(255, n | 0));
            const arr = new Uint8Array([0x1B, 0x4A, n]);
            let s = '';
            for (let i = 0; i < arr.length; i++) {
                s += arr[i].toString(16).padStart(2, '0').toUpperCase();
            }
            return s;
        }

        function u8ToHex(u) {
            let s = '';
            for (let i = 0; i < u.length; i++) {
                s += u[i].toString(16).padStart(2, '0').toUpperCase();
            }
            return s;
        }

        // Ready
        $(document).ready(function() {
        });
    </script>
@endsection