<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Semester;
use App\Domain\Event\Models\EventParticipant;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Services\SchoolResolver;
use Inertia\Testing\AssertableInertia;

it('menampilkan kandidat butuh perangkat di kios PC dan menempatkannya tanpa mengocok ulang siswa lain', function () {
    $sekolah = School::factory()->create();
    $tahun = AcademicYear::factory()->untukSekolah($sekolah)->aktif()->create();
    $semester = Semester::factory()->create([
        'school_id' => $sekolah->id,
        'academic_year_id' => $tahun->id,
        'name' => 'Ganjil',
    ]);
    $admin = User::factory()->admin()->untukSekolah($sekolah)->create([
        'username' => 'admin.kios.pc',
    ]);

    $paket = siapkanUjianSiswa($sekolah, $tahun, $semester, $admin);
    [$siswa1, $siswa2] = $paket['siswa'];
    [$peserta1, $peserta2] = $paket['peserta'];
    $ruangAsal = $paket['ruang']->first();

    // Tandai siswa1 sebagai butuh perangkat setelah penempatan sudah ada.
    EventParticipant::query()
        ->where('event_id', $paket['event']->id)
        ->where('student_id', $siswa1->id)
        ->update(['butuh_perangkat' => true]);

    // Siapkan ruang lab ber-PC pada sesi yang sama.
    $lab = Room::factory()->create([
        'school_id' => $sekolah->id,
        'code' => 'LAB-01',
        'name' => 'Lab Komputer 1',
        'capacity' => 10,
        'device_count' => 10,
    ]);
    $labEvent = EventRoom::create([
        'school_id' => $sekolah->id,
        'event_id' => $paket['event']->id,
        'room_id' => $lab->id,
        'status' => 'aktif',
    ]);
    $sesiLab = ExamSessionRoom::create([
        'school_id' => $sekolah->id,
        'exam_session_id' => $paket['sesi']->id,
        'event_room_id' => $labEvent->id,
    ]);

    app(SchoolResolver::class)->forget();

    // Halaman detail ruang lab menampilkan siswa1 sebagai kandidat_pc.
    $this->actingAs($admin)
        ->get("/admin/ruang/{$lab->id}?sesi_ruang={$sesiLab->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/RuangDetail')
            ->has('kios.kandidat_pc', 1)
            ->where('kios.kandidat_pc.0.peserta_id', $peserta1->id));

    // Klik tombol "Tempatkan semua ke PC kosong".
    $this->actingAs($admin)
        ->post("/admin/ruang/{$lab->id}/kios/tempatkan", [
            'sesi_ruang_id' => $sesiLab->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('sukses');

    // Siswa1 pindah ke Lab PC 01, sedangkan siswa2 tetap di ruang asal.
    $peserta1->refresh();
    $peserta2->refresh();

    expect((int) $peserta1->exam_session_room_id)->toBe($sesiLab->id);
    expect((int) $peserta1->emergency_seat_number)->toBe(1);
    expect((int) $peserta2->exam_session_room_id)->toBe((int) $ruangAsal->id);
    expect($peserta2->emergency_seat_number)->toBeNull();

    // Setelah dipindahkan, slot PC 01 terisi dan kandidat_pc menjadi kosong.
    $this->actingAs($admin)
        ->get("/admin/ruang/{$lab->id}?sesi_ruang={$sesiLab->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/RuangDetail')
            ->where('kios.slot.0.peserta.peserta_id', $peserta1->id)
            ->has('kios.kandidat_pc', 0));
});
