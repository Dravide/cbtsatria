<?php

use App\Domain\Attendance\Http\Controllers\JadwalPublikController;
use App\Domain\Attendance\Http\Controllers\KiosLabController;
use App\Domain\Attendance\Http\Controllers\PantauPublikController;
use App\Domain\Attendance\Http\Controllers\PapanPublikController;
use App\Domain\Attendance\Http\Controllers\PintuRuangController;
use App\Domain\Attendance\Http\Controllers\PortalPublikController;
use App\Domain\Attendance\Http\Controllers\RuangPublikController;
use App\Domain\Attendance\Http\Controllers\Siswa\HadirSiswaController;
use App\Domain\Attendance\Http\Controllers\TvPublikController;
use App\Domain\Attendance\Http\Controllers\WaliFotoController;
use App\Domain\Attendance\Http\Controllers\WaliPublikController;
use App\Domain\Identity\Http\Controllers\Auth\LoginController;
use App\Domain\Identity\Http\Controllers\Auth\PasswordResetLinkController;
use App\Domain\Question\Http\Controllers\PratinjauSiswaSementaraController;
use App\Http\Controllers\IdentitasController;
use App\Support\PembatasLaju;
use Illuminate\Support\Facades\Route;

// Tanpa middleware auth agar manifest tetap terbaca peramban sebelum login.
Route::get('/site.webmanifest', [IdentitasController::class, 'manifest'])
    ->name('manifest');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);

    Route::get('/lupa-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
});

