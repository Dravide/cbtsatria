<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Attendance\Models\RoomSignal;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventAnnouncement;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Exam\Services\TokenSesi;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->sekolah = School::factory()->create(['name' => 'SMK Negeri 3']);
    $this->sekolah->forceFill(['papan_slug' => 'smkn3-tv-ef56'])->save();

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.tv',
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

it('mengembalikan 404 bila slug tidak ditemukan pada /tv dan /tv/denyut', function () {
    $this->get('/tv/tidak-ada')->assertNotFound();
    $this->getJson('/tv/tidak-ada/denyut')->assertNotFound();
});

it('menampilkan potret live, pengumuman aktif, dan denyut JSON tanpa data siswa', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    app(SesiService::class)->mulai($data['sesi'], $this->admin->id);

    EventAnnouncement::query()->withoutGlobalScopes()->create([
        'school_id' => $this->sekolah->id,
        'event_id' => $data['event']->id,
        'title' => 'Harap tenang di lorong',
        'body' => 'Ujian sedang berlangsung di seluruh ruang.',
        'nada' => EventAnnouncement::NADA_PENTING,
        'expires_at' => now()->addHours(2),
        'created_by' => $this->admin->id,
    ]);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $props = $this->get('/tv/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['potret']['sekolah'])->toBe('SMK Negeri 3')
        ->and($props['potret']['keadaan'])->toBe('berjalan')
        ->and($props['potret']['ruang'])->toHaveCount(1)
        ->and($props['pengumuman'])->toHaveCount(1)
        ->and($props['pengumuman'][0]['judul'])->toBe('Harap tenang di lorong')
        ->and($props['mulai_iso'])->not->toBeNull()
        ->and($props['selesai_iso'])->not->toBeNull()
        ->and($props['soal_versi'])->toBeInt()
        ->and($props['soal_diperbarui_jam'])->not->toBeNull();

    $denyut = $this->getJson('/tv/'.$this->sekolah->papan_slug.'/denyut')
        ->assertOk()
        ->json();

    expect($denyut['potret']['keadaan'])->toBe('berjalan')
        ->and($denyut['pengumuman'])->toHaveCount(1)
        ->and($denyut['mulai_iso'])->not->toBeNull()
        ->and($denyut['soal_versi'])->toBeInt();

    $json = json_encode($props).json_encode($denyut);

    foreach ($data['siswa'] as $siswa) {
        expect($json)->not->toContain($siswa->name);
    }
});

it('menampilkan sinyal teknisi aktif pada /tv dan /tv/denyut', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    RoomSignal::query()->withoutGlobalScopes()->create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $data['ruang'][0]->id,
        'jenis' => 'wifi_putus',
        'catatan' => 'Router lantai 1 putus nyambung',
        'pelapor_id' => $data['pengawas']->id,
        'pelapor_nama' => $data['pengawas']->name,
        'status' => RoomSignal::STATUS_AKTIF,
    ]);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $props = $this->get('/tv/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['sinyal'])->toHaveCount(1)
        ->and($props['sinyal'][0]['jenis'])->toBe('wifi_putus')
        ->and($props['sinyal'][0]['label'])->toBe('Wi-Fi / Jaringan Putus')
        ->and($props['sinyal'][0]['catatan'])->toBe('Router lantai 1 putus nyambung');

    $denyut = $this->getJson('/tv/'.$this->sekolah->papan_slug.'/denyut')
        ->assertOk()
        ->json();

    expect($denyut['sinyal'])->toHaveCount(1)
        ->and($denyut['sinyal'][0]['ruang_id'])->toBe($data['ruang'][0]->id);
});

it('mengembalikan seluruh angka TV IFP ke nol saat sesi sudah selesai', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    app(SesiService::class)->mulai($data['sesi'], $this->admin->id);
    app(SesiService::class)->tutup($data['sesi'], $this->admin->id);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $props = $this->get('/tv/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['potret']['keadaan'])->toBe('kosong')
        ->and($props['potret']['ada'])->toBeFalse()
        ->and($props['potret']['sesi'])->toBeNull()
        ->and($props['potret']['ruang'])->toBe([])
        ->and($props['potret']['angka']['peserta'])->toBe(0)
        ->and($props['potret']['angka']['mengerjakan'])->toBe(0)
        ->and($props['potret']['angka']['selesai'])->toBe(0)
        ->and($props['selesai_iso'])->toBeNull()
        ->and($props['token'])->toBeNull();
});

