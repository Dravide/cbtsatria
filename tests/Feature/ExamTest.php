<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\ClassEnrollment;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Attendance\Models\AttendanceAcknowledgement;
use App\Domain\Attendance\Models\AttendanceLog;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\AttendanceScanCode;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\ExamIncident;
use App\Domain\Attendance\Models\SessionReport;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventCommitteeMember;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Event\Services\EventParticipantService;
use App\Domain\Event\Services\EventReadiness;
use App\Domain\Event\Services\EventRegistrar;
use App\Domain\Event\Services\EventStatusService;
use App\Domain\Exam\Enums\JenisSesi;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Enums\StatusToken;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamClass;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Models\ExamToken;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\ExamSusulanService;
use App\Domain\Exam\Services\KonflikJadwal;
use App\Domain\Exam\Services\PenempatanKocok;
use App\Domain\Exam\Services\PenempatanService;
use App\Domain\Exam\Services\PengawasService;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Exam\Services\TokenSesi;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Question\Services\PemasanganPaket;
use App\Domain\Tenancy\Models\School;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

/**
 * Pengujian manajemen ujian: konflik jadwal, isolasi tenant, token, sesi, penempatan, dan gerbang kesiapan.
 */
beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->lain = School::factory()->create();

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.ujian',
    ]);

    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create([
        'name' => '2026/2027',
    ]);

    $this->semester = Semester::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'Ganjil',
    ]);

    $this->event = siapkanEvent($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $this->ruang = $this->event->rooms()->orderBy('id')->get();
    $this->mapel = $this->event->subjects()->first()->subject;
});

/**
 * Menyiapkan event lengkap (kelas, mapel, ruang, peserta) tanpa membuat ujian.
 */
function siapkanEvent(
    School $sekolah,
    AcademicYear $tahun,
    ?Semester $semester,
    User $admin,
    int $jumlahRuang = 2,
    int $jumlahSiswa = 4,
): SchoolEvent {
    $event = app(EventRegistrar::class)->buat([
        'academic_year_id' => $tahun->id,
        'semester_id' => $semester?->id,
        'name' => 'UAS Ganjil',
        'event_type' => 'Ujian akhir semester',
        'start_at' => '2026-12-01 07:30:00',
        'end_at' => '2026-12-12 12:00:00',
    ], $sekolah->id, $admin->id, []);

    // Sertakan id event pada nama kelas dan kode ruang agar tidak melanggar unique saat membuat event kedua.
    $kelas = SchoolClass::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => 'X-1-'.$event->id,
    ]);

    $mapel = Subject::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'MPL-'.$event->id,
        'name' => 'Mapel '.$event->id,
    ]);

    EventClass::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'class_id' => $kelas->id,
    ]);

    EventSubject::create([
        'school_id' => $sekolah->id,
        'event_id' => $event->id,
        'subject_id' => $mapel->id,
    ]);

    // Kapasitas 40 per ruang agar test non-kapasitas tidak gagal karena kursi penuh.
    foreach (range(1, $jumlahRuang) as $i) {
        $ruang = Room::factory()->create([
            'school_id' => $sekolah->id,
            'code' => 'R-'.$event->id.'-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'capacity' => 40,
        ]);

        EventRoom::create([
            'school_id' => $sekolah->id,
            'event_id' => $event->id,
            'room_id' => $ruang->id,
            'status' => 'aktif',
        ]);
    }

    foreach (range(1, $jumlahSiswa) as $i) {
        $siswa = User::factory()->siswa()->untukSekolah($sekolah)->create();

        ClassEnrollment::create([
            'school_id' => $sekolah->id,
            'class_id' => $kelas->id,
            'student_id' => $siswa->id,
            'academic_year_id' => $tahun->id,
            'status' => 'aktif',
        ]);
    }

    app(EventParticipantService::class)->tarikDariKelas($event);

    return $event->refresh();
}

/**
 * Ujian + satu sesi + ruang sesi + penempatan + penugasan + token.
 *
 * @param  array<int, int>|null  $ruangEventId
 * @return array{ujian: Exam, sesi: ExamSession, ruang: Collection<int, ExamSessionRoom>, pengawas: User}
 */
function jadwalkan(
    SchoolEvent $event,
    Subject $mapel,
    User $admin,
    ?User $pengawas = null,
    ?array $ruangEventId = null,
    string $buka = '2026-12-01 07:30:00',
    string $tutup = '2026-12-01 09:00:00',
    string $akhir = '2026-12-01 09:30:00',
): array {
    $pengawas ??= User::factory()->pengawas()->untukSekolah(School::find($event->school_id))->create();

    EventCommitteeMember::create([
        'school_id' => $event->school_id,
        'event_id' => $event->id,
        'user_id' => $pengawas->id,
        'name' => $pengawas->name,
        'position' => 'pengawas',
        'scope' => 'event',
        'status' => 'aktif',
    ]);

    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'title' => 'UAS '.$mapel->name,
        'exam_type' => 'Ujian akhir semester',
        'duration_minutes' => 90,
        'class_id' => [],
    ], $admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => $buka,
        'access_closes_at' => $tutup,
        'hard_end_at' => $akhir,
        'event_room_id' => $ruangEventId ?? $event->rooms()->pluck('id')->all(),
    ]);

    $penempatan = app(PenempatanService::class);
    $penempatan->tarikPeserta($ujian);
    $penempatan->sebar($ujian, $sesi);

    $ruang = $sesi->rooms()->orderBy('id')->get();

    tugaskanTiapRuang($ruang, $event, $admin, $pengawas);

    app(TokenSesi::class)->terbitkan($sesi, $admin->id);

    return ['ujian' => $ujian, 'sesi' => $sesi, 'ruang' => $ruang, 'pengawas' => $pengawas];
}

/**
 * Menugaskan satu pengawas berbeda per ruang untuk menghindari benturan jadwal, dengan mempertahankan $pertama di ruang pertama.
 *
 * @param  Illuminate\Support\Collection<int, ExamSessionRoom>  $ruang
 */
function tugaskanTiapRuang(
    Illuminate\Support\Collection $ruang,
    SchoolEvent $event,
    User $admin,
    ?User $pertama = null,
): void {
    foreach ($ruang as $i => $r) {
        if ($i === 0 && $pertama !== null) {
            app(PengawasService::class)->tugaskan($r, $pertama, $admin->id);

            continue;
        }

        $orang = User::factory()->pengawas()
            ->untukSekolah(School::find($event->school_id))
            ->create();

        EventCommitteeMember::create([
            'school_id' => $event->school_id,
            'event_id' => $event->id,
            'user_id' => $orang->id,
            'name' => $orang->name,
            'position' => 'pengawas',
            'scope' => 'event',
            'status' => 'aktif',
        ]);

        app(PengawasService::class)->tugaskan($r, $orang, $admin->id);
    }
}

it('menyusun satu ujian tiga sesi tanpa satu pun temuan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Sesi 2 dan 3 memakai ruang yang sama pada hari berbeda (bukan benturan).
    foreach ([2, 3] as $nomor) {
        $hari = '2026-12-0'.$nomor;

        $sesi = app(SesiService::class)->buat($data['ujian'], [
            'session_number' => $nomor,
            'access_opens_at' => $hari.' 07:30:00',
            'access_closes_at' => $hari.' 09:00:00',
            'hard_end_at' => $hari.' 09:30:00',
            'event_room_id' => $this->ruang->pluck('id')->all(),
        ]);

        app(PenempatanService::class)->sebar($data['ujian'], $sesi);

        // Pakai pengawas berbeda per sesi untuk membuktikan penugasan menempel pada ruang-sesi.
        tugaskanTiapRuang($sesi->rooms()->orderBy('id')->get(), $this->event, $this->admin);
    }

    $temuan = app(KonflikJadwal::class)->periksa($this->event->refresh());

    expect($temuan)->toBe([])
        ->and($data['ujian']->sessions()->count())->toBe(3);
});

it('menolak peserta ganda di satu ujian', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // tarikPeserta memakai updateOrCreate sehingga penarikan ulang tidak menggandakan peserta.
    $lagi = app(PenempatanService::class)->tarikPeserta($data['ujian']);

    $baris = ExamParticipant::query()->where('exam_id', $data['ujian']->id)->get();

    expect($lagi)->toBe(0)
        ->and($baris->count())->toBe($this->event->participants()->count());
});

it('melaporkan ruang yang melebihi kapasitas', function () {
    // Satu ruang 2 kursi untuk 4 peserta harus ditolak sebelum baris penempatan ditulis.
    $ruangKecil = $this->ruang->first();
    $ruangKecil->forceFill(['capacity_override' => 2])->save();

    $temuan = null;

    try {
        jadwalkan($this->event, $this->mapel, $this->admin, ruangEventId: [$ruangKecil->id]);
    } catch (DomainException $e) {
        $temuan = $e->getMessage();
    }

    expect($temuan)->toContain('kursi');
});

it('melaporkan pengawas yang ditugaskan di dua ruang bersamaan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Sesi kedua menumpang jendela sesi pertama di ruang berbeda dengan pengawas yang sama.
    $sesi2 = app(SesiService::class)->buat($data['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-01 08:00:00',
        'access_closes_at' => '2026-12-01 09:30:00',
        'hard_end_at' => '2026-12-01 10:00:00',
        'event_room_id' => [$this->ruang->last()->id],
    ]);

    $ruangSesi2 = $sesi2->rooms()->first();
    $temuan = null;

    try {
        app(PengawasService::class)->tugaskan($ruangSesi2, $data['pengawas'], $this->admin->id);
    } catch (ValidationException $e) {
        $temuan = $e->validator->errors()->first();
    }

    // Ditolak langsung saat penugasan (pencegahan pertama).
    expect($temuan)->toContain('ruang lain pada jam yang sama')
        ->and(SupervisionAssignment::query()->where('supervisor_id', $data['pengawas']->id)->count())->toBe(1);

    // Jika baris ditulis langsung melewati service, KonflikJadwal tetap mendeteksinya.
    $asesmen = $ruangSesi2->supervisors()->create([
        'school_id' => $this->sekolah->id,
        'supervisor_id' => $data['pengawas']->id,
        'status' => 'aktif',
    ]);

    expect($asesmen->exists)->toBeTrue();

    $jenis = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-pengawas');

    expect($jenis)->not->toBeEmpty();
});

it('melaporkan ruang yang dipakai dua sesi pada jam yang sama', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sesi2 = app(SesiService::class)->buat($data['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-01 08:00:00',
        'access_closes_at' => '2026-12-01 09:30:00',
        'hard_end_at' => '2026-12-01 10:00:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-ruang');

    expect($temuan)->not->toBeEmpty()
        ->and($temuan->first()['pesan'])->toContain('sudah dipakai');

    // Temuan harus menempel pada sesi_id untuk penandaan baris di tabel jadwal.
    expect($temuan->first()['sesi_id'])->not->toBeNull()
        ->and($temuan->contains(fn (array $t) => $t['sesi_id'] === $sesi2->id))->toBeTrue();
});

