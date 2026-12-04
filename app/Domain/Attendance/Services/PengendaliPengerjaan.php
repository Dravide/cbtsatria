<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Contracts\PenghapusHasil;
use App\Domain\Attendance\Contracts\PenilaiPengerjaan;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\ExamViolation;
use App\Domain\Attendance\Support\TanggaPelanggaran;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Services\NotifikasiEventService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dua tindakan Admin atas satu pengerjaan: reset dan blokir manual.
 *
 * ---------------------------------------------------------------------
 * Reset TIDAK menghapus attempt lama, ia membatalkannya
 * ---------------------------------------------------------------------
 * `exam_attempts.status` sudah punya `batal` sejak Fase 6, dan
 * `KelayakanUjian::periksaAttempt()` menghitung batas kesempatan HANYA dari
 * `dikirim` dan `kedaluwarsa`. Artinya attempt yang dibatalkan tidak memakai
 * satu kesempatan pun - dan itu tepat yang dibutuhkan "ulangi dari awal":
 * anak memulai attempt berikutnya lewat gerbang biasa, dengan urutan soal
 * dan deadline yang baru, tanpa perlu menaikkan `max_attempts` milik ujian.
 *
 * Yang dihapus hanya baris `exam_results`-nya, lewat kontrak `PenghapusHasil`
 * (dijawab modul Grading). Baris itu nilai atas pengerjaan yang menurut
 * sistem tidak berlaku, dan membiarkannya berarti laman "Nilai saya" bisa
 * menampilkan nilai satu pengerjaan yang sudah dibatalkan.
 *
 * Jawaban, butir, dan koreksinya SENGAJA dibiarkan: attempt yang dibatalkan
 * tetap attempt yang pernah terjadi, dan Admin yang mereset karena kesalahan
 * teknis justru sedang membutuhkan riwayat itu.
 *
 * ---------------------------------------------------------------------
 * Blokir manual menulis baris pelanggaran, dan pesannya milik Admin
 * ---------------------------------------------------------------------
 * `lock_reason` adalah kolom yang dibaca siswa di plate 25, dan mengisinya
 * dengan kalimat Admin sendiri adalah seluruh mekanismenya. Yang ditambahkan
 * di sini hanya baris `exam_violations` bertipe `diblokir_admin` - supaya
 * riwayat pelanggaran tetap menjawab "apa yang terjadi pada attempt ini",
 * dan supaya penguncian oleh ORANG tidak tertukar dengan penguncian oleh
 * tangga pelanggaran.
 *
 * Jenisnya ada di `ExamViolation::JENIS_PENGAWAS` dan bertingkat 0, sehingga
 * ia tidak menambah `violation_count` dan tidak pernah terbaca sebagai
 * pelanggaran siswa - alasannya sama dengan `kunci_dibuka`.
 */
class PengendaliPengerjaan
{
    public function __construct(
        private readonly PenghapusHasil $penghapus,
        private readonly PenilaiPengerjaan $penilai,
    ) {}

    /**
     * Batalkan satu pengerjaan supaya pesertanya mengulang dari awal.
     *
     * @return int Nomor attempt yang dibatalkan.
     */
    public function reset(ExamAttempt $attempt, string $pelaku, string $alasan): int
    {
        if ($attempt->status === ExamAttempt::STATUS_BATAL) {
            throw new RuntimeException('Pengerjaan ini sudah dibatalkan sebelumnya.');
        }

        $nomor = DB::transaction(function () use ($attempt, $pelaku, $alasan) {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $nomor = (int) $terkunci->attempt_number;

            $terkunci->forceFill([
                'status' => ExamAttempt::STATUS_BATAL,
                // Kunci dilepas bersama pembatalan: attempt yang batal tidak
                // lagi menunggu siapa pun, dan `lock_reason` yang tertinggal
                // akan membuat baris ini terbaca "dikunci" di papan mana pun
                // yang memeriksa kolomnya tanpa memeriksa status.
                'lock_reason' => null,
                'locked_at' => null,
            ])->save();

            // Nilai atas pengerjaan yang dibatalkan bukan nilai. Dihapus
            // SESUDAH statusnya tersimpan, karena `PenghitungHasil` menolak
            // menghitung attempt yang bukan lagi berjalan - urutan sebaliknya
            // akan membiarkan satu baris lahir kembali tepat sesudah dihapus.
            $this->penghapus->hapus($terkunci);

            $this->catatTindakan($terkunci, 'diblokir_admin', $pelaku, [
                'tindakan' => 'reset',
                'alasan' => $alasan,
            ]);

            return $nomor;
        });

        $this->kirimNotifikasiTindakan(
            $attempt,
            EventNotification::TINGKAT_WARN,
            'Pengerjaan peserta direset',
            "Attempt #{$nomor} direset oleh {$pelaku} — {$alasan}.",
            'RESET',
        );

        return $nomor;
    }

