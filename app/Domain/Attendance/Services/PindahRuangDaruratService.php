<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Services\NotifikasiEventService;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Services\PetaKursiEvent;
use App\Domain\Facility\Models\Room;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Pindah ruang darurat untuk SATU sesi berjalan (tidak mengubah penempatan sesi lain)
 * serta pemetaan slot PC kios lab pada ruang ber-PC.
 */
final class PindahRuangDaruratService
{
    public const MODE_HP = 'hp';

    public const MODE_PC = 'pc';

    public function __construct(private readonly PetaKursiEvent $peta) {}

    /**
     * Daftar ruang lain pada sesi yang sama yang bisa menjadi tujuan pindah darurat,
     * lengkap dengan nomor PC yang masih kosong.
     *
     * @return array<int, array{
     *     id: int,
     *     kode: string,
     *     nama: ?string,
     *     kapasitas: int,
     *     terisi: int,
     *     pc: int,
     *     pc_tersedia: array<int, int>
     * }>
     */
    public function tujuanTersedia(ExamSessionRoom $ruangAsal): array
    {
        $ruangLain = ExamSessionRoom::query()
            ->with(['eventRoom.room:id,code,name,capacity,device_count'])
            ->where('exam_session_id', $ruangAsal->exam_session_id)
            ->where('id', '!=', $ruangAsal->id)
            ->orderBy('id')
            ->get();

        $hasil = [];

        foreach ($ruangLain as $tujuan) {
            $master = $tujuan->eventRoom?->room;
            $kapasitas = (int) ($tujuan->eventRoom?->kapasitasEfektif() ?? $master?->capacity ?? 0);
            $jumlahPc = (int) ($tujuan->eventRoom?->kursiBerPerangkat() ?? $master?->device_count ?? 0);

            $penghuni = ExamParticipant::query()
                ->where('exam_session_room_id', $tujuan->id)
                ->get(['id', 'student_id', 'emergency_device_mode', 'emergency_seat_number']);

            $terpakai = $this->pcTerpakai($tujuan, $penghuni);
            $pcTersedia = [];

            for ($n = 1; $n <= $jumlahPc; $n++) {
                if (! isset($terpakai[$n])) {
                    $pcTersedia[] = $n;
                }
            }

            $hasil[] = [
                'id' => (int) $tujuan->id,
                'kode' => $master?->code ?? "R-{$tujuan->id}",
                'nama' => $master?->name,
                'kapasitas' => $kapasitas,
                'terisi' => $penghuni->count(),
                'pc' => $jumlahPc,
                'pc_tersedia' => $pcTersedia,
            ];
        }

        return $hasil;
    }

    /**
     * Pindahkan satu peserta ke ruang lain HANYA pada sesi ini.
     */
    public function pindahkan(
        ExamParticipant $peserta,
        ExamSessionRoom $ruangAsal,
        ExamSessionRoom $ruangTujuan,
        string $mode,
        ?int $nomorPc,
        string $alasan,
    ): void {
        if ((int) $peserta->exam_session_room_id !== (int) $ruangAsal->id) {
            throw new DomainException('Peserta ini tidak berada di ruang asal tersebut.');
        }

        if ((int) $ruangTujuan->exam_session_id !== (int) $ruangAsal->exam_session_id) {
            throw new DomainException('Ruang tujuan harus berada pada sesi ujian yang sama.');
        }

        if ((int) $ruangTujuan->id === (int) $ruangAsal->id) {
            throw new DomainException('Ruang tujuan harus berbeda dari ruang saat ini.');
        }

        if (! in_array($mode, [self::MODE_HP, self::MODE_PC], true)) {
            throw new DomainException('Pilihan perangkat tidak valid.');
        }

        $alasanBersih = trim($alasan);

        if ($alasanBersih === '') {
            throw new DomainException('Alasan pindah ruang wajib diisi.');
        }

        $ruangTujuan->loadMissing('eventRoom.room:id,code,name,capacity,device_count');

        $jumlahPc = (int) ($ruangTujuan->eventRoom?->kursiBerPerangkat() ?? $ruangTujuan->eventRoom?->room?->device_count ?? 0);

        if ($mode === self::MODE_PC) {
            if ($jumlahPc <= 0) {
                throw new DomainException('Ruang tujuan tidak memiliki PC lab.');
            }

            if ($nomorPc === null || $nomorPc < 1 || $nomorPc > $jumlahPc) {
                throw new DomainException("Nomor PC harus antara 1 sampai {$jumlahPc}.");
            }
        }

        DB::transaction(function () use ($peserta, $ruangAsal, $ruangTujuan, $mode, $nomorPc, $alasanBersih): void {
            if ($mode === self::MODE_PC && $nomorPc !== null) {
                $penghuni = ExamParticipant::query()
                    ->where('exam_session_room_id', $ruangTujuan->id)
                    ->where('id', '!=', $peserta->id)
                    ->lockForUpdate()
                    ->get(['id', 'student_id', 'emergency_device_mode', 'emergency_seat_number']);

                $terpakai = $this->pcTerpakai($ruangTujuan, $penghuni);

                if (isset($terpakai[$nomorPc])) {
                    throw new DomainException("PC {$nomorPc} di ruang tujuan sudah dipakai peserta lain.");
                }
            }

            $peserta->forceFill([
                'exam_session_room_id' => $ruangTujuan->id,
                'emergency_device_mode' => $mode,
                'emergency_seat_number' => $mode === self::MODE_PC ? $nomorPc : null,
                'emergency_origin_room_id' => $peserta->emergency_origin_room_id ?? $ruangAsal->id,
                'emergency_reason' => mb_substr($alasanBersih, 0, 255),
                'emergency_moved_at' => now(),
            ])->save();
        });

        PetaKursiEvent::lupakanCacheRuang((int) $ruangAsal->event_room_id);
        PetaKursiEvent::lupakanCacheRuang((int) $ruangTujuan->event_room_id);

        $this->catatNotifikasiPindah($peserta, $ruangAsal, $ruangTujuan, $mode, $nomorPc, $alasanBersih);
    }

