{{-- CIRCUIT CUTTING_EJ Print Template --}}
{{-- Tiket CUTTING + QR EJ-A (section A) dan QR EJ-B (section B), 1px = 1 dot at 203dpi --}}
{{-- 10 kolom, landscape, tinggi 576px = 80mm. Grid baris sama dengan CUTTING: header 30 + 2 x 30 + 8 x 41 + 4 x 37 --}}
@include('schedule.ekanban_circuit.partials.ticket_cutting_style')
<style>
/* Kolom QR EJ (kolom 6): QR EJ-A di section A tepat di atas QR EJ-B di section B, simetris.
   Judul di atas QR dan isi datanya di bawah QR. Kedua sel selalu dicetak; satu circuit
   hanya punya QR EJ di satu sisi, jadi sel sisi lainnya tampil dengan judulnya saja.
   Di bawah kolom ini ada blok teks family/conveyor, bukan barcode mesin.

   Tinggi baris khusus EJ (total 572 px dengan border):
     header 30 + 2 baris atas x 30 + 8 baris section A/B x 41 + 4 baris bawah x 37.
   Sel QR EJ = 4 x 41 = 164 px: 5 + judul 11 + 2 + QR 128 + 2 + isi 11 + 5. */
.ticket-circuit-print table.ej-table thead th {
    height: 28px;
    font-size: 22px;
    padding: 1px 4px;
}

.ticket-circuit-print table.ej-table tbody tr {
    height: 41px;
}

.ticket-circuit-print table.ej-table tbody tr.ej-top {
    height: 30px;
}

.ticket-circuit-print table.ej-table tbody tr.ej-bottom {
    height: 37px;
}

.ticket-circuit-print .qr-ej-cell {
    vertical-align: top;
}

.ticket-circuit-print .qr-ej-cell .qr-label {
    margin-bottom: 2px;
}

.ticket-circuit-print .qr-ej-text {
    font-size: 11px;
    font-weight: bold;
    line-height: 1;
    margin-top: 2px;
}

/* QR kanban di 4 baris bawah x 37 px (148 px): 4 + keterangan 11 + 2 + QR 128 + 3 */
.ticket-circuit-print table.ej-table .qrcode-cell {
    padding: 4px 4px 3px;
}

.ticket-circuit-print table.ej-table .qrcode-cell .qr-label {
    margin-bottom: 2px;
}
</style>

@foreach($circuits as $circuit)
@php
    // Cell BARCODE MESIN = kolom 9+10 (96+col10). Kolom 10 dilebarkan sampai
    // barcode Code 39 muat 1:1 plus quiet zone 30px di kiri-kanan (+2 border).
    $ejCol11 = max(192, ($circuit->barcode_width ?? 0) + 2 * \App\Helpers\BarcodeHelper::CODE39_QUIET_ZONE + 2 - 96);
    $ejTitle = trim('E-KANBAN CUTTING EJ ' . ($circuit->carline_name ?: $circuit->carline) . ' ' . $circuit->family);