it('menerima dua sesi yang jendelanya bersentuhan tepat di batas', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Perbandingan jendela bersifat ketat (< bukan <=), sehingga batas yang tepat bersentuhan tidak bentrok.
    app(SesiService::class)->buat($data['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-01 09:30:00',
        'access_closes_at' => '2026-12-01 11:00:00',
        'hard_end_at' => '2026-12-01 11:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $benturan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-ruang');

    expect($benturan)->toBeEmpty();
});

/**
 * Membuat ujian kedua pada jam yang sama dengan kelas sasaran tertentu.
 *
 * @param  array<int, int>  $kelasIds  kelas sasaran; kosong = seluruh peserta event
 * @return array{ujian: Exam, sesi: ExamSession}
 */
function ujianJamSama(SchoolEvent $event, Subject $mapel, User $admin, array $kelasIds): array
{
    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'title' => 'Ujian '.$mapel->name,
        'exam_type' => 'Ujian akhir semester',
        'duration_minutes' => 90,
        'class_id' => $kelasIds,
    ], $admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $event->rooms()->pluck('id')->all(),
    ]);

    return ['ujian' => $ujian, 'sesi' => $sesi];
}

it('TIDAK melaporkan benturan peserta untuk dua ujian di tingkat berbeda pada jam yang sama', function () {
    $kelas7 = SchoolClass::query()->where('id', $this->event->classes()->pluck('class_id'))->firstOrFail();
    $kelas7->forceFill(['grade_level' => '7'])->save();

    $kelas8 = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'VIII-1-'.$this->event->id,
        'grade_level' => '8',
    ]);

    EventClass::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'class_id' => $kelas8->id,
    ]);

    $pertama = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'B. Indonesia 7',
        'duration_minutes' => 90,
        'class_id' => [$kelas7->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($pertama, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $mapel2 = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'BIN8-'.$this->event->id,
        'name' => 'B. Indonesia 8',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $mapel2->id,
    ]);

    ujianJamSama($this->event, $mapel2, $this->admin, [$kelas8->id]);

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-peserta');

    expect($temuan)->toBeEmpty();
});

it('melaporkan benturan peserta untuk dua ujian di TINGKAT YANG SAMA pada jam yang sama', function () {
    $kelas8 = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->firstOrFail();

    $kelas8->forceFill(['grade_level' => '8'])->save();

    $pertama = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'B. Indonesia 8',
        'duration_minutes' => 90,
        'class_id' => [$kelas8->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($pertama, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $mapel2 = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'SUN-'.$this->event->id,
        'name' => 'Bahasa Sunda',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $mapel2->id,
    ]);

    ujianJamSama($this->event, $mapel2, $this->admin, [$kelas8->id]);

    // Peserta harus disebar ke sesi karena benturanPeserta membandingkan exam_session_id.
    foreach ($this->event->exams()->with('sessions')->get() as $u) {
        app(PenempatanService::class)->tarikPeserta($u);

        foreach ($u->sessions as $s) {
            app(PenempatanService::class)->sebar($u, $s);
        }
    }

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-peserta');

    expect($temuan)->not->toBeEmpty();
});

it('TIDAK melaporkan benturan ruang untuk dua ujian tingkat berbeda di ruang yang sama', function () {
    // Dua ujian tingkat berbeda boleh memakai ruang dan jam yang sama tanpa dianggap benturan ruang.
    $kelas7 = SchoolClass::query()->where('id', $this->event->classes()->pluck('class_id'))->firstOrFail();
    $kelas7->forceFill(['grade_level' => '7'])->save();

    $kelas8 = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'VIII-2-'.$this->event->id,
        'grade_level' => '8',
    ]);

    EventClass::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'class_id' => $kelas8->id,
    ]);

    $pertama = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'B. Indonesia 7',
        'duration_minutes' => 90,
        'class_id' => [$kelas7->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($pertama, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $mapel2 = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'BIN8R-'.$this->event->id,
        'name' => 'B. Indonesia 8',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $mapel2->id,
    ]);

    $kedua = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $mapel2->id,
        'title' => 'B. Indonesia 8',
        'duration_minutes' => 90,
        'class_id' => [$kelas8->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($kedua, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-ruang');

    expect($temuan)->toBeEmpty();
});

it('tetap melaporkan benturan ruang untuk dua ujian di TINGKAT YANG SAMA', function () {
    $kelas8 = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->firstOrFail();

    $kelas8->forceFill(['grade_level' => '8'])->save();

    $pertama = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'B. Indonesia 8',
        'duration_minutes' => 90,
        'class_id' => [$kelas8->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($pertama, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $mapel2 = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'SUNR-'.$this->event->id,
        'name' => 'Bahasa Sunda',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $mapel2->id,
    ]);

    $kedua = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $mapel2->id,
        'title' => 'Bahasa Sunda 8',
        'duration_minutes' => 90,
        'class_id' => [$kelas8->id],
    ], $this->admin->id);

    app(SesiService::class)->buat($kedua, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-ruang');

    expect($temuan)->not->toBeEmpty();
});

it('memperlakukan ujian tanpa kelas sasaran sebagai SEMUA tingkat', function () {
    // Kelas sasaran kosong berarti seluruh peserta event sehingga bersinggungan dengan semua tingkat.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $mapel2 = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'ALL-'.$this->event->id,
        'name' => 'Ujian Umum',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $mapel2->id,
    ]);

    ujianJamSama($this->event, $mapel2, $this->admin, []);

    foreach ($this->event->exams()->with('sessions')->get() as $u) {
        app(PenempatanService::class)->tarikPeserta($u);

        foreach ($u->sessions as $s) {
            app(PenempatanService::class)->sebar($u, $s);
        }
    }

    $temuan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-peserta');

    expect($temuan)->not->toBeEmpty();

    expect($data['ujian']->id)->not->toBeNull();
});

it('membalas 404 untuk ujian milik sekolah lain', function () {
    $tahunLain = AcademicYear::factory()->untukSekolah($this->lain)->create();
    $semesterLain = Semester::factory()->create([
        'school_id' => $this->lain->id,
        'academic_year_id' => $tahunLain->id,
    ]);
    $adminLain = User::factory()->admin()->untukSekolah($this->lain)->create();
    $eventLain = siapkanEvent($this->lain, $tahunLain, $semesterLain, $adminLain);
    $data = jadwalkan($eventLain, $eventLain->subjects()->first()->subject, $adminLain);

    // Mengembalikan 404 (bukan 403) agar keberadaan resource sekolah lain tidak bocor.
    masukSebagai($this, $this->admin)->get("/admin/events/{$eventLain->id}/jadwal")
        ->assertNotFound();

    masukSebagai($this, $this->admin)->get("/admin/events/{$eventLain->id}/pengawas")
        ->assertNotFound();

    masukSebagai($this, $this->admin)->get("/admin/events/{$eventLain->id}/token")
        ->assertNotFound();

    masukSebagai($this, $this->admin)->put("/admin/events/{$eventLain->id}/ujian/{$data['ujian']->id}", ['title' => 'Dirusak'])
        ->assertNotFound();

    expect($data['ujian']->refresh()->title)->not->toBe('Dirusak');
});

it('menolak ujian milik event lain di sekolah yang sama', function () {
    // Sekolah sama sehingga tidak tertangkap scope tenant; harus ditolak oleh pemeriksaan milik event di controller.
    $lain = siapkanEvent($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data = jadwalkan($lain, $lain->subjects()->first()->subject, $this->admin);

    masukSebagai($this, $this->admin)->put("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}", [
        'title' => 'Dirusak',
        'duration_minutes' => 60,
    ])
        ->assertNotFound();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/mulai")
        ->assertNotFound();

    expect($data['ujian']->refresh()->title)->not->toBe('Dirusak');
});

it('menolak sesi milik ujian lain di URL ujian yang sama', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $lain = jadwalkan($this->event, $this->mapel, $this->admin);

    // Kedua sesi di event sama sehingga harus ditangkap oleh pastikanSesiMilikUjian.
    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$lain['sesi']->id}/mulai")
        ->assertNotFound();
});

it('menolak token milik event lain', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $lain = siapkanEvent($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $lainData = jadwalkan($lain, $lain->subjects()->first()->subject, $this->admin);

    $token = ExamToken::query()->where('exam_session_id', $lainData['sesi']->id)->first();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/token/{$token->id}/cabut")
        ->assertNotFound();

    expect($token->refresh()->revoked_at)->toBeNull();
});

it('menolak ruang-sesi milik event lain saat menugaskan pengawas', function () {
    $lain = siapkanEvent($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $lainData = jadwalkan($lain, $lain->subjects()->first()->subject, $this->admin);

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/pengawas/ruang/{$lainData['ruang']->first()->id}", [
        'supervisor_id' => $this->admin->id,
    ])
        ->assertNotFound();
});

it('menerbitkan satu token per sesi dan mencabut yang lama', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $pertama = ExamToken::query()->where('exam_session_id', $data['sesi']->id)->first();

    expect($pertama->revoked_at)->toBeNull();

    $kedua = app(TokenSesi::class)->terbitkan($data['sesi'], $this->admin->id);

    // Menerbitkan ulang harus mencabut token lama agar hanya satu token aktif per sesi.
    expect($pertama->refresh()->revoked_at)->not->toBeNull()
        ->and($kedua['token']->revoked_at)->toBeNull()
        ->and(ExamToken::query()->where('exam_session_id', $data['sesi']->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('menolak token di luar jendela berlakunya', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $token = ExamToken::query()->where('exam_session_id', $data['sesi']->id)->first();

    // Sesi dijadwalkan untuk Desember sehingga token belum masuk jendela berlakunya.
    expect($token->berlaku())->toBeFalse()
        ->and($token->status(false))->toBe(StatusToken::Draft)
        ->and(app(TokenSesi::class)->bacaBerwenang($token, $this->admin))->toBeNull();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/token/{$token->id}/baca")
        ->assertRedirect();

    // Pembacaan yang ditolak tidak boleh menulis baris riwayat.
    expect($token->views()->count())->toBe(0);
});

it('mencatat setiap pembacaan token yang berwenang', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $token = ExamToken::query()->where('exam_session_id', $data['sesi']->id)->first();

    $token->forceFill([
        'valid_from' => now()->subMinutes(10),
        'valid_until' => now()->addHour(),
    ])->save();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/token/{$token->id}/baca")
        ->assertRedirect()
        ->assertSessionHas('kode_token');

    expect($token->views()->count())->toBe(1)
        ->and($token->views()->first()->user_id)->toBe($this->admin->id)
        ->and($token->status(true))->toBe(StatusToken::Dibuka);
});

it('tidak memengaruhi token sesi lain saat satu token dicabut', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sesi2 = app(SesiService::class)->buat($data['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-02 07:30:00',
        'access_closes_at' => '2026-12-02 09:00:00',
        'hard_end_at' => '2026-12-02 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    // TokenSesi mensyaratkan setiap ruang sesi sudah memiliki pengawas.
    tugaskanTiapRuang($sesi2->rooms()->orderBy('id')->get(), $this->event, $this->admin);

    $token2 = app(TokenSesi::class)->terbitkan($sesi2, $this->admin->id)['token'];

    $token1 = ExamToken::query()->where('exam_session_id', $data['sesi']->id)->whereNull('revoked_at')->first();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/token/{$token1->id}/cabut")
        ->assertRedirect();

    expect($token1->refresh()->revoked_at)->not->toBeNull()
        ->and($token2->refresh()->revoked_at)->toBeNull();
});

it('menolak menerbitkan token untuk sesi yang belum punya pengawas', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Tanpa Pengawas',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => [$this->ruang->first()->id],
    ]);

    $pesan = null;

    try {
        app(TokenSesi::class)->terbitkan($sesi, $this->admin->id);
    } catch (DomainException $e) {
        $pesan = $e->getMessage();
    }

    expect($pesan)->toContain('belum punya pengawas')
        ->and(ExamToken::query()->where('exam_session_id', $sesi->id)->count())->toBe(0);
});

