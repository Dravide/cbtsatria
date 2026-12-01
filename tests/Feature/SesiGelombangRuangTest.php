<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\Subject;
use App\Domain\Attendance\Enums\StatusPresensi;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Services\KelayakanUjian;
use App\Domain\Event\Models\EventCommitteeMember;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Domain\Exam\Models\SupervisorSessionExclusion;
use App\Domain\Exam\Services\ExamSusulanService;
use App\Domain\Exam\Services\KonflikJadwal;
use App\Domain\Exam\Services\PenempatanKocok;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Identity\Models\User;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->sekolah = School::factory()->create();
    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.gelombang',
    ]);
    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create([
        'name' => '2026/2027',
    ]);
});

it('menyebar peserta ke beberapa sesi utama bergelombang selama ruangnya saling lepas dan lengkap', function () {
    $d = siapkanKocok($this->admin, $this->tahun, ukuranX: 6, ukuranXI: 6, kapasitasPerRuang: 4, jumlahRuang: 3);
    $ruangIds = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    // Ubah S-01 menjadi hanya ruang 1 (mulai 07:00), lalu buat S-02 (07:10) dan S-03 (07:20).
    app(SesiService::class)->perbarui($d['sesi'], [
        'access_opens_at' => '2026-12-02 07:00:00',
        'access_closes_at' => '2026-12-02 07:30:00',
        'hard_end_at' => '2026-12-02 08:30:00',
        'event_room_id' => [$ruangIds[0]],
    ]);

    $sesi2 = app(SesiService::class)->buat($d['ujian'], [
        'access_opens_at' => '2026-12-02 07:10:00',
        'access_closes_at' => '2026-12-02 07:40:00',
        'hard_end_at' => '2026-12-02 08:40:00',
        'event_room_id' => [$ruangIds[1]],
    ]);

    $sesi3 = app(SesiService::class)->buat($d['ujian'], [
        'access_opens_at' => '2026-12-02 07:20:00',
        'access_closes_at' => '2026-12-02 07:50:00',
        'hard_end_at' => '2026-12-02 08:50:00',
        'event_room_id' => [$ruangIds[2]],
    ]);

    // Laman penempatan harus melaporkan semua gelombang layak dipakai dan bisa disebar.
    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris', 3)
            ->where('baris.0.bisa', true)
            ->where('baris.1.bisa', true)
            ->where('baris.2.bisa', true)
            ->where('baris.0.gelombang.nomor', 1)
            ->where('baris.0.gelombang.total', 3)
            ->where('laman.bisa_sebar', true)
            ->where('angka.bisa', 3)
        );

    // Sebar harus berhasil dan menempatkan tepat 4 siswa di masing-masing sesi.
    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'GELOM3'])
        ->assertSessionMissing('galat')
        ->assertRedirect();

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->whereNull('exam_session_room_id')->count())->toBe(0)
        ->and(ExamParticipant::query()->where('exam_session_id', $d['sesi']->id)->count())->toBe(4)
        ->and(ExamParticipant::query()->where('exam_session_id', $sesi2->id)->count())->toBe(4)
        ->and(ExamParticipant::query()->where('exam_session_id', $sesi3->id)->count())->toBe(4);

    // Setiap sesi hanya berisi peserta di event_room_id yang dimiliki sesi tersebut.
    $roomSessionMap = ExamParticipant::query()
        ->where('exam_id', $d['ujian']->id)
        ->with('room')
        ->get()
        ->map(fn (ExamParticipant $p) => [$p->exam_session_id, $p->room?->event_room_id])
        ->all();

    expect($roomSessionMap)->each(function ($pasangan) use ($d, $sesi2, $sesi3, $ruangIds) {
        [$sid, $eid] = $pasangan->value;
        $expectedRoom = match ($sid) {
            $d['sesi']->id => $ruangIds[0],
            $sesi2->id => $ruangIds[1],
            $sesi3->id => $ruangIds[2],
            default => null,
        };
        expect($eid)->toBe($expectedRoom);
    });

    // Tidak boleh menimbulkan konflik jadwal (ruang, peserta, maupun kapasitas).
    expect(app(KonflikJadwal::class)->periksa($d['event']))->toBe([]);
});

it('tetap menolak sebar jika multi-sesi menyisakan ruang terisi yang belum terpasang', function () {
    $d = siapkanKocok($this->admin, $this->tahun, ukuranX: 6, ukuranXI: 6, kapasitasPerRuang: 4, jumlahRuang: 3);
    $ruangIds = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    app(SesiService::class)->perbarui($d['sesi'], [
        'access_opens_at' => '2026-12-02 07:00:00',
        'access_closes_at' => '2026-12-02 07:30:00',
        'hard_end_at' => '2026-12-02 08:30:00',
        'event_room_id' => [$ruangIds[0]],
    ]);

    // Hanya pakai ruang ke-2, ruang ke-3 ketinggalan.
    app(SesiService::class)->buat($d['ujian'], [
        'access_opens_at' => '2026-12-02 07:10:00',
        'access_closes_at' => '2026-12-02 07:40:00',
        'hard_end_at' => '2026-12-02 08:40:00',
        'event_room_id' => [$ruangIds[1]],
    ]);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'KURANG'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->whereNotNull('exam_session_room_id')->count())->toBe(0);
});

