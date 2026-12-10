<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Academic\Models\Subject;
use App\Domain\Event\Models\EventCommitteeMember;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use PhpOffice\PhpSpreadsheet\IOFactory;

function siapkanEventRekapPengawas(): array
{
    $school = School::factory()->create();
    $admin = User::factory()->admin()->untukSekolah($school)->create();
    $operator = User::factory()->operator()->untukSekolah($school)->create();
    $tahun = AcademicYear::factory()->untukSekolah($school)->create();
    $semester = Semester::factory()->create([
        'school_id' => $school->id,
        'academic_year_id' => $tahun->id,
    ]);
    $mapel = Subject::factory()->untukSekolah($school)->create(['name' => 'Matematika']);
    $event = SchoolEvent::factory()
        ->untukSekolah($school)
        ->for($tahun, 'academicYear')
        ->for($semester, 'semester')
        ->create(['code' => 'EV-REKAP-01', 'name' => 'PAS Ganjil']);

    $room1 = Room::factory()->untukSekolah($school)->create(['code' => 'R-01', 'name' => 'Ruang 1']);
    $room2 = Room::factory()->untukSekolah($school)->create(['code' => 'R-02', 'name' => 'Ruang 2', 'khusus_perangkat' => true]);

    $er1 = EventRoom::create([
        'school_id' => $school->id,
        'event_id' => $event->id,
        'room_id' => $room1->id,
        'capacity' => 30,
    ]);
    $er2 = EventRoom::create([
        'school_id' => $school->id,
        'event_id' => $event->id,
        'room_id' => $room2->id,
        'capacity' => 30,
    ]);

    $pengawasA = User::factory()->pengawas()->untukSekolah($school)->create(['name' => 'Ahmad Pengawas', 'username' => 'ahmad.p']);
    $pengawasB = User::factory()->pengawas()->untukSekolah($school)->create(['name' => 'Budi Pengawas', 'username' => 'budi.p']);
    $pengawasC = User::factory()->pengawas()->untukSekolah($school)->create(['name' => 'Citra Cadangan', 'username' => 'citra.p']);
    $ketuaPanitia = User::factory()->guru()->untukSekolah($school)->create(['name' => 'Dedi Ketua', 'username' => 'dedi.ketua']);
    $proktorPanitia = User::factory()->pengawas()->untukSekolah($school)->create(['name' => 'Eko Proktor', 'username' => 'eko.proktor']);

    foreach ([$pengawasA, $pengawasB, $pengawasC] as $p) {
        EventCommitteeMember::create([
            'school_id' => $school->id,
            'event_id' => $event->id,
            'user_id' => $p->id,
            'name' => $p->name,
            'position' => 'pengawas',
            'scope' => 'event',
            'status' => 'aktif',
        ]);
    }

    EventCommitteeMember::create([
        'school_id' => $school->id,
        'event_id' => $event->id,
        'user_id' => $ketuaPanitia->id,
        'name' => $ketuaPanitia->name,
        'position' => 'ketua',
        'scope' => 'event',
        'status' => 'aktif',
    ]);

    EventCommitteeMember::create([
        'school_id' => $school->id,
        'event_id' => $event->id,
        'user_id' => $proktorPanitia->id,
        'name' => $proktorPanitia->name,
        'position' => 'proktor',
        'scope' => 'event',
        'status' => 'aktif',
    ]);

    $ujian = app(ExamRegistrar::class)->buat($event, [
        'subject_id' => $mapel->id,
        'title' => 'PAS Matematika',
        'exam_type' => 'PAS',
        'duration_minutes' => 90,
        'class_id' => [],
    ], $admin->id);

    $sesi1 = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 07:30:00',
        'access_closes_at' => '2026-12-01 09:00:00',
        'hard_end_at' => '2026-12-01 09:30:00',
        'event_room_id' => [$er1->id, $er2->id],
    ]);

    $sesi2 = app(SesiService::class)->buat($ujian, [
        'access_opens_at' => '2026-12-01 10:00:00',
        'access_closes_at' => '2026-12-01 11:30:00',
        'hard_end_at' => '2026-12-01 12:00:00',
        'event_room_id' => [$er1->id],
    ]);

    $ruangSesi1R1 = ExamSessionRoom::query()->where('exam_session_id', $sesi1->id)->where('event_room_id', $er1->id)->firstOrFail();
    $ruangSesi1R2 = ExamSessionRoom::query()->where('exam_session_id', $sesi1->id)->where('event_room_id', $er2->id)->firstOrFail();
    $ruangSesi2R1 = ExamSessionRoom::query()->where('exam_session_id', $sesi2->id)->where('event_room_id', $er1->id)->firstOrFail();

    // Ahmad: 2 penugasan aktif
    SupervisionAssignment::create([
        'school_id' => $school->id,
        'exam_session_room_id' => $ruangSesi1R1->id,
        'supervisor_id' => $pengawasA->id,
        'assigned_by' => $admin->id,
        'status' => 'aktif',
    ]);
    SupervisionAssignment::create([
        'school_id' => $school->id,
        'exam_session_room_id' => $ruangSesi2R1->id,
        'supervisor_id' => $pengawasA->id,
        'assigned_by' => $admin->id,
        'status' => 'aktif',
    ]);

    // Budi: 1 penugasan nonaktif (tidak boleh dihitung)
    SupervisionAssignment::create([
        'school_id' => $school->id,
        'exam_session_room_id' => $ruangSesi2R1->id,
        'supervisor_id' => $pengawasB->id,
        'assigned_by' => $admin->id,
        'status' => 'dibatalkan',
    ]);

    // Panitia non-pengawas yang ditugaskan di ruang khusus perangkat (harus dikecualikan)
    SupervisionAssignment::create([
        'school_id' => $school->id,
        'exam_session_room_id' => $ruangSesi1R2->id,
        'supervisor_id' => $ketuaPanitia->id,
        'assigned_by' => $admin->id,
        'status' => 'aktif',
    ]);
    SupervisionAssignment::create([
        'school_id' => $school->id,
        'exam_session_room_id' => $ruangSesi1R2->id,
        'supervisor_id' => $proktorPanitia->id,
        'assigned_by' => $admin->id,
        'status' => 'aktif',
    ]);

    return compact(
        'school',
        'admin',
        'operator',
        'event',
        'pengawasA',
        'pengawasB',
        'pengawasC',
        'ketuaPanitia',
        'proktorPanitia',
    );
}

