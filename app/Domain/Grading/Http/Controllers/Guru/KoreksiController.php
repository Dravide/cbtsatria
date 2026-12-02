<?php

namespace App\Domain\Grading\Http\Controllers\Guru;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventTeacherAssignment;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Grading\Jobs\UsulkanKoreksiAi;
use App\Domain\Grading\Models\EssayGrading;
use App\Domain\Grading\Services\PenilaiUraian;
use App\Domain\Grading\Support\UjianGuru;
use App\Domain\Tenancy\Services\PengaturanAiSekolah;
use App\Support\Ai\TugasAiCache;
use App\Support\TabelQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Koreksi uraian - wireframe-peran.html plate 06.
 *
 * =====================================================================
 * Antreannya adalah JAWABAN, bukan pengerjaan
 * =====================================================================
 * Plate 06 menulis di kepalanya: "Sudah 26 / Sisa 12 / Poin 8 / Rata-rata
 * 5,4 / Antrean 3". "Sisa" menghitung JAWABAN uraian yang belum punya baris
 * koreksi, bukan siswa yang belum selesai dikoreksi - karena satu siswa bisa
 * meninggalkan dua uraian yang belum dinilai, dan angka "sisa 1" untuk siswa
 * itu menyembunyikan pekerjaan yang sebenarnya dua kali.
 *
 * ---------------------------------------------------------------------
 * Antrean yang bukan milik Guru ini TIDAK PERNAH terlihat
 * ---------------------------------------------------------------------
 * Penyaringnya bukan di layar: ujiannya sudah disaring `UjianGuru` sejak
 * kueri pertama. Guru Matematika yang mengetik id ujian Fisika di URL
 * menerima 404 - bukan daftar kosong, yang akan ia laporkan sebagai bug.
 *
 * =====================================================================
 * Rubrik dibaca dari SNAPSHOT, bukan dari bank soal
 * =====================================================================
 * Plate 06: "rubrik ditulis Admin per ujian, Guru hanya mencentang". Yang
 * dibaca di sini adalah `exam_questions.rubrik_json` - bentuk yang dibekukan
 * saat ujian dibuat. Bank soal aslinya boleh berubah kapan saja; rubrik yang
 * dilihat Guru saat mengoreksi harus rubrik yang berlaku saat soalnya
 * diujikan, atau koreksi atas ujian bulan lalu memakai rubrik yang ditulis
 * kemarin.
 */
class KoreksiController
{
    /**
     * Jawaban terbanyak dalam satu permintaan AI batch.
     *
     * Sepuluh, dan angkanya dipilih dari batas waktu: satu jawaban berarti
     * satu panggilan penyedia sampai 45 detik, sehingga sepuluh jawaban
     * adalah batas atas yang masih bisa ditunggu Guru di depan layar tanpa
     * mengira aplikasinya menggantung. "Semua" berarti beberapa batch, bukan
     * satu permintaan yang tidak pernah kembali.
     */
    private const BATAS_AI = 10;

    public function __construct(
        private readonly PenilaiUraian $penilai,
        private readonly PengaturanAiSekolah $pengaturanAi,
    ) {}

