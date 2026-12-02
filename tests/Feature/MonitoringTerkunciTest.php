<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\ClassEnrollment;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Services\EventParticipantService;
use App\Domain\Event\Services\EventRegistrar;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\PenempatanService;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;

it('membuka kunci seluruh siswa yang sedang terkunci pada event melalui bukaKunciSemua', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create(['username' => 'admin.buka']);
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $tahun->id,
        'semester_id' => $semester->id,
        'name' => 'Asesmen Terkunci',
        'event_type' => 'Asesmen',
    ], $sekolah->id, $admin->id, []);

    $kelas = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '9A',
        'grade_level' => '9',
    ]);
    EventClass::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'class_id' => $kelas->id,
    ]);

    $mapel = Subject::factory()->untukSekolah($sekolah)->create(['code' => 'MTK-9', 'name' => 'Matematika']);
    EventSubject::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'subject_id' => $mapel->id,
    ]);

    $ruang = Room::factory()->untukSekolah($sekolah)->create(['code' => 'R-01', 'capacity' => 30]);
    $ruangEvent = EventRoom::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'room_id' => $ruang->id,
        'capacity_override' => 30,
    ]);

    $siswaList = User::factory()->siswa()->count(3)->untukSekolah($sekolah)->create();
    foreach ($siswaList as $s) {
        ClassEnrollment::create([
            'school_id' => $sekolah->id,
            'class_id' => $kelas->id,
            'student_id' => $s->id,
            'academic_year_id' => $tahun->id,
            'status' => 'aktif',
        ]);
    }

    app(EventParticipantService::class)->tarikDariKelas($event->refresh());

    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$ruangEvent->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);
    app(PenempatanService::class)->sebar($ujian, $sesi);

    $peserta = ExamParticipant::query()->where('exam_id', $ujian->id)->orderBy('id')->get();

    // 2 peserta terkunci, 1 peserta sedang berjalan biasa.
    $attempts = [];
    foreach ($peserta as $idx => $p) {
        $attempts[] = ExamAttempt::create([
            'school_id' => $sekolah->id,
            'exam_participant_id' => $p->id,
            'attempt_number' => 1,
            'started_at' => now()->subMinutes(5),
            'deadline_at' => now()->addMinutes(55),
            'status' => $idx < 2 ? ExamAttempt::STATUS_DIKUNCI : ExamAttempt::STATUS_BERJALAN,
            'locked_at' => $idx < 2 ? now()->subMinute() : null,
            'lock_reason' => $idx < 2 ? 'Melebihi ambang pelanggaran' : null,
            'violation_count' => $idx < 2 ? 3 : 0,
            'violation_worst_severity' => $idx < 2 ? 2 : 0,
        ]);
    }

    app(SchoolResolver::class)->forget();

    $this->actingAs($admin)
        ->post(route('admin.events.monitoring.buka-semua', $event), [
            'alasan' => 'Gangguan jaringan massal',
        ])
        ->assertSessionHas('sukses');

    foreach ($attempts as $a) {
        $a->refresh();
        expect($a->status)->toBe(ExamAttempt::STATUS_BERJALAN)
            ->and($a->locked_at)->toBeNull();
    }

    // Penghitung pelanggaran tetap dipertahankan dan catatan pembukaan tertulis.
    expect($attempts[0]->violation_count)->toBe(3)
        ->and($attempts[1]->violation_count)->toBe(3);

    $this->assertDatabaseHas('exam_violations', [
        'exam_attempt_id' => $attempts[0]->id,
        'violation_type' => 'kunci_dibuka',
    ]);
    $this->assertDatabaseHas('exam_violations', [
        'exam_attempt_id' => $attempts[1]->id,
        'violation_type' => 'kunci_dibuka',
    ]);
});

it('menampilkan daftar siswa terkunci terbaru lebih dulu pada laman monitoring terkunci', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create(['username' => 'admin.terkunci']);
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $tahun->id,
        'semester_id' => $semester->id,
        'name' => 'Asesmen Live Terkunci',
        'event_type' => 'Asesmen',
    ], $sekolah->id, $admin->id, []);

    $kelas = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => '9B',
        'grade_level' => '9',
    ]);
    EventClass::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'class_id' => $kelas->id,
    ]);

    $mapel = Subject::factory()->untukSekolah($sekolah)->create(['code' => 'BIN-9', 'name' => 'Bahasa Indonesia']);
    EventSubject::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'subject_id' => $mapel->id,
    ]);

    $ruang = Room::factory()->untukSekolah($sekolah)->create(['code' => 'R-02', 'capacity' => 30]);
    $ruangEvent = EventRoom::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'room_id' => $ruang->id,
        'capacity_override' => 30,
    ]);

    $siswaList = User::factory()->siswa()->count(2)->untukSekolah($sekolah)->create();
    foreach ($siswaList as $s) {
        ClassEnrollment::create([
            'school_id' => $sekolah->id,
            'class_id' => $kelas->id,
            'student_id' => $s->id,
            'academic_year_id' => $tahun->id,
            'status' => 'aktif',
        ]);
    }

    app(EventParticipantService::class)->tarikDariKelas($event->refresh());

    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => now()->subMinutes(10),
        'access_closes_at' => now()->addMinutes(50),
        'hard_end_at' => now()->addMinutes(60),
        'event_room_id' => [$ruangEvent->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);
    app(PenempatanService::class)->sebar($ujian, $sesi);

    $peserta = ExamParticipant::query()->where('exam_id', $ujian->id)->orderBy('id')->get();

    ExamAttempt::create([
        'school_id' => $sekolah->id,
        'exam_participant_id' => $peserta[0]->id,
        'attempt_number' => 1,
        'started_at' => now()->subMinutes(5),
        'deadline_at' => now()->addMinutes(55),
        'status' => ExamAttempt::STATUS_DIKUNCI,
        'locked_at' => now()->subMinutes(2),
        'lock_reason' => 'Terkunci lebih awal',
        'violation_count' => 2,
    ]);

    ExamAttempt::create([
        'school_id' => $sekolah->id,
        'exam_participant_id' => $peserta[1]->id,
        'attempt_number' => 1,
        'started_at' => now()->subMinutes(5),
        'deadline_at' => now()->addMinutes(55),
        'status' => ExamAttempt::STATUS_DIKUNCI,
        'locked_at' => now()->subSeconds(5),
        'lock_reason' => 'Sesi ganda',
        'violation_count' => 1,
    ]);

    app(SchoolResolver::class)->forget();

    $props = $this->actingAs($admin)
        ->get(route('admin.events.monitoring.terkunci', $event))
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['angka']['terkunci'])->toBe(2)
        ->and($props['angka']['ruang_terdampak'])->toBe(1)
        ->and($props['baris'][0]['peserta_id'])->toBe($peserta[1]->id)
        ->and($props['baris'][1]['peserta_id'])->toBe($peserta[0]->id);
});
