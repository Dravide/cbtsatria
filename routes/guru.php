<?php

use App\Domain\Grading\Http\Controllers\Guru\AnalisisController;
use App\Domain\Grading\Http\Controllers\Guru\KoreksiController;
use App\Domain\Grading\Http\Controllers\Guru\NilaiController;
use App\Domain\Question\Http\Controllers\AkunGuruController;
use App\Domain\Question\Http\Controllers\DashboardGuruController;
use App\Domain\Question\Http\Controllers\KisiKisiController;
use App\Domain\Question\Http\Controllers\MediaSoalController;
use App\Domain\Question\Http\Controllers\MediaUnggahController;
use App\Domain\Question\Http\Controllers\PratinjauController;
use App\Domain\Question\Http\Controllers\QuestionController;
use App\Domain\Question\Http\Controllers\QuestionImportController;
use App\Domain\Question\Http\Controllers\QuestionPackageController;
use App\Domain\Question\Http\Controllers\SoalAiController;
use App\Support\PembatasLaju;
use Illuminate\Support\Facades\Route;

// Middleware guru wajib bersama auth agar siswa terautentikasi tidak bisa mengakses bank soal dan kunci.
Route::middleware(['auth', 'guru'])->prefix('guru')->name('guru.')->group(function () {
    Route::get('/', DashboardGuruController::class)->name('dashboard');

    Route::get('/bank-soal', [QuestionController::class, 'index'])->name('bank-soal');
    Route::post('/bank-soal', [QuestionController::class, 'store']);

    // Segmen statis (baru, ai, media, impor, massal) harus sebelum rute dinamis {soal}.
    Route::get('/bank-soal/baru', [QuestionController::class, 'create'])->name('bank-soal.baru');

    // /ai/simpan dan /ai/status/{tugas} harus sebelum {soal} dan tanpa throttle:ai-soal.
    Route::post('/bank-soal/ai/simpan', [SoalAiController::class, 'simpan'])->name('bank-soal.ai.simpan');
    Route::get('/bank-soal/ai/status/{tugas}', [SoalAiController::class, 'status'])->name('bank-soal.ai.status');

    Route::post('/bank-soal/ai', [SoalAiController::class, 'generate'])
        ->middleware('throttle:ai-soal')
        ->name('bank-soal.ai');

    Route::post('/bank-soal/media', [MediaUnggahController::class, 'unggah'])->name('bank-soal.media');
    Route::delete('/bank-soal/media/{media}', [MediaUnggahController::class, 'hapus'])->name('bank-soal.media.hapus');

    // /impor/template harus sebelum /impor/{batch}/laporan agar "template" tidak di-bind sebagai {batch}.
    Route::get('/bank-soal/impor', [QuestionImportController::class, 'index'])->name('impor');
    Route::post('/bank-soal/impor/unggah', [QuestionImportController::class, 'unggah'])->name('impor.unggah');
    Route::get('/bank-soal/impor/template', [QuestionImportController::class, 'template'])->name('impor.template');
    Route::post('/bank-soal/impor/{batch}/konfirmasi', [QuestionImportController::class, 'konfirmasi'])->name('impor.konfirmasi');
    Route::get('/bank-soal/impor/{batch}/laporan', [QuestionImportController::class, 'laporan'])->name('impor.laporan');

    Route::post('/bank-soal/massal', [QuestionController::class, 'aksiMassal'])->name('bank-soal.massal');
    Route::get('/bank-soal/{soal}/ubah', [QuestionController::class, 'edit'])->name('bank-soal.ubah');
    Route::put('/bank-soal/{soal}', [QuestionController::class, 'update']);
    Route::post('/bank-soal/{soal}/duplikat', [QuestionController::class, 'duplikat'])->name('bank-soal.duplikat');
    Route::post('/bank-soal/{soal}/arsip', [QuestionController::class, 'arsip'])->name('bank-soal.arsip');

    Route::get('/bank-soal/{soal}/pratinjau', [PratinjauController::class, 'soal'])->name('bank-soal.pratinjau');
    Route::get('/berkas/{media}', [MediaSoalController::class, 'tampilkan'])->name('media');

    Route::get('/paket', [QuestionPackageController::class, 'index'])->name('paket');
    Route::post('/paket', [QuestionPackageController::class, 'store']);
    Route::get('/paket/{paket}', [QuestionPackageController::class, 'show'])->name('paket.detail');
    Route::put('/paket/{paket}', [QuestionPackageController::class, 'update']);
    Route::post('/paket/{paket}/butir', [QuestionPackageController::class, 'tambahButir'])->name('paket.butir');
    Route::put('/paket/{paket}/urutan', [QuestionPackageController::class, 'susunUlang'])->name('paket.urutan');
    Route::put('/paket/{paket}/butir/{butir}', [QuestionPackageController::class, 'ubahButir'])->name('paket.butir.ubah');
    Route::delete('/paket/{paket}/butir/{butir}', [QuestionPackageController::class, 'buangButir'])->name('paket.butir.buang');
    Route::get('/paket/{paket}/naskah', [QuestionPackageController::class, 'unduhNaskah'])->name('paket.naskah');
    Route::get('/paket/{paket}/pratinjau', [PratinjauController::class, 'paket'])->name('paket.pratinjau');

    // Segmen statis (/status/{tugas}) harus sebelum {paket}.
    Route::get('/unduh-kisi-kisi', [KisiKisiController::class, 'index'])->name('kisi-kisi');
    Route::get('/unduh-kisi-kisi/status/{tugas}', [KisiKisiController::class, 'statusAi'])->name('kisi-kisi.status');
    Route::post('/unduh-kisi-kisi/{paket}/usulkan-cp', [KisiKisiController::class, 'usulkanCp'])
        ->middleware('throttle:ai-soal')
        ->name('kisi-kisi.usulkan-cp');
    Route::post('/unduh-kisi-kisi/{paket}/generate', [KisiKisiController::class, 'generate'])
        ->middleware('throttle:ai-soal')
        ->name('kisi-kisi.generate');
    Route::put('/unduh-kisi-kisi/{paket}', [KisiKisiController::class, 'simpan'])->name('kisi-kisi.simpan');
    Route::get('/unduh-kisi-kisi/{paket}/pdf', [KisiKisiController::class, 'unduhPdf'])->name('kisi-kisi.pdf');
    Route::get('/unduh-kisi-kisi/{paket}/excel', [KisiKisiController::class, 'unduhExcel'])->name('kisi-kisi.excel');

    // /koreksi/jawaban/... dan /koreksi/ai/... harus sebelum /koreksi/{ujian}.
    Route::get('/koreksi', [KoreksiController::class, 'index'])->name('koreksi');
    Route::get('/koreksi/ai/status/{tugas}', [KoreksiController::class, 'aiStatus'])->name('koreksi.ai.status');
    Route::get('/koreksi/jawaban/{jawaban}', [KoreksiController::class, 'jawaban'])->name('koreksi.jawaban');
    Route::post('/koreksi/jawaban/{jawaban}', [KoreksiController::class, 'simpan'])->name('koreksi.simpan');
    Route::delete('/koreksi/jawaban/{jawaban}', [KoreksiController::class, 'batalkan'])->name('koreksi.batal');
    Route::post('/koreksi/jawaban/{jawaban}/ai', [KoreksiController::class, 'ai'])
        ->middleware('throttle:'.PembatasLaju::AI_KOREKSI)
        ->name('koreksi.ai');
    Route::post('/koreksi/{ujian}/ai', [KoreksiController::class, 'aiBatch'])
        ->middleware('throttle:'.PembatasLaju::AI_KOREKSI)
        ->name('koreksi.ai.batch');
    Route::post('/koreksi/{ujian}/ai/simpan', [KoreksiController::class, 'aiSimpan'])->name('koreksi.ai.simpan');
    Route::get('/koreksi/{ujian}/per-soal', [KoreksiController::class, 'perSoal'])->name('koreksi.per-soal');
    Route::post('/koreksi/{ujian}/per-soal/simpan', [KoreksiController::class, 'perSoalSimpan'])->name('koreksi.per-soal.simpan');
    Route::get('/koreksi/{ujian}', [KoreksiController::class, 'ujian'])->name('koreksi.ujian');

    Route::get('/nilai', [NilaiController::class, 'index'])->name('nilai');
    Route::get('/nilai/{ujian}/unduh', [NilaiController::class, 'unduh'])->name('nilai.unduh');
    Route::post('/nilai/{ujian}/hitung-ulang', [NilaiController::class, 'hitungUlang'])->name('nilai.hitung-ulang');
    // {peserta} adalah id exam_participants, bukan id siswa.
    Route::get('/nilai/{ujian}/siswa/{peserta}', [NilaiController::class, 'siswa'])
        ->name('nilai.siswa');
    Route::get('/nilai/{ujian}', [NilaiController::class, 'ujian'])->name('nilai.ujian');

    Route::get('/analisis', [AnalisisController::class, 'index'])->name('analisis');
    Route::post('/analisis/{ujian}/hitung-ulang', [AnalisisController::class, 'hitungUlang'])
        ->name('analisis.hitung-ulang');
    Route::get('/analisis/{ujian}/unduh', [AnalisisController::class, 'unduh'])->name('analisis.unduh');
    Route::get('/analisis/{ujian}', [AnalisisController::class, 'ujian'])->name('analisis.ujian');

    Route::get('/sandi', [AkunGuruController::class, 'sandi'])->name('sandi');
    Route::put('/sandi', [AkunGuruController::class, 'gantiSandi'])
        ->middleware('throttle:'.PembatasLaju::SANDI)
        ->name('sandi.simpan');
});
