@extends('layouts.master')

@section('title', 'Area Data')

@section('breadcrumb')
    <x-page-header menu-code="master_area" />
@endsection

@section('content')
<div class="container-fluid">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Area Data List</h5>
            <div class="card-tools">
                @if(auth()->user()->hasMenuPermission('master_area', 'can_create'))
                    <button type="button" class="btn btn-primary btn-sm" id="btn-add">
                        <i class="fa-solid fa-plus me-1"></i> Add Area Data
                    </button>
                @endif
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table id="master-area-table" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th width="5%">No</th>
                            <th>Area</th>
                            <th width="22%">Aturan Urutan Cut Off</th>
                            <th width="14%">Dikerjakan di</th>
                            <th width="15%">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@include('master_data.master_area.form')
@endsection

@section('script')
<script>
    $(function () {
        // DataTable
        var table = $('#master-area-table').DataTable({
            processing: true,
            serverSide: true,
            responsive: true,
            ajax: "{{ route('master-data.master-area.datatable') }}",
            columns: [
                { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                { data: 'area', name: 'area' },
                {
                    data: 'cutoff_print_rule', name: 'cutoff_print_rule', searchable: false, className: 'text-center',
                    render: function (data) {
                        return Number(data) === 1
                            ? '<span class="badge bg-success">ON</span>'
                            : '<span class="badge bg-secondary">OFF</span>';
                    }
                },
                { data: 'pindah_label', name: 'pindah_v3_at', searchable: false, className: 'text-center' },
                { data: 'action', name: 'action', orderable: false, searchable: false }
            ]
        });

        // Switch aturan urutan print cut off: label mengikuti posisi switch
        function setCutoffRule(on) {
            $('#cutoff_print_rule').prop('checked', on);
            $('#cutoff_print_rule_label').text(on ? 'ON' : 'OFF');
        }
        $('#cutoff_print_rule').on('change', function () {
            setCutoffRule(this.checked);
        });

        // Add Area Data Button
        $('#btn-add').click(function () {
            $('#masterAreaForm')[0].reset();
            $('#area_id').val('');
            setCutoffRule(true);
            $('#masterAreaModalLabel').text('Add Area Data');
            $('.error-text').text('');
            $('#masterAreaModal').modal('show');
        });

        // Edit Area Data
        $(document).on('click', '.btn-edit', function () {
            var id = $(this).data('id');
            $.ajax({
                url: "{{ route('master-data.master-area.index') }}/" + id + "/edit",
                type: 'GET',
                success: function (response) {
                    const area = response.data || response;

                    $('#area_id').val(area.id);
                    $('#area').val(area.area);
                    setCutoffRule(Number(area.cutoff_print_rule) === 1 || area.cutoff_print_rule === true);

                    $('#masterAreaModalLabel').text('Edit Area Data');
                    $('.error-text').text('');
                    $('#masterAreaModal').modal('show');
                },
                error: function (xhr) {
                    Swal.fire('Error!', 'Failed to load master area data', 'error');
                }
            });
        });

        // Save Area Data
        $('#masterAreaForm').submit(function (e) {
            e.preventDefault();
            $('.error-text').text('');

            var formData = $(this).serialize();
            var areaId = $('#area_id').val();
            var url = areaId ? "{{ route('master-data.master-area.index') }}/" + areaId : "{{ route('master-data.master-area.store') }}";
            var method = areaId ? 'PUT' : 'POST';

            if (areaId) {
                formData += '&_method=PUT';
            }

            $.ajax({
                url: url,
                type: 'POST',
                data: formData,
                success: function (response) {
                    $('#masterAreaModal').modal('hide');
                    table.ajax.reload();
                    Swal.fire('Success!', response.message, 'success');
                },
                error: function (xhr) {
                    if (xhr.status === 422) {
                        var errors = xhr.responseJSON.errors;
                        $.each(errors, function (key, value) {
                            $('.' + key + '_error').text(value[0]);
                        });
                    } else {
                        Swal.fire('Error!', xhr.responseJSON.message || 'Something went wrong', 'error');
                    }
                }
            });
        });

        // Kunci / buka kunci area yang pindah ke e-Kanban v3 (hanya admin)
        $(document).on('click', '.btn-pindah', function () {
            var id = $(this).data('id');
            var area = $('<i>').text($(this).data('area')).html();
            var pindah = Number($(this).data('pindah')) === 1;

            Swal.fire({
                title: pindah ? 'Kunci area ' + area + '?' : 'Buka kunci area ' + area + '?',
                html: pindah
                    ? 'Verifikasi, unverify, print, addition, defect, dan listing manual area ini <b>ditutup di v2</b> dan dilanjutkan di v3. Data dan history tetap bisa dilihat.'
                    : 'Area ini akan dikerjakan lagi di v2. <b>Jangan dibuka bila sudah aktif di v3</b>: barcode kanban bisa dobel dan sisa lotnya berbeda.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: pindah ? 'Ya, kunci' : 'Ya, buka',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (!result.isConfirmed) {
                    return;
                }
                $.ajax({
                    url: "{{ route('master-data.master-area.index') }}/" + id + "/pindah-v3",
                    type: 'POST',
                    data: { _token: '{{ csrf_token() }}', pindah: pindah ? 1 : 0 },
                    success: function (response) {
                        table.ajax.reload(null, false);
                        Swal.fire(pindah ? 'Terkunci' : 'Dibuka', response.message, 'success');
                    },
                    error: function (xhr) {
                        Swal.fire('Error!', xhr.responseJSON?.message || 'Gagal mengubah kunci area', 'error');
                    }
                });
            });
        });

        // Delete Area Data
        $(document).on('click', '.btn-delete', function () {
            var id = $(this).data('id');

            Swal.fire({
                title: 'Are you sure?',
                text: "You won't be able to revert this!",
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#3085d6',
                cancelButtonColor: '#d33',
                confirmButtonText: 'Yes, delete it!'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: "{{ route('master-data.master-area.index') }}/" + id,
                        type: 'DELETE',
                        data: {
                            _token: '{{ csrf_token() }}'
                        },
                        success: function (response) {
                            table.ajax.reload();
                            Swal.fire('Deleted!', response.message, 'success');
                        },
                        error: function (xhr) {
                            Swal.fire('Error!', xhr.responseJSON.message || 'Failed to delete master area', 'error');
                        }
                    });
                }
            });
        });
    });
</script>
@endsection
