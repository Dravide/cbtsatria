<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Enums\StatusPresensi;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Support\Kelayakan;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;

/**
 * Sebelas syarat PRD §10.8, dalam satu tempat, dalam urutan yang benar.
 *
 * ---------------------------------------------------------------------
 * Mengapa satu kelas memeriksa SEMUANYA, bukan satu pemeriksaan per layar
 * ---------------------------------------------------------------------
 * PRD §10.8 menutup dengan kalimat yang menentukan bentuk kelas ini:
 *
 *   "Validasi dilakukan kembali pada endpoint start exam. Pemeriksaan pada
 *    halaman frontend saja tidak cukup."
 *
 * Karena itu laman gerbang dan endpoint `mulai` memanggil fungsi yang SAMA.
 * Laman gerbang yang memeriksa sendiri akan berbeda dari endpoint begitu
 * salah satunya ditambah syarat - dan perbedaannya berupa siswa yang melihat
 * tombol aktif lalu ditolak server, atau sebaliknya.
 *
 * ---------------------------------------------------------------------
 * Urutannya adalah bagian dari jawabannya
 * ---------------------------------------------------------------------
 * Peserta yang belum dipresensi DAN sesinya sudah tutup harus menerima
 * pesan yang pertama ia butuhkan, bukan yang pertama diperiksa program.
 * Karena itu urutannya mengikuti perjalanan siswa: identitas, penempatan,
 * presensi, sesi, lalu attempt. Menukarnya tidak menggagalkan apa pun -
 * ia hanya membuat siswa menelepon pengawas untuk hal yang salah.
 *
 * ---------------------------------------------------------------------
 * Yang TIDAK diperiksa di sini
 * ---------------------------------------------------------------------
 * Syarat 9 (token) diperiksa di endpoint `mulai` saja, bukan di gerbang,
 * karena token adalah kredensial yang diketik SAAT memulai - dan laman
 * gerbang yang menolak karena token salah sebelum siswa sempat mengetiknya
 * adalah laman yang tidak bisa dipakai.
 *
 * Syarat 6 memakai `StatusPresensi::membukaGerbang()`, yang sudah diuji
 * sejak Fase 6 sesuai perintah blueprint `:1413`. Kelas ini TIDAK
 * mengulang aturannya.
 */
class KelayakanUjian
{
    /**
     * Periksa seluruh syarat yang berlaku di luar token.
     *
     * @param  bool  $periksaWaktu  false pada laman riwayat, yang harus tetap
     *                              bisa dibuka sesudah sesinya berakhir.
     */
    public function periksa(ExamParticipant $peserta, bool $periksaWaktu = true): Kelayakan
    {
        $ujian = $peserta->exam;

        // Isolasi sekolah dan keanggotaan event sudah dijamin middleware tenant dan composite FK.
        if ($ujian === null) {
            return Kelayakan::tolak('Penempatan ini tidak terhubung ke ujian mana pun.');
        }

        if ($peserta->status !== ExamParticipant::STATUS_TERDAFTAR) {
            return Kelayakan::tolak(
                'Anda tidak terdaftar sebagai peserta ujian ini.',
                'Hubungi Admin sekolah bila menurut Anda ini keliru.',
            );
        }

        $sesi = $peserta->session;

        if ($sesi === null) {
            return Kelayakan::tolak(
                'Anda belum ditempatkan pada sesi mana pun.',
                'Hubungi Admin sekolah untuk penempatan sesi.',
            );
        }

        $kehadiran = AttendanceRecord::query()
            ->where('exam_participant_id', $peserta->id)
            ->first();

        $galatPresensi = $this->periksaPresensi($kehadiran, $ujian->allow_late_entry);

        if ($galatPresensi !== null) {
            return $galatPresensi;
        }

        if ($periksaWaktu) {
            $galatWaktu = $this->periksaWaktuSesi($sesi, $peserta->room);

            if ($galatWaktu !== null) {
                return $galatWaktu;
            }
        }

        $galatAttempt = $this->periksaAttempt($peserta, $ujian->max_attempts);

        if ($galatAttempt !== null) {
            return $galatAttempt;
        }

        return Kelayakan::boleh();
    }

