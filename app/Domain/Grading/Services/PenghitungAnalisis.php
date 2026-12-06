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

        $schoolId = (int) $butir->first()->school_id;
        $peringkat = $this->susunPeringkat($schoolId, $examId);
        $dataHitung = $this->hitungDataButir($butir, $peringkat);
        $hasil = $dataHitung['analisis'];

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

        $versiBaru = ((int) Cache::get("analisis_ujian_ver:{$examId}", 1)) + 1;
        Cache::forever("analisis_ujian_ver:{$examId}", $versiBaru);

        return $hasilHitung;
    }

    /**
     * Hitung analisis butir beserta telemetri durasi & opsi terpilih dalam satu kali jalan
     * secara terisolasi hanya untuk kelas-kelas tertentu.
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
     *     attempt_ids: array<int, int>,
     *     rata_durasi: array<int, int>,
     *     opsi_terpilih: array<int, array<string, bool>>
     * }
     */
    public function analisisUntukKelas(int $examId, array $classIds, ?Collection $butir = null): array
    {
        if ($classIds === []) {
            return [
                'analisis' => collect(),
                'attempt_ids' => [],
                'rata_durasi' => [],
                'opsi_terpilih' => [],
            ];
        }

        $butir ??= ExamQuestion::query()
            ->where('exam_id', $examId)
            ->orderBy('position')
            ->get();

        if ($butir->isEmpty()) {
            return [
                'analisis' => collect(),
                'attempt_ids' => [],
                'rata_durasi' => [],
                'opsi_terpilih' => [],
            ];
        }

        $schoolId = (int) $butir->first()->school_id;
        $peringkat = $this->susunPeringkat($schoolId, $examId, $classIds);

        if ($peringkat->isEmpty()) {
            return [
                'analisis' => collect(),
                'attempt_ids' => [],
                'rata_durasi' => [],
                'opsi_terpilih' => [],
            ];
        }

        $dataHitung = $this->hitungDataButir($butir, $peringkat, true);

        return [
            'analisis' => $dataHitung['analisis'],
            'attempt_ids' => $peringkat->pluck('exam_attempt_id')->map(fn ($id) => (int) $id)->all(),
            'rata_durasi' => $dataHitung['rata_durasi'],
            'opsi_terpilih' => $dataHitung['opsi_terpilih'],
        ];
    }

    /**
     * @param  array<int, int>|null  $classIds
     * @return Collection<int, ExamResult>
     */
    private function susunPeringkat(int $schoolId, int $examId, ?array $classIds = null): Collection
    {
        // Mulai dari `exam_participants (school_id, exam_id)` agar seluruh JOIN
        // menembak composite unique index B-Tree bertumpu `school_id`.
        $kueri = ExamResult::withoutGlobalScopes()
            ->from('exam_participants as p')
            ->join('exam_attempts as a', function ($join): void {
                $join->on('a.school_id', '=', 'p.school_id')
                    ->on('a.exam_participant_id', '=', 'p.id');
            })
            ->join('exam_results as er', function ($join): void {
                $join->on('er.school_id', '=', 'a.school_id')
                    ->on('er.exam_attempt_id', '=', 'a.id');
            })
            ->where('p.school_id', $schoolId)
            ->where('p.exam_id', $examId)
            ->whereIn('a.status', [
                ExamAttempt::STATUS_DIKIRIM,
                ExamAttempt::STATUS_KEDALUWARSA,
                ExamAttempt::STATUS_DIKUNCI,
            ]);

        if ($classIds !== null) {
            $kueri->join('event_participants as ep', function ($join): void {
                $join->on('ep.school_id', '=', 'p.school_id')
                    ->on('ep.id', '=', 'p.event_participant_id');
            })->whereIn('ep.class_id', $classIds);
        }

        return $kueri
            ->orderByDesc('er.final_percentage')
            ->select([
                'er.exam_attempt_id',
                'er.final_percentage',
            ])
            ->get();
    }

    /**
     * @param  Collection<int, ExamQuestion>  $butir
     * @param  Collection<int, ExamResult>  $peringkat
     * @return array{
     *     analisis: Collection<int, array{
     *         answered_count: int,
     *         correct_count: int,
     *         percent_correct: float,
     *         discrimination: float|null,
     *         verdict: string,
     *         nada: string
     *     }>,
     *     rata_durasi: array<int, int>,
     *     opsi_terpilih: array<int, array<string, bool>>
     * }
     */
    private function hitungDataButir(
        Collection $butir,
        Collection $peringkat,
        bool $sertakanTelemetri = false,
    ): array {
        $jumlahAttempt = $peringkat->count();
        $kelompok = $this->susunKelompok($peringkat);
        $schoolId = (int) ($butir->first()?->school_id ?? 0);
        $butirIds = $butir->pluck('id')->all();
        $attemptIds = $peringkat->pluck('exam_attempt_id')->all();

        $pgLookup = [];
        if ($sertakanTelemetri) {
            foreach ($butir as $b) {
                if ($b->jenis->value === 'pilihan_ganda') {
                    $pgLookup[(int) $b->id] = true;
                }
            }
        }

        // Satu kali pembacaan berindeks (`school_id` wajib disertakan agar
        // `attempt_soal_unik` dan `jawaban_unik` terpakai penuh oleh MySQL).
        $jawabanPerButir = [];
        $durasiJumlah = [];
        $durasiCacah = [];
        $opsiTerpilih = [];

        if ($schoolId > 0 && $butirIds !== [] && $attemptIds !== []) {
            $barisCursor = DB::table('attempt_questions as aq')
                ->leftJoin('student_answers as sa', function ($join): void {
                    $join->on('sa.school_id', '=', 'aq.school_id')
                        ->on('sa.attempt_question_id', '=', 'aq.id');
                })
                ->where('aq.school_id', $schoolId)
                ->whereIn('aq.exam_attempt_id', $attemptIds)
                ->whereIn('aq.exam_question_id', $butirIds)
                ->select([
                    'aq.exam_question_id',
                    'aq.exam_attempt_id',
                    'aq.durasi_detik',
                    'sa.id as answer_id',
                    'sa.is_correct',
                    'sa.answer_json',
                ])
                ->cursor();

            foreach ($barisCursor as $row) {
                $qid = (int) $row->exam_question_id;
                $aid = (int) $row->exam_attempt_id;
                $terjawab = true;
                $isi = null;

                if ($row->answer_id !== null) {
                    $isi = is_string($row->answer_json)
                        ? json_decode($row->answer_json, true)
                        : $row->answer_json;
                    $terjawab = StudentAnswer::isiTerjawab($isi);
                }

                $jawabanPerButir[$qid][$aid] = [
                    'terjawab' => $terjawab,
                    'benar' => (bool) $row->is_correct,
                ];

                if ($sertakanTelemetri) {
                    $durasi = (int) ($row->durasi_detik ?? 0);
                    if ($durasi > 0) {
                        $durasiJumlah[$qid] = ($durasiJumlah[$qid] ?? 0) + $durasi;
                        $durasiCacah[$qid] = ($durasiCacah[$qid] ?? 0) + 1;
                    }

                    if (isset($pgLookup[$qid]) && is_array($isi)) {
                        $dipilih = $isi['opsi'][0] ?? null;
                        if ($dipilih !== null && $dipilih !== '') {
                            $opsiTerpilih[$qid][(string) $dipilih] = true;
                        }
                    }
                }
            }
        }

        $rataDurasi = [];
        foreach ($durasiJumlah as $qid => $total) {
            $rataDurasi[$qid] = (int) round($total / $durasiCacah[$qid]);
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

        return [
            'analisis' => $hasil,
            'rata_durasi' => $rataDurasi,
            'opsi_terpilih' => $opsiTerpilih,
        ];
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