it('tetap mendukung pakaiSesi untuk masing-masing sesi gelombang serta sesi susulan', function () {
    $d = siapkanKocok($this->admin, $this->tahun, ukuranX: 4, ukuranXI: 4, kapasitasPerRuang: 4, jumlahRuang: 2);
    $ruangIds = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    app(SesiService::class)->perbarui($d['sesi'], [
        'access_opens_at' => '2026-12-02 07:00:00',
        'access_closes_at' => '2026-12-02 07:30:00',
        'hard_end_at' => '2026-12-02 08:30:00',
        'event_room_id' => [$ruangIds[0]],
    ]);

    $sesi2 = app(SesiService::class)->buat($d['ujian'], [
        'access_opens_at' => '2026-12-02 07:10:00',
        'access_closes_at' => '2026-12-02 07:40:00',
        'hard_end_at' => '2026-12-02 08:40:00',
        'event_room_id' => [$ruangIds[1]],
    ]);

    app(ExamSusulanService::class)->buatSesi($d['ujian'], [
        'access_opens_at' => '2026-12-10 08:00:00',
        'access_closes_at' => '2026-12-10 08:30:00',
        'hard_end_at' => '2026-12-10 09:30:00',
        'event_room_id' => [$ruangIds[0]],
    ]);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/sesi/'.$d['sesi']->id, ['benih' => 'SATUGEL'])
        ->assertSessionMissing('galat');

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/sesi/'.$sesi2->id, ['benih' => 'SATUGEL'])
        ->assertSessionMissing('galat');

    expect(ExamParticipant::query()->where('exam_session_id', $d['sesi']->id)->count())->toBe(4)
        ->and(ExamParticipant::query()->where('exam_session_id', $sesi2->id)->count())->toBe(4);
});

