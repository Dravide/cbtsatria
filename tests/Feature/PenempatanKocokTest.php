<?php

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Event\Services\EventParticipantService;
use App\Domain\Exam\Models\ExamEventShuffle;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Services\ExamSusulanService;
use App\Domain\Exam\Services\PenempatanKocok;
use App\Domain\Exam\Services\SesiService;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use Inertia\Testing\AssertableInertia;

/**
 * Penempatan peserta ke ruang dengan kocokan berbenih untuk seluruh event.
 * Fixture memakai dua kelas berukuran berbeda (3 dan 5) lebih kecil dari kapasitas ruang agar rotasi campuran benar-benar teruji.
 */
beforeEach(function () {
    $this->sekolah = School::factory()->create();

    $this->admin = User::factory()->admin()->untukSekolah($this->sekolah)->create([
        'username' => 'admin.kocok',
    ]);

    $this->tahun = AcademicYear::factory()->untukSekolah($this->sekolah)->aktif()->create([
        'name' => '2026/2027',
    ]);
});

it('menghasilkan kursi yang sama dari benih yang sama', function () {
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    $satu = $kocok->susun($d['event'], 'BENIH1')['antrean']->pluck('id')->all();
    $dua = $kocok->susun($d['event'], 'BENIH1')['antrean']->pluck('id')->all();

    expect($satu)->toBe($dua)
        ->and($satu)->toHaveCount(8);
});

it('menghasilkan susunan berbeda dari benih yang berbeda', function () {
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    $satu = $kocok->susun($d['event'], 'BENIH1')['antrean']->pluck('id')->all();
    $dua = $kocok->susun($d['event'], 'BENIH2')['antrean']->pluck('id')->all();

    expect($satu)->not->toBe($dua);
});

it('mengembalikan generator acak global setelah mengocok', function () {
    // Jika mt_srand() tidak dipulihkan setelah kocokan, dua tarikan acak sesudahnya akan identik.
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    $kocok->susun($d['event'], 'BENIH1');
    $sesudahPertama = tarikanAcak(5);

    $kocok->susun($d['event'], 'BENIH1');
    $sesudahKedua = tarikanAcak(5);

    // Pulihkan generator acak agar test berikutnya tidak mewarisi urutan ini.
    mt_srand();

    expect($sesudahPertama)->not->toBe($sesudahKedua);
});

it('merotasi peserta antar kelas sehingga tidak ada ruang seisi satu kelas', function () {
    // Uji sepuluh benih berbeda untuk memastikan rotasi kelas selalu mencampur ruang, bukan kebetulan.
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    $benih = ['AAAAAA', 'BBBBBB', 'CCCCCC', 'DDDDDD', 'EEEEEE', 'FFFFFF', 'GGGGGG', 'HHHHHH', 'JJJJJJ', 'KKKKKK'];

    foreach ($benih as $b) {
        $susunan = $kocok->susun($d['event'], $b);

        expect($susunan['seisi_satu_kelas'])
            ->toBe([], "benih {$b} menghasilkan ruang seisi satu kelas");

        // Pastikan kedua ruang terisi agar pemeriksaan campuran tidak kosong.
        expect(collect($susunan['per_ruang'])->filter(fn (array $a) => $a !== [])->count())
            ->toBe(2, "benih {$b} tidak membagi peserta ke dua ruang");
    }
});

it('memakai setiap peserta tepat sekali', function () {
    // Peta mencakup seluruh peserta event, bukan hanya peserta satu ujian.
    $d = siapkanKocok($this->admin, $this->tahun);

    $susunan = app(PenempatanKocok::class)->susun($d['event'], 'SEKALI1');

    $id = $susunan['antrean']->pluck('id')->all();

    expect($id)->toHaveCount(8)
        ->and(array_unique($id))->toHaveCount(8)
        ->and($id)->toEqualCanonicalizing(
            $d['event']->participants()->pluck('id')->all(),
        );
});

it('melaporkan ruang seisi satu kelas lewat kode ruangnya, bukan true', function () {
    // Nilai ini ditampilkan langsung di UI sebagai kode ruang, bukan boolean.
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);
    $ruangan = $kocok->ruanganEvent($d['event']);
    $pertama = $ruangan->first();

    $satuKelas = $d['event']->participants()
        ->where('class_id', $d['kelas']['X-1'])
        ->get();

    expect($kocok->seisiSatuKelas([$pertama->id => $satuKelas->all()], $ruangan))
        ->toBe([$pertama->id => $pertama->room->code])
        // Ruang berisi satu orang tidak dihitung sebagai seisi satu kelas.
        ->and($kocok->seisiSatuKelas([$pertama->id => [$satuKelas->first()]], $ruangan))
        ->toBe([]);
});

