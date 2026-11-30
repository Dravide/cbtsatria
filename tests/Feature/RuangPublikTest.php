<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\Semester;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Exam\Enums\ModePenempatan;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Services\NomorKursi;
use App\Domain\Exam\Services\PenempatanKocok;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\StudentProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use App\Support\PembatasLaju;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->sekolah = School::factory()->create(['name' => 'SMK Negeri 2']);
    $this->sekolah->forceFill(['papan_slug' => 'smkn2-ruang-cd34'])->save();

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.ruang',
    ]);

    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create([
        'name' => '2026/2027',
    ]);

    $this->semester = Semester::factory()->create([
        'school_id' => $this->sekolah->id,
        'academic_year_id' => $this->tahun->id,
        'name' => 'Ganjil',
    ]);
});

it('mengembalikan 404 bila slug tidak sah', function () {
    $this->get('/ruang/tidak-ada')->assertNotFound();
    $this->post('/ruang/tidak-ada', ['kelas_id' => 1, 'nis' => '1001'])->assertNotFound();
});

it('menampilkan ruang dan nomor kursi siswa yang cocok tanpa membocorkan siswa lain', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $kelas = SchoolClass::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->firstOrFail();

    $siswaA = $data['siswa'][0];
    $siswaB = $data['siswa'][1];

    StudentProfile::query()->withoutGlobalScopes()->updateOrCreate(
        ['school_id' => $this->sekolah->id, 'user_id' => $siswaA->id],
        ['nis' => '20260001'],
    );
    StudentProfile::query()->withoutGlobalScopes()->updateOrCreate(
        ['school_id' => $this->sekolah->id, 'user_id' => $siswaB->id],
        ['nis' => '20260002'],
    );

    $pesertaA = ExamParticipant::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->where('student_id', $siswaA->id)
        ->firstOrFail();
    $kursiHarapan = app(NomorKursi::class)->satu($pesertaA);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    // GET awal tidak mengirim data siswa mana pun
    $getProps = $this->get('/ruang/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($getProps['hasil'])->toBeNull()
        ->and(json_encode($getProps))->not->toContain($siswaA->name)
        ->and(json_encode($getProps))->not->toContain($siswaB->name);

    // POST dengan kelas + NIS yang cocok mengembalikan ruang & kursi siswa A saja
    $postProps = $this->post('/ruang/'.$this->sekolah->papan_slug, [
        'kelas_id' => $kelas->id,
        'nis' => '20260001',
    ])
        ->assertOk()
        ->viewData('page')['props'];

    expect($postProps['hasil'])->not->toBeNull()
        ->and($postProps['hasil']['nama'])->toBe($siswaA->name)
        ->and($postProps['hasil']['events'])->toHaveCount(1)
        ->and($postProps['hasil']['events'][0]['ruang']['kode'])->toBe($data['ruang'][0]->eventRoom->room->code)
        ->and($postProps['hasil']['events'][0]['kursi'])->toBe($kursiHarapan)
        ->and(json_encode($postProps))->not->toContain($siswaB->name);
});

it('menolak pasangan kelas dan NIS yang tidak cocok', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $kelas = SchoolClass::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->firstOrFail();

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $this->from('/ruang/'.$this->sekolah->papan_slug)
        ->post('/ruang/'.$this->sekolah->papan_slug, [
            'kelas_id' => $kelas->id,
            'nis' => '99999999',
        ])
        ->assertRedirect('/ruang/'.$this->sekolah->papan_slug)
        ->assertSessionHasErrors('nis');
});

it('membatasi laju pencarian berulang pada POST /ruang/{slug}', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    $kelas = SchoolClass::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->firstOrFail();

    Auth::logout();
    app(SchoolResolver::class)->forget();

    for ($i = 0; $i < PembatasLaju::RUANG_PER_IP; $i++) {
        $this->post('/ruang/'.$this->sekolah->papan_slug, [
            'kelas_id' => $kelas->id,
            'nis' => '00000000',
        ]);
    }

    $this->post('/ruang/'.$this->sekolah->papan_slug, [
        'kelas_id' => $kelas->id,
        'nis' => '00000000',
    ])
        ->assertRedirect('/ruang/'.$this->sekolah->papan_slug)
        ->assertSessionHas('galat', PembatasLaju::PESAN_RUANG);
});

