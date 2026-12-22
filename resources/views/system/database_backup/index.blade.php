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
                    <i class="fa-solid fa-circle-notch fa-spin me-1"></i> Menyiapkan backup, biasanya 1–3 menit. Unduhan mulai sendiri; jangan tutup halaman ini...
                </span>
                <input type="hidden" name="tanda" id="backup-tanda">
            </form>
        </div>
    </div>

    <!-- Arsip Data 1 Bulan -->
    <div class="card mt-3" id="arsip-card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h5 class="card-title mb-0">
                <i class="fa-solid fa-box-archive me-1"></i> Arsip Data (simpan 1 bulan)
            </h5>
            <span id="arsip-aktif" class="badge bg-secondary">memuat...</span>
        </div>
        <div class="card-body">
            <p class="text-muted mb-2">
                Data transaksi sebelum <strong>tanggal 1 bulan lalu</strong> (listing, jadwal, kanban, riwayat print,
                ledger, log addition/defect) dipindahkan ke file arsip <strong>.sql.gz</strong> lalu dihapus dari database.
                Master, saldo sisa lot, dan nomor urut tidak pernah dihapus. Sisa saldo generate per CO dibawa sebagai
                <strong>saldo pindahan</strong>; saldo sebelum dan sesudah arsip harus sama, kalau beda arsip dibatalkan.
            </p>
            <p class="text-muted mb-3 small">
                Otomatis tiap tanggal 1 pukul 05:00 (Task Scheduler Windows). Batas arsip berikutnya:
                <strong id="arsip-batas">-</strong>.
                <span id="arsip-berlaku-wrap" class="d-none">Batas yang sudah berlaku: <strong id="arsip-berlaku"></strong>
                (sinkron SIREP tidak menulis listing sebelum tanggal ini).</span>
            </p>

            <div id="arsip-berjalan" class="alert alert-info d-none">
                <i class="fa-solid fa-circle-notch fa-spin me-1"></i>
                <span id="arsip-berjalan-teks"></span>
            </div>

            <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-outline-primary" id="btn-arsip-pratinjau">
                    <i class="fa-solid fa-magnifying-glass me-1"></i> Pratinjau
                </button>
                <button type="button" class="btn btn-warning d-none" id="btn-arsip-jalankan">
                    <i class="fa-solid fa-box-archive me-1"></i> Arsipkan sekarang
                </button>
            </div>

            <div id="arsip-pratinjau" class="mb-3"></div>

            <h6 class="fw-semibold">Riwayat arsip</h6>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0">
                    <thead><tr>
                        <th>#</th><th>Data sebelum</th><th>Status</th><th>Mulai</th><th>Selesai</th>
                        <th class="text-end">Kanban</th><th class="text-end">Jadwal</th><th class="text-end">Listing</th>
                        <th class="text-end">Saldo pindahan</th><th>File</th>
                    </tr></thead>
                    <tbody id="arsip-riwayat"><tr><td colspan="10" class="text-muted">Memuat...</td></tr></tbody>
                </table>
            </div>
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

        // Server mengirim cookie ini bersama unduhannya. Dulu tanda "sedang memproses" hilang
        // sesudah 15 detik walau backup belum selesai dibuat.
        const tanda = Math.random().toString(36).slice(2, 14).padEnd(8, '0');
        document.getElementById('backup-tanda').value = tanda;
        const mulai = Date.now();
        const cek = setInterval(() => {
            if (document.cookie.includes('backup_' + tanda + '=') || Date.now() - mulai > 15 * 60 * 1000) {
                clearInterval(cek);
                btn.disabled = false;
                spinner.classList.add('d-none');
            }
        }, 1000);
    });
})();

