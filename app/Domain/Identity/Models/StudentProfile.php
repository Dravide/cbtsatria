<?php

namespace App\Domain\Identity\Models;

use App\Domain\Tenancy\Concerns\BelongsToSchool;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Atribut tambahan seorang siswa.
 *
 * nis adalah nomor induk sekolah - yang dipakai sehari-hari, dan yang
 * diturunkan menjadi username saat impor. nisn adalah nomor nasional, yang
 * tidak setiap sekolah punya. Keduanya unik per sekolah, bukan global:
 * dua sekolah berbeda boleh punya NIS yang kebetulan sama.
 */
#[ScopedBy(SchoolScope::class)]
#[Fillable(['school_id', 'user_id', 'nis', 'nisn', 'gender', 'address', 'preferred_language'])]
class StudentProfile extends Model
{
    use BelongsToSchool;

    /**
     * Daftar bahasa terjemahan AI yang tersedia untuk siswa khusus saat ujian.
     *
     * @var array<string, array{nama: string, label: string, rtl: bool}>
     */
    public const BAHASA_TERJEMAHAN = [
        'ar' => ['nama' => 'Arab', 'label' => 'العربية', 'rtl' => true],
        'en' => ['nama' => 'Inggris', 'label' => 'English', 'rtl' => false],
        'zh' => ['nama' => 'Mandarin', 'label' => '中文', 'rtl' => false],
        'ja' => ['nama' => 'Jepang', 'label' => '日本語', 'rtl' => false],
        'ko' => ['nama' => 'Korea', 'label' => '한국어', 'rtl' => false],
        'fr' => ['nama' => 'Prancis', 'label' => 'Français', 'rtl' => false],
        'de' => ['nama' => 'Jerman', 'label' => 'Deutsch', 'rtl' => false],
    ];

    /**
     * Informasi bahasa terjemahan milik siswa ini, atau null bila siswa reguler.
     *
     * @return array{kode: string, nama: string, label: string, rtl: bool}|null
     */
    public function infoBahasaTerjemahan(): ?array
    {
        $kode = $this->preferred_language;

        if ($kode === null || ! isset(self::BAHASA_TERJEMAHAN[$kode])) {
            return null;
        }

        return [
            'kode' => $kode,
            ...self::BAHASA_TERJEMAHAN[$kode],
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
