<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\JawabanService;
use App\Domain\Event\Contracts\ButirKesiapanUjian;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Support\IdentitasAplikasi;
use Illuminate\Support\Facades\DB;

it('cron event:sinkron-status melewati pengecekan kesiapan berulang bila jadwal mulai belum tiba', function () {
    $sekolah = School::factory()->create();
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();

    $eventMasaDepan = SchoolEvent::factory()->untukTahun($tahun)->create([
        'school_id' => $sekolah->id,
        'status' => EventStatus::Ready,
        'start_at' => now()->addDays(2),
        'end_at' => now()->addDays(4),
    ]);

    $eventMulaiSekarang = SchoolEvent::factory()->untukTahun($tahun)->create([
        'school_id' => $sekolah->id,
        'status' => EventStatus::Ready,
        'start_at' => now()->subMinute(),
        'end_at' => now()->addHours(3),
    ]);

    $dipanggilUntuk = [];

    app()->bind(ButirKesiapanUjian::class, fn () => new class($dipanggilUntuk) implements ButirKesiapanUjian
    {
        /** @param array<int, int> $dipanggilUntuk */
        public function __construct(private array &$dipanggilUntuk) {}

        public function butir(SchoolEvent $event): array
        {
            $this->dipanggilUntuk[] = $event->id;

            return [];
        }

        public function jumlahUjian(SchoolEvent $event): int
        {
            return 0;
        }
    });

    $this->artisan('event:sinkron-status')->assertSuccessful();

    expect($dipanggilUntuk)->not->toContain($eventMasaDepan->id)
        ->and($eventMasaDepan->refresh()->status)->toBe(EventStatus::Ready)
        ->and($eventMulaiSekarang->refresh()->status)->toBe(EventStatus::Ongoing);
});

it('meng-cache identitas aplikasi dan membatalkan cache saat sekolah diperbarui', function () {
    $sekolah = School::factory()->create([
        'branding' => ['nama' => 'Nama Awal CBT'],
    ]);
    $user = User::factory()->admin()->untukSekolah($sekolah)->create();

    masukUji($this, $user);

    expect(IdentitasAplikasi::nilai()['nama'])->toBe('Nama Awal CBT');

    $kueri = 0;
    DB::listen(function () use (&$kueri) {
        $kueri++;
    });

    expect(IdentitasAplikasi::nilai()['nama'])->toBe('Nama Awal CBT')
        ->and($kueri)->toBe(0);

    $sekolah->forceFill(['branding' => ['nama' => 'Nama Baru CBT']])->save();

    expect(IdentitasAplikasi::nilai()['nama'])->toBe('Nama Baru CBT');
});

it('meng-cache progres jawaban dan menyegarkan otomatis setelah simpan atau tandai', function () {
    $sekolah = School::factory()->create();
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = \App\Domain\Academic\Models\Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
    ]);
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create();

    $data = siapkanUjianSiswa($sekolah, $tahun, $semester, $admin);
    $peserta = $data['peserta'][0];
    verifikasiHadir($this, $data['pengawas'], $data['ruang'][0], $peserta);
    mulaiAttempt($this, $data['siswa'][0], $peserta, $data['token']);

    $attempt = ExamAttempt::query()->where('exam_participant_id', $peserta->id)->firstOrFail();
    $butir = AttemptQuestion::query()->where('exam_attempt_id', $attempt->id)->firstOrFail();

    /** @var JawabanService $jawaban */
    $jawaban = app(JawabanService::class);

    expect($jawaban->progres($attempt)['terjawab'])->toBe(0);

    $kueri = 0;
    DB::listen(function () use (&$kueri) {
        $kueri++;
    });

    expect($jawaban->progres($attempt)['terjawab'])->toBe(0)
        ->and($kueri)->toBe(0);

    $jawaban->simpan($attempt, $butir, ['opsi' => ['A']]);
    expect($jawaban->progres($attempt)['terjawab'])->toBe(1);

    $jawaban->tandai($attempt, $butir, true);
    expect($jawaban->progres($attempt)['ditandai'])->toBe(1);
});