it('menyebar persis seperti yang ditampilkan pratinjau', function () {
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'COCOK1'])
        ->assertRedirect();

    $susunan = $kocok->susun($d['event'], 'COCOK1');

    expect(petaTersimpan($d['ujian']))
        ->toBe(petaKocokanSesi($kocok, $d['event'], $d['sesi'], $susunan['per_ruang']));

    $jejak = ExamEventShuffle::query()->where('event_id', $d['event']->id)->first();

    expect($jejak)->not->toBeNull()
        ->and($jejak->seed)->toBe('COCOK1')
        ->and($jejak->peserta)->toBe(8)
        ->and($jejak->shuffled_by)->toBe($this->admin->id);
});

it('menarik peserta lebih dulu, sehingga sebar tidak menulis nol kursi', function () {
    // Hapus baris exam_participants yang dibuat siapkanKocok() agar menyerupai event baru.
    // sebarEvent() harus menarik peserta dulu, bukan menulis nol kursi secara diam-diam.
    $d = siapkanKocok($this->admin, $this->tahun);

    ExamParticipant::query()->where('exam_id', $d['ujian']->id)->delete();

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->count())->toBe(0);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'TARIK1'])
        ->assertRedirect();

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)->count())->toBe(8)
        ->and(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
            ->whereNull('exam_session_room_id')->count())->toBe(0);

    // JadwalSiswaController membaca exam_participants.student_id.
    $siswa = ExamParticipant::query()->where('exam_id', $d['ujian']->id)->first()->student_id;

    expect(ExamParticipant::query()
        ->where('student_id', $siswa)
        ->where('exam_id', $d['ujian']->id)
        ->whereNotNull('exam_session_id')
        ->exists())->toBeTrue();
});

it('memberi satu ruang yang sama pada setiap sesi', function () {
    // Bandingkan kode ruang (bukan ID exam_session_room) karena tiap ujian punya baris ruang-sesi sendiri.
    // Memakai dua ujian satu-sesi karena sebarEvent() menolak ujian dengan lebih dari satu sesi.
    $d = siapkanKocok($this->admin, $this->tahun);

    [$ujianKedua, $sesiKedua] = ujianTambahan($this->admin, $d['event'], 'Kedua');

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'SATU11'])
        ->assertRedirect();

    $kodeRuang = fn (?int $idRuangSesi): string => ExamSessionRoom::query()
        ->find($idRuangSesi)?->eventRoom?->room?->code ?? '?';

    $ruangSiswa = function (int $idUjian) use ($kodeRuang): array {
        return ExamParticipant::query()
            ->where('exam_id', $idUjian)
            ->whereNotNull('exam_session_room_id')
            ->get()
            ->mapWithKeys(fn (ExamParticipant $p) => [$p->student_id => $kodeRuang($p->exam_session_room_id)])
            ->all();
    };

    $pertama = $ruangSiswa($d['ujian']->id);
    $kedua = $ruangSiswa($ujianKedua->id);

    expect($pertama)->toHaveCount(8)
        ->and($kedua)->toHaveCount(8)
        ->and($kedua)->toBe($pertama);

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->pluck('exam_session_id')->unique()->all())->toBe([$d['sesi']->id])
        ->and(ExamParticipant::query()->where('exam_id', $ujianKedua->id)
            ->pluck('exam_session_id')->unique()->all())->toBe([$sesiKedua->id]);
});

it('menolak ujian yang punya lebih dari satu sesi', function () {
    // Satu baris exam_participants hanya menunjuk satu sesi, jadi peta event menolak ujian bersesi ganda.
    $d = siapkanKocok($this->admin, $this->tahun);

    app(SesiService::class)->buat($d['ujian'], [
        'session_number' => 2,
        'access_opens_at' => '2026-12-02 07:30:00',
        'access_closes_at' => '2026-12-02 09:00:00',
        'hard_end_at' => '2026-12-02 09:30:00',
        'event_room_id' => $d['event']->rooms()->pluck('id')->all(),
    ]);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'DUASES'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8)
        ->and(ExamEventShuffle::query()->where('event_id', $d['event']->id)->count())->toBe(0);
});