    private function catatNotifikasiPindah(
        ExamParticipant $peserta,
        ExamSessionRoom $ruangAsal,
        ExamSessionRoom $ruangTujuan,
        string $mode,
        ?int $nomorPc,
        string $alasan,
    ): void {
        $peserta->loadMissing('student:id,name', 'session.exam:id,event_id');
        $ruangAsal->loadMissing('eventRoom.room:id,code');

        $eventId = $peserta->session?->exam?->event_id;
        if ($eventId === null) {
            return;
        }

        $nama = $peserta->student?->name ?? 'Peserta';
        $kodeAsal = $ruangAsal->eventRoom?->room?->code ?? "R-{$ruangAsal->id}";
        $kodeTujuan = $ruangTujuan->eventRoom?->room?->code ?? "R-{$ruangTujuan->id}";
        $perangkat = $mode === self::MODE_PC ? "PC {$nomorPc}" : 'HP';

        app(NotifikasiEventService::class)->catat([
            'school_id' => (int) $peserta->school_id,
            'event_id' => (int) $eventId,
            'exam_session_id' => $ruangTujuan->exam_session_id,
            'exam_session_room_id' => $ruangTujuan->id,
            'jenis' => EventNotification::JENIS_TINDAKAN_PESERTA,
            'tingkat' => EventNotification::TINGKAT_WARN,
            'judul' => 'Pindah ruang darurat',
            'pesan' => "{$nama} dipindah {$kodeAsal} → {$kodeTujuan} ({$perangkat}): {$alasan}",
            'konteks_label' => "PINDAH · {$kodeTujuan}",
            'tautan' => "/admin/events/{$eventId}/monitoring/ruang/{$ruangTujuan->id}",
        ]);
    }

