<?php

namespace App\Domain\Grading\Jobs;

use App\Domain\Grading\Services\PenghitungAnalisis;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Hitung ulang analisis seluruh butir satu ujian di worker antrean agar
 * permintaan HTTP tidak kehabisan memori atau waktu saat peserta ujian besar.
 */
class HitungUlangAnalisisUjian implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $examId,
    ) {}

    public function handle(PenghitungAnalisis $analisis, SchoolResolver $resolver): void
    {
        $resolver->untukSekolah($this->schoolId, function () use ($analisis): void {
            $analisis->hitungUlang($this->examId);
        });
    }
}