    /**
     * Daftar ujian yang punya antrean koreksi.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('koreksi');

        $user = $request->user();

        $mapel = trim((string) $request->query('mapel', ''));
        $kelasParam = trim((string) $request->query('kelas', ''));
        $kelasId = ctype_digit($kelasParam) && (int) $kelasParam > 0 ? (int) $kelasParam : null;

        $ampuan = $this->ampuanGuru((int) $user->id);
        $kelasDiampuIds = $this->idKelasDariAmpuan($ampuan, $mapel !== '' ? $mapel : null);
        $kelasTidakDiampu = $kelasId !== null && ! in_array($kelasId, $kelasDiampuIds, true);

        $daftar = UjianGuru::untuk($user->id)->orderByDesc('id')->get();

        if ($mapel !== '') {
            $daftar = $daftar
                ->filter(fn (Exam $satu) => (string) ($satu->subject?->name ?? '') === $mapel)
                ->values();
        }

        $daftar->loadMissing('classes:id,exam_id,class_id');
        $eventClasses = EventClass::query()
            ->whereIn('event_id', $daftar->pluck('event_id')->filter()->unique()->all())
            ->get(['event_id', 'class_id'])
            ->groupBy('event_id');

        $kelasPerUjian = [];

        foreach ($daftar as $satu) {
            $eventIds = ($eventClasses->get($satu->event_id) ?? collect())
                ->pluck('class_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $idsUjian = $this->kelasDiampuIdsUntukUjian((int) $user->id, $satu, $ampuan, $eventIds);

            if ($kelasId !== null) {
                $kelasPerUjian[$satu->id] = in_array($kelasId, $idsUjian, true) ? [$kelasId] : [];
            } else {
                $kelasPerUjian[$satu->id] = $idsUjian;
            }
        }

        // Ringkasannya dihitung untuk SELURUH ujian Guru ini dalam tiga
        // kueri, bukan tiga kueri per ujian. Dengan dua belas ujian, versi
        // naif menembak tiga puluh enam kueri untuk satu daftar - dan daftar
        // ini dibuka setiap kali Guru membuka menu koreksi.
        $ringkas = $kelasTidakDiampu
            ? []
            : $this->ringkasBanyak($daftar->pluck('id')->all(), $kelasPerUjian);

        $ujian = $kelasTidakDiampu
            ? collect()
            : $daftar
                ->map(fn (Exam $satu) => $ringkas[$satu->id] + [
                    'ujian_id' => $satu->id,
                    'mapel' => $satu->subject?->name,
                    'judul' => $satu->title,
                    'event' => $satu->event?->name,
                ])
                // Ujian tanpa satu pun butir uraian (atau tanpa peserta pada
                // kelas tersaring) tidak punya antrean, dan barisnya di daftar
                // hanya akan menjadi satu klik yang berakhir di laman kosong.
                ->filter(fn (array $b) => $b['total'] > 0)
                ->values();

        return Inertia::render('Guru/Koreksi/Index', [
            'ujian' => $ujian->all(),
            'jumlah' => [
                'sisa' => (int) $ujian->sum('sisa'),
                'sudah' => (int) $ujian->sum('sudah'),
                'total' => (int) $ujian->sum('total'),
                'poin' => (float) round((float) $ujian->sum('poin_diberikan'), 2),
            ],
            'ampuan' => $ampuan,
            'filter' => [
                'mapel' => $mapel,
                'kelas' => $kelasParam,
            ],
        ]);
    }

    /**
     * Antrean satu ujian - plate 06, tanpa panel rubrik.
     */
    public function ujian(Request $request, Exam $ujian): Response
    {
        Gate::authorize('koreksi');

        $guru = $request->user();

        // `satu()` mengulang kueri izin yang sama, bukan memeriksa peran dua
        // kali: yang ia pastikan adalah "ujian ini urusan Guru ini", dan
        // itulah satu-satunya aturan yang berlaku di ketiga laman.
        $ujian = UjianGuru::satu($guru->id, $ujian->id);

        $kelasDiampu = $this->kelasDiampuUntukUjian((int) $guru->id, $ujian);
        $kelasDiampuIds = array_map(fn (array $k) => (int) $k['id'], $kelasDiampu);

        $kelasParam = trim((string) $request->query('kelas', ''));
        $kelasId = ctype_digit($kelasParam) && (int) $kelasParam > 0 ? (int) $kelasParam : null;
        $kelasTidakDiampu = $kelasId !== null && ! in_array($kelasId, $kelasDiampuIds, true);
        $kelasFilterIds = $kelasTidakDiampu
            ? []
            : ($kelasId !== null ? [$kelasId] : $kelasDiampuIds);

        $kueriAntrean = $this->jawabanUraian($ujian, $kelasFilterIds);

        $halaman = TabelQuery::buat(
            $kueriAntrean,
            $request,
            cariDi: [],
            bolehDiurut: ['id'],
            // Tanpa penyaring: saringan "belum dinilai" menuntut kolom yang
            // tidak ada di `student_answers`, dan TabelQuery menyaring dengan
            // kesamaan kolom. Yang benar-benar menyaring status adalah
            // `whereNotIn` pada daftar antrean di `berikutnya()` - satu
            // tempat, sama dengan yang dipakai tombol "lanjut".
            urutBawaan: 'id',
            arahBawaan: 'asc',
        );

        // Satu kueri untuk seluruh koreksi di halaman ini, bukan satu per
        // baris. Lima puluh baris berarti lima puluh kueri, dan itu terjadi
        // pada setiap penyegaran selama Guru mengoreksi satu ujian.
        $koreksi = EssayGrading::query()
            ->whereIn('student_answer_id', $halaman->pluck('id')->all())
            ->get()
            ->keyBy('student_answer_id');

        $ringkas = $kelasFilterIds === []
            ? ['total' => 0, 'sudah' => 0, 'sisa' => 0, 'poin_diberikan' => 0.0, 'rata_rata' => null, 'maksimal' => 0.0]
            : $this->ringkas($ujian, $kelasFilterIds);

        $sisaId = $kelasFilterIds === []
            ? []
            : $this->jawabanUraian($ujian, $kelasFilterIds)
                ->whereNotIn('id', EssayGrading::query()->select('student_answer_id'))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        return Inertia::render('Guru/Koreksi/Ujian', [
            'ujian' => $this->identitas($ujian),
            'ringkas' => $ringkas,
            'baris' => $halaman->through(fn (StudentAnswer $jawaban) => $this->baris($jawaban, $koreksi->get($jawaban->id))),
            'filter' => [
                'kelas' => $kelasParam,
            ],
            'kelas' => $kelasDiampu,
            // Tombol "Koreksi AI" per halaman hanya muncul bila sekolahnya
            // sudah mengatur AI - lihat `KoreksiController::jawaban()`.
            'ai_siap' => $this->pengaturanAi->ambil()?->siap() ?? false,
            // Seluruh id jawaban yang BELUM dikoreksi pada ujian ini, untuk
            // tombol "AI semua". Dikirim sebagai daftar id - bukan dikerjakan
            // server dalam satu permintaan - supaya laman bisa memecahnya
            // menjadi batch dan menampilkan kemajuannya; satu permintaan yang
            // menilai 300 jawaban akan menggantung sampai timeout.
            'sisa_id' => $sisaId,
        ]);
    }

