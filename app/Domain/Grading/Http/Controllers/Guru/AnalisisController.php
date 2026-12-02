<?php

namespace App\Domain\Grading\Http\Controllers\Guru;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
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

        $telemetri = $attemptIds === []
            ? collect()
            : AttemptQuestion::query()
                ->whereIn('exam_question_id', $soalDaftar->pluck('id')->all())
                ->whereIn('exam_attempt_id', $attemptIds)
                ->with('jawaban:id,attempt_question_id,answer_json')
                ->get()
                ->groupBy('exam_question_id');

        $baris = $soalDaftar->map(function (ExamQuestion $butir) use ($analisis, $telemetri) {
            $a = $analisis->get($butir->id);
            $rekaman = $telemetri->get($butir->id, collect());
            $durasiPositif = $rekaman->pluck('durasi_detik')->filter(fn ($d) => (int) $d > 0);
            $rataDurasi = $durasiPositif->isEmpty() ? null : (int) round($durasiPositif->avg());

            $opsiMati = [];
            if ($butir->jenis->value === 'pilihan_ganda' && is_array($butir->opsi_json) && $rekaman->isNotEmpty()) {
                $terpilih = $rekaman
                    ->map(fn (AttemptQuestion $aq) => $aq->jawaban?->answer_json['opsi'][0] ?? null)
                    ->filter()
                    ->flip();

                foreach ($butir->opsi_json as $o) {
                    $k = $o['kunci'] ?? $o['option_key'] ?? null;
                    if ($k !== null && ! $terpilih->has($k)) {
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

            return [
                'butir_id' => $butir->id,
                'nomor' => $butir->position,
                'judul' => $butir->judul,
                'jenis' => $butir->jenis->value,
                'jenis_label' => $butir->jenis->label(),
                'bobot' => $butir->bobotBerlaku(),
                'dijawab' => $a['answered_count'] ?? null,
                'benar' => $a['correct_count'] ?? null,
                'salah' => $a === null ? null : max(0, (int) $a['answered_count'] - (int) $a['correct_count']),
                'persen_benar' => $persen,
                'daya_beda' => $a['discrimination'] ?? null,
                'putusan' => $a['verdict'] ?? null,
                'putusan_nada' => $a['nada'] ?? null,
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

        $jumlah = $this->analisis->hitungUlang($ujian->id);

        return back()->with('sukses', $jumlah === 0
            ? 'Ujian ini belum punya butir untuk dianalisis.'
            : "Analisis {$jumlah} butir dihitung ulang.");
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
}
