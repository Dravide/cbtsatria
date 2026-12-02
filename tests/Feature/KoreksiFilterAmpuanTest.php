<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\ClassEnrollment;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventParticipant;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Services\EventRegistrar;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Tenancy\Models\School;
use Inertia\Testing\AssertableInertia;

function buatSiswaDenganJawabanUraian(
    School $sekolah,
    AcademicYear $tahun,
    SchoolClass $kelas,
    $event,
    $ujian,
    ExamQuestion $butirUraian,
    string $username,
    string $nama,
): StudentAnswer {
    $siswa = User::factory()->siswa()->untukSekolah($sekolah)->create([
        'name' => $nama,
        'username' => $username,
    ]);

    ClassEnrollment::create([
        'school_id' => $sekolah->id,
        'class_id' => $kelas->id,
        'student_id' => $siswa->id,
        'academic_year_id' => $tahun->id,
        'status' => 'aktif',
    ]);

    $evp = EventParticipant::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'student_id' => $siswa->id,
        'class_id' => $kelas->id,
        'source' => EventParticipant::SUMBER_KELAS,
        'status' => EventParticipant::STATUS_TERDAFTAR,
        'registered_at' => now(),
    ]);

    $ep = ExamParticipant::create([
        'school_id' => $sekolah->id,
        'exam_id' => $ujian->id,
        'event_participant_id' => $evp->id,
        'student_id' => $siswa->id,
        'status' => ExamParticipant::STATUS_TERDAFTAR,
    ]);

    $attempt = ExamAttempt::create([
        'school_id' => $sekolah->id,
        'exam_participant_id' => $ep->id,
        'attempt_number' => 1,
        'status' => ExamAttempt::STATUS_DIKIRIM,
        'started_at' => now()->subMinutes(20),
        'deadline_at' => now()->addMinutes(40),
        'submitted_at' => now(),
    ]);

    $aq = AttemptQuestion::create([
        'school_id' => $sekolah->id,
        'exam_attempt_id' => $attempt->id,
        'exam_question_id' => $butirUraian->id,
        'display_order' => 1,
    ]);

    return StudentAnswer::create([
        'school_id' => $sekolah->id,
        'attempt_question_id' => $aq->id,
        'answer_json' => ['teks' => 'Jawaban dari '.$nama],
        'saved_at' => now(),
    ]);
}