    /**
     * Satu jawaban: teks siswa + rubrik + kotak poin - panel kanan plate 06.
     */
    public function jawaban(Request $request, StudentAnswer $jawaban): Response
    {
        Gate::authorize('koreksi');

        $butir = $jawaban->butir;
        $attempt = $butir?->attempt;
        $ujian = $attempt?->penempatan?->exam;

        // 404 untuk jawaban yang bukan uraian maupun yang ujiannya bukan
        // urusan Guru ini. Satu jalur, bukan dua, karena keduanya berarti hal
        // yang sama dari sisi Guru: barisnya tidak ada.
        abort_if($butir === null || $attempt === null || $ujian === null, 404);

        $ujian = UjianGuru::satu($request->user()->id, $ujian->id);

        abort_unless($butir->soal?->perluKoreksiManual(), 404);

        $kelasDiampuIds = $this->pastikanKelasDiampu((int) $request->user()->id, $ujian, $jawaban);

        $koreksi = EssayGrading::query()
            ->where('student_answer_id', $jawaban->id)
            ->first();

        $attempt->loadMissing('penempatan.pesertaEvent.student:id,name');

        return Inertia::render('Guru/Koreksi/Jawaban', [
            'ujian' => $this->identitas($ujian),
            'siswa' => [
                'nama' => $attempt->penempatan?->pesertaEvent?->student?->name,
                'nomor_soal' => $butir->display_order,
            ],
            'soal' => [
                'judul' => $butir->soal?->judul,
                // `soal_json` berbentuk `['teks' => '<p>…</p>']`, BUKAN string
                // - lihat catatan yang sama di `RingkasJawaban::teksButir()`.
                // Mengirim array itu apa adanya membuat React melempar
                // "Objects are not valid as a React child" dan SELURUH laman
                // koreksi kosong tanpa satu pun galat di server.
                'teks' => $this->teks($butir->soal?->soal_json),
                'bobot' => $butir->soal?->bobotBerlaku(),
                // Rubrik dari SNAPSHOT - lihat catatan kepala kelas.
                'rubrik' => $butir->soal?->rubrik_json ?? [],
            ],
            'jawaban' => [
                'id' => $jawaban->id,
                'teks' => $jawaban->answer_json['teks'] ?? '',
                'terjawab' => $jawaban->terjawab(),
            ],
            'koreksi' => $koreksi === null ? null : [
                'score' => (float) $koreksi->score,
                'kriteria' => $koreksi->criteria_json ?? [],
                'feedback' => $koreksi->feedback,
                'dinilai_pada' => $koreksi->graded_at?->toIso8601String(),
            ],
            // Kunci koreksi berlaku per EVENT. Selama hasil event itu belum
            // dipublikasikan, Guru masih boleh menyunting; sesudahnya, tidak -
            // kecuali Admin membukanya kembali dengan alasan tercatat.
            'terkunci' => (bool) $ujian->event?->koreksiTerkunci(),
            // AI hanya ditawarkan bila sekolahnya sudah mengaturnya. Tombol
            // yang server-nya tolak dengan "belum diatur" mengajari Guru untuk
            // tidak memercayai layarnya - lihat `KoreksiController::index()`
            // untuk alasan yang sama pada daftar ujian.
            'ai_siap' => $this->pengaturanAi->ambil()?->siap() ?? false,
            // Antrean berikutnya, supaya Guru yang selesai mengoreksi satu
            // jawaban tidak perlu kembali ke daftar untuk mencari yang
            // berikutnya - plate 06 menomori antreannya "Antrean 3".
            'berikutnya' => $this->berikutnya($ujian, $jawaban, $kelasDiampuIds),
        ]);
    }

