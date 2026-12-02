<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Exam\Services\DaftarHadirPengawasPdf;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->sekolah = School::factory()->create(['name' => 'SMK Negeri 1']);
    $this->lain = School::factory()->create(['name' => 'SMK Negeri 2']);

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.unduhan',
    ]);

    $this->adminLain = User::factory()->admin()->untukSekolah($this->lain)->create([
        'username' => 'admin.unduhan.lain',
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

it('menampilkan daftar event dan sesi pada laman /admin/unduhan', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    app(SchoolResolver::class)->forget();

    $this->actingAs($this->admin)
        ->get('/admin/unduhan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Unduhan')
            ->where('sekolah', 'SMK Negeri 1')
            ->has('dokumen', 2)
            ->has('events', 1)
            ->where('events.0.id', $data['event']->id)
            ->where('events.0.sesi.0.id', $data['sesi']->id)
            ->where('events.0.sesi.0.pengawas_count', 1)
        );
});

it('menyusun data daftar hadir pengawas setiap sesi dengan ruang, kelas, dan nama pengawas', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    $hasil = app(DaftarHadirPengawasPdf::class)->dataUntukPdf($data['event']);

    expect($hasil['ringkasan']['sesi'])->toBe(1)
        ->and($hasil['ringkasan']['penugasan'])->toBe(1)
        ->and($hasil['sesi'][0]['id'])->toBe($data['sesi']->id)
        ->and($hasil['sesi'][0]['baris'])->toHaveCount(1)
        ->and($hasil['sesi'][0]['baris'][0]['nama'])->toBe($data['pengawas']->name)
        ->and($hasil['sesi'][0]['baris'][0]['ruang_kode'])->toBe('R-01-'.$data['event']->id)
        ->and($hasil['sesi'][0]['baris'][0]['kelas_teks'])->toBe('X-1-'.$data['event']->id);
});

it('mengunduh PDF daftar hadir pengawas per sesi beserta mode monokrom', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    app(SchoolResolver::class)->forget();

    $respon = $this->actingAs($this->admin)
        ->get("/admin/unduhan/daftar-hadir-pengawas/pdf?event_id={$data['event']->id}&sesi_id={$data['sesi']->id}&monokrom=1");

    $respon->assertOk();

    expect($respon->headers->get('content-type'))->toContain('application/pdf')
        ->and($respon->headers->get('content-disposition'))->toContain('daftar-hadir-pengawas-')
        ->and(substr($respon->getContent(), 0, 4))->toBe('%PDF');

    $html = view('laporan.daftar-hadir-pengawas', [
        'sekolah' => ['nama' => $this->sekolah->name, 'npsn' => $this->sekolah->npsn, 'logo' => null, 'alamat' => null],
        'event' => $data['event'],
        'sesi' => app(DaftarHadirPengawasPdf::class)->dataUntukPdf($data['event'], $data['sesi']->id)['sesi'],
        'ringkasan' => ['sesi' => 1, 'penugasan' => 1],
        'monokrom' => true,
        'kepsek' => ['nama' => null, 'nip' => null],
        'dicetak' => '03 Des 2026 06:30',
    ])->render();

    expect($html)
        ->toContain('No')
        ->toContain('Nama')
        ->toContain('Ruang')
        ->toContain('Kelas')
        ->toContain('Kehadiran')
        ->toContain('Tanda Tangan')
        ->toContain($data['pengawas']->name)
        ->toContain('R-01-'.$data['event']->id)
        ->toContain('X-1-'.$data['event']->id);
});

it('menolak admin sekolah lain mengunduh daftar hadir pengawas lintas tenant', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    app(SchoolResolver::class)->forget();

    $this->actingAs($this->adminLain)
        ->get("/admin/unduhan/daftar-hadir-pengawas/pdf?event_id={$data['event']->id}")
        ->assertNotFound();
});
