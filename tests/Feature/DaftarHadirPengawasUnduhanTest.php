<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Attendance\Enums\PeranTandaTangan;
use App\Domain\Attendance\Enums\StatusPresensi;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\SessionReport;
use App\Domain\Attendance\Models\SessionReportSignature;
use App\Domain\Attendance\Services\DaftarHadirPengawasPdf;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Services\PengawasService;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Support\Facades\Storage;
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

it('menyusun data kelas ruang, kehadiran siswa hadir/tidak, dan ttd digital berita acara', function () {
    Storage::fake('local');

    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $ruangSesi = $data['ruang']->first();
    $ruangFisik = $ruangSesi->eventRoom->room;
    $ruangFisik->forceFill(['location' => 'Kelas X IPA 1'])->save();

    // Siswa 1 hadir, Siswa 2 tidak hadir.
    AttendanceRecord::query()
        ->where('exam_participant_id', $data['peserta'][0]->id)
        ->update(['attendance_status' => StatusPresensi::Hadir->value]);
    AttendanceRecord::query()
        ->where('exam_participant_id', $data['peserta'][1]->id)
        ->update(['attendance_status' => StatusPresensi::TidakHadir->value]);

    // Tanda tangan digital pengawas pada berita acara ruang-sesi.
    $laporan = SessionReport::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruangSesi->id,
        'status' => SessionReport::STATUS_FINAL,
        'pernyataan_presensi' => true,
        'pernyataan_keluar' => true,
    ]);

    $pngPalsu = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $pathTtd = "laporan/{$this->sekolah->id}/{$laporan->id}/ttd-pengawas.png";
    Storage::disk('local')->put($pathTtd, $pngPalsu);

    SessionReportSignature::create([
        'school_id' => $this->sekolah->id,
        'session_report_id' => $laporan->id,
        'peran' => PeranTandaTangan::Pengawas,
        'nama' => $data['pengawas']->name,
        'path' => $pathTtd,
        'ditandatangani_pada' => now(),
        'ditandatangani_oleh' => $data['pengawas']->id,
    ]);

    $hasil = app(DaftarHadirPengawasPdf::class)->dataUntukPdf($data['event']);
    $baris = $hasil['sesi'][0]['baris'][0];

    expect($hasil['ringkasan']['sesi'])->toBe(1)
        ->and($hasil['ringkasan']['penugasan'])->toBe(1)
        ->and($hasil['sesi'][0]['jumlah_ttd'])->toBe(1)
        ->and($hasil['sesi'][0]['rekap_siswa'])->toBe([
            'total' => 2,
            'hadir' => 1,
            'tidak_hadir' => 1,
            'belum_verifikasi' => 0,
        ])
        ->and($baris['nama'])->toBe($data['pengawas']->name)
        ->and($baris['ruang_kode'])->toBe('R-01-'.$data['event']->id)
        ->and($baris['kelas_ruang'])->toBe('Kelas X IPA 1')
        ->and($baris['siswa_total'])->toBe(2)
        ->and($baris['siswa_hadir'])->toBe(1)
        ->and($baris['siswa_tidak_hadir'])->toBe(1)
        ->and($baris['ttd_data_uri'])->toStartWith('data:image/png;base64,');
});

