<?php

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Sekolah - batas isolasi data paling luar.
 *
 * Perhatikan: model ini TIDAK memakai BelongsToSchool. Ia justru tabel
 * induknya, satu-satunya tabel yang dibatasi oleh dirinya sendiri dan bukan
 * oleh school_id milik induk lain. Kalau ia ikut ter-scope, tidak ada yang
 * bisa membacanya.
 *
 * Tidak ada relasi users() di sini. Arah ketergantungan modul adalah
 * Identity -> Tenancy, bukan sebaliknya; menaruh hasMany(User::class) di
 * sini akan membuat Tenancy menyentuh model milik Identity dan melanggar
 * aturan batas modul. Relasinya hidup di sisi User.
 *
 * npsn dikunci di UI (wireframe plate 04): mengubahnya berarti memindahkan
 * sekolah ke identitas lain, dan itu operasi di luar aplikasi. Ia tidak
 * pernah diketik siapa pun di layar login.
 */
#[Fillable([
    'code',
    'name',
    'npsn',
    /*
     * Alamat papan publik pengawas - `/papan/{slug}`.
     *
     * `papan_slug` sengaja TIDAK fillable: ia ditulis hanya lewat
     * `PapanPublikService`, yang memastikan slugnya unik lintas sekolah dan
     * tidak lahir dari input bebas. Kolom yang boleh diisi dari luar adalah
     * alamat internet yang suatu hari ditentukan peramban, bukan Admin.
     */
    'logo_path',
    'branding',
    'address',
    'email',
    'phone',
    'timezone',
    'status',
    'settings',
])]
class School extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        $lupakan = function (self $sekolah): void {
            Cache::forget("identitas_aplikasi:{$sekolah->id}");
            Cache::forget('identitas_aplikasi:default');
        };

        static::saved($lupakan);
        static::deleted($lupakan);
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'branding' => 'array',
            // Boolean, bukan integer 0/1 - lihat migrasi `0035`. Laman wali
            // memeriksa saklar ini bersama saklar kelasnya, dan `0` yang
            // dibaca sebagai string "0" adalah nilai yang benar-salah
            // tergantung pemakaiannya.
            'wali_foto_boleh' => 'boolean',
        ];
    }

    public function isAktif(): bool
    {
        return $this->status === 'aktif';
    }
}
