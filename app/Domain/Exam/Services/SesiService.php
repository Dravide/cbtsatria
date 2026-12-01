<?php

namespace App\Domain\Exam\Services;

use App\Domain\Attendance\Contracts\PembersihRuangSesi;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Services\EventStatusService;
use App\Domain\Exam\Enums\JenisSesi;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengelolaan sesi ujian: validasi jendela waktu, pembukaan, dan penutupan.
 * Validasi jendela dilakukan di service agar berlaku juga untuk seeder dan impor; pembukaan sesi pertama memindahkan event ke Ongoing dalam transaksi yang sama.
 */
class SesiService
{
    public function __construct(
        private readonly EventStatusService $status,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function buat(Exam $ujian, array $data): ExamSession
    {
        $this->periksaJendela($data);

        return DB::transaction(function () use ($ujian, $data) {
            $sesi = ExamSession::create([
                'school_id' => $ujian->school_id,
                'exam_id' => $ujian->id,
                'session_number' => $data['session_number'] ?? $this->nomorBerikutnya($ujian),
                'jenis' => $data['jenis'] ?? JenisSesi::Utama->value,
                'access_opens_at' => $data['access_opens_at'],
                'access_closes_at' => $data['access_closes_at'],
                'hard_end_at' => $data['hard_end_at'],
                'duration_minutes' => isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null,
                'status' => StatusSesi::Draft,
            ]);

            $this->simpanRuang($sesi, $data['event_room_id'] ?? []);

            return $sesi;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function perbarui(ExamSession $sesi, array $data): ExamSession
    {
        // Gabungkan dengan nilai lama agar perubahan parsial tetap tervalidasi sebagai jendela utuh.
        $gabung = [
            'access_opens_at' => $data['access_opens_at'] ?? $sesi->access_opens_at,
            'access_closes_at' => $data['access_closes_at'] ?? $sesi->access_closes_at,
            'hard_end_at' => $data['hard_end_at'] ?? $sesi->hard_end_at,
        ];

        $this->periksaJendela($gabung);

        return DB::transaction(function () use ($sesi, $data, $gabung) {
            $sesi->fill([
                ...$gabung,
                'duration_minutes' => isset($data['duration_minutes'])
                    ? (int) $data['duration_minutes']
                    : $sesi->duration_minutes,
            ])->save();

            if (array_key_exists('event_room_id', $data)) {
                $this->simpanRuang($sesi, $data['event_room_id'] ?? []);
            }

            return $sesi;
        });
    }

    /**
     * Atur pembagian gelombang waktu per kelompok ruang di dalam SATU sesi utama.
     * Sesi induk tetap satu (menghindari penumpukan baris sesi di jadwal, peluncuran, token, dan pengawas);
     * hanya kolom gelombang & jendela waktu pada `exam_session_rooms` yang diisi, sementara
     * `exam_session_rooms.id`, plot pengawas, kursi peserta, dan presensi tetap 100% utuh.
     *
     * @param  array<string, mixed>  $data
     * @return array{sesi: ExamSession, jumlah_gelombang: int, total_ruang: int}
     */
    public function bagiGelombang(Exam $ujian, array $data): array
    {
        $this->periksaJendela($data);

        $jeda = (int) ($data['jeda_menit'] ?? 0);
        $ukuran = (int) ($data['ruang_per_gelombang'] ?? 0);

        if ($jeda < 1 || $ukuran < 1) {
            throw ValidationException::withMessages([
                'ruang_per_gelombang' => 'Jeda waktu dan jumlah ruang per gelombang minimal 1.',
            ]);
        }

        $utama = $ujian->sessions()
            ->where('jenis', '!=', JenisSesi::Susulan->value)
            ->orderBy('session_number')
            ->get();

        if ($utama->count() > 1) {
            throw new DomainException(
                'Ujian ini sudah memiliki lebih dari satu sesi utama. Satukan ke satu sesi utama bila ingin memakai gelombang ruang.',
            );
        }

        /** @var ExamSession|null $sesi */
        $sesi = $utama->first();

        if ($sesi !== null && ! in_array($sesi->status, [StatusSesi::Draft, StatusSesi::Siap], true)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan tidak bisa diatur gelombangnya.",
            );
        }

        $buka0 = Carbon::parse($data['access_opens_at']);
        $tutup0 = Carbon::parse($data['access_closes_at']);
        $akhir0 = Carbon::parse($data['hard_end_at']);
        $durasi = isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null;

        return DB::transaction(function () use ($ujian, $sesi, $jeda, $ukuran, $buka0, $tutup0, $akhir0, $durasi): array {
            if ($sesi === null) {
                $sesi = ExamSession::create([
                    'school_id' => $ujian->school_id,
                    'exam_id' => $ujian->id,
                    'session_number' => $this->nomorBerikutnya($ujian),
                    'jenis' => JenisSesi::Utama->value,
                    'access_opens_at' => $buka0,
                    'access_closes_at' => $tutup0,
                    'hard_end_at' => $akhir0,
                    'duration_minutes' => $durasi,
                    'status' => StatusSesi::Draft,
                ]);
            }

            if ($sesi->rooms()->doesntExist()) {
                $ruangAktif = EventRoom::query()
                    ->where('event_id', $ujian->event_id)
                    ->where('status', 'aktif')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all();

                foreach ($ruangAktif as $idEr) {
                    $sesi->rooms()->firstOrCreate([
                        'school_id' => $sesi->school_id,
                        'event_room_id' => $idEr,
                    ]);
                }
            }

            $daftarRuang = $sesi->rooms()
                ->with('eventRoom.room:id,code')
                ->get()
                ->sortBy(
                    fn (ExamSessionRoom $r) => $r->eventRoom?->room?->code ?? "R-{$r->event_room_id}",
                    SORT_NATURAL | SORT_FLAG_CASE,
                )
                ->values();

            $totalRuang = $daftarRuang->count();

            if ($totalRuang < 2 || $totalRuang <= $ukuran) {
                throw new DomainException(
                    "Jumlah ruang ({$totalRuang}) tidak cukup untuk dibagi dengan {$ukuran} ruang per gelombang (minimal 2 gelombang).",
                );
            }

            $chunks = $daftarRuang->chunk($ukuran)->values();
            $geserAkhir = ($chunks->count() - 1) * $jeda;

            $bukaSesi = $buka0->copy();
            $tutupSesi = $tutup0->copy()->addMinutes($geserAkhir);
            $akhirSesi = $akhir0->copy()->addMinutes($geserAkhir);

            // Rentang sesi induk mencakup awal gelombang 1 s.d. akhir gelombang terakhir agar token & penutup otomatis aman.
            $sesi->forceFill([
                'access_opens_at' => $bukaSesi,
                'access_closes_at' => $tutupSesi,
                'hard_end_at' => $akhirSesi,
                'duration_minutes' => $durasi ?? $sesi->duration_minutes,
            ])->save();

            $tokenAktif = $sesi->tokenAktif();

            if ($tokenAktif !== null) {
                $tokenAktif->forceFill([
                    'valid_from' => $bukaSesi,
                    'valid_until' => $akhirSesi,
                ])->save();
            }

            foreach ($chunks as $idx => $chunk) {
                $geser = $idx * $jeda;

                ExamSessionRoom::query()
                    ->whereIn('id', $chunk->pluck('id')->all())
                    ->update([
                        'wave_number' => $idx + 1,
                        'access_opens_at' => $buka0->copy()->addMinutes($geser),
                        'access_closes_at' => $tutup0->copy()->addMinutes($geser),
                        'hard_end_at' => $akhir0->copy()->addMinutes($geser),
                    ]);
            }

            return [
                'sesi' => $sesi->refresh(),
                'jumlah_gelombang' => $chunks->count(),
                'total_ruang' => $totalRuang,
            ];
        });
    }

    /** Hapus pembagian gelombang di dalam sesi sehingga seluruh ruang kembali mengikuti jam sesi induknya. */
    public function resetGelombang(ExamSession $sesi): ExamSession
    {
        if (! in_array($sesi->status, [StatusSesi::Draft, StatusSesi::Siap], true)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan gelombangnya tidak bisa direset.",
            );
        }

        $sesi->rooms()->update([
            'wave_number' => null,
            'access_opens_at' => null,
            'access_closes_at' => null,
            'hard_end_at' => null,
        ]);

        return $sesi->refresh();
    }

    /**
     * Pindahkan sesi dari Draft ke Siap setelah paket soal dibekukan.
     * Kelengkapan ruang dan pengawas sengaja diperiksa di `mulai()`, bukan di sini.
     */
    public function siapkan(ExamSession $sesi): ExamSession
    {
        if (! $sesi->status->bolehPindahKe(StatusSesi::Siap)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan tidak bisa disiapkan.",
            );
        }

        // Bekukan paket sebelum status berubah agar kegagalan validasi menjaga sesi tetap Draft.
        app(ExamRegistrar::class)->bekukanPaketMapel($sesi);

        $sesi->forceFill(['status' => StatusSesi::Siap])->save();

        $this->terbitkanTokenOtomatis($sesi);

        return $sesi->refresh();
    }

    /** Buka sesi jika sudah punya ruang dan setiap ruang memiliki pengawas. */
    public function mulai(ExamSession $sesi): ExamSession
    {
        if (! $sesi->status->bolehPindahKe(StatusSesi::Berjalan)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan tidak bisa dibuka.",
            );
        }

        $kurang = $this->ruangTanpaPengawas($sesi);

        if ($sesi->rooms()->count() === 0) {
            throw new DomainException("Sesi {$sesi->label()} belum punya ruang.");
        }

        if ($kurang !== []) {
            throw new DomainException(
                'Ruang berikut belum punya pengawas: '.implode(', ', $kurang).'.',
            );
        }

        // Pastikan paket per tingkat yang baru dipasang di mapel event ikut dibekukan sebelum sesi berjalan.
        app(ExamRegistrar::class)->bekukanPaketMapel($sesi);

        return DB::transaction(function () use ($sesi) {
            // Pindahkan status event lebih dulu agar transaksi batal jika transisi event gagal.
            $this->pindahkanEvent($sesi, EventStatus::Ongoing);

            $sesi->forceFill(['status' => StatusSesi::Berjalan])->save();

            $this->terbitkanTokenOtomatis($sesi);

            return $sesi->refresh();
        });
    }

