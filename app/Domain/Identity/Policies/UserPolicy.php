<?php

namespace App\Domain\Identity\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/**
 * Siapa yang boleh mengelola akun.
 *
 * Perhatikan apa yang TIDAK diperiksa di sini: school_id.
 *
 * Itu disengaja, dan itu aturan yang harus bertahan. SchoolScope sudah
 * memastikan User yang sampai ke policy ini selalu berasal dari sekolah
 * pemanggilnya; baris sekolah lain tidak pernah ada untuknya. Policy yang
 * menambahkan $user->school_id === $model->school_id justru merusak
 * jaminan itu: ia hanya tercapai bila barisnya ADA, dan keberadaannya
 * terbukti lewat 403 - padahal yang benar adalah 404, seolah barisnya
 * memang tidak pernah ada.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role->isAdminOrOperator();
    }

    public function view(User $user, User $model): bool
    {
        return $user->role->isAdminOrOperator() || $user->is($model);
    }

    public function create(User $user): bool
    {
        return $user->role->isAdminOrOperator();
    }

    public function update(User $user, User $model): bool
    {
        if ($user->role->isAdmin()) {
            return true;
        }

        return $user->role->isOperator() && $model->role !== Role::Admin;
    }

    /**
     * Tidak ada yang boleh menghapus akun lewat antarmuka.
     *
     * Akun menonaktifkan, bukan menghapus - riwayat ujian, presensi, dan
     * jawaban menunjuk ke sana, dan menghapusnya berarti memutus riwayat
     * yang justru harus tetap bisa ditelusuri.
     */
    public function delete(User $user, User $model): bool
    {
        return false;
    }

    public function resetPassword(User $user, User $model): bool
    {
        if ($user->role === Role::Admin) {
            return true;
        }

        return $user->role === Role::Operator && $model->role !== Role::Admin;
    }

    public function import(User $user): bool
    {
        return $user->role->isAdminOrOperator();
    }

    /**
     * Siapa yang boleh mengekspor daftar pengguna.
     *
     * =====================================================================
     * Namanya sama dengan `GradingPolicy::ekspor`, dan itu aman - bukan
     * kebetulan
     * =====================================================================
     * `Gate::authorize('ekspor', User::class)` dan `Gate::authorize('ekspor')`
     * berakhir di tempat yang berbeda. Gate memeriksa POLICY lebih dulu, dan
     * baru jatuh ke `Gate::define()` bila tidak ada argumen kelas yang bisa
     * dipetakan: yang pertama menemukan `UserPolicy::ekspor` lewat argumennya,
     * yang kedua tidak punya argumen sehingga memakai definisi global modul
     * Grading.
     *
     * Yang TIDAK boleh dilakukan: mendaftarkan `Gate::define('ekspor', …)`
     * di modul Admin. Satu nama ability dengan dua arti berarti yang menang
     * adalah provider yang kebetulan didaftarkan terakhir - dan kegagalannya
     * muncul sebagai 403 pada laporan nilai, di modul yang tidak disentuh
     * sama sekali.
     */
    public function ekspor(User $user): bool
    {
        return $user->role->isAdminOrOperator();
    }
}
