<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Identity\Models\StudentProfile;
use App\Domain\Tenancy\Services\PengaturanAiSekolah;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\KlienAi;
use App\Support\Ai\UrlPenyedia;
use Illuminate\Support\Facades\Cache;

/**
 * Penerjemah butir soal ujian menggunakan konfigurasi AI sekolah (`/admin/pengaturan`).
 *
 * Hanya menerjemahkan teks soal, opsi jawaban, dan sub-butir ke bahasa target
 * siswa khusus; prompt mengunci AI agar tidak menjawab atau memberi petunjuk.
 */
class PenerjemahSoalAi
{
    private const BATAS_WAKTU = 45;

    private const BATAS_TOKEN = 2500;

    public function __construct(
        private readonly PengaturanAiSekolah $pengaturan,
        private readonly KlienAi $klien,
    ) {}

    /**
     * Terjemahkan satu snapshot soal ke bahasa target siswa.
     *
     * @return array{bahasa: string, rtl: bool, soal: string, opsi: array<string, string>, butir: array<string, string>}
     *
     * @throws GalatPenyedia
     */
    public function terjemahkan(ExamQuestion $soal, string $kodeBahasa, ?int $schoolId = null): array
    {
        $infoBahasa = StudentProfile::BAHASA_TERJEMAHAN[$kodeBahasa] ?? null;

        if ($infoBahasa === null) {
            throw new GalatPenyedia('Bahasa terjemahan tidak dikenali.');
        }

        $konfigurasi = $this->konfigurasi($schoolId);
        UrlPenyedia::pastikan((string) $konfigurasi['base_url']);

        $sumber = $this->ekstrakTeks($soal);
        $kunciCache = $this->kunciCache($soal->id, $kodeBahasa, $sumber);

        /** @var array{bahasa: string, rtl: bool, soal: string, opsi: array<string, string>, butir: array<string, string>}|null $tersimpan */
        $tersimpan = Cache::get($kunciCache);

        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $keluaran = $this->klien->kirim($konfigurasi, [
            ['role' => 'system', 'content' => $this->instruksi($infoBahasa['nama'], $infoBahasa['label'])],
            ['role' => 'user', 'content' => $this->permintaan($sumber)],
        ]);

        $hasil = $this->normalkan($keluaran, $sumber, $kodeBahasa, $infoBahasa['rtl']);

        Cache::put($kunciCache, $hasil, now()->addHours(24));

        return $hasil;
    }

    /**
     * Periksa apakah terjemahan sudah tersedia di cache tanpa menghubungi penyedia AI.
     *
     * Tetap memvalidasi konfigurasi AI sekolah agar sekolah yang belum aktif
     * langsung gagal sebelum masuk antrean.
     *
     * @return array{bahasa: string, rtl: bool, soal: string, opsi: array<string, string>, butir: array<string, string>}|null
     *
     * @throws GalatPenyedia
     */
    public function dariCache(ExamQuestion $soal, string $kodeBahasa, ?int $schoolId = null): ?array
    {
        $infoBahasa = StudentProfile::BAHASA_TERJEMAHAN[$kodeBahasa] ?? null;

        if ($infoBahasa === null) {
            throw new GalatPenyedia('Bahasa terjemahan tidak dikenali.');
        }

        $konfigurasi = $this->konfigurasi($schoolId);
        UrlPenyedia::pastikan((string) $konfigurasi['base_url']);

        $sumber = $this->ekstrakTeks($soal);
        $kunciCache = $this->kunciCache($soal->id, $kodeBahasa, $sumber);

        /** @var array{bahasa: string, rtl: bool, soal: string, opsi: array<string, string>, butir: array<string, string>}|null $tersimpan */
        $tersimpan = Cache::get($kunciCache);

        return is_array($tersimpan) ? $tersimpan : null;
    }

    /**
     * @return array{soal: string, opsi: array<string, string>, butir: array<string, string>}
     */
    private function ekstrakTeks(ExamQuestion $soal): array
    {
        $teksSoal = is_array($soal->soal_json) ? (string) ($soal->soal_json['teks'] ?? '') : '';

        return [
            'soal' => $teksSoal,
            'opsi' => $this->ekstrakKelompok($soal->opsi_json),
            'butir' => $this->ekstrakKelompok($soal->butir_json),
        ];
    }

