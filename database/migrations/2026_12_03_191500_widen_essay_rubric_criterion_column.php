<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('essay_rubric_criteria', function (Blueprint $table) {
            $table->text('criterion')->change();
        });
    }

    public function down(): void
    {
        Schema::table('essay_rubric_criteria', function (Blueprint $table) {
            $table->string('criterion', 255)->change();
        });
    }
};
