<?php

namespace App\Services;

use App\Models\AssySchedule;
use App\Models\ListingStage;
use App\Models\MasterConveyor;
use App\Services\Listing\SyncActivity;
use App\Services\Schedule\DayScheduleBuilder;
use App\Services\Schedule\ScheduleCleanupService;
use App\Services\Schedule\ShiftCapacityCalculator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AssySchedulerService
{
    protected $listingSyncService;
    protected $capacityCalculator;
    protected $dayBuilder;

    protected $conveyorSync;
    protected $activity;

    public function __construct(
        ListingSyncService $listingSyncService,
        ShiftCapacityCalculator $capacityCalculator,
        DayScheduleBuilder $dayBuilder,
        SirepConveyorSyncService $conveyorSync,
        SyncActivity $activity
    ) {
        $this->conveyorSync = $conveyorSync;
        $this->listingSyncService = $listingSyncService;
        $this->capacityCalculator = $capacityCalculator;
        $this->dayBuilder = $dayBuilder;
        $this->activity = $activity;
    }

    /**
     * Sebutan sumber listing untuk pesan ke operator.
     *
     * Pesan galat harus menyebut sumber yang benar-benar dipakai: menyebut
     * "database listing" saat sumbernya API membuat operator memeriksa sistem
     * yang salah.
     *
     * @param  string|null  $source  Nilai dari hasil sinkronisasi; null = ambil dari config
     */
    private function sourceLabel(?string $source = null): string
    {
        $source ??= config('sirep.listing_source');

        return $source === 'db' ? 'database listing lama (PPC)' : 'API SIREP';
    }

    /**
     * Generate assy schedules for the specified date range with cutoff system
     *
     * @param string $startDate
     * @param string $endDate
     * @param int|null $conveyorId
     * @return array
     */
    public function generateSchedules($startDate, $endDate, $conveyorId = null)
    {
        $startDate = Carbon::parse($startDate)->startOfDay();
        $endDate   = Carbon::parse($endDate)->endOfDay();

        // ─── STEP 0: Perbarui kapasitas dan nama SIREP conveyor lebih dulu ─────
        // Kapasitas menentukan jumlah shift dan CO, dan nama SIREP dipakai untuk
        // meminta listing. Daftar dan nama lokal conveyor tidak diubah di sini:
        // conveyor baru di SIREP ditambahkan dari halaman Master Conveyor.
        $conveyorSync = $this->conveyorSync->sync(true);

        if (!$conveyorSync['success']) {
            return [
                'success'     => false,
                'step_failed' => 'sync_conveyor',
                'message'     => 'Gagal menyamakan daftar conveyor dengan SIREP: '
                    . $conveyorSync['message']
                    . ' Proses generate dihentikan sebelum listing diambil.',
                'sync_detail' => null,
                'generated'   => 0,
            ];
        }

        Log::info('Kapasitas conveyor diperbarui dari SIREP sebelum generate', [
            'diperbarui' => $conveyorSync['diperbarui'],
            'baru'       => $conveyorSync['baru'],
            'hilang'     => $conveyorSync['hilang'],
        ]);

        // ─── STEP 1: Ambil listing dari sumber aktif (API SIREP) → listing_stage ───
        // TANPA transaksi pembungkus di sini. Langkah ini memanggil API SIREP
        // (satu permintaan per conveyor, masing-masing bisa sampai timeout 30s),
        // dan dulu seluruh rangkaian itu berjalan di dalam satu transaksi yang
        // sudah menghapus baris listing_stage — lock-nya tertahan selama seluruh
        // panggilan HTTP, sehingga generate yang berjalan bersamaan saling
        // menunggu sampai lock wait timeout. syncListingData mengambil data dulu,
        // baru menulis di dalam DB::transaction-nya sendiri.
        //
        // Staging SENGAJA tidak dikosongkan lebih dulu (dulu: deleteListingStageData).
        // Sinkronisasi sudah merekonsiliasi — menambah, memperbarui, dan menghapus
        // yang dibatalkan — sehingga pengosongan itu tidak menambah apa pun, tetapi
        // membuka celah selama panggilan HTTP: listing yang belum terkunci hilang,
        // jadwal pending-nya ikut terhapus lewat FK cascade, dan verify yang jatuh di
        // celah itu mengunci shift tanpa listing tersebut. Kasus B3-ENG 13-10-2026:
        // S2 diverifikasi 19:53:51, sinkron baru menulis ulang 19:54:03, 7YA1A (2 pcs)
        // tidak pernah terjadwal. Pengosongan juga mengganti id listing di setiap
        // generate (layar verifikasi yang sudah terbuka kehilangan acuannya) dan
        // melangkahi pengaman rekonsiliasi untuk conveyor yang gagal diambil.
        //
        // Generate untuk satu conveyor hanya mengambil listing conveyor itu. Dulu seluruh
        // conveyor ikut disinkron, sehingga listing yang dibatalkan PPC di conveyor lain
        // terhapus beserta jadwal pending-nya tanpa disusun ulang.
        $conveyorCodes = [];

        if ($conveyorId) {
            $namaConveyor = MasterConveyor::whereKey($conveyorId)->value('conveyor');

            if ($namaConveyor) {
                $conveyorCodes = [trim((string) $namaConveyor)];
            }
        }

        try {
            $syncResult = $this->listingSyncService->syncListingData(
                $startDate->format('Y-m-d'),
                $endDate->format('Y-m-d'),
                $conveyorCodes
            );

            if (!$syncResult['success']) {
                return [
                    'success'     => false,
                    'step_failed' => 'sync_listing',
                    'message'     => 'Gagal mengambil data listing terbaru dari ' . $this->sourceLabel($syncResult['source'] ?? null) . ': '
                        . rtrim((string) ($syncResult['message'] ?? 'Sumber listing tidak tersedia.'), ' .')
                        . '. Proses generate dihentikan dan tidak ada sumber cadangan yang dicoba.',
                    'sync_detail' => null,
                    'generated'   => 0,
                ];
            }

        } catch (\Exception $e) {
            Log::error("Listing sync/clone failed", ['error' => $e->getMessage()]);
            return [
                'success'     => false,
                'step_failed' => 'sync_listing',
                'message'     => 'Tidak dapat terhubung ke ' . $this->sourceLabel() . '. Proses generate dihentikan dan tidak ada sumber cadangan yang dicoba. (' . $e->getMessage() . ')',
                'sync_detail' => null,
                'generated'   => 0,
            ];
        }

        $syncDetail = [
            'total_records' => $syncResult['total_records'] ?? 0,
            'synced'        => $syncResult['synced']        ?? 0,
            'skipped'       => $syncResult['skipped']       ?? 0,
        ];

        // ─── STEP 2: Susun assy schedule dari listing_stage ──────────────────
        $susun = $this->susunJadwal($startDate, $endDate, $conveyorId);

        if (!$susun['success']) {
            return [
                'success'     => false,
                'step_failed' => 'generate',
                'message'     => 'Gagal melakukan generate schedule: ' . $susun['error'],
                'sync_detail' => $syncDetail,
                'generated'   => 0,
            ];
        }

        // Waktu generate terakhir untuk badge header — dicatat di sini, bukan dibaca dari
        // assy_schedule.created_at yang ikut bergeser saat verify/unverify (lihat SyncActivity).
        $this->activity->recordGenerate(
            $startDate,
            $endDate,
            $conveyorCodes[0] ?? null,
            $susun['no_listing'] ? 0 : (int) $susun['generated']
        );

        if ($susun['no_listing']) {
            return [
                'success'     => true,
                'step_failed' => null,
                'message'     => 'Tidak ada data listing ditemukan untuk rentang tanggal yang dipilih.',
                'generated'   => 0,
                'sync_detail' => $syncDetail,
            ];
        }

        $generatedCount = $susun['generated'];
        $capacityErrors = $susun['capacity_missing'];
        $conveyorErrors = $susun['conveyor_inactive'];
        $ambangCadangan = $susun['ambang_cadangan'];
        $belumTerjadwal = $susun['belum_terjadwal'];

        $message = "Berhasil membuat {$generatedCount} schedule.";

        if ($conveyorSync['baru']) {
            $message .= sprintf(
                ' %d conveyor ada di SIREP tetapi belum di e-Kanban; tambahkan dari Master Conveyor bila dipakai.',
                $conveyorSync['baru']
            );
        }

        if (!empty($capacityErrors)) {
            $message .= ' Dilewati karena kapasitas SIREP belum tersinkron: '
                . implode(', ', $capacityErrors) . '.';
        }

        if (!empty($conveyorErrors)) {
            $message .= ' Dilewati karena sudah tidak terdaftar di SIREP: '
                . implode(', ', $conveyorErrors) . '.';
        }

        if (!empty($ambangCadangan)) {
            $message .= ' Dijadwalkan tanpa jatah lembur karena SIREP belum mengirim '
                . 'overtime_capacity: ' . implode(', ', $ambangCadangan) . '.';
        }

        if (!empty($belumTerjadwal)) {
            $message .= ' Sebagian listing belum terjadwal karena seluruh shift hari itu sudah '
                . 'diverifikasi: ' . implode(', ', $belumTerjadwal) . '. Bila kanbannya belum '
                . 'dicetak, unverify shift itu lalu generate ulang. Bila sudah dicetak, masukkan kekurangannya '
                . 'lewat Listing Manual di hari berikutnya.';
        }

        // Rekonsiliasi kini satu-satunya jalan listing yang dibatalkan PPC keluar dari
        // staging. Bila pengamannya menahan penghapusan (respons kosong, penyusutan
        // tidak wajar, jadwal sudah terkunci), operator perlu tahu.
        $syncWarnings = $syncResult['warnings'] ?? [];

        if (!empty($syncWarnings)) {
            $message .= ' Peringatan sinkron SIREP: ' . implode(' ', array_slice($syncWarnings, 0, 2))
                . (count($syncWarnings) > 2 ? ' (+' . (count($syncWarnings) - 2) . ' peringatan lain di log).' : '');
        }

        return [
            'success'          => true,
            'step_failed'      => null,
            'message'          => $message,
            'generated'        => $generatedCount,
            'sync_detail'      => $syncDetail,
            'sync_warnings'    => $syncWarnings,
            'conveyor_sync'    => [
                'diperbarui' => $conveyorSync['diperbarui'],
                'baru'       => $conveyorSync['baru'],
                'hilang'     => $conveyorSync['hilang'],
            ],
            'capacity_missing' => array_values($capacityErrors),
            'conveyor_inactive' => array_values($conveyorErrors),
            'ambang_cadangan'   => array_values($ambangCadangan),
            'belum_terjadwal'   => $belumTerjadwal,
        ];
    }

    /**
     * Tahap susun generate: bersihkan jadwal yang belum terlindungi pada rentang itu lalu
     * susun ulang dari listing_stage, untuk satu conveyor bila diberikan.
     *
     * Dipakai generate dan pemeriksaan kesegaran layar verifikasi (satu tanggal ×
     * conveyor), supaya keduanya menyusun dengan aturan dan penguncian yang sama.
     *
     * @return array{success: bool, error: ?string, no_listing: bool, generated: int,
     *               capacity_missing: array<int, string>, conveyor_inactive: array<int, string>,
     *               ambang_cadangan: array<int, string>, belum_terjadwal: array<int, string>}
     */
    public function susunJadwal(Carbon $startDate, Carbon $endDate, ?int $conveyorId = null): array
    {
        $startDate = $startDate->copy()->startOfDay();
        $endDate   = $endDate->copy()->endOfDay();

        $hasil = [
            'success'           => true,
            'error'             => null,
            'no_listing'        => false,
            'generated'         => 0,
            'capacity_missing'  => [],
            'conveyor_inactive' => [],
            'ambang_cadangan'   => [],
            'belum_terjadwal'   => [],
        ];

        // Transaksi baru dibuka di tengah blok; catch hanya boleh me-rollback transaksi
        // miliknya sendiri, bukan transaksi pemanggil.
        $transaksiDibuka = false;

        try {
            // Seluruh listing rentang itu, termasuk yang sebagian sudah dipegang jadwal
            // terkunci. Bagian yang sudah dipegang dikurangkan per listing_id oleh
            // DayScheduleBuilder — dulu listing seperti itu dibuang utuh, sehingga
            // potongan milik shift yang belum diverifikasi ikut hilang.
            $listingsQuery = $this->dayBuilder->listingQuery()
                ->whereBetween('listing_date_time', [$startDate, $endDate]);

            if ($conveyorId) {
                $listingsQuery->where('conveyor', function($query) use ($conveyorId) {
                    $query->select('conveyor')
                        ->from('master_conveyor')
                        ->where('id', $conveyorId)
                        ->where('is_active', 1)
                        ->limit(1);
                });
            }

            // Dibaca sebelum transaksi dibuka — lihat kunci di bawah.
            $listings = $listingsQuery->get();

            if ($listings->isEmpty()) {
                $hasil['no_listing'] = true;

                return $hasil;
            }

            DB::beginTransaction();
            $transaksiDibuka = true;

            // Verify dan unverify juga menulis ulang shift pada hari-hari ini. Tanpa saling
            // tunggu, keduanya bisa menyusun shift yang sama bersamaan (baris ganda atau
            // hilang). Kunci baris conveyornya — urut id supaya dua generate yang berjalan
            // bersamaan tidak saling deadlock. Kunci ini harus menjadi bacaan PERTAMA di
            // transaksi: pada REPEATABLE READ snapshot terbentuk di SELECT biasa pertama,
            // jadi generate yang sempat menunggu verify tetap melihat hasil verify itu.
            MasterConveyor::whereIn('conveyor', $listings->pluck('conveyor')->unique()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            // Group listings by date and conveyor
            $groupedListings = $listings->groupBy(function ($listing) {
                return $listing->listing_date_time->format('Y-m-d') . '_' . $listing->conveyor;
            });

            $generatedCount = 0;
            $schedulesToCreate = [];
            $capacityErrors = [];
            $ambangCadangan = [];
            $conveyorErrors = [];
            $belumTerjadwal = [];
            $days = [];

            // Tahap 1: pilih hari yang boleh dijadwalkan, lalu bersihkan jadwalnya yang
            // belum terlindungi. SEMUA hari dibersihkan lebih dulu sebelum satu pun disusun:
            // item yang dipindah antar tanggal lewat layar verifikasi masih memegang
            // listing asalnya, dan bila pembersihan diselang-seling dengan penyusunan,
            // urutan grup menentukan apakah qty itu terhitung dua kali atau hilang.
            foreach ($groupedListings as $groupKey => $groupListings) {
                list($date, $conveyorName) = explode('_', $groupKey, 2);
                
                // Hanya conveyor yang masih terdaftar di SIREP yang dijadwalkan.
                // Yang sudah dinonaktifkan sengaja dilewati: jadwal lamanya tetap ada,
                // tetapi tidak boleh bertambah.
                $conveyor = MasterConveyor::active()->where('conveyor', $conveyorName)->first();

                if (!$conveyor) {
                    $nonaktif = MasterConveyor::where('conveyor', $conveyorName)->first();

                    if ($nonaktif) {
                        $conveyorErrors[$conveyorName] = $conveyorName;
                        Log::warning('Conveyor dilewati: sudah tidak ada di SIREP (nonaktif)', [
                            'conveyor' => $conveyorName,
                        ]);
                    } else {
                        Log::warning("Conveyor not found: {$conveyorName}");
                    }

                    continue;
                }

                // Conveyor generate per CO tidak punya jadwal rencana: kanbannya dibuat dari
                // halaman Generate Kanban, dan baris rencana di sini akan bercampur dengan
                // baris hasil generate.
                if ($conveyor->isPerCo()) {
                    continue;
                }

                $scheduleDate  = Carbon::parse($date);
                $shiftCapacity = (int) ($conveyor->capacity ?? 0);

                // normal_capacity milik SIREP dan wajib ada — ia yang membagi CO1-CO4.
                // Tanpa itu tidak ada dasar menjadwalkan apa pun, dan menebak angka
                // menghasilkan jadwal yang salah diam-diam.
                if ($shiftCapacity <= 0) {
                    $capacityErrors[$conveyorName] = $conveyorName;
                    Log::warning('Conveyor dilewati: kapasitas SIREP belum tersinkron', [
                        'conveyor'      => $conveyorName,
                        'schedule_date' => $scheduleDate->format('Y-m-d'),
                    ]);
                    continue;
                }

                // overtime_capacity boleh belum ada: conveyor itu diperlakukan sebagai
                // tidak punya jatah lembur, sehingga ambangnya jatuh ke normal_capacity.
                // Ia tetap terjadwal, dan hari yang melampaui kapasitas normal pecah jadi
                // dua shift alih-alih menumpuk di CO5.
                if ($this->capacityCalculator->overtimeCapacityIsFallback($conveyor->overtime_capacity)) {
                    $ambangCadangan[$conveyorName] = $conveyorName;
                }

                $this->dayBuilder->clearUnprotected($conveyor, $scheduleDate);

                $days[] = [$conveyor, $scheduleDate, $groupListings];
            }

            // Tahap 2: susun tiap hari. Jumlah shift DIHITUNG dari demand penuh SIREP hari
            // itu (satu shift menampung tepat overtime_capacity); bagian listing yang sudah
            // dipegang shift terkunci dikurangkan, dan sisanya diisi ke shift yang masih
            // kosong. Penanda is_overtime sengaja tidak dipakai — ia baru ditetapkan PPC
            // mendekati hari produksi, sehingga generate untuk tanggal ke depan akan
            // berubah hasilnya tergantung kapan dijalankan.
            foreach ($days as [$conveyor, $scheduleDate, $groupListings]) {
                $plan = $this->dayBuilder->plan($conveyor, $scheduleDate, $groupListings);

                // Demand yang melampaui kapasitas nominal hari itu tetap dijadwalkan
                // (CO5 shift terakhir menampungnya), tetapi harus terlihat supaya bisa
                // diperiksa sebelum jadwal dikunci.
                $shiftCapacity = (int) $conveyor->capacity;
                $nominalHari   = $this->capacityCalculator->nominalDayCapacity(
                    $shiftCapacity, $plan['overtime_capacity'], $plan['max_shifts']
                );

                if ($plan['full_demand'] > $nominalHari) {
                    Log::warning('Listing melampaui kapasitas nominal hari itu', [
                        'conveyor'          => $conveyor->conveyor,
                        'schedule_date'     => $scheduleDate->format('Y-m-d'),
                        'total_qty'         => $plan['full_demand'],
                        'normal_capacity'   => $shiftCapacity,
                        'overtime_capacity' => $plan['overtime_capacity'],
                        'shift_dipakai'     => $plan['max_shifts'],
                        'kapasitas_nominal' => $nominalHari,
                    ]);
                }

                // Hanya terjadi bila semua shift hari itu sudah terkunci, mis. SIREP
                // menambah qty setelah verifikasi. Tidak dibuang diam-diam.
                if ($plan['unallocated'] > 0) {
                    $belumTerjadwal[] = sprintf(
                        '%s %s (%d pcs)',
                        $conveyor->conveyor,
                        $scheduleDate->format('d-m-Y'),
                        $plan['unallocated']
                    );
                    Log::warning('Sebagian listing belum terjadwal: seluruh shift hari itu sudah terkunci', [
                        'conveyor'      => $conveyor->conveyor,
                        'schedule_date' => $scheduleDate->format('Y-m-d'),
                        'full_demand'   => $plan['full_demand'],
                        'unallocated'   => $plan['unallocated'],
                    ]);
                }

                Log::info("CO5 pre-mapping result", [
                    'conveyor_id'      => $conveyor->id,
                    'schedule_date'    => $scheduleDate->format('Y-m-d'),
                    'total_qty'        => $plan['full_demand'],
                    'remaining_qty'    => $plan['remaining'],
                    'max_shifts'       => $plan['max_shifts'],
                    'overtime_day'     => $plan['overtime_day'],
                    'co5_needed'       => $plan['co5_needed'],
                    'overtime_capacity'=> $plan['overtime_capacity'],
                    'shift_capacities' => $plan['shift_capacities'],
                ]);

                $schedulesToCreate = array_merge($schedulesToCreate, $plan['schedules']);
            }

            // Step 10: Bulk insert all schedules
            if (!empty($schedulesToCreate)) {
                foreach (array_chunk($schedulesToCreate, 500) as $chunk) {
                    AssySchedule::insert($chunk);
                }
                $generatedCount = count($schedulesToCreate);
            }

            DB::commit();

            return [
                'generated'         => $generatedCount,
                'capacity_missing'  => array_values($capacityErrors),
                'conveyor_inactive' => array_values($conveyorErrors),
                'ambang_cadangan'   => array_values($ambangCadangan),
                'belum_terjadwal'   => $belumTerjadwal,
            ] + $hasil;
        } catch (\Exception $e) {
            if ($transaksiDibuka) {
                DB::rollBack();
            }
            Log::error("Schedule generation failed", ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return ['success' => false, 'error' => $e->getMessage()] + $hasil;
        }
    }

    /**
     * Get schedules for datatable
     *
     * @param array $filters
     * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     */
    public function getSchedulesQuery($filters = [])
    {
        $query = AssySchedule::with(['conveyor', 'listingStage'])
            ->orderBy('schedule', 'asc')
            ->orderBy('conveyor_id', 'asc')
            ->orderBy('shift', 'asc');

        // Apply filters
        if (!empty($filters['start_date'])) {
            $query->whereDate('schedule', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->whereDate('schedule', '<=', $filters['end_date']);
        }

        if (!empty($filters['conveyor_id'])) {
            $query->where('conveyor_id', $filters['conveyor_id']);
        }

        return $query;
    }

    /**
     * Verify a schedule (change status)
     *
     * @param int $scheduleId
     * @return array
     */
    public function verifySchedule($scheduleId)
    {
        // Stub lama ini dulu mengunci satu baris tanpa membuat kanban, tanpa snapshot SIREP,
        // dan tanpa aturan verifikasi lain (mis. tanggal yang sudah lewat). Tidak ada layar
        // yang memanggilnya; ditutup supaya tidak menjadi jalan pintas yang melangkahi
        // ScheduleVerificationService::verifySchedule.
        Log::warning('Verify lewat assy-scheduler ditolak; gunakan Schedule Verification', [
            'schedule_id' => $scheduleId,
        ]);

        return [
            'success' => false,
            'message' => 'Verifikasi hanya bisa dilakukan dari menu Schedule Verification '
                . '(per conveyor, tanggal, dan shift) agar kanban dan saldo ikut terbentuk.',
        ];
    }

    /**
     * Delete schedule(s) for a date range
     *
     * @param string $startDate
     * @param string $endDate
     * @param int|null $conveyorId
     * @return array
     */
    public function deleteSchedules($startDate, $endDate, $conveyorId = null)
    {
        try {
            // Hanya jadwal yang belum diverifikasi dan belum punya kanban. Shift terkunci dibuka lewat
            // Unverify, hasil Generate Kanban per CO lewat Batal; keduanya mengembalikan saldonya.
            $deletedCount = app(ScheduleCleanupService::class)->deleteUnlockedSchedulesInRange(
                Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay(), $conveyorId ? (int) $conveyorId : null
            );

            return [
                'success' => true,
                'message' => "Deleted {$deletedCount} schedule(s) successfully",
                'deleted' => $deletedCount,
            ];
        } catch (\Exception $e) {
            Log::error("Schedule deletion failed", ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Failed to delete schedules: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Delete existing assy_schedule records for the specified date range
     *
     * @param \Carbon\Carbon $startDate
     * @param \Carbon\Carbon $endDate
     * @param int|null $conveyorId
     * @return int Number of deleted records
     */
    private function deleteExistingSchedules($startDate, $endDate, $conveyorId = null)
    {
        $query = AssySchedule::whereBetween('schedule', [$startDate, $endDate])
            ->whereNull('generation_id');
        
        if ($conveyorId) {
            $query->where('conveyor_id', $conveyorId);
        }
        
        $deletedCount = $query->delete();
        
        Log::info("Deleted {$deletedCount} existing assy_schedule records for date range", [
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $endDate->format('Y-m-d'),
            'conveyor_id' => $conveyorId
        ]);
        
        return $deletedCount;
    }

    /**
     * Get manage data for a specific conveyor and date
     *
     * @param int $conveyorId
     * @param string $date
     * @return array
     */
    public function getManageData($conveyorId, $date)
    {
        try {
            $date = Carbon::parse($date);
            $conveyor = MasterConveyor::findOrFail($conveyorId);

            // Get existing scheduled items
            $scheduledItems = AssySchedule::where('conveyor_id', $conveyorId)
                ->whereDate('schedule', $date)
                ->with('listingStage')
                ->orderBy('shift')
                ->orderBy('seq')
                ->orderBy('listing_id')
                ->get();

            // Group scheduled items by shift. Jumlah shift dibaca dari master.
            $shifts = [];
            // Jumlah shift mengikuti jadwal yang benar-benar terbentuk pada tanggal itu.
            $maxShifts = max(1, (int) $scheduledItems->max('shift'));
            $shiftCapacity = (int) ($conveyor->capacity ?? 0);

            // Initialize all shifts
            for ($i = 1; $i <= $maxShifts; $i++) {
                $shifts[$i] = [
                    'total_capacity' => $shiftCapacity,
                    'used_capacity' => 0,
                    'items' => []
                ];
            }

            // Populate shifts with scheduled items
            foreach ($scheduledItems as $item) {
                if (isset($shifts[$item->shift])) {
                    $shifts[$item->shift]['items'][] = [
                        'id' => $item->id,
                        'assy' => $item->assy,
                        'qty' => $item->qty,
                        'listing_id' => $item->listing_id,
                        'listing_date_time' => $item->listingStage ? $item->listingStage->listing_date_time->format('Y-m-d H:i') : ''
                    ];
                    $shifts[$item->shift]['used_capacity'] += $item->qty;
                }
            }

            // Calculate real counts for header
            $totalAssyCount = AssySchedule::where('conveyor_id', $conveyorId)
                ->whereDate('schedule', $date)
                ->distinct('assy')
                ->count();
                
            $totalListingCount = AssySchedule::where('conveyor_id', $conveyorId)
                ->whereDate('schedule', $date)
                ->sum('qty');

            return [
                'success' => true,
                'shifts' => $shifts,
                'conveyor' => $conveyor,
                'date' => $date->format('Y-m-d'),
                'total_assy_count' => $totalAssyCount,
                'total_listing_count' => $totalListingCount
            ];
        } catch (\Exception $e) {
            Log::error("Get manage data failed", ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Failed to get manage data: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Save manage data changes
     *
     * @param int $conveyorId
     * @param string $date
     * @param array $shifts
     * @return array
     */
    public function saveManageData($conveyorId, $date, $shifts)
    {
        try {
            DB::beginTransaction();

            $date = Carbon::parse($date);
            $conveyor = MasterConveyor::findOrFail($conveyorId);

            if ($conveyor->isPerCo()) {
                DB::rollBack();

                return [
                    'success' => false,
                    'message' => "{$conveyor->conveyor} memakai Generate Kanban per CO; jadwalnya diatur di halaman Generate Kanban.",
                ];
            }

            // Collect all item IDs that are being updated
            $itemsToUpdateIds = [];
            foreach ($shifts as $shiftNumber => $shiftData) {
                if (!empty($shiftData['items'])) {
                    foreach ($shiftData['items'] as $item) {
                        $itemsToUpdateIds[] = $item['id'];
                    }
                }
            }

            // Only delete existing schedules that are being replaced/updated
            if (!empty($itemsToUpdateIds)) {
                AssySchedule::whereIn('id', $itemsToUpdateIds)->delete();
            }

            $createdCount = 0;

            // Recreate schedules based on new arrangement
            foreach ($shifts as $shiftNumber => $shiftData) {
                if (!empty($shiftData['items'])) {
                    foreach ($shiftData['items'] as $item) {
                        // Get original listing data
                        $type = $item['type'] ?? 'shift'; // Default to 'shift' if not provided

                        if ($type === 'available') {
                            // delete assy schedule from original date
                            AssySchedule::where('id', $item['id'])->delete();
                        }

                        $listingStage = ListingStage::find($item['listing_id']);
                        
                        if ($listingStage) {
                            AssySchedule::create([
                                'schedule' => $date,
                                'conveyor_id' => $conveyorId,
                                'listing_id' => $listingStage->id,
                                'shift' => $shiftNumber,
                                'assycode' => $listingStage->assycode,
                                'assy' => $listingStage->assy,
                                'qty' => $item['qty'], // Use the possibly modified qty
                                'seq' => $listingStage->seq,
                                'mode' => $listingStage->mode,
                                'snp' => $listingStage->snp,
                                'snpa' => $listingStage->snpa,
                                'created_by' => Auth::id(),
                            ]);
                            $createdCount++;
                        }
                    }
                }
            }

            DB::commit();

            return [
                'success' => true,
                'message' => "Successfully updated schedule with {$createdCount} items",
                'created' => $createdCount,
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Save manage data failed", ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Failed to save manage data: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Get available assy data with date range filter and pagination
     *
     * @param int $conveyorId
     * @param string $selectedDate
     * @param string|null $startDate
     * @param string|null $endDate
     * @param int $page
     * @param int $perPage
     * @return array
     */
    public function getAvailableAssyData($conveyorId, $selectedDate, $startDate = null, $endDate = null, $page = 1, $perPage = 20)
    {
        try {
            $selectedDate = Carbon::parse($selectedDate);

            // Default date range: selected date to +7 days
            if (!$startDate) {
                $startDate = $selectedDate->format('Y-m-d');
            }
            if (!$endDate) {
                $endDate = $selectedDate->copy()->addDays(7)->format('Y-m-d');
            }

            // Validate maximum 7-day range
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);
            if ($start->diffInDays($end) > 7) {
                // Adjust to 7-day range from selected date
                $startDate = $selectedDate->format('Y-m-d');
                $endDate = $selectedDate->copy()->addDays(7)->format('Y-m-d');
            }

            // Get available assy schedules from future dates that can be moved to selected date
            $query = AssySchedule::where('conveyor_id', $conveyorId)
                ->whereBetween('schedule', [
                    Carbon::parse($startDate)->startOfDay(),
                    Carbon::parse($endDate)->endOfDay()
                ])
                // Only get schedules from dates after the selected date
                ->whereDate('schedule', '!=', $selectedDate)
                // Exclude assy codes already assigned to the selected date
                ->whereNotNull('assycode')
                ->where('assycode', '!=', '')
                ->whereNotNull('assy')
                ->where('assy', '!=', '')
                ->where('qty', '>', 0)
                ->orderBy('schedule')
                ->orderBy('shift')
                ->orderBy('seq')
                ->orderBy('listing_id');

            // Get paginated results
            $totalCount = $query->count();
            $items = $query->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();

            // Prepare available items
            $available = [];
            foreach ($items as $item) {
                $available[] = [
                    'id' => $item->id,
                    'assy' => $item->assy,
                    'qty' => $item->qty,
                    'schedule_date' => $item->schedule->format('Y-m-d'),
                    'shift' => $item->shift,
                    'listing_id' => $item->listing_id
                ];
            }

            $totalPages = ceil($totalCount / $perPage);

            return [
                'success' => true,
                'available' => $available,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $totalCount,
                    'total_pages' => $totalPages,
                    'has_next' => $page < $totalPages,
                    'has_prev' => $page > 1
                ],
                'date_range' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'selected_date' => $selectedDate->format('Y-m-d')
                ]
            ];
        } catch (\Exception $e) {
            Log::error("Get available assy data failed", ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'Failed to get available assy data: ' . $e->getMessage(),
            ];
        }
    }
}