    /** Terbitkan token otomatis jika belum ada token aktif serta ruang dan pengawas lengkap. */
    private function terbitkanTokenOtomatis(ExamSession $sesi): void
    {
        if ($sesi->tokenAktif() !== null) {
            return;
        }

        if ($sesi->rooms()->doesntExist() || $this->ruangTanpaPengawas($sesi) !== []) {
            return;
        }

        $oleh = auth()->id();

        app(TokenSesi::class)->terbitkan($sesi, $oleh !== null ? (int) $oleh : null);
    }

    /**
     * Kembalikan status tujuan event yang gagal diikuti sesi, atau null jika sinkron.
     * `mulai()` tidak menolak event yang belum Siap agar hari-H tidak terhambat; method ini mendeteksi ketertinggalan tersebut.
     *
     * @return EventStatus|null
     */
    public function eventTertinggal(ExamSession $sesi): ?EventStatus
    {
        $tujuan = match ($sesi->status) {
            StatusSesi::Berjalan => EventStatus::Ongoing,
            StatusSesi::Selesai => EventStatus::Completed,
            default => null,
        };

        if ($tujuan === null) {
            return null;
        }

        // Event belum perlu pindah ke Completed jika masih ada sesi lain yang belum tuntas.
        if ($tujuan === EventStatus::Completed && ! $this->semuaTuntas($sesi->exam)) {
            return null;
        }

        $event = $sesi->exam?->event;

        if ($event === null || $event->status === $tujuan) {
            return null;
        }

        return $tujuan;
    }