    /**
     * Pemetaan slot PC (PC 1..N) pada satu ruang master untuk halaman manajemen kios /admin/ruang/{ruang}.
     *
     * @return array{
     *     sesi_pilihan: array<int, array{id: int, label: string, ujian: string, jam: ?string, berjalan: bool}>,
     *     sesi_terpilih: ?array{id: int, event_id: int, label: string, ujian: string, jam: ?string, berjalan: bool},
     *     slot: array<int, array{
     *         nomor: int,
     *         kios_url: ?string,
     *         peserta: ?array{
     *             peserta_id: int,
     *             nama: string,
     *             nis: ?string,
     *             kelas: ?string,
     *             status_presensi: string,
     *             status_presensi_label: string,
     *             status_presensi_nada: string,
     *             status_pengerjaan: string,
     *             status_pengerjaan_nada: string,
     *             darurat: bool,
     *             alasan_darurat: ?string
     *         }
     *     }>,
     *     peserta_hp: array<int, array{
     *         peserta_id: int,
     *         nama: string,
     *         nis: ?string,
     *         kelas: ?string,
     *         darurat: bool,
     *         alasan_darurat: ?string
     *     }>
     * }
     */
    public function petaKiosRuang(Room $ruang, ?int $sesiRuangId = null, ?string $slugAktif = null): array
    {
        $sesiRuang = ExamSessionRoom::query()
            ->with([
                'eventRoom.room:id,code,name,capacity,device_count',
                'session.exam:id,event_id,title,subject_id',
                'session.exam.subject:id,name',
            ])
            ->whereHas('eventRoom', fn ($q) => $q->where('room_id', $ruang->id))
            ->whereHas('session')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $pilihan = $sesiRuang->map(function (ExamSessionRoom $sr): array {
            $s = $sr->session;
            $berjalan = $s !== null && now()->between($s->access_opens_at, $s->hard_end_at);

            return [
                'id' => (int) $sr->id,
                'label' => $s?->label() ?? 'Sesi',
                'ujian' => $s?->exam?->subject?->name ?? $s?->exam?->title ?? 'Ujian',
                'jam' => $s === null ? null : $s->access_opens_at->format('d/m H:i').'–'.$s->hard_end_at->format('H:i'),
                'berjalan' => $berjalan,
            ];
        })->values()->all();

        $terpilih = null;

        if ($sesiRuangId !== null) {
            $terpilih = $sesiRuang->firstWhere('id', $sesiRuangId);
        }

        if ($terpilih === null) {
            $terpilih = $sesiRuang->first(
                fn (ExamSessionRoom $sr) => $sr->session !== null
                    && now()->between($sr->session->access_opens_at, $sr->session->hard_end_at),
            ) ?? $sesiRuang->first();
        }

        $jumlahPc = (int) $ruang->device_count;
        $slot = [];
        $pesertaHp = [];

        if ($terpilih === null) {
            for ($n = 1; $n <= $jumlahPc; $n++) {
                $slot[] = [
                    'nomor' => $n,
                    'kios_url' => $slugAktif ? url("/lab/{$slugAktif}/{$n}") : null,
                    'peserta' => null,
                ];
            }

            return [
                'sesi_pilihan' => $pilihan,
                'sesi_terpilih' => null,
                'slot' => $slot,
                'peserta_hp' => [],
                'kandidat_pc' => [],
            ];
        }

        $pesertaList = ExamParticipant::query()
            ->with([
                'student:id,name',
                'student.studentProfile:id,user_id,nis',
                'pesertaEvent.kelas:id,name',
            ])
            ->where('exam_session_room_id', $terpilih->id)
            ->orderBy('id')
            ->get();

        $idPeserta = $pesertaList->pluck('id');

        $presensi = AttendanceRecord::query()
            ->whereIn('exam_participant_id', $idPeserta)
            ->get()
            ->keyBy('exam_participant_id');

        $attempts = ExamAttempt::query()
            ->whereIn('exam_participant_id', $idPeserta)
            ->orderByDesc('attempt_number')
            ->get()
            ->unique('exam_participant_id')
            ->keyBy('exam_participant_id');

        $kursiPeta = $this->peta->kursi((int) $terpilih->event_room_id);
        $perPc = [];

        foreach ($pesertaList as $p) {
            if ($p->emergency_device_mode === self::MODE_HP) {
                $pesertaHp[] = [
                    'peserta_id' => (int) $p->id,
                    'nama' => $p->student?->name ?? 'Peserta',
                    'nis' => $p->student?->studentProfile?->nis,
                    'kelas' => $p->pesertaEvent?->kelas?->name,
                    'darurat' => $p->emergency_moved_at !== null,
                    'alasan_darurat' => $p->emergency_reason,
                ];

                continue;
            }

            $nomor = $p->emergency_seat_number ?? ($kursiPeta[(int) $p->student_id] ?? null);

            if ($nomor === null || $nomor < 1 || $nomor > $jumlahPc) {
                continue;
            }

            $rec = $presensi->get($p->id);
            $att = $attempts->get($p->id);

            $perPc[$nomor] = [
                'peserta_id' => (int) $p->id,
                'nama' => $p->student?->name ?? 'Peserta',
                'nis' => $p->student?->studentProfile?->nis,
                'kelas' => $p->pesertaEvent?->kelas?->name,
                'status_presensi' => $rec?->attendance_status->value ?? 'pending',
                'status_presensi_label' => $rec?->attendance_status->pendek() ?? 'belum',
                'status_presensi_nada' => $rec?->attendance_status->nada() ?? 'mute',
                'status_pengerjaan' => $att?->labelStatus() ?? 'Belum mulai',
                'status_pengerjaan_nada' => $att?->nadaStatus() ?? 'mute',
                'darurat' => $p->emergency_moved_at !== null,
                'bisa_reset' => $p->emergency_moved_at !== null || $p->emergency_seat_number !== null,
                'alasan_darurat' => $p->emergency_reason,
            ];
        }

        for ($n = 1; $n <= $jumlahPc; $n++) {
            $slot[] = [
                'nomor' => $n,
                'kios_url' => $slugAktif ? url("/lab/{$slugAktif}/{$n}") : null,
                'peserta' => $perPc[$n] ?? null,
            ];
        }

        $s = $terpilih->session;

        $kandidatPc = ExamParticipant::query()
            ->with([
                'student:id,name',
                'student.studentProfile:id,user_id,nis',
                'pesertaEvent.kelas:id,name',
                'room.eventRoom.room:id,code,name',
            ])
            ->where('exam_session_id', $terpilih->exam_session_id)
            ->where('exam_session_room_id', '!=', $terpilih->id)
            ->whereHas('pesertaEvent', fn ($q) => $q->where('butuh_perangkat', true))
            ->orderBy('id')
            ->get()
            ->map(fn (ExamParticipant $p): array => [
                'peserta_id' => (int) $p->id,
                'nama' => $p->student?->name ?? 'Peserta',
                'nis' => $p->student?->studentProfile?->nis,
                'kelas' => $p->pesertaEvent?->kelas?->name,
                'ruang_asal' => $p->room?->eventRoom?->room?->code ?? '—',
            ])
            ->values()
            ->all();

        return [
            'sesi_pilihan' => $pilihan,
            'sesi_terpilih' => [
                'id' => (int) $terpilih->id,
                'event_id' => (int) ($s?->exam?->event_id ?? 0),
                'label' => $s?->label() ?? 'Sesi',
                'ujian' => $s?->exam?->subject?->name ?? $s?->exam?->title ?? 'Ujian',
                'jam' => $s === null ? null : $s->access_opens_at->format('d/m H:i').'–'.$s->hard_end_at->format('H:i'),
                'berjalan' => $s !== null && now()->between($s->access_opens_at, $s->hard_end_at),
            ],
            'slot' => $slot,
            'peserta_hp' => $pesertaHp,
            'kandidat_pc' => $kandidatPc,
        ];
    }