it('mengunduh rekap jumlah pengawasan per pengawas sebagai XLSX tanpa menyertakan panitia', function () {
    $d = siapkanEventRekapPengawas();

    $respon = masukSebagai($this, $d['admin'])
        ->get("/admin/events/{$d['event']->id}/pengawas/rekap-excel");

    $respon->assertOk();

    expect($respon->headers->get('content-type'))
        ->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($respon->headers->get('content-disposition'))
        ->toContain('attachment')
        ->toContain('rekap-pengawasan-ev-rekap-01.xlsx');

    $isi = $respon->getContent();
    expect(substr($isi, 0, 2))->toBe('PK');

    $jalur = tempnam(sys_get_temp_dir(), 'uji-rekap-pengawas-').'.xlsx';
    file_put_contents($jalur, $isi);

    $spreadsheet = IOFactory::load($jalur);
    @unlink($jalur);

    expect($spreadsheet->getSheetCount())->toBe(2);

    $sheetRekap = $spreadsheet->getSheetByName('Rekap Pengawasan');
    expect($sheetRekap)->not->toBeNull();

    // Header berada di baris 5
    expect($sheetRekap->getCell('A5')->getValue())->toBe('No')
        ->and($sheetRekap->getCell('B5')->getValue())->toBe('Nama Pengawas')
        ->and($sheetRekap->getCell('E5')->getValue())->toBe('Jumlah Pengawasan');

    // 3 pengawas (Ahmad, Budi, Citra) -> baris 6, 7, 8; baris 9 adalah TOTAL
    $namaTerbaca = [
        $sheetRekap->getCell('B6')->getValue() => (int) $sheetRekap->getCell('E6')->getValue(),
        $sheetRekap->getCell('B7')->getValue() => (int) $sheetRekap->getCell('E7')->getValue(),
        $sheetRekap->getCell('B8')->getValue() => (int) $sheetRekap->getCell('E8')->getValue(),
    ];

    expect($namaTerbaca)->toBe([
        'Ahmad Pengawas' => 2,
        'Budi Pengawas' => 0,
        'Citra Cadangan' => 0,
    ]);

    // Panitia (Dedi Ketua, Eko Proktor) tidak boleh muncul
    $semuaSelRekap = $sheetRekap->toArray();
    $teksRekap = json_encode($semuaSelRekap);
    expect($teksRekap)->not->toContain('Dedi Ketua')
        ->and($teksRekap)->not->toContain('Eko Proktor');

    // Baris TOTAL memakai formula SUM dengan hasil terhitung 2
    expect($sheetRekap->getCell('A9')->getValue())->toBe('TOTAL')
        ->and($sheetRekap->getCell('E9')->getValue())->toBe('=SUM(E6:E8)')
        ->and((int) $sheetRekap->getCell('E9')->getCalculatedValue())->toBe(2);

    // Sheet 2: Rincian Penugasan hanya memuat 2 penugasan aktif milik Ahmad Pengawas
    $sheetRincian = $spreadsheet->getSheetByName('Rincian Penugasan');
    expect($sheetRincian)->not->toBeNull();

    $teksRincian = json_encode($sheetRincian->toArray());
    expect($sheetRincian->getCell('B4')->getValue())->toBe('Ahmad Pengawas')
        ->and($sheetRincian->getCell('B5')->getValue())->toBe('Ahmad Pengawas')
        ->and($sheetRincian->getCell('B6')->getValue())->toBeNull()
        ->and($teksRincian)->not->toContain('Dedi Ketua')
        ->and($teksRincian)->not->toContain('Eko Proktor')
        ->and($teksRincian)->not->toContain('Budi Pengawas');
});

it('mengizinkan operator mengunduh rekap pengawas dan menolak akses lintas sekolah serta non-admin', function () {
    $d = siapkanEventRekapPengawas();

    masukSebagai($this, $d['operator'])
        ->get("/operator/events/{$d['event']->id}/pengawas/rekap-excel")
        ->assertOk();

    // Admin sekolah lain -> 404 (SchoolScope)
    $sekolahLain = School::factory()->create();
    $adminLain = User::factory()->admin()->untukSekolah($sekolahLain)->create();

    masukSebagai($this, $adminLain)
        ->get("/admin/events/{$d['event']->id}/pengawas/rekap-excel")
        ->assertNotFound();

    // Guru bukan panitia / siswa -> 403
    $guru = User::factory()->guru()->untukSekolah($d['school'])->create();
    $siswa = User::factory()->siswa()->untukSekolah($d['school'])->create();

    masukSebagai($this, $guru)
        ->get("/admin/events/{$d['event']->id}/pengawas/rekap-excel")
        ->assertForbidden();

    masukSebagai($this, $siswa)
        ->get("/admin/events/{$d['event']->id}/pengawas/rekap-excel")
        ->assertForbidden();
});
