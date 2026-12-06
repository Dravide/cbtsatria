<?php

namespace App\Domain\Grading\Services;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Grading\Models\ExamResult;
use App\Domain\Grading\Models\QuestionAnalysis;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Analisis butir - PRD §13.6, wireframe plate 08.
 *
 * =====================================================================
 * Dua angka, dan yang kedua yang membuat pekerjaan ini layak disimpan
 * =====================================================================
 *
 *   persen benar   berapa bagian peserta yang menjawab benar.
 *   daya beda      apakah butir ini membedakan siswa kuat dari siswa lemah.
 *
 * Yang pertama mudah. Yang kedua menuntut seluruh peserta diurutkan
 * berdasarkan nilai lebih dulu, lalu kelompok atas dan kelompok bawah
 * dibandingkan - untuk SETIAP butir. Itu pekerjaan yang tumbuh dengan
 * kuadrat peserta kali butir, dan karena itu hasilnya disimpan
 * (`question_analyses`) alih-alih dihitung setiap kali laman dibuka.
 *
 * =====================================================================
 * Kelompok atas dan bawah: 27% paling atas dan 27% paling bawah
 * =====================================================================
 * Angka 27% bukan pilihan kami - ia bentuk yang dipakai ujian sekolah pada
 * umumnya, dan berasal dari titik di mana pemisahan kelompok puncak dan
 * dasar paling stabil. Yang penting bukan angkanya, melainkan bahwa ia ADA
 * di satu tempat: dua laporan dengan dua definisi kelompok akan menghasilkan
 * dua daya beda untuk butir yang sama.
 *
 * Ujian dengan peserta kurang dari 10 orang tidak punya kelompok yang
 * bermakna. Untuk itu besarannya adalah `max(1, ceil(27%))`, dan daya beda
 * yang lahir dari 2 peserta diberi `null` - bukan angka yang terlihat
 * meyakinkan padahal dihitung dari dua orang.
 *
 * =====================================================================
 * `null` berarti "tidak bisa dihitung", bukan nol
 * =====================================================================
 * Butir yang dijawab satu orang pun tidak punya daya beda. Menyimpannya
 * sebagai 0 membuatnya masuk kategori "periksa kunci" dan memunculkan
 * peringatan merah untuk soal yang hanya belum banyak dikerjakan.
 */
class PenghitungAnalisis
{
    /** Bagian peserta di kelompok atas dan bawah. */
    public const PECAHAN_KELOMPOK = 0.27;

    /** Di bawah jumlah peserta ini, daya beda tidak dihitung. */
    public const MINIMAL_PESERTA = 10;

    /**
     * Hitung ulang analisis seluruh butir satu ujian.
     *
     * @return int Jumlah butir yang dianalisis.
     */
    public function hitungUlang(int $examId): int
    {
        $butir = ExamQuestion::query()
            ->where('exam_id', $examId)
            ->orderBy('position')
            ->get();

        if ($butir->isEmpty()) {
            return 0;
        }

        $peringkat = $this->susunPeringkat($examId);
        $hasil = $this->hitungDataButir($butir, $peringkat);

        $hasilHitung = DB::transaction(function () use ($butir, $hasil) {
            foreach ($butir as $satu) {
                $baris = $hasil->get($satu->id);

                if ($baris === null) {
                    continue;
                }

                $analisis = QuestionAnalysis::query()
                    ->where('exam_question_id', $satu->id)
                    ->first() ?? new QuestionAnalysis;

                $analisis->forceFill([
                    'school_id' => $satu->school_id,
                    'exam_question_id' => $satu->id,
                    'answered_count' => $baris['answered_count'],
                    'correct_count' => $baris['correct_count'],
                    'percent_correct' => $baris['percent_correct'],
                    'discrimination' => $baris['discrimination'],
                    'verdict' => $baris['verdict'],
                    'dihitung_pada' => now(),
                ])->save();
            }

            return $butir->count();
        });

        Cache::increment("analisis_ujian_ver:{$examId}");

        return $hasilHitung;
    }

