<?php

namespace App\Domain\Admin\Services;

use App\Domain\Tenancy\Models\School;
use App\Support\Cetak\KopSekolah;
use App\Support\Qr\KodeQr;
use Barryvdh\DomPDF\Facade\Pdf;
use InvalidArgumentException;

/**
 * Generator PDF Tata Tertib Peserta dan Tata Tertib Pengawas untuk Admin.
 */
final class DokumenTataTertib
{
    public const JENIS_PESERTA = 'peserta';

    public const JENIS_PENGAWAS = 'pengawas';

    /**
     * Daftar dokumen yang tersedia di laman Unduhan Admin.
     *
     * @return array<int, array{jenis: string, judul: string, ringkasan: string, meta: string}>
     */
    public function daftar(): array
    {
        return [
            [
                'jenis' => self::JENIS_PESERTA,
                'judul' => 'Tata Tertib Peserta Ujian',
                'ringkasan' => 'Aturan masuk ruang, login, token, sistem proteksi & blokir otomatis (klik kanan, pindah tab, split screen, floating window, watermark), serta daftar tautan resmi peserta.',
                'meta' => 'A4 Portrait · 1 Halaman · Kop & TTD QR Kepsek',
            ],
            [
                'jenis' => self::JENIS_PENGAWAS,
                'judul' => 'Tata Tertib Pengawas Ruang',
                'ringkasan' => 'Pedoman persiapan ruang & denah, presensi QR/koreksi, pembacaan token, monitoring & buka blokir peserta, reset perangkat, berita acara, serta tautan konsol pengawas.',
                'meta' => 'A4 Portrait · 1 Halaman · Kop & TTD QR Kepsek',
            ],
        ];
    }

    public function validJenis(string $jenis): bool
    {
        return in_array($jenis, [self::JENIS_PESERTA, self::JENIS_PENGAWAS], true);
    }

    public function buatPdf(School $sekolah, string $jenis, bool $monokrom = false): string
    {
        if (! $this->validJenis($jenis)) {
            throw new InvalidArgumentException("Jenis dokumen tata tertib tidak dikenal: {$jenis}");
        }

        $kop = KopSekolah::dari($sekolah);
        $kop['alamat'] = $sekolah->address;

        $settings = $sekolah->settings ?? [];
        $kepsekNama = trim((string) ($settings['kepala_sekolah'] ?? ''));
        $kepsekNip = trim((string) ($settings['kepala_sekolah_nip'] ?? ''));

        $isiQr = implode('|', array_filter([
            'TTD-KEPSEK',
            $sekolah->npsn ? 'NPSN:'.$sekolah->npsn : null,
            $sekolah->name,
            'DOKUMEN:TATA-TERTIB-'.strtoupper($jenis),
            $kepsekNama !== '' ? $kepsekNama : null,
        ]));

        $ttd = [
            'nama' => $kepsekNama !== '' ? $kepsekNama : $sekolah->name,
            'nip' => $kepsekNip !== '' ? $kepsekNip : null,
            'qr' => KodeQr::dataUri($isiQr, 180),
        ];

        $dokumen = $this->konten($sekolah, $jenis);

        return Pdf::loadView('kartu.tata-tertib', [
            'sekolah' => $kop,
            'dokumen' => $dokumen,
            'ttd' => $ttd,
            'monokrom' => $monokrom,
        ])->setPaper('a4', 'portrait')->output();
    }

    public function namaBerkas(string $jenis): string
    {
        return $jenis === self::JENIS_PENGAWAS
            ? 'tata-tertib-pengawas-ruang.pdf'
            : 'tata-tertib-peserta-ujian.pdf';
    }