    public function periksaPresensi(?AttendanceRecord $kehadiran, bool $izinkanTerlambat): ?Kelayakan
    {
        if ($kehadiran === null) {
            return Kelayakan::tolak(Kelayakan::PESAN_BELUM_DIPRESENSI);
        }

        if (! $kehadiran->attendance_status->membukaGerbang($izinkanTerlambat)) {
            return match ($kehadiran->attendance_status) {
                StatusPresensi::Terlambat => Kelayakan::tolak(
                    'Anda tercatat terlambat, dan ujian ini tidak menerima peserta terlambat.',
                    'Hubungi Pengawas ruang untuk menanyakan kebijakannya.',
                ),
                StatusPresensi::Izin => Kelayakan::tolak(
                    'Anda tercatat izin pada ujian ini.',
                    'Hubungi Pengawas ruang bila menurut Anda ini keliru.',
                ),
                StatusPresensi::TidakHadir => Kelayakan::tolak(
                    'Anda tercatat tidak hadir pada ujian ini.',
                    'Hubungi Pengawas ruang bila menurut Anda ini keliru.',
                ),
                default => Kelayakan::tolak(Kelayakan::PESAN_BELUM_DIPRESENSI),
            };
        }

        // Baris presensi otomatis bisa berstatus hadir tanpa verified_at; verifikasi pengawas tetap wajib.
        if ($kehadiran->verified_at === null) {
            return Kelayakan::tolak(Kelayakan::PESAN_BELUM_DIPRESENSI);
        }

        return null;
    }

    public function periksaWaktuSesi(ExamSession $sesi, ?ExamSessionRoom $ruang = null): ?Kelayakan
    {
        $sekarang = now();
        $buka = $ruang?->bukaEfektif($sesi) ?? $sesi->access_opens_at;
        $akhir = $ruang?->akhirEfektif($sesi) ?? $sesi->hard_end_at;

        if ($buka !== null && $sekarang->lt($buka)) {
            $awalPesan = $ruang?->wave_number !== null
                ? 'Gelombang '.$ruang->wave_number.' ('.($ruang->eventRoom?->room?->code ?? 'ruang Anda').') belum dibuka.'
                : 'Sesi ini belum dibuka.';

            return Kelayakan::tolak(
                $awalPesan.' Akses mulai pukul '.$buka->format('H:i').'.',
                'Laman ini akan menyegar sendiri.',
            );
        }

        if ($akhir !== null && $sekarang->gt($akhir)) {
            return Kelayakan::tolak(
                'Sesi ini sudah berakhir pukul '.$akhir->format('H:i').'.',
                'Hubungi Pengawas ruang bila menurut Anda ini keliru.',
            );
        }

        return null;
    }

    /**
     * Attempt terkunci tidak dihitung sebagai aktif maupun menambah kuota baru; membuka kunci melanjutkan attempt sama.
     */
    private function periksaAttempt(ExamParticipant $peserta, int $batas): ?Kelayakan
    {
        $attempt = ExamAttempt::query()
            ->where('exam_participant_id', $peserta->id)
            ->orderByDesc('attempt_number')
            ->first();

        if ($attempt === null) {
            return null;
        }

        if ($attempt->status === ExamAttempt::STATUS_BERJALAN) {
            return null;
        }

        if ($attempt->status === ExamAttempt::STATUS_DIKUNCI) {
            return Kelayakan::tolak(
                'Ujian Anda sedang dikunci.',
                'Hubungi Pengawas ruang untuk membukanya. Waktu ujian tetap berjalan selama terkunci.',
            );
        }

        $terpakai = ExamAttempt::query()
            ->where('exam_participant_id', $peserta->id)
            ->whereIn('status', [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA])
            ->count();

        if ($terpakai >= $batas) {
            return Kelayakan::tolak(
                'Anda sudah memakai seluruh kesempatan ujian ini ('.$batas.'×).',
                'Hubungi Admin sekolah bila menurut Anda ini keliru.',
            );
        }

        return null;
    }

    public function attemptBerjalan(ExamParticipant $peserta): ?ExamAttempt
    {
        return ExamAttempt::query()
            ->where('exam_participant_id', $peserta->id)
            ->where('status', ExamAttempt::STATUS_BERJALAN)
            ->orderByDesc('attempt_number')
            ->first();
    }
}
