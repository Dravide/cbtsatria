<?php

namespace App\Domain\Question\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sesi pratinjau real laman siswa berbasis tautan acak berbatas waktu.
 *
 * Dibuat oleh Admin (atau penguji yang diberi tautan) dari tab Paket Soal agar
 * tampilan KaTeX, gambar, audio, dan alur pengerjaan siswa dapat diuji langsung
 * menggunakan layar siswa yang sama tanpa membuat event ujian atau menulis attempt.
 */
#[ScopedBy(SchoolScope::class)]
#[Fillable([
    'school_id',
    'question_package_id',
    'created_by',
    'token',
    'duration_minutes',
    'shuffle_questions',
    'expires_at',
    'revoked_at',
])]
class PackagePreviewSession extends Model
{
    use BelongsToSchool;

    protected $table = 'package_preview_sessions';

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'shuffle_questions' => 'boolean',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<QuestionPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(QuestionPackage::class, 'question_package_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function masihAktif(): bool
    {
        return $this->revoked_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function sisaDetik(): int
    {
        if (! $this->masihAktif()) {
            return 0;
        }

        return max(0, (int) now()->diffInSeconds($this->expires_at, false));
    }
}
