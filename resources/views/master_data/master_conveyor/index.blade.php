@extends('layouts.master')

@section('title', 'Conveyor Data')

@section('breadcrumb')
    <x-page-header menu-code="master_conveyor" />
@endsection

@section('content')
<div class="container-fluid">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Conveyor Data</h5>
            <div class="card-tools">
                <button type="button" class="btn btn-outline-primary btn-sm" id="btn-sirep-sync">
                    <i class="fa-solid fa-cloud-arrow-down me-1"></i> Sync Kapasitas SIREP
                </button>
                @if(auth()->user()->hasMenuPermission('master_conveyor', 'can_create'))
                    <button type="button" class="btn btn-primary btn-sm" id="btn-add-conveyor">
                        <i class="fa-solid fa-plus me-1"></i> Tambah Conveyor
                    </button>
                @endif
            </div>
        </div>
        <div class="card-body">
            <div class="cv-info mb-3">
                Dari SIREP hanya <strong>kapasitas normal</strong> dan <strong>kapasitas lembur</strong> yang ditarik,
                dicocokkan lewat nama conveyor (atau <strong>Nama di SIREP</strong> bila diisi). Sync bisa per baris
                atau semua conveyor, dan Anda memilih mana yang diperbarui. Bila di SIREP tidak ada, kosong, atau 0,
                data lama tetap dipakai. Kapasitas juga bisa diisi manual lewat Edit.
                Jumlah shift tidak disimpan &mdash; ia dihitung per tanggal saat generate, dari listing
                dibanding kapasitas lembur. Hari 1 shift dijadwalkan di Mulai Shift; hari 2 shift selalu
                mulai dari shift 1.
            </div>

            <style>
                /* Warna ditulis eksplisit agar tidak mewarisi alert tema yang kontrasnya rendah. */
                .cv-info{
                    background:#EEF4FA; border:1px solid #C9DAEA; border-left:4px solid #2C6FA8;
                    color:#1F3247; border-radius:6px; padding:12px 16px; font-size:.86rem; line-height:1.6;
                }
                .cv-info strong{color:#12283D}
                .cv-info .badge{vertical-align:baseline}
            </style>

            <!-- Filters -->
            <div class="row mb-3">
                <div class="col-md-4">
                    <label for="filter_area" class="form-label">Area :</label>
                    <select class="form-select select2" id="filter_area">
                        <option value="">- All Area -</option>
                        @foreach($areas as $area)
                            <option value="{{ $area->id }}">{{ $area->area }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="filter_status" class="form-label">Status :</label>
                    <select class="form-select" id="filter_status">
                        <option value="">- Semua Status -</option>
                        <option value="active">Aktif</option>
                        <option value="inactive">Nonaktif</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="filter_family" class="form-label">Family :</label>
                    <select class="form-select select2" id="filter_family">
                        <option value="">- All Family -</option>
                        @foreach($families as $family)
                            <option value="{{ $family->id }}">{{ $family->family }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="table-responsive">
                <table id="master-conveyor-table" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th width="5%">No</th>
                            <th>Area</th>
                            <th>Conveyor</th>
                            <th>Status</th>
                            <th class="text-end">Kapasitas Lembur</th>
                            <th>Family</th>
                            <th>Capacity/Shift</th>
                            <th>Sinkron Terakhir</th>
                            <th>Pallet Qty</th>
                            <th class="text-center">Mulai Shift<br><small class="fw-normal text-muted">hari 1 shift</small></th>
                            <th width="10%">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@include('master_data.master_conveyor.form')

<!-- Hasil sinkronisasi SIREP -->
<div class="modal fade" id="sirepSyncModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fa-solid fa-cloud-arrow-down me-2"></i> <span id="sirep-sync-title">Sync Kapasitas dari SIREP</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info py-2 small mb-3" id="sirep-sync-message">
                    Memuat pratinjau...
                </div>

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <small class="text-muted">
                        Hanya conveyor yang dicentang yang diperbarui. Kapasitas isian manual tidak dicentang otomatis.
                    </small>
                    <div class="form-check mb-0" id="sirep-only-diff-wrap">
                        <input type="checkbox" class="form-check-input" id="sirep-only-diff" checked>
                        <label class="form-check-label small" for="sirep-only-diff">Sembunyikan yang sama</label>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle" id="sirep-sync-table">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center" width="40">
                                    <input type="checkbox" class="form-check-input" id="sirep-check-all" aria-label="Pilih semua">
                                </th>
                                <th>Conveyor</th>
                                <th>Nama di SIREP</th>
                                <th class="text-end">Kapasitas normal</th>
                                <th class="text-end">Kapasitas lembur</th>
                                <th>Keterangan</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Tutup</button>
                @if(auth()->user()->hasMenuPermission('master_conveyor', 'can_update'))
                    <button type="button" class="btn btn-primary btn-sm" id="btn-sirep-apply" disabled>
                        <i class="fa-solid fa-check me-1"></i> Perbarui <span id="sirep-pilih-jumlah">0</span> conveyor
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
    <script>
        $(function () {
            // Initialize Select2 for filters
            $('#filter_area, #filter_family').select2({
                theme: 'bootstrap-5',
                allowClear: true,
                width: '100%',
                placeholder: function() {
                    return $(this).data('placeholder') || 'Select...';
                }
            });

            // DataTable
            var table = $('#master-conveyor-table').DataTable({
                processing: true,
                serverSide: true,
                responsive: true,
                ajax: {
                    url: "{{ route('master-data.master-conveyor.datatable') }}",
                    data: function(d) {
                        d.area_id = $('#filter_area').val();
                        d.family_id = $('#filter_family').val();
                        d.status = $('#filter_status').val();
                    }
                },
                columns: [
                    { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                    { data: 'area_name', name: 'area.area' },
                    { data: 'conveyor', name: 'conveyor' },
                    { data: 'status_label', name: 'is_active', className: 'text-center' },
                    { data: 'ot_label', name: 'overtime_capacity', className: 'text-end' },
                    { data: 'family_names', name: 'family_names', orderable: false },
                    { data: 'capacity_label', name: 'capacity' },
                    { data: 'synced_label', name: 'capacity_synced_at' },
                    { data: 'pallet_qty', name: 'pallet_qty' },
                    { data: 'shift_start', name: 'shift_start', className: 'text-center' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ],
                pageLength: 50
            });

            // Filter change events
            $('#filter_area, #filter_family, #filter_status').on('change', function() {
                table.ajax.reload();
            });

            // Initialize Select2 for form
            function initFormSelect2() {
                $('#master_area_id').select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#masterConveyorModal'),
                    placeholder: 'Select Area'
                });

                $('#family_ids').select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#masterConveyorModal'),
                    placeholder: 'Select Family',
                    allowClear: true
                });
            }

            // ── Sinkronisasi kapasitas dari SIREP ─────────────────────────────
            // Pratinjau dulu (tidak menulis apa pun), lalu hanya yang dicentang diterapkan.
            var sirepPreviewUrl = "{{ route('master-data.master-conveyor.sirep-preview') }}";
            var sirepApplyUrl   = "{{ route('master-data.master-conveyor.sirep-apply') }}";
            var sirepAddUrl     = "{{ route('master-data.master-conveyor.sirep-add') }}";
            var conveyorUrl     = "{{ route('master-data.master-conveyor.index') }}";
            var canUpdateConveyor = @json(auth()->user()->hasMenuPermission('master_conveyor', 'can_update'));
            var sirepPermintaan = 0;

            function esc(teks) {
                return $('<span>').text(teks ?? '').html().replace(/"/g, '&quot;');
            }

            function pesanGagal(xhr, cadangan) {
                return (xhr.responseJSON && xhr.responseJSON.message) || cadangan;
            }

            function nilaiKapasitas(lama, baru) {
                var kosong = '<span class="text-muted">kosong</span>';
                if (lama === baru) return lama ?? kosong;

                return '<span class="text-muted">' + (lama ?? 'kosong') + '</span> &rarr; <strong class="text-success">' + baru + '</strong>';
            }

            function renderSirepRows(rows) {
                var badge = {
                    berubah: '<span class="badge bg-warning text-dark">berbeda</span>',
                    baru:    '<span class="badge bg-primary">baru di SIREP</span>',
                    hilang:  '<span class="badge bg-secondary">tidak ada di SIREP</span>',
                    kosong:  '<span class="badge bg-secondary">kosong di SIREP</span>',
                    sama:    '<span class="badge bg-success">sama</span>'
                };
                var satu = rows.length === 1;
                var html = rows.map(function (r) {
                    var baru  = r.state === 'baru';
                    var pilih = r.state === 'berubah' && canUpdateConveyor
                        ? '<input type="checkbox" class="form-check-input sirep-pilih" value="' + r.id + '" aria-label="Pilih ' + esc(r.conveyor) + '"'
                          + (!r.manual || satu ? ' checked' : '') + '>'
                        : '';
                    var tambah = baru && canUpdateConveyor
                        ? ' <button type="button" class="btn btn-outline-primary btn-sm ms-2 btn-sirep-add" data-nama="' + esc(r.sirep_name) + '">'
                          + '<i class="fa-solid fa-plus me-1"></i>Tambahkan</button>'
                        : '';

                    return '<tr data-state="' + r.state + '">' +
                        '<td class="text-center">' + pilih + '</td>' +
                        '<td>' + (baru ? '<span class="text-muted">belum ada</span>' : esc(r.conveyor)) + '</td>' +
                        '<td>' + (r.sirep_name ? esc(r.sirep_name) : '<span class="text-muted">&mdash;</span>') + '</td>' +
                        '<td class="text-end">' + (baru ? (r.normal_capacity ?? '-') : nilaiKapasitas(r.capacity_lama, r.normal_baru)) + '</td>' +
                        '<td class="text-end">' + (baru ? (r.overtime_capacity ?? '-') : nilaiKapasitas(r.overtime_lama, r.overtime_baru)) + '</td>' +
                        '<td>' + badge[r.state] + ' <small class="text-muted">' + (r.state === r.status ? '' : esc(r.status)) + '</small>' + tambah + '</td>' +
                        '</tr>';
                }).join('');

                $('#sirep-sync-table tbody').html(html);
                $('#sirep-only-diff-wrap').toggle(!satu);
                saringSirepRows();
                hitungPilihan();
            }

            // Satu conveyor selalu ditampilkan, juga bila kapasitasnya sudah sama.
            function saringSirepRows() {
                var rows = $('#sirep-sync-table tbody tr[data-state]');
                rows.show();
                if (rows.length > 1 && $('#sirep-only-diff').is(':checked')) rows.filter('[data-state="sama"]').hide();
            }

            function hitungPilihan() {
                var semua = $('.sirep-pilih'), n = semua.filter(':checked').length;
                $('#sirep-pilih-jumlah').text(n);
                $('#btn-sirep-apply').prop('disabled', n === 0);
                $('#sirep-check-all').prop({
                    disabled: semua.length === 0,
                    checked: n > 0 && n === semua.length,
                    indeterminate: n > 0 && n < semua.length
                });
            }

            function bukaSirep(id, btn) {
                var ikon = btn.html(), nomor = ++sirepPermintaan;
                btn.prop('disabled', true).html('<i class="fa-solid fa-spinner fa-spin"></i>');

                $('#sirep-sync-message').removeClass('alert-danger').addClass('alert-info').text('Menghubungi SIREP...');
                $('#sirep-sync-table tbody').empty();
                hitungPilihan();
                $('#sirepSyncModal').modal('show');

                $.get(sirepPreviewUrl, id ? { id: id } : {})
                    .done(function (res) {
                        if (nomor !== sirepPermintaan) return;
                        $('#sirep-sync-message').text(res.message);
                        renderSirepRows(res.data.rows);
                    })
                    .fail(function (xhr) {
                        if (nomor !== sirepPermintaan) return;
                        $('#sirep-sync-message').removeClass('alert-info').addClass('alert-danger')
                            .text(pesanGagal(xhr, 'Gagal menghubungi API SIREP.'));
                    })
                    .always(function () {
                        btn.prop('disabled', false).html(ikon);
                    });
            }

            $('#btn-sirep-sync').on('click', function () { bukaSirep(null, $(this)); });
            $(document).on('click', '.btn-sirep-row', function () { bukaSirep($(this).data('id'), $(this)); });
            $(document).on('change', '.sirep-pilih', hitungPilihan);
            $('#sirep-only-diff').on('change', saringSirepRows);
            $('#sirep-check-all').on('change', function () {
                $('.sirep-pilih').prop('checked', this.checked);
                hitungPilihan();
            });

            // Tambahkan satu conveyor baru dari SIREP. Namanya bisa diganti sesudahnya lewat Edit.
            $(document).on('click', '.btn-sirep-add', function () {
                var btn = $(this);
                btn.prop('disabled', true).html('<i class="fa-solid fa-spinner fa-spin me-1"></i>Menambahkan...');

                $.post(sirepAddUrl, { _token: '{{ csrf_token() }}', sirep_name: btn.attr('data-nama') })
                    .done(function (res) {
                        btn.closest('td').find('.badge').attr('class', 'badge bg-success').text('ditambahkan');
                        btn.remove();
                        table.ajax.reload(null, false);
                    })
                    .fail(function (xhr) {
                        Swal.fire('Gagal!', esc(pesanGagal(xhr, 'Gagal menambahkan conveyor.')), 'error');
                        btn.prop('disabled', false).html('<i class="fa-solid fa-plus me-1"></i>Tambahkan');
                    });
            });

            $('#btn-sirep-apply').on('click', function () {
                var btn = $(this);
                var ids = $('.sirep-pilih:checked').map(function () { return Number(this.value); }).get();
                if (!ids.length) return;

                btn.prop('disabled', true);

                $.post(sirepApplyUrl, { _token: '{{ csrf_token() }}', ids: ids })
                    .done(function (res) {
                        var isi = res.data.rows.filter(function (r) { return r.diterapkan; }).map(function (r) {
                            return '<tr><td>' + esc(r.conveyor) + '</td>' +
                                '<td class="text-end">' + nilaiKapasitas(r.capacity_lama, r.normal_baru) + '</td>' +
                                '<td class="text-end">' + nilaiKapasitas(r.overtime_lama, r.overtime_baru) + '</td></tr>';
                        }).join('');

                        $('#sirepSyncModal').modal('hide');
                        table.ajax.reload(null, false);
                        Swal.fire({
                            icon: isi ? 'success' : 'info',
                            title: isi ? 'Kapasitas diperbarui' : 'Tidak ada perubahan',
                            html: '<p class="small">' + esc(res.message) + '</p>' + (isi
                                ? '<div style="max-height:320px;overflow:auto"><table class="table table-sm small text-start mb-0">'
                                  + '<thead><tr><th>Conveyor</th><th class="text-end">Normal</th><th class="text-end">Lembur</th></tr></thead>'
                                  + '<tbody>' + isi + '</tbody></table></div>'
                                : '')
                        });
                    })
                    .fail(function (xhr) {
                        Swal.fire('Gagal!', esc(pesanGagal(xhr, 'Gagal memperbarui kapasitas.')), 'error');
                    })
                    .always(hitungPilihan);
            });

            // Tambah Conveyor
            $('#btn-add-conveyor').on('click', function () {
                $('#masterConveyorForm')[0].reset();
                $('#conveyor_id').val('');
                $('#deactivated_note').text('');
                $('#capacity_synced_display').text('belum pernah');
                initFormSelect2();
                $('#master_area_id').val('').trigger('change');
                $('#family_ids').val([]).trigger('change');
                $('#masterConveyorModalLabel').text('Tambah Conveyor');
                $('.error-text').text('');
                $('#masterConveyorModal').modal('show');
            });

            // Hapus Conveyor
            $(document).on('click', '.btn-delete', function () {
                var id = $(this).data('id'), nama = $(this).attr('data-nama');

                Swal.fire({
                    title: 'Hapus conveyor?',
                    text: 'Conveyor ' + nama + ' akan dihapus. Conveyor yang sudah dipakai tidak bisa dihapus.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, hapus',
                    cancelButtonText: 'Batal'
                }).then(function (hasil) {
                    if (!hasil.isConfirmed) return;

                    $.post(conveyorUrl + '/' + id, { _token: '{{ csrf_token() }}', _method: 'DELETE' })
                        .done(function (res) {
                            table.ajax.reload(null, false);
                            Swal.fire('Berhasil!', esc(res.message), 'success');
                        })
                        .fail(function (xhr) {
                            Swal.fire('Gagal!', esc(pesanGagal(xhr, 'Gagal menghapus conveyor.')), 'error');
                        });
                });
            });

            // Edit Conveyor
            $(document).on('click', '.btn-edit', function () {
                var id = $(this).data('id');
                $.ajax({
                    url: "{{ route('master-data.master-conveyor.index') }}/" + id + "/edit",
                    type: 'GET',
                    success: function (response) {
                        const conveyor = response.data || response;

                        $('#conveyor_id').val(conveyor.id);
                        $('#conveyor').val(conveyor.conveyor);
                        $('#masterConveyorModalLabel').text('Edit Conveyor — ' + conveyor.conveyor);
                        $('#sirep_conveyor_code').val(conveyor.sirep_conveyor_code || '');
                        $('#is_active').val(conveyor.is_active ? '1' : '0');
                        $('#deactivated_note').text(
                            !conveyor.is_active && conveyor.deactivated_label ? 'Nonaktif sejak ' + conveyor.deactivated_label + '.' : ''
                        );
                        $('#pallet_qty').val(conveyor.pallet_qty);
                        $('#shift_start').val(conveyor.shift_start || 1);
                        $('#capacity').val(conveyor.capacity);
                        $('#overtime_capacity').val(conveyor.overtime_capacity);
                        $('#capacity_synced_display').text(conveyor.capacity_synced_label || (conveyor.capacity ? 'diisi manual' : 'belum pernah'));


                        initFormSelect2();
                        
                        $('#master_area_id').val(conveyor.master_area_id).trigger('change');
                        $('#family_ids').val(conveyor.family_ids).trigger('change');

                        $('#masterConveyorModalLabel').text('Edit Conveyor');
                        $('.error-text').text('');
                        $('#masterConveyorModal').modal('show');
                    },
                    error: function (xhr) {
                        Swal.fire('Error!', 'Failed to load conveyor data', 'error');
                    }
                });
            });

            // Save Conveyor
            $('#masterConveyorForm').submit(function (e) {
                e.preventDefault();
                $('.error-text').text('');

                var formData = $(this).serialize();
                var conveyorId = $('#conveyor_id').val();
                var url = conveyorId ? "{{ route('master-data.master-conveyor.index') }}/" + conveyorId : "{{ route('master-data.master-conveyor.store') }}";

                if (conveyorId) {
                    formData += '&_method=PUT';
                }

                $.ajax({
                    url: url,
                    type: 'POST',
                    data: formData,
                    success: function (response) {
                        $('#masterConveyorModal').modal('hide');
                        table.ajax.reload();
                        Swal.fire('Success!', response.message, 'success');
                    },
                    error: function (xhr) {
                        if (xhr.status === 422) {
                            var errors = xhr.responseJSON.errors;
                            $.each(errors, function (key, value) {
                                // Handle array field errors
                                var errorKey = key.replace('.', '_');
                                $('.' + errorKey + '_error').text(value[0]);
                            });
                        } else {
                            Swal.fire('Error!', xhr.responseJSON.message || 'Something went wrong', 'error');
                        }
                    }
                });
            });


        });
    </script>
@endsection
