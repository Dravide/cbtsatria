<?php

namespace App\Domain\Question\Models;

use App\Domain\Tenancy\Concerns\BelongsToSchool;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris pemetaan kisi-kisi untuk satu soal di dalam paket.
 */
#[ScopedBy(SchoolScope::class)]
#[Fillable([
    'school_id',
    'question_blueprint_id',
    'question_id',
    'cp_kd',
    'materi_pokok',
    'indikator_soal',
    'level_kognitif',
    'dimensi_kognitif',
    'kunci_singkat',
    'edited_manually',
    'verified',
    'source_fingerprint',
])]
class QuestionBlueprintItem extends Model
{
    use BelongsToSchool;

    protected $table = 'question_blueprint_items';

    protected function casts(): array
    {
        return [
            'edited_manually' => 'boolean',
            'verified' => 'boolean',
        ];
    }

    /** @return BelongsTo<QuestionBlueprint, $this> */
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(QuestionBlueprint::class, 'question_blueprint_id');
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class, 'question_id');
    }

    public static function fingerprintSoal(Question $soal): string
    {
        $teksPrompt = (string) ($soal->prompt_json['teks'] ?? $soal->prompt_json['html'] ?? '');

        return sha1(implode('|', [
            (string) $soal->id,
            $soal->question_type->value,
            (string) $soal->difficulty,
            trim(strip_tags($teksPrompt)),
        ]));
    }
}
