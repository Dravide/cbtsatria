<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Identity\Models\TeacherProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionBlueprint;
use App\Domain\Question\Models\QuestionBlueprintItem;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\PengaturanAi;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->sekolahLain = School::factory()->create();

    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();
    $this->mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'MTK',
        'name' => 'Matematika',
    ]);
    $this->mapelLain = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'BIO',
        'name' => 'Biologi',
    ]);
    $this->kelas = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
    ]);

    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'name' => 'Rina Kurniawati',
        'username' => 'guru.kisi',
    ]);
    $this->guruMapelLain = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.bio',
    ]);
    $this->siswa = User::factory()->siswa()->untukSekolah($this->sekolah)->create([
        'username' => 'siswa.kisi',
    ]);

    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'teacher_id' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'class_id' => $this->kelas->id,
    ]);
    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'teacher_id' => $this->guruMapelLain->id,
        'subject_id' => $this->mapelLain->id,
        'class_id' => $this->kelas->id,
    ]);

    PengaturanAi::factory()->create([
        'school_id' => $this->sekolah->id,
        'base_url' => 'https://api.contoh.test/v1/',
        'model' => 'model-contoh',
        'api_key_encrypted' => Crypt::encryptString('sk-rahasia-kisi'),
        'aktif' => true,
    ]);

    $this->paket = QuestionPackage::factory()->create([
        'school_id' => $this->sekolah->id,
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'PKT-MTK-01',
        'name' => 'SAS Matematika Kelas X',
        'grade_level' => 'X',
    ]);

    $this->soal1 = Question::factory()->untukSekolah($this->sekolah)->create([
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'MTK-001',
        'question_type' => JenisSoal::PilihanGanda,
        'difficulty' => 'sedang',
        'prompt_json' => ['teks' => 'Tentukan akar-akar persamaan kuadrat x^2 - 5x + 6 = 0.'],
        'answer_key_json' => ['kunci' => 'a'],
        'scoring_config_json' => ['bobot' => 2],
    ]);
    $this->soal2 = Question::factory()->untukSekolah($this->sekolah)->create([
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'MTK-002',
        'question_type' => JenisSoal::Uraian,
        'difficulty' => 'sulit',
        'prompt_json' => ['teks' => 'Bandingkan konsistensi dua kelompok data nilai ulangan.'],
        'scoring_config_json' => ['bobot' => 8],
    ]);

    QuestionPackageItem::query()->create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'question_id' => $this->soal1->id,
        'position' => 1,
    ]);
    QuestionPackageItem::query()->create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'question_id' => $this->soal2->id,
        'position' => 2,
    ]);
});

it('menampilkan laman unduh kisi-kisi bagi guru mapel dan menolak siswa', function () {
    app(SchoolResolver::class)->forget();
    $this->actingAs($this->guru)
        ->get('/guru/unduh-kisi-kisi')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/UnduhKisiKisi/Index')
            ->has('paket_opsi', 1)
            ->where('aktif.paket.id', $this->paket->id)
            ->where('aktif.paket.jumlah_butir', 2)
            ->where('aktif.paket.total_bobot', 10));

    app(SchoolResolver::class)->forget();
    $this->actingAs($this->siswa)
        ->get('/guru/unduh-kisi-kisi')
        ->assertForbidden();
});

it('mengusulkan arahan CP/TP otomatis via AI dan mengurangi kuota AI guru', function () {
    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'arahan_cp' => 'Elemen Aljabar (Persamaan Kuadrat) dan Analisis Data (Ukuran Penyebaran).',
                    ]),
                ],
            ]],
        ], 200),
    ]);

    app(SchoolResolver::class)->forget();
    $this->actingAs($this->guru)
        ->postJson("/guru/unduh-kisi-kisi/{$this->paket->id}/usulkan-cp", [
            'kurikulum' => 'merdeka',
        ])
        ->assertOk()
        ->assertJsonPath('arahan_cp', 'Elemen Aljabar (Persamaan Kuadrat) dan Analisis Data (Ukuran Penyebaran).');

    $profil = TeacherProfile::untukGuru($this->guru->fresh());
    expect($profil->ai_used)->toBe(1);
});