it('tetap menampilkan nomor kursi saat peserta ditempatkan di ruang berbeda dari benih kocokan', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $kelas = SchoolClass::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->firstOrFail();

    // Terapkan kocokan berbenih sehingga ExamEventShuffle tersimpan untuk event ini.
    app(PenempatanKocok::class)->simpan(
        $data['event'],
        'KOCOK1',
        count($data['siswa']),
        $this->admin->id,
        ModePenempatan::Campur,
    );

    // Tambah ruang baru di event & sesi, lalu pindahkan siswa A ke ruang baru itu
    // tanpa mengocok ulang ExamEventShuffle.
    $ruangFisikBaru = Room::factory()->untukSekolah($this->sekolah)->create([
        'code' => 'R-BARU',
        'name' => 'Ruang Baru',
        'capacity' => 30,
    ]);
    $eventRoomBaru = EventRoom::query()->create([
        'school_id' => $this->sekolah->id,
        'event_id' => $data['event']->id,
        'room_id' => $ruangFisikBaru->id,
    ]);
    $sesiRuangBaru = ExamSessionRoom::query()->create([
        'school_id' => $this->sekolah->id,
        'exam_session_id' => $data['sesi']->id,
        'event_room_id' => $eventRoomBaru->id,
    ]);

    $siswaA = $data['siswa'][0];
    StudentProfile::query()->withoutGlobalScopes()->updateOrCreate(
        ['school_id' => $this->sekolah->id, 'user_id' => $siswaA->id],
        ['nis' => '20269901'],
    );

    $pesertaA = ExamParticipant::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->where('student_id', $siswaA->id)
        ->firstOrFail();
    $pesertaA->forceFill(['exam_session_room_id' => $sesiRuangBaru->id])->save();

    // Cek publik /ruang/{slug}
    Auth::logout();
    app(SchoolResolver::class)->forget();

    $postProps = $this->post('/ruang/'.$this->sekolah->papan_slug, [
        'kelas_id' => $kelas->id,
        'nis' => '20269901',
    ])
        ->assertOk()
        ->viewData('page')['props'];

    $eventHasil = $postProps['hasil']['events'][0];
    $selSayaPublik = collect($eventHasil['denah']['sel'])->firstWhere('saya', true);

    expect($eventHasil['ruang']['kode'])->toBe('R-BARU')
        ->and($eventHasil['kursi'])->toBe(1)
        ->and($selSayaPublik)->not->toBeNull()
        ->and($selSayaPublik['kursi'])->toBe(1);

    // Cek akun siswa (/siswa dan /siswa/akun)
    $jadwalProps = $this->actingAs($siswaA)
        ->get('/siswa')
        ->assertOk()
        ->viewData('page')['props'];

    expect($jadwalProps['jadwal'][0]['ruang'])->toBe('R-BARU')
        ->and($jadwalProps['jadwal'][0]['kursi'])->toBe(1)
        ->and($jadwalProps['utama']['tempat']['kursi'])->toBe(1);

    $akunProps = $this->actingAs($siswaA)
        ->get('/siswa/akun')
        ->assertOk()
        ->viewData('page')['props'];

    $selSayaAkun = collect($akunProps['tempat_ujian']['denah']['sel'])->firstWhere('saya', true);

    expect($akunProps['tempat_ujian']['ruang'])->toBe('R-BARU')
        ->and($akunProps['tempat_ujian']['kursi'])->toBe(1)
        ->and($selSayaAkun)->not->toBeNull()
        ->and($selSayaAkun['kursi'])->toBe(1);
});

it('membatasi tampilan denah maksimal 4x5 meja (40 kursi) bila kapasitas ruang lebih besar', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $room = $data['ruang'][0]->eventRoom->room;
    $room->forceFill(['capacity' => 60])->save();

    $kelas = SchoolClass::query()
        ->withoutGlobalScopes()
        ->where('school_id', $this->sekolah->id)
        ->firstOrFail();

    $siswaA = $data['siswa'][0];
    StudentProfile::query()->withoutGlobalScopes()->updateOrCreate(
        ['school_id' => $this->sekolah->id, 'user_id' => $siswaA->id],
        ['nis' => '20269902'],
    );

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $postProps = $this->post('/ruang/'.$this->sekolah->papan_slug, [
        'kelas_id' => $kelas->id,
        'nis' => '20269902',
    ])
        ->assertOk()
        ->viewData('page')['props'];

    $denahPublik = $postProps['hasil']['events'][0]['denah'];
    expect($denahPublik['kapasitas'])->toBe(40)
        ->and($denahPublik['sel'])->toHaveCount(40);

    $akunProps = $this->actingAs($siswaA)
        ->get('/siswa/akun')
        ->assertOk()
        ->viewData('page')['props'];

    $denahSiswa = $akunProps['tempat_ujian']['denah'];
    expect($denahSiswa['kapasitas'])->toBe(40)
        ->and($denahSiswa['sel'])->toHaveCount(40);
});
