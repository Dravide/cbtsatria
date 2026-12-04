<?php

namespace App\Domain\Grading\Http\Controllers\Guru;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Grading\Jobs\UsulkanKoreksiAi;
use App\Domain\Grading\Models\EssayGrading;
use App\Domain\Grading\Services\PenilaiUraian;
use App\Domain\Grading\Support\AmpuanKelasGuru;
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

        $ampuan = AmpuanKelasGuru::daftar((int) $user->id);
        $kelasDiampuIds = AmpuanKelasGuru::idKelasDari($ampuan, $mapel !== '' ? $mapel : null);
        $kelasTidakDiampu = $kelasId !== null && ! in_array($kelasId, $kelasDiampuIds, true);

        $daftar = UjianGuru::untuk($user->id)->orderByDesc('id')->get();

        if ($mapel !== '') {
            $daftar = $daftar
                ->filter(fn (Exam $satu) => (string) ($satu->subject?->name ?? '') === $mapel)
                ->values();
        }

        $kelasPerUjian = AmpuanKelasGuru::petaUntukUjianBanyak((int) $user->id, $daftar, $ampuan, $kelasId);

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

        $ringkas = $kelasFilterIds === []
            ? ['total' => 0, 'sudah' => 0, 'sisa' => 0, 'poin_diberikan' => 0.0, 'rata_rata' => null, 'maksimal' => 0.0]
            : $this->ringkas($ujian, $kelasFilterIds);

        $statusQuery = trim((string) $request->query('status', ''));
        $statusParam = in_array($statusQuery, ['belum', 'sudah', 'semua'], true)
            ? $statusQuery
            : ($ringkas['sisa'] > 0 ? 'belum' : 'sudah');

        $kueriAntrean = $this->jawabanUraian($ujian, $kelasFilterIds);

        if ($statusParam === 'belum' || $statusParam === 'sudah') {
            $kueriAntrean
                ->leftJoin('essay_gradings', function ($join): void {
                    $join->on('essay_gradings.student_answer_id', '=', 'student_answers.id')
                        ->on('essay_gradings.school_id', '=', 'student_answers.school_id');
                })
                ->select('student_answers.*');

            if ($statusParam === 'belum') {
                $kueriAntrean->whereNull('essay_gradings.id');
            } else {
                $kueriAntrean->whereNotNull('essay_gradings.id');
            }
        }

        $halaman = TabelQuery::buat(
            $kueriAntrean,
            $request,
            cariDi: [],
            bolehDiurut: ['student_answers.id'],
            urutBawaan: 'student_answers.id',
            arahBawaan: 'asc',
            kunciStabil: 'student_answers.id',
        );

        // Satu kueri untuk seluruh koreksi di halaman ini, bukan satu per
        // baris. Lima puluh baris berarti lima puluh kueri, dan itu terjadi
        // pada setiap penyegaran selama Guru mengoreksi satu ujian.
        $koreksi = EssayGrading::query()
            ->whereIn('student_answer_id', $halaman->pluck('id')->all())
            ->get()
            ->keyBy('student_answer_id');

        $sisaId = $kelasFilterIds === []
            ? []
            : $this->jawabanUraian($ujian, $kelasFilterIds)
                ->setEagerLoads([])
                ->leftJoin('essay_gradings', function ($join): void {
                    $join->on('essay_gradings.student_answer_id', '=', 'student_answers.id')
                        ->on('essay_gradings.school_id', '=', 'student_answers.school_id');
                })
                ->whereNull('essay_gradings.id')
                ->orderBy('student_answers.id')
                ->pluck('student_answers.id')
                ->map(fn ($id) => (int) $id)
                ->all();

        return Inertia::render('Guru/Koreksi/Ujian', [
            'ujian' => $this->identitas($ujian),
            'ringkas' => $ringkas,
            'baris' => $halaman->through(fn (StudentAnswer $jawaban) => $this->baris($jawaban, $koreksi->get($jawaban->id))),
            'filter' => [
                'kelas' => $kelasParam,
                'status' => $statusParam,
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
     * Koreksi uraian per nomor soal (horizontal grading): tampilkan satu butir soal
     * beserta rubriknya dan seluruh jawaban siswa untuk butir tersebut.
     */
    public function perSoal(Request $request, Exam $ujian): Response
    {
        Gate::authorize('koreksi');

        $guru = $request->user();
        $ujian = UjianGuru::satu($guru->id, $ujian->id);
        $ujian->loadMissing('event');

        $kelasDiampu = $this->kelasDiampuUntukUjian((int) $guru->id, $ujian);
        $kelasDiampuIds = array_map(fn (array $k) => (int) $k['id'], $kelasDiampu);

        $kelasParam = trim((string) $request->query('kelas', ''));
        $kelasId = ctype_digit($kelasParam) && (int) $kelasParam > 0 ? (int) $kelasParam : null;
        $kelasTidakDiampu = $kelasId !== null && ! in_array($kelasId, $kelasDiampuIds, true);
        $kelasFilterIds = $kelasTidakDiampu
            ? []
            : ($kelasId !== null ? [$kelasId] : $kelasDiampuIds);

        $statusParam = $request->query('status') === 'belum' ? 'belum' : 'semua';
        $soalParam = trim((string) $request->query('soal', ''));
        $soalId = ctype_digit($soalParam) && (int) $soalParam > 0 ? (int) $soalParam : null;

        $daftarSoal = $ujian->soal()
            ->whereIn('jenis', ['uraian', 'esai', 'essay'])
            ->orderBy('id')
            ->get();

        // Hitung ringkasan sudah/belum per exam_question_id dalam satu kueri agregat.
        $rekapPerSoal = collect();
        if ($kelasFilterIds !== [] && $daftarSoal->isNotEmpty()) {
            $rekapPerSoal = $this->jawabanUraian($ujian, $kelasFilterIds)
                ->setEagerLoads([])
                ->leftJoin('essay_gradings', function ($join): void {
                    $join->on('essay_gradings.student_answer_id', '=', 'student_answers.id')
                        ->on('essay_gradings.school_id', '=', 'student_answers.school_id');
                })
                ->select([])
                ->selectRaw('attempt_questions.exam_question_id as soal_id, count(*) as total, sum(case when essay_gradings.id is not null then 1 else 0 end) as sudah')
                ->groupBy('attempt_questions.exam_question_id')
                ->get()
                ->keyBy('soal_id');
        }

        $daftarSoalRingkas = $daftarSoal->values()->map(function ($s, $idx) use ($rekapPerSoal) {
            $stat = $rekapPerSoal->get($s->id);
            $total = (int) ($stat?->total ?? 0);
            $sudah = (int) ($stat?->sudah ?? 0);

            return [
                'id' => $s->id,
                'urutan' => $idx + 1,
                'judul' => $s->judul ?: 'Uraian #'.($idx + 1),
                'bobot' => (float) $s->bobotBerlaku(),
                'total' => $total,
                'sudah' => $sudah,
                'sisa' => max(0, $total - $sudah),
            ];
        });

        $soalTerpilih = $soalId !== null
            ? $daftarSoal->firstWhere('id', $soalId)
            : ($daftarSoal->first(fn ($s) => (($rekapPerSoal->get($s->id)?->total ?? 0) - ($rekapPerSoal->get($s->id)?->sudah ?? 0)) > 0)
                ?? $daftarSoal->first());

        $jawabanList = [];

        if ($soalTerpilih !== null && $kelasFilterIds !== []) {
            $kueriJawaban = $this->jawabanUraian($ujian, $kelasFilterIds)
                ->where('attempt_questions.exam_question_id', $soalTerpilih->id)
                ->with([
                    'butir.attempt.penempatan.pesertaEvent.student:id,name',
                    'butir.attempt.penempatan.pesertaEvent.student.studentProfile:user_id,nis',
                    'butir.attempt.penempatan.pesertaEvent.kelas:id,name',
                ])
                ->orderBy('student_answers.id');

            if ($statusParam === 'belum') {
                $kueriJawaban
                    ->leftJoin('essay_gradings', function ($join): void {
                        $join->on('essay_gradings.student_answer_id', '=', 'student_answers.id')
                            ->on('essay_gradings.school_id', '=', 'student_answers.school_id');
                    })
                    ->select('student_answers.*')
                    ->whereNull('essay_gradings.id');
            }

            $barisJawaban = $kueriJawaban->get();

            $koreksiMap = EssayGrading::query()
                ->whereIn('student_answer_id', $barisJawaban->pluck('id')->all())
                ->get()
                ->keyBy('student_answer_id');

            $jawabanList = $barisJawaban->map(function (StudentAnswer $j) use ($koreksiMap) {
                $k = $koreksiMap->get($j->id);
                $pesertaEvent = $j->butir?->attempt?->penempatan?->pesertaEvent;

                return [
                    'id' => $j->id,
                    'siswa_nama' => $pesertaEvent?->student?->name ?? 'Peserta',
                    'nis' => $pesertaEvent?->student?->studentProfile?->nis,
                    'kelas' => $pesertaEvent?->kelas?->name,
                    'nomor_soal' => $j->butir?->display_order,
                    'jawaban_teks' => (string) ($j->answer_json['teks'] ?? ''),
                    'terjawab' => $j->terjawab(),
                    'koreksi' => $k === null ? null : [
                        'score' => (float) $k->score,
                        'kriteria' => $k->criteria_json ?? [],
                        'feedback' => $k->feedback,
                    ],
                ];
            })->all();
        }

        return Inertia::render('Guru/Koreksi/PerSoal', [
            'ujian' => $this->identitas($ujian),
            'terkunci' => (bool) $ujian->event?->koreksiTerkunci(),
            'kelas' => $kelasDiampu,
            'filter' => [
                'soal' => $soalTerpilih?->id,
                'kelas' => $kelasParam,
                'status' => $statusParam,
            ],
            'daftar_soal' => $daftarSoalRingkas->all(),
            'soal_aktif' => $soalTerpilih === null ? null : [
                'id' => $soalTerpilih->id,
                'judul' => $soalTerpilih->judul,
                'teks' => $this->teks($soalTerpilih->soal_json),
                'bobot' => (float) $soalTerpilih->bobotBerlaku(),
                'rubrik' => $soalTerpilih->rubrik_json ?? [],
            ],
            'jawaban_list' => $jawabanList,
        ]);
    }

    /**
     * Simpan koreksi uraian massal/satuan dari mode per nomor soal.
     */
    public function perSoalSimpan(Request $request, Exam $ujian): RedirectResponse
    {
        Gate::authorize('koreksi');

        $guru = $request->user();
        $ujian = UjianGuru::satu($guru->id, $ujian->id);

        $data = $request->validate([
            'koreksi' => ['required', 'array', 'min:1', 'max:200'],
            'koreksi.*.jawaban_id' => ['required', 'integer'],
            'koreksi.*.kriteria' => ['array'],
            'koreksi.*.kriteria.*.kriteria' => ['required', 'string', 'max:10000'],
            'koreksi.*.kriteria.*.poin' => ['required', 'numeric', 'min:0'],
            'koreksi.*.feedback' => ['nullable', 'string', 'max:'.PenilaiUraian::BATAS_FEEDBACK],
        ], $this->pesanValidasiKoreksi('koreksi.*.'));

        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian((int) $guru->id, $ujian);

        $idSah = $this->jawabanUraian($ujian, $kelasDiampuIds)
            ->setEagerLoads([])
            ->pluck('student_answers.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $tersimpan = 0;

        foreach ($data['koreksi'] as $satu) {
            $id = (int) $satu['jawaban_id'];
            if (! in_array($id, $idSah, true)) {
                continue;
            }

            $jawaban = StudentAnswer::query()->find($id);
            if ($jawaban === null) {
                continue;
            }

            $this->penilai->koreksi(
                $jawaban,
                $guru,
                $satu['kriteria'] ?? [],
                $satu['feedback'] ?? null,
            );
            $tersimpan++;
        }

        return back()->with('sukses', "{$tersimpan} koreksi tersimpan.");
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
        $filter = $this->filterAntrean($request, $kelasDiampuIds);

        $koreksi = EssayGrading::query()
            ->where('student_answer_id', $jawaban->id)
            ->first();

        $attempt->loadMissing([
            'penempatan.pesertaEvent.student:id,name',
            'penempatan.pesertaEvent.kelas:id,name',
        ]);

        return Inertia::render('Guru/Koreksi/Jawaban', [
            'ujian' => $this->identitas($ujian),
            'siswa' => [
                'nama' => $attempt->penempatan?->pesertaEvent?->student?->name,
                'kelas' => $attempt->penempatan?->pesertaEvent?->kelas?->name,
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
            // Antrean berikutnya mengikuti filter kelas & status yang sedang aktif.
            'berikutnya' => $this->berikutnya($ujian, $jawaban, $filter['kelas_ids'], $filter['status']),
            'filter' => [
                'kelas' => $filter['kelas'],
                'status' => $filter['status'],
            ],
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
        $filter = $this->filterAntrean($request, $kelasDiampuIds);

        $data = $request->validate([
            'kriteria' => ['array'],
            'kriteria.*.kriteria' => ['required', 'string', 'max:10000'],
            'kriteria.*.poin' => ['required', 'numeric', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:'.PenilaiUraian::BATAS_FEEDBACK],
        ], $this->pesanValidasiKoreksi());

        $this->penilai->koreksi(
            $jawaban,
            $request->user(),
            $data['kriteria'] ?? [],
            $data['feedback'] ?? null,
        );

        $berikutnya = $this->berikutnya($ujian, $jawaban, $filter['kelas_ids'], $filter['status']);
        $statusEksplisit = trim((string) ($request->query('status', $request->input('status', ''))));
        $queryFilter = array_filter([
            'kelas' => $filter['kelas'] !== '' ? $filter['kelas'] : null,
            'status' => in_array($statusEksplisit, ['belum', 'sudah', 'semua'], true) ? $statusEksplisit : null,
        ]);

        return $berikutnya === null
            ? redirect()
                ->route('guru.koreksi.ujian', ['ujian' => $ujian->id, ...$queryFilter])
                ->with('sukses', 'Seluruh uraian pada filter ini sudah dikoreksi.')
            : redirect()
                ->route('guru.koreksi.jawaban', ['jawaban' => $berikutnya, ...$queryFilter])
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
            ->setEagerLoads([])
            ->whereIn('student_answers.id', array_map('intval', $data['jawaban']))
            ->orderBy('student_answers.id')
            ->pluck('student_answers.id')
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
            'koreksi.*.kriteria.*.kriteria' => ['required', 'string', 'max:10000'],
            'koreksi.*.kriteria.*.poin' => ['required', 'numeric', 'min:0'],
            'koreksi.*.feedback' => ['nullable', 'string', 'max:'.PenilaiUraian::BATAS_FEEDBACK],
        ], $this->pesanValidasiKoreksi('koreksi.*.'));

        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian((int) $guru->id, $ujian);

        // Id yang SAH dibatasi ke jawaban uraian ujian dan kelas yang diampu guru ini. Tanpa penyaringan
        // ini, kiriman yang mengarang id jawaban ujian/kelas lain akan tersimpan
        // lewat jalur yang tidak memeriksa kepemilikannya.
        $idSah = $this->jawabanUraian($ujian, $kelasDiampuIds)
            ->setEagerLoads([])
            ->pluck('student_answers.id')
            ->map(fn ($id) => (int) $id)
            ->all();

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
        $query = StudentAnswer::query()
            ->join('attempt_questions', function ($join): void {
                $join->on('attempt_questions.id', '=', 'student_answers.attempt_question_id')
                    ->on('attempt_questions.school_id', '=', 'student_answers.school_id');
            })
            ->join('exam_questions', function ($join): void {
                $join->on('exam_questions.id', '=', 'attempt_questions.exam_question_id')
                    ->on('exam_questions.school_id', '=', 'attempt_questions.school_id');
            })
            ->where('exam_questions.exam_id', $ujian->id)
            ->where('exam_questions.jenis', 'uraian')
            ->select('student_answers.*')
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
            ]);

        if ($kelasIds !== null) {
            if ($kelasIds === []) {
                return $query->whereRaw('1 = 0');
            }

            $query
                ->join('exam_attempts', function ($join): void {
                    $join->on('exam_attempts.id', '=', 'attempt_questions.exam_attempt_id')
                        ->on('exam_attempts.school_id', '=', 'attempt_questions.school_id');
                })
                ->join('exam_participants', function ($join): void {
                    $join->on('exam_participants.id', '=', 'exam_attempts.exam_participant_id')
                        ->on('exam_participants.school_id', '=', 'exam_attempts.school_id');
                })
                ->join('event_participants', function ($join): void {
                    $join->on('event_participants.id', '=', 'exam_participants.event_participant_id')
                        ->on('event_participants.school_id', '=', 'exam_participants.school_id');
                })
                ->whereIn('event_participants.class_id', $kelasIds);
        }

        return $query;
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
     * Daftar ID kelas diampu guru untuk satu ujian.
     *
     * @return array<int, int>
     */
    private function kelasDiampuIdsUntukUjian(int $guruId, Exam $ujian): array
    {
        return AmpuanKelasGuru::untukUjianIds($guruId, $ujian);
    }

    /**
     * Daftar kelas diampu guru untuk satu ujian, dipakai penyaring pada laman antrean ujian.
     *
     * @return array<int, array{id: string, label: string}>
     */
    private function kelasDiampuUntukUjian(int $guruId, Exam $ujian): array
    {
        return AmpuanKelasGuru::opsiKelasUjian($guruId, $ujian);
    }

    /**
     * Pastikan jawaban yang dibuka/dikoreksi milik kelas yang diampu guru pada ujian ini.
     *
     * @return array<int, int>
     */
    private function pastikanKelasDiampu(int $guruId, Exam $ujian, StudentAnswer $jawaban): array
    {
        $kelasDiampuIds = $this->kelasDiampuIdsUntukUjian($guruId, $ujian);
        // `student_id` wajib ikut terpilih agar `loadMissing('...pesertaEvent.student:id,name')` di `jawaban()` tidak kehilangan nama siswa.
        $jawaban->loadMissing('butir.attempt.penempatan.pesertaEvent:id,student_id,class_id');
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
     * Pesan validasi berbahasa Indonesia agar galat koreksi jelas menyebutkan kolomnya.
     *
     * @return array<string, string>
     */
    private function pesanValidasiKoreksi(string $awalan = ''): array
    {
        return [
            "{$awalan}kriteria.*.kriteria.required" => 'Nama kriteria rubrik wajib diisi.',
            "{$awalan}kriteria.*.kriteria.max" => 'Teks kriteria rubrik melebihi batas 10.000 karakter.',
            "{$awalan}kriteria.*.poin.required" => 'Poin kriteria wajib diisi.',
            "{$awalan}kriteria.*.poin.numeric" => 'Poin kriteria harus berupa angka.',
            "{$awalan}kriteria.*.poin.min" => 'Poin kriteria tidak boleh kurang dari 0.',
            "{$awalan}feedback.max" => 'Catatan untuk siswa maksimal '.PenilaiUraian::BATAS_FEEDBACK.' karakter.',
        ];
    }

    /**
     * Ambil filter kelas & status dari permintaan agar urutan `berikutnya()` tetap
     * mengikuti kelas/tab yang sedang disaring Guru.
     *
     * @param  array<int, int>  $kelasDiampuIds
     * @return array{kelas: string, status: string, kelas_ids: array<int, int>}
     */
    private function filterAntrean(Request $request, array $kelasDiampuIds): array
    {
        $kelasParam = trim((string) $request->query('kelas', $request->input('kelas', '')));
        $kelasId = ctype_digit($kelasParam) && (int) $kelasParam > 0 ? (int) $kelasParam : null;
        $kelasValid = $kelasId !== null && in_array($kelasId, $kelasDiampuIds, true);

        $statusRaw = trim((string) $request->query('status', $request->input('status', 'belum')));
        $status = in_array($statusRaw, ['belum', 'sudah', 'semua'], true) ? $statusRaw : 'belum';

        return [
            'kelas' => $kelasValid ? (string) $kelasId : '',
            'status' => $status,
            'kelas_ids' => $kelasValid ? [$kelasId] : $kelasDiampuIds,
        ];
    }

    /**
     * Jawaban uraian berikutnya sesuai filter kelas & status yang sedang aktif.
     *
     * @param  array<int, int>|null  $kelasIds
     */
    private function berikutnya(Exam $ujian, StudentAnswer $sekarang, ?array $kelasIds = null, string $status = 'belum'): ?int
    {
        if ($kelasIds === []) {
            return null;
        }

        $kueri = $this->jawabanUraian($ujian, $kelasIds)
            ->setEagerLoads([])
            ->leftJoin('essay_gradings', function ($join): void {
                $join->on('essay_gradings.student_answer_id', '=', 'student_answers.id')
                    ->on('essay_gradings.school_id', '=', 'student_answers.school_id');
            })
            ->where('student_answers.id', '!=', $sekarang->id);

        if ($status === 'sudah') {
            $kueri->whereNotNull('essay_gradings.id');
        } elseif ($status !== 'semua') {
            $kueri->whereNull('essay_gradings.id');
        }

        $lanjut = (clone $kueri)
            ->where('student_answers.id', '>', $sekarang->id)
            ->orderBy('student_answers.id')
            ->value('student_answers.id');

        if ($lanjut !== null) {
            return (int) $lanjut;
        }

        // Bila tidak ada yang lebih besar, mulai dari awal antrean -
        // jawaban yang dilewati Guru tetap bisa dikoreksi tanpa kembali
        // ke daftar.
        $awal = (clone $kueri)
            ->orderBy('student_answers.id')
            ->value('student_answers.id');

        return $awal === null ? null : (int) $awal;
    }
}
