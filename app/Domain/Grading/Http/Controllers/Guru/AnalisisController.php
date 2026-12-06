<?php

namespace App\Domain\Grading\Http\Controllers\Guru;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Support\RingkasJawaban;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Grading\Jobs\HitungUlangAnalisisUjian;
use App\Domain\Grading\Models\ExamResult;
use App\Domain\Grading\Models\QuestionAnalysis;
use App\Domain\Grading\Services\DeteksiKemiripanKursi;
use App\Domain\Grading\Services\PenghitungAnalisis;
use App\Domain\Grading\Support\AmpuanKelasGuru;
use App\Domain\Grading\Support\UjianGuru;
use App\Support\Cetak\KopSekolah;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Analisis butir - wireframe-peran.html plate 08.
 *
 * Seluruh angka (persen benar, daya beda, putusan, telemetri durasi, opsi
 * mati, dan kemiripan kursi) disaring hanya dari kelas-kelas yang benar-benar
 * diampu Guru pada ujian tersebut (`AmpuanKelasGuru`).
 */
class AnalisisController
{
    public function __construct(
        private readonly PenghitungAnalisis $analisis,
        private readonly DeteksiKemiripanKursi $kemiripan,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('koreksi');

        $user = $request->user();
        $daftar = UjianGuru::untuk($user->id)->orderByDesc('id')->get();
        $kelasPerUjian = AmpuanKelasGuru::petaUntukUjianBanyak((int) $user->id, $daftar);

        $daftar = $daftar
            ->filter(fn (Exam $satu) => ($kelasPerUjian[$satu->id] ?? []) !== [])
            ->values();

        $semuaKelasIds = collect($kelasPerUjian)->flatten()->unique()->values()->all();
        $infoKelas = $semuaKelasIds === []
            ? collect()
            : SchoolClass::query()
                ->whereIn('id', $semuaKelasIds)
                ->get(['id', 'name', 'grade_level'])
                ->keyBy('id');

        $ujianIds = $daftar->pluck('id')->all();
        $soalPerUjian = $ujianIds === []
            ? collect()
            : ExamQuestion::query()
                ->whereIn('exam_id', $ujianIds)
                ->get(['id', 'exam_id', 'jenis', 'grade_level'])
                ->groupBy('exam_id');

        $adaHasilPerUjian = $this->ujianYangPunyaHasil($ujianIds, $kelasPerUjian);
        $totalDianalisis = 0;

        $barisUjian = $daftar->map(function (Exam $satu) use ($kelasPerUjian, $infoKelas, $soalPerUjian, $adaHasilPerUjian, &$totalDianalisis) {
            $kelasIds = $kelasPerUjian[$satu->id] ?? [];
            $kelasNama = collect($kelasIds)
                ->map(fn (int $id) => $infoKelas->get($id)?->name)
                ->filter()
                ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();

            $soalCocok = $this->saringButirUntukKelas(
                $soalPerUjian->get($satu->id, collect()),
                $kelasIds,
                $infoKelas,
            );

            $dianalisis = ($adaHasilPerUjian[$satu->id] ?? false)
                ? $soalCocok->filter(fn (ExamQuestion $q) => ! $q->perluKoreksiManual())->count()
                : 0;

            $totalDianalisis += $dianalisis;

            return [
                'ujian_id' => $satu->id,
                'mapel' => $satu->subject?->name,
                'judul' => $satu->title,
                'event' => $satu->event?->name,
                'kelas_label' => $kelasNama !== [] ? implode(', ', $kelasNama) : null,
                'butir' => $soalCocok->count(),
                'dianalisis' => $dianalisis,
            ];
        })->all();

        return Inertia::render('Guru/Analisis/Index', [
            'ujian' => $barisUjian,
            'ada_analisis' => $totalDianalisis > 0,
        ]);
    }