it('menolak sesi yang batas mulainya mendahului pembukaannya', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Jendela Terbalik',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    // Validasi ditegakkan di SesiService agar berlaku juga di luar Form Request.
    expect(fn () => app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 09:00:00',
        'access_closes_at' => '2026-12-01 07:30:00',
        'hard_end_at' => '2026-12-01 09:30:00',
    ]))->toThrow(ValidationException::class);
});

it('menolak batas akhir mutlak yang lebih awal dari batas mulai', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Akhir Terlalu Awal',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    expect(fn () => app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 10:00:00',
        'hard_end_at' => '2026-12-01 09:00:00',
    ]))->toThrow(ValidationException::class);
});

it('menolak membuka sesi yang ruangnya belum punya pengawas', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Belum Diawasi',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => [$this->ruang->first()->id],
    ]);

    $sesi->forceFill(['status' => StatusSesi::Siap])->save();

    expect(fn () => app(SesiService::class)->mulai($sesi))
        ->toThrow(DomainException::class);

    expect($sesi->refresh()->status)->toBe(StatusSesi::Siap);
});

it('menyiapkan sesi lalu membukanya', function () {
    // Memverifikasi transisi lengkap Draft -> Siap -> Berjalan lewat rute.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Draft);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/siapkan")
        ->assertSessionHasNoErrors();

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Siap);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/mulai")
        ->assertSessionHasNoErrors();

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Berjalan);
});

it('menolak menyiapkan sesi yang sudah berjalan', function () {
    // Transisi ilegal Berjalan -> Siap harus mengembalikan flash galat, bukan 500.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    app(SesiService::class)->siapkan($data['sesi']);
    app(SesiService::class)->mulai($data['sesi']);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/siapkan")
        ->assertSessionHas('galat');

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Berjalan);
});

it('menolak sesi milik ujian lain lewat rute siapkan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $lain = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$lain['sesi']->id}/siapkan")
        ->assertNotFound();

    expect($lain['sesi']->refresh()->status)->toBe(StatusSesi::Draft);
});

it('membatalkan sesi, mencatat alasannya, dan mencabut tokennya', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    expect($data['sesi']->tokenAktif())->not->toBeNull();

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/batal", [
            'alasan' => 'Listrik padam di seluruh gedung',
        ])
        ->assertSessionHas('sukses');

    $sesi = $data['sesi']->refresh();

    expect($sesi->status)->toBe(StatusSesi::Batal)
        ->and($sesi->cancel_reason)->toBe('Listrik padam di seluruh gedung')
        ->and($sesi->cancelled_at)->not->toBeNull()
        // Membatalkan sesi harus sekaligus mencabut token aktifnya.
        ->and($sesi->tokenAktif())->toBeNull();
});

it('membatalkan sesi tanpa alasan, dan menyimpannya sebagai kosong', function () {
    // Alasan opsional harus tersimpan sebagai null, bukan string kosong.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/batal")
        ->assertSessionHas('sukses');

    expect($data['sesi']->refresh()->cancel_reason)->toBeNull();
});

it('membatalkan sesi yang sudah berjalan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    app(SesiService::class)->siapkan($data['sesi']);
    app(SesiService::class)->mulai($data['sesi']);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/batal")
        ->assertSessionHas('sukses');

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Batal);
});

it('menolak membatalkan sesi yang sudah selesai, dan tidak menyentuhnya', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    app(SesiService::class)->siapkan($data['sesi']);
    app(SesiService::class)->mulai($data['sesi']);
    app(SesiService::class)->tutup($data['sesi']);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/batal")
        ->assertSessionHas('galat');

    $sesi = $data['sesi']->refresh();

    expect($sesi->status)->toBe(StatusSesi::Selesai)
        ->and($sesi->cancelled_at)->toBeNull();
});

it('menolak sesi milik ujian lain lewat rute batal', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $lain = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$lain['sesi']->id}/batal")
        ->assertNotFound();

    expect($lain['sesi']->refresh()->status)->toBe(StatusSesi::Draft);
});

it('membatalkan sesi yang berita acaranya sudah final - satu-satunya jalan keluar', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    SessionReport::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $data['ruang']->first()->id,
        'status' => 'final',
        'created_by' => $this->admin->id,
    ]);

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}")
        ->assertSessionHas('galat', fn (string $pesan) => str_contains($pesan, 'Batalkan'));

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/batal", [
            'alasan' => 'Ruang dipakai kegiatan lain',
        ])
        ->assertSessionHas('sukses');

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Batal)
        // Berita acara final tetap dipertahankan saat sesi dibatalkan.
        ->and(SessionReport::query()->where('exam_session_room_id', $data['ruang']->first()->id)->exists())->toBeTrue();
});

it('menghapus sesi yang kode pindainya sudah punya pengakuan siswa', function () {
    // Penghapusan sesi harus membersihkan attendance_scan_codes dan attendance_acknowledgements sebelum FK RESTRICT memblokir.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $ruang = $data['ruang']->first();
    $peserta = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->firstOrFail();

    $kode = AttendanceScanCode::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruang->id,
        'code_hash' => hash_hmac('sha256', 'uji-regresi', (string) config('app.key')),
        'issued_at' => now(),
        'expires_at' => now()->addMinute(),
    ]);

    AttendanceAcknowledgement::create([
        'school_id' => $this->sekolah->id,
        'attendance_scan_code_id' => $kode->id,
        'exam_participant_id' => $peserta->id,
        'scanned_at' => now(),
        'status' => 'menunggu',
    ]);

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}")
        ->assertSessionHas('sukses');

    expect(ExamSession::query()->find($data['sesi']->id))->toBeNull()
        ->and(AttendanceScanCode::query()->where('id', $kode->id)->exists())->toBeFalse()
        ->and(AttendanceAcknowledgement::query()->where('exam_participant_id', $peserta->id)->exists())->toBeFalse();
});

it('mengirim alasan pembatalan di baris jadwal', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    app(SesiService::class)->batalkan($data['sesi'], 'Gedung dipakai pemilu');

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('baris.0.status', 'batal')
            ->where('baris.0.status_label', 'Batal')
            ->where('baris.0.alasan_batal', 'Gedung dipakai pemilu')
            ->whereNot('baris.0.dibatalkan_pada', null)
        );
});

it('tidak memindahkan event saat sesinya dibatalkan', function () {
    // Berbeda dengan tutup(), membatalkan sesi tidak memindahkan status event.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sebelum = $this->event->refresh()->status;

    app(SesiService::class)->batalkan($data['sesi']);

    expect($this->event->refresh()->status)->toBe($sebelum);
});

it('tidak lagi mengirim status ujian ke panel', function () {
    // Kolom exams.status sudah dihapus sehingga tidak boleh dikirim lagi sebagai prop.
    jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->missing('ujian.0.status')
            ->has('ujian.0.sesi')
        );
});

it('mewarisi paket yang sudah terpasang di mapel saat ujian dibuat', function () {
    // Jika mapel sudah dipasangi paket di event, pembuatan ujian otomatis mewarisi paket dan membekukan snapshotnya.
    $sekolah = School::find($this->event->school_id);
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create();

    $paket = QuestionPackage::factory()->oleh($guru, $this->mapel)->siap()->create([
        'name' => 'Paket '.$this->mapel->name,
    ]);

    QuestionPackageItem::factory()->create([
        'school_id' => $this->event->school_id,
        'question_package_id' => $paket->id,
        'question_id' => Question::factory()->oleh($guru, $this->mapel)->create()->id,
    ]);

    $baris = $this->event->subjects()->where('subject_id', $this->mapel->id)->firstOrFail();

    app(PemasanganPaket::class)->pasang((int) $baris->id, $paket->id, $this->admin->id);

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/ujian", [
        'subject_id' => $this->mapel->id,
        'title' => 'ASAS '.$this->mapel->name,
        'duration_minutes' => 90,
        'class_id' => [],
    ])->assertSessionHasNoErrors();

    $ujian = Exam::query()->orderByDesc('id')->firstOrFail();

    expect($ujian->question_package_id)->toBe($paket->id)
        // Pastikan snapshot exam_questions ikut tertulis, bukan hanya kolom question_package_id.
        ->and(ExamQuestion::query()->where('exam_id', $ujian->id)->count())->toBe(1);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('ujian.0.ada_paket', true)
        );
});

it('membangkitkan judul ujian dari jenis event, mapel, dan tingkat', function () {
    // Tanpa judul eksplisit, server membangkitkan judul dari jenis event, mapel, dan tingkat.
    $this->event->forceFill(['event_type' => 'Ujian tengah semester'])->save();

    // Tetapkan grade_level eksplisit karena SubjectFactory mengacak nilainya (termasuk null).
    $this->mapel->forceFill(['grade_level' => 'IX'])->save();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/ujian", [
        'subject_id' => $this->mapel->id,
        'duration_minutes' => 60,
        'class_id' => [],
    ])->assertSessionHasNoErrors();

    $ujian = Exam::query()->orderByDesc('id')->firstOrFail();

    expect($ujian->title)->toBe('Ujian tengah semester - '.$this->mapel->name.' #IX')
        // exam_type tetap menyalin jenis event untuk kompatibilitas laporan.
        ->and($ujian->exam_type)->toBe('Ujian tengah semester');
});

it('mengambil tingkat dari kelas sasaran, bukan dari mapelnya', function () {
    $kelas = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->firstOrFail();

    $kelas->forceFill(['grade_level' => '7'])->save();

    $this->mapel->forceFill(['grade_level' => '9'])->save();

    masukSebagai($this, $this->admin)->post("/admin/events/{$this->event->id}/ujian", [
        'subject_id' => $this->mapel->id,
        'duration_minutes' => 60,
        'class_id' => [$kelas->id],
    ])->assertSessionHasNoErrors();

    $ujian = Exam::query()->orderByDesc('id')->firstOrFail();

    expect($ujian->title)->toBe(
        $this->event->event_type.' - '.$this->mapel->name.' #7',
    );
});

