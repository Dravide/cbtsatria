<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Attendance\Jobs\TerjemahkanSoalAi;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Attendance\Services\PenerjemahSoalAi;
use App\Domain\Event\Models\EventClass;
use App\Domain\Grading\Jobs\UsulkanKoreksiAi;
use App\Domain\Grading\Services\PenilaiUraianAi;
use App\Domain\Identity\Models\StudentProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Jobs\GenerateSoalAi;
use App\Domain\Question\Services\PenulisSoalAi;
use App\Domain\Tenancy\Models\PengaturanAi;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();
    $this->semester = Semester::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'Ganjil',
    ]);
    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.antrean.ai',
    ]);

    PengaturanAi::factory()->create([
        'school_id' => $this->sekolah->id,
        'base_url' => 'https://api.contoh.test/v1/',
        'model' => 'model-contoh',
        'api_key_encrypted' => Crypt::encryptString('sk-antrean-abcdef'),
        'aktif' => true,
        'batas_token' => 1500,
    ]);
});

it('mengantrekan generate soal AI dengan status 202 lalu menyelesaikan via polling status', function () {
    $mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'MAT',
        'name' => 'Matematika',
    ]);
    $kelas = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
    ]);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create(['username' => 'guru.queue.soal']);
    $guruLain = User::factory()->guru()->untukSekolah($this->sekolah)->create(['username' => 'guru.queue.lain']);

    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'teacher_id' => $guru->id,
        'subject_id' => $mapel->id,
        'class_id' => $kelas->id,
        'academic_year_id' => $this->tahun->id,
    ]);

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'content' => json_encode([
                        'judul' => 'Soal Antrean',
                        'pertanyaan' => '<p>Berapakah 2 + 3?</p>',
                        'pembahasan' => '<p>2 + 3 = 5.</p>',
                        'opsi' => [
                            ['kunci' => 'a', 'teks' => '4'],
                            ['kunci' => 'b', 'teks' => '5'],
                            ['kunci' => 'c', 'teks' => '6'],
                            ['kunci' => 'd', 'teks' => '7'],
                        ],
                        'kunci' => ['b'],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    Queue::fake();

    app(SchoolResolver::class)->forget();
    $res = $this->actingAs($guru)
        ->postJson('/guru/bank-soal/ai', [
            'subject_id' => $mapel->id,
            'jenis' => 'pilihan_ganda',
            'topik' => 'Penjumlahan bilangan bulat',
            'tingkat' => 'mudah',
            'jumlah' => 1,
        ])
        ->assertStatus(202)
        ->assertJsonStructure(['status', 'tugas_id', 'poll_url']);

    $tugasId = (string) $res->json('tugas_id');

    // Permintaan HTTP tidak menahan PHP-FPM: belum ada panggilan ke penyedia AI.
    Http::assertNothingSent();

    $jobDijadwalkan = null;
    Queue::assertPushed(GenerateSoalAi::class, function (GenerateSoalAi $job) use (&$jobDijadwalkan, $tugasId): bool {
        $jobDijadwalkan = $job;

        return $job->tugasId === $tugasId;
    });

    // Status sementara masih antre (202), dan tidak dapat dibaca guru lain (404).
    $this->actingAs($guru)
        ->getJson("/guru/bank-soal/ai/status/{$tugasId}")
        ->assertStatus(202)
        ->assertJson(['status' => 'antre']);

    app(SchoolResolver::class)->forget();
    $this->actingAs($guruLain)
        ->getJson("/guru/bank-soal/ai/status/{$tugasId}")
        ->assertNotFound();

    // Jalankan job layaknya worker antrean (tanpa konteks user HTTP).
    auth()->logout();
    app(SchoolResolver::class)->forget();
    $jobDijadwalkan->handle(app(PenulisSoalAi::class), app(SchoolResolver::class));

    app(SchoolResolver::class)->forget();
    $this->actingAs($guru)
        ->getJson("/guru/bank-soal/ai/status/{$tugasId}")
        ->assertOk()
        ->assertJson([
            'status' => 'selesai',
            'jenis' => 'pilihan_ganda',
            'judul' => 'Soal Antrean',
            'kunci' => ['b'],
        ]);
});

