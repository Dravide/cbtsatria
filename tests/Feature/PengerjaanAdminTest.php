<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\ExamViolation;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Grading\Models\ExamResult;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Enums\JenisSoal;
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
        'username' => 'admin.pengerjaan',
    ]);
});

it('menampilkan daftar semua siswa yang mengerjakan beserta status dan jumlah soal masuk', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 2);
    [$siswa1, $siswa2] = $paket['siswa'];
    [$peserta1, $peserta2] = $paket['peserta'];

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta1);
    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta2);

    mulaiAttempt($this, $siswa1, $peserta1, $paket['token']);
    mulaiAttempt($this, $siswa2, $peserta2, $paket['token']);

    $attempt1 = attemptBerjalan($peserta1);
    $attempt2 = attemptBerjalan($peserta2);

    // Siswa 1 menjawab 1 butir agar `soal_masuk = 1`.
    $butirPg = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt1->id)
        ->whereHas('soal', fn ($q) => $q->where('jenis', JenisSoal::PilihanGanda->value))
        ->firstOrFail();

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa1)
        ->postJson("/siswa/ujian/{$peserta1->id}/butir/{$butirPg->id}", [
            'isi' => ['opsi' => ['a']],
        ])
        ->assertOk();

    // Siswa 2 dikunci agar tampil status berbeda.
    $attempt2->forceFill([
        'status' => ExamAttempt::STATUS_DIKUNCI,
        'lock_reason' => 'Pelanggaran layar penuh',
        'locked_at' => now(),
    ])->save();

    app(SchoolResolver::class)->forget();
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Pengerjaan/Index')
            ->where('sesi_aktif.id', $paket['sesi']->id)
            ->where('filters.sesi_id', (string) $paket['sesi']->id)
            ->where('angka.total', 2)
            ->where('angka.mengerjakan', 1)
            ->where('angka.terkunci', 1)
            ->has('pengerjaan.data', 2)
            ->where('pengerjaan.data.0.soal_masuk', fn ($v) => is_int($v))
            ->where('pengerjaan.data.0.soal_total', fn ($v) => $v >= 1));

    // Filter pencarian nama & status terkunci bekerja.
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan?status=dikunci&cari='.urlencode($siswa2->name))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('pengerjaan.data', 1)
            ->where('pengerjaan.data.0.id', $attempt2->id)
            ->where('pengerjaan.data.0.status', ExamAttempt::STATUS_DIKUNCI));
});

it('menampilkan satu sesi aktif secara bawaan agar tidak menumpuk dan bisa berpindah antar sesi', function () {
    $paket1 = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswa1] = $paket1['siswa'];
    [$peserta1] = $paket1['peserta'];
    verifikasiHadir($this, $paket1['pengawas'], $paket1['ruang'][0], $peserta1);
    mulaiAttempt($this, $siswa1, $peserta1, $paket1['token']);

    $sesi1 = $paket1['sesi'];
    $sesi1->forceFill(['status' => StatusSesi::Selesai])->save();
    attemptBerjalan($peserta1)->forceFill([
        'status' => ExamAttempt::STATUS_DIKIRIM,
        'submitted_at' => now(),
    ])->save();

    $paket2 = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswa2] = $paket2['siswa'];
    [$peserta2] = $paket2['peserta'];
    verifikasiHadir($this, $paket2['pengawas'], $paket2['ruang'][0], $peserta2);
    mulaiAttempt($this, $siswa2, $peserta2, $paket2['token']);

    $sesi2 = $paket2['sesi'];

    app(SchoolResolver::class)->forget();

    // Tanpa parameter `sesi_id`: hanya sesi aktif (#2) yang dimuat.
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sesi_id', (string) $sesi2->id)
            ->where('sesi_aktif.id', $sesi2->id)
            ->where('angka.total', 1)
            ->has('pengerjaan.data', 1)
            ->where('pengerjaan.data.0.nama', $siswa2->name));

    // Pilih sesi #1: hanya menampilkan peserta sesi #1.
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan?sesi_id='.$sesi1->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sesi_id', (string) $sesi1->id)
            ->where('sesi_aktif.id', $sesi1->id)
            ->has('pengerjaan.data', 1)
            ->where('pengerjaan.data.0.nama', $siswa1->name));

    // Opsi `semua` tetap bisa menampilkan lintas sesi bila dibutuhkan.
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan?sesi_id=semua')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sesi_id', 'semua')
            ->where('sesi_aktif', null)
            ->where('angka.total', 2)
            ->has('pengerjaan.data', 2));
});

