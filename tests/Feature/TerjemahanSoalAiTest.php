<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Identity\Models\StudentProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\PengaturanAi;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();
    $this->semester = Semester::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'Ganjil',
    ]);
    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.terjemah',
    ]);
});

it('mengizinkan admin mengatur bahasa terjemahan siswa khusus dan mengembalikannya ke reguler', function () {
    $siswa = User::factory()->siswa()->untukSekolah($this->sekolah)->create([
        'name' => 'Ahmad Arab',
        'username' => 'ahmad.arab',
    ]);
    StudentProfile::create([
        'school_id' => $this->sekolah->id,
        'user_id' => $siswa->id,
        'nis' => '2026001',
    ]);

    app(SchoolResolver::class)->forget();

    $this->actingAs($this->admin)
        ->put("/admin/pengguna/{$siswa->id}", [
            'name' => 'Ahmad Arab',
            'nis' => '2026001',
            'is_active' => true,
            'preferred_language' => 'ar',
        ])
        ->assertRedirect();

    expect($siswa->fresh()->studentProfile?->preferred_language)->toBe('ar');

    $this->actingAs($this->admin)
        ->put("/admin/pengguna/{$siswa->id}", [
            'name' => 'Ahmad Arab',
            'nis' => '2026001',
            'is_active' => true,
            'preferred_language' => '',
        ])
        ->assertRedirect();

    expect($siswa->fresh()->studentProfile?->preferred_language)->toBeNull();
});

it('menampilkan tombol terjemahan hanya untuk siswa khusus dan menerjemahkan soal via AI sekolah', function () {
    PengaturanAi::factory()->create([
        'school_id' => $this->sekolah->id,
        'base_url' => 'https://api.contoh.test/v1/',
        'model' => 'model-contoh',
        'api_key_encrypted' => Crypt::encryptString('sk-rahasia-terjemah'),
        'aktif' => true,
    ]);

    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    [$siswaKhusus, $siswaReguler] = $paket['siswa'];
    [$pesertaKhusus, $pesertaReguler] = $paket['peserta'];
    $ruang = $paket['ruang']->first();

    verifikasiHadir($this, $paket['pengawas'], $ruang, $pesertaKhusus);
    verifikasiHadir($this, $paket['pengawas'], $ruang, $pesertaReguler);

    StudentProfile::updateOrCreate(
        ['user_id' => $siswaKhusus->id],
        ['school_id' => $this->sekolah->id, 'preferred_language' => 'ar'],
    );
    StudentProfile::updateOrCreate(
        ['user_id' => $siswaReguler->id],
        ['school_id' => $this->sekolah->id, 'preferred_language' => null],
    );

    // Mulai ujian untuk kedua siswa lewat gerbang.
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswaReguler)
        ->post("/siswa/ujian/{$pesertaReguler->id}/gerbang", ['token' => $paket['token']])
        ->assertRedirect("/siswa/ujian/{$pesertaReguler->id}/kerjakan");

    $this->actingAs($siswaReguler)
        ->get("/siswa/ujian/{$pesertaReguler->id}/kerjakan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/Kerjakan')
            ->where('terjemahan', null));

    $attemptReguler = ExamAttempt::where('exam_participant_id', $pesertaReguler->id)->firstOrFail();
    $butirReguler = AttemptQuestion::where('exam_attempt_id', $attemptReguler->id)->firstOrFail();

    $this->actingAs($siswaReguler)
        ->postJson("/siswa/ujian/{$pesertaReguler->id}/butir/{$butirReguler->id}/terjemahkan")
        ->assertForbidden();

    // Siswa khusus (Arab) mendapat prop terjemahan dan bisa menerjemahkan soal.
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswaKhusus)
        ->post("/siswa/ujian/{$pesertaKhusus->id}/gerbang", ['token' => $paket['token']])
        ->assertRedirect("/siswa/ujian/{$pesertaKhusus->id}/kerjakan");

    $this->actingAs($siswaKhusus)
        ->get("/siswa/ujian/{$pesertaKhusus->id}/kerjakan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/Kerjakan')
            ->where('terjemahan.kode', 'ar')
            ->where('terjemahan.rtl', true));

    $attemptKhusus = ExamAttempt::where('exam_participant_id', $pesertaKhusus->id)->firstOrFail();
    $butirKhusus = AttemptQuestion::where('exam_attempt_id', $attemptKhusus->id)->firstOrFail();

    Cache::flush();

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'content' => json_encode([
                        'soal' => '<p>ما هي عاصمة إندونيسيا؟</p>',
                        'opsi' => [
                            'A' => '<p>باندونغ</p>',
                            'B' => '<p>جاكرتا</p>',
                        ],
                        'butir' => [],
                    ], JSON_UNESCAPED_UNICODE),
                ],
            ]],
        ], 200),
    ]);

    $this->actingAs($siswaKhusus)
        ->postJson("/siswa/ujian/{$pesertaKhusus->id}/butir/{$butirKhusus->id}/terjemahkan")
        ->assertOk()
        ->assertJson([
            'bahasa' => 'ar',
            'rtl' => true,
            'soal' => '<p>ما هي عاصمة إندونيسيا؟</p>',
        ]);

    // Panggilan kedua memakai cache tanpa memanggil penyedia AI lagi.
    $this->actingAs($siswaKhusus)
        ->postJson("/siswa/ujian/{$pesertaKhusus->id}/butir/{$butirKhusus->id}/terjemahkan")
        ->assertOk();

    Http::assertSentCount(1);
});

it('mengembalikan pesan jelas saat AI sekolah belum diaktifkan', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswaKhusus] = $paket['siswa'];
    [$pesertaKhusus] = $paket['peserta'];

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang']->first(), $pesertaKhusus);

    StudentProfile::updateOrCreate(
        ['user_id' => $siswaKhusus->id],
        ['school_id' => $this->sekolah->id, 'preferred_language' => 'ar'],
    );

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswaKhusus)
        ->post("/siswa/ujian/{$pesertaKhusus->id}/gerbang", ['token' => $paket['token']])
        ->assertRedirect("/siswa/ujian/{$pesertaKhusus->id}/kerjakan");

    $attempt = ExamAttempt::where('exam_participant_id', $pesertaKhusus->id)->firstOrFail();
    $butir = AttemptQuestion::where('exam_attempt_id', $attempt->id)->firstOrFail();

    $this->actingAs($siswaKhusus)
        ->postJson("/siswa/ujian/{$pesertaKhusus->id}/butir/{$butir->id}/terjemahkan")
        ->assertStatus(422)
        ->assertJsonStructure(['pesan']);
});
