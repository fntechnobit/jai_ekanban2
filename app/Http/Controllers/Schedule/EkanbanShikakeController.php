<?php

namespace App\Http\Controllers\Schedule;

use App\Http\Controllers\Controller;
use App\Models\MasterArea;
use App\Models\MasterConveyor;
use App\Models\MasterMachine;
use App\Models\AssySchedule;
use App\Enums\ProcessType;
use App\Services\EkanbanShikakeService;
use App\Helpers\BarcodeHelper;
use App\Helpers\ExcelExportHelper;
use App\Support\PrintBerjalan;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class EkanbanShikakeController extends Controller
{
    /**
     * Tinggi barcode Code 39 (dot) per cell tiket BONDER. Tinggi tiket terkunci
     * 576px (lebar kepala cetak), jadi nilai ini diukur lewat raster capture agar
     * tidak ada baris yang terdorong keluar.
     */
    private const NAVIGASI_BARCODE_HEIGHT = 88;
    private const PROCESS_BARCODE_HEIGHT = 88;

    protected $ekanbanShikakeService;

    public function __construct(EkanbanShikakeService $ekanbanShikakeService)
    {
        $this->ekanbanShikakeService = $ekanbanShikakeService;
    }
    /**
     * Show print per machine page
     */
    public function printMachine(Request $request)
    {
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        $machines = MasterMachine::orderBy('machine')->get();
        $processTypes = ProcessType::cases();

        if ($request->ajax()) {
            try {
                $data = $this->ekanbanShikakeService->getShikakeDataForTable($request);
                return response()->json($data);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('EkanbanShikake DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date', 'shift', 'cutoff', 'process', 'print_status']),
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

        return view('schedule.ekanban_shikake.print_machine', compact('areas', 'conveyors', 'machines', 'processTypes'));
    }

    /**
     * Show print preview page - for AJAX returns preview HTML
     */
    public function printPreview(Request $request)
    {
        // If ids parameter is provided, return preview HTML for AJAX request
        if ($request->has('ids')) {
            $ids = is_array($request->ids) ? $request->ids : explode(',', $request->ids);

            $shikakes = $this->ekanbanShikakeService->getShikakesForPrint($ids);

            Log::info('EkanbanShikake printPreview', [
                'group_ids' => $ids,
                'group_count' => count($ids),
                'shikakes_fetched' => $shikakes->count(),
            ]);

            // Support mode parameter: 'print' for thermal (120mm), 'preview' for screen (576px)
            $mode = $request->input('mode', 'preview');
            $html = $this->renderPrintTickets($shikakes, $mode);

            return response($html);
        }
        
        // Otherwise, show the full preview page with filters
        $areas = MasterArea::orderBy('area')->get();
        $conveyors = MasterConveyor::orderBy('conveyor')->get();
        $machines = MasterMachine::orderBy('machine')->get();
        $processTypes = ProcessType::cases();

        if ($request->ajax()) {
            try {
                $data = $this->ekanbanShikakeService->getShikakeDataForTable($request);
                return response()->json($data);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('EkanbanShikake PrintPreview DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date', 'shift', 'cutoff', 'process', 'print_status']),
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

        return view('schedule.ekanban_shikake.print_preview', compact('areas', 'conveyors', 'machines', 'processTypes'));
    }

    /**
     * Print individual shikake - routes to process-specific templates / mark as printed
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
            $updated = $this->ekanbanShikakeService->markAsPrinted($ids, Auth::id(), $manual);

            // Baca ulang dari database: "ok" hanya dikirim bila SEMUA kanban di grup
            // yang dicetak memang sudah tersimpan printed.
            $verify = $this->ekanbanShikakeService->verifyPrinted($ids);
            $saved = $verify['rows'] > 0
                && $verify['unprinted_rows'] === 0
                && empty($verify['missing_groups']);

            Log::info('EkanbanShikake markPrinted', [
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

            PrintBerjalan::lepas('shikake', $ids);

            return response()->json(['ok' => true, 'verify' => $verify]);
        }

        // Print batal sebelum ada tiket yang dikirim: layar lain boleh langsung mencetaknya.
        if ($request->boolean('lepas')) {
            PrintBerjalan::lepas('shikake', $ids, substr((string) $request->input('layar', ''), 0, 40));

            return response()->json(['ok' => true]);
        }

        // Only admins may reprint a kanban that has already been printed before
        if (!Auth::user()->isAdmin() && $this->ekanbanShikakeService->anyAlreadyPrinted($ids)) {
            return response()->json([
                'ok' => false,
                'message' => 'Hanya admin yang dapat mencetak ulang kanban yang sudah pernah diprint.'
            ], 403);
        }

        // Progressive print rule - a cut off stays locked until every earlier
        // cut off on the same machine/shift/date has been fully printed.
        $cutoffViolation = $this->ekanbanShikakeService->getCutoffOrderViolation($ids);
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
            $bentrok = PrintBerjalan::mulai('shikake', $ids, $layar, $layar === '' || $request->boolean('paksa'));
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
            $cek    = $this->ekanbanShikakeService->verifyPrinted($ids);
            $hilang = $cek['missing_groups'];
            if ($hilang) {
                PrintBerjalan::lepas('shikake', $ids, $layar);

                return response()->json([
                    'ok' => false,
                    'muat_ulang' => true,
                    'message' => count($hilang) . ' dari ' . count($ids) . ' kanban yang dicentang sudah tidak ada karena jadwalnya disusun ulang. '
                        . 'Belum ada yang dicetak. Daftar dimuat ulang; centang lagi lalu print.',
                ], 409);
            }

            // Layar lain bisa selesai mencetaknya sesudah pemeriksaan pertama di atas.
            if (!Auth::user()->isAdmin() && $cek['unprinted_rows'] < $cek['rows']) {
                PrintBerjalan::lepas('shikake', $ids, $layar);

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
        Log::warning('EkanbanShikake print ditolak: permintaan tanpa check_only/mark_only', [
            'group_ids' => $ids,
            'user_id' => Auth::id(),
            'referer' => $request->headers->get('referer'),
        ]);

        return response()->json([
            'ok' => false,
            'message' => 'Permintaan print tidak valid. Gunakan menu Print Shikake untuk mencetak kanban.',
        ], 400);
    }

    /**
     * Render print tickets for shikakes - each process type has its own standalone template
     * @param Collection $shikakes - Shikake records to render
     * @param string $mode - 'preview' for screen display (576px), 'print' for thermal printer (120mm)
     */
    private function renderPrintTickets($shikakes, $mode = 'print')
    {
        $htmlParts = [];
        $suffix = $mode === 'preview' ? '_preview' : '_print';
        
        foreach ($shikakes as $shikake) {
            $process = $shikake->process ?? null;
            $processData = $shikake->details ?? null;
            
            // Generate barcodes/QR codes based on process type
            $this->generateShikakeBarcodes($shikake, $processData, $process);
            
            // Template map with mode suffix (_preview or _print)
            // Note: TWIST belongs to circuit/cutting module, not shikake
            $templateMap = [
                'BONDER' => 'schedule.ekanban_shikake.print_ticket_bonder' . $suffix,
                'JOINT' => 'schedule.ekanban_shikake.print_ticket_joint' . $suffix,
                'SHIELD' => 'schedule.ekanban_shikake.print_ticket_shield' . $suffix,
                'DBL CRIMP' => 'schedule.ekanban_shikake.print_ticket_dbl_crimp' . $suffix,
            ];
            
            $template = $templateMap[$process] ?? 'schedule.ekanban_shikake.print_ticket_generic';
            
            // Dibungkus per kanban dengan group id-nya: halaman print mengirim tiket
            // ke printer per kanban dan menyimpan status printed tiap kanban begitu
            // tiketnya terkirim, jadi tiap tiket harus tahu milik kanban mana.
            $groupId = e($shikake->assy_schedule_id . '-' . $shikake->shikake_id);
            $htmlParts[] = '<div class="print-group" data-group-id="' . $groupId . '">'
                . view($template, [
                    'shikake' => $shikake,
                    'processData' => $processData,
                    'mode' => $mode
                ])->render()
                . '</div>';
        }
        
        return '<div id="print_stack_ajax">' . implode('', $htmlParts) . '</div>';
    }

    /**
     * Generate barcodes and QR codes for shikake based on process type
     */
    private function generateShikakeBarcodes($shikake, $processData, $process)
    {
        // QR code for barcode_kanban (common for all processes)
        // Unik per kanban -> data URI tanpa file (lihat BarcodeHelper::generateQRCodeInline)
        if (!empty($shikake->barcode_kanban)) {
            $shikake->qr_code_path = BarcodeHelper::generateQRCodeInline($shikake->barcode_kanban);
        }
        
        // Process-specific barcodes
        if ($processData) {
            // QR code for barcode_shikake
            if (!empty($processData->barcode_shikake)) {
                $processData->barcode_shikake_path = BarcodeHelper::generateQRCodeCached($processData->barcode_shikake, 'shikake');
            }

            // QR code for qrcode_drawing (drawing QR - common to all processes)
            if (!empty($processData->qrcode_drawing)) {
                $processData->qrcode_drawing_path = BarcodeHelper::generateQRCodeCached($processData->qrcode_drawing, 'shikake');
            }

            // Barcode 1D memakai Code 39 dengan bar sempit 3 dot / lebar 7 dot
            // (lihat BarcodeHelper::CODE39_NARROW). Bar 3 dot tahan dot bleed printer
            // thermal; bar 2 dot membuat celah tertutup, bar menyatu, gagal discan.
            //
            // PENTING - PNG WAJIB tampil 1:1 (tanpa width/max-width/height CSS yang
            // berbeda dari ukuran aslinya). Barcode 1D yang diperkecil membuat bar
            // berdekatan melebur saat di-threshold hitam-putih untuk thermal 203dpi -
            // itu penyebab barcode navigasi dulu selalu gagal discan. Cell bonder
            // memakai table-layout:auto sehingga lebarnya mengikuti barcode
            // (terpanjang "B-AK172.A" = 459px).
            if (!empty($processData->barcode_navigasi)) {
                $processData->barcode_navigasi_path = BarcodeHelper::generateCode39Cached($processData->barcode_navigasi, self::NAVIGASI_BARCODE_HEIGHT, 'shikake');
                $processData->barcode_navigasi_data = BarcodeHelper::sanitizeCode39($processData->barcode_navigasi);
            }

            // Barcode for barcode_process (middle-right)
            if (!empty($processData->barcode_process)) {
                $processData->barcode_process_path = BarcodeHelper::generateCode39Cached($processData->barcode_process, self::PROCESS_BARCODE_HEIGHT, 'shikake');
                $processData->barcode_process_data = BarcodeHelper::sanitizeCode39($processData->barcode_process);
            }
        }

        // Barcode for barcode_mesin (DBL CRIMP specific)
        if ($process === 'DBL CRIMP' && $processData && !empty($processData->barcode_mesin)) {
            $processData->barcode_mesin_path = BarcodeHelper::generateCode39Cached($processData->barcode_mesin, self::PROCESS_BARCODE_HEIGHT, 'shikake');
        }

    }

    /**
     * Get machines by area for dynamic filtering
     */
    public function getMachinesByConveyor(Request $request)
    {
        // Area alone is not enough - the machine list is scoped by the selected
        // process as well, so only machines that actually run that process in
        // the area are offered.
        $machines = $this->ekanbanShikakeService->getMachineOptions(
            $request->get('area_id'),
            $request->get('process')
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
                return response()->json($this->ekanbanShikakeService->getPrintHistoryForTable($request));
            } catch (\Exception $e) {
                Log::error('EkanbanShikake history DataTable error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'filters' => $request->only(['machine', 'date_start', 'date_end', 'shift', 'cutoff', 'process', 'area_id']),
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
        $processTypes = ProcessType::cases();

        return view('schedule.ekanban_shikake.history', compact('areas', 'processTypes'));
    }

    /**
     * Export the print history (same filters as the screen) to Excel
     */
    public function historyExport(Request $request)
    {
        $rows = $this->ekanbanShikakeService->getPrintHistoryRows($request);

        $headers = [
            'No', 'Process', 'Code', 'Conveyor', 'Family', 'Qty', 'Issue', 'Seq',
            'Kanban', 'Machine', 'Tgl Schedule', 'Shift', 'Cut Off', 'Tgl Print',
            'Diprint Oleh', 'Jml Print',
        ];

        $data = $rows->map(function ($row) {
            return [
                $row['DT_RowIndex'],
                $row['process'],
                $row['identifier'],
                $row['conveyor'],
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
            'History Print Shikake',
            $headers,
            $data,
            'history_print_shikake_' . now()->format('Ymd_His') . '.xlsx'
        );
    }
}
