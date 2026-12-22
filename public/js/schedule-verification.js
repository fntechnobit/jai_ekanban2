/**
 * Schedule Verification JavaScript
 * Last Updated: 2026-02-12 - Panel 8:4 with H+10 date selector
 * Version: 2.0.0
 */

// Global variables to store route URLs (will be set from blade template)
var routeUrls = {
    datatable: '',
    details: '',
    availableAssy: '',
    availableDates: '',
    verify: '',
    unverify: '',
    csrfToken: ''
};

// Global table variable
var scheduleVerificationTable;

$(function () {
    // Initialize Select2
    $('#filter_conveyor_id').select2({
        allowClear: true,
        placeholder: '- All Conveyor -'
    });

    // No empty/placeholder option anymore — "All w/ Data" is a real, always-selected
    // default value, so allowClear would just leave the dropdown with nothing selected.
    $('#filter_status').select2({
        minimumResultsForSearch: Infinity
    });

    // Initialize date range picker
    var startDate = moment();
    var endDate = moment().add(10, 'days');

    $('#filter_dates').daterangepicker({
        startDate: startDate,
        endDate: endDate,
        locale: {
            format: 'DD-MM-YYYY'
        }
    });

    // DataTable
    scheduleVerificationTable = $('#schedule-verification-table').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: routeUrls.datatable,
            data: function(d) {
                var dates = $('#filter_dates').data('daterangepicker');
                d.start_date = dates.startDate.format('YYYY-MM-DD');
                d.end_date = dates.endDate.format('YYYY-MM-DD');
                d.conveyor_id = $('#filter_conveyor_id').val();
                d.status = $('#filter_status').val();
            }
        },
        columns: [
            { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
            { data: 'conveyor_name', name: 'conveyor.conveyor' },
            { data: 'dates', name: 'schedule_date' },
            { data: 'shift_name', name: 'shift', className: 'text-center' },
            { data: 'capacity', name: 'capacity', className: 'text-center' },
            { data: 'over_time', name: 'is_overtime', className: 'text-center', orderable: false },
            { data: 'api_time', name: 'listing_synced_at', className: 'text-center', orderable: false },
            { data: 'listing', name: 'total_listing', className: 'text-center' },
            { data: 'assy', name: 'assy_list' },
            { data: 'status', name: 'is_lock', className: 'text-center' },
            { data: 'action', name: 'action', orderable: false, searchable: false, className: 'text-end' }
        ],
        ordering: false,
        pageLength: 100,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
        order: [[2, 'asc'], [1, 'asc'], [3, 'asc']]
    });

    // Auto reload when filter changes
    $('#filter_conveyor_id, #filter_status').on('change', function() {
        scheduleVerificationTable.ajax.reload();
    });

    // Auto reload when date range changes
    $('#filter_dates').on('apply.daterangepicker', function() {
        scheduleVerificationTable.ajax.reload();
    });

    // Reset button
    $('#btn-reset').click(function() {
        $('#filter_conveyor_id').val('').trigger('change');
        $('#filter_status').val('with_data').trigger('change');
        $('#filter_dates').data('daterangepicker').setStartDate(moment());
        $('#filter_dates').data('daterangepicker').setEndDate(moment().add(10, 'days'));
        scheduleVerificationTable.ajax.reload();
    });

    // Verify button - opens verification modal in edit mode
    $(document).on('click', '.btn-verify', function() {
        var conveyorId = $(this).data('conveyor-id');
        var date = $(this).data('date');
        var shift = $(this).data('shift');
        var isPastDate = String($(this).data('past-date')) === '1';

        // Tanda ini ikut dikirim saat Verify; server hanya menerimanya dari admin.
        $('#verificationModal').data('allow-past-date', isPastDate);

        if (!isPastDate) {
            // Periksa listing hari itu ke SIREP dulu, baru muat form (edit mode)
            refreshThenLoad(conveyorId, date, shift);
            return;
        }

        // Tombol "Verify (lampau)" hanya muncul untuk admin. Jelaskan akibatnya dulu.
        Swal.fire({
            icon: 'warning',
            title: 'Verify tanggal yang sudah lewat?',
            html: '<div class="text-start">' +
                '<p>Tanggal <strong>' + escapeHtml(moment(date).format('DD-MM-YYYY')) + '</strong> sudah lewat. ' +
                'Operator tidak bisa memverifikasinya; Anda bisa karena admin.</p>' +
                '<ul class="mb-2">' +
                '<li>Kanban dibuat untuk tanggal tersebut, dihitung dari <strong>saldo saat ini</strong>, bukan saldo pada tanggal itu.</li>' +
                '<li>Saldo sisa lot ikut berubah, sehingga jumlah cetak verify berikutnya di conveyor ini <strong>bergeser (bisa kurang atau lebih)</strong> bila kanban ini tidak benar-benar diproduksi.</li>' +
                '<li>Listing tidak diperiksa ulang ke SIREP; jadwal dikunci apa adanya.</li>' +
                '</ul>' +
                '<p class="mb-0">Lanjutkan hanya bila kanban tanggal ini memang diperlukan. Tindakan ini dicatat di log.</p>' +
                '</div>',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Ya, buka form verify',
            cancelButtonText: 'Batal'
        }).then(function(result) {
            if (result.isConfirmed) {
                refreshThenLoad(conveyorId, date, shift);
            }
        });
    });

    // Generate otomatis hanya mencakup H..H+3, sedangkan PPC bisa mengubah listing kapan saja
    // (B3-ENG 26-10-2026: seq diubah setelah sinkron terakhir). Sebelum form dibuka, server
    // memeriksa SIREP untuk tanggal × conveyor ini dan menyusun ulang jadwal pending bila
    // berbeda. Hasil apa pun — termasuk SIREP tidak bisa dihubungi — form tetap dibuka.
    function refreshThenLoad(conveyorId, date, shift) {
        if (!routeUrls.refreshListing) {
            loadVerificationDetails(conveyorId, date, shift, false);
            return;
        }

        $.ajax({
            url: routeUrls.refreshListing,
            type: 'POST',
            data: {
                _token: routeUrls.csrfToken,
                conveyor_id: conveyorId,
                date: date
            },
            beforeSend: function() {
                Swal.fire({
                    title: 'Memeriksa listing SIREP...',
                    allowOutsideClick: false,
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });
            },
            success: function(result) {
                if (result && result.rebuilt) {
                    scheduleVerificationTable.ajax.reload(null, false);
                }
                loadVerificationDetails(conveyorId, date, shift, false, result);
            },
            error: function(xhr) {
                var message = (xhr.responseJSON && xhr.responseJSON.message) || 'Pemeriksaan listing SIREP gagal.';
                loadVerificationDetails(conveyorId, date, shift, false, { status: 'error', message: message });
            }
        });
    }

    function escapeHtml(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function htmlList(items) {
        if (!items || !items.length) {
            return '';
        }
        return '<ul class="mb-0 mt-1 ps-3">' + items.map(function(item) {
            return '<li>' + escapeHtml(item) + '</li>';
        }).join('') + '</ul>';
    }

    // Kotak hasil pemeriksaan listing di bawah panel SIREP.
    function renderFreshness(fresh) {
        var $box = $('#sirep-freshness');

        if (!fresh || fresh.status === 'skipped') {
            $box.prop('hidden', true).empty();
            return;
        }

        var cls, icon, title;
        if (fresh.status === 'refreshed') {
            cls = 'alert-info'; icon = 'fa-rotate'; title = 'Jadwal disusun ulang mengikuti SIREP terbaru';
        } else if (fresh.status === 'fresh') {
            cls = 'alert-success'; icon = 'fa-circle-check'; title = 'Listing sesuai SIREP';
        } else {
            cls = 'alert-warning'; icon = 'fa-triangle-exclamation'; title = 'Listing tidak dapat diperiksa ke SIREP';
        }

        var html = '<div class="alert ' + cls + ' py-2 px-3 mb-0 small">' +
            '<i class="fa-solid ' + icon + ' me-1"></i><strong>' + escapeHtml(title) + '</strong>' +
            (fresh.checked_at ? ' <span class="text-muted">· dicek ' + escapeHtml(fresh.checked_at) + '</span>' : '') +
            (fresh.status !== 'fresh' && fresh.message ? '<div>' + escapeHtml(fresh.message) + '</div>' : '') +
            htmlList(fresh.changes) +
            htmlList(fresh.notes) +
            (fresh.warnings && fresh.warnings.length
                ? '<div class="mt-1"><strong>Perhatian:</strong>' + htmlList(fresh.warnings) + '</div>'
                : '') +
            '</div>';

        $box.html(html).prop('hidden', false);
    }

    // Detail button - opens verification modal in read-only mode
    $(document).on('click', '.btn-detail', function() {
        var conveyorId = $(this).data('conveyor-id');
        var date = $(this).data('date');
        var shift = $(this).data('shift');

        // Load verification details in read-only mode
        loadVerificationDetails(conveyorId, date, shift, true);
    });

    // Unverify button - unlocks the schedule with confirmation
    $(document).on('click', '.btn-unverify', function() {
        var conveyorId = $(this).data('conveyor-id');
        var date = $(this).data('date');
        var shift = $(this).data('shift');

        // Step 1: Preview impact first (check for transferred items that may be lost)
        $.ajax({
            url: routeUrls.previewUnverify,
            type: 'GET',
            data: {
                conveyor_id: conveyorId,
                date: date,
                shift: shift
            },
            beforeSend: function() {
                Swal.fire({
                    title: 'Memeriksa dampak unverify...',
                    allowOutsideClick: false,
                    didOpen: function() { Swal.showLoading(); }
                });
            },
            success: function(preview) {
                Swal.close();
                showUnverifyConfirmation(conveyorId, date, shift, preview);
            },
            error: function() {
                // If preview fails, fall back to the basic confirmation
                showUnverifyConfirmation(conveyorId, date, shift, null);
            }
        });
    });

    function showUnverifyConfirmation(conveyorId, date, shift, preview) {
        // Shift yang kanbannya sudah tercetak: operator tidak boleh unverify, admin harus
        // mengetik konfirmasi (kanban tercetak ikut terhapus beserta riwayat print-nya).
        var printed = (preview && preview.printed && preview.printed.total > 0) ? preview.printed : null;
        var PRINTED_CONFIRM = 'HAPUS KANBAN TERCETAK';

        if (printed && !preview.can_force_printed) {
            Swal.fire({
                icon: 'error',
                title: 'Tidak bisa unverify',
                html: '<div class="text-start">' + escapeHtml(preview.printed_message) +
                    '<br><br>Hubungi admin bila jadwal ini memang harus disusun ulang.</div>',
                width: 600
            });
            return;
        }

        var html = '<p class="mb-2">Tindakan ini akan <strong>membuka kunci jadwal</strong> dan meregenerasi ulang dari listing asli.</p>';

        if (printed) {
            html += '<div class="alert alert-danger text-start mb-2" style="font-size: 12px;">';
            html += '<strong><i class="fa-solid fa-print me-1"></i>KHUSUS ADMIN — ' + printed.total + ' KANBAN SUDAH TERCETAK</strong><br>';
            html += escapeHtml(preview.printed_message);
            html += '<br><br>Pastikan kanban fisiknya sudah ditarik. Ketik <strong>' + PRINTED_CONFIRM + '</strong> untuk melanjutkan.';
            html += '</div>';
        }

        if (preview && preview.has_transfer) {
            if (preview.restorable && preview.restorable.length > 0) {
                html += '<div class="alert alert-info text-start mb-2" style="font-size: 12px;">';
                html += '<strong><i class="fa-solid fa-rotate-left me-1"></i>' + preview.restorable.length + ' item akan dikembalikan ke jadwal asal:</strong>';
                html += '<ul class="mb-0 mt-1" style="padding-left: 18px;">';
                preview.restorable.forEach(function(it) {
                    html += '<li>' + it.assy + ' <span class="text-muted">(Qty ' + it.qty + ')</span> &rarr; '
                         + moment(it.origin_date).format('DD MMM') + ' Shift ' + it.origin_shift + ' CO' + it.origin_cutoff + '</li>';
                });
                html += '</ul></div>';
            }
            if (preview.has_warning && preview.lost && preview.lost.length > 0) {
                html += '<div class="alert alert-danger text-start mb-2" style="font-size: 12px;">';
                html += '<strong><i class="fa-solid fa-triangle-exclamation me-1"></i>PERINGATAN: ' + preview.lost.length + ' item AKAN HILANG</strong><br>';
                html += 'Jadwal asal sudah diverifikasi sehingga data tidak dapat dikembalikan:';
                html += '<ul class="mb-0 mt-1" style="padding-left: 18px;">';
                preview.lost.forEach(function(it) {
                    html += '<li>' + it.assy + ' <span class="text-muted">(Qty ' + it.qty + ')</span> &rarr; '
                         + moment(it.origin_date).format('DD MMM') + ' Shift ' + it.origin_shift + ' CO' + it.origin_cutoff + ' <span class="badge bg-success">Verified</span></li>';
                });
                html += '</ul></div>';
            }
        }

        html += '<p class="mb-0">Lanjutkan?</p>';

        var swalOptions = {
            title: 'Unverify Schedule?',
            html: html,
            icon: (preview && preview.has_warning) ? 'warning' : 'question',
            showCancelButton: true,
            confirmButtonColor: (preview && preview.has_warning) ? '#dc3545' : '#f39c12',
            cancelButtonColor: '#6c757d',
            confirmButtonText: (preview && preview.has_warning) ? 'Ya, tetap unverify!' : 'Ya, unverify!',
            cancelButtonText: 'Batal',
            width: 600
        };
        if (printed) {
            swalOptions.input = 'text';
            swalOptions.inputPlaceholder = PRINTED_CONFIRM;
            swalOptions.inputValidator = function(value) {
                if ((value || '').trim() !== PRINTED_CONFIRM) {
                    return 'Ketik ' + PRINTED_CONFIRM + ' untuk melanjutkan';
                }
            };
        }

        Swal.fire(swalOptions).then(function(result) {
            if (!result.isConfirmed) return;
            $.ajax({
                url: routeUrls.unverify,
                type: 'POST',
                data: {
                    _token: routeUrls.csrfToken,
                    conveyor_id: conveyorId,
                    date: date,
                    shift: shift,
                    allow_printed: printed ? 1 : 0
                },
                beforeSend: function() {
                    Swal.fire({
                        title: 'Processing...',
                        allowOutsideClick: false,
                        didOpen: function() { Swal.showLoading(); }
                    });
                },
                success: function(response) {
                    scheduleVerificationTable.ajax.reload();
                    Swal.fire('Unverified!', response.message, 'success');
                },
                error: function(xhr) {
                    var message = 'Failed to unverify schedule';
                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        message = xhr.responseJSON.message;
                    }
                    Swal.fire('Error!', message, 'error');
                }
            });
        });
    }

    // Load verification details. freshness = hasil refreshThenLoad (opsional).
    function loadVerificationDetails(conveyorId, date, shift, readOnly, freshness) {
        readOnly = readOnly || false;

        $.ajax({
            url: routeUrls.details,
            type: 'GET',
            data: {
                conveyor_id: conveyorId,
                date: date,
                shift: shift
            },
            beforeSend: function() {
                Swal.fire({
                    title: 'Loading...',
                    allowOutsideClick: false,
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });
            },
            success: function(response) {
                Swal.close();
                displayVerificationModal(response, readOnly, freshness);
            },
            error: function(xhr) {
                var message = 'Failed to load verification details';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    message = xhr.responseJSON.message;
                }
                Swal.fire('Error!', message, 'error');
            }
        });
    }

    // Display verification modal
    function displayVerificationModal(data, readOnly, freshness) {
        readOnly = readOnly || false;

        renderFreshness(freshness);
        // Sidik jari listing saat form dibuka — dikirim balik saat Verify; server menolak
        // bila listing berubah sejak saat ini.
        $('#verificationModal').data('listing-token', data.listing_token || '');

        // Reset modal state from previous session
        $('#available-assy-container').html('');
        $('#available-date').html('<option value="">-- Pilih Tanggal --</option>');
        $('#available-shift').html('<option value="all">Semua Shift</option>');
        if ($('#available-info').length) {
            $('#available-info').html('<span class="text-muted">Pilih tanggal untuk memuat data sumber</span>');
        }

        // Store read-only state
        $('#verificationModal').data('read-only', readOnly);
        
        // Set header info
        $('#modal-conveyor').text('Conveyor ' + data.conveyor);
        $('#modal-date').text(moment(data.date).format('DD MMMM YYYY'));
        $('#modal-shift').text('Shift ' + data.shift);
        $('#modal-capacity').text((data.capacity || 0) + ' Capacity / Shift');

        // Panel status SIREP: kapasitas dan listing ditarik pada waktu yang berbeda,
        // jadi keduanya ditampilkan terpisah agar operator tahu data mana yang basi,
        // plus satu ringkasan status di atas supaya tidak perlu membaca ketiga kolom
        // teknis dulu untuk tahu "apakah jadwal ini aman diverifikasi".
        var sirep = data.sirep || {};
        var $panel = $('#modal-sirep-panel');

        if (sirep.capacity) {
            $('#sirep-capacity').html(
                sirep.capacity + ' <span class="fw-normal">unit</span>' +
                (sirep.overtime_capacity ? ' <span class="fw-normal">· OT SIREP ' + sirep.overtime_capacity + '</span>' : '') +
                (sirep.co5_nominal ? ' <span class="fw-normal">· CO5 nominal ' + sirep.co5_nominal + '</span>' : '')
            );
        } else {
            $('#sirep-capacity').text('belum pernah disinkron');
        }

        $('#sirep-capacity-synced').text(
            sirep.capacity_synced_at
                ? 'disinkron ' + sirep.capacity_synced_at
                : (sirep.capacity ? 'nilai lama, waktu sinkron tidak tercatat' : 'conveyor ini dilewati saat generate')
        );

        $('#sirep-listing-synced').text(sirep.listing_synced_at || 'belum tercatat');
        $('#sirep-listing-source').text(
            sirep.listing_rows
                ? sirep.listing_rows + ' baris · sumber ' + String(sirep.listing_source || '-').toUpperCase()
                : 'tidak ada baris listing'
        );

        // Tentukan satu status ringkas: conflict > overtime > normal > unknown.
        // Konflik selalu menang karena butuh tindakan operator, apa pun flag lemburnya.
        var state, headIcon, headTitle, headDesc;

        if (sirep.over_without_overtime) {
            state = 'conflict';
            headIcon = 'fa-triangle-exclamation';
            headTitle = 'Demand Melebihi Kapasitas — Perlu Konfirmasi PPC';
            headDesc = 'SIREP tidak menandai overtime, tapi listing hari ini tidak muat di kapasitas normal.';
            $('#sirep-overtime').html('<span class="sirep-alert-chip"><i class="fa-solid fa-triangle-exclamation"></i> TIDAK — demand melebihi kapasitas</span>');
            $('#sirep-overtime-note').html(
                'Demand ' + (data.listing_demand || 0) + ' > kapasitas normal ' + (sirep.nominal_total || 0) +
                ' (' + (sirep.shift_berjalan || 1) + ' shift x ' + (sirep.capacity || 0) + '). ' +
                'Kelebihan ' + (sirep.overflow || 0) + ' unit tetap dijadwalkan di CO5 shift terakhir. ' +
                'Periksa kapasitas di SIREP atau konfirmasi overtime ke PPC.'
            );
            $('#modal-overtime').attr('class', 'badge bg-danger p-2').text('SIREP OT: tidak (konflik)');
        } else if (sirep.is_overtime === true) {
            state = 'overtime';
            headIcon = 'fa-business-time';
            headTitle = 'Overtime Aktif — CO5 Dibuka';
            headDesc = 'PPC menandai hari ini overtime, kapasitas shift bertambah dari CO5.';
            $('#sirep-overtime').text('YA — overtime');
            $('#sirep-overtime-note').text('CO5 dibuka; kapasitas efektif 1 shift = ' +
                ((sirep.capacity || 0) + (sirep.co5_nominal || 0)));
            $('#modal-overtime').attr('class', 'badge bg-warning text-dark p-2').text('SIREP OT: ya');
        } else if (sirep.is_overtime === false) {
            state = 'normal';
            headIcon = 'fa-circle-check';
            headTitle = 'Jadwal Normal';
            headDesc = 'Demand sesuai kapasitas SIREP, tidak ada overtime.';
            $('#sirep-overtime').text('TIDAK');
            $('#sirep-overtime-note').text('CO5 tertutup; kelebihan listing pindah ke shift berikutnya');
            $('#modal-overtime').attr('class', 'badge bg-secondary p-2').text('SIREP OT: tidak');
        } else {
            state = 'unknown';
            headIcon = 'fa-circle-question';
            headTitle = 'Data Overtime Tidak Tersedia';
            headDesc = 'Tidak ada baris listing SIREP untuk tanggal ini.';
            $('#sirep-overtime').text('Tidak diketahui');
            $('#sirep-overtime-note').text('Tidak ada baris listing SIREP untuk tanggal ini');
            $('#modal-overtime').attr('class', 'badge bg-light text-dark p-2').text('SIREP OT: -');
        }

        $panel.attr('data-state', state);
        $('#sirep-head-icon').html('<i class="fa-solid ' + headIcon + '"></i>');
        $('#sirep-head-title').text(headTitle);
        $('#sirep-head-desc').text(headDesc);

        // Bar kapasitas-vs-demand: skala mengikuti angka yang lebih besar, sehingga
        // saat demand > nominal, bar penuh terbagi dua warna (dalam batas vs kelebihan)
        // — memberi konteks visual untuk rincian per-cutoff di bawahnya.
        var nominal = sirep.nominal_total || 0;
        var demand = data.listing_demand || data.total_listing || 0;
        if (nominal > 0) {
            var scale = Math.max(nominal, demand);
            var within = Math.min(demand, nominal);
            var over = Math.max(0, demand - nominal);
            $('#sirep-bar-fill').css('width', ((within / scale) * 100) + '%');
            $('#sirep-bar-over').css('width', ((over / scale) * 100) + '%');
            $('#sirep-bar-caption').text(
                demand + ' dari ' + nominal + ' unit nominal' +
                (over > 0 ? ' — kelebihan ' + over + ' unit' : '')
            );
            $('#sirep-bar-wrap').show();
        } else {
            $('#sirep-bar-wrap').hide();
        }
        $('#modal-assy-count').text(data.assy_count + ' Assy');
        if (data.is_over_capacity) {
            // Demand exceeds nominal capacity; surplus still scheduled in the last shift's CO5
            $('#modal-total-listing').html(
                data.total_listing + ' Listing ' +
                '<span class="badge bg-warning text-dark" title="Demand harian ' + data.listing_demand +
                '; ' + data.overflow + ' unit di atas kapasitas nominal (tetap terjadwal di CO5 shift terakhir)">! over capacity</span>'
            );
        } else {
            $('#modal-total-listing').text(data.total_listing + ' Listing');
        }
        
        // Set target shift label
        $('#target-shift-label').text(data.shift + ' (' + moment(data.date).format('DD MMM YYYY') + ')');

        // Build shift with cut-offs
        var shiftsHtml = '';
        var maxCutOff = 5; // Always show up to Cut Off 5
        
        // Calculate total used for this shift
        var totalUsed = data.cut_offs.reduce((sum, co) => {
            return sum + co.items.reduce((s, item) => s + parseInt(item.qty), 0);
        }, 0);
        var remain = data.capacity - totalUsed;
        
        // Build cut-off sections (always show 1-5)
        for (var i = 1; i <= maxCutOff; i++) {
            var cutOffData = data.cut_offs.find(co => co.cutoff == i);
            var items = cutOffData ? cutOffData.items : [];
            var used = items.reduce((sum, item) => sum + parseInt(item.qty), 0);
            
            // Calculate capacity for this cut off
            var cutoffCapacity, cutoffRemain;
            if (i === 5) {
                // Cut Off 5 = overflow bucket, only on the last shift (cap = floor(capacity/4));
                // 0 on earlier shifts.
                cutoffCapacity = data.cutoff5_capacity;
                cutoffRemain = cutoffCapacity - used;
            } else {
                // Normal cut offs 1-4: capacity/4
                cutoffCapacity = data.normal_cutoff_capacity;
                cutoffRemain = cutoffCapacity - used;
            }

            var isOverCapacity = used > cutoffCapacity;

            shiftsHtml += '<div class="cutoff-section mb-2">';
            shiftsHtml += '<div class="cutoff-header d-flex justify-content-between align-items-center p-2">';
            shiftsHtml += '<span class="cutoff-title">Cut Off ' + i;
            if (i === 5) {
                shiftsHtml += ' <small>(overflow)</small>';
            }
            shiftsHtml += '</span>';
            shiftsHtml += '<div class="cutoff-badges">';
            shiftsHtml += '<span class="badge bg-primary badge-sm">Cap: ' + cutoffCapacity + '</span> ';
            shiftsHtml += '<span class="badge bg-danger badge-sm">Used: ' + used + '</span> ';
            shiftsHtml += '<span class="badge bg-success badge-sm">Rem: ' + cutoffRemain.toFixed(2) + '</span>';
            shiftsHtml += '</div>';
            shiftsHtml += '</div>';
            shiftsHtml += '<div class="cutoff-drop-zone target-list" data-cutoff="' + i + '" data-shift="' + data.shift + '">';
            
            items.forEach(function(item) {
                var isTransferred = !!item.transferred_from_date;
                shiftsHtml += '<div class="cutoff-item item-target' + (isTransferred ? ' is-transferred' : '') + '" ';
                shiftsHtml += 'data-id="' + item.id + '" ';
                shiftsHtml += 'data-cutoff="' + item.cutoff + '" ';
                shiftsHtml += 'data-shift="' + data.shift + '" ';
                shiftsHtml += 'data-listing-id="' + (item.listing_id || 0) + '" ';
                shiftsHtml += 'data-assy="' + (item.assy || '') + '" ';
                shiftsHtml += 'data-assycode="' + (item.assycode || '') + '" ';
                shiftsHtml += 'data-seq="' + (item.seq || 0) + '" ';
                shiftsHtml += 'data-plt="' + (item.plt || 0) + '" ';
                shiftsHtml += 'data-mode="' + (item.mode || 0) + '" ';
                shiftsHtml += 'data-snp="' + (item.snp || 0) + '" ';
                shiftsHtml += 'data-snpa="' + (item.snpa || 0) + '" ';
                shiftsHtml += 'data-type="current" ';
                shiftsHtml += 'data-is-transfer="0"';
                if (!readOnly) {
                    shiftsHtml += ' draggable="true"';
                }
                shiftsHtml += '>';
                shiftsHtml += '<div class="d-flex justify-content-between align-items-center">';
                shiftsHtml += '<div class="item-head flex-grow-1">';
                shiftsHtml += '<span class="item-code">' + (item.assycode || '') + '</span> ';
                shiftsHtml += '<span class="item-name">' + item.assy + '</span>';
                if (isTransferred) {
                    shiftsHtml += '<div class="source-info-badges mt-1">';
                    shiftsHtml += '<span class="badge bg-light text-dark border"><i class="fa-solid fa-right-left me-1"></i>Dari:</span> ';
                    shiftsHtml += '<span class="badge bg-info badge-sm">' + moment(item.transferred_from_date).format('DD MMM') + '</span> ';
                    shiftsHtml += '<span class="badge bg-warning badge-sm">Shift ' + item.transferred_from_shift + '</span> ';
                    shiftsHtml += '<span class="badge bg-primary badge-sm">CO' + item.transferred_from_cutoff + '</span>';
                    shiftsHtml += '</div>';
                }
                shiftsHtml += '</div>';
                shiftsHtml += '<input type="number" class="form-control form-control-sm w-60 text-end vs-item-qty ms-2" value="' + item.qty + '" min="1"';
                if (readOnly) {
                    shiftsHtml += ' readonly disabled';
                }
                shiftsHtml += '>';
                shiftsHtml += '</div>';
                shiftsHtml += '</div>';
            });
            
            shiftsHtml += '</div></div>';
        }
        
        $('#shifts-container').html(shiftsHtml);

        // Store current data
        $('#verificationModal').data('conveyor-id', data.conveyor_id);
        $('#verificationModal').data('conveyor', data.conveyor);
        $('#verificationModal').data('date', data.date);
        $('#verificationModal').data('shift', data.shift);
        $('#verificationModal').data('capacity', data.capacity);
        $('#verificationModal').data('normal-cutoff-capacity', data.normal_cutoff_capacity);
        $('#verificationModal').data('cutoff5-capacity', data.cutoff5_capacity);
        // Total awal shift — pembanding saat Verify, supaya item yang terhapus dari layar
        // (drag balik ke panel sumber / qty 0) tidak ikut terkunci hilang tanpa disadari.
        $('#verificationModal').data('initial-total', totalUsed);

        // Show/hide buttons based on read-only mode
        if (readOnly) {
            $('#btn-verify-schedule').hide();
            $('.col-md-4').hide(); // Hide source panel
            $('.col-md-8').removeClass('col-md-8').addClass('col-md-12'); // Make target full width
        } else {
            $('#btn-verify-schedule').show();
            $('.col-md-4').show();
            if ($('.col-md-12').length && !$('.col-md-8').length) {
                $('.col-md-12').removeClass('col-md-12').addClass('col-md-8');
            }
            
            // Initialize source date options (H to H+10)
            initializeSourceDateOptions(data.date, data.conveyor_id, data.shift);
        }

        // Initialize drag and drop
        if (!readOnly) {
            initializeDragDrop();
        }

        markAssyWithoutMaster();

        // Show modal
        $('#verificationModal').modal('show');
    }

    // Assy tanpa master circuit/shikake di conveyor ini tetap bisa diverifikasi, tetapi
    // tidak mendapat kanban sama sekali (mis. assy baru dari Listing Manual yang master-nya
    // belum diimport). Hasil kosong bila pemeriksaan gagal — tidak boleh menghalangi verify.
    function fetchAssyWithoutMaster(assyList) {
        var conveyorId = $('#verificationModal').data('conveyor-id');

        if (!routeUrls.assyWithoutMaster || !conveyorId || !assyList.length) {
            return $.Deferred().resolve([]).promise();
        }

        return $.get(routeUrls.assyWithoutMaster, { conveyor_id: conveyorId, assy: assyList }).then(
            function (res) { return (res && res.data) || []; },
            function () { return $.Deferred().resolve([]).promise(); }
        );
    }

    function markAssyWithoutMaster() {
        var $items = $('#shifts-container .cutoff-item');
        var assyList = [];

        $items.each(function () {
            var assy = $(this).attr('data-assy') || '';
            if (assy && assyList.indexOf(assy) === -1) {
                assyList.push(assy);
            }
        });

        fetchAssyWithoutMaster(assyList).then(function (missing) {
            $items.each(function () {
                var $item = $(this);
                $item.find('.no-master-badge').remove();

                if (missing.indexOf($item.attr('data-assy') || '') !== -1) {
                    $item.find('.item-head').append(
                        ' <span class="badge bg-warning text-dark badge-sm no-master-badge" ' +
                        'title="Belum ada master circuit/shikake untuk assy ini di conveyor ini — tidak mendapat kanban">' +
                        'Tanpa master</span>'
                    );
                }
            });
        });
    }

    // Initialize source date options from H to H+10 via AJAX
    // Only shows dates that actually have unverified schedules
    function initializeSourceDateOptions(currentDate, conveyorId, currentShift) {
        var $dateSelect = $('#available-date');
        var $shiftSelect = $('#available-shift');
        var $info = $('#available-info');
        
        $dateSelect.html('<option value="">-- Memuat tanggal... --</option>');
        $shiftSelect.html('<option value="all">Semua Shift</option>');
        
        // Fetch available dates via AJAX
        $.ajax({
            url: routeUrls.availableDates,
            type: 'GET',
            data: {
                conveyor_id: conveyorId,
                current_date: currentDate,
                current_shift: currentShift,
                days_range: 10
            },
            success: function(response) {
                $dateSelect.html('<option value="">-- Pilih Tanggal --</option>');
                
                if (response.success && response.data && response.data.length > 0) {
                    // Group by date
                    var grouped = {};
                    var shiftsPerDate = {};
                    
                    response.data.forEach(function(row) {
                        var dt = row.schedule_date;
                        if (!grouped[dt]) {
                            grouped[dt] = [];
                        }
                        grouped[dt].push(row);
                        
                        if (!shiftsPerDate[dt]) shiftsPerDate[dt] = [];
                        shiftsPerDate[dt].push({
                            shift: row.shift,
                            count: row.item_count,
                            qty: row.total_qty
                        });
                    });
                    
                    // Store shiftsPerDate for later use
                    $dateSelect.data('shifts-per-date', shiftsPerDate);
                    
                    // Build date options
                    Object.keys(grouped).sort().forEach(function(dt) {
                        var isCurrent = (dt === currentDate);
                        var totalItems = grouped[dt].reduce(function(sum, r) { return sum + parseInt(r.item_count); }, 0);
                        var label = moment(dt).format('DD MMM YYYY') + ' (' + totalItems + ' item)';
                        if (isCurrent) label += ' - Current';
                        
                        $dateSelect.append('<option value="' + dt + '">' + label + '</option>');
                    });
                    
                    if ($info.length) {
                        $info.html('<span class="text-muted">Pilih tanggal untuk memuat data sumber (' + Object.keys(grouped).length + ' tanggal tersedia)</span>');
                    }
                } else {
                    if ($info.length) {
                        $info.html('<span class="text-warning">Tidak ada tanggal dengan jadwal tersedia dalam 10 hari ke depan</span>');
                    }
                }
            },
            error: function() {
                $dateSelect.html('<option value="">-- Gagal memuat --</option>');
                if ($info.length) {
                    $info.html('<span class="text-danger">Gagal memuat daftar tanggal</span>');
                }
            }
        });
        
        // Store conveyor and shift info
        $dateSelect.data('conveyor-id', conveyorId);
        $dateSelect.data('current-date', currentDate);
        $dateSelect.data('current-shift', currentShift);
        
        // Event handler for date change
        $dateSelect.off('change').on('change', function() {
            var selectedDate = $(this).val();
            if (selectedDate) {
                // Update shift dropdown based on available data
                var shiftsPerDate = $dateSelect.data('shifts-per-date') || {};
                updateShiftOptions(selectedDate, currentDate, currentShift, shiftsPerDate);
                // Load source items
                loadSourceItems();
            } else {
                $shiftSelect.html('<option value="all">Semua Shift</option>');
                $('#available-assy-container').html('');
                if ($info.length) {
                    $info.html('<span class="text-muted">Pilih tanggal untuk memuat data sumber</span>');
                }
            }
        });
        
        // Event handler for shift change
        $shiftSelect.off('change').on('change', function() {
            loadSourceItems();
        });
        
        // Refresh button
        $('#btn-refresh-available').off('click').on('click', function() {
            initializeSourceDateOptions(currentDate, conveyorId, currentShift);
        });
    }

    // Update shift options based on selected date and available data
    function updateShiftOptions(selectedDate, currentDate, currentShift, shiftsPerDate) {
        var $shiftSelect = $('#available-shift');
        $shiftSelect.html('');
        
        var isSameDate = (selectedDate === currentDate);
        
        // Jika tanggal berbeda dengan target, tampilkan "Semua Shift"
        if (!isSameDate) {
            $shiftSelect.append('<option value="all">Semua Shift</option>');
        }
        
        // Add shift options from available data
        var shifts = (shiftsPerDate && shiftsPerDate[selectedDate]) || [];
        shifts.forEach(function(s) {
            // Skip current shift if same date
            if (isSameDate && parseInt(s.shift) === parseInt(currentShift)) {
                return;
            }
            var label = 'Shift ' + s.shift + ' (' + s.count + ' item, ' + s.qty + ' qty)';
            $shiftSelect.append('<option value="' + s.shift + '">' + label + '</option>');
        });
        
        // If no shifts from data, add default options
        if (shifts.length === 0) {
            for (var i = 1; i <= 2; i++) {
                if (isSameDate && i === parseInt(currentShift)) continue;
                $shiftSelect.append('<option value="' + i + '">Shift ' + i + '</option>');
            }
        }
        
        // Auto-select first available option
        if ($shiftSelect.find('option').length > 0) {
            $shiftSelect.val($shiftSelect.find('option:first').val());
        }
    }

    // Load source items based on selected date and shift
    function loadSourceItems() {
        var date = $('#available-date').val();
        var shift = $('#available-shift').val();
        var conveyorId = $('#available-date').data('conveyor-id');
        var currentDate = $('#available-date').data('current-date');
        var currentShift = $('#available-date').data('current-shift');
        
        var $list = $('#available-assy-container');
        var $info = $('#available-info');
        
        if (!date) {
            $list.html('');
            $info.html('<span class="text-muted">Pilih tanggal untuk memuat data sumber</span>');
            return;
        }
        
        if (!shift) {
            shift = 'all';
        }
        
        $list.html('<div class="text-center p-3 text-primary"><i class="fa-solid fa-spinner fa-spin"></i> <strong>Memuat...</strong></div>');
        $info.html('<span class="text-primary fw-bold">Memuat data...</span>');
        
        $.ajax({
            url: routeUrls.availableAssy,
            type: 'GET',
            data: {
                conveyor_id: conveyorId,
                date: date,
                shift: shift
            },
            success: function(response) {
                $list.html('');
                
                console.log('=== AJAX Response ===');
                console.log('URL:', routeUrls.availableAssy);
                console.log('Params:', { conveyor_id: conveyorId, date: date, shift: shift });
                console.log('Response:', response);
                
                if (response.success && response.data && response.data.length > 0) {
                    var totalItems = 0;
                    var html = '';
                    var allItems = [];
                    
                    console.log('Response data:', response.data);
                    
                    // Collect all items from all cutoffs first
                    response.data.forEach(function(cutoffData) {
                        if (cutoffData.items && cutoffData.items.length > 0) {
                            cutoffData.items.forEach(function(item) {
                                console.log('Processing item:', item.id, item.assy, 'Shift', item.shift, 'CO' + cutoffData.cutoff, 
                                           'verified_at:', item.verified_at, 'is_lock:', item.is_lock);
                                
                                // CRITICAL: Skip verified or locked items
                                // Check multiple conditions for verified_at
                                var isVerified = item.verified_at && 
                                                item.verified_at !== null && 
                                                item.verified_at !== '' && 
                                                item.verified_at !== '0000-00-00 00:00:00';
                                var isLocked = item.is_lock == 1 || item.is_lock === '1' || item.is_lock === true;
                                
                                if (isVerified || isLocked) {
                                    console.error('❌ SKIPPED: VERIFIED/LOCKED DATA', {
                                        id: item.id,
                                        assy: item.assy,
                                        shift: item.shift,
                                        cutoff: cutoffData.cutoff,
                                        verified_at: item.verified_at,
                                        is_lock: item.is_lock,
                                        reason: isVerified ? 'VERIFIED' : 'LOCKED'
                                    });
                                    return;
                                }
                                
                                // Skip if same date AND same shift
                                var itemShift = parseInt(item.shift);
                                if (date === currentDate && itemShift === parseInt(currentShift)) {
                                    console.warn('⚠️ SKIPPED: Same date AND shift', {
                                        id: item.id,
                                        assy: item.assy,
                                        shift: itemShift,
                                        reason: 'Same as target (' + currentDate + ' Shift ' + currentShift + ')'
                                    });
                                    return;
                                }
                                
                                console.log('✅ ACCEPTED:', item.id, item.assy, 'Shift', itemShift, 'CO' + cutoffData.cutoff);
                                
                                allItems.push({
                                    item: item,
                                    cutoff: cutoffData.cutoff,
                                    shift: itemShift
                                });
                            });
                        }
                    });
                    
                    // Sort items: shift -> cutoff -> seq SIREP -> listing_id (pemecah seri)
                    allItems.sort(function(a, b) {
                        if (a.shift !== b.shift) return a.shift - b.shift;
                        if (a.cutoff !== b.cutoff) return a.cutoff - b.cutoff;
                        return ((parseInt(a.item.seq) || 0) - (parseInt(b.item.seq) || 0))
                            || ((parseInt(a.item.listing_id) || 0) - (parseInt(b.item.listing_id) || 0));
                    });
                    
                    // Build HTML from sorted items
                    allItems.forEach(function(obj) {
                        var item = obj.item;
                        var cutoffData = { cutoff: obj.cutoff };
                                
                        html += '<div class="cutoff-item item-source" ';
                        html += 'data-id="' + item.id + '" ';
                        html += 'data-source-id="' + item.id + '" ';
                        html += 'data-source-date="' + date + '" ';
                        html += 'data-source-shift="' + obj.shift + '" ';
                        html += 'data-source-cutoff="' + obj.cutoff + '" ';
                        html += 'data-assy="' + item.assy + '" ';
                        html += 'data-assycode="' + (item.assycode || '') + '" ';
                        html += 'data-listing-id="' + (item.listing_id || 0) + '" ';
                        html += 'data-seq="' + (item.seq || 0) + '" ';
                        html += 'data-plt="' + (item.plt || 0) + '" ';
                        html += 'data-mode="' + (item.mode || 0) + '" ';
                        html += 'data-snp="' + (item.snp || 0) + '" ';
                        html += 'data-snpa="' + (item.snpa || 0) + '" ';
                        html += 'data-is-transfer="1" ';
                        html += 'data-max-qty="' + item.qty + '" ';
                        html += 'draggable="true">';
                        html += '<div class="d-flex justify-content-between align-items-center">';
                        html += '<div class="item-head flex-grow-1">';
                        html += '<span class="item-code">' + (item.assycode || '') + '</span> ';
                        html += '<span class="item-name">' + item.assy + '</span>';
                        html += '<div class="source-info-badges mt-1">';
                        html += '<span class="badge bg-info badge-sm">' + moment(date).format('DD MMM') + '</span> ';
                        html += '<span class="badge bg-warning badge-sm">Shift ' + obj.shift + '</span> ';
                        html += '<span class="badge bg-primary badge-sm">CO' + obj.cutoff + '</span>';
                        html += '</div>';
                        html += '</div>';
                        html += '<input type="number" class="form-control form-control-sm w-60 text-end vs-item-qty ms-2" ';
                        html += 'value="' + item.qty + '" min="1" max="' + item.qty + '">';
                        html += '</div>';
                        html += '</div>';
                        
                        totalItems++;
                    });
                    
                    if (totalItems > 0) {
                        $list.html(html);
                        $info.html('<strong>Ditemukan ' + totalItems + ' item.</strong> Drag ke target cutoff.');
                    } else {
                        $info.html('<span class="text-warning">Tidak ada item yang tersedia dari shift lain.</span>');
                    }
                } else {
                    $info.html('<span class="text-info">Tidak ada item yang tersedia (sudah verified atau kosong).</span>');
                }
            },
            error: function(xhr) {
                $list.html('');
                $info.html('<span class="text-danger">Gagal memuat data.</span>');
                Swal.fire('Error!', 'Gagal memuat data sumber', 'error');
            }
        });
    }

    // Initialize drag and drop
    function initializeDragDrop() {
        var draggedItem = null;
        var dragSource = null;

        // Drag start event untuk cutoff-item
        $(document).on('dragstart', '.cutoff-item', function(e) {
            draggedItem = $(this);
            dragSource = $(this).hasClass('item-source') ? 'source' : 'target';
            $(this).addClass('dragging');
            e.originalEvent.dataTransfer.effectAllowed = 'move';
        });

        // Drag end event
        $(document).on('dragend', '.cutoff-item', function(e) {
            $(this).removeClass('dragging');
            $('.cutoff-drop-zone').removeClass('drag-over');
            draggedItem = null;
            dragSource = null;
        });

        // Drag over cutoff drop zone
        $(document).on('dragover', '.cutoff-drop-zone', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).addClass('drag-over');
            e.originalEvent.dataTransfer.dropEffect = 'move';
        });

        // Drag leave cutoff drop zone
        $(document).on('dragleave', '.cutoff-drop-zone', function(e) {
            $(this).removeClass('drag-over');
        });

        // Drop on cutoff drop zone
        $(document).on('drop', '.cutoff-drop-zone', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).removeClass('drag-over');
            
            if (draggedItem && !draggedItem.hasClass('dropping')) {
                draggedItem.addClass('dropping'); // Prevent duplicate drops
                
                var newCutOff = $(this).data('cutoff');
                var newShift = $(this).data('shift');
                
                if (dragSource === 'source') {
                    // Move from source to target
                    // Update item attributes
                    draggedItem.attr('data-cutoff', newCutOff);
                    draggedItem.attr('data-shift', newShift);
                    
                    // Remove source classes and add transfer class
                    draggedItem.removeClass('item-source').addClass('item-target is-transfer');
                    
                    // Move to target zone
                    $(this).append(draggedItem);
                    
                } else {
                    // Move within target zones
                    draggedItem.attr('data-cutoff', newCutOff);
                    draggedItem.attr('data-shift', newShift);
                    $(this).append(draggedItem);
                }
                
                setTimeout(function() {
                    if (draggedItem) {
                        draggedItem.removeClass('dropping');
                    }
                }, 100);
                
                recomputeAll();
                
                // Clear draggedItem
                draggedItem = null;
                dragSource = null;
            }
        });

        // Allow dragging back to source list (to remove from target)
        $(document).on('dragover', '#available-assy-container', function(e) {
            e.preventDefault();
            $(this).addClass('drag-over');
        });

        $(document).on('dragleave', '#available-assy-container', function(e) {
            $(this).removeClass('drag-over');
        });

        $(document).on('drop', '#available-assy-container', function(e) {
            e.preventDefault();
            $(this).removeClass('drag-over');
            
            if (draggedItem && dragSource === 'target') {
                var isTransfer = draggedItem.attr('data-is-transfer') === '1';
                
                if (isTransfer) {
                    // Can return to source - restore item-source class
                    draggedItem.removeClass('item-target is-transfer').addClass('item-source');
                    $(this).append(draggedItem);
                } else {
                    // Original target item - just remove it
                    draggedItem.remove();
                }
                
                recomputeAll();
            }
        });

        // Update stats when quantity changes
        $(document).on('input change', '.vs-item-qty', function() {
            var cutoffZone = $(this).closest('.cutoff-drop-zone');
            if (cutoffZone.length) {
                recompute(cutoffZone[0]);
            }
        });
    }

    // Recompute capacity for a specific cutoff
    function recompute(el) {
        var $el = $(el);
        var cutoff = $el.data('cutoff');
        var capacity;
        
        if (cutoff === 5) {
            capacity = parseFloat($('#verificationModal').data('cutoff5-capacity')) || 0;
        } else {
            capacity = parseFloat($('#verificationModal').data('normal-cutoff-capacity')) || 0;
        }
        
        var sum = 0;
        $el.find('.vs-item-qty').each(function() {
            sum += (parseInt($(this).val() || 0, 10) || 0);
        });
        
        // Update badges in header
        var $section = $el.closest('.cutoff-section');
        $section.find('.cutoff-badges .bg-danger').text('Used: ' + sum);
        $section.find('.cutoff-badges .bg-success').text('Rem: ' + (capacity - sum).toFixed(2));
        
        // Add over-capacity warning
        if (sum > capacity) {
            $el.addClass('over-capacity');
        } else {
            $el.removeClass('over-capacity');
        }
    }

    // Recompute all cutoffs
    function recomputeAll() {
        $('.cutoff-drop-zone').each(function() {
            recompute(this);
        });
    }

    // Update cut-off stats (legacy function name for compatibility)
    function updateCutOffStats() {
        recomputeAll();
    }

    // Verify schedule button
    $('#btn-verify-schedule').click(function() {
        var conveyorId = $('#verificationModal').data('conveyor-id');
        var date = $('#verificationModal').data('date');
        var shift = $('#verificationModal').data('shift');

        // Collect all cutoffs data from the modal
        var cutoffs = [];
        var transferred = []; // Track transferred items separately
        
        $('#shifts-container .cutoff-drop-zone').each(function() {
            var cutoffNumber = $(this).data('cutoff');
            var items = [];
            
            $(this).find('.cutoff-item').each(function() {
                var $item = $(this);
                var itemData = $item.data();
                var qty = parseInt($item.find('.vs-item-qty').val()) || 0;
                var isTransfer = $item.attr('data-is-transfer') === '1';
                
                if (qty > 0) {
                    var itemObj = {
                        id: itemData.id || 0,
                        listing_id: itemData.listingId || 0,
                        assy: itemData.assy || '',
                        assycode: itemData.assycode || '',
                        qty: qty,
                        seq: itemData.seq || 0,
                        plt: itemData.plt || 0,
                        mode: itemData.mode || 0,
                        snp: itemData.snp || 0,
                        snpa: itemData.snpa || 0,
                        type: itemData.type || 'current'
                    };
                    
                    // If this is a transferred item, add to transferred array
                    if (isTransfer && itemData.sourceId) {
                        transferred.push({
                            source_id: itemData.sourceId,
                            source_date: itemData.sourceDate,
                            source_shift: itemData.sourceShift,
                            target_cutoff: cutoffNumber,
                            qty: qty
                        });
                        itemObj.source_id = itemData.sourceId;
                        itemObj.source_date = itemData.sourceDate;
                    }
                    
                    items.push(itemObj);
                }
            });
            
            cutoffs.push({
                cutoff: cutoffNumber,
                items: items
            });
        });

        // Qty yang hilang dari layar tidak dipindah ke mana pun: begitu dikunci, ia tidak
        // punya kanban (kasus C1 16-10-2026: CO3 1LB01 35 pcs). Tampilkan sebelum dikunci.
        var initialTotal = parseInt($('#verificationModal').data('initial-total')) || 0;
        var postedTotal = cutoffs.reduce(function(sum, co) {
            return sum + co.items.reduce(function(s, item) { return s + item.qty; }, 0);
        }, 0);
        var shrinkHtml = '';
        if (postedTotal < initialTotal) {
            shrinkHtml = '<div class="alert alert-danger text-start mt-2 mb-0">' +
                '<i class="fas fa-exclamation-circle"></i> Total shift ini <strong>berkurang ' +
                (initialTotal - postedTotal) + ' pcs</strong> dari jadwal (' + initialTotal + ' &rarr; ' +
                postedTotal + '). Qty yang dihapus dari layar tidak dipindah ke shift lain dan ' +
                '<strong>tidak akan mendapat kanban</strong>. Batalkan bila tidak disengaja.</div>';
        }

        // Assy yang akan dikunci tanpa master circuit/shikake di conveyor ini tidak mendapat
        // kanban. Diperiksa ulang di sini karena item bisa ditarik dari tanggal lain.
        var postedAssy = [];
        cutoffs.forEach(function(co) {
            co.items.forEach(function(item) {
                if (item.assy && postedAssy.indexOf(item.assy) === -1) {
                    postedAssy.push(item.assy);
                }
            });
        });

        var allowPastDate = $('#verificationModal').data('allow-past-date') === true;
        var pastDateHtml = allowPastDate
            ? '<div class="alert alert-danger text-start mt-2 mb-0"><i class="fas fa-calendar-times"></i> ' +
              '<strong>Tanggal sudah lewat.</strong> Verify ini memakai hak admin; saldo sisa lot ikut berubah ' +
              'dan jumlah cetak verify berikutnya bisa bergeser.</div>'
            : '';

        fetchAssyWithoutMaster(postedAssy).then(function(missing) {
            var masterHtml = '';
            if (missing.length) {
                masterHtml = '<div class="alert alert-warning text-start mt-2 mb-0">' +
                    '<i class="fas fa-exclamation-triangle"></i> <strong>' + missing.length +
                    ' assy belum punya master circuit/shikake</strong> di conveyor ini dan ' +
                    '<strong>tidak akan mendapat kanban</strong>: ' + $('<div>').text(missing.join(', ')).html() +
                    '. Import master circuit/shikake dengan kolom assy tersebut dulu bila kanbannya diperlukan.</div>';
            }

            Swal.fire({
                title: 'Verify This Schedule?',
                html: '<p>This will save any changes and lock the schedule for:</p>' +
                      '<ul style="text-align: left; display: inline-block;">' +
                      '<li><strong>Conveyor:</strong> ' + $('#modal-conveyor').text() + '</li>' +
                      '<li><strong>Date:</strong> ' + $('#modal-date').text() + '</li>' +
                      '<li><strong>Shift:</strong> ' + $('#modal-shift').text() + '</li>' +
                      '</ul>' +
                      pastDateHtml +
                      shrinkHtml +
                      masterHtml +
                      '<p class="text-warning mt-2"><i class="fas fa-exclamation-triangle"></i> Once verified, the schedule cannot be modified or regenerated.</p>',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#28a745',
                cancelButtonColor: '#6c757d',
                confirmButtonText: 'Yes, verify it!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: routeUrls.verify,
                        type: 'POST',
                        contentType: 'application/json',
                        headers: {
                            'X-CSRF-TOKEN': routeUrls.csrfToken
                        },
                        data: JSON.stringify({
                            conveyor_id: conveyorId,
                            date: date,
                            shift: shift,
                            cutoffs: cutoffs,
                            transferred: transferred,
                            listing_token: $('#verificationModal').data('listing-token') || '',
                            allow_past_date: allowPastDate
                        }),
                        beforeSend: function() {
                            $('#btn-verify-schedule').prop('disabled', true)
                                .html('<i class="fas fa-spinner fa-spin"></i> Verifying...');
                        },
                        success: function(response) {
                            $('#verificationModal').modal('hide');
                            scheduleVerificationTable.ajax.reload();
                            if (response.warning) {
                                // Terkunci, tetapi SIREP tidak bisa dipastikan — jangan hilang sendiri.
                                Swal.fire({
                                    icon: 'warning',
                                    title: 'Verified — SIREP tidak dapat diperiksa',
                                    text: response.message
                                });
                                return;
                            }
                            Swal.fire({
                                icon: 'success',
                                title: 'Verified!',
                                text: response.message,
                                timer: 2000,
                                showConfirmButton: false
                            });
                        },
                        error: function(xhr) {
                            var res = xhr.responseJSON || {};

                            // Listing berubah (di SIREP atau oleh proses lain) — tidak ada yang
                            // dikunci. Muat ulang form dengan jadwal yang sudah disusun ulang.
                            if (xhr.status === 409 && res.code === 'listing_changed') {
                                scheduleVerificationTable.ajax.reload(null, false);
                                Swal.fire({
                                    icon: 'warning',
                                    title: res.title || 'Listing berubah — belum diverifikasi',
                                    html: '<div class="text-start">' + escapeHtml(res.message) +
                                        htmlList(res.refresh && res.refresh.changes) + '</div>',
                                    confirmButtonText: res.selesai ? 'Tutup' : 'Muat jadwal terbaru'
                                }).then(function() {
                                    if (res.selesai) {
                                        $('#verificationModal').modal('hide');
                                        return;
                                    }
                                    loadVerificationDetails(conveyorId, date, shift, false,
                                        res.refresh || { status: 'refreshed', message: res.message, changes: [] });
                                });
                                return;
                            }

                            var message = res.message || 'Failed to verify schedule';
                            Swal.fire('Error!', message, 'error');
                        },
                        complete: function() {
                            $('#btn-verify-schedule').prop('disabled', false)
                                .html('<i class="fas fa-check"></i> Verify');
                        }
                    });
                }
            });
        });
    });
});
