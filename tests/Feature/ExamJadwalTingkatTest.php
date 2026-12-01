<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\ClassEnrollment;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Attendance\Enums\StatusPresensi;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\KehadiranService;
use App\Domain\Attendance\Services\KonteksRuang;
use App\Domain\Attendance\Services\MesinUjian;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventCommitteeMember;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Services\EventParticipantService;
use App\Domain\Event\Services\EventRegistrar;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Domain\Exam\Services\ButirSoalEvent;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\PenempatanService;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Exam\Services\TokenSesi;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sekolah = School::factory()->create([
        'settings' => ['wajib_token_ujian' => false],
    ]);
    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.tingkat',
    ]);
    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.tingkat',
    ]);
    $this->pengawas = User::factory()->pengawas()->untukSekolah($this->sekolah)->create([
        'username' => 'pengawas.tingkat',
    ]);
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();
    $this->semester = Semester::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
    ]);

    $this->event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $this->tahun->id,
        'semester_id' => $this->semester->id,
        'name' => 'Asesmen Bahasa Indonesia',
        'event_type' => 'Asesmen',
    ], $this->sekolah->id, $this->admin->id, []);

    $this->ruangFisik = Room::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'R-01',
        'capacity' => 30,
    ]);
    $this->ruangEvent = EventRoom::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'room_id' => $this->ruangFisik->id,
        'capacity_override' => 30,
    ]);

    EventCommitteeMember::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'user_id' => $this->pengawas->id,
        'name' => $this->pengawas->name,
        'position' => 'pengawas',
        'scope' => 'event',
        'status' => 'aktif',
    ]);

    $this->kelas = [];
    $this->mapel = [];
    $this->eventMapel = [];
    $this->paket = [];
    $this->soal = [];
    $this->siswa = [];

    foreach (['7', '8', '9'] as $tingkat) {
        $kelas = SchoolClass::factory()->create([
            'school_id' => $this->sekolah->id,
            'academic_year_id' => $this->tahun->id,
            'name' => "{$tingkat}A-{$this->event->id}",
            'grade_level' => $tingkat,
        ]);

        EventClass::create([
            'school_id' => $this->sekolah->id,
            'event_id' => $this->event->id,
            'class_id' => $kelas->id,
        ]);

        $mapel = Subject::factory()->create([
            'school_id' => $this->sekolah->id,
            'code' => "BIND-{$tingkat}-{$this->event->id}",
            'name' => 'Bahasa Indonesia',
            'grade_level' => $tingkat,
        ]);

        $paket = QuestionPackage::factory()->oleh($this->guru, $mapel)->create([
            'name' => "Paket Kelas {$tingkat}",
        ]);

        $soal = Question::factory()->siap()->oleh($this->guru, $mapel)->create([
            'title' => "Soal Khusus Kelas {$tingkat}",
            'prompt_json' => ['teks' => "<p>Pertanyaan untuk kelas {$tingkat}</p>"],
        ]);

        QuestionPackageItem::create([
            'school_id' => $this->sekolah->id,
            'question_package_id' => $paket->id,
            'question_id' => $soal->id,
            'position' => 1,
        ]);

        $es = EventSubject::create([
            'school_id' => $this->sekolah->id,
            'event_id' => $this->event->id,
            'subject_id' => $mapel->id,
            'question_package_id' => $paket->id,
        ]);

        $siswa = User::factory()->siswa()->untukSekolah($this->sekolah)->create();

        ClassEnrollment::create([
            'school_id' => $this->sekolah->id,
            'class_id' => $kelas->id,
            'student_id' => $siswa->id,
            'academic_year_id' => $this->tahun->id,
            'status' => 'aktif',
        ]);

        $this->kelas[$tingkat] = $kelas;
        $this->mapel[$tingkat] = $mapel;
        $this->eventMapel[$tingkat] = $es;
        $this->paket[$tingkat] = $paket;
        $this->soal[$tingkat] = $soal;
        $this->siswa[$tingkat] = $siswa;
    }

    app(EventParticipantService::class)->tarikDariKelas($this->event->refresh());
});

it('satu jadwal ujian 7 s.d. 9 membekukan paket masing-masing tingkat dan siswa mendapat soal tingkatnya', function () {
    app(SchoolResolver::class)->forget();

    $this->actingAs($this->admin)
        ->post(route('admin.events.ujian.store', $this->event), [
            'subject_id' => $this->mapel['9']->id,
            'duration_minutes' => 60,
            'class_id' => [],
        ])
        ->assertSessionHasNoErrors();

    $ujian = Exam::query()->where('event_id', $this->event->id)->firstOrFail();

    expect(ExamQuestion::query()->where('exam_id', $ujian->id)->count())->toBe(3);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$this->ruangEvent->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);
    app(PenempatanService::class)->sebar($ujian, $sesi);

    $ruangSesi = $sesi->rooms()->firstOrFail();
    SupervisionAssignment::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruangSesi->id,
        'supervisor_id' => $this->pengawas->id,
        'assigned_by' => $this->admin->id,
        'status' => 'aktif',
    ]);

    app(SesiService::class)->siapkan($sesi);
    app(SesiService::class)->mulai($sesi);
    app(TokenSesi::class)->terbitkan($sesi, $this->admin->id);

    $this->actingAs($this->pengawas);
    $konteks = KonteksRuang::dari($ruangSesi);

    foreach (['7', '8', '9'] as $tingkat) {
        $peserta = ExamParticipant::query()
            ->where('exam_id', $ujian->id)
            ->where('student_id', $this->siswa[$tingkat]->id)
            ->firstOrFail();

        $rekaman = AttendanceRecord::query()->where('exam_participant_id', $peserta->id)->firstOrFail();
        app(KehadiranService::class)->catat($rekaman, StatusPresensi::Hadir, $konteks);

        $attempt = app(MesinUjian::class)->mulai($peserta);

        $butir = AttemptQuestion::query()
            ->where('exam_attempt_id', $attempt->id)
            ->with('soal')
            ->get();

        expect($butir)->toHaveCount(1)
            ->and($butir->first()->soal->judul)->toBe("Soal Khusus Kelas {$tingkat}")
            ->and($butir->first()->soal->grade_level)->toBe($tingkat);
    }

    // Laman soal event menampilkan snapshot beku untuk masing-masing tingkat.
    $ringkas = app(ButirSoalEvent::class)->susun($this->event);
    expect($ringkas['kelompok'])->toHaveCount(3);
    foreach ($ringkas['kelompok'] as $kelompok) {
        expect($kelompok['keadaan'])->toBe('terpasang')
            ->and($kelompok['butir'])->toBe(1);
    }
});

