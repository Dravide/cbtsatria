<?php

namespace App\Domain\Exam\Jobs;

use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Services\KartuPeserta;
use App\Domain\Exam\Services\PenempatanKocok;
use App\Domain\Tenancy\Models\School;
use App\Support\Cetak\KopSekolah;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Menyiapkan ZIP berisi PDF kartu peserta per ruang di latar belakang (queue).
 *
 * Merender 1.200+ kartu dalam satu berkas DomPDF menghabiskan >1 GB RAM di
 * parser HTML5. Dengan memproses satu ruang per iterasi lalu membebaskan
 * memori (`gc_collect_cycles`), konsumsi RAM tetap kecil dan stabil.
 */
class BuatKartuPeserta implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly int $schoolId,
        public readonly int $eventId,
    ) {}

    public static function pathStatus(int $schoolId, int $eventId): string
    {
        return "kartu-peserta/{$schoolId}/event-{$eventId}.json";
    }

    /** @return array<string, mixed>|null */
    public static function bacaStatus(int $schoolId, int $eventId): ?array
    {
        $path = self::pathStatus($schoolId, $eventId);

        if (! Storage::disk('local')->exists($path)) {
            return null;
        }

        $isi = Storage::disk('local')->get($path);

        if ($isi === null) {
            return null;
        }

        $decoded = json_decode($isi, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $data */
    public static function tulisStatus(int $schoolId, int $eventId, array $data): void
    {
        $path = self::pathStatus($schoolId, $eventId);
        Storage::disk('local')->put($path, (string) json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function handle(KartuPeserta $kartu, PenempatanKocok $kocok): void
    {
        $event = SchoolEvent::query()->withoutGlobalScopes()->find($this->eventId);

        if ($event === null) {
            return;
        }

        $sekolah = School::query()->find($event->school_id);
        $ruang = $kocok->ruanganEvent($event);
        $total = $ruang->count();

        self::tulisStatus($this->schoolId, $this->eventId, [
            'status' => 'diproses',
            'total_ruang' => $total,
            'selesai_ruang' => 0,
            'total_kartu' => 0,
            'path' => null,
            'nama_berkas' => null,
            'pesan_gagal' => null,
            'updated_at' => now()->toIso8601String(),
        ]);

        $tmpZip = tempnam(sys_get_temp_dir(), 'kartu_');

        if ($tmpZip === false) {
            throw new RuntimeException('Gagal membuat berkas sementara ZIP.');
        }

        try {
            $kop = KopSekolah::dari($sekolah);
            $kop['alamat'] = $sekolah?->address;
            $ttd = $kartu->ttdKepsek($event, $sekolah);
            $eventInfo = [
                'kode' => $event->code,
                'nama' => $event->name,
            ];

            $zip = new ZipArchive;

            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Gagal membuka arsip ZIP untuk kartu peserta.');
            }

            $selesai = 0;
            $totalKartu = 0;

            foreach ($ruang as $r) {
                $daftar = $kartu->susun(collect([$r]));

                if ($daftar !== []) {
                    $pdf = $kartu->buat($daftar, $kop, $eventInfo, $ttd);
                    $namaPdf = $kartu->namaBerkas($r->room?->code ?? "R-{$r->id}");
                    $zip->addFromString($namaPdf, $pdf);
                    $totalKartu += count($daftar);
                    unset($pdf);
                }

                unset($daftar);
                gc_collect_cycles();

                $selesai++;

                self::tulisStatus($this->schoolId, $this->eventId, [
                    'status' => 'diproses',
                    'total_ruang' => $total,
                    'selesai_ruang' => $selesai,
                    'total_kartu' => $totalKartu,
                    'path' => null,
                    'nama_berkas' => null,
                    'pesan_gagal' => null,
                    'updated_at' => now()->toIso8601String(),
                ]);
            }

            if ($totalKartu === 0) {
                $zip->addFromString('README.txt', "Belum ada peserta yang menempati ruang pada event {$event->name}.\n");
            }

            $zip->close();

            $kodeAman = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $event->code) ?: (string) $event->id;
            $namaZip = strtolower("kartu-peserta-{$kodeAman}").'.zip';
            $destPath = "kartu-peserta/{$this->schoolId}/{$namaZip}";

            $stream = fopen($tmpZip, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Gagal membaca arsip ZIP yang sudah dibuat.');
            }

            try {
                Storage::disk('local')->put($destPath, $stream);
            } finally {
                fclose($stream);
            }

            self::tulisStatus($this->schoolId, $this->eventId, [
                'status' => 'selesai',
                'total_ruang' => $total,
                'selesai_ruang' => $selesai,
                'total_kartu' => $totalKartu,
                'path' => $destPath,
                'nama_berkas' => $namaZip,
                'ukuran' => Storage::disk('local')->size($destPath),
                'pesan_gagal' => null,
                'updated_at' => now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            report($e);

            self::tulisStatus($this->schoolId, $this->eventId, [
                'status' => 'gagal',
                'total_ruang' => $total,
                'selesai_ruang' => 0,
                'total_kartu' => 0,
                'path' => null,
                'nama_berkas' => null,
                'pesan_gagal' => $e->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ]);
        } finally {
            @unlink($tmpZip);
        }
    }
}
