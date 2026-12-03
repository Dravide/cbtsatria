<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\ExamViolation;
use App\Domain\Attendance\Support\TanggaPelanggaran;
use App\Domain\Attendance\Support\TindakanPelanggaran;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Services\NotifikasiEventService;
use App\Domain\Tenancy\Support\PengaturanBawaan;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya penulis `exam_violations` - blueprint `:505-600`, plate 16 & 29.
 *
 * ---------------------------------------------------------------------
 * Mengapa satu kelas, padahal penulisnya satu endpoint
 * ---------------------------------------------------------------------
 * Endpoint pelanggaran memang cuma satu, tetapi ada DUA peristiwa yang
 * menghasilkan baris di tabel ini: laporan peramban siswa, dan pembukaan
 * kunci oleh pengawas - yang ditulis di controller lain. Menyebar
 * penulisannya berarti dua tempat yang bisa lupa menaikkan
 * `violation_count`, dan angka itu yang dibaca papan monitoring SETIAP kali
 * disegarkan.
 *
 * ---------------------------------------------------------------------
 * Tingkat 0 tidak menulis baris, dan itu diperiksa di sini
 * ---------------------------------------------------------------------
 * Peramban sudah memblokirnya diam-diam. Yang membuat pemeriksaan ini tetap
 * perlu: peramban adalah kode yang berjalan di perangkat orang lain, dan
 * permintaan yang ditempel langsung - atau peramban versi lama - akan
 * mengirim apa saja. Yang dijaga di sini karena itu bukan "apakah siswa
 * menekan klik kanan", melainkan "apakah tabel ini tetap berisi hal-hal
 * yang layak dibaca".
 *
 * ---------------------------------------------------------------------
 * Penghitung dan penguncian ditulis dalam SATU transaksi
 * ---------------------------------------------------------------------
 * `lockForUpdate()` pada baris attempt, lalu hitung ulang, lalu tulis
 * barisnya. Dua laporan yang datang bersamaan - hal biasa saat siswa
 * membuka dua tab - akan berbaris di sini, dan yang kedua membaca
 * `violation_count` yang sudah dinaikkan yang pertama. Tanpa itu, dua
 * pelanggaran bisa menghasilkan hitungan satu, dan siswa yang seharusnya
 * sudah terkunci tidak terkunci.
 *
 * ---------------------------------------------------------------------
 * Yang mengunci adalah mesin, tetapi yang MEMUTUSKAN adalah event
 * ---------------------------------------------------------------------
 * Ambangnya dibaca dari `SchoolEvent::ambang()`, bukan dari pengaturan
 * sekolah. Bedanya bukan detail: pengaturan sekolah adalah bawaan untuk
 * event BARU, dan membaca balik ke sana berarti mengubah ambang di tengah
 * ujian yang sedang berjalan ikut mengubah aturan main anak yang sedang
 * mengerjakan. Lihat SchoolEvent dan PengaturanBawaan.
 */
class PencatatPelanggaran
{
    /**
     * Catat satu pelanggaran dan kembalikan tindakan yang berlaku.
     *
     * @param  string  $jenis  Kunci `ExamViolation::JENIS`.
     * @param  int|null  $durasiMs  Berapa lama keadaannya berlangsung.
     * @param  array<string, mixed>  $metadata
     */
    public function catat(
        ExamAttempt $attempt,
        string $jenis,
        ?int $durasiMs = null,
        array $metadata = [],
        bool $dariPeramban = true,
    ): TindakanPelanggaran {
        // Tingkat 0 - diblokir di peramban, dan tidak pernah menjadi baris.
        if (! TanggaPelanggaran::dicatat($jenis)) {
            return TindakanPelanggaran::halus();
        }

        // Attempt yang sudah ditutup tidak lagi menerima pelanggaran baru.
        // Laporan yang datang sesudah waktu habis adalah laporan tentang
        // layar yang sudah tidak lagi menampilkan ujian, dan mencatatnya
        // berarti menambah catatan perilaku dari kejadian yang tidak ada.
        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            return TindakanPelanggaran::halus();
        }

