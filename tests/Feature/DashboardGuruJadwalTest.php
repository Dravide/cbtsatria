<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create();

    $this->mapel = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'MTK',
        'name' => 'Matematika',
    ]);

    $this->mapelLain = Subject::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'FIS',
        'name' => 'Fisika',
    ]);

    $this->kelas = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'X-1',
    ]);

    $this->guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.jadwal',
    ]);

    TeachingAssignment::create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'teacher_id' => $this->guru->id,
        'subject_id' => $this->mapel->id,
        'class_id' => $this->kelas->id,
    ]);

    $this->event = SchoolEvent::factory()->untukTahun($this->tahun)->create([
        'school_id' => $this->sekolah->id,
        'name' => 'PAS Ganjil 2026',
        'status' => EventStatus::Preparation,
    ]);

    $this->eventSubject = EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $this->mapel->id,
    ]);

    $this->exam = Exam::factory()->untukEvent($this->event)->untukMapel($this->mapel)->create([
        'school_id' => $this->sekolah->id,
        'duration_minutes' => 90,
    ]);

    $this->sesi = ExamSession::factory()->untukUjian($this->exam)->create([
        'school_id' => $this->sekolah->id,
        'session_number' => 1,
        'access_opens_at' => now()->addDays(2)->setTime(7, 30),
        'access_closes_at' => now()->addDays(2)->setTime(8, 30),
        'hard_end_at' => now()->addDays(2)->setTime(9, 0),
        'duration_minutes' => 90,
    ]);
});

function masukDashboardGuru(TestCase $test, User $user): TestCase
{
    app(SchoolResolver::class)->forget();

    return $test->actingAs($user);
}

it('menampilkan jadwal ujian mapel dan peringatan belum ada soal di dashboard guru', function () {
    // Mapel lain yang tidak diampu guru tidak boleh muncul di daftar guru ini.
    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $this->mapelLain->id,
    ]);

    masukDashboardGuru($this, $this->guru)
        ->get('/guru')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Dashboard')
            ->has('jadwal_ujian', 1)
            ->where('jadwal_ujian.0.mapel_nama', 'Matematika')
            ->where('jadwal_ujian.0.event_nama', 'PAS Ganjil 2026')
            ->has('jadwal_ujian.0.sesi', 1)
            ->where('jadwal_ujian.0.sesi.0.label', 'S-1')
            ->where('jadwal_ujian.0.sesi.0.durasi_menit', 90)
            ->where('jadwal_ujian.0.kesiapan.kode', 'belum_ada_soal')
            ->where('jadwal_ujian.0.kesiapan.aksi_href', '/guru/bank-soal/baru')
        );
});

it('menampilkan peringatan belum ada paket soal ketika bank soal ada tetapi paket belum dibuat', function () {
    Question::factory()->oleh($this->guru, $this->mapel)->create();

    masukDashboardGuru($this, $this->guru)
        ->get('/guru')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('jadwal_ujian.0.jumlah_soal_bank', 1)
            ->where('jadwal_ujian.0.jumlah_paket', 0)
            ->where('jadwal_ujian.0.kesiapan.kode', 'belum_ada_paket')
            ->where('jadwal_ujian.0.kesiapan.aksi_href', '/guru/paket')
        );
});

it('menampilkan peringatan selesaikan paket soal ketika paket masih draf atau kosong', function () {
    $soal = Question::factory()->oleh($this->guru, $this->mapel)->create();
    $paket = QuestionPackage::factory()->oleh($this->guru, $this->mapel)->create([
        'name' => 'Paket PAS MTK',
    ]);

    QuestionPackageItem::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $paket->id,
        'question_id' => $soal->id,
        'position' => 1,
        'points' => 10,
    ]);

    masukDashboardGuru($this, $this->guru)
        ->get('/guru')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('jadwal_ujian.0.kesiapan.kode', 'paket_belum_selesai')
            ->where('jadwal_ujian.0.kesiapan.aksi_href', '/guru/paket/'.$paket->id)
        );
});

it('menampilkan status siap beserta jumlah butir ketika paket siap sudah dipasang', function () {
    $soal = Question::factory()->oleh($this->guru, $this->mapel)->create();
    $paket = QuestionPackage::factory()->oleh($this->guru, $this->mapel)->siap()->create([
        'name' => 'Paket PAS MTK',
    ]);

    QuestionPackageItem::create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $paket->id,
        'question_id' => $soal->id,
        'position' => 1,
        'points' => 10,
    ]);

    $this->eventSubject->update(['question_package_id' => $paket->id]);

    masukDashboardGuru($this, $this->guru)
        ->get('/guru')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('jadwal_ujian.0.kesiapan.kode', 'siap')
            ->where('jadwal_ujian.0.paket_terpasang.id', $paket->id)
            ->where('jadwal_ujian.0.paket_terpasang.butir', 1)
        );
});

it('tidak menampilkan jadwal ujian dari event yang sudah selesai', function () {
    $this->event->update(['status' => EventStatus::Completed]);

    masukDashboardGuru($this, $this->guru)
        ->get('/guru')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('jadwal_ujian', 0)
        );
});
