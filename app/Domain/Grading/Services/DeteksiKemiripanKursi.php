<?php

namespace App\Domain\Grading\Services;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Services\NomorKursi;
use Illuminate\Support\Facades\DB;

/**
 * Deteksi kemiripan jawaban salah identik antar kursi bersebelahan pasca-ujian.
 */
class DeteksiKemiripanKursi
{
    public const MIN_SAMA = 3;

    public const KOLOM_BAWAAN = 4;

    public function __construct(private readonly NomorKursi $kursi) {}

    /**
     * @param  array<int, int>|null  $classIds
     * @return array<int, array<string, mixed>>
     */
    public function untukUjian(int $examId, ?array $classIds = null): array
    {
        if ($classIds === []) {
            return [];
        }

        $peserta = ExamParticipant::query()
            ->where('exam_participants.exam_id', $examId)
            ->whereNotNull('exam_participants.exam_session_room_id')
            ->when($classIds !== null, function ($q) use ($classIds): void {
                $q->join('event_participants as ep', function ($join): void {
                    $join->on('ep.school_id', '=', 'exam_participants.school_id')
                        ->on('ep.id', '=', 'exam_participants.event_participant_id');
                })->whereIn('ep.class_id', $classIds);
            })
            ->select('exam_participants.*')
            ->with([
                'student:id,name',
                'room.eventRoom.room:id,code,name',
            ])
            ->get();

        if ($peserta->count() < 2) {
            return [];
        }

        $schoolId = (int) $peserta->first()->school_id;

        $attempt = ExamAttempt::query()
            ->whereIn('exam_participant_id', $peserta->pluck('id'))
            ->whereIn('status', [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA, ExamAttempt::STATUS_DIKUNCI])
            ->orderBy('attempt_number')
            ->get()
            ->groupBy('exam_participant_id')
            ->map(fn ($b) => $b->last());

        $attemptIds = $attempt->filter()->pluck('id')->all();

        if ($attemptIds === []) {
            return [];
        }

        // Kumpulkan peta jawaban salah per attempt menggunakan composite index bertumpu `school_id`.
        $salahPerAttempt = [];
        $cursor = DB::table('attempt_questions as aq')
            ->join('student_answers as sa', function ($join): void {
                $join->on('sa.school_id', '=', 'aq.school_id')
                    ->on('sa.attempt_question_id', '=', 'aq.id');
            })
            ->where('aq.school_id', $schoolId)
            ->whereIn('aq.exam_attempt_id', $attemptIds)
            ->where('sa.is_correct', false)
            ->whereNotNull('sa.answer_json')
            ->select(['aq.exam_attempt_id', 'aq.exam_question_id', 'sa.answer_json'])
            ->cursor();

        foreach ($cursor as $row) {
            $jsonStr = is_string($row->answer_json)
                ? $row->answer_json
                : json_encode($row->answer_json);

            if ($jsonStr !== false && $jsonStr !== 'null') {
                $salahPerAttempt[(int) $row->exam_attempt_id][(int) $row->exam_question_id] = $jsonStr;
            }
        }

        $salahPerAttempt = collect($salahPerAttempt);

        $hasil = [];

        foreach ($peserta->groupBy('exam_session_room_id') as $kelompokRuang) {
            $pertama = $kelompokRuang->first();
            $eventRoomId = (int) ($pertama?->room?->event_room_id ?? 0);
            $kolom = max(1, (int) ($pertama?->room?->eventRoom?->room?->columns ?? self::KOLOM_BAWAAN));
            $kodeRuang = $pertama?->room?->eventRoom?->room?->code ?? 'Ruang';
            $petaKursi = $this->kursi->petaRuangEvent($eventRoomId);

            $daftar = $kelompokRuang->values();

            for ($i = 0; $i < $daftar->count(); $i++) {
                for ($j = $i + 1; $j < $daftar->count(); $j++) {
                    $pa = $daftar[$i];
                    $pb = $daftar[$j];
                    $ka = $petaKursi[$pa->student_id] ?? null;
                    $kb = $petaKursi[$pb->student_id] ?? null;

                    if ($ka === null || $kb === null) {
                        continue;
                    }

                    if (abs(intdiv($ka - 1, $kolom) - intdiv($kb - 1, $kolom)) > 1 || abs((($ka - 1) % $kolom) - (($kb - 1) % $kolom)) > 1) {
                        continue;
                    }

                    $aa = $attempt->get($pa->id);
                    $ab = $attempt->get($pb->id);

                    if ($aa === null || $ab === null) {
                        continue;
                    }

                    $sa = $salahPerAttempt->get($aa->id, []);
                    $sb = $salahPerAttempt->get($ab->id, []);
                    $sama = 0;

                    foreach ($sa as $qid => $ans) {
                        if (isset($sb[$qid]) && $sb[$qid] === $ans) {
                            $sama++;
                        }
                    }

                    if ($sama >= self::MIN_SAMA) {
                        $hasil[] = [
                            'ruang' => $kodeRuang,
                            'kursi_a' => $ka,
                            'nama_a' => $pa->student?->name ?? 'Peserta',
                            'kursi_b' => $kb,
                            'nama_b' => $pb->student?->name ?? 'Peserta',
                            'salah_sama' => $sama,
                        ];
                    }
                }
            }
        }

        usort($hasil, fn ($x, $y) => $y['salah_sama'] <=> $x['salah_sama']);

        return $hasil;
    }
}
