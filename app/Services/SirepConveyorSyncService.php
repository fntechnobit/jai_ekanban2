<?php

namespace App\Services;

use App\Models\MasterConveyor;
use App\Services\Listing\SirepApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sinkronisasi kapasitas conveyor dari API SIREP ke master lokal.
 *
 * Yang ditulis HANYA normal_capacity (`capacity`) dan `overtime_capacity`. Nama, status
 * aktif, dan daftar conveyor milik e-Kanban dan tidak pernah diubah dari sini:
 *
 *   conveyor baru di SIREP     ditampilkan; ditambahkan lewat add() bila dipilih
 *   conveyor tidak ada di SIREP ditampilkan; kapasitas lamanya tetap dipakai
 *
 * Nilai SIREP yang kosong, 0, atau bukan angka tidak pernah menimpa nilai lama. Aturan
 * itu berlaku per kolom: lembur yang kosong tidak menghalangi kapasitas normal.
 *
 * Pencocokan HANYA memakai nama (keputusan 24-12-2026): nama SIREP yang tercatat
 * (`sirep_conveyor_code`), atau nama lokal bila kosong. `sirep_conveyor_id` tidak pernah
 * dipakai membandingkan: id yang bergeser di SIREP membuat conveyor menerima kapasitas
 * milik conveyor lain. Bila PPC mengganti nama, isi Nama di SIREP lewat form Edit.
 *
 * Kapasitas juga bisa diisi manual dari form Edit; `capacity_synced_at` lalu kosong. Karena
 * itu generate jadwal hanya memanggil sync(false): kapasitas berubah hanya bila diminta user.
 */
class SirepConveyorSyncService
{
    public function __construct(
        private SirepApiClient $client,
    ) {
    }

    /**
     * @param  bool  $apply  false = pratinjau saja, tidak ada yang ditulis
     * @param  array<int, int>|null  $ids  id conveyor yang dipilih. null = semua conveyor; saat
     *                                     diterapkan, kapasitas yang diisi manual tidak ditimpa.
     * @return array{
     *     success: bool, message: string, applied: bool,
     *     rows: array<int, array<string, mixed>>,
     *     diperbarui: int, baru: int, hilang: int, tanpa_kapasitas: int
     * }
     */
    public function sync(bool $apply = false, ?array $ids = null): array
    {
        try {
            $apiConveyors = $this->client->fetchConveyors();
        } catch (\Throwable $e) {
            Log::error('Sinkronisasi conveyor SIREP gagal', ['error' => $e->getMessage()]);

            return ['koneksi' => $e instanceof ConnectionException]
                + $this->gagal('Tidak dapat mengambil daftar conveyor dari SIREP: ' . $e->getMessage());
        }

        $api = [];

        foreach ($apiConveyors as $item) {
            $kunci = self::samakan($item['name'] ?? '');

            if ($kunci === '') {
                continue;
            }

            // Nama ganda di SIREP: yang pertama dipakai, supaya kapasitasnya tidak berganti-ganti.
            if (isset($api[$kunci])) {
                Log::warning('Nama conveyor ganda di SIREP', ['nama' => $kunci, 'sirep_id' => $item['id'] ?? null]);

                continue;
            }

            $api[$kunci] = $item;
        }

        if ($api === []) {
            return $this->gagal('API SIREP tidak mengembalikan satu conveyor pun. Kapasitas lama tetap dipakai.');
        }

        // Dibatasi area pengguna: yang tampil dan bisa diubah sama dengan isi tabelnya.
        $master = MasterConveyor::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('conveyor')
            ->get();

        $rows = [];
        $jumlah = ['berubah' => 0, 'hilang' => 0, 'kosong' => 0];
        $tulis = [];

        foreach ($master as $conveyor) {
            $baris = self::bandingkan($conveyor, $api[self::samakan($conveyor->sirepName())] ?? null);

            // Conveyor nonaktif yang tidak ada di SIREP memang sudah tidak dipakai.
            if ($baris['state'] === 'hilang' && !$conveyor->is_active && $ids === null) {
                continue;
            }

            if ($apply && $baris['state'] === 'berubah') {
                if ($ids === null && $baris['manual']) {
                    $baris['status'] .= '; tidak ditimpa';
                } else {
                    $baris['diterapkan'] = true;
                    $tulis[] = [$conveyor, $baris];
                }
            }

            if (isset($jumlah[$baris['state']])) {
                $jumlah[$baris['state']]++;
            }

            $rows[] = $baris;
        }

        // ── Ada di SIREP, belum di e-Kanban: hanya ditampilkan ────────────────
        $baru = 0;

        if ($ids === null) {
            $dikenal = $this->semua()->get()
                ->mapWithKeys(fn (MasterConveyor $c) => [self::samakan($c->sirepName()) => true])
                ->all();

            foreach (array_diff_key($api, $dikenal) as $item) {
                $baru++;
                $rows[] = self::barisBaru($item);
            }
        }

        $urutan = array_flip(['berubah', 'baru', 'hilang', 'kosong', 'sama']);
        usort($rows, fn ($a, $b) => $urutan[$a['state']] <=> $urutan[$b['state']]);

        if ($tulis) {
            DB::transaction(function () use ($tulis) {
                foreach ($tulis as [$conveyor, $baris]) {
                    $conveyor->capacity           = $baris['normal_baru'];
                    $conveyor->overtime_capacity  = $baris['overtime_baru'];
                    $conveyor->capacity_synced_at = now();
                    $conveyor->updated_by         = Auth::id() ?? $conveyor->updated_by;
                    $conveyor->save();
                }
            });

            Log::info('Kapasitas conveyor disinkronkan dari SIREP', [
                'perubahan' => array_map(fn ($t) => $t[1]['conveyor'] . ': ' . $t[1]['status'], $tulis),
                'oleh'      => Auth::id(),
            ]);
        }

        $diperbarui = $apply ? count($tulis) : $jumlah['berubah'];

        return [
            'success'         => true,
            'message'         => $this->pesan($apply, $diperbarui, $baru, $jumlah['hilang'], $jumlah['kosong']),
            'applied'         => $apply,
            'rows'            => $rows,
            'diperbarui'      => $diperbarui,
            'baru'            => $baru,
            'hilang'          => $jumlah['hilang'],
            'tanpa_kapasitas' => $jumlah['kosong'],
        ];
    }

