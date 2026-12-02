<?php

namespace App\Domain\Question\Jobs;

use App\Domain\Identity\Models\TeacherProfile;
use App\Domain\Question\Services\PenulisSoalAi;
use App\Domain\Tenancy\Scopes\SchoolScope;
use App\Domain\Tenancy\Services\SchoolResolver;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\TugasAiCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Susun draf soal AI di worker antrean agar proses LLM tidak menahan PHP-FPM.
 */
class GenerateSoalAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Memberi ruang di atas batas waktu penyedia `PenulisSoalAi::BATAS_WAKTU_MAKS` (240 detik). */
    public int $timeout = 360;

    /**
     * @param  array<int, string>  $jenis
     */
    public function __construct(
        public readonly string $tugasId,
        public readonly int $userId,
        public readonly int $schoolId,
        public readonly int $subjectId,
        public readonly array $jenis,
        public readonly string $topik,
        public readonly string $tingkat,
        public readonly int $jumlah,
    ) {}

    public function handle(PenulisSoalAi $penulis, SchoolResolver $resolver): void
    {
        $resolver->untukSekolah($this->schoolId, function () use ($penulis): void {
            try {
                try {
                    $daftar = $penulis->susunCampuran(
                        $this->subjectId,
                        $this->jenis,
                        $this->topik,
                        $this->tingkat,
                        $this->jumlah,
                    );
                } catch (GalatPenyedia $e) {
                    TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                        'pesan' => $e->getMessage(),
                    ], 422);

                    return;
                } catch (ValidationException $e) {
                    report($e);

                    TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                        'pesan' => 'AI mengembalikan soal yang bentuknya tidak sah, dan tidak disimpan. '
                            .'Coba lagi, atau susun soalnya secara manual.',
                    ], 422);

                    return;
                }

                $profil = TeacherProfile::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $this->schoolId)
                    ->where('user_id', $this->userId)
                    ->first();

                $kuotaBaru = null;

                if ($profil !== null) {
                    $profil->increment('ai_used', count($daftar));
                    $kuotaBaru = $profil->fresh()->ringkasKuotaAi();
                }

                if (count($this->jenis) === 1 && $this->jumlah === 1) {
                    $muatan = $daftar[0] + ($kuotaBaru !== null ? ['kuota' => $kuotaBaru] : []);
                } else {
                    $muatan = ['soal' => $daftar] + ($kuotaBaru !== null ? ['kuota' => $kuotaBaru] : []);
                }

                TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, $muatan, 200);
            } catch (Throwable $e) {
                report($e);

                TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                    'pesan' => 'Gagal menyusun soal melalui AI. Silakan coba lagi.',
                ], 422);
            }
        });
    }
}
