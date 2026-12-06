<?php

namespace App\Domain\Exam\Services;

use App\Domain\Attendance\Contracts\PemindahKeSusulan;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Ujian susulan: gelombang pengganti pada ujian yang sama - PRD §9.3, plate 16.
 *
 * =====================================================================
 * Sesi baru, bukan ujian baru - dan seluruh mesin sesi ikut gratis
 * =====================================================================
 * Susulan adalah sesi KEDUA (atau ketiga) pada `exam_id` yang sama, bertanda
 * `jenis = susulan`. Nilai, analisis butir, laporan, dan publikasi semuanya
 * berkunci pada `exam_id`, sehingga nilai susulan menyatu ke baris mapel yang
 * sama tanpa satu pun kode penggabungan. Token, pengawas, presensi, dan denah
 * juga sudah menempel pada SESI, sehingga portal pengawas bekerja apa adanya.
 *
 * =====================================================================
 * Siswa DIPINDAHKAN, bukan ditambahkan - dan itu aturan skema
 * =====================================================================
 * `exam_participants` punya `unique(school_id, exam_id, student_id)`: satu
 * siswa satu penempatan per ujian. Karena itu susulan tidak menambah baris
 * penempatan kedua; ia memindahkan `exam_session_id` baris yang sudah ada ke
 * sesi susulan. Presensinya di sesi utama direset lewat koreksi administratif
 * berlog (lihat `PemindahKeSusulan`), sehingga pengawas susulan menerima baris
 * `pending` yang bersih.
 *
 * =====================================================================
 * Sesi susulan dibuat SEBELUM sesi terakhir ditutup, dan itu menahan event
 * =====================================================================
 * `SesiService::tutup()` memindahkan event ke `Selesai` begitu `semuaTuntas()`
 * - tidak ada sesi Draft/Siap/Berjalan pada ujiannya. Sesi susulan yang lahir
 * sebagai `Draft` membuat `semuaTuntas()` bernilai false, sehingga event TETAP
 * `Berjalan` sampai susulannya tuntas. Itulah cara susulan "menahan" event
 * tanpa menyentuh graf `EventStatus` (yang tidak punya `Selesai -> Berjalan`).
 *
 * Karena itu `buatSesi()` MENOLAK bila eventnya sudah final (`selesai`,
 * `arsip`, `batal`): pada keadaan itu satu-satunya jalan keluar adalah membuka
 * kembali event lewat `Arsip -> Berjalan`, bukan menyelundupkan sesi yang akan
 * berjalan di bawah event yang sistemnya sendiri anggap selesai.
 */
class ExamSusulanService
{
    public function __construct(
        private readonly SesiService $sesi,
        private readonly PenempatanService $penempatan,
    ) {}

    /**
     * Buat sesi susulan pada satu ujian.
     *
     * @param  array<string, mixed>  $data  Tiga waktu + event_room_id, bentuk
     *                                      yang sama dengan `SesiService::buat()`.
     */
    public function buatSesi(Exam $ujian, array $data): ExamSession
    {
        $event = $ujian->event;

        if ($event !== null && in_array($event->status, [
            EventStatus::Completed,
            EventStatus::Archived,
            EventStatus::Cancelled,
        ], true)) {
            // Event final (Selesai/Arsip/Batal) tidak bisa menampung sesi baru
            // yang akan berjalan. Pesannya menyebut jalan keluarnya.
            throw new DomainException(
                "Event berstatus {$event->status->label()} dan tidak bisa menampung sesi susulan. ".
                'Buat sesi susulan sebelum sesi terakhir ditutup, atau buka kembali event lewat Arsip → Berjalan.',
            );
        }

        return $this->sesi->buat($ujian, [
            ...$data,
            'jenis' => 'susulan',
        ]);
    }

    /**
     * Kandidat peserta susulan untuk satu ujian - lihat `PemindahKeSusulan`.
     *
     * Diteruskan lewat kontrak supaya controller Exam tidak menyebut model
     * Attendance sama sekali.
     *
     * @return array<int, array{peserta_id: int, nis: ?string, nama: string, kelas: ?string, status: string, status_label: string}>
     */
    public function kandidat(Exam $ujian): array
    {
        return app(PemindahKeSusulan::class)->kandidat($ujian);
    }