    /**
     * Tempatkan satu atau semua siswa bertanda `butuh_perangkat` pada sesi yang sama ke PC kosong di ruang ini
     * tanpa mengocok ulang penempatan siswa lain.
     */
    public function tempatkanButuhPerangkat(
        ExamSessionRoom $ruangTujuan,
        ?int $pesertaId = null,
        ?int $nomorPc = null,
    ): int {
        $ruangTujuan->loadMissing('eventRoom.room:id,capacity,device_count');
        $jumlahPc = (int) ($ruangTujuan->eventRoom?->kursiBerPerangkat() ?? $ruangTujuan->eventRoom?->room?->device_count ?? 0);

        if ($jumlahPc <= 0) {
            throw new DomainException('Ruang ini tidak memiliki unit PC.');
        }

        if ($pesertaId !== null) {
            $peserta = ExamParticipant::query()
                ->with('room')
                ->where('id', $pesertaId)
                ->where('exam_session_id', $ruangTujuan->exam_session_id)
                ->first();

            if ($peserta === null || $peserta->room === null) {
                throw new DomainException('Peserta tidak ditemukan pada sesi ujian ini.');
            }

            if ((int) $peserta->exam_session_room_id === (int) $ruangTujuan->id) {
                throw new DomainException('Peserta sudah berada di ruang ini.');
            }

            if ($nomorPc === null) {
                $penghuni = ExamParticipant::query()
                    ->where('exam_session_room_id', $ruangTujuan->id)
                    ->get(['id', 'student_id', 'emergency_device_mode', 'emergency_seat_number']);
                $terpakai = $this->pcTerpakai($ruangTujuan, $penghuni);

                for ($n = 1; $n <= $jumlahPc; $n++) {
                    if (! isset($terpakai[$n])) {
                        $nomorPc = $n;
                        break;
                    }
                }
            }

            if ($nomorPc === null) {
                throw new DomainException('Semua unit PC di ruang ini sudah terisi.');
            }

            $this->pindahkan($peserta, $peserta->room, $ruangTujuan, self::MODE_PC, $nomorPc, 'Siswa butuh perangkat');

            return 1;
        }

        return DB::transaction(function () use ($ruangTujuan, $jumlahPc): int {
            $penghuni = ExamParticipant::query()
                ->where('exam_session_room_id', $ruangTujuan->id)
                ->lockForUpdate()
                ->get(['id', 'student_id', 'emergency_device_mode', 'emergency_seat_number']);

            $terpakai = $this->pcTerpakai($ruangTujuan, $penghuni);
            $pcKosong = [];

            for ($n = 1; $n <= $jumlahPc; $n++) {
                if (! isset($terpakai[$n])) {
                    $pcKosong[] = $n;
                }
            }

            if ($pcKosong === []) {
                throw new DomainException('Semua unit PC di ruang ini sudah terisi.');
            }

            $kandidat = ExamParticipant::query()
                ->where('exam_session_id', $ruangTujuan->exam_session_id)
                ->where('exam_session_room_id', '!=', $ruangTujuan->id)
                ->whereHas('pesertaEvent', fn ($q) => $q->where('butuh_perangkat', true))
                ->orderBy('id')
                ->limit(count($pcKosong))
                ->lockForUpdate()
                ->get();

            $jumlah = 0;

            foreach ($kandidat as $i => $p) {
                $pc = $pcKosong[$i] ?? null;

                if ($pc === null) {
                    break;
                }

                $asalId = (int) $p->exam_session_room_id;

                $p->forceFill([
                    'exam_session_room_id' => $ruangTujuan->id,
                    'emergency_device_mode' => self::MODE_PC,
                    'emergency_seat_number' => $pc,
                    'emergency_origin_room_id' => $p->emergency_origin_room_id ?? $asalId,
                    'emergency_reason' => 'Siswa butuh perangkat',
                    'emergency_moved_at' => now(),
                ])->save();

                $jumlah++;
            }

            return $jumlah;
        });
    }

