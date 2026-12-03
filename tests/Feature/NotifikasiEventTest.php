<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Attendance\Enums\PeranTandaTangan;
use App\Domain\Attendance\Enums\SisiFoto;
use App\Domain\Attendance\Services\DeteksiTerputusMassal;
use App\Domain\Attendance\Services\InsidenService;
use App\Domain\Attendance\Services\KonteksRuang;
use App\Domain\Attendance\Services\LaporanSesiService;
use App\Domain\Attendance\Services\PencatatPelanggaran;
use App\Domain\Attendance\Services\PengendaliPengerjaan;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Services\EventStatusService;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Exam\Services\PembekuPaket;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Services\BankSoalService;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Support\PengaturanBawaan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

it('menyimpan pengaturan notifikasi event melalui /admin/pengaturan', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create();

    $payload = array_merge(PengaturanBawaan::NILAI, [
        'notifikasi_terkunci' => true,
        'notifikasi_pelanggaran' => false,
        'notifikasi_terputus_massal' => true,
        'notifikasi_insiden' => false,
        'notifikasi_suara' => true,
    ]);

    masukUji($this, $admin)
        ->put('/admin/pengaturan', $payload)
        ->assertSessionHas('sukses');

    $tersimpan = $sekolah->refresh()->settings;
    expect($tersimpan['notifikasi_pelanggaran'])->toBeFalse()
        ->and($tersimpan['notifikasi_insiden'])->toBeFalse()
        ->and($tersimpan['notifikasi_suara'])->toBeTrue();
});

it('mencatat notifikasi saat peserta terkunci dan saat pengawas mencatat insiden', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create();
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $data = siapkanUjianSiswa($sekolah, $tahun, $semester, $admin);
    $peserta = $data['peserta']->first();
    $siswa = $data['siswa'][0];
    $ruang = $data['ruang']->first();

    $data['event']->forceFill([
        'violation_thresholds' => [
            'keluar_tab' => 1,
            'layar_terbagi' => 1,
            'jendela_mengambang' => 1,
        ],
    ])->save();

    verifikasiHadir($this, $data['pengawas'], $ruang, $peserta);
    mulaiAttempt($this, $siswa, $peserta, $data['token']);
    $attempt = attemptBerjalan($peserta);

    // Pelanggaran tingkat 3 (sesi_ganda) -> langsung terkunci & memicu notifikasi kritis.
    app(PencatatPelanggaran::class)->catat($attempt, 'sesi_ganda');

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->where('jenis', EventNotification::JENIS_TERKUNCI)
        ->where('tingkat', EventNotification::TINGKAT_BAD)
        ->exists())->toBeTrue();

    // Pengawas mencatat insiden -> memicu notifikasi insiden.
    masukUji($this, $data['pengawas']);
    app(InsidenService::class)->catat(
        $ruang,
        KonteksRuang::dari($ruang),
        'listrik',
        'Listrik ruang padam 2 menit',
    );

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->where('jenis', EventNotification::JENIS_INSIDEN)
        ->exists())->toBeTrue();

    // Endpoint ringkas & halaman log + tandai dibaca.
    masukUji($this, $admin)
        ->getJson("/admin/events/{$data['event']->id}/notifikasi/ringkas")
        ->assertOk()
        ->assertJsonPath('belum_dibaca', 2)
        ->assertJsonPath('kritis_belum_dibaca', 1);

    $notif = EventNotification::query()->where('event_id', $data['event']->id)->firstOrFail();

    masukUji($this, $admin)
        ->postJson("/admin/events/{$data['event']->id}/notifikasi/{$notif->id}/baca")
        ->assertOk();

    expect($notif->refresh()->read_at)->not->toBeNull();

    masukUji($this, $admin)
        ->post("/admin/events/{$data['event']->id}/notifikasi/baca-semua")
        ->assertSessionHas('sukses');

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->whereNull('read_at')
        ->count())->toBe(0);

    masukUji($this, $admin)
        ->get("/admin/events/{$data['event']->id}/notifikasi")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Notifikasi')
            ->where('angka.total', 2)
            ->where('angka.terkunci', 1)
        );
});

