<?php

namespace App\Services;

use App\Models\MasterConveyor;
use App\Services\Listing\SirepApiClient;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sinkronisasi kapasitas conveyor dari API SIREP ke master lokal.
 *
 * Nama conveyor milik e-Kanban (keputusan 16-12-2026): sinkronisasi hanya menulis
 *
 *   kapasitas   normal_capacity dan overtime_capacity
 *   identitas   sirep_conveyor_id dan nama di SIREP (sirep_conveyor_code)
 *
 * Nama lokal, status aktif, dan daftar conveyor tidak pernah diubah dari sini:
 *
 *   conveyor baru di SIREP     ditampilkan; ditambahkan lewat add() bila dipilih
 *   conveyor hilang dari SIREP ditampilkan; dinonaktifkan dari form Edit bila perlu
 *
 * Pencocokan memakai `sirep_conveyor_id` bila sudah pernah tercatat — id itu stabil
 * meski PPC mengganti nama conveyor. Untuk data lama yang belum punya id, dipakai
 * nama SIREP (`sirep_conveyor_code`) atau nama lokal sekali saja, lalu id-nya disimpan.
 *
 * `sirep_conveyor_code` adalah nama yang dikirim ke API listing (lihat
 * ConveyorNameMap). Karena itu ia selalu diperbarui mengikuti SIREP.
 */
class SirepConveyorSyncService
{
    public function __construct(
        private SirepApiClient $client,
    ) {
    }