it('mengunci kocokan sehingga menyebar ulang tidak memindahkan seorang pun', function () {
    // Sebar ulang dengan benih sama atau null (jatuh ke benih tersimpan) tidak boleh mengubah kursi.
    $d = siapkanKocok($this->admin, $this->tahun);
    $url = jalurPenempatan($d['event']);

    masukSebagai($this, $this->admin)->post($url, ['benih' => 'TETAP1']);

    $sebelum = petaTersimpan($d['ujian']);

    masukSebagai($this, $this->admin)->post($url, ['benih' => 'TETAP1']);

    expect(petaTersimpan($d['ujian']))->toBe($sebelum);

    masukSebagai($this, $this->admin)->post($url, []);

    expect(petaTersimpan($d['ujian']))->toBe($sebelum);
});

it('mengganti benih saat dikocok ulang, dan tetap satu baris per event', function () {
    // Kocok ulang mengganti baris yang ada agar tetap satu baris per event.
    // Tidak menuntut perpindahan posisi karena benih acak baru bisa kebetulan menghasilkan urutan sama.
    $d = siapkanKocok($this->admin, $this->tahun);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'AWAL11']);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/kocok-ulang')
        ->assertRedirect();

    $jejak = ExamEventShuffle::query()->where('event_id', $d['event']->id)->get();

    expect($jejak)->toHaveCount(1)
        ->and($jejak->first()->seed)->not->toBe('AWAL11');

    $kocok = app(PenempatanKocok::class);
    $susunan = $kocok->susun($d['event'], $jejak->first()->seed);

    expect(petaTersimpan($d['ujian']))
        ->toBe(petaKocokanSesi($kocok, $d['event'], $d['sesi'], $susunan['per_ruang']));
});

it('menghitung terisi dari peta EVENT, bukan dari peta sesi', function () {
    // Ujian hanya menargetkan satu kelas (3 siswa) dari total 8 peserta event agar selisih peta sesi vs peta event terlihat.
    $d = siapkanKocok($this->admin, $this->tahun);

    ujianSatuKelas($this->admin, $d['event'], $d['kelas']['X-1'], 'Sempit');

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('pratinjau.ruang', 2)
            ->where('pratinjau.ruang', fn ($ruang) => collect($ruang)->sum('terisi') === 8
                && collect($ruang)->sum('terisi_event') === 8
                && collect($ruang)->sum(fn (array $r) => count($r['peserta'])) === 8
            )
        );
});

it('menyebut angka ruang yang sama dengan laman denah', function () {
    // Ujian satu kelas dipakai karena di situlah angka peta sesi (3) berbeda dari peta event (8).
    $d = siapkanKocok($this->admin, $this->tahun);

    $sesiSempit = ujianSatuKelas($this->admin, $d['event'], $d['kelas']['X-1'], 'Sempit');

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'SEMPIT'])
        ->assertRedirect();

    $props = masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->viewData('page')['props'];

    $propsDenah = masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']).'/denah')
        ->viewData('page')['props'];

    $dariDenah = collect($propsDenah['daftar_ruang'])->keyBy('id');

    foreach ($props['pratinjau']['ruang'] as $r) {
        expect($r['terisi'])->toBe($dariDenah[$r['id']]['terisi']);
    }

    // Baris exam_participants untuk ujian sempit tetap hanya 3 siswa meski ruang dihuni 8 peserta event.
    expect(ExamParticipant::query()
        ->where('exam_id', $sesiSempit->exam_id)
        ->whereNotNull('exam_session_room_id')
        ->count())->toBe(3);
});

it('mengirim pratinjau berisi nama dan kelas setiap peserta', function () {
    $d = siapkanKocok($this->admin, $this->tahun);

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Penempatan')
            ->has('baris', 1)
            ->where('baris.0.peserta', 8)
            ->where('baris.0.ruang', 2)
            ->where('baris.0.bisa', true)
            ->where('baris.0.sebab', null)
            ->where('laman.terkunci', false)
            ->where('laman.peserta', 8)
            ->where('laman.kapasitas', 8)
            ->where('laman.kurang', 0)
            ->where('laman.ruang', 2)
            ->where('laman.seisi_satu_kelas', 0)
            ->where('laman.bisa_sebar', true)
            ->has('pratinjau.ruang', 2)
            ->has('pratinjau.ruang.0.peserta', 4)
            ->has('pratinjau.ruang.0.peserta.0.nama')
            ->has('pratinjau.ruang.0.peserta.0.kelas')
            ->where('pratinjau.ruang.0.dipakai_sesi', true)
            ->where('pratinjau.benih', fn ($b) => is_string($b) && strlen($b) === 6)
            ->where('angka.peserta_event', 8)
            ->where('angka.sesi', 1)
            ->where('angka.bisa', 1)
        );
});