    /**
     * Ringkasan peserta sesi utama per tingkat (`grade_level`) - lihat `PemindahKeSusulan`.
     *
     * @return array<int, array{tingkat: int, label: string, total: int, sudah_mengerjakan: int, belum_mengerjakan: int}>
     */
    public function ringkasanTingkat(Exam $ujian): array
    {
        return app(PemindahKeSusulan::class)->ringkasanTingkat($ujian);
    }

    /**
     * Reset pengerjaan & presensi seluruh peserta pada tingkat tertentu di sesi
     * utama, lalu pindahkan ke sesi susulan.
     *
     * @param  array<int, int>  $tingkatList
     * @return array{dipindah: int, direset: int}
     */
    public function resetDanPindahkanTingkat(
        Exam $ujian,
        ExamSession $tujuan,
        array $tingkatList,
        string $pelaku,
        string $alasan,
    ): array {
        if (! $tujuan->susulan() || (int) $tujuan->exam_id !== (int) $ujian->id) {
            throw new DomainException('Sesi tujuan bukan sesi susulan pada ujian ini.');
        }

        $alasan = trim($alasan);

        if ($alasan === '') {
            throw new DomainException('Alasan reset dan pemindahan wajib diisi.');
        }

        $tingkatBersih = array_values(array_unique(array_map('intval', $tingkatList)));

        if ($tingkatBersih === []) {
            throw new DomainException('Pilih minimal satu tingkat yang akan direset.');
        }

        $sesiUtamaIds = ExamSession::query()
            ->where('exam_id', $ujian->id)
            ->where('jenis', '!=', 'susulan')
            ->pluck('id');

        if ($sesiUtamaIds->isEmpty()) {
            return ['dipindah' => 0, 'direset' => 0];
        }

        $pemindah = app(PemindahKeSusulan::class);

        return DB::transaction(function () use ($ujian, $tujuan, $sesiUtamaIds, $tingkatBersih, $pelaku, $alasan, $pemindah) {
            $penempatan = ExamParticipant::query()
                ->where('exam_id', $ujian->id)
                ->whereIn('exam_session_id', $sesiUtamaIds)
                ->where('status', ExamParticipant::STATUS_TERDAFTAR)
                ->whereHas('pesertaEvent.kelas', fn ($q) => $q->whereIn('grade_level', $tingkatBersih))
                ->get();

            $dipindah = 0;
            $direset = 0;

            foreach ($penempatan as $p) {
                if ($pemindah->resetDanPindahkan($p, $tujuan, $pelaku, $alasan)) {
                    $direset++;
                }

                $p->forceFill([
                    'exam_session_id' => $tujuan->id,
                    'exam_session_room_id' => null,
                    'assigned_at' => null,
                ])->save();

                $dipindah++;
            }

            return ['dipindah' => $dipindah, 'direset' => $direset];
        });
    }