// ── Arsip data 1 bulan ───────────────────────────────────────────────────
(function () {
    const URL_STATUS    = @json(route('system.arsip.status'));
    const URL_PRATINJAU = @json(route('system.arsip.pratinjau'));
    const URL_JALANKAN  = @json(route('system.arsip.jalankan'));
    const NAMA = {
        listing_stage: 'Listing', saldo_pindahan: 'Saldo pindahan lama (digabung)', assy_schedule: 'Jadwal',
        assy_schedule_circuit: 'Kanban circuit', assy_schedule_shikake: 'Kanban shikake',
        kanban_generation_log: 'Ledger sisa lot', kanban_generation: 'Catatan generate per CO', generate_draft: 'Isian manual',
        addition_log_circuit: 'Log addition circuit', addition_log_shikake: 'Log addition shikake',
        defect_log_circuit: 'Log defect circuit', defect_log_shikake: 'Log defect shikake'
    };
    const WARNA = { berhasil: 'success', gagal: 'danger', berjalan: 'info', terhenti: 'warning' };
    const esc = s => $('<div>').text(s == null ? '' : String(s)).html();
    const f = n => Number(n || 0).toLocaleString('id-ID');
    let timer = null, status = null;

    function muat() {
        $.getJSON(URL_STATUS).done(function (s) {
            status = s;
            $('#arsip-aktif').attr('class', 'badge bg-' + (s.aktif ? 'success' : 'secondary'))
                .text(s.aktif ? 'Aktif' : 'Belum aktif (KANBAN_ARSIP_AKTIF)');
            $('#arsip-batas').text(s.batas.split('-').reverse().join('-'));
            $('#arsip-berlaku-wrap').toggleClass('d-none', !s.batas_berlaku);
            $('#arsip-berlaku').text(s.batas_berlaku ? s.batas_berlaku.split('-').reverse().join('-') : '');
            $('#btn-arsip-jalankan').toggleClass('d-none', !(s.admin && s.aktif)).prop('disabled', !!s.berjalan);
            $('#btn-arsip-pratinjau').toggleClass('d-none', !s.admin);

            $('#arsip-berjalan').toggleClass('d-none', !s.berjalan);
            if (s.berjalan) {
                $('#arsip-berjalan-teks').text('Arsip #' + s.berjalan.id + ' sedang berjalan (langkah: ' + s.berjalan.langkah
                    + ', mulai ' + s.berjalan.mulai + '). Generate per CO menunggu sampai selesai.');
            }

            $('#arsip-riwayat').html(s.riwayat.length ? s.riwayat.map(function (r) {
                return '<tr><td>' + r.id + '</td><td>' + esc(r.batas) + '</td>'
                    + '<td><span class="badge bg-' + (WARNA[r.status] || 'secondary') + '">' + esc(r.status) + '</span>'
                    + (r.pesan && r.status !== 'berhasil' ? '<div class="small text-danger">' + esc(r.pesan) + '</div>' : '')
                    + (r.ditahan ? '<div class="small text-muted">' + f(r.ditahan) + ' baris berubah selama arsip: ditahan sampai arsip berikutnya</div>' : '') + '</td>'
                    + '<td>' + esc(r.mulai) + '</td><td>' + esc(r.selesai) + '</td>'
                    + '<td class="text-end">' + f(r.kanban) + '</td><td class="text-end">' + f(r.jadwal) + '</td>'
                    + '<td class="text-end">' + f(r.listing) + '</td><td class="text-end">' + (r.pindahan == null ? '-' : f(r.pindahan) + ' baris') + '</td>'
                    + '<td>' + (r.file ? '<a href="' + r.file + '" title="' + esc(r.nama_file) + '"><i class="fa-solid fa-file-zipper me-1"></i>Unduh</a>' : '-') + '</td></tr>';
            }).join('') : '<tr><td colspan="10" class="text-muted">Belum pernah ada arsip.</td></tr>');

            clearTimeout(timer);
            if (s.berjalan) {
                timer = setTimeout(muat, 5000);
            }
        }).fail(function () {
            $('#arsip-riwayat').html('<tr><td colspan="10" class="text-danger">Gagal memuat status arsip.</td></tr>');
        });
    }

    $('#btn-arsip-pratinjau').on('click', function () {
        const $b = $(this).prop('disabled', true);
        $('#arsip-pratinjau').html('<span class="text-muted"><i class="fa-solid fa-circle-notch fa-spin me-1"></i> Menghitung...</span>');
        $.getJSON(URL_PRATINJAU).done(function (p) {
            const baris = Object.keys(p.jumlah).filter(t => p.jumlah[t] > 0)
                .map(t => '<tr><td>' + esc(NAMA[t] || t) + '</td><td class="text-end">' + f(p.jumlah[t]) + '</td></tr>').join('');
            const pind = p.pindahan.length
                ? p.pindahan.map(x => esc(x.conveyor) + ': ' + f(x.assy) + ' assy, ' + f(x.qty) + ' pcs').join('; ')
                : 'tidak ada';
            $('#arsip-pratinjau').html('<div class="border rounded p-2"><div class="fw-semibold mb-1">Akan diarsip: data sebelum '
                + esc(p.batas.split('-').reverse().join('-')) + '</div>'
                + (baris ? '<table class="table table-sm mb-2" style="max-width:420px"><tbody>' + baris + '</tbody></table>' : '<p class="mb-2">Tidak ada data yang perlu diarsip.</p>')
                + '<div class="small text-muted">Ditahan karena masih dipakai jadwal sesudah batas: ' + f(p.ditahan.listing) + ' listing, '
                + f(p.ditahan.jadwal) + ' jadwal (ikut diarsip bulan berikutnya). Saldo pindahan baru: ' + pind + '.</div></div>');
        }).fail(function (x) {
            $('#arsip-pratinjau').html('<span class="text-danger">' + esc((x.responseJSON && x.responseJSON.message) || 'Pratinjau gagal') + '</span>');
        }).always(() => $b.prop('disabled', false));
    });

    $('#btn-arsip-jalankan').on('click', function () {
        Swal.fire({
            icon: 'warning',
            title: 'Arsipkan data sebelum ' + status.batas.split('-').reverse().join('-') + '?',
            html: 'Data dipindahkan ke file arsip lalu <b>dihapus dari database</b>. Berjalan beberapa menit di latar; '
                + 'selama itu Generate per CO menunggu. Jalankan di luar jam print.',
            showCancelButton: true,
            confirmButtonText: 'Ya, arsipkan',
            cancelButtonText: 'Batal'
        }).then(function (r) {
            if (!r.isConfirmed) return;
            const terakhir = status.riwayat.length ? status.riwayat[0].id : 0;
            $.post(URL_JALANKAN).done(function (res) {
                Swal.fire('Dijalankan', res.message, 'success');
                setTimeout(muat, 3000);
                // Proses latar yang tidak pernah mulai tidak bisa memberi tahu sendiri.
                setTimeout(function () {
                    $.getJSON(URL_STATUS).done(function (s) {
                        if (s.berjalan || (s.riwayat.length && s.riwayat[0].id > terakhir)) return;
                        Swal.fire({
                            icon: 'warning',
                            title: 'Arsip belum mulai',
                            html: 'Proses latar tidak berjalan dari halaman ini. Jalankan dari PowerShell di folder aplikasi:<br><code>'
                                + esc(res.perintah) + '</code>'
                        });
                    });
                }, 20000);
            }).fail(function (x) {
                Swal.fire('Tidak dijalankan', (x.responseJSON && x.responseJSON.message) || 'Gagal menjalankan arsip.', 'error');
            });
        });
    });

    muat();
})();
</script>
@endpush