    public function ujian(Request $request, Exam $ujian): Response
    {
        Gate::authorize('koreksi');

        $guru = $request->user();
        $ujian = UjianGuru::satu($guru->id, $ujian->id);
        $kelasDiampuIds = AmpuanKelasGuru::untukUjianIds((int) $guru->id, $ujian);
        $kelas = $request->query('kelas');
        $kelas = is_string($kelas) && $kelas !== '' ? $kelas : '';

        $kelasDipilihIds = $kelas !== ''
            ? array_values(array_intersect($kelasDiampuIds, [(int) $kelas]))
            : $kelasDiampuIds;

        return Inertia::render('Guru/Analisis/Ujian', [
            ...$this->siapkanDataUjian($ujian, $kelasDipilihIds),
            'filter' => ['kelas' => $kelas],
            'kelas' => AmpuanKelasGuru::opsiKelasUjian((int) $guru->id, $ujian),
        ]);
    }

    public function unduh(Request $request, Exam $ujian): HttpResponse
    {
        Gate::authorize('koreksi');

        $guru = $request->user();
        $ujian = UjianGuru::satu($guru->id, $ujian->id);
        $kelasDiampuIds = AmpuanKelasGuru::untukUjianIds((int) $guru->id, $ujian);
        $kelas = $request->query('kelas');
        $kelas = is_string($kelas) && $kelas !== '' ? $kelas : '';

        $kelasDipilihIds = $kelas !== ''
            ? array_values(array_intersect($kelasDiampuIds, [(int) $kelas]))
            : $kelasDiampuIds;

        $data = $this->siapkanDataUjian($ujian, $kelasDipilihIds);
        $sekolah = KopSekolah::dari($guru->school);

        $namaBerkas = 'analisis-'.str($ujian->code ?: $ujian->title)->slug().'.pdf';

        return Pdf::loadView('laporan.analisis', [
            'sekolah' => $sekolah,
            'ujian' => $data['ujian'],
            'baris' => $data['baris'],
            'kemiripan' => $data['kemiripan_kursi'],
        ])->setPaper('a4', 'landscape')->download($namaBerkas);
    }

    /**
     * @param  array<int, int>  $kelasDipilihIds
     * @return array<string, mixed>
     */
    private function siapkanDataUjian(Exam $ujian, array $kelasDipilihIds): array
    {
        $sortedKelas = $kelasDipilihIds;
        sort($sortedKelas);
        $versi = (int) Cache::get("analisis_ujian_ver:{$ujian->id}", 1);
        $kunciCache = "analisis_ujian:{$ujian->id}:v{$versi}:".md5(implode(',', $sortedKelas));

        $tersimpan = Cache::get($kunciCache);

        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $data = $this->rakitDataUjian($ujian, $kelasDipilihIds);

        if ($data['ada_analisis']) {
            Cache::put($kunciCache, $data, now()->addMinutes(10));
        }

        return $data;
    }