it('menyusun kisi-kisi AI, menjaga editan manual saat sinkron butir baru, serta mengekspor PDF dan Excel', function () {
    $soal3 = Question::factory()->untukSekolah($this->sekolah)->create([
        'created_by' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'code' => 'MTK-003',
        'question_type' => JenisSoal::IsianSingkat,
        'prompt_json' => ['teks' => 'Nilai gradien garis y = 3x + 5 adalah ...'],
        'scoring_config_json' => ['bobot' => 2],
    ]);

    Http::fakeSequence('*/chat/completions')
        ->push([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'items' => [
                            [
                                'question_id' => $this->soal1->id,
                                'cp_kd' => 'Elemen Aljabar: Menyelesaikan persamaan kuadrat.',
                                'materi_pokok' => 'Persamaan Kuadrat',
                                'indikator_soal' => 'Disajikan persamaan kuadrat, peserta didik dapat menentukan akar-akarnya.',
                                'level_kognitif' => 'L2',
                                'dimensi_kognitif' => 'C3',
                                'kunci_singkat' => 'A',
                            ],
                            [
                                'question_id' => $this->soal2->id,
                                'cp_kd' => 'Elemen Analisis Data: Mengevaluasi ukuran penyebaran.',
                                'materi_pokok' => 'Statistika',
                                'indikator_soal' => 'Disajikan data dua kelas, peserta didik dapat membandingkan konsistensi data.',
                                'level_kognitif' => 'L3',
                                'dimensi_kognitif' => 'C4',
                                'kunci_singkat' => 'Simpangan baku lebih kecil',
                            ],
                        ],
                    ]),
                ],
            ]],
        ], 200)
        ->push([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'items' => [[
                            'question_id' => $soal3->id,
                            'cp_kd' => 'Elemen Aljabar: Persamaan Garis Lurus',
                            'materi_pokok' => 'Gradien Garis',
                            'indikator_soal' => 'Peserta didik dapat menentukan gradien garis lurus.',
                            'level_kognitif' => 'L1',
                            'dimensi_kognitif' => 'C2',
                            'kunci_singkat' => '3',
                        ]],
                    ]),
                ],
            ]],
        ], 200);

    app(SchoolResolver::class)->forget();
    $this->actingAs($this->guru)
        ->postJson("/guru/unduh-kisi-kisi/{$this->paket->id}/generate", [
            'mode' => 'semua',
            'kurikulum' => 'merdeka',
            'gaya_indikator' => 'abcd',
            'judul_asesmen' => 'SAS GENAP',
            'alokasi_waktu' => '90 Menit',
            'nama_penyusun' => 'Rina Kurniawati, S.Pd.',
            'nama_pengetahui' => 'Drs. Ahmad Fauzi',
            'jabatan_pengetahui' => 'Kepala Sekolah',
            'sertakan_kunci' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.sync.sinkron', true)
        ->assertJsonPath('data.rows.0.materi_pokok', 'Persamaan Kuadrat')
        ->assertJsonPath('data.rows.1.level_kognitif', 'L3');

    $blueprint = QuestionBlueprint::query()->where('question_package_id', $this->paket->id)->firstOrFail();

    // Guru menyunting soal 1 secara manual lalu menyimpan.
    app(SchoolResolver::class)->forget();
    $this->actingAs($this->guru)
        ->put("/guru/unduh-kisi-kisi/{$this->paket->id}", [
            'kurikulum' => 'merdeka',
            'gaya_indikator' => 'abcd',
            'judul_asesmen' => 'SAS GENAP',
            'alokasi_waktu' => '90 Menit',
            'nama_penyusun' => 'Rina Kurniawati, S.Pd.',
            'nama_pengetahui' => 'Drs. Ahmad Fauzi',
            'jabatan_pengetahui' => 'Kepala Sekolah',
            'sertakan_kunci' => true,
            'items' => [
                [
                    'question_id' => $this->soal1->id,
                    'cp_kd' => 'CP Suntingan Guru',
                    'materi_pokok' => 'Persamaan Kuadrat (Revisi)',
                    'indikator_soal' => 'Indikator hasil revisi guru.',
                    'level_kognitif' => 'L1',
                    'dimensi_kognitif' => 'C2',
                    'kunci_singkat' => 'A',
                    'verified' => true,
                ],
            ],
        ])
        ->assertRedirect();

    expect(
        QuestionBlueprintItem::query()
            ->where('question_blueprint_id', $blueprint->id)
            ->where('question_id', $this->soal1->id)
            ->firstOrFail()
            ->edited_manually,
    )->toBeTrue();

    // Tambah soal ke-3 ke paket dan sinkronkan `baru_saja` -> soal 1 manual tetap aman.
    QuestionPackageItem::query()->create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $this->paket->id,
        'question_id' => $soal3->id,
        'position' => 3,
    ]);

    $this->actingAs($this->guru)
        ->postJson("/guru/unduh-kisi-kisi/{$this->paket->id}/generate", [
            'mode' => 'baru_saja',
            'kurikulum' => 'merdeka',
            'gaya_indikator' => 'abcd',
            'sertakan_kunci' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.rows.0.cp_kd', 'CP Suntingan Guru')
        ->assertJsonPath('data.rows.2.materi_pokok', 'Gradien Garis')
        ->assertJsonPath('data.sync.sinkron', true);

    // Uji unduh PDF & Excel.
    $pdfRes = $this->actingAs($this->guru)
        ->get("/guru/unduh-kisi-kisi/{$this->paket->id}/pdf")
        ->assertOk();
    expect(strtolower((string) $pdfRes->headers->get('content-type')))->toContain('application/pdf');

    $xlsxRes = $this->actingAs($this->guru)
        ->get("/guru/unduh-kisi-kisi/{$this->paket->id}/excel")
        ->assertOk();
    expect(strtolower((string) $xlsxRes->headers->get('content-type')))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('menolak guru mapel lain dan sekolah lain', function () {
    app(SchoolResolver::class)->forget();
    $this->actingAs($this->guruMapelLain)
        ->get("/guru/unduh-kisi-kisi/{$this->paket->id}/pdf")
        ->assertForbidden();

    $guruSekolahLain = User::factory()->guru()->untukSekolah($this->sekolahLain)->create([
        'username' => 'guru.sekolah.lain',
    ]);
    app(SchoolResolver::class)->forget();
    $this->actingAs($guruSekolahLain)
        ->get("/guru/unduh-kisi-kisi/{$this->paket->id}/pdf")
        ->assertNotFound();
});