it('tidak menulis tingkat bila kelas sasarannya mencampur dua tingkat', function () {
    $kelas = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->firstOrFail();

    $kelas->forceFill(['grade_level' => '7'])->save();

    $kedua = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'X-2-'.$this->event->id,
        'grade_level' => '9',
    ]);

    EventClass::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'class_id' => $kedua->id,
    ]);

    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'duration_minutes' => 60,
        'class_id' => [$kelas->id, $kedua->id],
    ], $this->admin->id);

    expect($ujian->title)->toBe($this->event->event_type.' - '.$this->mapel->name)
        ->and($ujian->title)->not->toContain('#');
});

it('tetap memakai judul eksplisit yang dikirim pemanggil', function () {
    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Susulan '.$this->mapel->name,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    expect($ujian->title)->toBe('Susulan '.$this->mapel->name);
});

it('mengirim jenis event ke panel jadwal untuk pratinjau judul', function () {
    // Prop event.jenis diperlukan frontend untuk pratinjau judul ujian.
    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('event.jenis', 'Ujian akhir semester')
            ->missing('jenis_ujian')
        );
});

it('membekukan paket yang dipasang sesudah ujiannya lahir, saat sesinya disiapkan', function () {
    // Paket yang dipasang setelah ujian dibuat harus dibekukan saat sesi disiapkan.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    expect($data['ujian']->question_package_id)->toBeNull()
        ->and(ExamQuestion::query()->where('exam_id', $data['ujian']->id)->count())->toBe(0);

    $sekolah = School::find($this->event->school_id);
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create();

    $paket = QuestionPackage::factory()->oleh($guru, $this->mapel)->siap()->create([
        'name' => 'Paket '.$this->mapel->name,
    ]);

    foreach (range(1, 3) as $i) {
        QuestionPackageItem::factory()->create([
            'school_id' => $this->event->school_id,
            'question_package_id' => $paket->id,
            'question_id' => Question::factory()->oleh($guru, $this->mapel)->create()->id,
            'position' => $i,
        ]);
    }

    $baris = $this->event->subjects()->where('subject_id', $this->mapel->id)->firstOrFail();

    app(PemasanganPaket::class)->pasang((int) $baris->id, $paket->id, $this->admin->id);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/siapkan")
        ->assertSessionHasNoErrors();

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Siap)
        ->and($data['ujian']->refresh()->question_package_id)->toBe($paket->id)
        ->and(ExamQuestion::query()->where('exam_id', $data['ujian']->id)->count())->toBe(3);
});

it('menolak menyiapkan sesi ketika paket mapelnya belum berisi butir soal', function () {
    // Paket tanpa butir soal harus ditolak saat menyiapkan sesi sebelum status berpindah.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sekolah = School::find($this->event->school_id);
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create();

    $kosong = QuestionPackage::factory()->oleh($guru, $this->mapel)->siap()->create([
        'name' => 'Paket Kosong',
    ]);

    $baris = $this->event->subjects()->where('subject_id', $this->mapel->id)->firstOrFail();

    app(PemasanganPaket::class)->pasang((int) $baris->id, $kosong->id, $this->admin->id);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}/siapkan")
        ->assertSessionHasErrors('question_package_id');

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Draft)
        ->and(ExamQuestion::query()->where('exam_id', $data['ujian']->id)->count())->toBe(0);
});

it('menolak menyebar peserta ketika kursinya kurang', function () {
    $kecil = $this->ruang->first();
    $kecil->forceFill(['capacity_override' => 1])->save();

    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'Kursi Kurang',
        'duration_minutes' => 60,
        'class_id' => [],
    ], $this->admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => [$kecil->id],
    ]);

    app(PenempatanService::class)->tarikPeserta($ujian);

    expect(fn () => app(PenempatanService::class)->sebar($ujian, $sesi))
        ->toThrow(DomainException::class);

    // Penolakan harus terjadi sebelum satu baris penempatan pun ditulis.
    expect(ExamParticipant::query()->whereNotNull('exam_session_room_id')->count())->toBe(0);
});

it('menolak menandai event siap selama masih ada benturan ruang', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sesi2 = app(SesiService::class)->buat($data['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-01 08:00:00',
        'access_closes_at' => '2026-12-01 09:30:00',
        'hard_end_at' => '2026-12-01 10:00:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    app(PenempatanService::class)->sebar($data['ujian'], $sesi2);

    foreach ($sesi2->rooms()->orderBy('id')->get() as $i => $r) {
        app(PengawasService::class)->tugaskan(
            $r,
            User::factory()->pengawas()->untukSekolah($this->sekolah)->create(),
            $this->admin->id,
        );
    }

    $data['sesi']->forceFill([
        'access_opens_at' => now()->subMinutes(30),
        'access_closes_at' => now()->addHour(),
        'hard_end_at' => now()->addHours(2),
    ])->save();

    $sesi2->forceFill([
        'access_opens_at' => now()->addMinutes(15),
        'access_closes_at' => now()->addHours(2),
        'hard_end_at' => now()->addHours(3),
    ])->save();

    ExamToken::query()
        ->whereIn('exam_session_id', [$data['sesi']->id, $sesi2->id])
        ->update(['valid_from' => now()->subMinutes(30), 'valid_until' => now()->addHours(3)]);

    foreach ([$data['sesi'], $sesi2] as $s) {
        $s->forceFill(['status' => StatusSesi::Siap])->save();
    }

    $status = app(EventStatusService::class);
    $status->pindah($this->event, EventStatus::Preparation);

    $pesan = null;

    try {
        $status->pindah($this->event->refresh(), EventStatus::Ready);
    } catch (DomainException $e) {
        $pesan = $e->getMessage();
    }

    expect($pesan)->not->toBeNull()
        ->and($this->event->refresh()->status)->toBe(EventStatus::Preparation);
});

it('merender ketiga laman ujian dengan datanya', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->has('baris', 1)
            ->has('validasi', 4)
            ->where('angka.ujian', 1)
            ->where('angka.sesi', 1)
        );

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/pengawas")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Pengawas')
            ->has('baris', 2)
            ->where('angka.tanpa_pengawas', 0)
            ->where('angka.ditugaskan', 2)
        );

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/token")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Token')
            ->has('baris', 1)
            ->where('angka.bertoken', 1)
            ->where('angka.dibuka', 0)
        );
});

it('mengirim nada chip token dari server, bukan dari nadaStatus()', function () {
    jadwalkan($this->event, $this->mapel, $this->admin);

    // Nada chip harus datang dari StatusToken::nada() di server, bukan fallback nadaStatus() di frontend.
    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/token")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('baris.0.status', StatusToken::Draft->value)
            ->where('baris.0.status_nada', StatusToken::Draft->nada())
        );
});

it('menghitung butir kesiapan ujian secara nyata', function () {
    $admin = $this->admin;
    $sekolah = $this->sekolah;

    $laporan = app(EventReadiness::class)->periksa($this->event);

    $ujianButir = collect($laporan['butir'])->keyBy('kunci');

    expect($ujianButir['jadwal']['keadaan'])->toBe('belum')
        ->and($ujianButir['pengawas']['keadaan'])->toBe('belum')
        ->and($ujianButir['token']['keadaan'])->toBe('belum')
        ->and($ujianButir['kapasitas']['keadaan'])->toBe('belum')
        // Mapel sudah ditetapkan tetapi belum dipasangi paket sehingga statusnya 'belum'.
        ->and($ujianButir['paket']['keadaan'])->toBe('belum')
        ->and($ujianButir['paket']['keterangan'])->toContain('Belum ada paket soal untuk:');

    $data = jadwalkan($this->event, $this->mapel, $admin);

    $data['sesi']->forceFill([
        'access_opens_at' => now()->subMinutes(30),
        'access_closes_at' => now()->addHour(),
        'hard_end_at' => now()->addHours(2),
        'status' => StatusSesi::Siap,
    ])->save();

    ExamToken::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->update(['valid_from' => now()->subMinutes(30), 'valid_until' => now()->addHours(2)]);

    // Pasang paket lewat service agar riwayat pemasangan ikut tertulis.
    $sekolah = School::find($this->event->school_id);
    $guruPenulis = User::factory()->guru()->untukSekolah($sekolah)->create();

    $paket = QuestionPackage::factory()->oleh($guruPenulis, $this->mapel)->siap()->create([
        'name' => 'Paket '.$this->mapel->name,
    ]);

    QuestionPackageItem::factory()->create([
        'school_id' => $this->event->school_id,
        'question_package_id' => $paket->id,
        'question_id' => Question::factory()->oleh($guruPenulis, $this->mapel)->create()->id,
    ]);

    app(PemasanganPaket::class)->pasang(
        (int) $this->event->subjects()->first()->id,
        (int) $paket->id,
        (int) $admin->id,
    );

    $laporan = app(EventReadiness::class)->periksa($this->event->refresh());
    $ujianButir = collect($laporan['butir'])->keyBy('kunci');

    expect($ujianButir['jadwal']['keadaan'])->toBe('ok')
        ->and($ujianButir['pengawas']['keadaan'])->toBe('ok')
        ->and($ujianButir['token']['keadaan'])->toBe('ok')
        ->and($ujianButir['kapasitas']['keadaan'])->toBe('ok')
        ->and($ujianButir['paket']['keadaan'])->toBe('ok')
        ->and($laporan['menunggu'])->toBe(0)
        ->and($laporan['gagal'])->toBe(0);
});

it('mengubah ujian dari laman jadwal', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $kelas = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->first();

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}",
        [
            'subject_id' => $this->mapel->id,
            'title' => 'UAS Matematika Revisi',
            'exam_type' => 'Try out',
            'instructions' => 'Baca soal dengan teliti.',
            'duration_minutes' => 120,
            'max_attempts' => 3,
            'class_id' => [$kelas->id],
            'shuffle_questions' => true,
            'group_questions_by_type' => true,
            'allow_back_navigation' => false,
        ],
    )->assertRedirect();

    $ujian = $data['ujian']->refresh();

    expect($ujian->title)->toBe('UAS Matematika Revisi')
        ->and($ujian->exam_type)->toBe('Try out')
        ->and($ujian->instructions)->toBe('Baca soal dengan teliti.')
        ->and($ujian->duration_minutes)->toBe(120)
        ->and($ujian->max_attempts)->toBe(3)
        ->and($ujian->shuffle_questions)->toBeTrue()
        ->and($ujian->group_questions_by_type)->toBeTrue()
        ->and($ujian->allow_back_navigation)->toBeFalse()
        ->and($ujian->classes()->pluck('class_id')->all())->toBe([$kelas->id]);
});