it('mengizinkan admin menyelesaikan ujian siswa berjalan dan menghitung nilainya', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswa] = $paket['siswa'];
    [$peserta] = $paket['peserta'];

    // Pasang minimal waktu sangat panjang agar teruji bahwa Admin bisa menyelesaikan langsung.
    $paket['ujian']->forceFill(['min_duration_minutes' => 120])->save();

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta);
    mulaiAttempt($this, $siswa, $peserta, $paket['token']);

    $attempt = attemptBerjalan($peserta);

    $butirPg = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt->id)
        ->whereHas('soal', fn ($q) => $q->where('jenis', JenisSoal::PilihanGanda->value))
        ->firstOrFail();

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa)
        ->postJson("/siswa/ujian/{$peserta->id}/butir/{$butirPg->id}", [
            'isi' => ['opsi' => $butirPg->soal->kunci_json['opsi'] ?? ['a']],
        ])
        ->assertOk();

    app(SchoolResolver::class)->forget();
    $this->actingAs($this->admin)
        ->post("/admin/pengerjaan/{$attempt->id}/selesaikan", [
            'alasan' => 'Perangkat siswa mati total dan sudah dikonfirmasi pengawas.',
        ])
        ->assertRedirect()
        ->assertSessionHas('sukses');

    $attempt->refresh();
    expect($attempt->status)->toBe(ExamAttempt::STATUS_DIKIRIM)
        ->and($attempt->submitted_at)->not->toBeNull();

    $logTindakan = ExamViolation::query()
        ->where('exam_attempt_id', $attempt->id)
        ->where('violation_type', 'diselesaikan_admin')
        ->first();

    expect($logTindakan)->not->toBeNull()
        ->and((int) $logTindakan->severity)->toBe(0)
        ->and($logTindakan->metadata_json['alasan'])->toBe('Perangkat siswa mati total dan sudah dikonfirmasi pengawas.');

    expect(ExamResult::query()->where('exam_attempt_id', $attempt->id)->exists())->toBeTrue();
});

it('mengizinkan hentikan, buka kunci, selesaikan terkunci, dan reset dari laman pengerjaan', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswa] = $paket['siswa'];
    [$peserta] = $paket['peserta'];

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta);
    mulaiAttempt($this, $siswa, $peserta, $paket['token']);

    $attempt = attemptBerjalan($peserta);

    app(SchoolResolver::class)->forget();

    // Hentikan -> terkunci.
    $this->actingAs($this->admin)
        ->post("/admin/pengerjaan/{$attempt->id}/hentikan", [
            'pesan' => 'Dihentikan sementara untuk pindah perangkat.',
        ])
        ->assertRedirect()
        ->assertSessionHas('sukses');

    $attempt->refresh();
    expect($attempt->status)->toBe(ExamAttempt::STATUS_DIKUNCI)
        ->and($attempt->lock_reason)->toBe('Dihentikan sementara untuk pindah perangkat.');

    // Selesaikan saat status masih terkunci -> selesai & kunci dilepas.
    $this->actingAs($this->admin)
        ->post("/admin/pengerjaan/{$attempt->id}/selesaikan", [
            'alasan' => 'Diselesaikan oleh Admin setelah pemeriksaan.',
        ])
        ->assertRedirect()
        ->assertSessionHas('sukses');

    $attempt->refresh();
    expect($attempt->status)->toBe(ExamAttempt::STATUS_DIKIRIM)
        ->and($attempt->lock_reason)->toBeNull()
        ->and($attempt->locked_at)->toBeNull();

    // Reset -> status batal dan hasil dihapus.
    $this->actingAs($this->admin)
        ->post("/admin/pengerjaan/{$attempt->id}/reset", [
            'alasan' => 'Perlu mengulang sesi ujian.',
        ])
        ->assertRedirect()
        ->assertSessionHas('sukses');

    expect($attempt->fresh()->status)->toBe(ExamAttempt::STATUS_BATAL)
        ->and(ExamResult::query()->where('exam_attempt_id', $attempt->id)->exists())->toBeFalse();
});

