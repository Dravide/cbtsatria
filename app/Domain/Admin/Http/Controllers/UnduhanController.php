<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Admin\Services\DokumenTataTertib;
use App\Domain\Audit\Services\ActivityLogger;
use App\Domain\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pusat unduhan dokumen resmi sekolah untuk Admin (tata tertib peserta & pengawas).
 */
class UnduhanController
{
    public function index(Request $request, DokumenTataTertib $dokumen): Response
    {
        $sekolah = School::findOrFail($request->user()->school_id);

        return Inertia::render('Admin/Unduhan', [
            'sekolah' => $sekolah->name,
            'dokumen' => $dokumen->daftar(),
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
