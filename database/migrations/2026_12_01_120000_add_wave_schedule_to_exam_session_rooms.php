<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_session_rooms', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_session_rooms', 'wave_number')) {
                $table->unsignedSmallInteger('wave_number')->nullable()->after('capacity_override');
            }

            if (! Schema::hasColumn('exam_session_rooms', 'access_opens_at')) {
                $table->timestamp('access_opens_at')->nullable()->after('wave_number');
            }

            if (! Schema::hasColumn('exam_session_rooms', 'access_closes_at')) {
                $table->timestamp('access_closes_at')->nullable()->after('access_opens_at');
            }

            if (! Schema::hasColumn('exam_session_rooms', 'hard_end_at')) {
                $table->timestamp('hard_end_at')->nullable()->after('access_closes_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('exam_session_rooms', function (Blueprint $table) {
            foreach (['hard_end_at', 'access_closes_at', 'access_opens_at', 'wave_number'] as $kolom) {
                if (Schema::hasColumn('exam_session_rooms', $kolom)) {
                    $table->dropColumn($kolom);
                }
            }
        });
    }
};