it('menolak siswa memulai jika paket untuk tingkatnya belum dipasang, tidak jatuh ke paket kelas 9', function () {
    $this->eventMapel['7']->update(['question_package_id' => null]);

    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel['9']->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$this->ruangEvent->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);
    app(PenempatanService::class)->sebar($ujian, $sesi);

    $ruangSesi = $sesi->rooms()->firstOrFail();
    SupervisionAssignment::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruangSesi->id,
        'supervisor_id' => $this->pengawas->id,
        'assigned_by' => $this->admin->id,
        'status' => 'aktif',
    ]);

    app(SesiService::class)->siapkan($sesi);
    app(SesiService::class)->mulai($sesi);

    $peserta7 = ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->where('student_id', $this->siswa['7']->id)
        ->firstOrFail();

    $this->actingAs($this->pengawas);
    $rekaman7 = AttendanceRecord::query()->where('exam_participant_id', $peserta7->id)->firstOrFail();
    app(KehadiranService::class)->catat($rekaman7, StatusPresensi::Hadir, KonteksRuang::dari($ruangSesi));

    expect(fn () => app(MesinUjian::class)->mulai($peserta7))
        ->toThrow(DomainException::class, 'Tingkat 7');
});

it('menyinkronkan paket tingkat baru yang dipasang belakangan tanpa merusak attempt tingkat lain yang sudah berjalan', function () {
    $this->eventMapel['7']->update(['question_package_id' => null]);

    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel['9']->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$this->ruangEvent->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);
    app(PenempatanService::class)->sebar($ujian, $sesi);

    $ruangSesi = $sesi->rooms()->firstOrFail();
    SupervisionAssignment::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruangSesi->id,
        'supervisor_id' => $this->pengawas->id,
        'assigned_by' => $this->admin->id,
        'status' => 'aktif',
    ]);

    app(SesiService::class)->siapkan($sesi);
    app(SesiService::class)->mulai($sesi);

    $this->actingAs($this->pengawas);
    $konteks = KonteksRuang::dari($ruangSesi);

    // Siswa kelas 9 mulai lebih dulu.
    $peserta9 = ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->where('student_id', $this->siswa['9']->id)
        ->firstOrFail();
    app(KehadiranService::class)->catat(
        AttendanceRecord::query()->where('exam_participant_id', $peserta9->id)->firstOrFail(),
        StatusPresensi::Hadir,
        $konteks,
    );
    $attempt9 = app(MesinUjian::class)->mulai($peserta9);
    $soal9Id = AttemptQuestion::query()->where('exam_attempt_id', $attempt9->id)->value('exam_question_id');

    // Admin kemudian memasang paket kelas 7.
    $this->eventMapel['7']->update(['question_package_id' => $this->paket['7']->id]);

    $peserta7 = ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->where('student_id', $this->siswa['7']->id)
        ->firstOrFail();
    app(KehadiranService::class)->catat(
        AttendanceRecord::query()->where('exam_participant_id', $peserta7->id)->firstOrFail(),
        StatusPresensi::Hadir,
        $konteks,
    );
    $attempt7 = app(MesinUjian::class)->mulai($peserta7);

    $butir7 = AttemptQuestion::query()->where('exam_attempt_id', $attempt7->id)->with('soal')->firstOrFail();
    expect($butir7->soal->judul)->toBe('Soal Khusus Kelas 7');

    // Baris snapshot kelas 9 yang sedang dikerjakan tetap sama persis.
    expect(ExamQuestion::query()->whereKey($soal9Id)->exists())->toBeTrue();
});

it('membersihkan peserta di luar kelas sasaran kecuali yang punya attempt atau insiden', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel['9']->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$this->ruangEvent->id],
    ]);

    $penempatan = app(PenempatanService::class);
    $penempatan->tarikPeserta($ujian);
    $penempatan->sebar($ujian, $sesi);

    $peserta7 = ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->where('student_id', $this->siswa['7']->id)
        ->firstOrFail();

    DB::table('exam_incidents')->insert([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $sesi->rooms()->firstOrFail()->id,
        'exam_participant_id' => $peserta7->id,
        'supervisor_id' => $this->pengawas->id,
        'pelaku_label' => $this->pengawas->name,
        'incident_type' => 'perangkat',
        'description' => 'Contoh insiden',
        'occurred_at' => now(),
        'status' => 'terbuka',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(ExamRegistrar::class)->perbarui($ujian, [
        'class_id' => [$this->kelas['9']->id],
    ]);

    $penempatan->tarikPeserta($ujian);

    $tersisa = ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->orderBy('student_id')
        ->pluck('student_id')
        ->all();

    // Siswa 8 terhapus, siswa 7 (punya exam_incidents) & siswa 9 tetap aman tanpa FK error.
    expect($tersisa)->toEqualCanonicalizing([$this->siswa['7']->id, $this->siswa['9']->id]);
});