    /**
     * Simpan satu koreksi.
     */
    public function simpan(Request $request, StudentAnswer $jawaban): RedirectResponse
    {
        Gate::authorize('koreksi');

        $butir = $jawaban->butir;
        $ujian = $butir?->attempt?->penempatan?->exam;

        abort_if($butir === null || $ujian === null, 404);

        UjianGuru::satu($request->user()->id, $ujian->id);
        $kelasDiampuIds = $this->pastikanKelasDiampu((int) $request->user()->id, $ujian, $jawaban);

        $data = $request->validate([
            'kriteria' => ['array'],
            'kriteria.*.kriteria' => ['required', 'string', 'max:200'],
            'kriteria.*.poin' => ['required', 'numeric', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:'.PenilaiUraian::BATAS_FEEDBACK],
        ]);

        $this->penilai->koreksi(
            $jawaban,
            $request->user(),
            $data['kriteria'] ?? [],
            $data['feedback'] ?? null,
        );

        $berikutnya = $this->berikutnya($ujian, $jawaban, $kelasDiampuIds);

        return $berikutnya === null
            ? redirect()
                ->route('guru.koreksi.ujian', $ujian->id)
                ->with('sukses', 'Seluruh uraian ujian ini sudah dikoreksi.')
            : redirect()
                ->route('guru.koreksi.jawaban', $berikutnya)
                ->with('sukses', 'Koreksi tersimpan. Lanjut ke jawaban berikutnya.');
    }

    /**
     * Usulan koreksi dari AI - PRATINJAU saja, tidak menulis apa pun.
     *
     * Guru menekan "Koreksi dengan AI", menerima poin per kriteria, menyunting
     * bila perlu, lalu menyimpannya lewat `simpan()` - jalur yang sama persis
     * dengan koreksi manual. Endpoint ini karena itu mengembalikan JSON, bukan
     * redirect, dan tidak pernah menyentuh `essay_gradings`.
     *
     * "Semua" dan "per halaman" tidak punya endpoint tersendiri: yang
     * dikerjakan Guru adalah menekan tombol ini per jawaban, dan yang
     * membedakan hanyalah berapa kali ia menekannya. Satu endpoint per
     * jawaban membuat tiap permintaan tetap satu panggilan penyedia yang
     * bisa gagal sendiri-sendiri tanpa menggagalkan sisanya.
     */
    public function ai(Request $request, StudentAnswer $jawaban): JsonResponse
    {
        Gate::authorize('koreksi');

        $butir = $jawaban->butir;
        $ujian = $butir?->attempt?->penempatan?->exam;

        abort_if($butir === null || $ujian === null, 404);

        UjianGuru::satu($request->user()->id, $ujian->id);

        abort_unless($butir->soal?->perluKoreksiManual(), 404);

        $this->pastikanKelasDiampu((int) $request->user()->id, $ujian, $jawaban);

        // Koreksi yang terkunci tidak boleh diusulkan ulang: usulannya hanya
        // akan ditolak `simpan()` dengan pesan yang sama, setelah satu
        // permintaan penyedia ditagih.
        if ($ujian->event?->koreksiTerkunci()) {
            return response()->json([
                'pesan' => 'Koreksi sedang dikunci karena hasilnya sudah dipublikasikan. Minta Admin membukanya kembali.',
            ], 422);
        }

        $userId = (int) $request->user()->id;
        $schoolId = (int) $request->user()->school_id;
        $tugasId = TugasAiCache::buatId();

        TugasAiCache::antre($tugasId, $userId, $schoolId);

        UsulkanKoreksiAi::dispatch(
            $tugasId,
            $userId,
            $schoolId,
            (int) $ujian->id,
            [(int) $jawaban->id],
            true,
        );

        return TugasAiCache::responsSetelahDispatch(
            $tugasId,
            $userId,
            $schoolId,
            route('guru.koreksi.ai.status', ['tugas' => $tugasId], false),
        );
    }

    /**
     * Usulan AI untuk BEBERAPA jawaban sekaligus - "per halaman" dan "semua".
     *
     * Tetap PRATINJAU: tidak menulis apa pun. Guru memilih jawaban (satu
     * halaman, atau seluruh sisa antrean), menerima usulan tiap jawaban, lalu
     * menyimpannya lewat `aiSimpan()`.
     *
     * Batasnya `BATAS_AI` jawaban per permintaan, dan itu bukan hiasan: satu
     * jawaban berarti satu panggilan penyedia sampai 45 detik, sehingga
     * pengiriman ribuan jawaban sekali jalan akan menghabiskan kuota batch.
     * Pemanggilan penyedia dijalankan lewat queue worker agar PHP-FPM bebas.
     */
    public function aiBatch(Request $request, Exam $ujian): JsonResponse
    {
        Gate::authorize('koreksi');

        $ujian = UjianGuru::satu($request->user()->id, $ujian->id);

        if ($ujian->event?->koreksiTerkunci()) {
            return response()->json([
                'pesan' => 'Koreksi sedang dikunci karena hasilnya sudah dipublikasikan. Minta Admin membukanya kembali.',
            ], 422);
        }

        $data = $request->validate([
            'jawaban' => ['required', 'array', 'min:1', 'max:'.self::BATAS_AI],
            'jawaban.*' => ['integer'],
        ]);

        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian((int) $request->user()->id, $ujian);

        // Hanya id jawaban uraian MILIK ujian dan kelas yang diampu guru ini, terurut seperti antreannya.
        $jawabanIds = $this->jawabanUraian($ujian, $kelasDiampuIds)
            ->whereIn('id', array_map('intval', $data['jawaban']))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($jawabanIds === []) {
            return response()->json(['hasil' => []]);
        }

        $userId = (int) $request->user()->id;
        $schoolId = (int) $request->user()->school_id;
        $tugasId = TugasAiCache::buatId();

        TugasAiCache::antre($tugasId, $userId, $schoolId);

        UsulkanKoreksiAi::dispatch(
            $tugasId,
            $userId,
            $schoolId,
            (int) $ujian->id,
            $jawabanIds,
            false,
        );

        return TugasAiCache::responsSetelahDispatch(
            $tugasId,
            $userId,
            $schoolId,
            route('guru.koreksi.ai.status', ['tugas' => $tugasId], false),
        );
    }

    /**
     * Status polling hasil usulan koreksi AI yang berjalan di antrean.
     */
    public function aiStatus(Request $request, string $tugas): JsonResponse
    {
        Gate::authorize('koreksi');

        return TugasAiCache::responsStatus(
            $tugas,
            (int) $request->user()->id,
            (int) $request->user()->school_id,
        );
    }

    /**
     * Simpan usulan AI yang DISETUJUI Guru - satu kiriman, banyak jawaban.
     *
     * Tiap baris ditulis lewat `PenilaiUraian::koreksi()` - pintu yang sama
     * dengan koreksi manual, lengkap dengan pemeriksaan bobot dan kuncinya.
     * Baris yang ditolak dilewati dan dilaporkan; yang lain tetap tersimpan,
     * karena Guru sudah melihat dan menyetujui masing-masing di pratinjau -
     * membatalkan seluruh kiriman karena satu baris cacat berarti membuang
     * usulan yang ia sudah periksa.
     */
    public function aiSimpan(Request $request, Exam $ujian): RedirectResponse
    {
        Gate::authorize('koreksi');

        $guru = $request->user();
        $ujian = UjianGuru::satu($guru->id, $ujian->id);

        $data = $request->validate([
            'koreksi' => ['required', 'array', 'min:1', 'max:'.self::BATAS_AI],
            'koreksi.*.jawaban_id' => ['required', 'integer'],
            'koreksi.*.kriteria' => ['array'],
            'koreksi.*.kriteria.*.kriteria' => ['required', 'string', 'max:200'],
            'koreksi.*.kriteria.*.poin' => ['required', 'numeric', 'min:0'],
            'koreksi.*.feedback' => ['nullable', 'string', 'max:'.PenilaiUraian::BATAS_FEEDBACK],
        ]);

        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian((int) $guru->id, $ujian);

        // Id yang SAH dibatasi ke jawaban uraian ujian dan kelas yang diampu guru ini. Tanpa penyaringan
        // ini, kiriman yang mengarang id jawaban ujian/kelas lain akan tersimpan
        // lewat jalur yang tidak memeriksa kepemilikannya.
        $idSah = $this->jawabanUraian($ujian, $kelasDiampuIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $tersimpan = 0;
        $gagal = 0;

        foreach ($data['koreksi'] as $satu) {
            $id = (int) $satu['jawaban_id'];

            if (! in_array($id, $idSah, true)) {
                continue;
            }

            $jawaban = StudentAnswer::query()->find($id);

            if ($jawaban === null) {
                continue;
            }

            try {
                $this->penilai->koreksi(
                    $jawaban,
                    $guru,
                    $satu['kriteria'] ?? [],
                    $satu['feedback'] ?? null,
                );

                $tersimpan++;
            } catch (ValidationException) {
                // Satu baris yang tidak lolos pemeriksaan bobot/kunci dilewati;
                // guru melihat barisnya tetap "belum dinilai" di antrean.
                $gagal++;
            }
        }

        if ($tersimpan === 0) {
            return back()->with('galat', 'Tidak ada usulan yang bisa disimpan. Periksa kembali nilainya.');
        }

        $pesan = "{$tersimpan} jawaban dikoreksi dari usulan AI.";

        if ($gagal > 0) {
            $pesan .= " {$gagal} dilewati karena nilainya tidak sah - koreksi manual masih diperlukan.";
        }

        return back()->with('sukses', $pesan);
    }

    /**
     * Batalkan satu koreksi - jawaban kembali "belum dinilai".
     */
    public function batalkan(Request $request, StudentAnswer $jawaban): RedirectResponse
    {
        Gate::authorize('koreksi');

        $ujian = $jawaban->butir?->attempt?->penempatan?->exam;

        abort_if($ujian === null, 404);

        UjianGuru::satu($request->user()->id, $ujian->id);
        $this->pastikanKelasDiampu((int) $request->user()->id, $ujian, $jawaban);

        $this->penilai->batalkan($jawaban, $request->user());

        return back()->with('sukses', 'Koreksi dibatalkan; jawaban kembali masuk antrean.');
    }

    /* ------------------------------------------------------------ Pembantu */

    /**
     * Jawaban uraian satu ujian, sebagai kueri.
     *
     * @param  array<int, int>|null  $kelasIds  Null berarti tanpa penyaring kelas; larik kosong berarti tidak ada kelas yang diizinkan.
     * @return Builder<StudentAnswer>
     */
    private function jawabanUraian(Exam $ujian, ?array $kelasIds = null)
    {
        return StudentAnswer::query()
            ->whereHas('butir', fn ($q) => $q
                // Ujiannya disaring lewat SNAPSHOT soalnya, bukan lewat
                // `attempt_questions`: tabel itu menyimpan `exam_question_id`,
                // dan tidak punya `exam_id` sama sekali - menyaring `exam_id`
                // di sana bukan sekadar salah, ia galat SQL yang muncul hanya
                // saat Guru pertama kali mengoreksi.
                ->whereHas('soal', fn ($s) => $s
                    ->where('exam_id', $ujian->id)
                    ->where('jenis', 'uraian')))
            ->when($kelasIds !== null, function (Builder $q) use ($kelasIds): void {
                if ($kelasIds === []) {
                    $q->whereRaw('1 = 0');

                    return;
                }

                $q->whereHas(
                    'butir.attempt.penempatan.pesertaEvent',
                    fn (Builder $p) => $p->whereIn('class_id', $kelasIds),
                );
            })
            ->with([
                'butir:id,exam_attempt_id,exam_question_id,display_order',
                'butir.soal:id,exam_id,judul,jenis,bobot,rubrik_json',
                'butir.attempt:id,exam_participant_id,status',
                // `event_participant_id` WAJIB ikut terpilih: tanpa kolom itu,
                // relasi `pesertaEvent` di bawahnya menjadi null tanpa satu pun
                // galat - nama siswa hilang dari antrean koreksi.
                'butir.attempt.penempatan:id,event_participant_id',
                'butir.attempt.penempatan.pesertaEvent:id,student_id,class_id',
                'butir.attempt.penempatan.pesertaEvent.student:id,name',
                'butir.attempt.penempatan.pesertaEvent.kelas:id,name',
            ])
            ->orderBy('id');
    }

    /** Satu baris antrean. */
    private function baris(StudentAnswer $jawaban, ?EssayGrading $koreksi): array
    {
        $pesertaEvent = $jawaban->butir?->attempt?->penempatan?->pesertaEvent;

        return [
            'id' => $jawaban->id,
            'nomor' => $jawaban->butir?->display_order,
            'siswa' => $pesertaEvent?->student?->name,
            'kelas' => $pesertaEvent?->kelas?->name,
            'judul' => $jawaban->butir?->soal?->judul,
            'cuplikan' => $this->cuplikan($jawaban),
            'sudah_dinilai' => $koreksi !== null,
            'skor' => $koreksi === null ? null : (float) $koreksi->score,
            'bobot' => (float) ($jawaban->butir?->soal?->bobotBerlaku() ?? 0),
        ];
    }

    /** Cuplikan jawaban siswa, dipotong supaya tabelnya tidak melar. */
    private function cuplikan(StudentAnswer $jawaban): string
    {
        $teks = trim((string) ($jawaban->answer_json['teks'] ?? ''));

        return mb_strlen($teks) > 120 ? mb_substr($teks, 0, 120, 'UTF-8').'…' : $teks;
    }

    /**
     * Teks soal dari snapshotnya, sebagai string.
     *
     * `soal_json` disalin dari `Question::prompt_json`, yang berbentuk
     * `['teks' => '...']`. Kolomnya JSON dan bukan teks karena isi soal
     * memang HTML berformat; yang dikembalikan di sini teks HTML-nya saja,
     * dan laman koreksi merendernya sebagai teks - Guru perlu membaca
     * jawaban, bukan markup-nya.
     *
     * @param  array<string, mixed>|null  $isi
     */
    private function teks(?array $isi): ?string
    {
        $teks = $isi['teks'] ?? null;

        return is_string($teks) && trim($teks) !== '' ? trim($teks) : null;
    }

    /**
     * Ringkasan satu ujian untuk kepala plate 06.
     *
     * @param  array<int, int>  $kelasIds
     */
    private function ringkas(Exam $ujian, array $kelasIds): array
    {
        return $this->ringkasBanyak([$ujian->id], [$ujian->id => $kelasIds])[$ujian->id];
    }

    /**
     * Ringkasan antrean untuk sekumpulan ujian, dalam tiga kueri total.
     *
     * ---------------------------------------------------------------
     * Mengapa bukan per ujian
     * ---------------------------------------------------------------
     * Versi naif menembak tiga kueri untuk setiap ujian: jumlah jawaban
     * uraian, jumlah koreksi, dan jumlah poinnya. Dua belas ujian berarti
     * tiga puluh enam kueri hanya untuk membuka menu koreksi - dan itu
     * terjadi pada setiap kunjungan, oleh setiap Guru, setiap hari ujian.
     *
     * Tiga kueri di bawah menghitung SEMUA ujian sekaligus dengan
     * `groupBy`, lalu dipetakan kembali. Bentuk angkanya sama; yang berubah
     * hanya berapa kali basis data ditanya.
     *
     * @param  array<int, int>  $ujianIds
     * @param  array<int, array<int, int>>  $kelasPerUjian  [exam_id => class_id[]]
     * @return array<int, array{total: int, sudah: int, sisa: int, poin_diberikan: float, rata_rata: float|null, maksimal: float}>
     */
    private function ringkasBanyak(array $ujianIds, array $kelasPerUjian = []): array
    {
        if ($ujianIds === []) {
            return [];
        }

        $hasil = [];

        foreach ($ujianIds as $id) {
            $hasil[$id] = [
                'total' => 0,
                'sudah' => 0,
                'sisa' => 0,
                'poin_diberikan' => 0.0,
                'rata_rata' => null,
                'maksimal' => 0.0,
            ];
        }

        $ujianAktif = array_values(array_filter(
            $ujianIds,
            fn (int $id) => ($kelasPerUjian[$id] ?? []) !== [],
        ));

        if ($ujianAktif === []) {
            return $hasil;
        }

        // Jawaban uraian per ujian. `exam_questions.jenis` adalah kolom yang
        // sudah dibekukan, sehingga `uraian` di sini adalah jenis yang
        // BERLAKU saat ujian itu diujikan - bukan jenis soal aslinya sekarang.
        $totalQuery = StudentAnswer::query()
            ->join('attempt_questions', 'attempt_questions.id', '=', 'student_answers.attempt_question_id')
            ->join('exam_questions', 'exam_questions.id', '=', 'attempt_questions.exam_question_id')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.exam_attempt_id')
            ->join('exam_participants', 'exam_participants.id', '=', 'exam_attempts.exam_participant_id')
            ->join('event_participants', 'event_participants.id', '=', 'exam_participants.event_participant_id')
            ->where('exam_questions.jenis', 'uraian');

        // Koreksi yang sudah tersimpan, per ujian.
        $sudahQuery = EssayGrading::query()
            ->join('student_answers', 'student_answers.id', '=', 'essay_gradings.student_answer_id')
            ->join('attempt_questions', 'attempt_questions.id', '=', 'student_answers.attempt_question_id')
            ->join('exam_questions', 'exam_questions.id', '=', 'attempt_questions.exam_question_id')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.exam_attempt_id')
            ->join('exam_participants', 'exam_participants.id', '=', 'exam_attempts.exam_participant_id')
            ->join('event_participants', 'event_participants.id', '=', 'exam_participants.event_participant_id')
            ->where('exam_questions.jenis', 'uraian');

        foreach ([$totalQuery, $sudahQuery] as $query) {
            $query->where(function ($w) use ($ujianAktif, $kelasPerUjian): void {
                foreach ($ujianAktif as $examId) {
                    $classIds = $kelasPerUjian[$examId] ?? [];

                    $w->orWhere(function ($sub) use ($examId, $classIds): void {
                        $sub->where('exam_questions.exam_id', $examId)
                            ->whereIn('event_participants.class_id', $classIds);
                    });
                }
            });
        }

        $total = $totalQuery
            ->groupBy('exam_questions.exam_id')
            ->selectRaw('exam_questions.exam_id as ujian_id, count(*) as jumlah')
            ->pluck('jumlah', 'ujian_id');

        $sudah = $sudahQuery
            ->groupBy('exam_questions.exam_id')
            ->selectRaw('exam_questions.exam_id as ujian_id, count(*) as jumlah, sum(essay_gradings.score) as poin')
            ->get()
            ->keyBy('ujian_id');

        $semuaKelasIds = collect($kelasPerUjian)->flatten()->unique()->values()->all();
        $tingkatKelas = $semuaKelasIds === []
            ? collect()
            : SchoolClass::query()
                ->whereIn('id', $semuaKelasIds)
                ->pluck('grade_level', 'id');

        // Bobot maksimal butir uraian per paket pada ujian; jika ujian memiliki paket per tingkat,
        // ambil tingkat kelas yang diampu guru agar bobot maksimal tidak tercampur tingkat lain.
        $barisMaks = ExamQuestion::query()
            ->whereIn('exam_id', $ujianAktif)
            ->where('jenis', 'uraian')
            ->groupBy('exam_id', 'question_package_id', 'grade_level')
            ->selectRaw('exam_id, question_package_id, grade_level, sum(bobot) as jumlah')
            ->get()
            ->groupBy('exam_id');

        foreach ($ujianAktif as $id) {
            $jml = (int) ($total[$id] ?? 0);
            $dinilai = (int) ($sudah[$id]->jumlah ?? 0);
            $poin = (float) ($sudah[$id]->poin ?? 0);

            $tingkatUjian = collect($kelasPerUjian[$id] ?? [])
                ->map(fn (int $cid) => $tingkatKelas->get($cid))
                ->map(fn ($t) => blank($t) ? null : trim((string) $t))
                ->filter()
                ->unique()
                ->values();

            $paketRows = $barisMaks->get($id, collect());
            $cocokTingkat = $tingkatUjian->isEmpty()
                ? collect()
                : $paketRows->filter(
                    fn ($r) => $r->grade_level !== null && $tingkatUjian->contains(trim((string) $r->grade_level)),
                );

            $sumberMaks = $cocokTingkat->isNotEmpty() ? $cocokTingkat : $paketRows;

            $hasil[$id] = [
                'total' => $jml,
                'sudah' => $dinilai,
                'sisa' => max(0, $jml - $dinilai),
                'poin_diberikan' => round($poin, 2),
                'rata_rata' => $dinilai > 0 ? round($poin / $dinilai, 2) : null,
                'maksimal' => (float) ($sumberMaks->avg('jumlah') ?? 0),
            ];
        }

        return $hasil;
    }

    /**
     * Mata pelajaran dan kelas yang diampu guru, dikelompokkan per nama mapel.
     *
     * @return array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>
     */
    private function ampuanGuru(int $guruId): array
    {
        $kelompok = [];

        $tambah = function (?string $namaMapel, ?SchoolClass $kelas) use (&$kelompok): void {
            $nama = trim((string) $namaMapel);

            if ($nama === '') {
                return;
            }

            if (! isset($kelompok[$nama])) {
                $kelompok[$nama] = [];
            }

            if ($kelas !== null) {
                $kelompok[$nama][(int) $kelas->id] = [
                    'id' => (string) $kelas->id,
                    'label' => $kelas->name,
                ];
            }
        };

        TeachingAssignment::query()
            ->where('teacher_id', $guruId)
            ->with(['subject:id,name', 'kelas:id,name'])
            ->get()
            ->each(fn (TeachingAssignment $t) => $tambah($t->subject?->name, $t->kelas));

        EventTeacherAssignment::query()
            ->where('teacher_id', $guruId)
            ->with(['subject:id,name', 'kelas:id,name'])
            ->get()
            ->each(fn (EventTeacherAssignment $e) => $tambah($e->subject?->name, $e->kelas));

        ksort($kelompok, SORT_NATURAL | SORT_FLAG_CASE);

        $hasil = [];

        foreach ($kelompok as $mapel => $daftarKelas) {
            $kelas = array_values($daftarKelas);
            usort($kelas, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

            $hasil[] = [
                'mapel' => $mapel,
                'kelas' => $kelas,
            ];
        }

        return $hasil;
    }

    /**
     * @param  array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>  $ampuan
     * @return array<int, int>
     */
    private function idKelasDariAmpuan(array $ampuan, ?string $mapel): array
    {
        $ids = [];

        foreach ($ampuan as $satu) {
            if ($mapel !== null && $satu['mapel'] !== $mapel) {
                continue;
            }

            foreach ($satu['kelas'] as $k) {
                $ids[] = (int) $k['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Daftar ID kelas diampu guru untuk satu ujian.
     *
     * @param  array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>|null  $ampuan
     * @param  array<int, int>|null  $eventClassIds
     * @return array<int, int>
     */
    private function kelasDiampuIdsUntukUjian(
        int $guruId,
        Exam $ujian,
        ?array $ampuan = null,
        ?array $eventClassIds = null,
    ): array {
        $namaMapel = $ujian->subject?->name;
        $ampuan ??= $this->ampuanGuru($guruId);
        $ids = $namaMapel !== null ? $this->idKelasDariAmpuan($ampuan, $namaMapel) : [];

        $ujian->loadMissing('classes:id,exam_id,class_id');
        $examClassIds = $ujian->classes
            ->pluck('class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $cakupanKelasUjian = $examClassIds !== []
            ? $examClassIds
            : ($eventClassIds ?? EventClass::query()
                ->where('event_id', $ujian->event_id)
                ->pluck('class_id')
                ->map(fn ($id) => (int) $id)
                ->all());

        if ($ids !== []) {
            return $cakupanKelasUjian !== []
                ? array_values(array_intersect($ids, $cakupanKelasUjian))
                : $ids;
        }

        // Cadangan bila penugasan hanya lewat EventTeacherAssignment tanpa class_id.
        return $cakupanKelasUjian;
    }

    /**
     * Daftar kelas diampu guru untuk satu ujian, dipakai penyaring pada laman antrean ujian.
     *
     * @return array<int, array{id: string, label: string}>
     */
    private function kelasDiampuUntukUjian(int $guruId, Exam $ujian): array
    {
        $terpakai = $this->kelasDiampuIdsUntukUjian($guruId, $ujian);

        if ($terpakai === []) {
            return [];
        }

        $kelas = SchoolClass::query()
            ->whereIn('id', $terpakai)
            ->get(['id', 'name'])
            ->map(fn (SchoolClass $k) => ['id' => (string) $k->id, 'label' => $k->name])
            ->all();

        usort($kelas, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

        return $kelas;
    }

    /**
     * Pastikan jawaban yang dibuka/dikoreksi milik kelas yang diampu guru pada ujian ini.
     *
     * @return array<int, int>
     */
    private function pastikanKelasDiampu(int $guruId, Exam $ujian, StudentAnswer $jawaban): array
    {
        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian($guruId, $ujian);
        $jawaban->loadMissing('butir.attempt.penempatan.pesertaEvent:id,class_id');
        $kelasSiswa = $jawaban->butir?->attempt?->penempatan?->pesertaEvent?->class_id;

        if ($kelasSiswa !== null && ! in_array((int) $kelasSiswa, $kelasDiampuIds, true)) {
            abort(404);
        }

        return $kelasDiampuIds;
    }

    /** Identitas ujian untuk kepala laman. */
    private function identitas(Exam $ujian): array
    {
        return [
            'id' => $ujian->id,
            'judul' => $ujian->title,
            'kode' => $ujian->code,
            'mapel' => $ujian->subject?->name,
            'event' => $ujian->event?->name,
        ];
    }

    /**
     * Jawaban uraian berikutnya yang belum dikoreksi.
     *
     * Urutannya `student_answer.id`, sama dengan urutan antreannya di daftar.
     * "Berikutnya" yang berbeda dari daftar akan membuat Guru mengoreksi
     * jawaban yang tidak ia lihat di mana pun.
     *
     * @param  array<int, int>|null  $kelasIds
     */
    private function berikutnya(Exam $ujian, StudentAnswer $sekarang, ?array $kelasIds = null): ?int
    {
        if ($kelasIds === []) {
            return null;
        }

        $sudah = EssayGrading::query()->select('student_answer_id');

        // Ujiannya disaring lewat snapshot soal - lihat catatan di
        // `jawabanUraian()`. Kedua kueri di bawah memakai penyaring yang sama
        // persis, karena "berikutnya" yang memakai cakupan berbeda dari
        // daftarnya akan mengarahkan Guru ke jawaban ujian lain.
        $dalamUjian = fn ($q) => $q->whereHas('soal', fn ($s) => $s
            ->where('exam_id', $ujian->id)
            ->where('jenis', 'uraian'));

        $kueri = StudentAnswer::query()
            ->whereHas('butir', $dalamUjian)
            ->when($kelasIds !== null, function (Builder $q) use ($kelasIds): void {
                if ($kelasIds === []) {
                    $q->whereRaw('1 = 0');

                    return;
                }

                $q->whereHas(
                    'butir.attempt.penempatan.pesertaEvent',
                    fn (Builder $p) => $p->whereIn('class_id', $kelasIds),
                );
            })
            ->whereKeyNot($sekarang->id)
            ->whereNotIn('id', $sudah);

        return (clone $kueri)
            ->where('id', '>', $sekarang->id)
            ->orderBy('id')
            ->value('id')
            // Bila tidak ada yang lebih besar, mulai dari awal antrean -
            // jawaban yang dilewati Guru tetap bisa dikoreksi tanpa kembali
            // ke daftar.
            ?? (clone $kueri)
                ->orderBy('id')
                ->value('id');
    }
}