    /**
     * @param  array<int, int>  $kelasDipilihIds
     * @return array<string, mixed>
     */
    private function rakitDataUjian(Exam $ujian, array $kelasDipilihIds): array
    {
        $infoKelas = $kelasDipilihIds === []
            ? collect()
            : SchoolClass::query()
                ->whereIn('id', $kelasDipilihIds)
                ->get(['id', 'name', 'grade_level'])
                ->keyBy('id');

        $soalDaftar = $this->saringButirUntukKelas(
            ExamQuestion::query()
                ->where('exam_id', $ujian->id)
                ->orderBy('position')
                ->get(),
            $kelasDipilihIds,
            $infoKelas,
        );

        $hasilKelas = $this->analisis->analisisUntukKelas($ujian->id, $kelasDipilihIds, $soalDaftar);
        $analisis = $hasilKelas['analisis'];
        $attemptIds = $hasilKelas['attempt_ids'];

        $butirIds = $soalDaftar->pluck('id')->all();
        $durasiPerButir = [];
        $opsiTerpilihPerButir = [];

        if ($attemptIds !== [] && $butirIds !== []) {
            $durasiPerButir = DB::table('attempt_questions')
                ->whereIn('exam_question_id', $butirIds)
                ->whereIn('exam_attempt_id', $attemptIds)
                ->where('durasi_detik', '>', 0)
                ->selectRaw('exam_question_id, ROUND(AVG(durasi_detik)) as rata_durasi')
                ->groupBy('exam_question_id')
                ->pluck('rata_durasi', 'exam_question_id')
                ->all();

            $pgIds = $soalDaftar
                ->filter(fn (ExamQuestion $b) => $b->jenis->value === 'pilihan_ganda')
                ->pluck('id')
                ->all();

            if ($pgIds !== []) {
                $driver = DB::connection()->getDriverName();

                if ($driver === 'mysql' || $driver === 'mariadb') {
                    $opsiRows = DB::table('attempt_questions as aq')
                        ->join('student_answers as sa', 'sa.attempt_question_id', '=', 'aq.id')
                        ->whereIn('aq.exam_question_id', $pgIds)
                        ->whereIn('aq.exam_attempt_id', $attemptIds)
                        ->whereNotNull('sa.answer_json')
                        ->selectRaw("DISTINCT aq.exam_question_id, JSON_UNQUOTE(JSON_EXTRACT(sa.answer_json, '$.opsi[0]')) as dipilih")
                        ->get();

                    foreach ($opsiRows as $row) {
                        if ($row->dipilih !== null && $row->dipilih !== '' && $row->dipilih !== 'null') {
                            $opsiTerpilihPerButir[(int) $row->exam_question_id][(string) $row->dipilih] = true;
                        }
                    }
                } else {
                    $opsiCursor = DB::table('attempt_questions as aq')
                        ->join('student_answers as sa', 'sa.attempt_question_id', '=', 'aq.id')
                        ->whereIn('aq.exam_question_id', $pgIds)
                        ->whereIn('aq.exam_attempt_id', $attemptIds)
                        ->whereNotNull('sa.answer_json')
                        ->select(['aq.exam_question_id', 'sa.answer_json'])
                        ->cursor();

                    foreach ($opsiCursor as $row) {
                        $json = is_string($row->answer_json)
                            ? json_decode($row->answer_json, true)
                            : $row->answer_json;
                        $dipilih = $json['opsi'][0] ?? null;

                        if ($dipilih !== null && $dipilih !== '') {
                            $opsiTerpilihPerButir[(int) $row->exam_question_id][(string) $dipilih] = true;
                        }
                    }
                }
            }
        }

        $ringkas = new RingkasJawaban;

        $baris = $soalDaftar->map(function (ExamQuestion $butir) use ($analisis, $durasiPerButir, $opsiTerpilihPerButir, $ringkas) {
            $a = $analisis->get($butir->id);
            $rataDurasi = isset($durasiPerButir[$butir->id]) ? (int) $durasiPerButir[$butir->id] : null;

            $opsiMati = [];
            $terpilih = $opsiTerpilihPerButir[$butir->id] ?? [];
            if ($butir->jenis->value === 'pilihan_ganda' && is_array($butir->opsi_json) && $terpilih !== []) {
                foreach ($butir->opsi_json as $o) {
                    $k = $o['kunci'] ?? $o['option_key'] ?? null;
                    if ($k !== null && ! isset($terpilih[(string) $k])) {
                        $opsiMati[] = (string) $k;
                    }
                }
            }

            $persen = $a === null ? null : (float) $a['percent_correct'];
            $kuadran = null;
            if ($rataDurasi !== null && $persen !== null) {
                $cepat = $rataDurasi <= 45;
                $benarTinggi = $persen >= 60;
                $kuadran = match (true) {
                    $cepat && $benarTinggi => 'Cepat & Benar',
                    ! $cepat && ! $benarTinggi => 'Lama & Salah',
                    $cepat && ! $benarTinggi => 'Cepat & Salah',
                    default => 'Lama & Benar',
                };
            }

            $dayaBeda = $a['discrimination'] ?? null;
            $kunciRingkas = $ringkas->kunci($butir->jenis, $butir->kunci_json, $butir->butir_json);

            return [
                'butir_id' => $butir->id,
                'nomor' => $butir->position,
                'judul' => $butir->judul,
                'soal' => $this->teksSoal($butir->soal_json),
                'opsi' => $this->opsiSoal($butir->opsi_json),
                'kunci' => $this->formatKunciTeks($kunciRingkas),
                'kunci_opsi' => $kunciRingkas['dipilih'] ?? [],
                'jenis' => $butir->jenis->value,
                'jenis_label' => $butir->jenis->label(),
                'bobot' => $butir->bobotBerlaku(),
                'dijawab' => $a['answered_count'] ?? null,
                'benar' => $a['correct_count'] ?? null,
                'salah' => $a === null ? null : max(0, (int) $a['answered_count'] - (int) $a['correct_count']),
                'persen_benar' => $persen,
                'daya_beda' => $dayaBeda,
                'putusan' => $a['verdict'] ?? null,
                'putusan_nada' => $a['nada'] ?? null,
                'penjelasan' => $this->penjelasanPutusan(
                    $a['verdict'] ?? null,
                    $persen,
                    $dayaBeda === null ? null : (float) $dayaBeda,
                    $opsiMati,
                ),
                'rata_durasi_detik' => $rataDurasi,
                'kuadran' => $kuadran,
                'opsi_mati' => $opsiMati,
            ];
        });

        $kelasNama = $infoKelas->pluck('name')->filter()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [
            'ujian' => [
                'id' => $ujian->id,
                'judul' => $ujian->title,
                'kode' => $ujian->code,
                'mapel' => $ujian->subject?->name,
                'event' => $ujian->event?->name,
                'kelas_label' => $kelasNama !== [] ? implode(', ', $kelasNama) : null,
            ],
            'baris' => $baris->all(),
            'ada_analisis' => $analisis->isNotEmpty(),
            'kemiripan_kursi' => $this->kemiripan->untukUjian($ujian->id, $kelasDipilihIds),
            'ambang' => [
                'mudah' => QuestionAnalysis::MUDAH_DI_ATAS,
                'sulit' => QuestionAnalysis::SULIT_DI_BAWAH,
                'daya_beda' => QuestionAnalysis::DAYA_BEDA_MINIMAL,
                'minimal_peserta' => PenghitungAnalisis::MINIMAL_PESERTA,
            ],
        ];
    }

