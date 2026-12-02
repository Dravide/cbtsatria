<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_blueprints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('question_package_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->string('kurikulum', 40)->default('merdeka');
            $table->string('gaya_indikator', 40)->default('abcd');
            $table->string('judul_asesmen', 255)->nullable();
            $table->string('tahun_pelajaran', 40)->nullable();
            $table->string('alokasi_waktu', 60)->nullable();
            $table->string('nama_penyusun', 120)->nullable();
            $table->string('nip_penyusun', 60)->nullable();
            $table->string('nama_pengetahui', 120)->nullable();
            $table->string('nip_pengetahui', 60)->nullable();
            $table->string('jabatan_pengetahui', 120)->default('Kepala Sekolah');
            $table->text('arahan_cp')->nullable();
            $table->boolean('sertakan_kunci')->default(false);

            $table->string('package_hash', 64)->nullable();
            $table->string('model_ai', 120)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'question_package_id'], 'kisi_paket_unik');
            $table->unique(['school_id', 'id']);

            $table->foreign(['school_id', 'question_package_id'], 'fk_kisi_paket')
                ->references(['school_id', 'id'])->on('question_packages')->cascadeOnDelete();

            $table->foreign('created_by', 'fk_kisi_pembuat')
                ->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('question_blueprint_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('question_blueprint_id');
            $table->unsignedBigInteger('question_id');

            $table->text('cp_kd');
            $table->string('materi_pokok', 255);
            $table->text('indikator_soal');
            $table->string('level_kognitif', 16)->default('L2');
            $table->string('dimensi_kognitif', 16)->nullable();
            $table->string('kunci_singkat', 255)->nullable();
            $table->boolean('edited_manually')->default(false);
            $table->boolean('verified')->default(false);
            $table->string('source_fingerprint', 40)->nullable();
            $table->timestamps();

            $table->unique(
                ['school_id', 'question_blueprint_id', 'question_id'],
                'kisi_butir_unik',
            );

            $table->foreign(['school_id', 'question_blueprint_id'], 'fk_kisi_butir_induk')
                ->references(['school_id', 'id'])->on('question_blueprints')->cascadeOnDelete();

            $table->foreign(['school_id', 'question_id'], 'fk_kisi_butir_soal')
                ->references(['school_id', 'id'])->on('questions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_blueprint_items');
        Schema::dropIfExists('question_blueprints');
    }
};
