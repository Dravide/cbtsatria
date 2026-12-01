<?php

use App\Domain\Academic\Models\Subject;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Models\PackagePreviewSession;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionMedia;
use App\Domain\Question\Models\QuestionOption;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Storage::fake('local');

    $this->sekolah = School::factory()->create();
    $this->lain = School::factory()->create();

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create();
    $this->adminLain = User::factory()->admin()->untukSekolah($this->lain)->create();
    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();

    $this->mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'MTK',
        'name' => 'Matematika',
        'grade_level' => 'X',
    ]);

    $this->paket = QuestionPackage::factory()->oleh($this->guru, $this->mapel)->siap()->create([
        'code' => 'PKT-MTK-01',
        'name' => 'PAS Matematika X',
        'grade_level' => 'X',
    ]);

    $this->soal = Question::factory()
        ->oleh($this->guru, $this->mapel)
        ->berjenis(JenisSoal::PilihanGanda)
        ->create([
            'prompt_json' => ['teks' => '<p>Hitung nilai $\\frac{x^2 - 1}{x - 1}$ untuk $x = 3$.</p>'],
            'answer_key_json' => ['kunci' => 'a'],
            'explanation_json' => ['teks' => '<p>Faktorkan pembilang.</p>'],
        ]);

    $this->opsiA = QuestionOption::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $this->soal->id,
        'option_key' => 'a',
        'content_json' => ['teks' => '<p>4</p>'],
        'is_correct' => true,
        'position' => 0,
    ]);

    $jalurMedia = 'soal/demo/grafik.png';
    Storage::disk('local')->put($jalurMedia, 'fake-png-content');

    $this->mediaSoal = QuestionMedia::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $this->soal->id,
        'option_id' => null,
        'media_type' => 'image',
        'storage_path' => $jalurMedia,
        'mime_type' => 'image/png',
        'nama_asli' => 'grafik.png',
        'ukuran' => 16,
    ]);

    QuestionPackageItem::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'question_id' => $this->soal->id,
        'position' => 1,
        'points_override' => 2.5,
    ]);
});

it('mengizinkan admin membuat dan mendaftar URL acak pratinjau siswa sementara', function () {
    app(SchoolResolver::class)->forget();

    $res = $this->actingAs($this->admin)
        ->postJson("/admin/bank-soal/paket/{$this->paket->id}/pratinjau-siswa", [
            'duration_minutes' => 45,
            'shuffle_questions' => true,
        ])
        ->assertCreated();

    $token = $res->json('sesi.token');

    expect($token)->toBeString()->toHaveLength(32)
        ->and($res->json('sesi.duration_minutes'))->toBe(45)
        ->and($res->json('sesi.shuffle_questions'))->toBeTrue()
        ->and($res->json('daftar'))->toHaveCount(1);

    $this->actingAs($this->admin)
        ->getJson("/admin/bank-soal/paket/{$this->paket->id}/pratinjau-siswa")
        ->assertOk()
        ->assertJsonCount(1, 'daftar');
});

it('menampilkan laman pengerjaan siswa nyata beserta rumus dan media tanpa kunci via URL acak', function () {
    $sesi = PackagePreviewSession::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'created_by' => $this->admin->id,
        'token' => str_repeat('a1B2', 8),
        'duration_minutes' => 30,
        'shuffle_questions' => false,
        'expires_at' => now()->addMinutes(30),
    ]);

    // Dapat dibuka tanpa login (misal di ponsel / browser lain untuk uji tampilan).
    $this->get("/pratinjau-siswa/{$sesi->token}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/Kerjakan')
            ->where('mode_pratinjau.token', $sesi->token)
            ->where('mode_pratinjau.paket_nama', 'PAS Matematika X')
            ->where('mode_pratinjau.tingkat', 'Tingkat X')
            ->where('wajib_layar_penuh', false)
            ->has('butir', 1)
            ->where('butir.0.bobot', 2.5)
            ->where('butir.0.media.0.url', "/pratinjau-siswa/{$sesi->token}/media/{$this->mediaSoal->id}")
            ->missing('butir.0.kunci')
            ->missing('butir.0.rubrik')
            ->missing('butir.0.pembahasan'));

    // Streaming media berhasil selama sesi aktif.
    $this->get("/pratinjau-siswa/{$sesi->token}/media/{$this->mediaSoal->id}")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    // Status JSON mengonfirmasi tautan aktif.
    $this->getJson("/pratinjau-siswa/{$sesi->token}/status")
        ->assertOk()
        ->assertJsonPath('aktif', true);
});

