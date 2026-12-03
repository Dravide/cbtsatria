<?php

namespace App\Console\Commands;

use App\Domain\Attendance\Services\DeteksiTerputusMassal;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Event\Services\EventStatusService;
use App\Domain\Tenancy\Services\SchoolResolver;
use Illuminate\Console\Command;

/**
 * Sinkronisasi status event otomatis sesuai jadwal (`start_at`/`end_at`) dan kesiapan.
 */
class SinkronStatusEvent extends Command
{
    protected $signature = 'event:sinkron-status';

    protected $description = 'Perbarui status event otomatis berdasarkan jadwal mulai/selesai dan kesiapan';

    public function handle(EventStatusService $status, SchoolResolver $resolver, DeteksiTerputusMassal $deteksiPutus): int
    {
        $berubah = 0;
        $sekarang = now();

        // Penjadwal tiap menit cukup memproses event yang ambang waktunya sudah lewat
        // (`start_at <= now` menuju Berjalan, atau `end_at < now` menuju Selesai).
        // Menghitung kesiapan penuh (`Draft`/`Persiapan`/`Siap`) setiap menit pada seluruh
        // event menyebabkan `KonflikJadwal` mengonsumsi CPU tinggi tanpa perubahan data.
        $events = SchoolEvent::tanpaTenant()
            ->whereNotIn('status', [
                EventStatus::Archived->value,
                EventStatus::Cancelled->value,
                EventStatus::Completed->value,
            ])
            ->where(function ($query) use ($sekarang) {
                $query
                    ->where(fn ($q) => $q->whereNotNull('end_at')->where('end_at', '<', $sekarang))
                    ->orWhere(fn ($q) => $q
                        ->whereNotNull('start_at')
                        ->where('start_at', '<=', $sekarang)
                        ->where('status', '!=', EventStatus::Ongoing->value));
            })
            ->get();

        foreach ($events as $event) {
            $asal = $event->status;
            $resolver->tetapkan($event->school_id);

            try {
                $baru = $status->sinkronkanOtomatis($event, $sekarang);

                if ($baru->status !== $asal) {
                    $berubah++;
                }
            } finally {
                $resolver->forget();
            }
        }

        $deteksiPutus->periksa();

        $this->info("Sinkronisasi selesai: {$berubah} event diperbarui.");

        return self::SUCCESS;
    }
}