    /**
     * @return array<string, mixed>
     */
    private function konten(School $sekolah, string $jenis): array
    {
        $base = rtrim(url('/'), '/');
        $slug = $sekolah->papan_slug ?: 'sekolah';

        if ($jenis === self::JENIS_PENGAWAS) {
            return [
                'badge' => 'Tata Tertib Pengawas',
                'judul' => 'Tata Tertib Pengawas Ruang Ujian CBT',
                'sub' => 'Pedoman pengawasan, verifikasi presensi, penanganan blokir, dan pelaporan sesi',
                'bagian' => [
                    [
                        'judul' => 'A. Persiapan Sebelum Sesi Dimulai',
                        'butir' => [
                            'Pengawas hadir di ruang panitia paling lambat 20 (dua puluh) menit sebelum ujian dimulai untuk mengambil map ruang, daftar hadir, dan akun/kode akses pengawas.',
                            'Memeriksa kesiapan fisik ruang, kesesuaian nomor meja & kursi dengan Denah Ruang, serta memastikan perangkat/lab atau koneksi Wi-Fi ruang berfungsi normal.',
                            'Membuka konsol Pengawas di browser, memilih ruang tugas, dan memastikan daftar peserta pada sesi tersebut sudah termuat.',
                        ],
                    ],
                    [
                        'judul' => 'B. Verifikasi Presensi, Token & Pengawasan Aktif',
                        'butir' => [
                            'Mempersilakan peserta duduk sesuai denah, memeriksa Kartu Peserta, lalu memverifikasi kehadiran melalui menu Presensi (pindai QR atau konfirmasi manual di menu Koreksi).',
                            'Membagikan atau membacakan Token Sesi dari menu Token Ruang apabila sesi mewajibkan token, dan memastikan tidak dibagikan ke luar ruang.',
                            'Memantau layar Monitoring Ruang secara berkala untuk melihat status peserta: belum hadir, sedang mengerjakan, selesai, terputus, atau terkunci/terblokir.',
                        ],
                    ],
                    [
                        'judul' => 'C. Penanganan Pelanggaran, Blokir & Insiden Teknis',
                        'butir' => [
                            'Jika peserta terblokir karena melewati ambang pelanggaran (keluar tab, split screen, floating window), periksa perangkat peserta terlebih dahulu sebelum membuka kunci sesi.',
                            'Jika perangkat peserta bermasalah (hang/ganti HP atau PC), lakukan Reset Sesi / pindah perangkat dari halaman detail peserta di menu Monitoring, dan catat kejadiannya.',
                            'Dilarang membocorkan soal, memotret layar soal, atau meninggalkan ruang ujian tanpa pengawas pengganti selama sesi berlangsung.',
                        ],
                    ],
                    [
                        'judul' => 'D. Penutupan Sesi & Berita Acara',
                        'butir' => [
                            'Memastikan seluruh peserta yang hadir telah berstatus Selesai sebelum meninggalkan ruangan.',
                            'Mengisi dan menandatangani Berita Acara Pelaksanaan Ujian serta Daftar Hadir, lalu menyerahkannya ke Panitia/Operator CBT.',
                        ],
                    ],
                ],
                'tautan_judul' => 'Tautan Konsol & Menu Pengawas di Sistem',
                'tautan' => [
                    ['label' => 'Login & Papan Tugas', 'url' => "{$base}/login → /pengawas"],
                    ['label' => 'Presensi & Koreksi', 'url' => '/pengawas/ruang/{id}/presensi'],
                    ['label' => 'Token Sesi Ruang', 'url' => '/pengawas/ruang/{id}/token'],
                    ['label' => 'Monitoring & Buka Blokir', 'url' => '/pengawas/ruang/{id}/monitoring'],
                    ['label' => 'Berita Acara Ruang', 'url' => '/pengawas/ruang/{id}/berita-acara'],
                    ['label' => 'Papan Pengawas Publik', 'url' => "{$base}/papan/{$slug}"],
                ],
                'catatan' => 'Disimpan di dalam map pengawas ruang ujian.',
            ];
        }

        return [
            'badge' => 'Tata Tertib Peserta',
            'judul' => 'Tata Tertib Peserta Ujian CBT',
            'sub' => 'Berlaku di seluruh ruang ujian berbasis komputer / gawai pada sistem CBT sekolah',
            'bagian' => [
                [
                    'judul' => 'A. Persiapan, Cek Ruang & Masuk Sistem',
                    'butir' => [
                        'Peserta hadir di lokasi ujian paling lambat 15 (lima belas) menit sebelum jadwal sesi dimulai dan memeriksa ruang serta nomor kursi melalui portal sekolah atau papan informasi.',
                        'Peserta wajib membawa Kartu Peserta Ujian yang sah dan dilarang mencoret-coret, melipat berlebihan, atau merusak kartu.',
                        'Peserta duduk sesuai nomor meja dan nomor kursi pada denah ruang, lalu membuka halaman login CBT dan masuk menggunakan Username serta Password masing-masing.',
                        'Peserta menunggu verifikasi kehadiran (pindai QR / konfirmasi pengawas) dan memasukkan Token Sesi yang dibagikan pengawas apabila ujian mewajibkan token.',
                    ],
                ],
                [
                    'judul' => 'B. Aturan Mengerjakan & Sistem Proteksi (Blokir Otomatis)',
                    'butir' => [
                        'Sistem mengaktifkan Kunci Klik Kanan & Salin (Copy/Paste): peserta dilarang menyalin soal, membuka DevTools/inspeksi, atau mengambil tangkapan layar (layar soal memuat tanda air/watermark identitas peserta).',
                        'Sistem mengaktifkan Deteksi Keluar Tab / Pindah Aplikasi: peserta dilarang berpindah tab browser, meminimalkan layar, membuka aplikasi lain, atau menggunakan notifikasi pop-up selama ujian.',
                        'Sistem memblokir Layar Terbagi (Split Screen) & Jendela Mengambang (Floating Window): peserta wajib menutup mode split screen/floating sebelum memulai ujian.',
                        'Jawaban tersimpan otomatis berkala; peserta tetap wajib menekan tombol Selesai / Kirim Jawaban sebelum meninggalkan ruang ujian.',
                    ],
                ],
                [
                    'judul' => 'C. Pelanggaran, Penguncian Sesi & Sanksi',
                    'butir' => [
                        'Setiap pelanggaran proteksi dihitung oleh sistem. Apabila mencapai ambang batas pelanggaran, sesi ujian peserta otomatis TERKUNCI / TERBLOKIR.',
                        'Peserta yang sesinya terkunci atau mengalami kendala teknis wajib melapor dengan tenang kepada Pengawas Ruang untuk verifikasi dan pembukaan kunci (bila dinilai wajar).',
                        'Kecurangan berat yang dicatat pada Berita Acara Ujian dapat berakibat pembatalan keikutsertaan atau nilai pada mata pelajaran terkait.',
                    ],
                ],
            ],
            'tautan_judul' => 'Tautan Resmi Sistem untuk Peserta',
            'tautan' => [
                ['label' => 'Login & Ruang Ujian', 'url' => "{$base}/login"],
                ['label' => 'Cek Ruang & Nomor Kursi', 'url' => "{$base}/ruang/{$slug}"],
                ['label' => 'Jadwal Ujian Sekolah', 'url' => "{$base}/jadwal/{$slug}"],
                ['label' => 'Portal Informasi & Wali', 'url' => "{$base}/info/{$slug}"],
            ],
            'catatan' => 'Tempel di papan pengumuman atau pintu masuk ruang ujian.',
        ];
    }
}
