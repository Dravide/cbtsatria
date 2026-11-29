<?php

namespace App\Support\Cetak;

use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Facility\Models\Room;
use App\Domain\Tenancy\Models\School;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Cetak nomor ruang A4 (nama event dan nomor/kode ruang ukuran besar).
 */
class NomorRuangPdf
{
    /**
     * @param  iterable<int, Room>  $ruang
     */
    public function buat(iterable $ruang, School $sekolah, ?int $eventAktifId = null): string
    {
        $event = $this->pilihEvent($sekolah->id, $eventAktifId);

        $halaman = [];

        foreach ($ruang as $r) {
            $halaman[] = [
                'kode' => $r->code,
                'nama' => $r->name,
                'lokasi' => $r->location,
                'event' => $event?->name,
            ];
        }

        return Pdf::loadView('kartu.nomor-ruang', [
            'sekolah' => KopSekolah::dari($sekolah),
            'sekolahModel' => $sekolah,
            'event' => $event?->name,
            'halaman' => $halaman,
        ])->setPaper('a4', 'landscape')->output();
    }

    public function namaBerkas(): string
    {
        return 'nomor-ruang-a4.pdf';
    }

    private function pilihEvent(int $schoolId, ?int $eventAktifId): ?SchoolEvent
    {
        if ($eventAktifId !== null) {
            $aktif = SchoolEvent::query()
                ->withoutGlobalScopes()
                ->where('school_id', $schoolId)
                ->whereKey($eventAktifId)
                ->first();

            if ($aktif !== null) {
                return $aktif;
            }
        }

        return SchoolEvent::query()
            ->withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->orderByDesc('id')
            ->first();
    }
}