        return DB::transaction(function () use ($attempt, $jenis, $durasiMs, $metadata, $dariPeramban) {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $sekarang = now();
            $severity = TanggaPelanggaran::tingkat($jenis);

            ExamViolation::create([
                'school_id' => $terkunci->school_id,
                'exam_attempt_id' => $terkunci->id,
                'exam_participant_id' => $terkunci->exam_participant_id,
                'violation_type' => $jenis,
                'severity' => $severity,
                'occurred_at' => $sekarang,
                'duration_ms' => $durasiMs,
                'metadata_json' => $metadata ?: null,
                'reported_by_client' => $dariPeramban,
                'created_at' => $sekarang,
            ]);

            $jumlah = $terkunci->violation_count + 1;
            $terberat = max($terkunci->violation_worst_severity, $severity);

            $tindakan = $this->tindakanUntuk($terkunci, $jenis, $jumlah, $terberat);

            $kolom = [
                'violation_count' => $jumlah,
                'violation_worst_severity' => $terberat,
            ];

            // Keadaan yang mengunci seketika disimpan sebagai penanda attempt,
            // bukan dihitung ulang dari riwayat: pertanyaannya "apakah
            // attempt ini pernah dibuka dari dua perangkat", dan jawabannya
            // tidak berubah sesudah kejadian itu.
            if (TanggaPelanggaran::segeraKunci($jenis)) {
                $kolom['guard_flags_json'] = [
                    ...($terkunci->guard_flags_json ?? []),
                    'sesi_ganda' => true,
                ];
            }

            $baruDikunci = false;
            if ($tindakan->kunci && ! $terkunci->dikunci()) {
                $kolom['status'] = ExamAttempt::STATUS_DIKUNCI;
                $kolom['lock_reason'] = $this->alasanKunci($jenis, $jumlah);
                $kolom['locked_at'] = $sekarang;
                $baruDikunci = true;
            }

            $terkunci->forceFill($kolom)->save();

            // Model yang dikembalikan pemanggil adalah yang sudah diperbarui,
            // supaya layar siswa langsung membaca keadaan barunya tanpa
            // memuat ulang.
            $attempt->setRawAttributes($terkunci->getAttributes(), true);

            if ($baruDikunci || ($tindakan->peringatkan && $tindakan->sisaMenujuKunci !== null && $tindakan->sisaMenujuKunci <= 1)) {
                $this->kirimNotifikasi($terkunci, $jenis, $jumlah, $baruDikunci);
            }

            return $tindakan;
        });
    }

    private function kirimNotifikasiPembukaan(
        ExamAttempt $attempt,
        string $pelakuLabel,
        string $alasan,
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
        $alasanTeks = trim($alasan) !== '' ? ' — '.trim($alasan) : '';

        app(NotifikasiEventService::class)->catat([
            'school_id' => (int) $attempt->school_id,
            'event_id' => (int) $eventId,
            'exam_session_id' => $peserta->exam_session_id,
            'exam_session_room_id' => $peserta->exam_session_room_id,
            'jenis' => EventNotification::JENIS_TINDAKAN_PESERTA,
            'tingkat' => EventNotification::TINGKAT_INFO,
            'judul' => 'Kunci peserta dibuka',
            'pesan' => "{$nama} dibuka kuncinya oleh {$pelakuLabel}{$alasanTeks}.",
            'konteks_label' => $ruang ? "BUKA KUNCI · {$ruang}" : 'BUKA KUNCI',
            'tautan' => $peserta->exam_session_room_id
                ? "/admin/events/{$eventId}/monitoring/ruang/{$peserta->exam_session_room_id}"
                : "/admin/events/{$eventId}/monitoring",
        ]);
    }

    private function kirimNotifikasi(
        ExamAttempt $attempt,
        string $jenis,
        int $jumlah,
        bool $terkunci,
    ): void {
        $attempt->loadMissing([
            'penempatan.student:id,name',
            'penempatan.session:id,exam_id,session_number',
            'penempatan.session.exam:id,event_id,title',
            'penempatan.room.eventRoom.room:id,code',
        ]);

        $peserta = $attempt->penempatan;
        $eventId = $peserta?->session?->exam?->event_id;
        if ($eventId === null) {
            return;
        }

        $nama = $peserta->student?->name ?? 'Peserta';
        $ruang = $peserta->room?->eventRoom?->room?->code;
        $labelJenis = ExamViolation::JENIS[$jenis] ?? $jenis;
        $konteks = $ruang ? ($terkunci ? "TERKUNCI · {$ruang}" : "PERINGATAN · {$ruang}") : null;

        app(NotifikasiEventService::class)->catat([
            'school_id' => $attempt->school_id,
            'event_id' => $eventId,
            'exam_session_id' => $peserta->exam_session_id,
            'exam_session_room_id' => $peserta->exam_session_room_id,
            'jenis' => $terkunci ? EventNotification::JENIS_TERKUNCI : EventNotification::JENIS_PELANGGARAN,
            'tingkat' => $terkunci ? EventNotification::TINGKAT_BAD : EventNotification::TINGKAT_INFO,
            'judul' => $terkunci ? 'Peserta terkunci (ke-block)' : 'Mendekati ambang pelanggaran',
            'pesan' => "{$nama} tercatat {$jumlah}× {$labelJenis}.",
            'konteks_label' => $konteks,
            'tautan' => $peserta->exam_session_room_id
                ? "/admin/events/{$eventId}/monitoring/ruang/{$peserta->exam_session_room_id}"
                : "/admin/events/{$eventId}/monitoring",
        ]);
    }

    /**
     * Tulis baris pembukaan kunci - siapa, kapan, dan atas alasan apa.
     *
     * Jenisnya `kunci_dibuka` dan tingkatnya 0, sehingga ia TIDAK menambah
     * `violation_count` dan tidak pernah terbaca sebagai pelanggaran siswa.
     * Yang membuatnya tetap harus ada: tanpa baris ini, satu-satunya bukti
     * bahwa sebuah penguncian pernah terjadi adalah kolom `locked_at` yang
     * sudah dikosongkan.
     */
    public function catatPembukaan(
        ExamAttempt $attempt,
        string $pelakuLabel,
        string $alasan,
        ?int $pelakuId = null,
    ): ExamViolation {
        $baris = DB::transaction(function () use ($attempt, $pelakuLabel, $alasan, $pelakuId) {
            $terkunci = ExamAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $sekarang = now();

            $baris = ExamViolation::create([
                'school_id' => $terkunci->school_id,
                'exam_attempt_id' => $terkunci->id,
                'exam_participant_id' => $terkunci->exam_participant_id,
                'violation_type' => 'kunci_dibuka',
                'severity' => 0,
                'occurred_at' => $sekarang,
                'duration_ms' => null,
                'metadata_json' => [
                    'oleh' => $pelakuLabel,
                    'alasan' => $alasan,
                    'jumlah_pelanggaran' => $terkunci->violation_count,
                ],
                // Bukan laporan peramban: yang menuliskannya pengawas, dan
                // perbedaan itu menentukan siapa yang bisa membantahnya.
                'reported_by_client' => false,
                // Boleh null, dan itu memang keadaan pemegang tautan ruang:
                // ia tidak punya akun sama sekali. Identitasnya dibawa
                // `pelakuLabel` ("R-01 (tautan ruang)"), dan kolom ini kosong
                // lebih jujur daripada mengarang akun pengawas mana pun -
                // alasan yang sama dengan keputusan KonteksRuang.
                'resolved_by' => $pelakuId,
                'resolved_at' => $sekarang,
                'created_at' => $sekarang,
            ]);

            $flags = is_array($terkunci->guard_flags_json) ? $terkunci->guard_flags_json : [];
            // Hapus penanda sesi_ganda dan sidik perangkat lama agar siswa yang
            // diizinkan pindah perangkat tidak langsung terkunci lagi saat masuk
            // dari perangkat barunya.
            unset($flags['sesi_ganda'], $flags['perangkat']);
            $flags['pelanggaran_dasar'] = (int) $terkunci->violation_count;

            // Penguncian dilepas, penghitungnya TIDAK direset. Reset berarti
            // siswa kembali dengan nol pelanggaran; sebagai gantinya, ambang
            // berikutnya dihitung dari baseline `pelanggaran_dasar`.
            $terkunci->forceFill([
                'status' => ExamAttempt::STATUS_BERJALAN,
                'lock_reason' => null,
                'locked_at' => null,
                'guard_flags_json' => $flags,
            ])->save();

            $attempt->setRawAttributes($terkunci->getAttributes(), true);

            return $baris;
        });

        $this->kirimNotifikasiPembukaan($attempt, $pelakuLabel, $alasan);

        return $baris;
    }

    /**
     * Tangga eskalasi untuk keadaan attempt sekarang.
     *
     * Ambangnya dibaca dari event lewat `ExamParticipant → exam → event`.
     * Bila rantai itu putus - penempatan tanpa ujian, ujian tanpa event -
     * yang dipakai adalah bawaan pengaturan sekolah, bukan kegagalan:
     * siswa yang tidak bisa dikunci karena data induknya tidak lengkap
     * adalah akibat yang jauh lebih buruk daripada ambang yang memakai
     * angka umum.
     */
    private function tindakanUntuk(
        ExamAttempt $attempt,
        string $jenis,
        int $jumlah,
        int $terberat,
    ): TindakanPelanggaran {
        $bawaan = (int) (PengaturanBawaan::NILAI['ambang_pelanggaran'] ?? 5);
        $dasar = (int) ($attempt->guard_flags_json['pelanggaran_dasar'] ?? 0);
        $jumlahEfektif = max(0, $jumlah - $dasar);

        return TanggaPelanggaran::tindakan(
            $attempt->ambang($bawaan),
            $jumlahEfektif,
            $terberat,
            $this->segeraKunci($attempt, $jenis),
        );
    }

    /**
     * Apakah attempt ini harus dikunci tanpa menunggu hitungan.
     *
     * Dua sumber, dan keduanya harus diperiksa: pelanggaran yang BARU masuk,
     * dan penanda yang sudah tersimpan di attempt. Yang kedua penting untuk
     * rangkaian - attempt yang pernah dibuka dari dua perangkat tetap
     * terkunci pada pelanggaran berikutnya, apa pun jenisnya.
     */
    private function segeraKunci(ExamAttempt $attempt, string $jenis): bool
    {
        return TanggaPelanggaran::segeraKunci($jenis)
            || (bool) ($attempt->guard_flags_json['sesi_ganda'] ?? false);
    }

    /**
     * Kalimat yang dibaca siswa di plate 25 dan pengawas di plate 16.
     *
     * Menyebut jumlahnya, karena pertanyaan pertama setiap orang yang
     * membacanya adalah "berapa banyak" - dan riwayatnya sendiri baru bisa
     * dibuka pengawas, bukan siswa yang sedang menatap layar terkunci.
     */
    private function alasanKunci(string $jenis, int $jumlah): string
    {
        $label = ExamViolation::JENIS[$jenis] ?? $jenis;

        return match (true) {
            TanggaPelanggaran::segeraKunci($jenis) => "Ujian dikunci: {$label}.",
            default => "Terdeteksi {$jumlah} pelanggaran, terakhir {$label}.",
        };
    }
}
