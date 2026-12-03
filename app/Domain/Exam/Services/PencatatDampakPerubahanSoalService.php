<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Event\Services\NotifikasiEventService;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Question\Contracts\PencatatDampakPerubahanSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use Illuminate\Support\Facades\DB;

/**
 * Mencatat notifikasi event bila Guru mengubah soal atau paket soal
 * yang sedang dipakai pada event berstatus Berjalan atau sudah Selesai.
 */
class PencatatDampakPerubahanSoalService implements PencatatDampakPerubahanSoal
{
    public function __construct(
        private readonly NotifikasiEventService $notifikasi,
    ) {}

    public function catatSoalDiubah(Question $soal, string $aksi, ?string $pelaku = null): void
    {
        $schoolId = (int) $soal->school_id;
        $questionId = (int) $soal->id;

        $paketIds = QuestionPackageItem::tanpaTenant()
            ->where('school_id', $schoolId)
            ->where('question_id', $questionId)
            ->pluck('question_package_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $eventIds = collect();

        if ($paketIds->isNotEmpty()) {
            $eventIds = $eventIds->merge(
                DB::table('event_subjects')
                    ->where('school_id', $schoolId)
                    ->whereIn('question_package_id', $paketIds->all())
                    ->pluck('event_id'),
            );
        }

        $eventIds = $eventIds->merge(
            ExamQuestion::tanpaTenant()
                ->join('exams', 'exams.id', '=', 'exam_questions.exam_id')
                ->where('exams.school_id', $schoolId)
                ->where(function ($q) use ($questionId, $paketIds): void {
                    $q->where('exam_questions.question_id', $questionId);

                    if ($paketIds->isNotEmpty()) {
                        $q->orWhereIn('exam_questions.question_package_id', $paketIds->all());
                    }
                })
                ->pluck('exams.event_id'),
        );

        $eventIds = $eventIds->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($eventIds === []) {
            return;
        }

        $soal->loadMissing('subject:id,name');
        $namaMapel = $soal->subject?->name ? ' ('.$soal->subject->name.')' : '';

        $this->kirimUntukEventTerdampak(
            $schoolId,
            $eventIds,
            "SOAL · {$soal->code}",
            "{$aksi} {$soal->code}{$namaMapel}",
            $pelaku,
        );
    }

    public function catatPaketDiubah(QuestionPackage $paket, string $aksi, ?string $pelaku = null): void
    {
        $schoolId = (int) $paket->school_id;
        $paketId = (int) $paket->id;

        $eventIds = DB::table('event_subjects')
            ->where('school_id', $schoolId)
            ->where('question_package_id', $paketId)
            ->pluck('event_id')
            ->merge(
                ExamQuestion::tanpaTenant()
                    ->join('exams', 'exams.id', '=', 'exam_questions.exam_id')
                    ->where('exams.school_id', $schoolId)
                    ->where('exam_questions.question_package_id', $paketId)
                    ->pluck('exams.event_id'),
            )
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($eventIds === []) {
            return;
        }

        $paket->loadMissing('subject:id,name');
        $namaMapel = $paket->subject?->name ? ' — '.$paket->subject->name : '';

        $this->kirimUntukEventTerdampak(
            $schoolId,
            $eventIds,
            "PAKET · {$paket->code}",
            "{$aksi} \"{$paket->name}\"{$namaMapel}",
            $pelaku,
        );
    }

    /**
     * @param  array<int, int>  $eventIds
     */
    private function kirimUntukEventTerdampak(
        int $schoolId,
        array $eventIds,
        string $konteksLabel,
        string $ringkasanAksi,
        ?string $pelaku,
    ): void {
        $events = SchoolEvent::tanpaTenant()
            ->where('school_id', $schoolId)
            ->whereIn('id', $eventIds)
            ->whereIn('status', [EventStatus::Ongoing->value, EventStatus::Completed->value])
            ->get(['id', 'school_id', 'status']);

        if ($events->isEmpty()) {
            return;
        }

        $aktor = trim((string) ($pelaku ?? auth()->user()?->name ?? 'Guru')) ?: 'Guru';

        foreach ($events as $event) {
            $sedangBerjalan = $event->status === EventStatus::Ongoing;

            $this->notifikasi->catatJikaBelumAda([
                'school_id' => $schoolId,
                'event_id' => (int) $event->id,
                'jenis' => EventNotification::JENIS_PERUBAHAN_SOAL,
                'tingkat' => $sedangBerjalan
                    ? EventNotification::TINGKAT_BAD
                    : EventNotification::TINGKAT_WARN,
                'judul' => $sedangBerjalan
                    ? 'Perubahan soal saat ujian berjalan'
                    : 'Perubahan soal setelah ujian selesai',
                'pesan' => "{$aktor} {$ringkasanAksi}. Periksa sinkronisasi soal pada event ini.",
                'konteks_label' => $konteksLabel,
                'tautan' => "/admin/events/{$event->id}/mapel/soal",
            ], 30);
        }
    }
}