it('menyaring /guru/koreksi dan antrean ujian berdasarkan mata pelajaran dan kelas diampu saja', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create(['username' => 'admin.filter']);
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create(['username' => 'guru.filter']);
    $guruLain = User::factory()->guru()->untukSekolah($sekolah)->create(['username' => 'guru.lain']);

    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $kelas7A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '7A',
        'grade_level' => '7',
    ]);
    $kelas8A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '8A',
        'grade_level' => '8',
    ]);
    $kelas8B = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '8B',
        'grade_level' => '8',
    ]);
    $kelas8C = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '8C',
        'grade_level' => '8',
    ]);
    $kelas9A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '9A',
        'grade_level' => '9',
    ]);

    $mapelInggris = Subject::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'ING-8',
        'name' => 'Bahasa Inggris',
        'grade_level' => '8',
    ]);
    $mapelIndo = Subject::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'IND-9',
        'name' => 'Bahasa Indonesia',
        'grade_level' => '9',
    ]);

    // Guru mengampu Bahasa Inggris di 8A dan 8B saja (bukan 8C, bukan 7A).
    foreach ([$kelas8A, $kelas8B] as $k) {
        TeachingAssignment::create([
            'school_id' => $sekolah->id,
            'academic_year_id' => $tahun->id,
            'teacher_id' => $guru->id,
            'subject_id' => $mapelInggris->id,
            'class_id' => $k->id,
        ]);
    }

    // Guru juga mengampu Bahasa Indonesia di 9A.
    TeachingAssignment::create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'teacher_id' => $guru->id,
        'subject_id' => $mapelIndo->id,
        'class_id' => $kelas9A->id,
    ]);

    // Kelas 8C diampu guru lain, bukan guru ini.
    TeachingAssignment::create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'teacher_id' => $guruLain->id,
        'subject_id' => $mapelInggris->id,
        'class_id' => $kelas8C->id,
    ]);

    $event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $tahun->id,
        'semester_id' => $semester->id,
        'name' => 'UAS Ganjil',
    ], $sekolah->id, $admin->id, []);

    foreach ([$kelas7A, $kelas8A, $kelas8B, $kelas8C, $kelas9A] as $k) {
        EventClass::create([
            'school_id' => $sekolah->id,
            'event_id' => $event->id,
            'class_id' => $k->id,
        ]);
    }

    foreach ([$mapelInggris, $mapelIndo] as $m) {
        EventSubject::create([
            'school_id' => $sekolah->id,
            'event_id' => $event->id,
            'subject_id' => $m->id,
        ]);
    }

    $paketInggris = paketUntukUjian($admin, $mapelInggris);
    $paketIndo = paketUntukUjian($admin, $mapelIndo);

    $ujianInggris = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapelInggris->id,
        'question_package_id' => $paketInggris->id,
        'title' => 'UAS Bahasa Inggris',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $ujianIndo = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapelIndo->id,
        'question_package_id' => $paketIndo->id,
        'title' => 'UAS Bahasa Indonesia',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $uraianInggris = ExamQuestion::query()
        ->where('exam_id', $ujianInggris->id)
        ->where('jenis', JenisSoal::Uraian->value)
        ->firstOrFail();

    $uraianIndo = ExamQuestion::query()
        ->where('exam_id', $ujianIndo->id)
        ->where('jenis', JenisSoal::Uraian->value)
        ->firstOrFail();

    $jwb8A = buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas8A, $event, $ujianInggris, $uraianInggris, 's.8a', 'Siswa 8A');
    $jwb8B = buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas8B, $event, $ujianInggris, $uraianInggris, 's.8b', 'Siswa 8B');
    buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas8C, $event, $ujianInggris, $uraianInggris, 's.8c', 'Siswa 8C');
    buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas9A, $event, $ujianIndo, $uraianIndo, 's.9a', 'Siswa 9A');

    // 1. Tanpa filter: daftar ampuan hanya berisi mapel & kelas yang diampu guru (tidak memuat 7A atau 8C).
    masukUji($this, $guru)
        ->get('/guru/koreksi')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Koreksi/Index')
            ->has('ujian', 2)
            ->has('ampuan', 2)
            ->where('ampuan.0.mapel', 'Bahasa Indonesia')
            ->where('ampuan.0.kelas', [
                ['id' => (string) $kelas9A->id, 'label' => '9A'],
            ])
            ->where('ampuan.1.mapel', 'Bahasa Inggris')
            ->where('ampuan.1.kelas', [
                ['id' => (string) $kelas8A->id, 'label' => '8A'],
                ['id' => (string) $kelas8B->id, 'label' => '8B'],
            ])
        );

    // 2. Filter mata pelajaran + kelas diampu (8A): hanya ujian Bahasa Inggris dan hitungan hanya dari 8A.
    masukUji($this, $guru)
        ->get('/guru/koreksi?mapel='.urlencode('Bahasa Inggris').'&kelas='.$kelas8A->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('ujian', 1)
            ->where('ujian.0.ujian_id', $ujianInggris->id)
            ->where('ujian.0.total', 1)
            ->where('ujian.0.sisa', 1)
            ->where('jumlah.total', 1)
            ->where('jumlah.sisa', 1)
            ->where('filter.mapel', 'Bahasa Inggris')
            ->where('filter.kelas', (string) $kelas8A->id)
        );

    // 3. Filter kelas yang tidak diampu guru (8C): tidak mengembalikan antrean.
    masukUji($this, $guru)
        ->get('/guru/koreksi?kelas='.$kelas8C->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('ujian', 0)
            ->where('jumlah.total', 0)
        );

    // 4. Laman antrean satu ujian (/guru/koreksi/{ujian}): pilihan kelas hanya 8A dan 8B, dan filter kelas menyaring baris + sisa_id.
    masukUji($this, $guru)
        ->get("/guru/koreksi/{$ujianInggris->id}?kelas={$kelas8A->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Koreksi/Ujian')
            ->where('kelas', [
                ['id' => (string) $kelas8A->id, 'label' => '8A'],
                ['id' => (string) $kelas8B->id, 'label' => '8B'],
            ])
            ->has('baris.data', 1)
            ->where('baris.data.0.id', $jwb8A->id)
            ->where('baris.data.0.siswa', 'Siswa 8A')
            ->where('baris.data.0.kelas', '8A')
            ->where('ringkas.total', 1)
            ->where('ringkas.sisa', 1)
            ->where('sisa_id', [$jwb8A->id])
        );

    // 5. Laman antrean satu ujian dengan kelas yang tidak diampu (8C): kosong.
    masukUji($this, $guru)
        ->get("/guru/koreksi/{$ujianInggris->id}?kelas={$kelas8C->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris.data', 0)
            ->where('ringkas.total', 0)
            ->where('sisa_id', [])
        );

    // Pastikan jawaban 8B tetap muncul saat filter 8B dipilih.
    masukUji($this, $guru)
        ->get("/guru/koreksi/{$ujianInggris->id}?kelas={$kelas8B->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris.data', 1)
            ->where('baris.data.0.id', $jwb8B->id)
            ->where('baris.data.0.kelas', '8B')
        );
});

