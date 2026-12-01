<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_questions', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_questions', 'question_package_id')) {
                $table->unsignedBigInteger('question_package_id')->nullable()->after('exam_id');
            }

            if (! Schema::hasColumn('exam_questions', 'grade_level')) {
                $table->string('grade_level', 20)->nullable()->after('question_package_id');
            }
        });

        // Backfill data lama dari ujian & mapelnya sebelum membuat indeks unik baru.
        $exams = DB::table('exams')
            ->leftJoin('subjects', 'subjects.id', '=', 'exams.subject_id')
            ->select('exams.id', 'exams.question_package_id', 'subjects.grade_level')
            ->get();

        foreach ($exams as $exam) {
            if ($exam->question_package_id !== null) {
                DB::table('exam_questions')
                    ->where('exam_id', $exam->id)
                    ->whereNull('question_package_id')
                    ->update(['question_package_id' => (int) $exam->question_package_id]);
            }

            if ($exam->grade_level !== null && trim((string) $exam->grade_level) !== '') {
                DB::table('exam_questions')
                    ->where('exam_id', $exam->id)
                    ->whereNull('grade_level')
                    ->update(['grade_level' => trim((string) $exam->grade_level)]);
            }
        }

        // Buat indeks baru yang diawali (school_id, exam_id) lebih dulu agar FK tidak error saat dropUnique.
        Schema::table('exam_questions', function (Blueprint $table) {
            $table->index(['school_id', 'exam_id', 'grade_level'], 'ujian_tingkat_idx');
            $table->unique(['school_id', 'exam_id', 'question_package_id', 'position'], 'ujian_paket_butir_unik');
        });

        Schema::table('exam_questions', function (Blueprint $table) {
            $table->dropUnique('ujian_butir_unik');
        });
    }

    public function down(): void
    {
        Schema::table('exam_questions', function (Blueprint $table) {
            $table->unique(['school_id', 'exam_id', 'position'], 'ujian_butir_unik');
        });

        Schema::table('exam_questions', function (Blueprint $table) {
            $table->dropUnique('ujian_paket_butir_unik');
            $table->dropIndex('ujian_tingkat_idx');
        });

        Schema::table('exam_questions', function (Blueprint $table) {
            if (Schema::hasColumn('exam_questions', 'grade_level')) {
                $table->dropColumn('grade_level');
            }

            if (Schema::hasColumn('exam_questions', 'question_package_id')) {
                $table->dropColumn('question_package_id');
            }
        });
    }
};