it('menampilkan token sesi aktif pada /tv dan /tv/denyut saat sesi berjalan', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $terbit = app(TokenSesi::class)->terbitkan($data['sesi'], $this->admin->id, 'ABC123');
    app(SesiService::class)->mulai($data['sesi'], $this->admin->id);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $props = $this->get('/tv/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['token'])->not->toBeNull()
        ->and($props['token']['kode'])->toBe('ABC123')
        ->and($props['tokens'])->toHaveCount(1)
        ->and($props['tokens'][0]['kode'])->toBe('ABC123')
        ->and($props['tokens'][0]['mapel'])->not->toBeEmpty();

    $denyut = $this->getJson('/tv/'.$this->sekolah->papan_slug.'/denyut')
        ->assertOk()
        ->json();

    expect($denyut['token']['kode'])->toBe('ABC123')
        ->and($denyut['tokens'])->toHaveCount(1);

    app(TokenSesi::class)->cabut($terbit['token']);

    $sesudahCabut = $this->getJson('/tv/'.$this->sekolah->papan_slug.'/denyut')
        ->assertOk()
        ->json();

    expect($sesudahCabut['token'])->toBeNull()
        ->and($sesudahCabut['tokens'])->toBe([]);
});

it('menampilkan token seluruh mapel yang berjalan bersamaan dan jadwal sesi berikutnya pada TV', function () {
    $dataPertama = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [
        'buka' => '-15 minutes',
        'tutup' => '+2 hours',
        'akhir' => '+3 hours',
    ]);
    $dataPertama['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    $dataKedua = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [
        'buka' => '-5 minutes',
        'tutup' => '+2 hours',
        'akhir' => '+3 hours',
    ]);
    $dataKedua['event']->forceFill(['status' => EventStatus::Preparation])->save();

    $dataBerikut = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [
        'buka' => '+2 hours',
        'tutup' => '+3 hours',
        'akhir' => '+4 hours',
    ]);
    $dataBerikut['event']->forceFill(['status' => EventStatus::Preparation])->save();

    $dataSelesai = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [
        'buka' => '+5 hours',
        'tutup' => '+6 hours',
        'akhir' => '+7 hours',
    ]);
    $dataSelesai['event']->forceFill(['status' => EventStatus::Ready])->save();
    $dataSelesai['sesi']->forceFill(['status' => StatusSesi::Selesai])->save();

    app(TokenSesi::class)->terbitkan($dataPertama['sesi'], $this->admin->id, 'MTK111');
    app(SesiService::class)->mulai($dataPertama['sesi'], $this->admin->id);

    app(TokenSesi::class)->terbitkan($dataKedua['sesi'], $this->admin->id, 'IND222');
    app(SesiService::class)->mulai($dataKedua['sesi'], $this->admin->id);

    Auth::logout();
    app(SchoolResolver::class)->forget();

    $props = $this->get('/tv/'.$this->sekolah->papan_slug)
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['tokens'])->toHaveCount(2);
    expect(collect($props['tokens'])->pluck('kode')->all())
        ->toBe(['MTK111', 'IND222']);
    expect(collect($props['tokens'])->pluck('mapel')->filter()->count())->toBe(2);

    $idBerikutnya = collect($props['sesi_berikutnya'])->pluck('id')->all();
    expect($idBerikutnya)
        ->toContain($dataBerikut['sesi']->id)
        ->toContain($dataKedua['sesi']->id)
        ->not->toContain($dataPertama['sesi']->id)
        ->not->toContain($dataSelesai['sesi']->id);

    // Sesi masa depan harus muncul lebih dulu daripada sesi yang jendela bukanya sudah lewat.
    expect($idBerikutnya[0])->toBe($dataBerikut['sesi']->id);

    $denyut = $this->getJson('/tv/'.$this->sekolah->papan_slug.'/denyut')
        ->assertOk()
        ->json();

    expect($denyut['tokens'])->toHaveCount(2)
        ->and(collect($denyut['sesi_berikutnya'])->pluck('id')->all())->toBe($idBerikutnya);
});