it('menolak non-admin dan mengembalikan 404 untuk sekolah lain', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 1);
    [$siswa] = $paket['siswa'];
    [$peserta] = $paket['peserta'];

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta);
    mulaiAttempt($this, $siswa, $peserta, $paket['token']);
    $attempt = attemptBerjalan($peserta);

    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create([
        'username' => 'guru.bukan.admin',
    ]);

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa)->get('/admin/pengerjaan')->assertForbidden();
    $this->actingAs($guru)
        ->post("/admin/pengerjaan/{$attempt->id}/selesaikan", ['alasan' => 'Tidak sah'])
        ->assertForbidden();

    $sekolahLain = School::factory()->create();
    $adminLain = User::factory()->admin()->untukSekolah($sekolahLain)->create([
        'username' => 'admin.sekolah.lain',
    ]);

    app(SchoolResolver::class)->forget();
    $this->actingAs($adminLain)
        ->post("/admin/pengerjaan/{$attempt->id}/selesaikan", ['alasan' => 'Lintas sekolah'])
        ->assertNotFound();
});

it('mendukung filter gabungan dan partial reload tanpa memuat ulang opsi sesi', function () {
    $paket = siapkanUjianSiswa($this->sekolah, $this->tahun, $this->semester, $this->admin, [], 2);
    [$siswa1, $siswa2] = $paket['siswa'];
    [$peserta1, $peserta2] = $paket['peserta'];

    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta1);
    verifikasiHadir($this, $paket['pengawas'], $paket['ruang'][0], $peserta2);

    mulaiAttempt($this, $siswa1, $peserta1, $paket['token']);
    mulaiAttempt($this, $siswa2, $peserta2, $paket['token']);

    $attempt1 = attemptBerjalan($peserta1);
    $butirPg = AttemptQuestion::query()
        ->where('exam_attempt_id', $attempt1->id)
        ->whereHas('soal', fn ($q) => $q->where('jenis', JenisSoal::PilihanGanda->value))
        ->firstOrFail();

    app(SchoolResolver::class)->forget();
    $this->actingAs($siswa1)
        ->postJson("/siswa/ujian/{$peserta1->id}/butir/{$butirPg->id}", [
            'isi' => ['opsi' => ['a']],
        ])
        ->assertOk();

    // Uji filter gabungan event_id + ruang_id + sesi_id + status + cari (pastikan tidak ada ambiguitas kolom JOIN).
    app(SchoolResolver::class)->forget();
    $query = http_build_query([
        'event_id' => $paket['event']->id,
        'ruang_id' => $paket['ruang'][0]->id,
        'sesi_id' => $paket['sesi']->id,
        'status' => ExamAttempt::STATUS_BERJALAN,
        'cari' => $siswa1->name,
    ]);

    $awal = $this->actingAs($this->admin)
        ->get('/admin/pengerjaan?'.$query)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Pengerjaan/Index')
            ->has('opsi.sesi', 1)
            ->has('pengerjaan.data', 1)
            ->where('pengerjaan.data.0.nama', $siswa1->name)
            ->where('pengerjaan.data.0.soal_masuk', 1));

    $versi = (string) ($awal->viewData('page')['version'] ?? '');

    // Uji partial reload auto-refresh (only: pengerjaan, angka, sesi_aktif) tanpa menghitung opsi.
    $this->actingAs($this->admin)
        ->get('/admin/pengerjaan?sesi_id='.$paket['sesi']->id, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $versi,
            'X-Inertia-Partial-Component' => 'Admin/Pengerjaan/Index',
            'X-Inertia-Partial-Data' => 'pengerjaan,angka,sesi_aktif',
        ])
        ->assertOk()
        ->assertJsonMissingPath('props.opsi')
        ->assertJsonPath('props.sesi_aktif.id', $paket['sesi']->id)
        ->assertJsonPath('props.angka.total', 2)
        ->assertJsonCount(2, 'props.pengerjaan.data');
});