    /**
     * Hentikan satu pengerjaan dengan pesan yang ditulis Admin.
     *
     * Pesannya sampai ke layar siswa lewat `lock_reason` - lihat
     * `TerkunciSiswaController`.
     */
    public function blokir(ExamAttempt $attempt, string $pesan, string $pelaku, ?int $pelakuId): void
    {
        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            throw new RuntimeException('Hanya pengerjaan yang sedang berjalan dapat dihentikan.');
        }

        DB::transaction(function () use ($attempt, $pesan, $pelaku, $pelakuId) {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $terkunci->forceFill([
                'status' => ExamAttempt::STATUS_DIKUNCI,
                'lock_reason' => $pesan,
                'locked_at' => now(),
            ])->save();

            $this->catatTindakan($terkunci, 'diblokir_admin', $pelaku, [
                'pesan' => $pesan,
            ], $pelakuId);
        });

        $this->kirimNotifikasiTindakan(
            $attempt,
            EventNotification::TINGKAT_BAD,
            'Peserta diblokir manual',
            "Diblokir oleh {$pelaku}: {$pesan}.",
            'BLOKIR',
        );
    }

    /**
     * Tambahkan durasi waktu pengerjaan darurat pada satu attempt.
     *
     * Jika `deadline_at` masih di masa depan, menit ditambahkan di atasnya;
     * jika sudah lewat/null, dihitung mulai sekarang.
     */
    public function tambahWaktu(ExamAttempt $attempt, int $menit, string $alasan, string $pelaku, ?int $pelakuId): \Carbon\CarbonInterface
    {
        if (! in_array($attempt->status, [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI], true)) {
            throw new RuntimeException('Hanya pengerjaan yang sedang berjalan atau terkunci yang dapat ditambah waktunya.');
        }

        if ($menit < 1 || $menit > 180) {
            throw new RuntimeException('Tambahan waktu harus antara 1 sampai 180 menit.');
        }

        $baru = DB::transaction(function () use ($attempt, $menit, $alasan, $pelaku, $pelakuId) {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($terkunci->status, [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI], true)) {
                throw new RuntimeException('Hanya pengerjaan yang sedang berjalan atau terkunci yang dapat ditambah waktunya.');
            }

            $basis = ($terkunci->deadline_at !== null && $terkunci->deadline_at->isFuture())
                ? $terkunci->deadline_at
                : now();

            $deadlineBaru = $basis->copy()->addMinutes($menit);

            $terkunci->forceFill([
                'deadline_at' => $deadlineBaru,
            ])->save();

            $this->catatTindakan($terkunci, 'kunci_dibuka', $pelaku, [
                'tindakan' => 'tambah_waktu',
                'menit' => $menit,
                'alasan' => $alasan,
                'deadline_baru' => $deadlineBaru->toIso8601String(),
            ], $pelakuId);

            return $deadlineBaru;
        });

        $this->kirimNotifikasiTindakan(
            $attempt,
            EventNotification::TINGKAT_INFO,
            'Waktu pengerjaan ditambah',
            "+{$menit} menit oleh {$pelaku} — {$alasan}.",
            'WAKTU',
        );

        return $baru;
    }

    /**
     * Selesaikan pengerjaan siswa oleh Admin (melewati batas waktu minimal) lalu hitung nilainya.
     *
     * Berlaku untuk attempt yang masih `berjalan` maupun yang sedang `dikunci`.
     */
    public function selesaikan(ExamAttempt $attempt, string $alasan, string $pelaku, ?int $pelakuId): ExamAttempt
    {
        if (! in_array($attempt->status, [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI], true)) {
            throw new RuntimeException('Hanya pengerjaan yang sedang berjalan atau terkunci yang dapat diselesaikan Admin.');
        }

        $selesai = DB::transaction(function () use ($attempt, $alasan, $pelaku, $pelakuId): ExamAttempt {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($terkunci->status, [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI], true)) {
                throw new RuntimeException('Hanya pengerjaan yang sedang berjalan atau terkunci yang dapat diselesaikan Admin.');
            }

            $terkunci->forceFill([
                'status' => ExamAttempt::STATUS_DIKIRIM,
                'submitted_at' => now(),
                'lock_reason' => null,
                'locked_at' => null,
            ])->save();

            $this->catatTindakan($terkunci, 'diselesaikan_admin', $pelaku, [
                'tindakan' => 'selesaikan',
                'alasan' => $alasan,
            ], $pelakuId);

            return $terkunci;
        });

        // Hitung nilai setelah status `dikirim` tersimpan dan transaksi selesai.
        $this->penilai->nilai($selesai);

        $this->kirimNotifikasiTindakan(
            $selesai,
            EventNotification::TINGKAT_WARN,
            'Pengerjaan diselesaikan paksa',
            "Diselesaikan oleh {$pelaku} — {$alasan}.",
            'SELESAI PAKSA',
        );

        return $selesai;
    }

    private function kirimNotifikasiTindakan(
        ExamAttempt $attempt,
        string $tingkat,
        string $judul,
        string $detail,
        string $awalanKonteks,
    ): void {
        $attempt->loadMissing([
            'penempatan.student:id,name',
            'penempatan.session:id,exam_id',
            'penempatan.session.exam:id,event_id',
            'penempatan.room.eventRoom.room:id,code',
        ]);

        $peserta = $attempt->penempatan;
        $eventId = $peserta?->session?->exam?->event_id;
        if ($eventId === null) {
            return;
        }

        $nama = $peserta->student?->name ?? 'Peserta';
        $ruang = $peserta->room?->eventRoom?->room?->code;

        app(NotifikasiEventService::class)->catat([
            'school_id' => (int) $attempt->school_id,
            'event_id' => (int) $eventId,
            'exam_session_id' => $peserta->exam_session_id,
            'exam_session_room_id' => $peserta->exam_session_room_id,
            'jenis' => EventNotification::JENIS_TINDAKAN_PESERTA,
            'tingkat' => $tingkat,
            'judul' => $judul,
            'pesan' => "{$nama}: {$detail}",
            'konteks_label' => $ruang ? "{$awalanKonteks} · {$ruang}" : $awalanKonteks,
            'tautan' => $peserta->exam_session_room_id
                ? "/admin/events/{$eventId}/monitoring/ruang/{$peserta->exam_session_room_id}"
                : "/admin/events/{$eventId}/monitoring",
        ]);
    }

    /**
     * Baris riwayat untuk tindakan orang - append-only, tingkat 0.
     *
     * `resolved_at` diisi karena tindakannya SUDAH terjadi: yang membacanya
     * di riwayat tidak perlu menindaklanjuti apa pun, dan baris yang terbuka
     * akan muncul sebagai insiden yang menunggu.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function catatTindakan(
        ExamAttempt $attempt,
        string $jenis,
        string $pelaku,
        array $metadata,
        ?int $pelakuId = null,
    ): ExamViolation {
        $sekarang = now();

        return ExamViolation::create([
            'school_id' => $attempt->school_id,
            'exam_attempt_id' => $attempt->id,
            'exam_participant_id' => $attempt->exam_participant_id,
            'violation_type' => $jenis,
            'severity' => TanggaPelanggaran::tingkat($jenis),
            'occurred_at' => $sekarang,
            'duration_ms' => null,
            'metadata_json' => ['oleh' => $pelaku, ...$metadata],
            // Bukan laporan peramban: yang menuliskannya Admin.
            'reported_by_client' => false,
            'resolved_by' => $pelakuId,
            'resolved_at' => $sekarang,
            'created_at' => $sekarang,
        ]);
    }
}