it('mengirim nilai ujian untuk panel ubah', function () {
    // Panel ubah membutuhkan mapel_id, jenis, dan kelas_id agar menyimpan form tidak menghapus kelas sasaran.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $kelas = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->first();

    app(ExamRegistrar::class)->perbarui($data['ujian'], [
        'exam_type' => 'Try out',
        'instructions' => 'Kerjakan sendiri.',
        'max_attempts' => 2,
        'shuffle_questions' => true,
        'group_questions_by_type' => true,
        'allow_back_navigation' => false,
        'class_id' => [$kelas->id],
    ]);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('ujian.0.mapel_id', $this->mapel->id)
            ->where('ujian.0.jenis', 'Try out')
            ->where('ujian.0.instruksi', 'Kerjakan sendiri.')
            ->where('ujian.0.percobaan', 2)
            ->where('ujian.0.acak_soal', true)
            ->where('ujian.0.urut_jenis_soal', true)
            ->where('ujian.0.boleh_kembali', false)
            ->where('ujian.0.kelas_id', [$kelas->id])
            ->where('ujian.0.ada_paket', false)
        );
});

it('mengurutkan soal pilihan ganda lebih dulu saat group_questions_by_type aktif', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $ujian = $data['ujian'];
    $ujian->forceFill([
        'group_questions_by_type' => true,
        'shuffle_questions' => true,
    ])->save();

    \App\Domain\Exam\Models\ExamQuestion::query()->where('exam_id', $ujian->id)->delete();

    $buatButir = function (int $posisi, \App\Domain\Question\Enums\JenisSoal $jenis) use ($ujian) {
        return \App\Domain\Exam\Models\ExamQuestion::create([
            'school_id' => $ujian->school_id,
            'exam_id' => $ujian->id,
            'position' => $posisi,
            'bobot' => 1,
            'question_id' => $posisi,
            'kode' => "Q-{$posisi}",
            'jenis' => $jenis,
            'tingkat' => 'sedang',
            'judul' => "Soal {$posisi}",
            'soal_json' => ['teks' => "Pertanyaan {$posisi}"],
            'opsi_json' => $jenis === \App\Domain\Question\Enums\JenisSoal::PilihanGanda
                ? [['id' => 1, 'label' => 'A', 'teks' => 'Opsi A'], ['id' => 2, 'label' => 'B', 'teks' => 'Opsi B']]
                : [],
            'butir_json' => [],
            'kunci_json' => [],
            'rubrik_json' => [],
            'skor_json' => [],
            'pembahasan_json' => [],
            'media_json' => [],
            'dibekukan_pada' => now(),
            'created_at' => now(),
        ]);
    };

    $buatButir(1, \App\Domain\Question\Enums\JenisSoal::Uraian);
    $buatButir(2, \App\Domain\Question\Enums\JenisSoal::PilihanGanda);
    $buatButir(3, \App\Domain\Question\Enums\JenisSoal::IsianSingkat);
    $buatButir(4, \App\Domain\Question\Enums\JenisSoal::PilihanGanda);

    $peserta = \App\Domain\Exam\Models\ExamParticipant::query()
        ->where('exam_id', $ujian->id)
        ->firstOrFail();

    \App\Domain\Attendance\Models\AttendanceRecord::query()->updateOrCreate(
        ['exam_participant_id' => $peserta->id],
        [
            'school_id' => $ujian->school_id,
            'attendance_status' => \App\Domain\Attendance\Enums\StatusPresensi::Hadir->value,
            'verified_at' => now(),
            'pelaku_label' => 'Pengawas Test',
        ],
    );

    $terbit = app(\App\Domain\Exam\Services\TokenSesi::class)->terbitkan($peserta->session, $this->admin->id);

    masukSebagai($this, $peserta->student)
        ->post("/siswa/ujian/{$peserta->id}/gerbang", ['token' => $terbit['kode']])
        ->assertRedirect();

    $attempt = \App\Domain\Attendance\Models\ExamAttempt::query()
        ->where('exam_participant_id', $peserta->id)
        ->firstOrFail();

    $jenisUrut = \App\Domain\Attendance\Models\AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt->id)
        ->with('soal:id,jenis')
        ->orderBy('display_order')
        ->get()
        ->map(fn ($aq) => $aq->soal->jenis->value)
        ->all();

    expect($jenisUrut)->toBe([
        'pilihan_ganda',
        'pilihan_ganda',
        'isian_singkat',
        'uraian',
    ]);
});

it('mengirim TINGKAT pada pilihan mapel, supaya varian satu mapel bisa dibedakan', function () {
    // Beberapa mapel dapat memiliki nama sama dengan tingkat berbeda, sehingga prop tingkat wajib dikirim.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $saudara = Subject::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'PABK-8',
        'name' => 'Pendidikan Agama dan Budi Pekerti',
        'grade_level' => '8',
    ]);

    EventSubject::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $saudara->id,
    ]);

    $this->mapel->forceFill([
        'code' => 'PABK-7',
        'name' => 'Pendidikan Agama dan Budi Pekerti',
        'grade_level' => '7',
    ])->save();

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('mapel', fn ($m) => collect($m)->contains(
                fn (array $x) => $x['id'] === $saudara->id && $x['tingkat'] === '8',
            ))
            ->where('mapel', fn ($m) => collect($m)->contains(
                fn (array $x) => $x['id'] === $this->mapel->id && $x['tingkat'] === '7',
            ))
        );

    expect($data['ujian']->id)->not->toBeNull();
});

it('mengirim tingkat kelas sasaran pada setiap ujian, supaya tingkat tidak tertukar', function () {
    // Mengirim daftar tingkat kelas sasaran agar ujian mapel sama lintas tingkat tidak tertukar.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $kelas = SchoolClass::query()
        ->where('id', $this->event->classes()->pluck('class_id'))
        ->firstOrFail();

    $kelas->forceFill(['grade_level' => '10'])->save();

    app(ExamRegistrar::class)->perbarui($data['ujian'], [
        'title' => $data['ujian']->title,
        'duration_minutes' => 90,
        'class_id' => [$kelas->id],
    ]);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('ujian.0.tingkat', ['10'])
        );
});

it('mengirim tingkat kosong bila kelas sasarannya mencampur dua tingkat', function () {
    // Ujian tanpa kelas sasaran berlaku untuk seluruh peserta event sehingga daftar tingkatnya kosong.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    app(ExamRegistrar::class)->perbarui($data['ujian'], [
        'title' => $data['ujian']->title,
        'duration_minutes' => 90,
        'class_id' => [],
    ]);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('ujian.0.tingkat', [])
        );
});

it('menyimpan waktu minimal pengerjaan dan mengirimkannya ke laman jadwal', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->put("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}", [
            'subject_id' => $this->mapel->id,
            'title' => $data['ujian']->title,
            'duration_minutes' => 120,
            'min_duration_minutes' => 100,
            'class_id' => [],
        ])
        ->assertSessionHas('sukses');

    expect($data['ujian']->refresh()->min_duration_minutes)->toBe(100);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('ujian.0.minimal', 100)
        );
});

it('menolak waktu minimal yang melebihi durasi ujian', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->put("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}", [
            'subject_id' => $this->mapel->id,
            'title' => $data['ujian']->title,
            'duration_minutes' => 60,
            'min_duration_minutes' => 100,
            'class_id' => [],
        ])
        ->assertSessionHasErrors('min_duration_minutes');

    expect($data['ujian']->refresh()->min_duration_minutes)->toBeNull();
});

it('mempertahankan waktu minimal bila form ubah tidak mengirimnya', function () {
    // Memakai array_key_exists sehingga kunci yang tidak dikirim mempertahankan nilai lama.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $data['ujian']->forceFill(['duration_minutes' => 120, 'min_duration_minutes' => 90])->save();

    app(ExamRegistrar::class)->perbarui($data['ujian'], [
        'title' => 'Judul baru',
        'duration_minutes' => 120,
    ]);

    expect($data['ujian']->refresh()->min_duration_minutes)->toBe(90);
});

it('menolak mapel yang tidak ditetapkan di event ini saat ujian diubah', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Mapel milik sekolah sama tetapi tidak terdaftar di event ini; ditolak oleh validasi controller.
    $asing = Subject::factory()->create(['school_id' => $this->event->school_id]);

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}",
        [
            'subject_id' => $asing->id,
            'title' => 'UAS',
            'duration_minutes' => 60,
        ],
    )->assertSessionHasErrors('subject_id');

    expect($data['ujian']->refresh()->subject_id)->toBe($this->mapel->id);
});

it('mengunci mapel ujian yang soalnya sudah dibekukan', function () {
    // Mapel dikunci setelah paket soal dibekukan agar snapshot tidak terpisah dari mapelnya.
    $sekolah = School::find($this->event->school_id);
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create();

    $paket = QuestionPackage::factory()->oleh($guru, $this->mapel)->siap()->create([
        'name' => 'Paket '.$this->mapel->name,
    ]);

    QuestionPackageItem::factory()->create([
        'school_id' => $this->event->school_id,
        'question_package_id' => $paket->id,
        'question_id' => Question::factory()->oleh($guru, $this->mapel)->create()->id,
    ]);

    $ujian = app(ExamRegistrar::class)->buat($this->event, [
        'subject_id' => $this->mapel->id,
        'title' => 'UAS '.$this->mapel->name,
        'duration_minutes' => 60,
        'question_package_id' => $paket->id,
        'class_id' => [],
    ], $this->admin->id);

    expect($ujian->question_package_id)->not->toBeNull();

    $lain = Subject::factory()->create(['school_id' => $sekolah->id]);

    EventSubject::create([
        'school_id' => $sekolah->id,
        'event_id' => $this->event->id,
        'subject_id' => $lain->id,
    ]);

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$ujian->id}",
        [
            'subject_id' => $lain->id,
            'title' => 'UAS',
            'duration_minutes' => 60,
        ],
    )->assertSessionHasErrors('subject_id');

    expect($ujian->refresh()->subject_id)->toBe($this->mapel->id);

    // Field lain (judul, durasi) tetap dapat diperbarui selama mapel tidak berubah.
    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$ujian->id}",
        [
            'subject_id' => $this->mapel->id,
            'title' => 'UAS Matematika (revisi)',
            'duration_minutes' => 100,
        ],
    )->assertRedirect()->assertSessionHasNoErrors();

    expect($ujian->refresh()->title)->toBe('UAS Matematika (revisi)')
        ->and($ujian->duration_minutes)->toBe(100)
        ->and($ujian->question_package_id)->toBe($paket->id);
});

it('menolak Guru mengubah ujian', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();

    masukSebagai($this, $guru)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}",
        [
            'subject_id' => $this->mapel->id,
            'title' => 'Dirusak',
            'duration_minutes' => 60,
        ],
    )->assertForbidden();

    expect($data['ujian']->refresh()->title)->not->toBe('Dirusak');
});