it('membatasi antrean koreksi guru kelas 9 hanya ke kelas yang diampu meski tanpa filter kelas', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create(['username' => 'admin.tingkat']);
    $guru9 = User::factory()->guru()->untukSekolah($sekolah)->create(['username' => 'guru.kelas9']);

    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $kelas7A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '7A',
        'grade_level' => '7',
    ]);
    $kelas8A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '8A',
        'grade_level' => '8',
    ]);
    $kelas9A = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '9A',
        'grade_level' => '9',
    ]);

    $mapel7 = Subject::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'IPA-7',
        'name' => 'IPA',
        'grade_level' => '7',
    ]);
    $mapel9 = Subject::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'IPA-9',
        'name' => 'IPA',
        'grade_level' => '9',
    ]);

    // Guru hanya mengampu IPA kelas 9A.
    TeachingAssignment::create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'teacher_id' => $guru9->id,
        'subject_id' => $mapel9->id,
        'class_id' => $kelas9A->id,
    ]);

    $event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $tahun->id,
        'semester_id' => $semester->id,
        'name' => 'PAS Lintas Tingkat',
    ], $sekolah->id, $admin->id, []);

    foreach ([$kelas7A, $kelas8A, $kelas9A] as $k) {
        EventClass::create([
            'school_id' => $sekolah->id,
            'event_id' => $event->id,
            'class_id' => $k->id,
        ]);
    }

    foreach ([$mapel7, $mapel9] as $m) {
        EventSubject::create([
            'school_id' => $sekolah->id,
            'event_id' => $event->id,
            'subject_id' => $m->id,
        ]);
    }

    $paket7 = paketUntukUjian($admin, $mapel7);
    $paket9 = paketUntukUjian($admin, $mapel9);

    // Ujian gabungan lintas tingkat: memakai subject_id 7, tetapi berisi snapshot soal tingkat 7 dan 9.
    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel7->id,
        'question_package_id' => $paket7->id,
        'title' => 'PAS IPA Gabungan',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $uraian7 = ExamQuestion::query()
        ->where('exam_id', $ujian->id)
        ->where('jenis', JenisSoal::Uraian->value)
        ->firstOrFail();
    $uraian7->forceFill(['grade_level' => '7', 'judul' => 'Uraian IPA Kelas 7'])->save();

    $uraian9 = ExamQuestion::create([
        'school_id' => $sekolah->id,
        'exam_id' => $ujian->id,
        'question_package_id' => $paket9->id,
        'grade_level' => '9',
        'position' => 1,
        'bobot' => 10,
        'kode' => 'Q-IPA-9',
        'jenis' => JenisSoal::Uraian,
        'judul' => 'Uraian IPA Kelas 9',
        'soal_json' => ['teks' => '<p>Soal uraian kelas 9</p>'],
        'rubrik_json' => [['kriteria' => 'Benar', 'keterangan' => null, 'maks' => 10]],
        'dibekukan_pada' => now(),
    ]);

    $jwb7 = buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas7A, $event, $ujian, $uraian7, 's.7a', 'Siswa 7A');
    $jwb8 = buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas8A, $event, $ujian, $uraian7, 's.8a', 'Siswa 8A');
    $jwb9 = buatSiswaDenganJawabanUraian($sekolah, $tahun, $kelas9A, $event, $ujian, $uraian9, 's.9a', 'Siswa 9A');

    // 1. /guru/koreksi tanpa filter kelas: hanya menghitung 1 jawaban dari 9A (bukan 3).
    masukUji($this, $guru9)
        ->get('/guru/koreksi')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('ujian', 1)
            ->where('ujian.0.total', 1)
            ->where('ujian.0.sisa', 1)
            ->where('jumlah.total', 1)
            ->where('jumlah.sisa', 1)
        );

    // 2. /guru/koreksi/{ujian} tanpa filter kelas: hanya menampilkan baris & soal kelas 9A.
    masukUji($this, $guru9)
        ->get("/guru/koreksi/{$ujian->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris.data', 1)
            ->where('baris.data.0.id', $jwb9->id)
            ->where('baris.data.0.kelas', '9A')
            ->where('baris.data.0.judul', 'Uraian IPA Kelas 9')
            ->where('ringkas.total', 1)
            ->where('ringkas.sisa', 1)
            ->where('sisa_id', [$jwb9->id])
        );

    // 3. Laman koreksi satu jawaban kelas 9A: nama siswa tampil dan antrean berikutnya tidak melompat ke kelas 7A/8A.
    masukUji($this, $guru9)
        ->get("/guru/koreksi/jawaban/{$jwb9->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('siswa.nama', 'Siswa 9A')
            ->where('berikutnya', null)
        );

    // 4. Mengakses langsung jawaban kelas 7A atau 8A ditolak 404.
    masukUji($this, $guru9)
        ->get("/guru/koreksi/jawaban/{$jwb7->id}")
        ->assertNotFound();
    masukUji($this, $guru9)
        ->get("/guru/koreksi/jawaban/{$jwb8->id}")
        ->assertNotFound();
});
