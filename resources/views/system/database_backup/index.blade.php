@extends('layouts.master')

@section('title', 'Backup Database')

@section('breadcrumb')
    <x-page-header menu-code="database_backup" />
@endsection

@section('content')
<div class="container-fluid">

    @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fa-solid fa-circle-exclamation me-1"></i>
            {{ $errors->first() }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="row g-3 mb-3">
        <!-- DB Info Card -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-2">
                        <span class="bg-primary bg-opacity-10 text-primary rounded p-2 me-2">
                            <i class="fa-solid fa-database fa-lg"></i>
                        </span>
                        <h6 class="card-title mb-0">Database</h6>
                    </div>
                    <p class="fs-5 fw-semibold mb-0 text-truncate" title="{{ $database }}">{{ $database }}</p>
                    <small class="text-muted">{{ $host }}</small>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-2">
                        <span class="bg-success bg-opacity-10 text-success rounded p-2 me-2">
                            <i class="fa-solid fa-table fa-lg"></i>
                        </span>
                        <h6 class="card-title mb-0">Total Tables</h6>
                    </div>
                    <p class="fs-5 fw-semibold mb-0">{{ number_format($tableCount) }}</p>
                    <small class="text-muted">tabel dalam database</small>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center mb-2">
                        <span class="bg-info bg-opacity-10 text-info rounded p-2 me-2">
                            <i class="fa-solid fa-hard-drive fa-lg"></i>
                        </span>
                        <h6 class="card-title mb-0">Ukuran Database</h6>
                    </div>
                    <p class="fs-5 fw-semibold mb-0">{{ $dbSizeMb ?? '0' }} MB</p>
                    <small class="text-muted">estimasi ukuran data + index</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Backup Action Card -->
    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="fa-solid fa-download me-1"></i> Download SQL Dump
            </h5>
        </div>
        <div class="card-body">
            <p class="text-muted mb-3">
                Unduh file backup database dalam format <strong>.sql</strong> yang dapat digunakan untuk restore.
                Gunakan <strong>Rentang Tanggal</strong> agar file tidak terlalu besar.
            </p>

            <form method="GET" action="{{ route('system.database-backup.download') }}" id="backup-form">
                <div class="mb-3">
                    <label class="form-label fw-semibold d-block">Data yang di-backup</label>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="mode" id="mode-range" value="range"
                               {{ old('mode', 'range') === 'range' ? 'checked' : '' }}>
                        <label class="form-check-label" for="mode-range">Rentang Tanggal</label>
                    </div>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="mode" id="mode-full" value="full"
                               {{ old('mode') === 'full' ? 'checked' : '' }}>
                        <label class="form-check-label" for="mode-full">Semua Data</label>
                    </div>
                </div>

                <div id="range-fields" class="border rounded p-3 mb-3 bg-light-subtle">
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-6 col-md-3">
                            <label for="date_from" class="form-label small mb-1">Dari Tanggal</label>
                            <input type="date" class="form-control form-control-sm" id="date_from" name="date_from"
                                   value="{{ old('date_from', $defaultFrom) }}">
                        </div>
                        <div class="col-sm-6 col-md-3">
                            <label for="date_to" class="form-label small mb-1">Sampai Tanggal</label>
                            <input type="date" class="form-control form-control-sm" id="date_to" name="date_to"
                                   value="{{ old('date_to') }}">
                        </div>
                        <div class="col-md-6">
                            <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Preset rentang">
                                @foreach([7, 20, 30, 60, 90] as $days)
                                    <button type="button" class="btn btn-outline-secondary btn-preset" data-days="{{ $days }}">
                                        {{ $days }} hari
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div class="form-text">
                        Default {{ $defaultDays }} hari terakhir. <strong>Sampai Tanggal</strong> boleh dikosongkan
                        = sampai data terbaru (termasuk jadwal yang sudah dibuat untuk hari-hari ke depan).
                    </div>

                    @if(count($filteredTables))
                        <details class="mt-2 small">
                            <summary class="text-muted">Tabel yang difilter berdasarkan tanggal ({{ count($filteredTables) }})</summary>
                            <table class="table table-sm table-borderless mb-1 mt-1" style="max-width: 520px;">
                                <thead>
                                    <tr class="text-muted">
                                        <th class="ps-0 fw-normal">Tabel</th>
                                        <th class="fw-normal">Kolom tanggal</th>
                                        <th class="fw-normal text-end">Ukuran total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($filteredTables as $t)
                                        <tr>
                                            <td class="ps-0"><code>{{ $t['table'] }}</code></td>
                                            <td><code>{{ $t['column'] }}</code></td>
                                            <td class="text-end">{{ number_format($t['size_mb'], 2) }} MB</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <div class="text-muted">
                                Tabel lain (master, balance kanban, user, menu, dll) selalu disertakan utuh
                                agar hasil restore tetap bisa dipakai.
                            </div>
                        </details>
                    @endif
                </div>

            <div class="alert alert-warning d-flex align-items-start gap-2 mb-3">
                <i class="fa-solid fa-triangle-exclamation mt-1"></i>
                <div>
                    <strong>Perhatian:</strong> Proses backup bisa memerlukan beberapa saat tergantung ukuran database.
                    Jangan tutup browser atau refresh halaman selama proses berlangsung.
                </div>
            </div>

            <div class="mb-3">
                <h6 class="text-muted small mb-1">Detail Backup</h6>
                <table class="table table-sm table-borderless" style="max-width: 400px;">
                    <tr>
                        <td class="text-muted ps-0" width="140">Koneksi</td>
                        <td><span class="badge bg-secondary">{{ strtoupper($connection) }}</span></td>
                    </tr>
                    <tr>
                        <td class="text-muted ps-0">Host</td>
                        <td>{{ $host }}</td>
                    </tr>
                    <tr>
                        <td class="text-muted ps-0">Database</td>
                        <td>{{ $database }}</td>
                    </tr>
                    <tr>
                        <td class="text-muted ps-0">User</td>
                        <td>{{ $username }}</td>
                    </tr>
                    <tr>
                        <td class="text-muted ps-0">Format</td>
                        <td>.sql (mysqldump)</td>
                    </tr>
                    <tr>
                        <td class="text-muted ps-0">Opsi</td>
                        <td><small>--single-transaction, --routines, --triggers, --add-drop-table</small></td>
                    </tr>
                </table>
            </div>

                <button type="submit" class="btn btn-primary" id="btn-download">
                    <i class="fa-solid fa-file-arrow-down me-1"></i> Download Backup (.sql)
                </button>
                <span id="download-spinner" class="ms-2 text-muted d-none">
                    <i class="fa-solid fa-circle-notch fa-spin me-1"></i> Sedang memproses...
                </span>
            </form>
        </div>
    </div>

</div>
@endsection

@push('scripts')
<script>
(function () {
    const form       = document.getElementById('backup-form');
    const btn        = document.getElementById('btn-download');
    const spinner    = document.getElementById('download-spinner');
    const rangeBox   = document.getElementById('range-fields');
    const dateFrom   = document.getElementById('date_from');
    const dateTo     = document.getElementById('date_to');
    const modeRadios = form.querySelectorAll('input[name="mode"]');

    function toLocalDate(d) {
        const pad = n => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }

    function syncMode() {
        const isRange = form.querySelector('input[name="mode"]:checked').value === 'range';
        rangeBox.classList.toggle('d-none', !isRange);
        // Field yang disabled tidak ikut terkirim, jadi mode "Semua Data" tidak membawa tanggal
        dateFrom.disabled = !isRange;
        dateTo.disabled   = !isRange;
        dateFrom.required = isRange;
    }

    modeRadios.forEach(r => r.addEventListener('change', syncMode));
    syncMode();

    form.querySelectorAll('.btn-preset').forEach(b => {
        b.addEventListener('click', () => {
            const d = new Date();
            d.setDate(d.getDate() - parseInt(b.dataset.days, 10));
            dateFrom.value = toLocalDate(d);
            dateTo.value   = '';
        });
    });

    form.addEventListener('submit', () => {
        btn.disabled = true;
        spinner.classList.remove('d-none');

        // Aktifkan lagi setelah 15 detik agar bisa download ulang
        setTimeout(() => {
            btn.disabled = false;
            spinner.classList.add('d-none');
        }, 15000);
    });
})();
</script>
@endpush