    /**
     * Bandingkan kapasitas satu conveyor dengan data SIREP-nya, tanpa menulis apa pun.
     *
     * @param  array<string, mixed>|null  $item  conveyor SIREP; null = tidak ada di SIREP
     * @return array<string, mixed>
     */
    public static function bandingkan(MasterConveyor $conveyor, ?array $item): array
    {
        $normal       = self::angka($item['normal_capacity'] ?? null);
        $overtime     = self::angka($item['overtime_capacity'] ?? null);
        $normalLama   = $conveyor->capacity !== null ? (int) $conveyor->capacity : null;
        $overtimeLama = $conveyor->overtime_capacity !== null ? (int) $conveyor->overtime_capacity : null;
        $normalBaru   = $normal ?? $normalLama;
        $overtimeBaru = $overtime ?? $overtimeLama;
        $manual       = $normalLama !== null && $conveyor->capacity_synced_at === null;

        $catatan = [];

        if ($normalBaru !== $normalLama) {
            $catatan[] = 'normal ' . ($normalLama ?? 'kosong') . ' → ' . $normalBaru;
        }

        if ($overtimeBaru !== $overtimeLama) {
            $catatan[] = 'lembur ' . ($overtimeLama ?? 'kosong') . ' → ' . $overtimeBaru;
        }

        if ($catatan) {
            $state = 'berubah';
        } elseif ($item === null) {
            $state = 'hilang';
        } elseif ($normal === null && $overtime === null) {
            $state = 'kosong';
        } else {
            $state = 'sama';
        }

        if ($state === 'hilang' || $state === 'kosong') {
            $catatan[] = 'data lama tetap dipakai';
        } elseif ($normal === null) {
            $catatan[] = 'normal kosong di SIREP, data lama dipakai';
        } elseif ($overtime === null) {
            $catatan[] = 'lembur kosong di SIREP, data lama dipakai';
        }

        if ($normalBaru !== null && $overtimeBaru !== null && $overtimeBaru < $normalBaru) {
            $catatan[] = 'perhatikan: lembur lebih kecil dari normal';
        }

        if ($manual) {
            $catatan[] = 'diisi manual di e-Kanban';
        }

        if (!$conveyor->is_active) {
            $catatan[] = 'nonaktif di e-Kanban';
        }

        return [
            'id'                => $conveyor->id,
            'conveyor'          => $conveyor->conveyor,
            'sirep_name'        => $item !== null ? trim((string) $item['name']) : null,
            'normal_capacity'   => $normal,
            'overtime_capacity' => $overtime,
            'capacity_lama'     => $normalLama,
            'overtime_lama'     => $overtimeLama,
            'normal_baru'       => $normalBaru,
            'overtime_baru'     => $overtimeBaru,
            'manual'            => $manual,
            'diterapkan'        => false,
            'status'            => $catatan ? implode('; ', $catatan) : 'sama',
            'state'             => $state,
        ];
    }

