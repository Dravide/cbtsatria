<?php

namespace App\Domain\Question\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dokumen kisi-kisi soal yang terikat ke satu paket soal.
 *
 * Setiap butir kisi-kisi ditautkan via `question_id` agar suntingan manual guru
 * tetap aman saat urutan soal digeser atau paket ditambah butir baru.
 */
#[ScopedBy(SchoolScope::class)]
#[Fillable([
    'school_id',
    'question_package_id',
    'created_by',
    'updated_by',
    'kurikulum',
    'gaya_indikator',
    'judul_asesmen',
    'tahun_pelajaran',
    'alokasi_waktu',
    'nama_penyusun',
    'nip_penyusun',
    'nama_pengetahui',
    'nip_pengetahui',
    'jabatan_pengetahui',
    'arahan_cp',
    'sertakan_kunci',
    'package_hash',
    'model_ai',
    'generated_at',
])]
class QuestionBlueprint extends Model
{
    use BelongsToSchool;

    protected $table = 'question_blueprints';

    public const KURIKULUM = [
        'merdeka' => 'Kurikulum Merdeka (CP / TP)',
        'k13' => 'Kurikulum 2013 (KI / KD)',
        'kma' => 'KMA / Madrasah (Kurikulum Merdeka)',
    ];

    public const GAYA_INDIKATOR = [
        'abcd' => 'Standar Kemdikbud (ABCD)',
        'ringkas' => 'Ringkas Padat (1 kalimat)',
        'hots' => 'Penekanan Kontekstual HOTS',
    ];

    protected function casts(): array
    {
        return [
            'sertakan_kunci' => 'boolean',
            'generated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<QuestionPackage, $this> */
    public function paket(): BelongsTo
    {
        return $this->belongsTo(QuestionPackage::class, 'question_package_id');
    }

    /** @return BelongsTo<User, $this> */
    public function penyusunUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<QuestionBlueprintItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(QuestionBlueprintItem::class, 'question_blueprint_id');
    }

    /**
     * Hitung sidik isi paket (urutan + id soal + waktu ubah soal) untuk mendeteksi
     * perubahan isi paket setelah kisi-kisi terakhir digenerate.
     */
    public static function hitungHashPaket(QuestionPackage $paket): string
    {
        $paket->loadMissing('butir.question');

        $bagian = $paket->butir
            ->sortBy('position')
            ->values()
            ->map(function (QuestionPackageItem $item): string {
                $soal = $item->question;

                return implode(':', [
                    (string) $item->question_id,
                    (string) $item->position,
                    (string) ($soal?->updated_at?->getTimestamp() ?? 0),
                ]);
            })
            ->all();

        return hash('sha256', implode('|', $bagian));
    }
}
