<?php

namespace App\Http\Controllers\Schedule;

use App\Enums\CircuitType;
use App\Http\Controllers\Controller;
use App\Helpers\BarcodeHelper;
use App\Helpers\ExcelExportHelper;
use App\Models\MasterArea;
use App\Models\MasterConveyor;
use App\Models\MasterMachine;
use App\Models\AssySchedule;
use App\Services\EkanbanCircuitService;
use App\Support\PrintBerjalan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class EkanbanCircuitController extends Controller
{
    /**
     * Tinggi barcode Code 39 pada tiket CUTTING TWIST (dot). Lebih pendek dari
     * CODE39_HEIGHT karena cell barcode twist hanya rowspan=2 dan tinggi tiket
     * terkunci 576px (lebar kepala cetak) - diukur lewat raster capture.
     */
    private const TWIST_BARCODE_HEIGHT = 64;

    /**
     * Tinggi barcode Code 39 pada tiket JAM TWIST (dot). Dua barcode mesin bertumpuk
     * di kolom kanan (circuit 1 baris 1-3 rata atas, circuit 2 baris 4-7 rata bawah);
     * 64 dot menjaga jarak antar keduanya >= 116 dot, setara jarak antar barcode tiket twist.
     */
    private const JAM_BARCODE_HEIGHT = 64;

    /** Tinggi barcode alamat (Code 39) pada tiket MINICOAX (dot), di baris 70 dot. */
    private const MINICOAX_STORE_BARCODE_HEIGHT = 60;

    protected $ekanbanCircuitService;

    public function __construct(EkanbanCircuitService $ekanbanCircuitService)
    {
        $this->ekanbanCircuitService = $ekanbanCircuitService;
    }
    /**
     * Show print per machine page
     */
    public function printMachine(Request $request)
    {
        $areas = MasterArea::orderBy('area')->get();
        $machines = MasterMachine::orderBy('machine')->get();

        if ($request->ajax()) {
            try {
                $data = $this->ekanbanCircuitService->getCircuitDataForTable($request);
                return response()->json($data);
            } catch (\Exception $e) {
                Log::error('EkanbanCircuit DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date_start', 'date_end', 'shift', 'cutoff', 'type', 'print_status']),
                ]);
                return response()->json([
                    'draw' => intval($request->input('draw', 1)),
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                    'error' => 'Gagal memuat data. Silakan coba lagi atau hubungi administrator.',
                ]);
            }
        }

        return view('schedule.ekanban_circuit.print_machine', compact('areas', 'machines'));
    }

    /**
     * Show print preview page
     */
    public function printPreview(Request $request)
    {
        // If ids parameter is provided, return preview HTML for AJAX request
        if ($request->has('ids')) {
            $ids = is_array($request->ids) ? $request->ids : explode(',', $request->ids);

            $circuits = $this->ekanbanCircuitService->getCircuitsForPrint($ids);

            Log::info('EkanbanCircuit printPreview', [
                'group_ids' => $ids,
                'group_count' => count($ids),
                'circuits_fetched' => $circuits->count(),
            ]);

            // Generate barcodes and render per-type templates
            $html = $this->renderCircuitTickets($circuits);

            return response($html);
        }
        
        // Otherwise, show the full preview page with filters
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        $machines = MasterMachine::orderBy('machine')->get();

        if ($request->ajax()) {
            try {
                $data = $this->ekanbanCircuitService->getCircuitDataForTable($request);
                return response()->json($data);
            } catch (\Exception $e) {
                Log::error('EkanbanCircuit PrintPreview DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date', 'shift', 'cutoff', 'type', 'print_status']),
                ]);
                return response()->json([
                    'draw' => intval($request->input('draw', 1)),
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                    'error' => 'Gagal memuat data. Silakan coba lagi atau hubungi administrator.',
                ]);
            }
        }

        return view('schedule.ekanban_circuit.print_preview', compact('areas', 'conveyors', 'machines'));
    }

    /**
     * Print individual circuit / mark as printed
     */
    public function print(Request $request)
    {
        $ids = is_array($request->ids) ? $request->ids : explode(',', $request->ids);

        // mark_only dipanggil SESUDAH tiket keluar dari printer - izin sudah dicek
        // lewat check_only sebelum print. Jangan ditolak lagi di sini: kertasnya
        // sudah tercetak, jadi statusnya wajib tersimpan. Kalau ditolak (atau gagal
        // diam-diam), kanban yang sudah dicetak tetap tampil "belum print".
        // manual = tombol "Tandai Sudah Print": operator menandai kanban yang tiketnya
        // sudah tercetak tetapi statusnya gagal tersimpan otomatis (tanpa print ulang).
        if ($request->boolean('mark_only')) {
            $manual = $request->boolean('manual');
            $updated = $this->ekanbanCircuitService->markAsPrinted($ids, Auth::id(), $manual);

            // Baca ulang dari database: "ok" hanya dikirim bila SEMUA kanban di grup
            // yang dicetak memang sudah tersimpan printed.
            $verify = $this->ekanbanCircuitService->verifyPrinted($ids);
            $saved = $verify['rows'] > 0
                && $verify['unprinted_rows'] === 0
                && empty($verify['missing_groups']);

            Log::info('EkanbanCircuit markPrinted', [
                'manual' => $manual,
                'group_ids' => $ids,
                'group_count' => count($ids),
                'rows_updated' => $updated,
                'verify' => $verify,
                'user_id' => Auth::id(),
            ]);

            if (!$saved) {
                $message = !empty($verify['missing_groups'])
                    ? count($verify['missing_groups']) . ' kanban tidak ditemukan di database (mungkin sudah di-generate ulang).'
                    : $verify['unprinted_rows'] . ' kanban belum tersimpan sebagai printed.';

                return response()->json([
                    'ok' => false,
                    'message' => 'Status print tidak tersimpan: ' . $message,
                    'verify' => $verify,
                ], empty($verify['missing_groups']) ? 500 : 404);
            }

            PrintBerjalan::lepas('circuit', $ids);

            return response()->json(['ok' => true, 'verify' => $verify]);
        }

        // Print batal sebelum ada tiket yang dikirim: layar lain boleh langsung mencetaknya.
        if ($request->boolean('lepas')) {
            PrintBerjalan::lepas('circuit', $ids, substr((string) $request->input('layar', ''), 0, 40));

            return response()->json(['ok' => true]);
        }

        // Only admins may reprint a kanban that has already been printed before
        if (!Auth::user()->isAdmin() && $this->ekanbanCircuitService->anyAlreadyPrinted($ids)) {
            return response()->json([
                'ok' => false,
                'message' => 'Hanya admin yang dapat mencetak ulang kanban yang sudah pernah diprint.'
            ], 403);
        }

        // Progressive print rule - a cut off stays locked until every earlier
        // cut off on the same machine/shift/date has been fully printed.
        $cutoffViolation = $this->ekanbanCircuitService->getCutoffOrderViolation($ids);
        if ($cutoffViolation) {
            return response()->json([
                'ok' => false,
                'message' => $cutoffViolation
            ], 422);
        }

        // If check_only flag is set, this is just an authorization pre-check
        // (used by the client before running the physical QZ Tray print job)
        if ($request->boolean('check_only')) {
            // Sejak titik ini tiket bisa keluar kapan saja, padahal status printed baru disimpan
            // sesudahnya: unverify dan batal generate harus menunggu, dan layar lain diperingatkan.
            // Halaman yang dibuka sebelum versi ini tidak mengirim "layar" dan tidak bisa menjawab
            // peringatan, jadi langsung diizinkan.
            $layar   = substr((string) $request->input('layar', ''), 0, 40);
            $bentrok = PrintBerjalan::mulai('circuit', $ids, $layar, $layar === '' || $request->boolean('paksa'));
            if ($bentrok) {
                return response()->json([
                    'ok' => false,
                    'sedang_dicetak' => true,
                    'message' => $bentrok['jumlah'] . ' dari ' . count($ids) . ' kanban yang dicentang sedang dicetak dari layar atau PC lain '
                        . 'sejak pukul ' . $bentrok['sejak'] . ' (atau terputus di sana). Kalau dicetak juga dari sini, tiketnya bisa keluar dua kali.',
                ], 409);
            }

            // Jadwalnya disusun ulang sesudah daftar dimuat: tiketnya tidak akan ada di hasil cetak,
            // sedangkan status seluruh batch gagal tersimpan. Ditolak sebelum ada yang dicetak.
            $cek    = $this->ekanbanCircuitService->verifyPrinted($ids);
            $hilang = $cek['missing_groups'];
            if ($hilang) {
                PrintBerjalan::lepas('circuit', $ids, $layar);

                return response()->json([
                    'ok' => false,
                    'muat_ulang' => true,
                    'message' => count($hilang) . ' dari ' . count($ids) . ' kanban yang dicentang sudah tidak ada karena jadwalnya disusun ulang. '
                        . 'Belum ada yang dicetak. Daftar dimuat ulang; centang lagi lalu print.',
                ], 409);
            }

            // Layar lain bisa selesai mencetaknya sesudah pemeriksaan pertama di atas.
            if (!Auth::user()->isAdmin() && $cek['unprinted_rows'] < $cek['rows']) {
                PrintBerjalan::lepas('circuit', $ids, $layar);

                return response()->json([
                    'ok' => false,
                    'muat_ulang' => true,
                    'message' => 'Sebagian kanban yang dicentang baru saja selesai dicetak dari layar lain. Belum ada yang dicetak dari sini. '
                        . 'Daftar dimuat ulang; centang lagi lalu print.',
                ], 409);
            }

            return response()->json(['ok' => true]);
        }

        // Jalur lama (tanpa check_only / mark_only) dulu langsung menandai printed
        // SEBELUM ada tiket yang dicetak - dipakai halaman print-preview lama, yang
        // tombol "Preview"-nya jadi mengubah kanban menjadi printed tanpa kertas.
        // Status printed sekarang hanya disimpan lewat mark_only (sesudah tiket
        // terkirim ke printer) atau tombol "Tandai Sudah Print". Tiket diambil
        // lewat print-preview, yang tidak mengubah apa pun.
        Log::warning('EkanbanCircuit print ditolak: permintaan tanpa check_only/mark_only', [
            'group_ids' => $ids,
            'user_id' => Auth::id(),
            'referer' => $request->headers->get('referer'),
        ]);

        return response()->json([
            'ok' => false,
            'message' => 'Permintaan print tidak valid. Gunakan menu Print Cutting untuk mencetak kanban.',
        ], 400);
    }

    /**
     * Render print tickets for circuits - dispatches to type-specific templates:
     * CUTTING → print_ticket, CUTTING_TWIST → print_ticket_twist,
     * CUTTING_EJ → print_ticket_ej, CUTTING_JAM → print_ticket_jam,
     * CUTTING_MINICOAX → print_ticket_minicoax, CUTTING_ANTENA_FEEDER → print_ticket_antena,
     * CUTTING_BATTERY_CABLE → print_ticket_battery.
     *
     * Tiket dirender per rangkaian type yang berurutan (bukan dikelompokkan per type),
     * supaya urutan cetak tetap sama dengan urutan daftar print walau satu mesin
     * mencetak beberapa type sekaligus (mis. CUTTING dan EJ di mesin yang sama).
     */
    private function renderCircuitTickets($circuits)
    {
        $htmlParts = [];
        $run = [];
        $runType = null;

        foreach ($circuits as $circuit) {
            $type = CircuitType::fromRaw($circuit->type);
            if ($runType !== null && $type !== $runType) {
                $htmlParts[] = $this->renderTicketRun($runType, collect($run));
                $run = [];
            }
            $runType = $type;
            $run[] = $circuit;
        }
        if ($run) {
            $htmlParts[] = $this->renderTicketRun($runType, collect($run));
        }

        return '<div id="print_stack_ajax">' . implode('', $htmlParts) . '</div>';
    }

    /**
     * Generate barcode/QR lalu render satu rangkaian tiket ber-type sama.
     */
    private function renderTicketRun(CircuitType $type, $circuits): string
    {
        foreach ($circuits as $circuit) {
            match ($type) {
                CircuitType::CUTTING => $this->generateCircuitCuttingBarcodes($circuit),
                CircuitType::CUTTING_TWIST => $this->generateCircuitTwistBarcodes($circuit),
                CircuitType::CUTTING_EJ => $this->generateCircuitEjBarcodes($circuit),
                CircuitType::CUTTING_JAM => $this->generateCircuitJamBarcodes($circuit),
                CircuitType::CUTTING_MINICOAX => $this->generateCircuitMinicoaxBarcodes($circuit),
                CircuitType::CUTTING_ANTENA_FEEDER => $this->generateKanbanQr($circuit),
                CircuitType::CUTTING_BATTERY_CABLE => $this->generateCircuitBatteryBarcodes($circuit),
            };
        }

        $view = match ($type) {
            CircuitType::CUTTING => 'schedule.ekanban_circuit.print_ticket',
            CircuitType::CUTTING_TWIST => 'schedule.ekanban_circuit.print_ticket_twist',
            CircuitType::CUTTING_EJ => 'schedule.ekanban_circuit.print_ticket_ej',
            CircuitType::CUTTING_JAM => 'schedule.ekanban_circuit.print_ticket_jam',
            CircuitType::CUTTING_MINICOAX => 'schedule.ekanban_circuit.print_ticket_minicoax',
            CircuitType::CUTTING_ANTENA_FEEDER => 'schedule.ekanban_circuit.print_ticket_antena',
            CircuitType::CUTTING_BATTERY_CABLE => 'schedule.ekanban_circuit.print_ticket_battery',
        };

        return view($view, ['circuits' => $circuits])->render();
    }

    /**
     * Generate barcodes for CUTTING circuits: QR kanban, Code 39 barcode mesin, QR shikake
     */
    private function generateCircuitCuttingBarcodes($circuit)
    {
        BarcodeHelper::generateCircuitBarcodes($circuit, 'barcode_kanban', 'cct_no', 'barcode_mesin', 'cct_code');
        // qrcode_shikake unik per kanban -> data URI tanpa file (lihat generateQRCodeInline)
        if (!empty($circuit->qrcode_shikake)) {
            $circuit->qr_shikake_path = BarcodeHelper::generateQRCodeInline($circuit->qrcode_shikake);
        }
    }

    /**
     * Generate barcodes for CUTTING_EJ circuits: sama dengan CUTTING (QR kanban,
     * Code 39 barcode mesin) ditambah QR EJ-A / EJ-B dari master.
     */
    private function generateCircuitEjBarcodes($circuit)
    {
        BarcodeHelper::generateCircuitBarcodes($circuit, 'barcode_kanban', 'cct_no', 'barcode_mesin', 'cct_code');

        if (!empty($circuit->qrcode_ej_a)) {
            $circuit->qr_ej_a_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_ej_a, 'circuit');
        }
        if (!empty($circuit->qrcode_ej_b)) {
            $circuit->qr_ej_b_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_ej_b, 'circuit');
        }
    }

    /**
     * Generate barcodes for CUTTING_JAM circuits: QR barcode mesin (qrcode_mesin, isi dari
     * MTC), QR drawing (qrcode_drawing), QR kanban (barcode_kanban, format barcode shikake dengan kode Twist No) dan
     * Code 39 barcode mesin cadangan untuk circuit 1 dan circuit 2.
     */
    private function generateCircuitJamBarcodes($circuit)
    {
        if (!empty($circuit->qrcode_mesin)) {
            $circuit->qr_mesin_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_mesin, 'circuit');
        }

        if (!empty($circuit->barcode_kanban)) {
            $circuit->qr_code_path = BarcodeHelper::generateQRCodeInline($circuit->barcode_kanban);
        }

        if (!empty($circuit->qrcode_drawing)) {
            $circuit->qr_drawing_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_drawing, 'circuit');
        }

        foreach (['barcode_mesin', 'barcode_mesin_2'] as $field) {
            if (!empty($circuit->$field)) {
                $circuit->{$field . '_path'} = BarcodeHelper::generateCode39Cached($circuit->$field, self::JAM_BARCODE_HEIGHT, 'circuit');
                $circuit->{$field . '_data'} = BarcodeHelper::sanitizeCode39($circuit->$field);
                $circuit->{$field . '_width'} = BarcodeHelper::code39Width($circuit->$field);
            }
        }
    }

    /**
     * QR kanban (barcode_kanban). Satu-satunya kode di tiket ANTENA FEEDER - barcode
     * ikitsukan di format lama sengaja tidak dicetak.
     */
    private function generateKanbanQr($circuit)
    {
        if (!empty($circuit->barcode_kanban)) {
            $circuit->qr_code_path = BarcodeHelper::generateQRCodeInline($circuit->barcode_kanban);
        }
    }

    /**
     * Generate barcodes for CUTTING_MINICOAX circuits: QR kanban, QR proses sisi A
     * (barcode_process) dan sisi B (barcode_process_2), serta barcode Code 39 address
     * store (to_store).
     */
    private function generateCircuitMinicoaxBarcodes($circuit)
    {
        $this->generateKanbanQr($circuit);

        foreach (['barcode_process' => 'qr_process_path', 'barcode_process_2' => 'qr_process_2_path'] as $field => $pathField) {
            if (!empty($circuit->$field)) {
                $circuit->$pathField = BarcodeHelper::generateQRCodeCached($circuit->$field, 'circuit');
            }
        }

        // Address store = satu kolom (To Store). Gabungan address store + address sub assy
        // sudah diketik operator di Excel master, jadi tidak digabung lagi di sini.
        $storeCode = self::addressStoreBarcodeData($circuit->to_store ?? null);
        if ($storeCode !== null) {
            $circuit->barcode_store_path = BarcodeHelper::generateCode39Cached($storeCode, self::MINICOAX_STORE_BARCODE_HEIGHT, 'circuit');
            $circuit->barcode_store_data = $storeCode;
            $circuit->barcode_store_width = BarcodeHelper::code39Width($storeCode);
        }
    }

    /**
     * Isi barcode Code 39 address store. To Store bisa memuat beberapa posisi rak
     * sekaligus (FAMF01-A-01,02 / BPJ01-A-01~05), sedangkan koma dan "~" tidak ada di set
     * karakter Code 39. Yang di-barcode-kan adalah alamat rak pertama: bagian sebelum
     * karakter pertama yang tidak bisa di-encode (FAMF01-A-01, BPJ01-A-01). Teks lengkapnya
     * tetap tercetak di bawah barcode. Null bila tidak ada yang bisa di-encode.
     */
    private static function addressStoreBarcodeData($toStore): ?string
    {
        $value = strtoupper(trim((string) $toStore));
        if (!preg_match('/^[A-Z0-9 .$\/+%-]+/', $value, $m)) {
            return null;
        }

        return BarcodeHelper::sanitizeCode39(rtrim($m[0], ' .-'));
    }

    /**
     * Generate barcodes for CUTTING_BATTERY_CABLE circuits: QR kanban, QR mesin
     * (qrcode_mesin, isi dari MTC) dan QR drawing (qrcode_drawing).
     */
    private function generateCircuitBatteryBarcodes($circuit)
    {
        $this->generateKanbanQr($circuit);

        if (!empty($circuit->qrcode_mesin)) {
            $circuit->qr_mesin_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_mesin, 'circuit');
        }
        if (!empty($circuit->qrcode_drawing)) {
            $circuit->qr_drawing_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_drawing, 'circuit');
        }
    }

    /**
     * Generate barcodes specific to CUTTING_TWIST circuits
     * Includes: QR kanban, barcode mesin (linear), QR shikake, barcode process (linear)
     */
    private function generateCircuitTwistBarcodes($circuit)
    {
        // QR code for barcode_kanban (bottom-left) - unik per kanban, data URI tanpa file
        if (!empty($circuit->barcode_kanban)) {
            $circuit->qr_code_path = BarcodeHelper::generateQRCodeInline($circuit->barcode_kanban);
        }

        // Linear barcodes (Code 39) - tinggi dibatasi oleh tinggi cell rowspan=2 di
        // tiket twist (tinggi tiket terkunci 576px), lebar ditampilkan 1:1.
        $twistBarcodeHeight = self::TWIST_BARCODE_HEIGHT;

        // Linear barcode for barcode_mesin (top-right)
        if (!empty($circuit->barcode_mesin)) {
            $circuit->barcode_mesin_path = BarcodeHelper::generateCode39Cached($circuit->barcode_mesin, $twistBarcodeHeight, 'circuit');
            $circuit->barcode_mesin_data = BarcodeHelper::sanitizeCode39($circuit->barcode_mesin);
            $circuit->barcode_mesin_width = BarcodeHelper::code39Width($circuit->barcode_mesin);
        }

        // QR code for barcode_shikake (static from master, bottom-right)
        if (!empty($circuit->barcode_shikake)) {
            $circuit->qr_shikake_path = BarcodeHelper::generateQRCodeCached($circuit->barcode_shikake, 'circuit');
        }

        // QR code for qrcode_shikake (generated, same format as barcode_kanban but with shikake_code)
        // - unik per kanban, data URI tanpa file
        if (!empty($circuit->qrcode_shikake)) {
            $circuit->qr_qrcode_shikake_path = BarcodeHelper::generateQRCodeInline($circuit->qrcode_shikake);
        }

        // Linear barcode for barcode_process (section A/B right side)
        if (!empty($circuit->barcode_process)) {
            $circuit->barcode_process_path = BarcodeHelper::generateCode39Cached($circuit->barcode_process, $twistBarcodeHeight, 'circuit');
        }

        // Linear barcode for barcode_twist (replaces barcode_process in twist print)
        if (!empty($circuit->barcode_twist)) {
            $circuit->barcode_twist_path = BarcodeHelper::generateCode39Cached($circuit->barcode_twist, $twistBarcodeHeight, 'circuit');
            $circuit->barcode_twist_data = BarcodeHelper::sanitizeCode39($circuit->barcode_twist);
            $circuit->barcode_twist_width = BarcodeHelper::code39Width($circuit->barcode_twist);
        }

        // QR code for qrcode_drawing (replaces qrcode_shikake in twist print)
        if (!empty($circuit->qrcode_drawing)) {
            $circuit->qr_qrcode_drawing_path = BarcodeHelper::generateQRCodeCached($circuit->qrcode_drawing, 'circuit');
        }
    }

    /**
     * Get machines for dropdown, scoped to the selected area
     */
    public function getMachinesByConveyor(Request $request)
    {
        // Area alone is not enough - the machine list is scoped by the selected
        // type as well, so only machines that actually have circuits of that
        // type in the area are offered.
        $machines = $this->ekanbanCircuitService->getMachineOptions(
            $request->get('area_id'),
            $request->get('type')
        );

        // Format for select dropdown
        $formattedMachines = $machines->map(function($machine) {
            return [
                'machine' => $machine,
                'name' => $machine
            ];
        });

        return response()->json($formattedMachines);
    }

    /**
     * Print history page - list of kanban that has already been printed,
     * with the print date and machine on top of the print list columns.
     */
    public function history(Request $request)
    {
        if ($request->ajax()) {
            try {
                return response()->json($this->ekanbanCircuitService->getPrintHistoryForTable($request));
            } catch (\Exception $e) {
                Log::error('EkanbanCircuit history DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date_start', 'date_end', 'shift', 'cutoff', 'type', 'area_id']),
                ]);
                return response()->json([
                    'draw' => intval($request->input('draw', 1)),
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                    'error' => 'Gagal memuat data. Silakan coba lagi atau hubungi administrator.',
                ]);
            }
        }

        $areas = MasterArea::orderBy('area')->get();

        return view('schedule.ekanban_circuit.history', compact('areas'));
    }

    /**
     * Export the print history (same filters as the screen) to Excel
     */
    public function historyExport(Request $request)
    {
        $rows = $this->ekanbanCircuitService->getPrintHistoryRows($request);

        $headers = [
            'No', 'Type', 'CCT No', 'CCT Code', 'Shikake Code', 'Conveyor', 'Store',
            'Family', 'Qty', 'Issue', 'Seq', 'Kanban', 'Machine', 'Tgl Schedule',
            'Shift', 'Cut Off', 'Tgl Print', 'Diprint Oleh', 'Jml Print',
        ];

        $data = $rows->map(function ($row) {
            return [
                $row['DT_RowIndex'],
                $row['type'],
                $row['cct_no'],
                $row['cct_code'],
                $row['shikake_code'],
                $row['conveyor'],
                $row['to_store'],
                $row['family'],
                $row['qty'],
                $row['issue_count'],
                $row['sequence'],
                $row['barcodes'],
                $row['machine'],
                $row['date'],
                $row['shift'],
                $row['cutoff'],
                $row['printed_at'],
                $row['printed_by'],
                $row['print_count'],
            ];
        })->all();

        return ExcelExportHelper::download(
            'History Print Cutting',
            $headers,
            $data,
            'history_print_cutting_' . now()->format('Ymd_His') . '.xlsx'
        );
    }
}
