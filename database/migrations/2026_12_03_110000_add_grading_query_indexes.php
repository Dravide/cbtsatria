<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks tambahan untuk antrean koreksi uraian & klinik remedial agar
 * tidak memindai seluruh baris `attempt_questions` / `student_answers`.
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> */
    private const INDEKS = [
        'exam_questions' => [
            'soal_ujian_jenis_idx' => ['school_id', 'exam_id', 'jenis'],
        ],
        'attempt_questions' => [
            'attempt_soal_ujian_idx' => ['school_id', 'exam_question_id'],
        ],
        'event_participants' => [
            'event_peserta_kelas_idx' => ['school_id', 'class_id'],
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