    /** Pesan peringatan untuk admin saat status event tertinggal dari sesinya. */
    public function pesanEventTertinggal(ExamSession $sesi): ?string
    {
        $tujuan = $this->eventTertinggal($sesi);

        if ($tujuan === null) {
            return null;
        }

        $event = $sesi->exam?->event;

        return "Sesi {$sesi->label()} berjalan, tetapi event {$event?->name} masih berstatus "
            ."{$event?->status->label()}. Tandai event Siap di laman Event supaya statusnya ikut berpindah - "
            .'tanpa itu eventnya tidak akan pernah tercatat Berjalan maupun Selesai.';
    }

    /** Tutup sesi; jika tidak ada sesi lain yang tersisa, pindahkan event ke Completed. */
    public function tutup(ExamSession $sesi): ExamSession
    {
        if (! $sesi->status->bolehPindahKe(StatusSesi::Selesai)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan tidak bisa ditutup.",
            );
        }

        return DB::transaction(function () use ($sesi) {
            $sesi->forceFill(['status' => StatusSesi::Selesai])->save();

            if ($this->semuaTuntas($sesi->exam)) {
                $this->pindahkanEvent($sesi, EventStatus::Completed);
            }

            return $sesi->refresh();
        });
    }

    /**
     * Siapkan semua sesi berstatus Draft secara terpisah per sesi agar satu kegagalan tidak membatalkan yang lain.
     * Sesi non-Draft dilewati.
     *
     * @param  iterable<ExamSession>  $sesi
     * @return array{berhasil: int, dilewati: int, gagal: array<int, array{sesi: string, pesan: string}>}
     */
    public function siapkanBanyak(iterable $sesi): array
    {
        $berhasil = 0;
        $dilewati = 0;
        $gagal = [];

        foreach ($sesi as $satu) {
            if ($satu->status !== StatusSesi::Draft) {
                $dilewati++;

                continue;
            }

            try {
                $this->siapkan($satu);
                $berhasil++;
            } catch (DomainException|ValidationException $e) {
                $gagal[] = ['sesi' => $satu->label(), 'pesan' => $e->getMessage()];
            }
        }

        return ['berhasil' => $berhasil, 'dilewati' => $dilewati, 'gagal' => $gagal];
    }

    /**
     * Buka semua sesi berstatus Siap per sesi; sesi Draft dilewati agar paket soal tidak dibekukan diam-diam.
     * Sesi yang terbuka pada event belum Siap tetap dihitung berhasil dan dicatat di `tertinggal`.
     *
     * @param  iterable<ExamSession>  $sesi
     * @return array{berhasil: int, dilewati: int, gagal: array<int, array{sesi: string, pesan: string}>, tertinggal: array<int, string>}
     */
    public function mulaiBanyak(iterable $sesi): array
    {
        $berhasil = 0;
        $dilewati = 0;
        $gagal = [];
        $tertinggal = [];

        foreach ($sesi as $satu) {
            if ($satu->status === StatusSesi::Berjalan) {
                $dilewati++;

                continue;
            }

            if ($satu->status !== StatusSesi::Siap) {
                $dilewati++;

                continue;
            }

            try {
                $this->mulai($satu);
                $berhasil++;

                // Refresh agar status sesi dan event yang diubah di dalam mulai() terbaca.
                $segar = $satu->refresh();
                $sebabGagal = $this->eventTertinggal($segar);

                if ($sebabGagal !== null) {
                    // Deduplikasi per tujuan status agar pesan identik tidak berulang untuk banyak sesi.
                    $tertinggal[$sebabGagal->value] ??= $this->pesanEventTertinggal($segar) ?? '';
                }
            } catch (DomainException $e) {
                $gagal[] = ['sesi' => $satu->label(), 'pesan' => $e->getMessage()];
            }
        }

        return [
            'berhasil' => $berhasil,
            'dilewati' => $dilewati,
            'gagal' => $gagal,
            'tertinggal' => array_values(array_filter($tertinggal)),
        ];
    }

    /**
     * Batalkan sesi dan cabut seluruh token aktifnya tanpa memindahkan status event.
     * Attempt berjalan tidak disentuh karena `exam_attempts` milik domain Attendance (ditutup oleh `MesinUjian` saat melewati `hard_end_at`).
     */
    public function batalkan(ExamSession $sesi, ?string $alasan = null): ExamSession
    {
        if (! $sesi->status->bolehPindahKe(StatusSesi::Batal)) {
            throw new DomainException(
                "Sesi {$sesi->label()} berstatus {$sesi->status->label()} dan tidak bisa dibatalkan.",
            );
        }

        $alasan = trim((string) $alasan);

        return DB::transaction(function () use ($sesi, $alasan) {
            $sesi->forceFill([
                'status' => StatusSesi::Batal,
                'cancelled_at' => now(),
                'cancel_reason' => $alasan === '' ? null : mb_substr($alasan, 0, 200),
            ])->save();

            $sesi->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return $sesi->refresh();
        });
    }

    /**
     * Hapus sesi dalam transaksi: validasi bukti Attendance lebih dulu, lalu lepas penempatan peserta sebelum delete.
     * Penempatan dilepas karena FK `exam_participants.exam_session_id` bersifat RESTRICT.
     */
    public function hapus(ExamSession $sesi): void
    {
        $idRuang = $sesi->rooms()->pluck('id')->all();

        DB::transaction(function () use ($sesi, $idRuang) {
            app(PembersihRuangSesi::class)->siapkanHapus($idRuang);

            ExamParticipant::query()
                ->where('exam_session_id', $sesi->id)
                ->update([
                    'exam_session_id' => null,
                    'exam_session_room_id' => null,
                ]);

            $sesi->delete();
        });
    }

    /** Nomor sesi berikutnya berdasarkan nilai maksimum (bukan count) agar tidak bentrok setelah penghapusan. */
    public function nomorBerikutnya(Exam $ujian): int
    {
        return (int) $ujian->sessions()->max('session_number') + 1;
    }

    /**
     * Kode ruang pada sesi ini yang belum memiliki pengawas.
     *
     * @return array<int, string>
     */
    public function ruangTanpaPengawas(?ExamSession $sesi): array
    {
        if ($sesi === null) {
            return [];
        }

        return $sesi->ruangTanpaPengawas()
            ->map(fn (ExamSessionRoom $r) => $r->eventRoom?->room?->code ?? 'R-?')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function periksaJendela(array $data): void
    {
        $buka = $data['access_opens_at'] ?? null;
        $tutup = $data['access_closes_at'] ?? null;
        $akhir = $data['hard_end_at'] ?? null;

        if ($buka === null || $tutup === null || $akhir === null) {
            throw ValidationException::withMessages([
                'access_opens_at' => 'Waktu pembukaan, batas mulai, dan batas akhir wajib diisi.',
            ]);
        }

        $buka = Carbon::parse($buka);
        $tutup = Carbon::parse($tutup);
        $akhir = Carbon::parse($akhir);

        if ($buka->greaterThanOrEqualTo($tutup)) {
            throw ValidationException::withMessages([
                'access_closes_at' => 'Batas akhir memulai harus setelah waktu pembukaan akses.',
            ]);
        }

        if ($tutup->greaterThan($akhir)) {
            throw ValidationException::withMessages([
                'hard_end_at' => 'Batas akhir mutlak tidak boleh lebih awal dari batas akhir memulai.',
            ]);
        }
    }

    /**
     * @param  array<int, int>  $eventRoomId
     */
    private function simpanRuang(ExamSession $sesi, array $eventRoomId): void
    {
        $sekarang = $sesi->rooms()->pluck('event_room_id')->all();

        // Cegah pelepasan ruang yang masih ditempati peserta (FK RESTRICT).
        $dibuang = array_diff($sekarang, $eventRoomId);

        foreach ($dibuang as $id) {
            $ruang = $sesi->rooms()->where('event_room_id', $id)->first();

            if ($ruang !== null && $ruang->participants()->exists()) {
                throw new DomainException(
                    'Ruang masih memuat peserta. Kosongkan penempatannya lebih dulu.',
                );
            }
        }

        $sesi->rooms()->whereIn('event_room_id', $dibuang)->delete();

        // Filter agar hanya ruang milik event ini yang masuk, karena composite FK tidak membatasi lintas event dalam satu sekolah.
        $sah = EventRoom::query()
            ->whereIn('id', $eventRoomId)
            ->where('event_id', $sesi->exam?->event_id)
            ->pluck('id')
            ->all();

        foreach ($sah as $id) {
            $sesi->rooms()->firstOrCreate([
                'school_id' => $sesi->school_id,
                'event_room_id' => $id,
            ]);
        }
    }

    private function semuaTuntas(Exam $ujian): bool
    {
        return $ujian->sessions()
            ->whereIn('status', [StatusSesi::Draft->value, StatusSesi::Siap->value, StatusSesi::Berjalan->value])
            ->doesntExist();
    }

    private function pindahkanEvent(ExamSession $sesi, EventStatus $tujuan): void
    {
        $event = $sesi->exam?->event;

        if ($event === null || $event->status === $tujuan) {
            return;
        }

        if (! $event->status->bolehPindahKe($tujuan)) {
            // Lewati transisi yang tidak valid (mis. event sudah Ongoing atau masih Draft); ketertinggalan dilaporkan oleh eventTertinggal().
            return;
        }

        $this->status->pindah($event, $tujuan);
    }
}