it('mengirim satu peta ruang yang sama, sesi mana pun yang diminta', function () {
    // Parameter ?sesi= tidak boleh mengubah peta ruang karena satu peta berlaku untuk seluruh event.
    $d = siapkanKocok($this->admin, $this->tahun);

    [$ujianKedua, $sesiKedua] = ujianTambahan($this->admin, $d['event'], 'Kedua');

    // Sebar dulu dengan benih tetap agar kedua permintaan tidak menghasilkan benih acak berbeda.
    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'PETA11'])
        ->assertRedirect();

    $tanpaSesi = masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Event/Penempatan')
            ->has('baris', 2)
            ->where('pratinjau.sesi_id', null)
            ->where('pratinjau.label', 'seluruh event')
            ->where('pratinjau.benih', 'PETA11')
            ->has('pratinjau.ruang', 2)
        )
        ->viewData('page')['props'];

    $denganSesi = masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event'])."?sesi={$sesiKedua->id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($denganSesi['pratinjau']['ruang'])->toBe($tanpaSesi['pratinjau']['ruang'])
        ->and($denganSesi['pratinjau']['sesi_id'])->toBeNull();

    expect($ujianKedua->id)->not->toBe($d['ujian']->id);
});

it('menandai event yang sudah dikocok sebagai terkunci', function () {
    $d = siapkanKocok($this->admin, $this->tahun);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'KUNCI1']);

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('laman.terkunci', true)
            ->where('laman.benih', 'KUNCI1')
            ->where('laman.dikocok_oleh', $this->admin->name)
            ->where('laman.dikocok_pada', fn ($p) => is_string($p) && $p !== '')
        );
});

it('melaporkan ujian yang sesinya tidak memakai seluruh ruang event, tanpa menggagalkan ujian lain', function () {
    // Sesi yang ruangnya kurang harus melaporkan ruang yang belum dipakai, jumlah peserta terdampak, dan saran perbaikan.
    $d = siapkanKocok($this->admin, $this->tahun);
    $ruangEvent = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    [, $sesiSempit] = ujianTambahan($this->admin, $d['event'], 'Kedua', [$ruangEvent[0]]);

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris', 2)
            ->where('baris.0.bisa', true)
            ->where('baris.1.bisa', false)
            ->where('baris.1.sebab', fn ($s) => is_string($s)
                && str_contains($s, 'belum memakai ruang')
                && str_contains($s, 'Jadwal & sesi')
                && str_contains($s, 'peserta tanpa kursi'))
            ->where('laman.bisa_sebar', false)
            ->where('angka.bisa', 1)
        );

    expect($sesiSempit->id)->not->toBe($d['sesi']->id);
});

it('tidak menawarkan sesi susulan di tabel penempatan, dan tidak memblokir Sebar', function () {
    // Sesi susulan memakai sebagian ruang event dan dikecualikan agar tidak memblokir tombol Sebar.
    $d = siapkanKocok($this->admin, $this->tahun);

    $susulan = app(ExamSusulanService::class)->buatSesi(
        $d['ujian'],
        [
            'access_opens_at' => '2026-12-16 09:00:00',
            'access_closes_at' => '2026-12-16 10:30:00',
            'hard_end_at' => '2026-12-16 11:00:00',
            'event_room_id' => [$d['event']->rooms()->orderBy('id')->value('id')],
        ],
    );

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris', 1)
            ->where('baris.0.sesi_id', $d['sesi']->id)
            ->where('baris.0.bisa', true)
            ->where('laman.bisa_sebar', true)
        );

    expect(ExamSession::query()->find($susulan->id))->not->toBeNull();
});

