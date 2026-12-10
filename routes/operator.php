<?php

use App\Domain\Admin\Http\Controllers\KartuAkunController;
use App\Domain\Admin\Http\Controllers\KartuKelasController;
use App\Domain\Admin\Http\Controllers\RoomController;
use App\Domain\Admin\Http\Controllers\SchoolClassController;
use App\Domain\Admin\Http\Controllers\SubjectController;
use App\Domain\Admin\Http\Controllers\UserController;
use App\Domain\Admin\Http\Controllers\UserExportController;
use App\Domain\Admin\Http\Controllers\UserImportController;
use App\Domain\Attendance\Http\Controllers\PantauPublikController;
use App\Domain\Attendance\Http\Controllers\PemantauanEventController;
use App\Domain\Attendance\Http\Controllers\PengerjaanAdminController;
use App\Domain\Attendance\Http\Controllers\SinyalRuangAdminController;
use App\Domain\Event\Http\Controllers\EventController;
use App\Domain\Event\Http\Controllers\EventNotifikasiController;
use App\Domain\Event\Http\Controllers\EventParticipantController;
use App\Domain\Exam\Http\Controllers\EventPeluncuranController;
use App\Domain\Exam\Http\Controllers\ExamJadwalController;
use App\Domain\Exam\Http\Controllers\ExamPenempatanController;
use App\Domain\Exam\Http\Controllers\ExamPengawasController;
use App\Domain\Exam\Http\Controllers\ExamTokenController;
use App\Http\Controllers\Operator\OperatorDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'operator'])->prefix('operator')->name('operator.')->group(function () {
    Route::get('/', OperatorDashboardController::class)->name('dashboard');

    Route::get('/kelas', [SchoolClassController::class, 'index'])->name('kelas');
    Route::get('/kelas/kartu', [KartuKelasController::class, 'unduh'])->name('kelas.kartu');
    Route::get('/kelas/{kelas}/anggota', [SchoolClassController::class, 'anggota'])->name('kelas.anggota');

    Route::get('/mapel', [SubjectController::class, 'index'])->name('mapel');

    Route::get('/ruang', [RoomController::class, 'index'])->name('ruang');
    Route::get('/ruang/kartu', [RoomController::class, 'kartu'])->name('ruang.kartu');
    Route::get('/ruang/nomor-pdf', [RoomController::class, 'nomorPdf'])->name('ruang.nomor-pdf');
    Route::get('/ruang/{ruang}', [RoomController::class, 'show'])->name('ruang.detail');

    Route::get('/pengguna', [UserController::class, 'index'])->name('pengguna');
    Route::get('/pengguna/kartu', [KartuAkunController::class, 'unduh'])->name('pengguna.kartu');
    Route::get('/pengguna/impor', [UserImportController::class, 'index'])->name('pengguna.impor');
    Route::get('/pengguna/impor/template', [UserImportController::class, 'template'])->name('pengguna.impor.template');
    Route::get('/pengguna/impor/{batch}/laporan', [UserImportController::class, 'laporan'])->name('pengguna.impor.laporan');
    Route::get('/pengguna/ekspor/{ekspor}/unduh', [UserExportController::class, 'unduh'])->name('pengguna.ekspor.unduh');

    Route::get('/events/{event}', [EventController::class, 'show'])->name('events.show');
    Route::get('/events/{event}/peluncuran', [EventPeluncuranController::class, 'show'])->name('events.peluncuran');
    Route::get('/events/{event}/peserta', [EventParticipantController::class, 'index'])->name('events.peserta');

    Route::get('/events/{event}/jadwal', [ExamJadwalController::class, 'index'])->name('events.jadwal');
    Route::get('/events/{event}/jadwal/pdf', [ExamJadwalController::class, 'pdf'])->name('events.jadwal.pdf');
    Route::get('/events/{event}/jadwal/{ujian}/sesi', [ExamJadwalController::class, 'sesi'])->name('events.jadwal.sesi');

    Route::get('/events/{event}/penempatan', [ExamPenempatanController::class, 'index'])->name('events.penempatan');
    Route::get('/events/{event}/penempatan/denah', [ExamPenempatanController::class, 'denah'])->name('events.penempatan.denah');
    Route::get('/events/{event}/penempatan/denah/pdf', [ExamPenempatanController::class, 'denahPdf'])->name('events.penempatan.denah-pdf');
    Route::get('/events/{event}/penempatan/tablo', [ExamPenempatanController::class, 'tablo'])->name('events.penempatan.tablo');
    Route::get('/events/{event}/penempatan/daftar-peserta', [ExamPenempatanController::class, 'daftarPeserta'])->name('events.penempatan.daftar-peserta');
    Route::get('/events/{event}/penempatan/kartu-peserta', [ExamPenempatanController::class, 'kartuPeserta'])->name('events.penempatan.kartu-peserta');
    Route::post('/events/{event}/penempatan/kartu-peserta/antre', [ExamPenempatanController::class, 'kartuPesertaAntre'])->name('events.penempatan.kartu-peserta.antre');
    Route::get('/events/{event}/penempatan/kartu-peserta/status', [ExamPenempatanController::class, 'kartuPesertaStatus'])->name('events.penempatan.kartu-peserta.status');
    Route::get('/events/{event}/penempatan/kartu-peserta/unduh', [ExamPenempatanController::class, 'kartuPesertaUnduh'])->name('events.penempatan.kartu-peserta.unduh');

    Route::get('/events/{event}/pengawas', [ExamPengawasController::class, 'index'])->name('events.pengawas');
    Route::get('/events/{event}/pengawas/pdf', [ExamPengawasController::class, 'pdf'])->name('events.pengawas.pdf');
    Route::get('/events/{event}/pengawas/rekap-excel', [ExamPengawasController::class, 'rekapExcel'])->name('events.pengawas.rekap-excel');
    Route::get('/events/{event}/pengawas/sesi/{sesi}', [ExamPengawasController::class, 'sesi'])->name('events.pengawas.sesi');

    Route::get('/events/{event}/token', [ExamTokenController::class, 'index'])->name('events.token');
    Route::post('/events/{event}/token/sesi/{sesi}', [ExamTokenController::class, 'terbitkan'])->name('events.token.terbitkan');
    Route::post('/events/{event}/token/{token}/baca', [ExamTokenController::class, 'baca'])->name('events.token.baca');
    Route::post('/events/{event}/token/{token}/cabut', [ExamTokenController::class, 'cabut'])->name('events.token.cabut');

    Route::post('/sinyal/{sinyal}/selesai', [SinyalRuangAdminController::class, 'selesaikan'])->name('sinyal.selesai');

    Route::get('/pengerjaan', [PengerjaanAdminController::class, 'index'])->name('pengerjaan');
    Route::post('/pengerjaan/{attempt}/reset', [PengerjaanAdminController::class, 'reset'])->name('pengerjaan.reset');
    Route::post('/pengerjaan/{attempt}/hentikan', [PengerjaanAdminController::class, 'hentikan'])->name('pengerjaan.hentikan');
    Route::post('/pengerjaan/{attempt}/buka', [PengerjaanAdminController::class, 'bukaKunci'])->name('pengerjaan.buka');
    Route::post('/pengerjaan/{attempt}/selesaikan', [PengerjaanAdminController::class, 'selesaikan'])->name('pengerjaan.selesaikan');
    Route::post('/pengerjaan/{attempt}/tambah-waktu', [PengerjaanAdminController::class, 'tambahWaktu'])->name('pengerjaan.tambah-waktu');

    Route::get('/events/{event}/presensi', [PemantauanEventController::class, 'presensi'])->name('events.presensi');
    Route::get('/events/{event}/presensi/sesi/{sesi}', [PemantauanEventController::class, 'presensiSesi'])->name('events.presensi.sesi');
    Route::get('/events/{event}/presensi/ruang', [PemantauanEventController::class, 'presensiRuang'])->name('events.presensi.ruang');

    Route::get('/events/{event}/monitoring', [PemantauanEventController::class, 'monitoring'])->name('events.monitoring');
    Route::get('/events/{event}/monitoring/sesi/{sesi}', [PemantauanEventController::class, 'monitoringSesi'])->name('events.monitoring.sesi');
    Route::get('/events/{event}/monitoring/ruang', [PemantauanEventController::class, 'monitoringRuangEvent'])->name('events.monitoring.ruang');
    Route::get('/events/{event}/monitoring/terkunci', [PemantauanEventController::class, 'terkunci'])->name('events.monitoring.terkunci');
    Route::post('/events/{event}/monitoring/terkunci/buka-semua', [PemantauanEventController::class, 'bukaKunciSemua'])->name('events.monitoring.buka-semua');
    Route::get('/events/{event}/monitoring/tidak-hadir', [PemantauanEventController::class, 'rekapTidakHadir'])->name('events.monitoring.tidak-hadir');
    Route::get('/events/{event}/monitoring/ruang/{ruang}', [PemantauanEventController::class, 'monitoringRuang'])->name('events.monitoring.ruang-detail');
    Route::post('/events/{event}/monitoring/peserta/{peserta}/buka', [PemantauanEventController::class, 'bukaKunci'])->name('events.monitoring.buka');
    Route::post('/events/{event}/monitoring/peserta/{peserta}/reset', [PemantauanEventController::class, 'resetUjian'])->name('events.monitoring.reset');
    Route::post('/events/{event}/monitoring/peserta/{peserta}/hentikan', [PemantauanEventController::class, 'blokirPeserta'])->name('events.monitoring.hentikan');
    Route::post('/events/{event}/monitoring/peserta/{peserta}/pindah-ruang', [PemantauanEventController::class, 'pindahRuang'])->name('events.monitoring.pindah-ruang');
    Route::post('/events/{event}/monitoring/peserta/{peserta}/tambah-waktu', [PemantauanEventController::class, 'tambahWaktuPeserta'])->name('events.monitoring.tambah-waktu');
    Route::post('/events/{event}/monitoring/ruang/{ruang}/reset-massal', [PemantauanEventController::class, 'resetMassal'])->name('events.monitoring.reset-massal');
    Route::post('/events/{event}/monitoring/ruang/{ruang}/hentikan-massal', [PemantauanEventController::class, 'hentikanMassal'])->name('events.monitoring.hentikan-massal');
    Route::post('/events/{event}/monitoring/ruang/{ruang}/tambah-waktu', [PemantauanEventController::class, 'tambahWaktuRuang'])->name('events.monitoring.ruang.tambah-waktu');

    Route::get('/events/{event}/notifikasi', [EventNotifikasiController::class, 'index'])->name('events.notifikasi');
    Route::get('/events/{event}/pantau', [PantauPublikController::class, 'tampilkanEventAdmin'])->name('events.pantau');
});