    /**
     * Hitung analisis butir secara terisolasi hanya untuk kelas-kelas tertentu.
     *
     * @param  array<int, int>  $classIds
     * @param  Collection<int, ExamQuestion>|null  $butir
     * @return array{
     *     analisis: Collection<int, array{
     *         answered_count: int,
     *         correct_count: int,
     *         percent_correct: float,
     *         discrimination: float|null,
     *         verdict: string,
     *         nada: string
     *     }>,
     *     attempt_ids: array<int, int>
     * }
     */
    public function analisisUntukKelas(int $examId, array $classIds, ?Collection $butir = null): array
    {
        if ($classIds === []) {
            return ['analisis' => collect(), 'attempt_ids' => []];
        }

        $butir ??= ExamQuestion::query()
            ->where('exam_id', $examId)
            ->orderBy('position')
            ->get();

        if ($butir->isEmpty()) {
            return ['analisis' => collect(), 'attempt_ids' => []];
        }

        $peringkat = $this->susunPeringkat($examId, $classIds);

        if ($peringkat->isEmpty()) {
            return ['analisis' => collect(), 'attempt_ids' => []];
        }

        return [
            'analisis' => $this->hitungDataButir($butir, $peringkat),
            'attempt_ids' => $peringkat->pluck('exam_attempt_id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /**
     * @param  array<int, int>|null  $classIds
     * @return Collection<int, ExamResult>
     */
    private function susunPeringkat(int $examId, ?array $classIds = null): Collection
    {
        // Nilai setiap attempt, diurutkan. `exam_results` sudah menyimpan
        // persentasenya, jadi tabel inilah sumber urutannya - bukan hitungan
        // ulang yang bisa berbeda dari yang dilihat Guru di plate 07.
        $kueri = ExamResult::query()
            ->join('exam_attempts as a', 'a.id', '=', 'exam_results.exam_attempt_id')
            ->join('exam_participants as p', 'p.id', '=', 'a.exam_participant_id')
            ->where('p.exam_id', $examId)
            ->whereIn('a.status', [
                ExamAttempt::STATUS_DIKIRIM,
                ExamAttempt::STATUS_KEDALUWARSA,
                ExamAttempt::STATUS_DIKUNCI,
            ]);

        if ($classIds !== null) {
            $kueri->join('event_participants as ep', 'ep.id', '=', 'p.event_participant_id')
                ->whereIn('ep.class_id', $classIds);
        }

        return $kueri
            ->orderByDesc('exam_results.final_percentage')
            ->select([
                'exam_results.exam_attempt_id',
                'exam_results.final_percentage',
            ])
            ->get();
    }

    /**
     * @param  Collection<int, ExamQuestion>  $butir
     * @param  Collection<int, ExamResult>  $peringkat
     * @return Collection<int, array{
     *     answered_count: int,
     *     correct_count: int,
     *     percent_correct: float,
     *     discrimination: float|null,
     *     verdict: string,
     *     nada: string
     * }>
     */
    private function hitungDataButir(Collection $butir, Collection $peringkat): Collection
    {
        $jumlahAttempt = $peringkat->count();
        $kelompok = $this->susunKelompok($peringkat);
        $butirIds = $butir->pluck('id')->all();
        $attemptIds = $peringkat->pluck('exam_attempt_id')->all();

        // Streaming kueri ringan tanpa hidrasi model Eloquent untuk mencegah kehabisan memori.
        $jawabanPerButir = [];

        if ($butirIds !== [] && $attemptIds !== []) {
            $barisCursor = DB::table('attempt_questions as aq')
                ->leftJoin('student_answers as sa', 'sa.attempt_question_id', '=', 'aq.id')
                ->whereIn('aq.exam_question_id', $butirIds)
                ->whereIn('aq.exam_attempt_id', $attemptIds)
                ->select([
                    'aq.exam_question_id',
                    'aq.exam_attempt_id',
                    'sa.id as answer_id',
                    'sa.is_correct',
                    'sa.answer_json',
                ])
                ->cursor();

            foreach ($barisCursor as $row) {
                $terjawab = true;

                if ($row->answer_id !== null) {
                    $isi = is_string($row->answer_json)
                        ? json_decode($row->answer_json, true)
                        : $row->answer_json;
                    $terjawab = StudentAnswer::isiTerjawab($isi);
                }

                $jawabanPerButir[(int) $row->exam_question_id][(int) $row->exam_attempt_id] = [
                    'terjawab' => $terjawab,
                    'benar' => (bool) $row->is_correct,
                ];
            }
        }

        $hasil = collect();

        foreach ($butir as $satu) {
            $baris = $this->hitungSatu(
                $satu,
                $jawabanPerButir[$satu->id] ?? [],
                $kelompok,
                $jumlahAttempt,
            );

            if ($baris !== null) {
                $hasil->put($satu->id, $baris);
            }
        }

        return $hasil;
    }

    /**
     * Susun himpunan attempt kelompok atas dan bawah.
     *
     * @param  Collection<int, ExamResult>  $peringkat
     * @return array{atas: array<int, int>, bawah: array<int, int>}
     */
    private function susunKelompok(Collection $peringkat): array
    {
        $jumlah = $peringkat->count();

        if ($jumlah < self::MINIMAL_PESERTA) {
            return ['atas' => [], 'bawah' => []];
        }

        $ambil = (int) max(1, ceil($jumlah * self::PECAHAN_KELOMPOK));
        $id = $peringkat->pluck('exam_attempt_id')->values();

        return [
            'atas' => $id->take($ambil)->all(),
            'bawah' => $id->slice($jumlah - $ambil)->all(),
        ];
    }

    /**
     * Hitung satu butir tanpa menulis ke basis data.
     *
     * @param  array<int, array{terjawab: bool, benar: bool}>  $jawaban
     * @param  array{atas: array<int, int>, bawah: array<int, int>}  $kelompok
     * @return array{
     *     answered_count: int,
     *     correct_count: int,
     *     percent_correct: float,
     *     discrimination: float|null,
     *     verdict: string,
     *     nada: string
     * }|null
     */
    private function hitungSatu(
        ExamQuestion $butir,
        array $jawaban,
        array $kelompok,
        int $jumlahAttempt,
    ): ?array {
        // Butir URAIAN tidak punya `is_correct` yang bisa dijumlahkan - nilai
        // uraian bersifat parsial, dan "benar" bukan pertanyaan yang bisa
        // dijawab. Menganalisisnya dengan rumus yang sama akan menghasilkan
        // persen benar yang selalu nol dan putusan "sulit" untuk setiap soal
        // uraian, yang menyesatkan Guru yang membacanya.
        if ($butir->perluKoreksiManual()) {
            return null;
        }

        $jumlahTerjawab = 0;
        $jumlahBenar = 0;

        foreach ($jawaban as $item) {
            if ($item['terjawab']) {
                $jumlahTerjawab++;
                if ($item['benar']) {
                    $jumlahBenar++;
                }
            }
        }

        $persen = $jumlahTerjawab > 0
            ? round($jumlahBenar / $jumlahTerjawab * 100, 2)
            : 0.0;

        $dayaBeda = $this->dayaBeda($jawaban, $kelompok, $jumlahAttempt);
        $putusan = QuestionAnalysis::putuskan($persen, $dayaBeda);

        return [
            'answered_count' => $jumlahTerjawab,
            'correct_count' => $jumlahBenar,
            'percent_correct' => $persen,
            'discrimination' => $dayaBeda,
            'verdict' => $putusan,
            'nada' => QuestionAnalysis::nadaUntuk($putusan),
        ];
    }

    /**
     * Indeks daya beda: (benar atas - benar bawah) / ukuran kelompok.
     *
     * @param  array<int, array{terjawab: bool, benar: bool}>  $jawaban
     * @param  array{atas: array<int, int>, bawah: array<int, int>}  $kelompok
     */
    private function dayaBeda(array $jawaban, array $kelompok, int $jumlahAttempt): ?float
    {
        if ($jumlahAttempt < self::MINIMAL_PESERTA || $kelompok['atas'] === [] || $kelompok['bawah'] === []) {
            return null;
        }

        $benarDi = function (array $daftar) use ($jawaban): int {
            $jumlah = 0;

            foreach ($daftar as $attemptId) {
                if (($jawaban[$attemptId]['benar'] ?? false) === true) {
                    $jumlah++;
                }
            }

            return $jumlah;
        };

        $ukuran = count($kelompok['atas']);

        if ($ukuran === 0) {
            return null;
        }

        $nilai = ($benarDi($kelompok['atas']) - $benarDi($kelompok['bawah'])) / $ukuran;

        return round(max(-1.0, min(1.0, $nilai)), 3);
    }
}