    /**
     * @param  bool  $apply  false = pratinjau saja, tidak ada yang ditulis
     * @return array{
     *     success: bool, message: string, applied: bool,
     *     rows: array<int, array<string, mixed>>,
     *     diperbarui: int, baru: int, hilang: int, tanpa_kapasitas: int,
     *     ditambah: int, dinonaktifkan: int
     * }
     */
    public function sync(bool $apply = false): array
    {
        try {
            $apiConveyors = $this->client->fetchConveyors();
        } catch (\Throwable $e) {
            Log::error('Sinkronisasi conveyor SIREP gagal', ['error' => $e->getMessage()]);

            return $this->gagal('Tidak dapat mengambil daftar conveyor dari SIREP: ' . $e->getMessage());
        }

        if (empty($apiConveyors)) {
            return $this->gagal('API SIREP tidak mengembalikan satu conveyor pun. Sinkronisasi dibatalkan.');
        }

        $rows = [];
        $diperbarui = $baru = $tanpaKapasitas = 0;
        $idTersentuh = [];
        $tulis = [];

        foreach ($apiConveyors as $item) {
            $nama    = trim((string) ($item['name'] ?? ''));
            $sirepId = isset($item['id']) ? (int) $item['id'] : null;

            if ($nama === '') {
                continue;
            }

            $normal   = $item['normal_capacity']   ?? null;
            $overtime = $item['overtime_capacity'] ?? null;
            $conveyor = $this->cocokkan($sirepId, $nama);

            if ($normal === null) {
                $tanpaKapasitas++;
            }

            // ── Belum ada di master: hanya ditampilkan ───────────────────────
            if (!$conveyor) {
                $baru++;
                $rows[] = $this->baris($nama, null, $normal, $overtime, null, 'baru di SIREP — tambahkan bila dipakai', 'baru', $sirepId);

                continue;
            }

            $idTersentuh[] = $conveyor->id;

            // ── Sudah ada: kapasitas dan identitas SIREP ─────────────────────
            $catatan = [];

            if ((int) ($conveyor->sirep_conveyor_id ?? 0) !== (int) $sirepId) {
                $catatan[] = 'id SIREP dicatat';
            }

            $namaSirepLama = trim((string) $conveyor->sirep_conveyor_code);

            if ($namaSirepLama !== $nama) {
                $catatan[] = $namaSirepLama === ''
                    ? 'nama SIREP dicatat'
                    : "nama SIREP '{$namaSirepLama}' -> '{$nama}'";
            }

            $kapasitasLama = $conveyor->capacity !== null ? (int) $conveyor->capacity : null;

            if ($normal !== null && $kapasitasLama !== (int) $normal) {
                $catatan[] = 'kapasitas ' . ($kapasitasLama ?? 'kosong') . ' -> ' . (int) $normal;
            }

            // overtime_capacity SIREP dipakai apa adanya sebagai ambang pemecahan shift
            // dan batas CO5 (lihat ShiftCapacityCalculator), jadi perubahannya wajib
            // tercatat. Ia hanya ikut ditulis bila kapasitas normal ada.
            if ($normal !== null) {
                $overtimeLama = $conveyor->overtime_capacity !== null ? (int) $conveyor->overtime_capacity : null;
                $overtimeBaru = $overtime !== null ? (int) $overtime : null;

                if ($overtimeLama !== $overtimeBaru) {
                    $catatan[] = 'lembur ' . ($overtimeLama ?? 'kosong') . ' -> ' . ($overtimeBaru ?? 'kosong');
                }
            }

            if (!$conveyor->is_active) {
                $catatan[] = 'nonaktif di e-Kanban';
            }

            $berubah = (bool) array_diff($catatan, ['nonaktif di e-Kanban']);

            if ($berubah) {
                $diperbarui++;
            }

            $rows[] = $this->baris(
                $nama,
                $conveyor->conveyor,
                $normal,
                $overtime,
                $kapasitasLama,
                $catatan ? implode('; ', $catatan) : 'sama',
                $berubah ? 'berubah' : 'sama',
                $sirepId
            );

            $tulis[] = [$conveyor, $sirepId, $nama, $normal, $overtime];
        }

        // ── Conveyor lokal aktif yang tidak ada di API: hanya ditampilkan ─────
        $hilang = $this->semua()->where('is_active', true)
            ->whereNotIn('id', $idTersentuh ?: [0])
            ->orderBy('conveyor')
            ->get();

        foreach ($hilang as $c) {
            $rows[] = $this->baris(
                null,
                $c->conveyor,
                null,
                null,
                $c->capacity !== null ? (int) $c->capacity : null,
                'tidak ada di SIREP — nonaktifkan dari form Edit bila sudah tidak dipakai',
                'hilang'
            );
        }

        if ($apply && $tulis) {
            DB::transaction(function () use ($tulis) {
                foreach ($tulis as [$conveyor, $sirepId, $nama, $normal, $overtime]) {
                    $conveyor->sirep_conveyor_id   = $sirepId;
                    $conveyor->sirep_conveyor_code = $nama;

                    if ($normal !== null) {
                        $conveyor->capacity           = (int) $normal;
                        $conveyor->overtime_capacity  = $overtime !== null ? (int) $overtime : null;
                        $conveyor->capacity_synced_at = now();
                    }

                    if ($conveyor->isDirty()) {
                        $conveyor->updated_by = Auth::id() ?? $conveyor->updated_by;
                        $conveyor->save();
                    }
                }
            });

            Log::info('Kapasitas conveyor disinkronkan dari SIREP', [
                'diperbarui' => $diperbarui,
                'baru'       => $baru,
                'hilang'     => $hilang->count(),
                'oleh'       => Auth::id(),
            ]);
        }

        return [
            'success'         => true,
            'message'         => $this->pesan($apply, $diperbarui, $baru, $hilang->count(), $tanpaKapasitas),
            'applied'         => $apply,
            'rows'            => $rows,
            'diperbarui'      => $diperbarui,
            'baru'            => $baru,
            'hilang'          => $hilang->count(),
            'tanpa_kapasitas' => $tanpaKapasitas,
            // Dipertahankan untuk pemanggil lama; sinkronisasi tidak lagi menambah
            // atau menonaktifkan conveyor.
            'ditambah'        => 0,
            'dinonaktifkan'   => 0,
        ];
    }

    /**
     * Tambahkan satu conveyor SIREP ke master. Nama lokal awalnya sama dengan nama
     * SIREP dan dapat diubah sesudahnya dari form Edit.
     *
     * @return array{success: bool, message: string, conveyor?: MasterConveyor}
     */
    public function add(int $sirepId): array
    {
        try {
            $apiConveyors = $this->client->fetchConveyors();
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Tidak dapat mengambil daftar conveyor dari SIREP: ' . $e->getMessage()];
        }

        $item = collect($apiConveyors)->first(fn ($c) => isset($c['id']) && (int) $c['id'] === $sirepId);

        if (!$item) {
            return ['success' => false, 'message' => 'Conveyor tersebut tidak ada di SIREP.'];
        }

        $nama = trim((string) ($item['name'] ?? ''));

        if ($nama === '') {
            return ['success' => false, 'message' => 'Conveyor SIREP tersebut tidak bernama.'];
        }

        return DB::transaction(function () use ($item, $nama, $sirepId) {
            $ada = $this->cocokkan($sirepId, $nama);

            if ($ada) {
                return ['success' => false, 'message' => "Conveyor SIREP {$nama} sudah ada di master sebagai {$ada->conveyor}."];
            }

            if ($this->semua()->whereRaw('TRIM(conveyor) = ?', [$nama])->exists()) {
                return [
                    'success' => false,
                    'message' => "Nama {$nama} sudah dipakai conveyor lain di e-Kanban. Ganti dulu nama conveyor itu, lalu tambahkan lagi.",
                ];
            }

            $normal   = $item['normal_capacity']   ?? null;
            $overtime = $item['overtime_capacity'] ?? null;

            $baru = new MasterConveyor();
            $baru->conveyor            = $nama;
            $baru->sirep_conveyor_id   = $sirepId;
            $baru->sirep_conveyor_code = $nama;
            $baru->is_active           = true;
            $baru->deactivated_at      = null;
            $baru->capacity            = $normal !== null ? (int) $normal : null;
            $baru->overtime_capacity   = $overtime !== null ? (int) $overtime : null;
            $baru->capacity_synced_at  = $normal !== null ? now() : null;
            $baru->created_by          = Auth::id();
            $baru->save();

            Log::info('Conveyor SIREP ditambahkan ke master', ['conveyor' => $nama, 'sirep_id' => $sirepId, 'oleh' => Auth::id()]);

            return ['success' => true, 'message' => "Conveyor {$nama} ditambahkan.", 'conveyor' => $baru];
        });
    }