it('mengubah jendela waktu dan ruang sebuah sesi', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $ruangPertama = $data['ruang']->first();

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}",
        [
            'access_opens_at' => '2026-12-02 08:00',
            'access_closes_at' => '2026-12-02 09:30',
            'hard_end_at' => '2026-12-02 10:00',
            'event_room_id' => [$ruangPertama->event_room_id],
        ],
    )->assertRedirect();

    $sesi = $data['sesi']->refresh();

    expect($sesi->access_opens_at->format('Y-m-d H:i'))->toBe('2026-12-02 08:00')
        ->and($sesi->access_closes_at->format('Y-m-d H:i'))->toBe('2026-12-02 09:30')
        ->and($sesi->hard_end_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00')
        ->and($sesi->rooms()->pluck('event_room_id')->all())->toBe([$ruangPertama->event_room_id]);
});

it('mengirim nilai mentah jendela sesi untuk panel ubah', function () {
    // Format Y-m-d\TH:i diperlukan untuk input datetime-local di panel ubah.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/jadwal")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/Event/Jadwal')
            ->where('baris.0.buka_iso', '2026-12-01T07:30')
            ->where('baris.0.tutup_iso', '2026-12-01T09:00')
            ->where('baris.0.akhir_iso', '2026-12-01T09:30')
            ->has('baris.0.ruang_id')
        );
});

it('menolak jendela sesi yang urutannya terbalik', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}",
        [
            'access_opens_at' => '2026-12-02 10:00',
            'access_closes_at' => '2026-12-02 09:00',
            'hard_end_at' => '2026-12-02 09:30',
        ],
    )->assertSessionHasErrors('access_closes_at');

    expect($data['sesi']->refresh()->access_opens_at->format('Y-m-d H:i'))->toBe('2026-12-01 07:30');
});

it('menolak sesi milik ujian lain saat diubah', function () {
    // Sekolah sama sehingga harus ditangkap oleh pastikanSesiMilikUjian.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $lain = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$lain['sesi']->id}",
        [
            'access_opens_at' => '2026-12-02 08:00',
            'access_closes_at' => '2026-12-02 09:00',
            'hard_end_at' => '2026-12-02 09:30',
        ],
    )->assertNotFound();
});

/**
 * Membuat berita acara berstatus draf pada ruang-sesi.
 */
function drafLaporan(ExamSessionRoom $ruang): SessionReport
{
    return SessionReport::query()->create([
        'school_id' => $ruang->school_id,
        'exam_session_room_id' => $ruang->id,
        'status' => SessionReport::STATUS_DRAFT,
    ]);
}

it('menghapus sesi walau ruangnya sudah punya draf berita acara', function () {
    // Draf berita acara kosong boleh ikut dibersihkan sebelum FK RESTRICT pada session_reports memblokir penghapusan sesi.
    Storage::fake('local');

    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $draf = drafLaporan($data['ruang'][0]);

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}")
        ->assertRedirect()
        ->assertSessionHas('sukses')
        ->assertSessionMissing('galat');

    expect(ExamSession::query()->whereKey($data['sesi']->id)->exists())->toBeFalse()
        ->and(SessionReport::query()->whereKey($draf->id)->exists())->toBeFalse()
        // Peserta hanya dilepas dari ruang-sesi, tidak ikut terhapus.
        ->and(ExamParticipant::query()->where('exam_id', $data['ujian']->id)->whereNotNull('exam_session_room_id')->count())->toBe(0);
});

it('menolak menghapus sesi yang berita acaranya sudah dikirim', function () {
    // Berita acara final dilindungi FK RESTRICT; sesi harus dibatalkan, bukan dihapus.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $final = drafLaporan($data['ruang'][0]);
    $final->forceFill(['status' => SessionReport::STATUS_FINAL, 'submitted_at' => now()])->save();

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}")
        ->assertRedirect()
        ->assertSessionHas('galat', fn ($pesan) => is_string($pesan)
            && str_contains($pesan, 'berita acara')
            && str_contains($pesan, 'Batalkan'));

    expect(ExamSession::query()->whereKey($data['sesi']->id)->exists())->toBeTrue()
        ->and(SessionReport::query()->whereKey($final->id)->exists())->toBeTrue();
});

it('menolak menghapus sesi yang ruangnya mencatat insiden', function () {
    // Insiden tercatat memblokir penghapusan sesi sebelum satu baris pun berubah.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    ExamIncident::query()->create([
        'school_id' => $data['ruang'][0]->school_id,
        'exam_session_room_id' => $data['ruang'][0]->id,
        'pelaku_label' => 'R-01 (tautan ruang)',
        'incident_type' => 'listrik',
        'description' => 'Listrik gedung A padam sepuluh menit.',
        'occurred_at' => now(),
    ]);

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}")
        ->assertRedirect()
        ->assertSessionHas('galat', fn ($pesan) => is_string($pesan) && str_contains($pesan, 'insiden'));

    expect(ExamSession::query()->whereKey($data['sesi']->id)->exists())->toBeTrue()
        ->and(ExamIncident::query()->count())->toBe(1);
});

it('menolak Guru mengubah sesi', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();

    masukSebagai($this, $guru)->put(
        "/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$data['sesi']->id}",
        [
            'access_opens_at' => '2026-12-02 08:00',
            'access_closes_at' => '2026-12-02 09:00',
            'hard_end_at' => '2026-12-02 09:30',
        ],
    )->assertForbidden();
});

it('menghapus ujian beserta sesinya yang belum berjalan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $idSesi = $data['sesi']->id;
    $idUjian = $data['ujian']->id;

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$idUjian}")
        ->assertRedirect()
        ->assertSessionHas('sukses')
        ->assertSessionMissing('galat');

    expect(Exam::query()->whereKey($idUjian)->exists())->toBeFalse()
        ->and(ExamSession::query()->whereKey($idSesi)->exists())->toBeFalse()
        ->and(ExamParticipant::query()->where('exam_id', $idUjian)->count())->toBe(0)
        ->and(ExamClass::query()->where('exam_id', $idUjian)->count())->toBe(0)
        ->and(ExamQuestion::query()->where('exam_id', $idUjian)->count())->toBe(0);
});

it('menolak menghapus ujian yang sesinya sudah berjalan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $data['sesi']->forceFill(['status' => StatusSesi::Berjalan])->save();

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}")
        ->assertRedirect()
        ->assertSessionHas('galat', fn ($pesan) => is_string($pesan)
            && str_contains($pesan, 'Batalkan'));

    expect(Exam::query()->whereKey($data['ujian']->id)->exists())->toBeTrue()
        ->and(ExamSession::query()->whereKey($data['sesi']->id)->exists())->toBeTrue();
});

it('tetap menolak menghapus ujian yang berita acaranya sudah dikirim', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $final = drafLaporan($data['ruang'][0]);
    $final->forceFill(['status' => SessionReport::STATUS_FINAL, 'submitted_at' => now()])->save();

    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}")
        ->assertRedirect()
        ->assertSessionHas('galat', fn ($pesan) => is_string($pesan) && str_contains($pesan, 'berita acara'));

    expect(Exam::query()->whereKey($data['ujian']->id)->exists())->toBeTrue()
        ->and(SessionReport::query()->whereKey($final->id)->exists())->toBeTrue();
});

it('menolak Guru menghapus ujian', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();

    masukSebagai($this, $guru)
        ->delete("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}")
        ->assertForbidden();

    expect(Exam::query()->whereKey($data['ujian']->id)->exists())->toBeTrue();
});

/**
 * Menyiapkan satu sesi tanpa penugasan pengawas beserta sejumlah calon panitia pengawas.
 *
 * @return array{sesi: ExamSession, ruang: Collection<int, ExamSessionRoom>, calon: array<int, User>}
 */
function siapkanCalon(SchoolEvent $event, Subject $mapel, User $admin, int $jumlahCalon): array
{
    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'title' => 'Otomatis '.$jumlahCalon,
        'duration_minutes' => 60,
        'class_id' => [],
    ], $admin->id);

    $sesi = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => $event->rooms()->pluck('id')->all(),
    ]);

    $calon = [];

    for ($i = 0; $i < $jumlahCalon; $i++) {
        $orang = User::factory()->pengawas()->untukSekolah(School::find($event->school_id))->create();

        EventCommitteeMember::create([
            'school_id' => $event->school_id,
            'event_id' => $event->id,
            'user_id' => $orang->id,
            'name' => $orang->name,
            'position' => 'pengawas',
            'scope' => 'event',
            'status' => 'aktif',
        ]);

        $calon[] = $orang;
    }

    return ['sesi' => $sesi, 'ruang' => $sesi->rooms()->orderBy('id')->get(), 'calon' => $calon];
}

it('membagi satu pengawas per ruang lebih dulu ketika calonnya kurang', function () {
    // Dua calon untuk dua ruang harus disebar merata [1, 1], bukan menumpuk di ruang pertama.
    $data = siapkanCalon($this->event, $this->mapel, $this->admin, 2);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/pengawas/otomatis")
        ->assertRedirect();

    $jumlah = $data['ruang']->map(fn ($r) => $r->supervisors()->count());

    expect($jumlah->all())->toBe([1, 1])
        ->and($jumlah->min())->toBe(1);
});

it('menugaskan tepat SATU pengawas per ruang, walau calonnya berlebih', function () {
    // Penugasan otomatis menargetkan tepat satu pengawas per ruang; sisa calon dibiarkan untuk penugasan manual.
    $data = siapkanCalon($this->event, $this->mapel, $this->admin, 4);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/pengawas/otomatis")
        ->assertRedirect();

    expect($data['ruang']->map(fn ($r) => $r->supervisors()->count())->all())->toBe([1, 1]);
});

it('membuka sesi yang setiap ruangnya baru punya satu pengawas', function () {
    $data = siapkanCalon($this->event, $this->mapel, $this->admin, 2);

    foreach ($data['ruang'] as $i => $r) {
        app(PengawasService::class)->tugaskan($r, $data['calon'][$i], $this->admin->id);
    }

    $data['sesi']->forceFill(['status' => StatusSesi::Siap])->save();

    app(SesiService::class)->mulai($data['sesi']);

    expect($data['sesi']->refresh()->status)->toBe(StatusSesi::Berjalan);
});

it('mengirim sasaran SATU pengawas per ruang, dan tidak menandai ruang yang sudah terjaga', function () {
    // Sasaran satu pengawas per ruang berarti ruang dengan satu pengawas menghasilkan daftar saran kosong.
    jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/pengawas")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Pengawas')
            ->where('angka.minimal_per_ruang', 1)
            ->where('angka.saran_per_ruang', 1)
            ->has('saran', 0)
            ->missing('perhatian')
        );
});