    /**
     * Tambahkan satu conveyor SIREP ke master. Nama lokal awalnya sama dengan nama
     * SIREP dan dapat diubah sesudahnya dari form Edit.
     *
     * @return array{success: bool, message: string, conveyor?: MasterConveyor}
     */
    public function add(string $namaSirep): array
    {
        try {
            $apiConveyors = $this->client->fetchConveyors();
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Tidak dapat mengambil daftar conveyor dari SIREP: ' . $e->getMessage()];
        }

        $item = collect($apiConveyors)->first(fn ($c) => self::samakan($c['name'] ?? '') === self::samakan($namaSirep));

        if (!$item) {
            return ['success' => false, 'message' => 'Conveyor tersebut tidak ada di SIREP.'];
        }

        $nama    = trim((string) ($item['name'] ?? ''));
        $sirepId = isset($item['id']) ? (int) $item['id'] : null;

        if ($nama === '') {
            return ['success' => false, 'message' => 'Conveyor SIREP tersebut tidak bernama.'];
        }

        return DB::transaction(function () use ($item, $nama, $sirepId) {
            $ada = self::cocokkan($this->semua()->orderBy('id')->get(), $nama);

            if ($ada) {
                return ['success' => false, 'message' => "Conveyor SIREP {$nama} sudah ada di master sebagai {$ada->conveyor}."];
            }

            if ($this->semua()->whereRaw('TRIM(conveyor) = ?', [$nama])->exists()) {
                return [
                    'success' => false,
                    'message' => "Nama {$nama} sudah dipakai conveyor lain di e-Kanban. Ganti dulu nama conveyor itu, lalu tambahkan lagi.",
                ];
            }

            $normal   = self::angka($item['normal_capacity'] ?? null);
            $overtime = self::angka($item['overtime_capacity'] ?? null);

            $baru = new MasterConveyor();
            $baru->conveyor            = $nama;
            $baru->sirep_conveyor_id   = $sirepId;
            $baru->sirep_conveyor_code = $nama;
            $baru->is_active           = true;
            $baru->deactivated_at      = null;
            $baru->capacity            = $normal;
            $baru->overtime_capacity   = $overtime;
            $baru->capacity_synced_at  = $normal !== null ? now() : null;
            $baru->created_by          = Auth::id();
            $baru->save();

            Log::info('Conveyor SIREP ditambahkan ke master', ['conveyor' => $nama, 'sirep_id' => $sirepId, 'oleh' => Auth::id()]);

            return ['success' => true, 'message' => "Conveyor {$nama} ditambahkan.", 'conveyor' => $baru];
        });
    }

    /**
     * Cocokkan satu conveyor API ke master lewat namanya (MasterConveyor::sirepName). Conveyor
     * nonaktif ikut dicari agar yang muncul kembali di API tidak dianggap baru. Bila beberapa
     * conveyor memakai nama SIREP yang sama: yang aktif, lalu yang nama lokalnya sama, lalu yang terlama.
     *
     * @param  iterable<MasterConveyor>  $master  urut id
     */
    public static function cocokkan(iterable $master, string $nama): ?MasterConveyor
    {
        $cari = self::samakan($nama);

        return collect($master)
            ->filter(fn (MasterConveyor $c) => $cari !== '' && self::samakan($c->sirepName()) === $cari)
            ->sortByDesc(fn (MasterConveyor $c) => ($c->is_active ? 2 : 0) + (self::samakan($c->conveyor) === $cari ? 1 : 0))
            ->first();
    }

    /** Huruf besar/kecil dan spasi di tepi tidak membedakan conveyor. */
    private static function samakan(?string $nama): string
    {
        return mb_strtoupper(trim((string) $nama));
    }

    /** Kapasitas SIREP yang layak dipakai; kosong, 0, negatif, atau bukan angka = tidak ada. */
    private static function angka(mixed $nilai): ?int
    {
        return is_numeric($nilai) && (int) $nilai > 0 ? (int) $nilai : null;
    }

    /**
     * Semua conveyor tanpa pembatasan area pengguna. Tanpa ini conveyor area lain
     * tampak "baru" di SIREP bagi user satu area.
     */
    private function semua()
    {
        return MasterConveyor::withoutGlobalScope('restrictedByArea');
    }

    /** @param  array<string, mixed>  $item  conveyor SIREP yang belum ada di e-Kanban */
    private static function barisBaru(array $item): array
    {
        return [
            'id'                => null,
            'conveyor'          => null,
            'sirep_name'        => trim((string) $item['name']),
            'normal_capacity'   => self::angka($item['normal_capacity'] ?? null),
            'overtime_capacity' => self::angka($item['overtime_capacity'] ?? null),
            'capacity_lama'     => null,
            'overtime_lama'     => null,
            'normal_baru'       => null,
            'overtime_baru'     => null,
            'manual'            => false,
            'diterapkan'        => false,
            'status'            => 'belum ada di e-Kanban',
            'state'             => 'baru',
        ];
    }

    private function pesan(bool $apply, int $ubah, int $baru, int $hilang, int $kosong): string
    {
        $p = $apply
            ? "Kapasitas {$ubah} conveyor diperbarui dari SIREP. Jadwal yang sudah dibuat tidak ikut berubah."
            : ($ubah > 0 ? "Kapasitas {$ubah} conveyor berbeda dengan SIREP." : 'Tidak ada kapasitas yang perlu diperbarui.');

        if ($hilang > 0) {
            $p .= " {$hilang} conveyor tidak ada di SIREP, data lama tetap dipakai.";
        }

        if ($kosong > 0) {
            $p .= " {$kosong} conveyor kapasitasnya kosong atau 0 di SIREP, data lama tetap dipakai.";
        }

        if ($baru > 0) {
            $p .= " {$baru} conveyor SIREP belum ada di e-Kanban.";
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
        ];
    }
}
