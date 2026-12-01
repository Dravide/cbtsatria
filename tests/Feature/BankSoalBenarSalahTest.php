<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();
    $this->mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'BIN',
        'name' => 'Bahasa Indonesia',
    ]);
    $this->kelas = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
    ]);
    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.bs',
    ]);

    TeachingAssignment::create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'class_id' => $this->kelas->id,
        'subject_id' => $this->mapel->id,
        'teacher_id' => $this->guru->id,
    ]);
});

it('langsung menyimpan soal benar salah dengan jawaban salah tanpa media gambar', function () {
    app(SchoolResolver::class)->forget();

    $this->actingAs($this->guru)
        ->post('/guru/bank-soal', [
            'subject_id' => $this->mapel->id,
            'title' => 'Pernyataan salah tanpa gambar',
            'question_type' => JenisSoal::BenarSalah->value,
            'difficulty' => 'sedang',
            'status' => 'draft',
            'prompt_json' => ['teks' => 'Ibu kota Indonesia adalah Bandung.'],
            'answer_key_json' => ['opsi' => ['s']],
            'scoring_config_json' => ['bobot' => 1],
            'opsi' => [
                ['option_key' => 'b', 'content_json' => ['teks' => 'Benar'], 'position' => 0],
                ['option_key' => 's', 'content_json' => ['teks' => 'Salah'], 'position' => 1],
            ],
            'media_draf' => [],
            'media_opsi_draf' => [],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $soal = Question::query()->where('title', 'Pernyataan salah tanpa gambar')->firstOrFail();

    expect($soal->question_type)->toBe(JenisSoal::BenarSalah)
        ->and($soal->answer_key_json)->toBe(['opsi' => ['s']])
        ->and($soal->options()->count())->toBe(2)
        ->and($soal->options()->where('option_key', 'b')->firstOrFail()->is_correct)->toBeFalse()
        ->and($soal->options()->where('option_key', 's')->firstOrFail()->is_correct)->toBeTrue();
});

it('langsung menyimpan soal benar salah dengan jawaban benar tanpa media gambar', function () {
    app(SchoolResolver::class)->forget();

    $this->actingAs($this->guru)
        ->post('/guru/bank-soal', [
            'subject_id' => $this->mapel->id,
            'title' => 'Pernyataan benar tanpa gambar',
            'question_type' => JenisSoal::BenarSalah->value,
            'difficulty' => 'mudah',
            'status' => 'draft',
            'prompt_json' => ['teks' => 'Matahari terbit di timur.'],
            'answer_key_json' => ['opsi' => ['b']],
            'scoring_config_json' => ['bobot' => 1],
            'opsi' => [
                ['option_key' => 'b', 'content_json' => ['teks' => 'Benar'], 'position' => 0],
                ['option_key' => 's', 'content_json' => ['teks' => 'Salah'], 'position' => 1],
            ],
            'media_draf' => [],
            'media_opsi_draf' => [],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $soal = Question::query()->where('title', 'Pernyataan benar tanpa gambar')->firstOrFail();

    expect($soal->answer_key_json)->toBe(['opsi' => ['b']])
        ->and($soal->options()->where('option_key', 'b')->firstOrFail()->is_correct)->toBeTrue()
        ->and($soal->options()->where('option_key', 's')->firstOrFail()->is_correct)->toBeFalse();
});

it('memberi pesan bahasa Indonesia bila teks pilihan kosong atau kunci tidak cocok opsi', function () {
    app(SchoolResolver::class)->forget();

    $this->actingAs($this->guru)
        ->post('/guru/bank-soal', [
            'subject_id' => $this->mapel->id,
            'title' => 'Opsi kosong',
            'question_type' => JenisSoal::BenarSalah->value,
            'prompt_json' => ['teks' => 'Teks soal'],
            'answer_key_json' => ['opsi' => ['s']],
            'opsi' => [
                ['option_key' => 'b', 'content_json' => ['teks' => ''], 'position' => 0],
                ['option_key' => 's', 'content_json' => ['teks' => 'Salah'], 'position' => 1],
            ],
        ])
        ->assertSessionHasErrors([
            'opsi.0.content_json.teks' => 'Teks setiap pilihan jawaban wajib diisi.',
        ]);

    $this->actingAs($this->guru)
        ->post('/guru/bank-soal', [
            'subject_id' => $this->mapel->id,
            'title' => 'Kunci tidak ada di opsi',
            'question_type' => JenisSoal::BenarSalah->value,
            'prompt_json' => ['teks' => 'Teks soal'],
            'answer_key_json' => ['opsi' => ['s']],
            'opsi' => [
                ['option_key' => 'a', 'content_json' => ['teks' => 'A'], 'position' => 0],
                ['option_key' => 'b', 'content_json' => ['teks' => 'B'], 'position' => 1],
            ],
        ])
        ->assertSessionHasErrors('kunci');
});