it('menolak akses laman, status, dan media dengan 410 setelah sesi habis atau dimatikan', function () {
    app(SchoolResolver::class)->forget();

    $sesi = PackagePreviewSession::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'created_by' => $this->admin->id,
        'token' => 'sesiAktifLaluDimatikan1234567890',
        'duration_minutes' => 15,
        'shuffle_questions' => false,
        'expires_at' => now()->addMinutes(15),
    ]);

    // Admin mematikan paksa sesi pratinjau.
    $this->actingAs($this->admin)
        ->postJson("/admin/bank-soal/pratinjau-siswa/{$sesi->id}/matikan")
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(0, 'daftar');

    $this->get("/pratinjau-siswa/{$sesi->token}")
        ->assertStatus(410)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/PratinjauBerakhir'));

    $this->get("/pratinjau-siswa/{$sesi->token}/media/{$this->mediaSoal->id}")
        ->assertStatus(410);

    $this->getJson("/pratinjau-siswa/{$sesi->token}/status")
        ->assertStatus(410)
        ->assertJsonPath('aktif', false);

    // Sesi yang melewati expires_at juga mati otomatis.
    $kedaluwarsa = PackagePreviewSession::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'created_by' => $this->admin->id,
        'token' => 'sesiKedaluwarsa123456789012345678',
        'duration_minutes' => 15,
        'shuffle_questions' => false,
        'expires_at' => now()->subMinute(),
    ]);

    $this->get("/pratinjau-siswa/{$kedaluwarsa->token}")
        ->assertStatus(410)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/PratinjauBerakhir'));
});

it('mencegah media paket lain dan akses admin sekolah lain', function () {
    $soalLain = Question::factory()->oleh($this->guru, $this->mapel)->create();
    Storage::disk('local')->put('soal/demo/rahasia.png', 'secret');
    $mediaLain = QuestionMedia::create([
        'school_id' => $this->sekolah->id,
        'question_id' => $soalLain->id,
        'media_type' => 'image',
        'storage_path' => 'soal/demo/rahasia.png',
        'mime_type' => 'image/png',
        'nama_asli' => 'rahasia.png',
        'ukuran' => 6,
    ]);

    $sesi = PackagePreviewSession::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'created_by' => $this->admin->id,
        'token' => 'tokenCekMediaLintasSoal123456789',
        'duration_minutes' => 30,
        'shuffle_questions' => false,
        'expires_at' => now()->addMinutes(30),
    ]);

    // Soal di luar paket tidak boleh bisa diakses lewat token paket ini.
    $this->get("/pratinjau-siswa/{$sesi->token}/media/{$mediaLain->id}")
        ->assertNotFound();

    // Admin sekolah lain tidak bisa membuat atau mematikan sesi sekolah ini.
    app(SchoolResolver::class)->forget();

    $this->actingAs($this->adminLain)
        ->postJson("/admin/bank-soal/paket/{$this->paket->id}/pratinjau-siswa", [
            'duration_minutes' => 15,
        ])
        ->assertNotFound();

    $this->actingAs($this->adminLain)
        ->postJson("/admin/bank-soal/pratinjau-siswa/{$sesi->id}/matikan")
        ->assertNotFound();
});