@endphp
<div class="ticket circuit-print-wrapper" data-group-id="{{ $circuit->assy_schedule_id }}-{{ $circuit->circuit_id }}" data-orientation="landscape">
    <div class="ticket-circuit-print">
        <table class="ej-table">
            <colgroup>
                <col style="width: 40px">   {{-- Col 1: Section label --}}
                <col style="width: 80px">   {{-- Col 2: Label --}}
                <col style="width: 120px">  {{-- Col 3: Value --}}
                <col style="width: 72px">   {{-- Col 4: KIND --}}
                <col style="width: 72px">   {{-- Col 5: SIZE --}}
                <col style="width: 140px">  {{-- Col 6: COL / QR EJ-A (section A) & QR EJ-B (section B) --}}
                <col style="width: 72px">   {{-- Col 7: C/L / NOTE label --}}
                <col style="width: 72px">   {{-- Col 8: SEQ / NOTE value --}}
                <col style="width: 96px">   {{-- Col 9: TO / ADDR label (CCT CODE muat 1 baris) --}}
                <col style="width: {{ $ejCol11 }}px">  {{-- Col 10: value (min 192, melebar ikut barcode) --}}
            </colgroup>
            <thead>
                <tr>
                    <th colspan="10">{{ $ejTitle }}</th>
                </tr>
            </thead>
            <tbody>
                <!-- Row 1: Labels -->
                <tr class="ej-top">
                    <td colspan="2" class="label-cell">CCT NO</td>
                    <td class="label-cell">CUST NO</td>
                    <td class="label-cell">KIND</td>
                    <td class="label-cell">SIZE</td>
                    <td class="label-cell">COL</td>
                    <td class="label-cell">C/L</td>
                    <td class="label-cell">SEQ</td>
                    <td colspan="2" class="label-cell">MACHINE</td>
                </tr>
                <!-- Row 2: Values -->
                <tr class="ej-top">
                    <td colspan="2" class="value-cell">{{ $circuit->cct_no ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->cust_no ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->kind ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->size ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->col ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->cl ?? '-' }}</td>
                    <td class="value-cell">{{ $circuit->sequence ?? '-' }}</td>
                    <td colspan="2" class="value-cell">{{ $circuit->machine ?? '-' }}</td>
                </tr>

                <!-- Section A - Row 1 -->
                <tr>
                    <td rowspan="4" class="section-label">A</td>
                    <td class="label-cell text-left">TERM.</td>
                    <td colspan="3" class="value-cell text-left"@if(!empty($circuit->gold_1)) style="background-color:#000;color:white;-webkit-print-color-adjust:exact;print-color-adjust:exact;"@endif>{{ $circuit->terminal_1 ?? '' }}@include('schedule.ekanban_circuit.partials.term_star', ['star' => $circuit->note_1 ?? null])</td>
                    <td rowspan="4" class="qr-ej-cell">
                        <div class="qr-label">QRCODE EJ-A</div>
                        @if(!empty($circuit->qr_ej_a_path))
                            <img src="{{ $circuit->qr_ej_a_path }}" alt="QR EJ-A" class="qr-img">
                        @endif
                        <div class="qr-ej-text">{{ $circuit->qrcode_ej_a ?? '' }}</div>
                    </td>
                    <td class="label-cell text-left">MARK</td>
                    <td class="value-cell mark-value">{{ $circuit->mark_1 ?? '' }}</td>
                    <td class="label-cell text-left">TO 1</td>
                    <td class="value-cell text-left">{{ $circuit->t01 ?? '' }}</td>
                </tr>
                <!-- Section A - Row 2 -->
                <tr>
                    <td class="label-cell text-left">ACC 1</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->acc_1 ?? '' }}</td>
                    <td class="label-cell text-left">NOTE</td>
                    <td class="value-cell">{{ $circuit->ta ?? '' }}</td>
                    <td class="label-cell text-left">TO 2</td>
                    <td class="value-cell text-left">{{ $circuit->t02 ?? '' }}</td>
                </tr>
                <!-- Section A - Row 3 -->
                <tr>
                    <td class="label-cell text-left">ACC 2</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->acc_1a ?? '' }}</td>
                    <td class="label-cell text-left">STRIP</td>
                    <td class="value-cell">{{ $circuit->strip_1 ?? '' }}</td>
                    <td class="label-cell text-left">TO 3</td>
                    <td class="value-cell text-left">{{ $circuit->t03 ?? '' }}</td>
                </tr>
                <!-- Section A - Row 4 -->
                <tr>
                    <td class="label-cell text-left">TUBE</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->tube_1 ?? '' }}</td>
                    {{-- bekas MARK: pindah ke baris TERM, di atas NOTE --}}
                    <td colspan="2"></td>
                    <td class="label-cell text-left">STORE</td>
                    <td class="value-cell text-left">{{ $circuit->to_store ?? '' }}</td>
                </tr>

                <!-- Section B - Row 1 -->
                <tr>
                    <td rowspan="4" class="section-label black-bg">B</td>
                    <td class="label-cell text-left">TERM.</td>
                    <td colspan="3" class="value-cell text-left"@if(!empty($circuit->gold_2)) style="background-color:#000;color:white;-webkit-print-color-adjust:exact;print-color-adjust:exact;"@endif>{{ $circuit->terminal_2 ?? '' }}@include('schedule.ekanban_circuit.partials.term_star', ['star' => $circuit->note_2 ?? null])</td>
                    <td rowspan="4" class="qr-ej-cell">
                        <div class="qr-label">QRCODE EJ-B</div>
                        @if(!empty($circuit->qr_ej_b_path))
                            <img src="{{ $circuit->qr_ej_b_path }}" alt="QR EJ-B" class="qr-img">
                        @endif
                        <div class="qr-ej-text">{{ $circuit->qrcode_ej_b ?? '' }}</div>
                    </td>
                    <td class="label-cell text-left">MARK</td>
                    <td class="value-cell mark-value">{{ $circuit->mark_2 ?? '' }}</td>
                    <td class="label-cell text-left">ADDR</td>
                    <td class="value-cell text-left">{{ $circuit->address ?? '' }}</td>
                </tr>
                <!-- Section B - Row 2 -->
                <tr>
                    <td class="label-cell text-left">ACC 1</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->acc_2 ?? '' }}</td>
                    <td class="label-cell text-left">NOTE</td>
                    <td class="value-cell">{{ $circuit->tb ?? '' }}</td>
                    <td class="label-cell text-left">CCT CODE</td>
                    <td class="value-cell text-left">{{ $circuit->cct_code ?? '' }}</td>
                </tr>
                <!-- Section B - Row 3 -->
                <tr>
                    <td class="label-cell text-left">ACC 2</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->acc_2a ?? '' }}</td>
                    <td class="label-cell text-left">STRIP</td>
                    <td class="value-cell">{{ $circuit->strip_2 ?? '' }}</td>
                    <td class="label-cell text-left">QTY</td>
                    <td class="value-cell text-left">{{ $circuit->qty ?? '' }}</td>
                </tr>
                <!-- Section B - Row 4 -->
                <tr>
                    <td class="label-cell text-left">TUBE</td>
                    <td colspan="3" class="value-cell text-left">{{ $circuit->tube_2 ?? '' }}</td>
                    {{-- bekas MARK: pindah ke baris TERM, di atas NOTE --}}
                    <td colspan="2"></td>
                    <td class="label-cell text-left">ISSUE</td>
                    <td class="value-cell text-left">{{ $circuit->issue ?? '' }}</td>
                </tr>

                <!-- Bottom: QR kanban (kolom 1-3) | family, conveyor, tanggal, note (kolom 4-8,
                     tepat di bawah QR EJ-B) | barcode mesin (kolom 9-10) -->
                <tr class="ej-bottom">
                    <td colspan="3" rowspan="4" class="qrcode-cell">
                        <div class="qr-label">QR KANBAN {{ $circuit->barcode_kanban ?? '' }}</div>
                        @if(isset($circuit->qr_code_path))
                            <img src="{{ $circuit->qr_code_path }}" alt="QR Kanban" class="qr-img">
                        @else
                            <div style="width:128px;height:128px;border:1px solid #000;margin:0 auto;font-size:12px;display:flex;align-items:center;justify-content:center;">QR CODE</div>
                        @endif
                    </td>
                    <td colspan="5" class="value-cell text-left">{{ $circuit->family ?? '' }}</td>
                    <td colspan="2" rowspan="4" class="barcode-cell">
                        <div class="barcode-label">BARCODE MESIN</div>
                        @if(isset($circuit->barcode_path))
                            <img src="{{ $circuit->barcode_path }}" alt="Barcode Mesin">
                            <div class="barcode-label">{{ $circuit->barcode_data ?? $circuit->barcode_mesin ?? '' }}</div>
                        @elseif(!empty($circuit->barcode_mesin))
                            <div style="font-size:18px;font-weight:bold;">{{ $circuit->barcode_mesin }}</div>
                        @endif
                    </td>
                </tr>
                <tr class="ej-bottom">
                    <td colspan="5" class="value-cell text-left">{{ $circuit->conveyor ?? '' }}</td>
                </tr>
                <tr class="ej-bottom">
                    <td colspan="5" class="value-cell text-left">{{ \Carbon\Carbon::now()->format('d-M-y') }}</td>
                </tr>
                <tr class="ej-bottom">
                    <td colspan="5" class="value-cell text-left note-cell">{{ $circuit->released_note ?? '' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    <div class="circuit-punch-strip">
        <div class="punch-circle"></div>
    </div>
</div>
@endforeach
