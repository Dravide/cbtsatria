<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks komposit tambahan untuk kueri berfrekuensi tinggi saat ujian berlangsung:
 * penjadwal status event/sesi, beranda/jadwal siswa, monitoring ruang, dan kehadiran.
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> */
    private const INDEKS = [
        'school_events' => [
            'event_jadwal_status_idx' => ['status', 'start_at', 'end_at'],
        ],
        'exam_sessions' => [
            'sesi_kedaluwarsa_idx' => ['status', 'hard_end_at'],
            'sesi_sekolah_jadwal_idx' => ['school_id', 'status', 'access_opens_at'],
        ],
        'exam_participants' => [
            'peserta_siswa_status_idx' => ['school_id', 'student_id', 'status'],
            'peserta_ruang_status_idx' => ['school_id', 'exam_session_room_id', 'status'],
            'peserta_siswa_idx' => ['student_id'],
        ],
        'exam_attempts' => [
            'attempt_status_denyut_idx' => ['school_id', 'status', 'last_heartbeat_at'],
            'attempt_peserta_idx' => ['exam_participant_id', 'attempt_number'],
        ],
        'attendance_records' => [
            'kehadiran_peserta_idx' => ['exam_participant_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEKS as $tabel => $daftar) {
            foreach ($daftar as $nama => $kolom) {
                if (Schema::hasIndex($tabel, $nama) || Schema::hasIndex($tabel, $kolom)) {
                    continue;
                }

                Schema::table($tabel, function (Blueprint $table) use ($kolom, $nama): void {
                    $table->index($kolom, $nama);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEKS, true) as $tabel => $daftar) {
            foreach (array_reverse(array_keys($daftar)) as $nama) {
                if (! Schema::hasIndex($tabel, $nama)) {
                    continue;
                }

                Schema::table($tabel, function (Blueprint $table) use ($nama): void {
                    $table->dropIndex($nama);
                });
            }
        }
    }
};