it('menolak menyebar bila satu sesi tidak memakai seluruh ruang event', function () {
    // Penolakan bersifat menyeluruh, termasuk untuk sesi yang sehat, agar tidak ada peserta tanpa ruang.
    $d = siapkanKocok($this->admin, $this->tahun);
    $ruangEvent = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    [$ujianKedua] = ujianTambahan($this->admin, $d['event'], 'Kedua', [$ruangEvent[0]]);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'SATU22'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8)
        ->and(ExamParticipant::query()->where('exam_id', $ujianKedua->id)
            ->whereNull('exam_session_room_id')->count())->toBe(8)
        ->and(ExamEventShuffle::query()->where('event_id', $d['event']->id)->count())->toBe(0);
});

it('menerapkan peta event ke satu sesi, persis seperti pratinjau', function () {
    $d = siapkanKocok($this->admin, $this->tahun);
    $kocok = app(PenempatanKocok::class);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/sesi/'.$d['sesi']->id, ['benih' => 'PAKAI1'])
        ->assertRedirect();

    $susunan = $kocok->susun($d['event'], 'PAKAI1');

    expect(petaTersimpan($d['ujian']))
        ->toBe(petaKocokanSesi($kocok, $d['event'], $d['sesi'], $susunan['per_ruang']));

    // Penerapan per sesi tidak menulis ExamEventShuffle agar peta ruang event belum terkunci.
    expect(ExamEventShuffle::query()->where('event_id', $d['event']->id)->count())->toBe(0);
});

it('menolak menerapkan peta ke sesi yang belum memakai seluruh ruang event', function () {
    // Sesi yang belum memakai seluruh ruang event ditolak agar tidak ada peserta tersimpan tanpa ruang.
    $d = siapkanKocok($this->admin, $this->tahun);
    $ruangEvent = $d['event']->rooms()->orderBy('id')->pluck('id')->all();

    [$ujianKedua, $sesiKedua] = ujianTambahan($this->admin, $d['event'], 'Kedua', [$ruangEvent[0]]);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/sesi/'.$sesiKedua->id, ['benih' => 'PAKAI2'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $ujianKedua->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8)
        ->and(ExamEventShuffle::query()->where('event_id', $d['event']->id)->count())->toBe(0);
});

it('membalas 404 untuk sesi milik event sekolah lain', function () {
    // Binding {sesi} lintas event dicegah dengan 404 agar keberadaan sesi lain tidak bocor.
    $d = siapkanKocok($this->admin, $this->tahun);

    $sekolahLain = School::factory()->create();
    $adminLain = User::factory()->admin()->untukSekolah($sekolahLain)->create();
    $tahunLain = AcademicYear::factory()->untukSekolah($sekolahLain)->aktif()->create();
    $lain = siapkanKocok($adminLain, $tahunLain);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']).'/sesi/'.$lain['sesi']->id, ['benih' => 'SALAH3'])
        ->assertNotFound();
});

it('menolak sesi yang kapasitasnya lebih sempit daripada ruang eventnya', function () {
    // Jika capacity_override sesi lebih sempit dari ruang event, sesi tersebut ditandai tidak layak.
    $d = siapkanKocok($this->admin, $this->tahun);

    $d['ruang']->first()
        ->forceFill(['capacity_override' => 1])
        ->save();

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('baris.0.bisa', false)
            ->where('baris.0.sebab', fn ($s) => is_string($s) && str_contains($s, 'kursi'))
            ->where('laman.bisa_sebar', false)
        );

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'SEMPIT'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8);
});

it('menolak menyebar ketika kursinya kurang tanpa menulis satu baris pun', function () {
    $d = siapkanKocok($this->admin, $this->tahun, kapasitasPerRuang: 2);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'KURANG'])
        ->assertSessionHas('galat');

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8)
        ->and(ExamEventShuffle::query()->where('event_id', $d['event']->id)->count())->toBe(0);
});

it('menolak menyebar pada event yang belum punya ruang', function () {
    $d = siapkanKocok($this->admin, $this->tahun, jumlahRuang: 0);

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($d['event']), ['benih' => 'KOSONG'])
        ->assertSessionHas('galat');

    // Laman penempatan harus tetap terbuka dengan pesan, bukan 500.
    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($d['event']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('baris', 1)
            ->where('baris.0.ruang', 0)
            ->where('baris.0.bisa', false)
            ->where('laman.pesan', fn ($p) => is_string($p) && str_contains($p, 'belum punya ruang'))
            ->where('laman.bisa_sebar', false)
        );

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8);
});

