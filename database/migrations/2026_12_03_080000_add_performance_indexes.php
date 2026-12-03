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
    public function up(): void
    {
        Schema::table('school_events', function (Blueprint $table) {
            $table->index(['status', 'start_at', 'end_at'], 'event_jadwal_status_idx');
        });

        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->index(['status', 'hard_end_at'], 'sesi_kedaluwarsa_idx');
            $table->index(['school_id', 'status', 'access_opens_at'], 'sesi_sekolah_jadwal_idx');
        });

        Schema::table('exam_participants', function (Blueprint $table) {
            $table->index(['school_id', 'student_id', 'status'], 'peserta_siswa_status_idx');
            $table->index(['school_id', 'exam_session_room_id', 'status'], 'peserta_ruang_status_idx');
            $table->index(['student_id'], 'peserta_siswa_idx');
        });

        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->index(['school_id', 'status', 'last_heartbeat_at'], 'attempt_status_denyut_idx');
            $table->index(['exam_participant_id', 'attempt_number'], 'attempt_peserta_idx');
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->index(['exam_participant_id'], 'kehadiran_peserta_idx');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex('kehadiran_peserta_idx');
        });

        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->dropIndex('attempt_peserta_idx');
            $table->dropIndex('attempt_status_denyut_idx');
        });

        Schema::table('exam_participants', function (Blueprint $table) {
            $table->dropIndex('peserta_siswa_idx');
            $table->dropIndex('peserta_ruang_status_idx');
            $table->dropIndex('peserta_siswa_status_idx');
        });

        Schema::table('exam_sessions', function (Blueprint $table) {
            $table->dropIndex('sesi_sekolah_jadwal_idx');
            $table->dropIndex('sesi_kedaluwarsa_idx');
        });

        Schema::table('school_events', function (Blueprint $table) {
            $table->dropIndex('event_jadwal_status_idx');
        });
    }
};