Route::post('/logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

// Di luar grup auth dan tanpa tenant default; konteks sekolah di-resolve dari slug di controller.
Route::get('/p/{slug}', [PintuRuangController::class, 'tampilkan'])->name('pintu.ruang');

// Limiter hanya pada POST kode; respons 429 diubah ke flash galat di AppServiceProvider.
Route::post('/p/{slug}', [PintuRuangController::class, 'buka'])
    ->middleware('throttle:pintu-ruang')
    ->name('pintu.ruang.buka');

Route::post('/p/{slug}/keluar', [PintuRuangController::class, 'keluar'])->name('pintu.ruang.keluar');

// Kios lab: GET di luar auth untuk layar tunggu, POST di dalam auth agar identitas berasal dari akun.
Route::get('/lab/{slug}/{nomor}', [KiosLabController::class, 'tampilkan'])
    ->whereNumber('nomor')
    ->name('lab.kios');

// GET di dalam auth agar middleware menulis url.intended sebelum redirect ke /login.
Route::get('/lab/{slug}/{nomor}/gerbang', [KiosLabController::class, 'gerbang'])
    ->whereNumber('nomor')
    ->middleware('auth')
    ->name('lab.kios.gerbang');

Route::post('/lab/{slug}/{nomor}', [KiosLabController::class, 'masuk'])
    ->whereNumber('nomor')
    ->middleware(['auth', 'throttle:'.PembatasLaju::KIOS])
    ->name('lab.kios.masuk');

// Laman publik di luar auth; konteks sekolah ditentukan oleh schools.papan_slug (nullable).
Route::get('/papan/{slug}', [PapanPublikController::class, 'tampilkan'])->name('papan.publik');
Route::get('/papan/{slug}/sesi/{sesi}', [PapanPublikController::class, 'sesi'])
    ->whereNumber('sesi')
    ->name('papan.sesi');
Route::get('/papan/{slug}/pengawas/{supervisor}', [PapanPublikController::class, 'pengawas'])
    ->whereNumber('supervisor')
    ->name('papan.pengawas');

Route::get('/pantau/{slug}', [PantauPublikController::class, 'tampilkan'])->name('pantau.publik');
Route::get('/pantau/{slug}/denyut', [PantauPublikController::class, 'denyut'])
    ->middleware('throttle:'.PembatasLaju::PANTAU)
    ->name('pantau.denyut');
Route::get('/pantau/{slug}/event/{event}', [PantauPublikController::class, 'tampilkanEventPublik'])
    ->whereNumber('event')
    ->name('pantau.event.publik');
Route::get('/pantau/{slug}/event/{event}/denyut', [PantauPublikController::class, 'denyutEventPublik'])
    ->whereNumber('event')
    ->middleware('throttle:'.PembatasLaju::PANTAU)
    ->name('pantau.event.denyut');

// Pantau wali publik: jam hanya tampil setelah verifikasi kode kelas, nilai tidak pernah dikirim.
Route::get('/wali/{slug}', [WaliPublikController::class, 'tampilkan'])
    ->name('wali.publik');
Route::get('/wali/{slug}/kelas/{kelas}', [WaliPublikController::class, 'kelas'])
    ->whereNumber('kelas')
    ->name('wali.kelas');
Route::post('/wali/{slug}/kelas/{kelas}', [WaliPublikController::class, 'buka'])
    ->whereNumber('kelas')
    ->middleware('throttle:'.PembatasLaju::WALI)
    ->name('wali.kelas.buka');

Route::get('/wali/{slug}/foto/{berkas}', [WaliFotoController::class, 'tampilkan'])
    ->whereNumber('berkas')
    ->middleware('throttle:'.PembatasLaju::PANTAU)
    ->name('wali.foto');

Route::get('/jadwal/{slug}', [JadwalPublikController::class, 'tampilkan'])
    ->name('jadwal.publik');

Route::get('/ruang/{slug}', [RuangPublikController::class, 'tampilkan'])
    ->name('ruang.publik');
Route::post('/ruang/{slug}', [RuangPublikController::class, 'cari'])
    ->middleware('throttle:'.PembatasLaju::RUANG)
    ->name('ruang.publik.cari');

Route::get('/tv/{slug}', [TvPublikController::class, 'tampilkan'])
    ->name('tv.publik');
Route::get('/tv/{slug}/denyut', [TvPublikController::class, 'denyut'])
    ->middleware('throttle:'.PembatasLaju::PANTAU)
    ->name('tv.denyut');

Route::get('/info/{slug}', [PortalPublikController::class, 'tampilkan'])
    ->name('portal.publik');

// Pratinjau real laman siswa berbasis tautan acak sementara (tanpa login, otomatis mati saat kedaluwarsa/dimatikan).
Route::get('/pratinjau-siswa/{token}', [PratinjauSiswaSementaraController::class, 'tampilkan'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('pratinjau-siswa.tampilkan');
Route::get('/pratinjau-siswa/{token}/media/{media}', [PratinjauSiswaSementaraController::class, 'media'])
    ->where('token', '[A-Za-z0-9]+')
    ->whereNumber('media')
    ->name('pratinjau-siswa.media');
Route::get('/pratinjau-siswa/{token}/status', [PratinjauSiswaSementaraController::class, 'status'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('pratinjau-siswa.status');

// Path pendek untuk QR presensi; memakai auth (bukan siswa) agar tamu kembali lewat intended.
Route::middleware('auth')->group(function () {
    Route::get('/hadir/{kode}', [HadirSiswaController::class, 'tampilkan'])->name('siswa.hadir');

    Route::post('/hadir/{kode}', [HadirSiswaController::class, 'akui'])
        ->middleware('throttle:pindai-presensi')
        ->name('siswa.hadir.akui');
});

Route::middleware('auth')->group(function () {
    Route::get('/', function () {
        return redirect()->route('dashboard');
    });

    Route::get('/dashboard', function () {
        $user = auth()->user();

        if ($user->isSuperAdmin() && ! session()->has('impersonasi_super')) {
            return redirect()->route('super.dashboard');
        }

        return redirect()->to($user->role->dashboardPath());
    })->name('dashboard');
});

// Tiap berkas peran mendaftarkan grup middleware-nya sendiri; jangan bungkus require di grup terbuka.
require __DIR__.'/admin.php';
require __DIR__.'/operator.php';
require __DIR__.'/guru.php';
require __DIR__.'/siswa.php';
require __DIR__.'/pengawas.php';
require __DIR__.'/super.php';
