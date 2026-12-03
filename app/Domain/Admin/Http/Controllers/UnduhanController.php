<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Services\DokumenTataTertib;
use App\Domain\Attendance\Services\DaftarHadirPengawasPdf;
use App\Domain\Audit\Services\ActivityLogger;
use App\Domain\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pusat unduhan dokumen resmi sekolah untuk Admin (tata tertib & daftar hadir pengawas).
 */
class UnduhanController
{
    public function index(
        Request $request,
        DokumenTataTertib $dokumen,
        DaftarHadirPengawasPdf $daftarHadir,
    ): Response {
        $sekolah = School::findOrFail($request->user()->school_id);
        $eventAktif = $request->session()->get('event_aktif');

        return Inertia::render('Admin/Unduhan', [
            'sekolah' => $sekolah->name,
            'dokumen' => $dokumen->daftar(),
            'events' => $daftarHadir->daftarEventUntukSekolah($sekolah->id),
            'event_aktif_id' => $eventAktif !== null ? (int) $eventAktif : null,
        ]);
    }

    public function daftarHadirPengawas(
        Request $request,
        DaftarHadirPengawasPdf $daftarHadir,
        ActivityLogger $logger,
    ): HttpResponse {
        $sekolah = School::findOrFail($request->user()->school_id);

        $eventId = $request->integer('event_id');
        if ($eventId <= 0) {
            $aktif = $request->session()->get('event_aktif');
            $eventId = $aktif !== null ? (int) $aktif : 0;
        }
        abort_if($eventId <= 0, 404);

        $event = $daftarHadir->muatEvent($eventId, $sekolah->id);
        $sesiId = $request->filled('sesi_id') ? $request->integer('sesi_id') : null;
        if ($sesiId !== null && $sesiId <= 0) {
            $sesiId = null;
        }
        $monokrom = $request->boolean('monokrom');

        $pdf = $daftarHadir->buatPdf($event, $sesiId, $monokrom);

        $logger->log('Mengunduh daftar hadir pengawas', $sekolah, [
            'event_id' => $event->id,
            'sesi_id' => $sesiId,
            'monokrom' => $monokrom,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$daftarHadir->namaBerkas($event, $sesiId).'"',
        ]);
    }

    public function pdf(
        Request $request,
        string $jenis,
        DokumenTataTertib $dokumen,
        ActivityLogger $logger,
    ): HttpResponse {
        abort_unless($dokumen->validJenis($jenis), 404);

        $sekolah = School::findOrFail($request->user()->school_id);
        $monokrom = $request->boolean('monokrom');

        $pdf = $dokumen->buatPdf($sekolah, $jenis, $monokrom);

        $logger->log('Mengunduh dokumen tata tertib', $sekolah, [
            'jenis' => $jenis,
            'monokrom' => $monokrom,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$dokumen->namaBerkas($jenis).'"',
        ]);
    }
}
