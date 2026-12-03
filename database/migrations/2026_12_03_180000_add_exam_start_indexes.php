<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks tambahan untuk jalur kritis mulai ujian & beranda siswa:
 * mencegah full-table scan pada klausa OR `emergency_origin_room_id` di PetaKursiEvent.
 */
return new class extends Migration
{
    /** @var array<string, array<string, array<int, string>>> */
    private const INDEKS = [
        'exam_participants' => [
            'peserta_ruang_asal_darurat_idx' => ['school_id', 'emergency_origin_room_id', 'status'],
            'peserta_ruang_sesi_darurat_idx' => ['school_id', 'exam_session_room_id', 'emergency_origin_room_id', 'status'],
        ],
        'exam_session_rooms' => [
            'ruang_sesi_event_room_idx' => ['school_id', 'event_room_id'],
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