    /**
     * Tempatkan seluruh peserta di sesi susulan ke ruang-ruang sesi tersebut
     * secara berurutan per tingkat, kelas, dan nama (tidak diacak).
     *
     * @return array<int, int> Jumlah peserta per exam_session_room_id.
     */
    public function tempatkanPerKelas(Exam $ujian, ExamSession $sesi): array
    {
        if (! $sesi->susulan() || (int) $sesi->exam_id !== (int) $ujian->id) {
            throw new DomainException('Sesi tujuan bukan sesi susulan pada ujian ini.');
        }

        $peserta = ExamParticipant::query()
            ->where('exam_id', $ujian->id)
            ->where('exam_session_id', $sesi->id)
            ->where('status', ExamParticipant::STATUS_TERDAFTAR)
            ->with(['pesertaEvent.kelas:id,grade_level,name', 'student:id,name'])
            ->get();

        if ($peserta->isEmpty()) {
            throw new DomainException('Belum ada peserta pada sesi susulan ini.');
        }

        $antrean = $peserta->sort(function (ExamParticipant $a, ExamParticipant $b): int {
            return [
                (int) ($a->pesertaEvent?->kelas?->grade_level ?? 0),
                (string) ($a->pesertaEvent?->kelas?->name ?? ''),
                (string) ($a->student?->name ?? ''),
                $a->id,
            ] <=> [
                (int) ($b->pesertaEvent?->kelas?->grade_level ?? 0),
                (string) ($b->pesertaEvent?->kelas?->name ?? ''),
                (string) ($b->student?->name ?? ''),
                $b->id,
            ];
        })->values();

        $ruangan = $sesi->rooms()
            ->with('eventRoom.room:id,capacity')
            ->orderBy('id')
            ->get();

        $totalKapasitas = $ruangan->sum(fn ($r) => $r->kapasitasEfektif());

        if ($antrean->count() > $totalKapasitas) {
            throw new DomainException(
                "Kapasitas sesi {$sesi->label()} hanya {$totalKapasitas} kursi untuk {$antrean->count()} peserta.",
            );
        }

        // Usahakan satu kelas tidak terpecah antar ruang selama ruang yang
        // tersisa masih mencukupi tanpa meluap.
        $perKelas = $antrean->groupBy(fn (ExamParticipant $p) => (int) ($p->pesertaEvent?->class_id ?? 0))->values();
        $peta = [];
        $idxRuang = 0;
        $jumlahRuang = $ruangan->count();
        $sisaKursi = $jumlahRuang > 0 ? $ruangan[0]->kapasitasEfektif() : 0;
        $ruangSudahTerisi = false;
        $terpecah = false;

        foreach ($perKelas as $idxKelas => $anggota) {
            $butuh = $anggota->count();
            $sisaKelas = $perKelas->count() - $idxKelas;
            $sisaRuangSetelahIni = max(0, $jumlahRuang - ($idxRuang + 1));

            // Jika masih cukup ruang tersendiri untuk setiap kelas tersisa, beri kelas ini ruang baru.
            $bolehGabungDiRuangIni = ! $ruangSudahTerisi || $sisaRuangSetelahIni < $sisaKelas;

            if ($idxRuang < $jumlahRuang && $bolehGabungDiRuangIni && $butuh <= $sisaKursi) {
                $ruangId = $ruangan[$idxRuang]->id;
                foreach ($anggota as $p) {
                    $peta[$p->id] = $ruangId;
                }
                $sisaKursi -= $butuh;
                $ruangSudahTerisi = true;

                continue;
            }

            $idxRuang++;
            while ($idxRuang < $jumlahRuang && $ruangan[$idxRuang]->kapasitasEfektif() < $butuh) {
                $idxRuang++;
            }

            if ($idxRuang >= $jumlahRuang) {
                $terpecah = true;
                break;
            }

            $ruangId = $ruangan[$idxRuang]->id;
            foreach ($anggota as $p) {
                $peta[$p->id] = $ruangId;
            }
            $sisaKursi = $ruangan[$idxRuang]->kapasitasEfektif() - $butuh;
            $ruangSudahTerisi = true;
        }

        if ($terpecah) {
            return $this->penempatan->sebarBerurutan($ujian, $sesi, $antrean);
        }

        return $this->penempatan->sebarKeRuang($ujian, $sesi, $peta);
    }

    /**
     * Pindahkan peserta ke sesi susulan.
     *
     * @param  array<int, int>  $pesertaIds  Id `exam_participants`.
     * @return int Jumlah peserta yang benar-benar dipindahkan.
     */
    public function pindahkan(Exam $ujian, ExamSession $tujuan, array $pesertaIds, string $alasan): int
    {
        if (! $tujuan->susulan() || (int) $tujuan->exam_id !== (int) $ujian->id) {
            throw new DomainException('Sesi tujuan bukan sesi susulan pada ujian ini.');
        }

        $alasan = trim($alasan);

        if ($alasan === '') {
            throw new DomainException('Alasan pemindahan ke sesi susulan wajib diisi.');
        }

        $pemindah = app(PemindahKeSusulan::class);

        return DB::transaction(function () use ($ujian, $tujuan, $pesertaIds, $alasan, $pemindah) {
            $penempatan = ExamParticipant::query()
                ->where('exam_id', $ujian->id)
                ->whereIn('id', $pesertaIds)
                ->get();

            $dipindah = 0;

            foreach ($penempatan as $p) {
                // Sudah di sesi susulan ini: lewati diam-diam (idempoten).
                if ((int) $p->exam_session_id === (int) $tujuan->id) {
                    continue;
                }

                // Reset presensi DULU: `pindahkan()` menolak peserta yang sudah
                // punya attempt, dan penolakan itu harus terjadi sebelum
                // `exam_session_id` berubah - supaya tidak ada baris yang
                // setengah dipindah saat satu peserta ditolak.
                $pemindah->pindahkan($p, $tujuan, $alasan);

                $p->forceFill([
                    'exam_session_id' => $tujuan->id,
                    'exam_session_room_id' => null,
                    'assigned_at' => null,
                ])->save();

                $dipindah++;
            }

            return $dipindah;
        });
    }
}
