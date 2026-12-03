<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Exam\Models\ExamQuestion;
use Illuminate\Support\Collection;

/**
 * Klinik remedial mikro pasca-publikasi untuk siswa.
 *
 * Mengambil maksimal 5 butir pilihan ganda yang dijawab salah oleh siswa pada
 * ujian yang hasilnya sudah diterbitkan, tanpa mengubah nilai resmi.
 */
class KlinikRemedialService
{
    public const MAKS_BUTIR = 5;

    /**
     * Daftar butir remedial milik siswa.
     *
     * @return array<int, array<string, mixed>>
     */
    public function untukSiswa(int $studentId): array
    {
        $butirSalah = $this->kandidatSalah($studentId)
            ->take(self::MAKS_BUTIR);

        return $butirSalah->map(function (AttemptQuestion $aq) {
            $soal = $aq->soal;

            if ($soal === null) {
                return null;
            }

            return [
                'attempt_question_id' => $aq->id,
                'mapel' => $aq->attempt?->penempatan?->exam?->subject?->name ?? 'Umum',
                'ujian' => $aq->attempt?->penempatan?->exam?->title ?? 'Ujian',
                'judul' => $soal->judul,
                'soal' => $soal->soal_json,
                'opsi' => $soal->opsi_json ?? [],
            ];
        })->filter()->values()->all();
    }

    /**
     * Periksa jawaban latihan remedial siswa secara langsung.
     *
     * @return array{benar: bool, kunci: string|null, pembahasan: string|null}
     */
    public function periksaJawaban(int $studentId, int $attemptQuestionId, string $opsiDipilih): array
    {
        $aq = AttemptQuestion::query()
            ->whereKey($attemptQuestionId)
            ->whereHas('attempt.penempatan', fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attempt.penempatan.exam.event', fn ($q) => $q->whereNotNull('results_published_at'))
            ->with('soal')
            ->firstOrFail();

        /** @var ExamQuestion|null $soal */
        $soal = $aq->soal;
        $kunci = is_array($soal?->kunci_json) ? ($soal->kunci_json['opsi'][0] ?? $soal->kunci_json['kunci'] ?? null) : null;
        $benar = $kunci !== null && strcasecmp((string) $kunci, trim($opsiDipilih)) === 0;
        $pembahasan = is_array($soal?->pembahasan_json) ? ($soal->pembahasan_json['teks'] ?? null) : null;

        return [
            'benar' => $benar,
            'kunci' => $kunci !== null ? (string) $kunci : null,
            'pembahasan' => is_string($pembahasan) && trim($pembahasan) !== '' ? trim($pembahasan) : null,
        ];
    }

    /**
     * @return Collection<int, AttemptQuestion>
     */
    private function kandidatSalah(int $studentId): Collection
    {
        // Mulai dari tabel kecil milik 1 siswa (`exam_participants -> exam_attempts`)
        // agar siswa yang belum punya hasil terbit tidak memicu scan penuh pada
        // ratusan ribu baris `attempt_questions`.
        $attemptIds = ExamAttempt::query()
            ->join('exam_participants', function ($join): void {
                $join->on('exam_participants.id', '=', 'exam_attempts.exam_participant_id')
                    ->on('exam_participants.school_id', '=', 'exam_attempts.school_id');
            })
            ->join('exams', function ($join): void {
                $join->on('exams.id', '=', 'exam_participants.exam_id')
                    ->on('exams.school_id', '=', 'exam_participants.school_id');
            })
            ->join('school_events', function ($join): void {
                $join->on('school_events.id', '=', 'exams.event_id')
                    ->on('school_events.school_id', '=', 'exams.school_id');
            })
            ->where('exam_participants.student_id', $studentId)
            ->whereIn('exam_attempts.status', [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA])
            ->whereNotNull('school_events.results_published_at')
            ->orderByDesc('exam_attempts.id')
            ->limit(25)
            ->pluck('exam_attempts.id');

        if ($attemptIds->isEmpty()) {
            return collect();
        }

        return AttemptQuestion::query()
            ->whereIn('attempt_questions.exam_attempt_id', $attemptIds)
            ->whereHas('jawaban', fn ($j) => $j->where('is_correct', false))
            ->whereHas('soal', fn ($s) => $s->where('jenis', 'pilihan_ganda'))
            ->with([
                'soal',
                'attempt.penempatan.exam.subject:id,name',
            ])
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->unique('exam_question_id')
            ->values();
    }
}