it('membalas 404 untuk event milik sekolah lain', function () {
    // Mengembalikan 404 (bukan 403) agar keberadaan event sekolah lain tidak bocor.
    $sekolahLain = School::factory()->create();
    $adminLain = User::factory()->admin()->untukSekolah($sekolahLain)->create();
    $tahunLain = AcademicYear::factory()->untukSekolah($sekolahLain)->aktif()->create();
    $lain = siapkanKocok($adminLain, $tahunLain);

    masukSebagai($this, $this->admin)
        ->get(jalurPenempatan($lain['event']))
        ->assertNotFound();

    masukSebagai($this, $this->admin)
        ->post(jalurPenempatan($lain['event']), ['benih' => 'SALAH2'])
        ->assertNotFound();
});

it('menolak Guru menyebar peserta maupun membuka penempatan', function () {
    // Guru di sekolah yang sama ditolak oleh policy (403), bukan scope tenant.
    $d = siapkanKocok($this->admin, $this->tahun);
    $guru = User::factory()->guru()->untukSekolah($this->sekolah)->create();

    masukSebagai($this, $guru)
        ->post(jalurPenempatan($d['event']), ['benih' => 'GURU01'])
        ->assertForbidden();

    masukSebagai($this, $guru)
        ->get(jalurPenempatan($d['event']))
        ->assertForbidden();

    expect(ExamParticipant::query()->where('exam_id', $d['ujian']->id)
        ->whereNull('exam_session_room_id')->count())->toBe(8);
});

it('tidak mengacak ulang peserta yang sudah dikunci ketika ada satu siswa baru ditambahkan', function () {
    $d = siapkanKocok($this->admin, $this->tahun, kapasitasPerRuang: 5);
    $url = jalurPenempatan($d['event']);

    masukSebagai($this, $this->admin)->post($url, ['benih' => 'KUNCI1']);
    masukSebagai($this, $this->admin)->post("{$url}/kunci")->assertRedirect();

    $petaAwal = petaTersimpan($d['ujian']);
    expect($petaAwal)->toHaveCount(8);

    // Tambah 1 siswa baru setelah penempatan dikunci.
    $kelas = SchoolClass::query()
        ->whereIn('id', $d['event']->classes()->pluck('class_id'))
        ->firstOrFail();
    $siswaBaru = User::factory()->siswa()->untukSekolah($this->sekolah)->create(['name' => 'Siswa Baru']);
    app(EventParticipantService::class)->tambahManual($d['event'], $siswaBaru->id, $kelas->id);

    // Pratinjau halaman penempatan tidak menggeser peserta lama.
    $kocok = app(PenempatanKocok::class);
    $tersimpan = $kocok->benihTersimpan($d['event']);
    $susunan = $kocok->susun($d['event'], $tersimpan->seed, $tersimpan->mode);

    expect($susunan['peserta'])->toBe(9)
        ->and($susunan['kurang'])->toBe(0);

    // Pakai penempatan ke sesi hanya menambahkan siswa baru tanpa memindahkan 8 siswa lama.
    masukSebagai($this, $this->admin)
        ->post("{$url}/sesi/{$d['sesi']->id}", ['benih' => $tersimpan->seed])
        ->assertRedirect();

    $petaSesudah = petaTersimpan($d['ujian']);
    expect($petaSesudah)->toHaveCount(9);

    foreach ($petaAwal as $studentId => $ruangAwal) {
        expect($petaSesudah[$studentId])->toBe($ruangAwal);
    }

    // Pastikan tidak ada ruang yang melebihi kapasitasnya (kapasitas tiap ruang = 5).
    $muatan = array_count_values($petaSesudah);
    foreach ($muatan as $jumlah) {
        expect($jumlah)->toBeLessThanOrEqual(5);
    }
});