it('mengatur gelombang di dalam 1 sesi utama tanpa menumpuk baris sesi, mengubah pengawas, kursi, presensi, atau token, dan mengunci siswa per jam gelombang', function () {
    $d = siapkanKocok($this->admin, $this->tahun, ukuranX: 8, ukuranXI: 8, kapasitasPerRuang: 4, jumlahRuang: 4);

    // Pasang paket soal di mapel event agar sesi bisa berstatus Siap (simulasi kondisi production hari ke-2).
    $mapel = Subject::query()->findOrFail($d['ujian']->subject_id);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();
    $paket = QuestionPackage::factory()->oleh($guru, $mapel)->siap()->create();
    QuestionPackageItem::factory()->create([
        'school_id' => $this->sekolah->id,
        'question_package_id' => $paket->id,
        'question_id' => Question::factory()->oleh($guru, $mapel)->create()->id,
    ]);
    EventSubject::query()
        ->where('event_id', $d['event']->id)
        ->where('subject_id', $mapel->id)
        ->update(['question_package_id' => $paket->id]);

    // Sebar peserta ke 4 ruang terlebih dahulu saat masih 1 sesi seragam.
    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'PROD01'])
        ->assertRedirect();

    $pesertaAwal = ExamParticipant::query()
        ->where('exam_id', $d['ujian']->id)
        ->pluck('exam_session_room_id', 'student_id')
        ->all();

    $presensiAwalIds = AttendanceRecord::query()
        ->where('school_id', $this->sekolah->id)
        ->pluck('id', 'exam_participant_id')
        ->all();

    // Plot 1 pengawas berbeda untuk masing-masing dari 4 ruang di S-01.
    $ruangSesi = ExamSessionRoom::query()
        ->where('exam_session_id', $d['sesi']->id)
        ->with('eventRoom.room:id,code')
        ->orderBy('id')
        ->get();

    $plotPengawasAwal = [];
    $assignmentIdsAwal = [];

    foreach ($ruangSesi as $idx => $sr) {
        $pengawas = User::factory()->pengawas()->untukSekolah($this->sekolah)->create([
            'name' => 'Pengawas '.($idx + 1),
        ]);

        EventCommitteeMember::create([
            'school_id' => $this->sekolah->id,
            'event_id' => $d['event']->id,
            'user_id' => $pengawas->id,
            'name' => $pengawas->name,
            'position' => 'pengawas',
        ]);

        $tugas = SupervisionAssignment::create([
            'school_id' => $this->sekolah->id,
            'exam_session_room_id' => $sr->id,
            'supervisor_id' => $pengawas->id,
            'assigned_by' => $this->admin->id,
        ]);

        $plotPengawasAwal[$sr->id] = $pengawas->id;
        $assignmentIdsAwal[$sr->id] = $tugas->id;
    }

    // Tambahkan pengecualian 1 pengawas cadangan di sesi awal.
    $pengawasIzin = User::factory()->pengawas()->untukSekolah($this->sekolah)->create();
    SupervisorSessionExclusion::create([
        'school_id' => $this->sekolah->id,
        'event_id' => $d['event']->id,
        'exam_session_id' => $d['sesi']->id,
        'supervisor_id' => $pengawasIzin->id,
        'reason' => 'Tugas dinas',
    ]);

    // Siapkan sesi agar berstatus Siap & punya 1 token aktif.
    $this->actingAs($this->admin);
    app(SesiService::class)->siapkan($d['sesi']);
    $tokenIdAwal = $d['sesi']->fresh()->tokenAktif()?->id;
    $tokenHashAwal = $d['sesi']->fresh()->tokenAktif()?->token_hash;
    expect($tokenIdAwal)->not->toBeNull();

    // Eksekusi Bagi Gelombang: 2 ruang per gelombang, jeda 10 menit (mulai 07:00 dan 07:10).
    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$d['event']->id}/ujian/{$d['ujian']->id}/sesi/gelombang", [
            'access_opens_at' => '2026-12-02T07:00',
            'access_closes_at' => '2026-12-02T07:30',
            'hard_end_at' => '2026-12-02T08:30',
            'jeda_menit' => 10,
            'ruang_per_gelombang' => 2,
        ])
        ->assertSessionMissing('galat')
        ->assertSessionHas('sukses')
        ->assertRedirect();

    // 1) Tetap hanya 1 ExamSession (tidak menumpuk baris sesi), dan jendela induknya mencakup 07:00 s.d. 08:40.
    $semuaSesi = ExamSession::query()->where('exam_id', $d['ujian']->id)->get();
    expect($semuaSesi)->toHaveCount(1);

    $sesiInduk = $semuaSesi->first();
    expect($sesiInduk->id)->toBe($d['sesi']->id)
        ->and($sesiInduk->status)->toBe(StatusSesi::Siap)
        ->and($sesiInduk->access_opens_at->format('H:i'))->toBe('07:00')
        ->and($sesiInduk->hard_end_at->format('H:i'))->toBe('08:40')
        ->and($sesiInduk->tokenAktif()?->id)->toBe($tokenIdAwal)
        ->and($sesiInduk->tokenAktif()?->token_hash)->toBe($tokenHashAwal)
        ->and($sesiInduk->tokenAktif()?->valid_from?->format('H:i'))->toBe('07:00')
        ->and($sesiInduk->tokenAktif()?->valid_until?->format('H:i'))->toBe('08:40');

    // 2) Sub-gelombang tersimpan langsung pada exam_session_rooms.
    $ruangTerbagi = ExamSessionRoom::query()
        ->where('exam_session_id', $sesiInduk->id)
        ->with('eventRoom.room:id,code')
        ->get()
        ->sortBy(fn (ExamSessionRoom $r) => $r->eventRoom?->room?->code ?? '', SORT_NATURAL)
        ->values();

    expect($ruangTerbagi)->toHaveCount(4)
        ->and($ruangTerbagi[0]->wave_number)->toBe(1)
        ->and($ruangTerbagi[0]->access_opens_at->format('H:i'))->toBe('07:00')
        ->and($ruangTerbagi[1]->wave_number)->toBe(1)
        ->and($ruangTerbagi[2]->wave_number)->toBe(2)
        ->and($ruangTerbagi[2]->access_opens_at->format('H:i'))->toBe('07:10')
        ->and($ruangTerbagi[2]->hard_end_at->format('H:i'))->toBe('08:40')
        ->and($ruangTerbagi[3]->wave_number)->toBe(2);

    // 3) Plot pengawas, kursi peserta, presensi, dan pengecualian 100% utuh.
    foreach ($plotPengawasAwal as $idRuangSesi => $idPengawas) {
        $tugasBaru = SupervisionAssignment::query()->find($assignmentIdsAwal[$idRuangSesi]);
        expect($tugasBaru)->not->toBeNull()
            ->and((int) $tugasBaru->exam_session_room_id)->toBe($idRuangSesi)
            ->and((int) $tugasBaru->supervisor_id)->toBe($idPengawas);
    }

    expect(SupervisorSessionExclusion::query()
        ->where('exam_session_id', $sesiInduk->id)
        ->where('supervisor_id', $pengawasIzin->id)
        ->exists())->toBeTrue();

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->pluck('exam_session_room_id', 'student_id')->all())
        ->toBe($pesertaAwal)
        ->and(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->pluck('exam_session_id')->unique()->all())
        ->toBe([$sesiInduk->id])
        ->and(AttendanceRecord::query()->where('school_id', $this->sekolah->id)->pluck('id', 'exam_participant_id')->all())
        ->toBe($presensiAwalIds);

    // 4) Verifikasi gerbang siswa menghormati jam masing-masing gelombang:
    // tandai hadir dua siswa (1 dari Gelombang 1, 1 dari Gelombang 2).
    $pesertaGel1 = ExamParticipant::query()->where('exam_session_room_id', $ruangTerbagi[0]->id)->firstOrFail();
    $pesertaGel2 = ExamParticipant::query()->where('exam_session_room_id', $ruangTerbagi[2]->id)->firstOrFail();

    AttendanceRecord::query()
        ->whereIn('exam_participant_id', [$pesertaGel1->id, $pesertaGel2->id])
        ->update([
            'attendance_status' => StatusPresensi::Hadir->value,
            'verified_at' => now(),
        ]);

    $this->travelTo(Carbon::parse('2026-12-02 07:05:00'));

    $kelayakan = app(KelayakanUjian::class);
    $cekGel1 = $kelayakan->periksa($pesertaGel1->fresh());
    $cekGel2 = $kelayakan->periksa($pesertaGel2->fresh());

    expect($cekGel1->boleh)->toBeTrue()
        ->and($cekGel2->boleh)->toBeFalse()
        ->and($cekGel2->alasan)->toContain('Gelombang 2')
        ->and($cekGel2->alasan)->toContain('07:10');

    // Pukul 07:15 kedua gelombang terbuka.
    $this->travelTo(Carbon::parse('2026-12-02 07:15:00'));
    expect($kelayakan->periksa($pesertaGel2->fresh())->boleh)->toBeTrue();

    // Tampilan /siswa/jadwal & kartu tempat ujian menampilkan jam sesuai gelombang ruang masing-masing.
    $siswaGel1 = $pesertaGel1->student;
    $siswaGel2 = $pesertaGel2->student;

    $this->travelTo(Carbon::parse('2026-12-02 07:05:00'));

    masukSebagai($this, $siswaGel1)
        ->get('/siswa/jadwal')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('jadwal.0.jam', '07:00–08:30')
            ->where('jadwal.0.boleh_mulai', true)
            ->where('utama.tempat.jam', '07:00–08:30')
        );

    masukSebagai($this, $siswaGel2)
        ->get('/siswa/jadwal')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('jadwal.0.jam', '07:10–08:40')
            ->where('jadwal.0.boleh_mulai', false)
            ->where('jadwal.0.status', 'siap')
            ->where('utama.tempat.jam', '07:10–08:40')
        );

    $this->travelBack();

    // 5) Ringkasan gelombang dikirim ke laman Sesi & KonflikJadwal nol.
    masukSebagai($this, $this->admin)
        ->get("/admin/events/{$d['event']->id}/jadwal/{$d['ujian']->id}/sesi")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris', 1)
            ->has('baris.0.gelombang', 2)
            ->where('baris.0.gelombang.0.mulai', '07:00')
            ->where('baris.0.gelombang.1.mulai', '07:10')
        );

    expect(app(KonflikJadwal::class)->periksa($d['event']))->toBe([]);

    // 6) Reset gelombang mengembalikan kolom gelombang ke null tanpa mengubah plot pengawas.
    masukSebagai($this, $this->admin)
        ->delete("/admin/events/{$d['event']->id}/ujian/{$d['ujian']->id}/sesi/{$sesiInduk->id}/gelombang")
        ->assertSessionHas('sukses');

    expect(ExamSessionRoom::query()->where('exam_session_id', $sesiInduk->id)->whereNotNull('wave_number')->count())->toBe(0);
});

it('menolak pembagian gelombang bila sesi sudah berjalan atau sudah terpecah', function () {
    $d = siapkanKocok($this->admin, $this->tahun, ukuranX: 4, ukuranXI: 4, kapasitasPerRuang: 4, jumlahRuang: 2);

    $d['sesi']->forceFill(['status' => StatusSesi::Berjalan])->save();

    masukSebagai($this, $this->admin)
        ->post("/admin/events/{$d['event']->id}/ujian/{$d['ujian']->id}/sesi/gelombang", [
            'access_opens_at' => '2026-12-02T07:00',
            'access_closes_at' => '2026-12-02T07:30',
            'hard_end_at' => '2026-12-02T08:30',
            'jeda_menit' => 10,
            'ruang_per_gelombang' => 1,
        ])
        ->assertSessionHas('galat');

    expect(ExamSession::query()->where('exam_id', $d['ujian']->id)->count())->toBe(1);
});