    /**
     * Hitung ulang seluruh butir satu ujian.
     */
    public function hitungUlang(Request $request, Exam $ujian): RedirectResponse
    {
        Gate::authorize('koreksi');

        $ujian = UjianGuru::satu($request->user()->id, $ujian->id);

        if (! ExamQuestion::query()->where('exam_id', $ujian->id)->exists()) {
            return back()->with('sukses', 'Ujian ini belum punya butir untuk dianalisis.');
        }

        HitungUlangAnalisisUjian::dispatch((int) $ujian->school_id, (int) $ujian->id);

        return back()->with(
            'sukses',
            'Penghitungan ulang analisis butir dimasukkan ke antrean. Muat ulang halaman beberapa saat lagi.',
        );
    }

    /**
     * Cek ujian mana saja yang sudah memiliki minimal satu hasil siswa dari kelas yang diampu.
     *
     * @param  array<int, int>  $ujianIds
     * @param  array<int, array<int, int>>  $kelasPerUjian
     * @return array<int, bool>
     */
    private function ujianYangPunyaHasil(array $ujianIds, array $kelasPerUjian): array
    {
        if ($ujianIds === []) {
            return [];
        }

        $baris = ExamResult::query()
            ->join('exam_attempts as a', 'a.id', '=', 'exam_results.exam_attempt_id')
            ->join('exam_participants as ep', 'ep.id', '=', 'a.exam_participant_id')
            ->join('event_participants as evp', 'evp.id', '=', 'ep.event_participant_id')
            ->whereIn('ep.exam_id', $ujianIds)
            ->whereIn('a.status', [
                ExamAttempt::STATUS_DIKIRIM,
                ExamAttempt::STATUS_KEDALUWARSA,
                ExamAttempt::STATUS_DIKUNCI,
            ])
            ->where(function ($w) use ($ujianIds, $kelasPerUjian): void {
                foreach ($ujianIds as $examId) {
                    $classIds = $kelasPerUjian[$examId] ?? [];

                    $w->orWhere(function ($sub) use ($examId, $classIds): void {
                        $sub->where('ep.exam_id', $examId)
                            ->whereIn('evp.class_id', $classIds);
                    });
                }
            })
            ->groupBy('ep.exam_id')
            ->selectRaw('ep.exam_id as ujian_id')
            ->pluck('ujian_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $hasil = [];

        foreach ($ujianIds as $id) {
            $hasil[$id] = $baris->has($id);
        }

        return $hasil;
    }

    /**
     * Saring butir soal agar pada ujian gabungan lintas tingkat, hanya butir milik
     * tingkat kelas yang diampu guru (atau butir tanpa penanda tingkat) yang tampil.
     *
     * @param  Collection<int, ExamQuestion>  $soalDaftar
     * @param  array<int, int>  $kelasIds
     * @param  Collection<int, SchoolClass>  $infoKelas
     * @return Collection<int, ExamQuestion>
     */
    private function saringButirUntukKelas(Collection $soalDaftar, array $kelasIds, Collection $infoKelas): Collection
    {
        if ($soalDaftar->isEmpty() || $kelasIds === []) {
            return $soalDaftar;
        }

        $tingkatDiampu = collect($kelasIds)
            ->map(fn (int $id) => $infoKelas->get($id)?->grade_level)
            ->map(fn ($t) => blank($t) ? null : trim((string) $t))
            ->filter()
            ->unique()
            ->values();

        if ($tingkatDiampu->isEmpty()) {
            return $soalDaftar;
        }

        $adaCocokTingkat = $soalDaftar->contains(
            fn (ExamQuestion $q) => $q->grade_level !== null && $tingkatDiampu->contains(trim((string) $q->grade_level)),
        );

        if (! $adaCocokTingkat) {
            return $soalDaftar;
        }

        return $soalDaftar
            ->filter(fn (ExamQuestion $q) => $q->grade_level === null || $tingkatDiampu->contains(trim((string) $q->grade_level)))
            ->values();
    }

    /** @param  array<string, mixed>|null  $isi */
    private function teksSoal(?array $isi): ?string
    {
        $teks = $isi['teks'] ?? null;

        return is_string($teks) && trim($teks) !== '' ? trim($teks) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $opsi
     * @return array<string, string>
     */
    private function opsiSoal(?array $opsi): array
    {
        if (! is_array($opsi)) {
            return [];
        }

        $peta = [];

        foreach ($opsi as $satu) {
            if (! is_array($satu)) {
                continue;
            }

            $kunci = $satu['kunci'] ?? $satu['option_key'] ?? null;

            if ($kunci === null) {
                continue;
            }

            $isi = $satu['teks'] ?? null;

            if (is_array($isi)) {
                $isi = $isi['teks'] ?? null;
            }

            $peta[(string) $kunci] = is_string($isi) ? trim($isi) : '';
        }

        return $peta;
    }

    /** @param  array<string, mixed>  $kunci */
    private function formatKunciTeks(array $kunci): ?string
    {
        if (! empty($kunci['dipilih']) && is_array($kunci['dipilih'])) {
            return implode(', ', $kunci['dipilih']);
        }

        if (is_string($kunci['teks'] ?? null) && trim($kunci['teks']) !== '') {
            return trim($kunci['teks']);
        }

        if (! empty($kunci['rumpang']) && is_array($kunci['rumpang'])) {
            return implode(' · ', $kunci['rumpang']);
        }

        if (isset($kunci['angka']) && $kunci['angka'] !== null) {
            return (string) $kunci['angka'];
        }

        if (is_string($kunci['uraian'] ?? null) && trim($kunci['uraian']) !== '') {
            return trim($kunci['uraian']);
        }

        return null;
    }

    /**
     * Penjelasan rinci mengenai alasan putusan kualitas butir agar Guru mudah
     * memahami tindakan lanjutan untuk tiap soal.
     *
     * @param  array<int, string>  $opsiMati
     */
    private function penjelasanPutusan(
        ?string $putusan,
        ?float $persenBenar,
        ?float $dayaBeda,
        array $opsiMati,
    ): string {
        if ($putusan === null || $persenBenar === null) {
            return 'Belum dianalisis. Klik "Hitung ulang" setelah siswa mengumpulkan jawaban.';
        }

        $persenTeks = number_format($persenBenar, 1, ',', '.').'%';
        $dbTeks = $dayaBeda === null
            ? 'belum dihitung (peserta di bawah batas minimal)'
            : number_format($dayaBeda, 2, ',', '.');

        $inti = match ($putusan) {
            QuestionAnalysis::PUTUSAN_PERIKSA_KUNCI => $dayaBeda !== null && $dayaBeda < 0
                ? "Daya beda bernilai negatif ({$dbTeks}): siswa bernilai tinggi justru lebih banyak menjawab salah dibanding siswa bernilai rendah, sedangkan tingkat benar {$persenTeks}. Ini indikasi kuat kunci jawaban tertukar atau soal bermakna ganda."
                : "Daya beda rendah ({$dbTeks}, di bawah ambang minimal ".number_format(QuestionAnalysis::DAYA_BEDA_MINIMAL, 2, ',', '.').") dengan tingkat benar {$persenTeks}: butir ini belum mampu membedakan siswa yang menguasai materi dan yang belum. Periksa kembali kejelasan soal, pengecoh, atau kunci jawaban.",
            QuestionAnalysis::PUTUSAN_TERLALU_MUDAH => "Tingkat benar {$persenTeks} (melebihi ambang ".QuestionAnalysis::MUDAH_DI_ATAS.'%) dengan daya beda '.$dbTeks.': hampir seluruh siswa menjawab benar sehingga soal kurang menantang.',
            QuestionAnalysis::PUTUSAN_SULIT => "Tingkat benar {$persenTeks} (di bawah ambang ".QuestionAnalysis::SULIT_DI_BAWAH.'%) dengan daya beda '.$dbTeks.': mayoritas siswa kesulitan menjawab benar. Evaluasi apakah soal terlalu sukar atau materi belum merata.',
            default => $dayaBeda === null
                ? "Tingkat benar {$persenTeks} berada pada rentang ideal (".QuestionAnalysis::SULIT_DI_BAWAH.'%–'.QuestionAnalysis::MUDAH_DI_ATAS.'%). Daya beda belum dihitung karena jumlah peserta belum mencukupi.'
                : "Tingkat kesulitan seimbang ({$persenTeks} benar, rentang ideal ".QuestionAnalysis::SULIT_DI_BAWAH.'%–'.QuestionAnalysis::MUDAH_DI_ATAS."%) dan daya beda baik ({$dbTeks} ≥ ".number_format(QuestionAnalysis::DAYA_BEDA_MINIMAL, 2, ',', '.').'): butir ini efektif membedakan pemahaman siswa.',
        };

        if ($opsiMati !== []) {
            $inti .= ' Opsi '.implode(', ', $opsiMati).' tidak dipilih sama sekali oleh siswa (pengecoh pasif).';
        }

        return $inti;
    }
}