    /**
     * Reset penempatan PC (hapus nomor PC darurat dan kembalikan ke ruang asal bila ada).
     * Jika `$pesertaId` null, seluruh penempatan PC darurat pada ruang-sesi ini direset.
     */
    public function resetPenempatanPc(ExamSessionRoom $ruangLab, ?int $pesertaId = null): int
    {
        return DB::transaction(function () use ($ruangLab, $pesertaId): int {
            $query = ExamParticipant::query()
                ->where('exam_session_room_id', $ruangLab->id)
                ->where(function ($q): void {
                    $q->whereNotNull('emergency_moved_at')
                        ->orWhereNotNull('emergency_seat_number');
                })
                ->lockForUpdate();

            if ($pesertaId !== null) {
                $query->where('id', $pesertaId);
            }

            $daftar = $query->get();

            if ($daftar->isEmpty()) {
                return 0;
            }

            $ruangAsalSah = ExamSessionRoom::query()
                ->where('exam_session_id', $ruangLab->exam_session_id)
                ->whereIn(
                    'id',
                    $daftar->pluck('emergency_origin_room_id')->filter()->unique()->values()->all(),
                )
                ->pluck('id')
                ->flip();

            $jumlah = 0;

            foreach ($daftar as $p) {
                $asalId = $p->emergency_origin_room_id !== null
                    && $ruangAsalSah->has((int) $p->emergency_origin_room_id)
                    ? (int) $p->emergency_origin_room_id
                    : (int) $p->exam_session_room_id;

                $p->forceFill([
                    'exam_session_room_id' => $asalId,
                    'emergency_device_mode' => null,
                    'emergency_seat_number' => null,
                    'emergency_origin_room_id' => null,
                    'emergency_reason' => null,
                    'emergency_moved_at' => null,
                ])->save();

                $jumlah++;
            }

            return $jumlah;
        });
    }

    /**
     * Peta nomor PC yang sedang dipakai pada satu ruang-sesi.
     *
     * @param  iterable<int, ExamParticipant>  $penghuni
     * @return array<int, true>
     */
    private function pcTerpakai(ExamSessionRoom $ruang, iterable $penghuni): array
    {
        $kursiPeta = $this->peta->kursi((int) $ruang->event_room_id);
        $terpakai = [];

        foreach ($penghuni as $p) {
            if ($p->emergency_device_mode === self::MODE_HP) {
                continue;
            }

            $nomor = $p->emergency_seat_number ?? ($kursiPeta[(int) $p->student_id] ?? null);

            if ($nomor !== null && $nomor > 0) {
                $terpakai[$nomor] = true;
            }
        }

        return $terpakai;
    }
}
