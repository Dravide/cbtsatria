<?php

use App\Domain\Attendance\Http\Controllers\Siswa\AkunSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\GerbangSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\JadwalSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\KerjakanSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\LombaSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\LuangSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\NilaiSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\PelanggaranSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\RiwayatSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\SelesaiSiswaController;
use App\Domain\Attendance\Http\Controllers\Siswa\TerkunciSiswaController;
use App\Domain\Exam\Http\Controllers\ExamMediaSiswaController;
use App\Support\PembatasLaju;
use Illuminate\Support\Facades\Route;

// Kepemilikan {peserta} (id exam_participants) diverifikasi via SiswaDasar::milikSaya() di controller.
Route::middleware(['auth', 'siswa'])->prefix('siswa')->name('siswa.')->group(function () {
    Route::get('/', [JadwalSiswaController::class, 'index'])->name('dashboard');
    Route::get('/jadwal', [JadwalSiswaController::class, 'index'])->name('jadwal');

    Route::get('/ujian/{peserta}/gerbang', [GerbangSiswaController::class, 'tampilkan'])->name('gerbang');

    Route::post('/ujian/{peserta}/gerbang', [GerbangSiswaController::class, 'mulai'])
        ->middleware('throttle:gerbang-ujian')
        ->name('mulai');

    Route::get('/ujian/{peserta}/kerjakan', [KerjakanSiswaController::class, 'tampilkan'])->name('kerjakan');
    Route::post('/ujian/{peserta}/butir/{butir}', [KerjakanSiswaController::class, 'simpan'])->name('butir.simpan');
    Route::post('/ujian/{peserta}/butir/{butir}/tandai', [KerjakanSiswaController::class, 'tandai'])->name('butir.tandai');
    Route::post('/ujian/{peserta}/butir/{butir}/terjemahkan', [KerjakanSiswaController::class, 'terjemahkan'])
        ->middleware('throttle:30,1')
        ->name('butir.terjemahkan');
    Route::get('/ujian/{peserta}/terjemahkan/status/{tugas}', [KerjakanSiswaController::class, 'terjemahanStatus'])
        ->name('butir.terjemahkan.status');
    Route::post('/ujian/{peserta}/denyut', [KerjakanSiswaController::class, 'denyut'])->name('denyut');

    Route::post('/ujian/{peserta}/lapor', [KerjakanSiswaController::class, 'laporkan'])
        ->middleware('throttle:'.PembatasLaju::LAPOR)
        ->name('lapor');

    // Memuat {soal} (id snapshot) agar media soal yang belum diujikan tidak dapat ditebak lewat id media.
    Route::get('/ujian/{peserta}/berkas/{soal}/{media}', [ExamMediaSiswaController::class, 'tampilkan'])->name('berkas');

    Route::get('/ujian/{peserta}/terkunci', [TerkunciSiswaController::class, 'tampilkan'])->name('terkunci');

    Route::get('/ujian/{peserta}/selesai', [SelesaiSiswaController::class, 'tampilkan'])->name('selesai');
    Route::post('/ujian/{peserta}/selesai', [SelesaiSiswaController::class, 'kumpulkan'])->name('kumpulkan');

    Route::get('/nilai', [NilaiSiswaController::class, 'index'])->name('nilai');
    Route::get('/pelanggaran', [PelanggaranSiswaController::class, 'index'])->name('pelanggaran');

    Route::get('/ujian/{peserta}/riwayat', [RiwayatSiswaController::class, 'tampilkan'])->name('riwayat');

    Route::get('/akun', [AkunSiswaController::class, 'index'])->name('akun');
    Route::get('/akun/sandi', [AkunSiswaController::class, 'sandi'])->name('akun.sandi');

    Route::put('/akun/sandi', [AkunSiswaController::class, 'gantiSandi'])
        ->middleware('throttle:ganti-sandi')->name('akun.sandi.simpan');

    // Tanpa {peserta} karena rekor permainan milik akun siswa lintas ujian; jendela waktu dicek di controller.
    Route::get('/luang', [LuangSiswaController::class, 'tampilkan'])->name('luang');
    Route::get('/luang/peringkat', [LuangSiswaController::class, 'peringkat'])->name('luang.peringkat');
    Route::get('/luang/remedial', [LuangSiswaController::class, 'remedial'])->name('luang.remedial');
    Route::post('/luang/remedial/cek', [LuangSiswaController::class, 'periksaRemedial'])->name('luang.remedial.cek');

    Route::post('/luang/skor', [LuangSiswaController::class, 'kirim'])
        ->middleware('throttle:luang-skor')->name('luang.skor');

    Route::get('/luang/lomba', [LombaSiswaController::class, 'tampilkan'])->name('luang.lomba');
    Route::get('/luang/lomba/{kode}', [LombaSiswaController::class, 'tampilkan'])->name('luang.lomba.ruang');
    Route::post('/luang/lomba', [LombaSiswaController::class, 'buat'])->name('luang.lomba.buat');
    Route::post('/luang/lomba/masuk', [LombaSiswaController::class, 'masuk'])->name('luang.lomba.masuk');
    Route::get('/luang/lomba/{kode}/keadaan', [LombaSiswaController::class, 'keadaan'])
        ->middleware('throttle:luang-lomba')->name('luang.lomba.keadaan');
    Route::post('/luang/lomba/{kode}/skor', [LombaSiswaController::class, 'skor'])
        ->middleware('throttle:luang-skor')->name('luang.lomba.skor');
    Route::post('/luang/lomba/{kode}/batal', [LombaSiswaController::class, 'batal'])
        ->name('luang.lomba.batal');
});
