<?php

namespace App\Domain\Question\Contracts;

use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;

/**
 * Kontrak pemberitahuan ke event aktif/selesai saat Guru menyunting soal atau paket.
 *
 * Berada di modul Question agar BankSoalService dan PaketSoalService tidak mengimpor
 * model milik Event atau Exam (menjaga batas ketergantungan DomainBoundariesTest).
 */
interface PencatatDampakPerubahanSoal
{
    public function catatSoalDiubah(Question $soal, string $aksi, ?string $pelaku = null): void;

    public function catatPaketDiubah(QuestionPackage $paket, string $aksi, ?string $pelaku = null): void;
}
