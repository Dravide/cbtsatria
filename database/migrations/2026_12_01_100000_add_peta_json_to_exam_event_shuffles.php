<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_event_shuffles', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_event_shuffles', 'peta_json')) {
                $table->json('peta_json')->nullable()->after('peserta');
            }
        });

        // Pulihkan peta student_id -> event_room_id untuk event yang sudah disebar/dikunci.
        $shuffles = DB::table('exam_event_shuffles')->get(['id', 'event_id']);

        foreach ($shuffles as $shuffle) {
            $baris = DB::table('exam_participants')
                ->join('exams', 'exams.id', '=', 'exam_participants.exam_id')
                ->join('exam_session_rooms', 'exam_session_rooms.id', '=', 'exam_participants.exam_session_room_id')
                ->where('exams.event_id', $shuffle->event_id)
                ->where('exam_participants.status', 'terdaftar')
                ->whereNotNull('exam_participants.exam_session_room_id')
                ->orderBy('exam_participants.id')
                ->get(['exam_participants.student_id', 'exam_session_rooms.event_room_id']);

            if ($baris->isEmpty()) {
                continue;
            }

            $peta = [];

            foreach ($baris as $b) {
                $sid = (int) $b->student_id;

                if (! isset($peta[$sid])) {
                    $peta[$sid] = (int) $b->event_room_id;
                }
            }

            DB::table('exam_event_shuffles')
                ->where('id', $shuffle->id)
                ->update(['peta_json' => json_encode($peta)]);
        }
    }

    public function down(): void
    {
        Schema::table('exam_event_shuffles', function (Blueprint $table) {
            if (Schema::hasColumn('exam_event_shuffles', 'peta_json')) {
                $table->dropColumn('peta_json');
            }
        });
    }
};