it('mencatat notifikasi saat guru mengubah soal ketika ujian sedang berjalan atau sudah selesai', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create();
    $guru = User::factory()->guru()->untukSekolah($sekolah)->create(['name' => 'Pak Budi']);
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $data = siapkanUjianSiswa($sekolah, $tahun, $semester, $admin);
    $event = $data['event'];
    $snapshot = ExamQuestion::query()->where('exam_id', $data['ujian']->id)->firstOrFail();
    $soal = Question::query()->findOrFail($snapshot->question_id);

    // 1. Saat event masih Persiapan/Siap, mengubah soal tidak menimbulkan notifikasi ujian berjalan/selesai.
    $event->forceFill(['status' => EventStatus::Preparation])->save();
    masukUji($this, $guru);
    app(BankSoalService::class)->perbarui($soal, [
        'title' => 'Revisi Sebelum Ujian',
        'prompt_json' => ['teks' => '<p>Revisi sebelum mulai</p>'],
        'answer_key_json' => ['opsi' => ['a']],
        'opsi' => [
            ['option_key' => 'a', 'content_json' => ['teks' => '<p>A</p>']],
            ['option_key' => 'b', 'content_json' => ['teks' => '<p>B</p>']],
        ],
    ]);

    expect(EventNotification::query()
        ->where('event_id', $event->id)
        ->where('jenis', EventNotification::JENIS_PERUBAHAN_SOAL)
        ->exists())->toBeFalse();

    // 2. Saat event Berjalan, perubahan soal dicatat sebagai notifikasi kritis (bad).
    $event->forceFill(['status' => EventStatus::Ongoing])->save();
    app(BankSoalService::class)->perbarui($soal->refresh(), [
        'title' => 'Revisi Saat Ujian Berjalan',
        'prompt_json' => ['teks' => '<p>Revisi saat berjalan</p>'],
        'answer_key_json' => ['opsi' => ['a']],
        'opsi' => [
            ['option_key' => 'a', 'content_json' => ['teks' => '<p>A</p>']],
            ['option_key' => 'b', 'content_json' => ['teks' => '<p>B</p>']],
        ],
    ]);

    $notifBerjalan = EventNotification::query()
        ->where('event_id', $event->id)
        ->where('jenis', EventNotification::JENIS_PERUBAHAN_SOAL)
        ->latest('id')
        ->first();

    expect($notifBerjalan)->not->toBeNull()
        ->and($notifBerjalan->tingkat)->toBe(EventNotification::TINGKAT_BAD)
        ->and($notifBerjalan->pesan)->toContain('Pak Budi')
        ->and($notifBerjalan->tautan)->toBe("/admin/events/{$event->id}/mapel/soal");

    // 3. Saat event Selesai dan melewati jeda dedup, perubahan soal tetap terpantau (warn).
    $event->forceFill(['status' => EventStatus::Completed])->save();
    $this->travel(35)->seconds();
    app(BankSoalService::class)->arsipkan($soal->refresh());

    $notifSelesai = EventNotification::query()
        ->where('event_id', $event->id)
        ->where('jenis', EventNotification::JENIS_PERUBAHAN_SOAL)
        ->where('tingkat', EventNotification::TINGKAT_WARN)
        ->latest('id')
        ->first();

    expect($notifSelesai)->not->toBeNull()
        ->and($notifSelesai->judul)->toBe('Perubahan soal setelah ujian selesai');

    // 4. Sinkronisasi ke snapshot juga masuk ke notifikasi operasional event.
    app(PembekuPaket::class)->segarkanDariBank($event->refresh(), questionId: $soal->id, paksa: true);

    expect(EventNotification::query()
        ->where('event_id', $event->id)
        ->where('jenis', EventNotification::JENIS_OPERASIONAL_EVENT)
        ->where('konteks_label', 'SINKRON SOAL')
        ->exists())->toBeTrue();
});

it('mendeteksi lonjakan terputus massal, tindakan peserta, dan berita acara ruang', function () {
    $sekolah = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create(['name' => 'Admin Utama']);
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);

    $data = siapkanUjianSiswa($sekolah, $tahun, $semester, $admin, [], 3);
    $ruang = $data['ruang']->first();

    $data['event']->forceFill(['status' => EventStatus::Ongoing])->save();

    foreach ($data['peserta'] as $i => $peserta) {
        verifikasiHadir($this, $data['pengawas'], $ruang, $peserta);
        mulaiAttempt($this, $data['siswa'][$i], $peserta, $data['token']);
        $attempt = attemptBerjalan($peserta);
        $attempt->forceFill(['last_heartbeat_at' => now()->subSeconds(150)])->save();
    }

    // 1. Deteksi terputus massal menghasilkan tepat 1 notifikasi kritis (lalu cooldown menahan duplikasi).
    $tercatatPertama = app(DeteksiTerputusMassal::class)->periksa($sekolah->id);
    $tercatatKedua = app(DeteksiTerputusMassal::class)->periksa($sekolah->id);

    expect($tercatatPertama)->toBe(1)
        ->and($tercatatKedua)->toBe(0)
        ->and(EventNotification::query()
            ->where('event_id', $data['event']->id)
            ->where('jenis', EventNotification::JENIS_TERPUTUS)
            ->where('tingkat', EventNotification::TINGKAT_BAD)
            ->count())->toBe(1);

    // 2. Tindakan buka kunci & reset attempt masuk notifikasi tindakan_peserta.
    $attemptPertama = attemptBerjalan($data['peserta']->first());
    app(PencatatPelanggaran::class)->catatPembukaan($attemptPertama, 'Admin Utama', 'Perangkat diganti', $admin->id);
    app(PengendaliPengerjaan::class)->reset($attemptPertama->refresh(), 'Admin Utama', 'Gangguan jaringan');

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->where('jenis', EventNotification::JENIS_TINDAKAN_PESERTA)
        ->count())->toBe(2);

    // 3. Pengawas mengirim berita acara ruang masuk notifikasi berita_acara.
    Storage::fake('local');
    masukUji($this, $data['pengawas']);
    $konteks = KonteksRuang::dari($ruang);
    $laporanService = app(LaporanSesiService::class);
    $laporan = $laporanService->untuk($ruang);
    $laporanService->simpanFoto($laporan, SisiFoto::Sesudah, UploadedFile::fake()->image('ruang.png', 400, 300));
    $pngKosong = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    $laporanService->simpanTandaTangan($laporan, PeranTandaTangan::Pengawas, 'Pengawas 1', $pngKosong, $konteks);
    $laporanService->simpanCatatan($laporan, 'Sesi lancar', true, true);
    $laporanService->kirim($laporan->refresh(), $konteks);

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->where('jenis', EventNotification::JENIS_BERITA_ACARA)
        ->exists())->toBeTrue();

    // 4. Transisi status event ke Selesai masuk notifikasi operasional_event.
    app(EventStatusService::class)->pindah($data['event']->refresh(), EventStatus::Completed);

    expect(EventNotification::query()
        ->where('event_id', $data['event']->id)
        ->where('jenis', EventNotification::JENIS_OPERASIONAL_EVENT)
        ->where('konteks_label', 'EVENT SELESAI')
        ->exists())->toBeTrue();
});
