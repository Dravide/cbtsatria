<?php

namespace App\Domain\Grading\Jobs;

use App\Domain\Attendance\Models\StudentAnswer;
use App\Domain\Grading\Services\PenilaiUraianAi;
use App\Domain\Tenancy\Services\SchoolResolver;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\TugasAiCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Jalankan permintaan usulan koreksi AI (tunggal maupun batch) di worker antrean
 * agar panggilan penyedia AI eksternal tidak menahan worker PHP-FPM.
 */
class UsulkanKoreksiAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Maksimum 10 jawaban x 45 detik per panggilan plus jeda koneksi. */
    public int $timeout = 540;

    /**
     * @param  array<int, int>  $jawabanIds
     */
    public function __construct(
        public readonly string $tugasId,
        public readonly int $userId,
        public readonly int $schoolId,
        public readonly int $ujianId,
        public readonly array $jawabanIds,
        public readonly bool $tunggal = false,
    ) {}

    public function handle(PenilaiUraianAi $ai, SchoolResolver $resolver): void
    {
        $resolver->untukSekolah($this->schoolId, function () use ($ai): void {
            try {
                if ($this->tunggal) {
                    $jawabanId = $this->jawabanIds[0] ?? 0;
                    $jawaban = StudentAnswer::query()
                        ->with(['butir.soal'])
                        ->where('school_id', $this->schoolId)
                        ->find($jawabanId);

                    if ($jawaban === null) {
                        TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                            'pesan' => 'Jawaban uraian tidak ditemukan.',
                        ], 404);

                        return;
                    }

                    try {
                        $usulan = $ai->usul($jawaban);
                    } catch (GalatPenyedia $e) {
                        TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                            'pesan' => $e->getMessage(),
                        ], 422);

                        return;
                    }

                    TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, [
                        'usulan' => $usulan,
                    ], 200);

                    return;
                }

                $daftarMap = StudentAnswer::query()
                    ->with([
                        'butir.attempt.penempatan.pesertaEvent.student:id,name',
                        'butir.soal',
                    ])
                    ->where('school_id', $this->schoolId)
                    ->whereIn('id', $this->jawabanIds)
                    ->get()
                    ->keyBy('id');

                $hasil = [];

                foreach ($this->jawabanIds as $jawabanId) {
                    $jawaban = $daftarMap->get($jawabanId);

                    if ($jawaban === null) {
                        continue;
                    }

                    $butir = $jawaban->butir;

                    try {
                        $usulan = $ai->usul($jawaban);

                        $hasil[] = [
                            'jawaban_id' => $jawaban->id,
                            'siswa' => $butir?->attempt?->penempatan?->pesertaEvent?->student?->name,
                            'nomor' => $butir?->display_order,
                            'usulan' => $usulan,
                            'galat' => null,
                        ];
                    } catch (GalatPenyedia $e) {
                        $hasil[] = [
                            'jawaban_id' => $jawaban->id,
                            'siswa' => $butir?->attempt?->penempatan?->pesertaEvent?->student?->name,
                            'nomor' => $butir?->display_order,
                            'usulan' => null,
                            'galat' => $e->getMessage(),
                        ];
                    }
                }

                TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, [
                    'hasil' => $hasil,
                ], 200);
            } catch (Throwable $e) {
                report($e);

                TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                    'pesan' => 'Usulan koreksi AI gagal diproses. Silakan coba lagi.',
                ], 422);
            }
        });
    }
}