it('memulihkan peta terkunci dari peserta tersimpan bila peta_json belum ada', function () {
    $d = siapkanKocok($this->admin, $this->tahun, kapasitasPerRuang: 5);
    $url = jalurPenempatan($d['event']);

    masukSebagai($this, $this->admin)->post($url, ['benih' => 'LEGCY1']);
    masukSebagai($this, $this->admin)->post("{$url}/kunci")->assertRedirect();

    // Simulasikan data lama sebelum kolom peta_json ada.
    ExamEventShuffle::query()->where('event_id', $d['event']->id)->update(['peta_json' => null]);

    $petaAwal = petaTersimpan($d['ujian']);

    $kelas = SchoolClass::query()
        ->whereIn('id', $d['event']->classes()->pluck('class_id'))
        ->firstOrFail();
    $siswaBaru = User::factory()->siswa()->untukSekolah($this->sekolah)->create(['name' => 'Susulan Baru']);
    app(EventParticipantService::class)->tambahManual($d['event'], $siswaBaru->id, $kelas->id);

    masukSebagai($this, $this->admin)
        ->post("{$url}/sesi/{$d['sesi']->id}", ['benih' => 'LEGCY1'])
        ->assertRedirect();

    $petaSesudah = petaTersimpan($d['ujian']);
    expect($petaSesudah)->toHaveCount(9);

    foreach ($petaAwal as $studentId => $ruangAwal) {
        expect($petaSesudah[$studentId])->toBe($ruangAwal);
    }
});

it('menampilkan riwayat benih di laman penempatan setelah sebar dan kocok ulang', function () {
    $d = siapkanKocok($this->admin, $this->tahun, kapasitasPerRuang: 5);
    $url = jalurPenempatan($d['event']);

    masukSebagai($this, $this->admin)
        ->post($url, ['benih' => 'BENIH01', 'mode' => 'campur'])
        ->assertRedirect();

    masukSebagai($this, $this->admin)
        ->post("{$url}/kocok-ulang", ['mode' => 'rata'])
        ->assertRedirect();

    $aktif = ExamEventShuffle::query()->where('event_id', $d['event']->id)->firstOrFail();

    masukSebagai($this, $this->admin)
        ->get($url)
        ->assertInertia(fn ($page) => $page
            ->where('laman.benih', $aktif->seed)
            ->has('riwayat_benih', 2)
            ->where('riwayat_benih.0.benih', $aktif->seed)
            ->where('riwayat_benih.0.mode', 'rata')
            ->where('riwayat_benih.0.aktif', true)
            ->where('riwayat_benih.1.benih', 'BENIH01')
            ->where('riwayat_benih.1.mode', 'campur')
            ->where('riwayat_benih.1.aktif', false)
        );
});

it('mempratinjau dan membandingkan benih tertentu tanpa mengubah penempatan tersimpan atau kunci', function () {
    $d = siapkanKocok($this->admin, $this->tahun, kapasitasPerRuang: 5);
    $url = jalurPenempatan($d['event']);

    masukSebagai($this, $this->admin)
        ->post($url, ['benih' => 'BENIH-A', 'mode' => 'campur'])
        ->assertRedirect();

    $petaAwal = petaTersimpan($d['ujian']);

    masukSebagai($this, $this->admin)
        ->post("{$url}/kunci")
        ->assertRedirect();

    // Pratinjau benih dan mode yang sama harus cocok 100% dengan tersimpan.
    masukSebagai($this, $this->admin)
        ->get("{$url}?pratinjau_benih=BENIH-A&pratinjau_mode=campur")
        ->assertInertia(fn ($page) => $page
            ->where('laman.sedang_pratinjau', true)
            ->where('laman.benih', 'BENIH-A')
            ->where('laman.benih_tersimpan', 'BENIH-A')
            ->where('perbandingan.punya_tersimpan', true)
            ->where('perbandingan.sama', 8)
            ->where('perbandingan.berbeda', 0)
            ->where('perbandingan.belum_tersimpan', 0)
        );

    // Pratinjau benih/mode berbeda meski terkunci tidak boleh menyentuh DB.
    masukSebagai($this, $this->admin)
        ->get("{$url}?pratinjau_benih=BENIH-LAIN&pratinjau_mode=kelas")
        ->assertInertia(fn ($page) => $page
            ->where('laman.sedang_pratinjau', true)
            ->where('laman.benih', 'BENIH-LAIN')
            ->where('laman.mode', 'kelas')
            ->where('laman.dikunci', true)
            ->where('perbandingan.punya_tersimpan', true)
            ->where('perbandingan.total_tersimpan', 8)
            ->where('perbandingan.total_pratinjau', 8)
        );

    $tersimpanSesudah = ExamEventShuffle::query()->where('event_id', $d['event']->id)->firstOrFail();
    expect($tersimpanSesudah->seed)->toBe('BENIH-A');
    expect($tersimpanSesudah->terkunci())->toBeTrue();
    expect(petaTersimpan($d['ujian']))->toBe($petaAwal);
});