it('mengantrekan koreksi batch AI dengan status 202 lalu mengembalikan hasil lewat polling status', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    $ujian = $paket['ujian'];
    [$peserta] = $paket['peserta'];
    [$siswa] = $paket['siswa'];
    $kelas = EventClass::query()
        ->where('event_id', $ujian->event_id)
        ->firstOrFail();

    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create(['username' => 'guru.queue.koreksi']);
    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'teacher_id' => $guru->id,
        'subject_id' => $ujian->subject_id,
        'class_id' => $kelas->class_id,
        'academic_year_id' => $this->tahun->id,
    ]);

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta);
    mulaiAttempt($this, $siswa, $peserta, $paket['token']);

    $attempt = attemptBerjalan($peserta);
    $butirUraian = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt->id)
        ->whereHas('soal', fn ($s) => $s->where('jenis', JenisSoal::Uraian->value))
        ->firstOrFail();

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa)
        ->postJson("/siswa/ujian/{$peserta->id}/butir/{$butirUraian->id}", [
            'isi' => ['teks' => 'Karena gaya gravitasi bulan.'],
        ])
        ->assertOk();

    $this->actingAs($siswa)
        ->post("/siswa/ujian/{$peserta->id}/selesai")
        ->assertRedirect();

    $jawaban = StudentAnswer::query()->where('attempt_question_id', $butirUraian->id)->firstOrFail();

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'content' => json_encode([
                        'kriteria' => [['kriteria' => 'Ketepatan konsep', 'poin' => 4]],
                        'catatan' => 'Sudah tepat.',
                    ]),
                ],
            ]],
        ], 200),
    ]);

    Queue::fake();

    app(SchoolResolver::class)->forget();
    $res = $this->actingAs($guru)
        ->postJson("/guru/koreksi/{$ujian->id}/ai", ['jawaban' => [$jawaban->id]])
        ->assertStatus(202)
        ->assertJsonStructure(['status', 'tugas_id', 'poll_url']);

    $tugasId = (string) $res->json('tugas_id');
    Http::assertNothingSent();

    $jobDijadwalkan = null;
    Queue::assertPushed(UsulkanKoreksiAi::class, function (UsulkanKoreksiAi $job) use (&$jobDijadwalkan, $tugasId): bool {
        $jobDijadwalkan = $job;

        return $job->tugasId === $tugasId;
    });

    auth()->logout();
    app(SchoolResolver::class)->forget();
    $jobDijadwalkan->handle(app(PenilaiUraianAi::class), app(SchoolResolver::class));

    app(SchoolResolver::class)->forget();
    $this->actingAs($guru)
        ->getJson("/guru/koreksi/ai/status/{$tugasId}")
        ->assertOk()
        ->assertJsonPath('status', 'selesai')
        ->assertJsonPath('hasil.0.jawaban_id', $jawaban->id)
        ->assertJsonPath('hasil.0.usulan.total', 4);
});

it('mengantrekan terjemahan soal siswa saat cache kosong dan melayani lewat polling status', function () {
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

    Cache::flush();

    Http::fake([
        '*/chat/completions' => Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => [
                    'content' => json_encode([
                        'soal' => '<p>ما هي عاصمة إندونيسيا؟</p>',
                        'opsi' => ['A' => '<p>باندونغ</p>', 'B' => '<p>جاكرتا</p>'],
                        'butir' => [],
                    ], JSON_UNESCAPED_UNICODE),
                ],
            ]],
        ], 200),
    ]);

    Queue::fake();

    $res = $this->actingAs($siswaKhusus)
        ->postJson("/siswa/ujian/{$pesertaKhusus->id}/butir/{$butir->id}/terjemahkan")
        ->assertStatus(202)
        ->assertJsonStructure(['status', 'tugas_id', 'poll_url']);

    $tugasId = (string) $res->json('tugas_id');
    Http::assertNothingSent();

    $jobDijadwalkan = null;
    Queue::assertPushed(TerjemahkanSoalAi::class, function (TerjemahkanSoalAi $job) use (&$jobDijadwalkan, $tugasId): bool {
        $jobDijadwalkan = $job;

        return $job->tugasId === $tugasId;
    });

    auth()->logout();
    app(SchoolResolver::class)->forget();
    $jobDijadwalkan->handle(app(PenerjemahSoalAi::class), app(SchoolResolver::class));

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswaKhusus)
        ->getJson("/siswa/ujian/{$pesertaKhusus->id}/terjemahkan/status/{$tugasId}")
        ->assertOk()
        ->assertJson([
            'status' => 'selesai',
            'bahasa' => 'ar',
            'rtl' => true,
            'soal' => '<p>ما هي عاصمة إندونيسيا؟</p>',
        ]);
});