it('hanya menampilkan baris untuk sesi yang sudah punya peserta', function () {
    // Sesi kedua (dari siapkanCalon) punya ruang tetapi nol peserta, sehingga tidak ditampilkan di tabel pengawas.
    jadwalkan($this->event, $this->mapel, $this->admin);

    siapkanCalon($this->event, $this->mapel, $this->admin, 0);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/pengawas")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Pengawas')
            ->has('baris', 2)
            ->where('angka.ruang', 2)
            // Sesi tanpa peserta tetap punya ruang sehingga tidak masuk sesi_tanpa_ruang.
            ->where('sesi_tanpa_ruang', [])
        );
});

it('mengelompokkan pengawas per sesi, karena pengawas tiap sesi berbeda', function () {
    // Pengawas dikelompokkan dalam per_sesi dengan jumlah pengawas unik per sesi.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $sesi2 = app(SesiService::class)->buat($data['ujian'], [
        'access_opens_at' => '2026-12-02 07:30:00',
        'access_closes_at' => '2026-12-02 09:00:00',
        'hard_end_at' => '2026-12-02 09:30:00',
        'event_room_id' => $this->ruang->pluck('id')->all(),
    ]);

    $ruang2 = $sesi2->rooms()->orderBy('id')->get();

    $pengawas2 = User::factory()->pengawas()->untukSekolah($this->sekolah)->create();

    EventCommitteeMember::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $this->event->id,
        'user_id' => $pengawas2->id,
        'name' => $pengawas2->name,
        'position' => 'pengawas',
        'scope' => 'event',
        'status' => 'aktif',
    ]);

    app(PengawasService::class)->tugaskan($ruang2->first(), $pengawas2, $this->admin->id);

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/pengawas")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Pengawas')
            ->has('per_sesi', 2)
            ->where('per_sesi.0.id', $data['sesi']->id)
            ->where('per_sesi.1.id', $sesi2->id)
            ->has('per_sesi.0.ruang', 2)
            ->has('per_sesi.1.ruang', 2)
            ->where('per_sesi.1.jumlah_pengawas', 1)
            ->where('per_sesi.0.jumlah_pengawas', 2)
            ->where('per_sesi.0.ruang_tanpa_pengawas', [])
        );
});

it('menandai ruang tanpa pengawas di dalam kelompok sesinya', function () {
    // ruang_tanpa_pengawas harus konsisten dengan syarat SesiService::mulai().
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    SupervisionAssignment::query()
        ->whereIn('exam_session_room_id', $data['ruang']->pluck('id'))
        ->delete();

    masukSebagai($this, $this->admin)->get("/admin/events/{$this->event->id}/pengawas")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Pengawas')
            ->has('per_sesi', 1)
            ->where('per_sesi.0.jumlah_pengawas', 0)
            ->has('per_sesi.0.ruang_tanpa_pengawas', 2)
        );
});

it('menyediakan laman sesi tersendiri untuk daftar ruang dan penugasannya', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/pengawas/sesi/{$data['sesi']->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/PengawasSesi')
            ->where('sesi.id', $data['sesi']->id)
            ->where('sesi.label', $data['sesi']->label())
            ->has('ruang', 2)
            ->where('angka.ruang', 2)
            ->where('angka.tanpa_pengawas', 0)
            ->has('ruang.0.pengawas', 1)
            ->has('calon')
            ->where('jalur_induk', "/admin/events/{$this->event->id}/pengawas")
        );
});

it('menolak membuka laman sesi milik event lain', function () {
    // Binding implisit lintas event harus ditolak dengan 404.
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $tahunLain = AcademicYear::factory()->untukSekolah($this->lain)->create();
    $semesterLain = Semester::factory()->create([
        'school_id' => $this->lain->id,
        'academic_year_id' => $tahunLain->id,
    ]);
    $adminLain = User::factory()->admin()->untukSekolah($this->lain)->create();
    $eventLain = siapkanEvent($this->lain, $tahunLain, $semesterLain, $adminLain);
    jadwalkan($eventLain, $eventLain->subjects()->first()->subject, $adminLain);

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/pengawas/sesi/{$data['sesi']->id}")
        ->assertOk();

    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$eventLain->id}/pengawas/sesi/{$data['sesi']->id}")
        ->assertNotFound();
});

/** Tandai presensi seorang peserta sebagai terverifikasi pada status tertentu. */
function tandaiPresensi(ExamParticipant $peserta, string $status): AttendanceRecord
{
    $record = AttendanceRecord::query()->firstOrCreate(
        ['school_id' => $peserta->school_id, 'exam_participant_id' => $peserta->id],
        ['attendance_status' => 'pending'],
    );

    $record->forceFill([
        'attendance_status' => $status,
        'verified_at' => now(),
        'pelaku_label' => 'R-01 (uji)',
    ])->save();

    return $record;
}

/** Sesi susulan pada ujian yang sama, tanggal terpisah. */
function buatSesiSusulan(Exam $ujian, SchoolEvent $event, string $buka = '2026-12-16 09:00:00'): ExamSession
{
    return app(ExamSusulanService::class)->buatSesi($ujian, [
        'access_opens_at' => $buka,
        'access_closes_at' => '2026-12-16 10:30:00',
        'hard_end_at' => '2026-12-16 11:00:00',
        'event_room_id' => $event->rooms()->pluck('id')->all(),
    ]);
}

it('membuat sesi susulan sebagai sesi KEDUA pada ujian yang sama', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    expect($susulan->jenis)->toBe(JenisSesi::Susulan)
        ->and($susulan->susulan())->toBeTrue()
        ->and((int) $susulan->exam_id)->toBe((int) $data['ujian']->id)
        ->and($data['ujian']->sessions()->count())->toBe(2)
        ->and($susulan->session_number)->toBe(2)
        ->and($susulan->access_opens_at->toDateString())->toBe('2026-12-16')
        ->and($data['sesi']->access_opens_at->toDateString())->toBe('2026-12-01');
});

it('memindahkan siswa alpa ke sesi susulan dan mereset presensinya lewat log', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    $peserta = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->firstOrFail();

    tandaiPresensi($peserta, 'tidak_hadir');

    $dipindah = app(ExamSusulanService::class)->pindahkan(
        $data['ujian'], $susulan, [$peserta->id], 'Sakit, surat dokter',
    );

    expect($dipindah)->toBe(1);

    $peserta->refresh();
    $record = AttendanceRecord::query()->where('exam_participant_id', $peserta->id)->firstOrFail();

    // Mempertahankan satu baris ExamParticipant (unique exam_id+student_id) dan hanya memindahkan sesinya.
    expect((int) $peserta->exam_session_id)->toBe((int) $susulan->id)
        ->and(ExamParticipant::query()->where('exam_id', $data['ujian']->id)->count())->toBe(4)
        ->and($record->attendance_status->value)->toBe('pending')
        ->and($record->verified_at)->toBeNull()
        ->and(AttendanceLog::query()
            ->where('attendance_record_id', $record->id)
            ->where('old_status', 'tidak_hadir')
            ->where('new_status', 'pending')
            ->where('reason', 'Sakit, surat dokter')
            ->exists())->toBeTrue();
});

it('menolak memindahkan siswa yang sudah mengerjakan ujian', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    $peserta = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->firstOrFail();

    ExamAttempt::create([
        'school_id' => $this->sekolah->id,
        'exam_participant_id' => $peserta->id,
        'attempt_number' => 1,
        'started_at' => now(),
        'status' => 'dikirim',
    ]);

    expect(fn () => app(ExamSusulanService::class)->pindahkan(
        $data['ujian'], $susulan, [$peserta->id], 'Sakit',
    ))->toThrow(DomainException::class, 'sudah mengerjakan');

    // Penolakan harus terjadi sebelum exam_session_id berubah.
    expect((int) $peserta->refresh()->exam_session_id)->toBe((int) $data['sesi']->id);
});

it('tidak lagi memblokir sebar peserta event ketika ada sesi susulan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    // Sesi susulan tidak boleh dianggap sesi ganda yang memblokir sebarEvent().
    $hasil = app(PenempatanKocok::class)->sebarEvent($this->event);

    expect($hasil['sesi'])->toBe(1)
        ->and(ExamSession::query()->find($susulan->id))->not->toBeNull();
});

it('menyebut sesi susulan sebagai susulan di jadwal siswa, bukan terlewat', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    $peserta = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->firstOrFail();

    app(ExamSusulanService::class)->pindahkan($data['ujian'], $susulan, [$peserta->id], 'Sakit');

    $siswa = User::query()->findOrFail($peserta->student_id);

    masukSebagai($this, $siswa)->get('/siswa')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Siswa/Jadwal')
            ->where('jadwal.0.status', 'susulan')
        );
});

it('menolak membuat sesi susulan ketika event sudah selesai', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Setel status langsung karena yang diuji adalah penjaga buatSesi(), bukan gerbang kesiapan.
    $this->event->forceFill(['status' => EventStatus::Completed])->save();

    expect(fn () => buatSesiSusulan($data['ujian'], $this->event->refresh()))
        ->toThrow(DomainException::class, 'tidak bisa menampung sesi susulan');
});

it('menolak melepas ruang event yang masih dipakai sesi ujian, bukan galat 1451', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);

    // Ruang sudah dipakai sesi dan memiliki pengakuan kode pindai yang memicu FK RESTRICT jika dihapus langsung.
    $ruang = $data['ruang']->first();
    $peserta = ExamParticipant::query()->where('exam_session_room_id', $ruang->id)->firstOrFail();

    $kode = AttendanceScanCode::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruang->id,
        'code_hash' => hash_hmac('sha256', 'uji-susulan-ruang', (string) config('app.key')),
        'issued_at' => now(),
        'expires_at' => now()->addMinute(),
    ]);

    AttendanceAcknowledgement::create([
        'school_id' => $this->sekolah->id,
        'attendance_scan_code_id' => $kode->id,
        'exam_participant_id' => $peserta->id,
        'scanned_at' => now(),
        'status' => 'menunggu',
    ]);

    $ruangDipakai = EventRoom::query()->where('event_id', $this->event->id)->firstOrFail();

    masukSebagai($this, $this->admin)
        ->put("/admin/events/{$this->event->id}/peserta/ruang", [
            'id' => EventRoom::query()
                ->where('event_id', $this->event->id)
                ->where('id', '!=', $ruangDipakai->id)
                ->pluck('room_id')
                ->all(),
        ])
        ->assertSessionHas('galat', fn (string $pesan) => str_contains($pesan, 'masih dipakai sesi ujian'));

    expect(EventRoom::query()->where('id', $ruangDipakai->id)->exists())->toBeTrue();
});

