<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\ClassEnrollment;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Event\Services\EventParticipantService;
use App\Domain\Event\Services\EventRegistrar;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\PenempatanService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.tingkat',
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

    $this->kelas = [];
    $this->mapel = [];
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

        EventSubject::create([
            'school_id' => $this->sekolah->id,
            'event_id' => $this->event->id,
            'subject_id' => $mapel->id,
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
        $this->siswa[$tingkat] = $siswa;
    }

    app(EventParticipantService::class)->tarikDariKelas($this->event->refresh());
});

it('menolak ujian mapel bertingkat ganda jika kelas sasaran dikosongkan pada event lintas tingkat', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.events.ujian.store', $this->event), [
            'subject_id' => $this->mapel['9']->id,
            'duration_minutes' => 60,
            'class_id' => [],
        ])
        ->assertSessionHasErrors('class_id');

    expect(Exam::query()->where('event_id', $this->event->id)->count())->toBe(0);
});

it('menolak ujian jika kelas sasaran berbeda tingkat dengan mata pelajaran', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.events.ujian.store', $this->event), [
            'subject_id' => $this->mapel['9']->id,
            'duration_minutes' => 60,
            'class_id' => [$this->kelas['7']->id, $this->kelas['9']->id],
        ])
        ->assertSessionHasErrors('class_id');

    expect(Exam::query()->where('event_id', $this->event->id)->count())->toBe(0);
});

it('membuat ujian terpisah per tingkat dan menempatkan siswa sesuai tingkatnya', function () {
    foreach (['7', '8', '9'] as $tingkat) {
        $this->actingAs($this->admin)
            ->post(route('admin.events.ujian.store', $this->event), [
                'subject_id' => $this->mapel[$tingkat]->id,
                'duration_minutes' => 60,
                'class_id' => [$this->kelas[$tingkat]->id],
            ])
            ->assertSessionHasNoErrors();
    }

    $exams = Exam::query()->where('event_id', $this->event->id)->get()->keyBy('subject_id');
    expect($exams)->toHaveCount(3);

    $penempatan = app(PenempatanService::class);
    foreach ($exams as $exam) {
        $penempatan->tarikPeserta($exam);
    }

    foreach (['7', '8', '9'] as $tingkat) {
        $exam = $exams->get($this->mapel[$tingkat]->id);
        $peserta = ExamParticipant::query()
            ->where('student_id', $this->siswa[$tingkat]->id)
            ->get();

        expect($peserta)->toHaveCount(1)
            ->and($peserta->first()->exam_id)->toBe($exam->id);
    }
});

it('membersihkan peserta di luar kelas sasaran saat tarikPeserta dijalankan ulang', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel['9']->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $penempatan = app(PenempatanService::class);
    $penempatan->tarikPeserta($ujian);

    expect(ExamParticipant::query()->where('exam_id', $ujian->id)->count())->toBe(3);

    app(ExamRegistrar::class)->perbarui($ujian, [
        'class_id' => [$this->kelas['9']->id],
    ]);

    $penempatan->tarikPeserta($ujian);

    $tersisa = ExamParticipant::query()->where('exam_id', $ujian->id)->pluck('student_id')->all();
    expect($tersisa)->toBe([$this->siswa['9']->id]);
});
