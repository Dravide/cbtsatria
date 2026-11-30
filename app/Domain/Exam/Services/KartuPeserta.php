<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Support\Qr\KodeQr;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * Kartu peserta ujian sebagai PDF - 4 kartu landscape per lembar A4 landscape.
 *
 * Sumber ruang, meja, dan nomor kursi berasal dari `PetaKursiEvent::barisRuang()`
 * agar selalu identik dengan denah tempat duduk dan tablo daftar hadir.
 */
final class KartuPeserta
{
    public const UKURAN = 'a4';

    public const ORIENTASI = 'landscape';

    public const PER_LEMBAR = 4;

    public function __construct(
        private readonly PetaKursiEvent $peta,
    ) {}

    /**
     * Susun daftar kartu peserta untuk kumpulan ruang event, opsional disaring per kelas.
     *
     * @param  Collection<int, EventRoom>  $ruang
     * @return array<int, array<string, mixed>>
     */
    public function susun(Collection $ruang, ?string $kelas = null): array
    {
        $kelasFilter = $kelas !== null && trim($kelas) !== '' ? trim($kelas) : null;
        $barisSemua = [];
        $studentIds = [];

        foreach ($ruang as $r) {
            $fisik = $r->room;
            $ruangKode = $fisik?->code ?? "R-{$r->id}";
            $ruangNama = $fisik?->name ?? $ruangKode;
            $ruangLokasi = $fisik?->location;

            foreach ($this->peta->barisRuang((int) $r->id) as $baris) {
                if ($kelasFilter !== null && (string) ($baris['kelas'] ?? '') !== $kelasFilter) {
                    continue;
                }

                $baris['ruang_kode'] = $ruangKode;
                $baris['ruang_nama'] = $ruangNama;
                $baris['ruang_lokasi'] = $ruangLokasi;
                $barisSemua[] = $baris;
                $studentIds[] = (int) $baris['student_id'];
            }
        }

        if ($barisSemua === []) {
            return [];
        }

        $pengguna = User::query()
            ->whereIn('id', array_values(array_unique($studentIds)))
            ->get(['id', 'username', 'password'])
            ->keyBy('id');

        $hashCache = [];

        return array_map(function (array $b) use ($pengguna, &$hashCache): array {
            /** @var User|null $u */
            $u = $pengguna->get((int) $b['student_id']);
            $hash = (string) ($u?->password ?? '');

            if ($hash !== '' && ! array_key_exists($hash, $hashCache)) {
                $hashCache[$hash] = Hash::check(User::SANDI_BAWAAN, $hash);
            }

            $sandiBawaan = $hash !== '' && ($hashCache[$hash] ?? false);

            return [
                'nama' => (string) ($b['nama'] ?? 'Peserta'),
                'nis' => $b['nis'] ?? null,
                'kelas' => $b['kelas'] ?? '-',
                'ruang_kode' => $b['ruang_kode'],
                'ruang_nama' => $b['ruang_nama'],
                'ruang_lokasi' => $b['ruang_lokasi'],
                'meja' => (int) $b['meja'],
                'kursi' => (int) $b['kursi'],
                'username' => $u?->username ?? '-',
                'password' => $sandiBawaan ? User::SANDI_BAWAAN : null,
            ];
        }, $barisSemua);
    }

    /**
     * Informasi tanda tangan Kepala Sekolah berbasis QR Code.
     *
     * @return array{nama: string, nip: string|null, qr: string}
     */
    public function ttdKepsek(SchoolEvent $event, ?School $sekolah): array
    {
        $settings = $sekolah?->settings ?? [];
        $nama = trim((string) ($settings['kepala_sekolah'] ?? ''));
        $nip = trim((string) ($settings['kepala_sekolah_nip'] ?? ''));

        $isiQr = implode('|', array_filter([
            'TTD-KEPSEK',
            $sekolah?->npsn ? 'NPSN:'.$sekolah->npsn : null,
            $sekolah?->name ?? 'Sekolah',
            'EVENT:'.$event->code,
            $nama !== '' ? $nama : null,
        ]));

        return [
            'nama' => $nama !== '' ? $nama : ($sekolah?->name ?? 'Kepala Sekolah'),
            'nip' => $nip !== '' ? $nip : null,
            'qr' => KodeQr::dataUri($isiQr, 180),
        ];
    }

    /**
     * Render PDF kartu peserta (4 kartu landscape per lembar A4 landscape).
     *
     * @param  array<int, array<string, mixed>>  $kartu
     * @param  array{nama: string, npsn: ?string, logo: ?string, alamat?: ?string}  $sekolah
     * @param  array{kode: string, nama: string, rentang?: ?string}  $event
     * @param  array{nama: string, nip: ?string, qr: string}  $ttd
     */
    public function buat(array $kartu, array $sekolah, array $event, array $ttd): string
    {
        $lembar = $kartu === [] ? [[]] : array_chunk($kartu, self::PER_LEMBAR);

        return Pdf::loadView('kartu.peserta', [
            'lembar' => $lembar,
            'sekolah' => $sekolah,
            'event' => $event,
            'ttd' => $ttd,
        ])->setPaper(self::UKURAN, self::ORIENTASI)->output();
    }

    public function namaBerkas(?string $ruangKode = null, ?string $kelas = null): string
    {
        $bagian = ['kartu-peserta'];

        if ($ruangKode !== null && $ruangKode !== '') {
            $bagian[] = preg_replace('/[^A-Za-z0-9_-]+/', '-', $ruangKode) ?: 'ruang';
        }

        if ($kelas !== null && $kelas !== '') {
            $bagian[] = preg_replace('/[^A-Za-z0-9_-]+/', '-', $kelas) ?: 'kelas';
        }

        if (count($bagian) === 1) {
            return 'kartu-peserta-ujian.pdf';
        }

        return strtolower(implode('-', $bagian)).'.pdf';
    }
}
