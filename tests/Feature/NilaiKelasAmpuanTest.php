<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Event\Models\EventClass;
use App\Domain\Exam\Models\Exam;
use App\Domain\Grading\Models\ExamResult;
use App\Domain\Identity\Models\User;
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
        'username' => 'admin.nilai.kelas',
    ]);
});

it('hanya menampilkan nilai siswa dari kelas dan tingkat yang diampu guru pada /guru/nilai', function () {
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

    // Pindahkan siswa ke-2 ke kelas tingkat lain (VIII-A) pada event & ujian yang sama.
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

    // Guru hanya mengampu mapel yang sama untuk tingkat 7 (VII-A), bukan VIII-A.
    $mapelTingkat7 = Subject::findOrFail($ujian->subject_id);
    $guru7 = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.tingkat7',
    ]);
    TeachingAssignment::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'teacher_id' => $guru7->id,
        'subject_id' => $mapelTingkat7->id,
        'class_id' => $kelasDiampu->id,
    ]);

    // Kedua siswa mengerjakan sampai dikumpulkan (menghasilkan baris exam_results).
    foreach ([[$siswa7, $peserta7], [$siswa8, $peserta8]] as [$userSiswa, $peserta]) {
        verifikasiHadir($this, $data['pengawas'], $ruang, $peserta);
        mulaiAttempt($this, $userSiswa, $peserta, $data['token']);

        app(SchoolResolver::class)->forget();
        $this->actingAs($userSiswa)
            ->post("/siswa/ujian/{$peserta->id}/selesai")
            ->assertRedirect();
    }

    // Pastikan kedua hasil memang tersimpan di DB (1 untuk VII-A, 1 untuk VIII-A).
    expect(ExamResult::query()->count())->toBe(2);

    // 1. /guru/nilai: ringkasan hanya menghitung 1 hasil milik kelas yang diampu (VII-A).
    app(SchoolResolver::class)->forget();
    $this->actingAs($guru7)
        ->get('/guru/nilai')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Nilai/Index')
            ->has('ujian', 1)
            ->where('ujian.0.ujian_id', $ujian->id)
            ->where('ujian.0.hasil', 1));

    // 2. /guru/nilai/{ujian}: daftar baris, ringkasan KPI, dan dropdown kelas hanya memuat VII-A.
    $this->actingAs($guru7)
        ->get("/guru/nilai/{$ujian->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guru/Nilai/Ujian')
            ->where('ringkas.hasil', 1)
            ->where('baris.total', 1)
            ->has('baris.data', 1)
            ->where('baris.data.0.nama', $siswa7->name)
            ->has('kelas', 1)
            ->where('kelas.0.id', (string) $kelasDiampu->id)
            ->where('kelas.0.label', 'VII-A'));

    // 3. Memaksa filter ?kelas={VIII-A} tidak membocorkan siswa kelas VIII-A.
    $this->actingAs($guru7)
        ->get("/guru/nilai/{$ujian->id}?kelas={$kelasLain->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('baris.total', 0)
            ->has('baris.data', 0));

    // 4. Mengunduh XLSX dengan ?kelas={VIII-A} ditolak (kosong bagi guru ini).
    $this->actingAs($guru7)
        ->get("/guru/nilai/{$ujian->id}/unduh?kelas={$kelasLain->id}")
        ->assertRedirect()
        ->assertSessionHas('galat', fn (string $pesan) => str_contains($pesan, 'Kelas ini'));

    // 5. Membuka rincian siswa VIII-A mengembalikan 404.
    $this->actingAs($guru7)
        ->get("/guru/nilai/{$ujian->id}/siswa/{$peserta8->id}")
        ->assertNotFound();

    // 6. Rincian siswa VII-A terbuka normal.
    $this->actingAs($guru7)
        ->get("/guru/nilai/{$ujian->id}/siswa/{$peserta7->id}")
        ->assertOk();
});
