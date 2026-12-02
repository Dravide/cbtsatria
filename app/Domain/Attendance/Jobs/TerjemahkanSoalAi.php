<?php

namespace App\Domain\Attendance\Jobs;

use App\Domain\Attendance\Services\PenerjemahSoalAi;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Tenancy\Services\SchoolResolver;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\TugasAiCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Terjemahkan satu butir soal ujian melalui worker antrean saat cache terjemahan kosong.
 */
class TerjemahkanSoalAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(
        public readonly string $tugasId,
        public readonly int $userId,
        public readonly int $schoolId,
        public readonly int $soalId,
        public readonly string $kodeBahasa,
    ) {}

    public function handle(PenerjemahSoalAi $penerjemah, SchoolResolver $resolver): void
    {
        $resolver->untukSekolah($this->schoolId, function () use ($penerjemah): void {
            try {
                $soal = ExamQuestion::query()
                    ->where('school_id', $this->schoolId)
                    ->find($this->soalId);

                if ($soal === null) {
                    TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                        'pesan' => 'Soal tidak tersedia untuk diterjemahkan.',
                    ], 404);

                    return;
                }

                try {
                    $hasil = $penerjemah->terjemahkan($soal, $this->kodeBahasa, $this->schoolId);
                } catch (GalatPenyedia $e) {
                    TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                        'pesan' => $e->getMessage(),
                    ], 422);

                    return;
                }

                TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, $hasil, 200);
            } catch (Throwable $e) {
                report($e);

                TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                    'pesan' => 'Gagal menerjemahkan soal. Silakan coba lagi.',
                ], 422);
            }
        });
    }
}