    /**
     * @param  mixed  $daftar
     * @return array<string, string>
     */
    private function ekstrakKelompok(mixed $daftar): array
    {
        if (! is_array($daftar)) {
            return [];
        }

        $hasil = [];

        foreach ($daftar as $item) {
            if (! is_array($item) || ! isset($item['kunci'])) {
                continue;
            }

            $kunci = (string) $item['kunci'];
            $teks = is_array($item['teks'] ?? null)
                ? (string) ($item['teks']['teks'] ?? '')
                : (string) ($item['teks'] ?? '');

            if (trim($teks) !== '') {
                $hasil[$kunci] = $teks;
            }
        }

        return $hasil;
    }

    /**
     * @param  array{soal: string, opsi: array<string, string>, butir: array<string, string>}  $sumber
     */
    private function kunciCache(int $soalId, string $kodeBahasa, array $sumber): string
    {
        $sidik = md5((string) json_encode($sumber));

        return "terjemahan_soal:{$soalId}:{$kodeBahasa}:{$sidik}";
    }

    private function instruksi(string $namaBahasa, string $labelBahasa): string
    {
        return <<<TXT
            Anda adalah penerjemah soal ujian sekolah dari Bahasa Indonesia ke Bahasa {$namaBahasa} ({$labelBahasa}).
            Aturan ketat:
            1. Terjemahkan HANYA teks soal, opsi jawaban, dan sub-butir ke Bahasa {$namaBahasa} secara akurat dan alami.
            2. Pertahankan seluruh tag HTML (<p>, <strong>, <em>, <br>, <ul>, <li>, <img>, dll.), penanda rumpang seperti {{1}}, {{2}}, serta rumus matematika/LaTeX (\$...\$, \$\$...\$\$, \\(...\\)) tanpa mengubah strukturnya.
            3. JANGAN menjawab soal, JANGAN memberi petunjuk jawaban, dan JANGAN menambahkan penjelasan atau catatan apa pun.
            4. Balas HANYA dengan satu objek JSON valid dengan kunci persis:
               {"soal":"<html terjemahan>","opsi":{"<kunci>":"<html terjemahan>"},"butir":{"<kunci>":"<html terjemahan>"}}
               Gunakan objek kosong {} untuk opsi atau butir jika tidak ada di masukan.
            TXT;
    }

    /**
     * @param  array{soal: string, opsi: array<string, string>, butir: array<string, string>}  $sumber
     */
    private function permintaan(array $sumber): string
    {
        return "Terjemahkan konten JSON berikut:\n".json_encode($sumber, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $keluaran
     * @param  array{soal: string, opsi: array<string, string>, butir: array<string, string>}  $sumber
     * @return array{bahasa: string, rtl: bool, soal: string, opsi: array<string, string>, butir: array<string, string>}
     */
    private function normalkan(array $keluaran, array $sumber, string $kodeBahasa, bool $rtl): array
    {
        $soal = is_string($keluaran['soal'] ?? null) && trim($keluaran['soal']) !== ''
            ? $keluaran['soal']
            : $sumber['soal'];

        $opsi = [];
        $opsiKeluaran = is_array($keluaran['opsi'] ?? null) ? $keluaran['opsi'] : [];

        foreach ($sumber['opsi'] as $kunci => $asli) {
            $terjemahan = $opsiKeluaran[$kunci] ?? null;
            $opsi[$kunci] = is_string($terjemahan) && trim($terjemahan) !== '' ? $terjemahan : $asli;
        }

        $butir = [];
        $butirKeluaran = is_array($keluaran['butir'] ?? null) ? $keluaran['butir'] : [];

        foreach ($sumber['butir'] as $kunci => $asli) {
            $terjemahan = $butirKeluaran[$kunci] ?? null;
            $butir[$kunci] = is_string($terjemahan) && trim($terjemahan) !== '' ? $terjemahan : $asli;
        }

        return [
            'bahasa' => $kodeBahasa,
            'rtl' => $rtl,
            'soal' => $soal,
            'opsi' => $opsi,
            'butir' => $butir,
        ];
    }

    /**
     * @return array{base_url:string, model:string, api_key:string, batas_token:int, batas_waktu:int}
     *
     * @throws GalatPenyedia
     */
    private function konfigurasi(?int $schoolId): array
    {
        $pengaturan = $this->pengaturan->ambil($schoolId);

        if ($pengaturan === null || ! $pengaturan->siap()) {
            throw GalatPenyedia::belumDiatur();
        }

        $kunci = $pengaturan->kunciApi();

        if (blank($kunci)) {
            throw GalatPenyedia::belumDiatur();
        }

        return [
            'base_url' => (string) $pengaturan->base_url,
            'model' => (string) $pengaturan->model,
            'api_key' => $kunci,
            'batas_token' => self::BATAS_TOKEN,
            'batas_waktu' => self::BATAS_WAKTU,
        ];
    }
}
