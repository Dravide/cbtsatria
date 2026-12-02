<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Event\Models\EventClass;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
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
        'username' => 'admin.analisis.kelas',
    ]);
});

it('hanya menganalisis jawaban dan telemetri dari kelas yang diampu guru pada /guru/analisis', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 2);

    /** @var Exam $ujian */
    $ujian = $data['ujian'];
    $event = $data['event'];
    $ruang = $data['ruang'][0];

    $kelasDiampuId = EventClass::query()
        ->where('event_id', $event->id)
        ->value('class_id');
    $kelasDiampu = SchoolClass::findOrFail($kelasDiampuId);
    $kelasDiampu->forceFill(['name' => 'VII-A', 'grade_level' => '7'])->save();

    // Pindahkan siswa ke-2 ke kelas VIII-A yang tidak diampu guru7.
    $kelasLain = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'VIII-A',
        'grade_level' => '8',
    ]);
    EventClass::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $event->id,
        'class_id' => $kelasLain->id,
    ]);

    [$peserta7, $peserta8] = $data['peserta'];
    [$siswa7, $siswa8] = $data['siswa'];

    $peserta8->pesertaEvent()->update(['class_id' => $kelasLain->id]);

    $mapel = Subject::findOrFail($ujian->subject_id);
    $guru7 = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.analisis.7',
    ]);
    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'teacher_id' => $guru7->id,
        'subject_id' => $mapel->id,
        'class_id' => $kelasDiampu->id,
    ]);

    $pg = ExamQuestion::query()
        ->where('exam_id', $ujian->id)
        ->where('jenis', JenisSoal::PilihanGanda->value)
        ->firstOrFail();

    // Siswa kelas VIII-A (tidak diampu) menjawab BENAR dengan durasi 20 detik.
    verifikasiHadir($this, $data['pengawas'], $ruang, $peserta8);
    mulaiAttempt($this, $siswa8, $peserta8, $data['token']);
    $attempt8 = ExamAttempt::query()->where('exam_participant_id', $peserta8->id)->firstOrFail();
    $aq8 = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt8->id)
        ->where('exam_question_id', $pg->id)
        ->firstOrFail();
    $aq8->update(['durasi_detik' => 20]);
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa8)
        ->postJson("/siswa/ujian/{$peserta8->id}/butir/{$aq8->id}", [
            'isi' => ['opsi' => [$pg->kunci_json['opsi'][0] ?? 'a']],
        ])
        ->assertOk();
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa8)->post("/siswa/ujian/{$peserta8->id}/selesai")->assertRedirect();

    // Sebelum siswa VII-A mengumpulkan, guru7 belum memiliki analisis yang dihitung.
    app(SchoolResolver::class)->forget();
    $this->actingAs($guru7)
        ->get('/guru/analisis')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Analisis/Index')
            ->has('ujian', 1)
            ->where('ujian.0.dianalisis', 0)
            ->where('ada_analisis', false)
        );

    $this->actingAs($guru7)
        ->get("/guru/analisis/{$ujian->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ada_analisis', false)
            ->where('baris.0.dijawab', null)
            ->has('kelas', 1)
            ->where('kelas.0.id', (string) $kelasDiampu->id)
            ->where('kelas.0.label', 'VII-A')
        );

    // Sekarang siswa kelas VII-A (diampu) menjawab SALAH (opsi 'd') dengan durasi 60 detik.
    verifikasiHadir($this, $data['pengawas'], $ruang, $peserta7);
    mulaiAttempt($this, $siswa7, $peserta7, $data['token']);
    $attempt7 = ExamAttempt::query()->where('exam_participant_id', $peserta7->id)->firstOrFail();
    $aq7 = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt7->id)
        ->where('exam_question_id', $pg->id)
        ->firstOrFail();
    $aq7->update(['durasi_detik' => 60]);
    $opsiSalah = collect($pg->opsi_json ?? [])
        ->pluck('option_key')
        ->first(fn ($k) => $k !== ($pg->kunci_json['opsi'][0] ?? null)) ?? 'd';
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa7)
        ->postJson("/siswa/ujian/{$peserta7->id}/butir/{$aq7->id}", [
            'isi' => ['opsi' => [$opsiSalah]],
        ])
        ->assertOk();
    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa7)->post("/siswa/ujian/{$peserta7->id}/selesai")->assertRedirect();

    expect(ExamAttempt::query()->where('status', ExamAttempt::STATUS_DIKIRIM)->count())->toBe(2);

    // /guru/analisis kini menunjukkan analisis tersedia untuk VII-A.
    app(SchoolResolver::class)->forget();
    $this->actingAs($guru7)
        ->get('/guru/analisis')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ada_analisis', true)
            ->where('ujian.0.kelas_label', 'VII-A')
            ->where('ujian.0.dianalisis', 3)
        );

    // Pada /guru/analisis/{ujian}, butir PG hanya menghitung 1 siswa VII-A (0% benar, durasi 60s),
    // bukan 2 siswa dengan 50% benar dan rata-rata durasi 40s.
    $this->actingAs($guru7)
        ->get("/guru/analisis/{$ujian->id}")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($pg) {
            $baris = collect($page->toArray()['props']['baris']);
            $barisPg = $baris->firstWhere('butir_id', $pg->id);

            expect($barisPg)->not->toBeNull()
                ->and($barisPg['dijawab'])->toBe(1)
                ->and($barisPg['benar'])->toBe(0)
                ->and($barisPg['salah'])->toBe(1)
                ->and((float) $barisPg['persen_benar'])->toBe(0.0)
                ->and($barisPg['rata_durasi_detik'])->toBe(60);
        });

    // Memaksa ?kelas={VIII-A} tidak membocorkan data kelas lain.
    $this->actingAs($guru7)
        ->get("/guru/analisis/{$ujian->id}?kelas={$kelasLain->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ada_analisis', false)
            ->where('baris.0.dijawab', null)
        );

    // Unduhan PDF juga berjalan mulus dengan data kelas yang diampu.
    $this->actingAs($guru7)
        ->get("/guru/analisis/{$ujian->id}/unduh")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});