    /**
     * Cocokkan satu conveyor API ke master.
     *
     * Urutannya: id SIREP (paling stabil) → nama SIREP yang tercatat → nama lokal.
     * Conveyor nonaktif ikut dicari agar yang muncul kembali di API tidak dianggap baru.
     */
    private function cocokkan(?int $sirepId, string $nama): ?MasterConveyor
    {
        if ($sirepId) {
            $byId = $this->semua()->where('sirep_conveyor_id', $sirepId)->first();

            if ($byId) {
                return $byId;
            }
        }

        return $this->semua()->whereNull('sirep_conveyor_id')
            ->where(function ($q) use ($nama) {
                $q->whereRaw('TRIM(sirep_conveyor_code) = ?', [$nama])
                    ->orWhere(function ($q2) use ($nama) {
                        $q2->whereRaw("TRIM(IFNULL(sirep_conveyor_code, '')) = ''")
                            ->whereRaw('TRIM(conveyor) = ?', [$nama]);
                    });
            })
            ->first();
    }

    /**
     * Semua conveyor tanpa pembatasan area pengguna. Sinkronisasi bisa dijalankan
     * oleh user satu area (lewat Dashboard); tanpa ini conveyor area lain tidak
     * tercocokkan dan tampak "baru" di SIREP.
     */
    private function semua()
    {
        return MasterConveyor::withoutGlobalScope('restrictedByArea');
    }

    /** @return array<string, mixed> */
    private function baris(?string $sirepName, ?string $lokal, $normal, $overtime, ?int $kapasitasLama, string $status, string $state, ?int $sirepId = null): array
    {
        return [
            'sirep_id'          => $sirepId,
            'sirep_name'        => $sirepName,
            'conveyor'          => $lokal,
            'normal_capacity'   => $normal !== null ? (int) $normal : null,
            'overtime_capacity' => $overtime !== null ? (int) $overtime : null,
            'capacity_lama'     => $kapasitasLama,
            'status'            => $status,
            'state'             => $state,
        ];
    }

    private function pesan(bool $apply, int $ubah, int $baru, int $hilang, int $kosong): string
    {
        $p = ($apply ? 'Sinkronisasi selesai' : 'Pratinjau') . ": {$ubah} conveyor diperbarui.";

        if ($baru > 0) {
            $p .= " {$baru} conveyor ada di SIREP tetapi belum di e-Kanban; tambahkan dari daftar ini bila dipakai.";
        }

        if ($hilang > 0) {
            $p .= " {$hilang} conveyor aktif tidak ada di SIREP.";
        }

        if ($kosong > 0) {
            $p .= " {$kosong} conveyor kapasitasnya masih kosong di SIREP.";
        }

        if ($apply) {
            $p .= ' Nama conveyor dan jadwal yang sudah dibuat tidak ikut berubah.';
        }

        return $p;
    }

    /** @return array<string, mixed> */
    private function gagal(string $pesan): array
    {
        return [
            'success'         => false,
            'message'         => $pesan,
            'applied'         => false,
            'rows'            => [],
            'diperbarui'      => 0,
            'baru'            => 0,
            'hilang'          => 0,
            'tanpa_kapasitas' => 0,
            'ditambah'        => 0,
            'dinonaktifkan'   => 0,
        ];
    }
}