it('mengunduh PDF daftar hadir pengawas per sesi beserta tanda tangan digital dan rekap hadir siswa', function () {
    Storage::fake('local');

    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);
    $ruangSesi = $data['ruang']->first();
    $ruangSesi->eventRoom->room->forceFill(['location' => 'Kelas X-A'])->save();

    AttendanceRecord::query()
        ->where('exam_participant_id', $data['peserta'][0]->id)
        ->update(['attendance_status' => StatusPresensi::Hadir->value]);
    AttendanceRecord::query()
        ->where('exam_participant_id', $data['peserta'][1]->id)
        ->update(['attendance_status' => StatusPresensi::TidakHadir->value]);

    $laporan = SessionReport::create([
        'school_id' => $this->sekolah->id,
        'exam_session_room_id' => $ruangSesi->id,
        'status' => SessionReport::STATUS_DRAFT,
        'pernyataan_presensi' => false,
        'pernyataan_keluar' => false,
    ]);

    $pngPalsu = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $pathTtd = "laporan/{$this->sekolah->id}/{$laporan->id}/ttd-pengawas.png";
    Storage::disk('local')->put($pathTtd, $pngPalsu);

    SessionReportSignature::create([
        'school_id' => $this->sekolah->id,
        'session_report_id' => $laporan->id,
        'peran' => PeranTandaTangan::Pengawas,
        'nama' => $data['pengawas']->name,
        'path' => $pathTtd,
        'ditandatangani_pada' => now(),
        'ditandatangani_oleh' => $data['pengawas']->id,
    ]);

    app(SchoolResolver::class)->forget();

    $respon = $this->actingAs($this->admin)
        ->get("/admin/unduhan/daftar-hadir-pengawas/pdf?event_id={$data['event']->id}&sesi_id={$data['sesi']->id}&monokrom=1");

    $respon->assertOk();

    $pdfBinary = $respon->getContent();
    preg_match('/\/MediaBox\s*\[\s*[0-9.]+\s+[0-9.]+\s+([0-9.]+)\s+([0-9.]+)\s*\]/', $pdfBinary, $ukuran);

    expect($respon->headers->get('content-type'))->toContain('application/pdf')
        ->and($respon->headers->get('content-disposition'))->toContain('daftar-hadir-pengawas-')
        ->and(substr($pdfBinary, 0, 4))->toBe('%PDF')
        ->and((float) ($ukuran[1] ?? 0))->toBeGreaterThan((float) ($ukuran[2] ?? 0));

    $dataPdf = app(DaftarHadirPengawasPdf::class)->dataUntukPdf($data['event'], $data['sesi']->id);

    $html = view('laporan.daftar-hadir-pengawas', [
        'sekolah' => ['nama' => $this->sekolah->name, 'npsn' => $this->sekolah->npsn, 'logo' => null, 'alamat' => null],
        'event' => $data['event'],
        'sesi' => $dataPdf['sesi'],
        'ringkasan' => $dataPdf['ringkasan'],
        'monokrom' => true,
        'kepsek' => ['nama' => null, 'nip' => null],
        'dicetak' => '03 Des 2026 07:15',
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
        ->toContain('Kelas X-A')
        ->toContain('Hadir:')
        ->toContain('Tidak hadir:')
        ->toContain('data:image/png;base64,');
});

it('mengecualikan ruang media center, lab, dan khusus perangkat dari daftar hadir pengawas', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    $mediaCenter = Room::factory()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'MC-01',
        'name' => 'Media Center',
        'khusus_perangkat' => false,
    ]);
    $lab = Room::factory()->khususPerangkat()->create([
        'school_id' => $this->sekolah->id,
        'code' => 'LAB-01',
        'name' => 'Lab Komputer 1',
    ]);

    foreach ([$mediaCenter, $lab] as $ruangKhusus) {
        $er = EventRoom::create([
            'school_id' => $this->sekolah->id,
            'event_id' => $data['event']->id,
            'room_id' => $ruangKhusus->id,
            'status' => 'aktif',
        ]);
        $esr = ExamSessionRoom::create([
            'school_id' => $this->sekolah->id,
            'exam_session_id' => $data['sesi']->id,
            'event_room_id' => $er->id,
        ]);
        $petugas = User::factory()->pengawas()->untukSekolah($this->sekolah)->create();
        app(PengawasService::class)->tugaskan($esr, $petugas, $this->admin->id);
    }

    $hasil = app(DaftarHadirPengawasPdf::class)->dataUntukPdf($data['event']);
    $daftar = app(DaftarHadirPengawasPdf::class)->daftarEventUntukSekolah($this->sekolah->id);

    expect($hasil['ringkasan']['penugasan'])->toBe(1)
        ->and($hasil['sesi'][0]['jumlah_ruang'])->toBe(1)
        ->and($hasil['sesi'][0]['baris'])->toHaveCount(1)
        ->and($hasil['sesi'][0]['baris'][0]['ruang_kode'])->toBe('R-01-'.$data['event']->id)
        ->and($daftar[0]['sesi'][0]['ruang_count'])->toBe(1)
        ->and($daftar[0]['sesi'][0]['pengawas_count'])->toBe(1);
});

it('menolak admin sekolah lain mengunduh daftar hadir pengawas lintas tenant', function () {
    $data = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin);

    app(SchoolResolver::class)->forget();

    $this->actingAs($this->adminLain)
        ->get("/admin/unduhan/daftar-hadir-pengawas/pdf?event_id={$data['event']->id}")
        ->assertNotFound();
});