it('mereset pengerjaan dan memindahkan peserta per tingkat ke sesi susulan tanpa menyentuh tingkat lain', function () {
    $kelas7 = SchoolClass::query()->whereIn('id', $this->event->classes()->pluck('class_id'))->firstOrFail();
    $kelas7->forceFill(['grade_level' => 7])->save();

    $kelas9 = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $kelas7->academic_year_id,
        'grade_level' => 9,
        'name' => 'IX-A',
    ]);
    $this->event->classes()->create(['school_id' => $this->sekolah->id, 'class_id' => $kelas9->id]);

    $siswa9 = User::factory()->siswa()->create(['school_id' => $this->sekolah->id]);
    $this->event->participants()->create([
        'school_id' => $this->sekolah->id,
        'student_id' => $siswa9->id,
        'class_id' => $kelas9->id,
    ]);

    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    $peserta7 = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->whereHas('pesertaEvent', fn ($q) => $q->where('class_id', $kelas7->id))
        ->firstOrFail();
    $peserta9 = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->where('student_id', $siswa9->id)
        ->firstOrFail();

    tandaiPresensi($peserta7, 'hadir');
    tandaiPresensi($peserta9, 'hadir');

    $attempt7 = ExamAttempt::create([
        'school_id' => $this->sekolah->id,
        'exam_participant_id' => $peserta7->id,
        'attempt_number' => 1,
        'started_at' => now(),
        'status' => 'dikirim',
    ]);
    $attempt9 = ExamAttempt::create([
        'school_id' => $this->sekolah->id,
        'exam_participant_id' => $peserta9->id,
        'attempt_number' => 1,
        'started_at' => now(),
        'status' => 'dikirim',
    ]);

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$susulan->id}/reset-susulan-tingkat", [
            'tingkat' => [7],
            'alasan' => 'Soal PAI kelas 7 tertukar dengan kelas 9',
        ])
        ->assertSessionHas('sukses');

    // Peserta tingkat 7 direset attempt-nya, presensinya kembali pending, dan pindah ke sesi susulan.
    $peserta7->refresh();
    $attempt7->refresh();
    $record7 = AttendanceRecord::query()->where('exam_participant_id', $peserta7->id)->firstOrFail();

    expect((int) $peserta7->exam_session_id)->toBe((int) $susulan->id)
        ->and($attempt7->status)->toBe(ExamAttempt::STATUS_BATAL)
        ->and($record7->attendance_status->value)->toBe('pending')
        ->and(AttendanceLog::query()
            ->where('attendance_record_id', $record7->id)
            ->where('old_status', 'hadir')
            ->where('new_status', 'pending')
            ->exists())->toBeTrue();

    // Peserta tingkat 9 tetap di sesi utama dan attempt-nya tidak berubah.
    expect((int) $peserta9->refresh()->exam_session_id)->toBe((int) $data['sesi']->id)
        ->and($attempt9->refresh()->status)->toBe('dikirim');
});

it('tidak melaporkan benturan ruang untuk sesi susulan yang memakai ruang sama pada jam bersamaan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event, $data['sesi']->access_opens_at->format('Y-m-d H:i:s'));

    $susulan->forceFill([
        'access_closes_at' => $data['sesi']->access_closes_at,
        'hard_end_at' => $data['sesi']->hard_end_at,
    ])->save();

    $benturan = collect(app(KonflikJadwal::class)->periksa($this->event->refresh()))
        ->where('jenis', 'benturan-ruang');

    expect($benturan)->toBeEmpty();
});

it('menampilkan siswa yang dihadirkan pengawas tetapi belum mengerjakan sebagai kandidat susulan', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $daftar = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->orderBy('id')
        ->get();

    $hadirBelumKerja = $daftar[0];
    $hadirSudahKerja = $daftar[1];

    tandaiPresensi($hadirBelumKerja, 'hadir');
    tandaiPresensi($hadirSudahKerja, 'hadir');

    ExamAttempt::create([
        'school_id' => $this->sekolah->id,
        'exam_participant_id' => $hadirSudahKerja->id,
        'attempt_number' => 1,
        'started_at' => now(),
        'status' => 'dikirim',
    ]);

    $kandidat = collect(app(ExamSusulanService::class)->kandidat($data['ujian']));

    expect($kandidat->pluck('peserta_id')->all())->toContain($hadirBelumKerja->id)
        ->not->toContain($hadirSudahKerja->id);

    $item = $kandidat->firstWhere('peserta_id', $hadirBelumKerja->id);
    expect($item['status'])->toBe('hadir')
        ->and($item['status_label'])->toBe('Hadir (belum mengerjakan)');
});

it('menempatkan peserta sesi susulan berurutan per kelas tanpa diacak', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $susulan = buatSesiSusulan($data['ujian'], $this->event);

    $peserta = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->orderBy('id')
        ->take(2)
        ->get();

    foreach ($peserta as $p) {
        tandaiPresensi($p, 'tidak_hadir');
    }

    app(ExamSusulanService::class)->pindahkan(
        $data['ujian'],
        $susulan,
        $peserta->pluck('id')->all(),
        'Susulan per kelas',
    );

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$this->event->id}/ujian/{$data['ujian']->id}/sesi/{$susulan->id}/tempatkan-susulan")
        ->assertSessionHas('sukses');

    foreach ($peserta as $p) {
        expect($p->refresh()->exam_session_room_id)->not->toBeNull()
            ->and(AttendanceRecord::query()
                ->where('exam_participant_id', $p->id)
                ->value('attendance_status')?->value)->toBe('pending');
    }
});

it('memisahkan denah utama dan denah sesi susulan agar penghuni ruang tidak tercampur', function () {
    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $ruangEvent = $this->event->rooms()->orderBy('id')->firstOrFail();

    $susulan = app(ExamSusulanService::class)->buatSesi($data['ujian'], [
        'access_opens_at' => '2026-12-16 09:00:00',
        'access_closes_at' => '2026-12-16 10:30:00',
        'hard_end_at' => '2026-12-16 11:00:00',
        'event_room_id' => [$ruangEvent->id],
    ]);

    $pesertaSusulan = ExamParticipant::query()
        ->where('exam_session_id', $data['sesi']->id)
        ->firstOrFail();

    tandaiPresensi($pesertaSusulan, 'tidak_hadir');

    app(ExamSusulanService::class)->pindahkan(
        $data['ujian'],
        $susulan,
        [$pesertaSusulan->id],
        'Sakit',
    );
    app(ExamSusulanService::class)->tempatkanPerKelas($data['ujian'], $susulan);

    // Denah utama hanya menampilkan peserta sesi reguler (3 peserta), tidak tercampur susulan.
    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/penempatan/denah?ruang={$ruangEvent->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Denah')
            ->where('sesi_susulan_id', null)
            ->has('daftar_susulan', 1)
            ->where('ruang.terisi', fn (int $n) => $n <= 3)
        );

    // Denah khusus susulan hanya menampilkan 1 peserta susulan.
    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$this->event->id}/penempatan/denah?sesi={$susulan->id}&ruang={$ruangEvent->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Denah')
            ->where('sesi_susulan_id', $susulan->id)
            ->where('ruang.terisi', 1)
        );
});

it('tidak memecah satu kelas ke ruang berikutnya saat menempatkan susulan per kelas jika ruang mencukupi', function () {
    $kelas7A = SchoolClass::query()->whereIn('id', $this->event->classes()->pluck('class_id'))->firstOrFail();
    $kelas7A->forceFill(['grade_level' => 7, 'name' => '7A'])->save();

    $kelas7B = SchoolClass::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $kelas7A->academic_year_id,
        'grade_level' => 7,
        'name' => '7B',
    ]);
    $this->event->classes()->create(['school_id' => $this->sekolah->id, 'class_id' => $kelas7B->id]);

    $siswa7B = User::factory()->siswa()->create(['school_id' => $this->sekolah->id]);
    $this->event->participants()->create([
        'school_id' => $this->sekolah->id,
        'student_id' => $siswa7B->id,
        'class_id' => $kelas7B->id,
    ]);

    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $ruangEvents = $this->event->rooms()->orderBy('id')->take(2)->get();

    // Kapasitas tiap ruang = 5 (lebih besar dari 4 siswa 7A), namun 7B harus masuk ruang 2 agar tidak bercampur di ruang 1.
    foreach ($ruangEvents as $re) {
        $re->forceFill(['capacity_override' => 5])->save();
    }

    $susulan = app(ExamSusulanService::class)->buatSesi($data['ujian'], [
        'access_opens_at' => '2026-12-16 09:00:00',
        'access_closes_at' => '2026-12-16 10:30:00',
        'hard_end_at' => '2026-12-16 11:00:00',
        'event_room_id' => $ruangEvents->pluck('id')->all(),
    ]);

    app(ExamSusulanService::class)->resetDanPindahkanTingkat(
        $data['ujian'],
        $susulan,
        [7],
        'Admin Test',
        'Susulan per kelas tanpa pecah ruang',
    );

    $perRuang = app(ExamSusulanService::class)->tempatkanPerKelas($data['ujian'], $susulan);
    $ruangSesi = $susulan->rooms()->orderBy('id')->get();

    expect($perRuang[$ruangSesi[0]->id])->toBe(4)
        ->and($perRuang[$ruangSesi[1]->id])->toBe(1);
});

it('menomori kursi denah monitoring pengawas secara berurutan pada sesi susulan untuk peserta lintas ruang asal', function () {
    $ruangEvent1 = $this->event->rooms()->orderBy('id')->firstOrFail();
    $ruangEvent1->forceFill(['capacity_override' => 2])->save();

    $data = jadwalkan($this->event, $this->mapel, $this->admin);
    $ruangUtama = $data['sesi']->rooms()->orderBy('id')->get();

    // Ambil 1 peserta dari R-01 dan 1 peserta dari R-02.
    $pesertaR1 = ExamParticipant::query()
        ->where('exam_session_room_id', $ruangUtama[0]->id)
        ->firstOrFail();
    $pesertaR2 = ExamParticipant::query()
        ->where('exam_session_room_id', $ruangUtama[1]->id)
        ->firstOrFail();

    tandaiPresensi($pesertaR1, 'tidak_hadir');
    tandaiPresensi($pesertaR2, 'tidak_hadir');

    $susulan = app(ExamSusulanService::class)->buatSesi($data['ujian'], [
        'access_opens_at' => '2026-12-16 09:00:00',
        'access_closes_at' => '2026-12-16 10:30:00',
        'hard_end_at' => '2026-12-16 11:00:00',
        'event_room_id' => [$ruangEvent1->id],
    ]);

    app(ExamSusulanService::class)->pindahkan(
        $data['ujian'],
        $susulan,
        [$pesertaR1->id, $pesertaR2->id],
        'Sakit',
    );
    app(ExamSusulanService::class)->tempatkanPerKelas($data['ujian'], $susulan);

    $ruangSusulan = $susulan->rooms()->firstOrFail();
    app(PengawasService::class)->tugaskan($ruangSusulan, $data['pengawas'], $this->admin->id);

    masukSebagai($this, $data['pengawas'])
        ->get("/pengawas/ruang/{$ruangSusulan->id}/monitoring")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Pengawas/Monitoring')
            ->has('kursi', 2)
            ->where('kursi.0.kursi', 1)
            ->where('kursi.1.kursi', 2)
        );
});
