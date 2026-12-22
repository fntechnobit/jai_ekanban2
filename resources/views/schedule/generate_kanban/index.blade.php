@extends('layouts.master')

@section('title', 'Generate Kanban')

@section('breadcrumb')
    <x-page-header menu-code="generate_kanban" />
@endsection

@section('css')
<link rel="stylesheet" href="{{ url('css/generate-kanban.css') }}?v={{ time() }}">
@endsection

@section('content')
<div class="container-fluid">

    {{-- Hasil sinkron SIREP otomatis saat halaman dibuka --}}
    <div id="assy-generate-banner" style="display:none;"></div>

    <div class="card">
        <div class="card-header">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="card-title mb-0"><i class="fa-solid fa-layer-group me-2"></i> Generate Kanban</h5>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <select class="form-select form-select-sm" id="gk-tgl" style="width: 200px;" aria-label="Tanggal print"></select>
                    <select class="form-select form-select-sm" id="gk-area" style="width: 190px;" aria-label="Area">
                        <option value=""></option>
                    </select>
                    <select class="form-select form-select-sm" id="gk-cv" style="width: 180px;" aria-label="Conveyor">
                        <option value=""></option>
                    </select>
                    <button type="button" class="btn btn-secondary btn-sm" id="gk-btn-reset" title="Reset Filter" aria-label="Reset filter">
                        <i class="fa-solid fa-arrows-rotate"></i>
                    </button>
                    @if($isAdmin)
                        <button type="button" class="btn btn-primary btn-sm" id="gk-gen" hidden><i class="fa-solid fa-gear"></i> Generate</button>
                    @endif
                </div>
            </div>
        </div>
        <div class="card-body">
            <div id="gk-loading" class="text-center text-secondary py-4">
                <i class="fa-solid fa-spinner fa-spin me-2"></i> Memuat jadwal print...
            </div>
            <div class="d-flex flex-wrap gap-3 mb-3" id="gk-strip"></div>
            <div class="border rounded bg-body-tertiary p-2 mb-2 f-s-13" id="gk-act" aria-live="polite" hidden></div>
            <div id="gk-slots"></div>
            <p class="f-s-12 text-secondary mb-0 mt-2">
                Pilih tanggal dan tombol jam print, cek isinya, lalu tekan Generate di baris, atau centang beberapa baris
                lalu Generate di atas. Centang hanya berlaku di tab yang sedang dibuka. Print tetap di halaman Print Cutting
                dan Print Shikake. Ubah qty langsung di baris; sisanya kembali ke saldo dan otomatis masuk CO berikutnya.
                Untuk mengerjakan assy lebih dulu (dari tanggal, shift, atau CO lain), tekan <i class="fa-solid fa-plus"></i>
                di kolom Assy pada baris CV tujuan, pilih assy, lalu atur qty dengan acuan saldo.
                @unless($isAdmin)
                    <br><b>Generate, Batal, dan mengubah qty hanya untuk Super Admin dan Admin.</b>
                @endunless
            </p>
        </div>
    </div>
</div>

@if($isAdmin)
<div class="modal fade" id="gk-add-modal" tabindex="-1" aria-labelledby="gk-add-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fa-solid fa-plus me-2"></i> <span id="gk-add-title">Tambah assy</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="gk-add-body"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><i class="fa-solid fa-xmark"></i> Close</button>
                <button type="button" class="btn btn-primary btn-sm" id="gk-add-ok" disabled><i class="fa-solid fa-plus"></i> Tambah</button>
            </div>
        </div>
    </div>
</div>
@endif
@endsection

@section('script')
<script>
    window.GK_CONFIG = {
        isAdmin: @json($isAdmin),
        routes: {
            data: @json(route('schedule.generate-kanban.data')),
            assyOptions: @json(route('schedule.generate-kanban.assy-options')),
            draft: @json(route('schedule.generate-kanban.draft')),
            draftReset: @json(route('schedule.generate-kanban.draft-reset')),
            generate: @json(route('schedule.generate-kanban.generate')),
            cancel: @json(route('schedule.generate-kanban.cancel')),
            syncStatus: @json(route('dashboard.sync-status')),
            autoSync: @json(route('dashboard.generate'))
        },
        csrf: @json(csrf_token())
    };
</script>
<script src="{{ asset('js/generate-kanban.js') }}?v={{ time() }}"></script>
@endsection
