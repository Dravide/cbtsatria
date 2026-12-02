<?php

namespace App\Domain\Question\Services;

use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionBlueprint;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Services\PengaturanAiSekolah;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\KlienAi;
use Illuminate\Support\Collection;

/**
 * Menyusun draf kisi-kisi soal (CP/KD, materi pokok, indikator, dan level kognitif)
 * dari butir soal yang sudah terpasang di suatu QuestionPackage.
 */
class PenyusunKisiKisiAi
{
    /** Maksimal butir per permintaan agar keluaran JSON model tidak terpotong. */
    public const UKURAN_BATCH = 15;

    private const BATAS_TOKEN_MAKS = 12000;

    private const BATAS_WAKTU_MAKS = 180;

    public function __construct(
        private readonly PengaturanAiSekolah $pengaturan,
        private readonly KlienAi $klien,
    ) {}

    /**
     * Deteksi otomatis daftar CP / TP / Fokus Materi berdasarkan isi soal di paket.
     *
     * @return array{arahan_cp: string, model: string}
     *
     * @throws GalatPenyedia
     */
    public function usulkanArahanCp(QuestionPackage $paket, string $kurikulum): array
    {
        $paket->loadMissing(['subject:id,name', 'butir.question']);
        $konfigurasi = $this->konfigurasi(4000, 90);

        $ringkasanButir = $paket->butir
            ->sortBy('position')
            ->values()
            ->take(60)
            ->map(function (QuestionPackageItem $item, int $idx): string {
                $soal = $item->question;
                $teks = $soal !== null ? $this->ringkasTeks($soal->prompt_json, 160) : '';
                $jenis = $soal?->question_type?->label() ?? 'Soal';

                return sprintf('%d. [%s] %s', $idx + 1, $jenis, $teks);
            })
            ->implode("\n");

        $labelKurikulum = QuestionBlueprint::KURIKULUM[$kurikulum] ?? QuestionBlueprint::KURIKULUM['merdeka'];
        $mapel = $paket->subject?->name ?? 'Umum';
        $tingkat = $paket->grade_level ?: '-';

        $pesan = [
            [
                'role' => 'system',
                'content' => 'Anda adalah pakar kurikulum pendidikan Indonesia. Kembalikan hanya objek JSON valid tanpa markdown.',
            ],
            [
                'role' => 'user',
                'content' => <<<PROMPT
Analisis daftar soal dari paket ujian berikut lalu rumuskan ringkasan **Arahan CP / TP / Fokus Materi** yang akurat dalam Bahasa Indonesia untuk memandu penyusunan kisi-kisi resmi.

Informasi Paket:
- Nama Paket: {$paket->name}
- Mata Pelajaran: {$mapel}
- Kelas / Tingkat: {$tingkat}
- Kerangka Kurikulum: {$labelKurikulum}

Cuplikan Isi Soal:
{$ringkasanButir}

Kembalikan JSON dengan format PERSIS:
{
  "arahan_cp": "Teks ringkas 2-4 kalimat berisi elemen CP/KD utama, topik/materi inti yang diujikan, serta sebaran fokus kompetensi."
}
PROMPT,
            ],
        ];

        $hasil = $this->klien->kirim($konfigurasi, $pesan);
        $arahan = trim((string) ($hasil['arahan_cp'] ?? ''));

        if ($arahan === '') {
            throw GalatPenyedia::keluaranTidakSah('AI tidak mengembalikan ringkasan CP/TP yang dapat dibaca.');
        }

        return [
            'arahan_cp' => $arahan,
            'model' => $konfigurasi['model'],
        ];
    }

    /**
     * Susun item kisi-kisi untuk satu batch QuestionPackageItem (maks 15 butir).
     *
     * @param  Collection<int, QuestionPackageItem>  $items
     * @param  array{kurikulum?:string, gaya_indikator?:string, arahan_cp?:?string}  $opsi
     * @return array{
     *     items: array<int, array{
     *         question_id: int,
     *         cp_kd: string,
     *         materi_pokok: string,
     *         indikator_soal: string,
     *         level_kognitif: string,
     *         dimensi_kognitif: string,
     *         kunci_singkat: string
     *     }>,
     *     model: string
     * }
     *
     * @throws GalatPenyedia
     */
    public function susunBatch(QuestionPackage $paket, Collection $items, array $opsi): array
    {
        if ($items->isEmpty()) {
            return ['items' => [], 'model' => ''];
        }

        $paket->loadMissing('subject:id,name');
        $konfigurasi = $this->konfigurasi(
            min(self::BATAS_TOKEN_MAKS, max(2500, $items->count() * 600)),
            min(self::BATAS_WAKTU_MAKS, max(60, 30 + $items->count() * 8)),
        );

        $kurikulum = (string) ($opsi['kurikulum'] ?? 'merdeka');
        $gaya = (string) ($opsi['gaya_indikator'] ?? 'abcd');
        $arahan = trim((string) ($opsi['arahan_cp'] ?? ''));

        $labelKurikulum = QuestionBlueprint::KURIKULUM[$kurikulum] ?? QuestionBlueprint::KURIKULUM['merdeka'];
        $labelGaya = QuestionBlueprint::GAYA_INDIKATOR[$gaya] ?? QuestionBlueprint::GAYA_INDIKATOR['abcd'];
        $mapel = $paket->subject?->name ?? 'Mata Pelajaran';
        $tingkat = $paket->grade_level ?: '-';
        $arahanTeks = $arahan !== ''
            ? $arahan
            : '(Tidak diisi manual — deteksi otomatis CP/KD dan materi paling tepat sesuai mapel, tingkat, serta teks soal.)';

        $daftarInput = $items->map(function (QuestionPackageItem $item): array {
            $soal = $item->question;

            return [
                'question_id' => (int) $item->question_id,
                'nomor_urut' => (int) $item->position,
                'kode' => (string) ($soal?->code ?? ''),
                'jenis' => $soal?->question_type?->label() ?? 'Soal',
                'tingkat_kesulitan' => (string) ($soal?->difficulty ?? 'sedang'),
                'bobot' => $item->bobotBerlaku(),
                'teks_soal' => $soal !== null ? $this->ringkasTeks($soal->prompt_json, 450, $soal->media->isNotEmpty()) : '',
                'kunci_dan_pembahasan' => $soal !== null ? $this->ringkasKunciPembahasan($soal) : '',
            ];
        })->values()->all();

        $jsonInput = json_encode($daftarInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $pesan = [
            [
                'role' => 'system',
                'content' => 'Anda menyusun kisi-kisi penulisan soal resmi sekolah di Indonesia. Kembalikan HANYA JSON valid dengan kunci "items".',
            ],
            [
                'role' => 'user',
                'content' => <<<PROMPT
Susun kisi-kisi penulisan soal untuk butir-butir paket berikut dalam Bahasa Indonesia baku.

Konteks Paket:
- Paket: {$paket->name}
- Mata Pelajaran: {$mapel}
- Kelas / Tingkat: {$tingkat}
- Kurikulum: {$labelKurikulum}
- Gaya Kalimat Indikator: {$labelGaya}
- Arahan CP/TP/Materi: {$arahanTeks}

Aturan Wajib:
1. Kembalikan SATU objek untuk setiap `question_id` di daftar input.
2. `level_kognitif` hanya boleh bernilai `"L1"`, `"L2"`, atau `"L3"`:
   - `L1` = Pengetahuan & Pemahaman (`C1` atau `C2`)
   - `L2` = Aplikasi (`C3`)
   - `L3` = Penalaran / HOTS (`C4`, `C5`, atau `C6`)
3. `dimensi_kognitif` diisi kode Taksonomi Bloom (`C1`..`C6`) yang selaras dengan `level_kognitif`.
4. `indikator_soal` harus spesifik mengacu isi soal (mis. "Disajikan ..., peserta didik dapat ...").
5. `kunci_singkat` berisi ringkasan kunci atau kata kunci rubrik ≤ 100 karakter.

Data Butir Paket:
{$jsonInput}

Format JSON keluaran:
{
  "items": [
    {
      "question_id": 123,
      "cp_kd": "Elemen / CP / KD ringkas",
      "materi_pokok": "Nama materi pokok",
      "indikator_soal": "Kalimat indikator soal",
      "level_kognitif": "L2",
      "dimensi_kognitif": "C3",
      "kunci_singkat": "C"
    }
  ]
}
PROMPT,
            ],
        ];

        $keluaran = $this->klien->kirim($konfigurasi, $pesan);
        $barisMentah = $keluaran['items'] ?? null;

        if (! is_array($barisMentah) || $barisMentah === []) {
            throw GalatPenyedia::keluaranTidakSah('AI tidak mengembalikan daftar butir kisi-kisi yang valid.');
        }

        $terpetakan = [];
        foreach ($barisMentah as $baris) {
            if (! is_array($baris) || ! isset($baris['question_id'])) {
                continue;
            }
            $qid = (int) $baris['question_id'];
            $level = $this->normalisasiLevel((string) ($baris['level_kognitif'] ?? 'L2'));
            $dimensi = $this->normalisasiDimensi((string) ($baris['dimensi_kognitif'] ?? ''), $level);

            $terpetakan[$qid] = [
                'question_id' => $qid,
                'cp_kd' => $this->bersihSingkat((string) ($baris['cp_kd'] ?? ''), 'Capaian pembelajaran sesuai paket'),
                'materi_pokok' => mb_substr($this->bersihSingkat((string) ($baris['materi_pokok'] ?? ''), $mapel), 0, 250, 'UTF-8'),
                'indikator_soal' => $this->bersihSingkat((string) ($baris['indikator_soal'] ?? ''), 'Peserta didik dapat menyelesaikan soal sesuai materi.'),
                'level_kognitif' => $level,
                'dimensi_kognitif' => $dimensi,
                'kunci_singkat' => mb_substr(trim((string) ($baris['kunci_singkat'] ?? '')), 0, 240, 'UTF-8'),
            ];
        }

        if ($terpetakan === []) {
            throw GalatPenyedia::keluaranTidakSah('Format `question_id` pada hasil AI kisi-kisi tidak cocok.');
        }

        return [
            'items' => array_values($terpetakan),
            'model' => $konfigurasi['model'],
        ];
    }

    /**
     * @return array{base_url: string, model: string, api_key: string, batas_token: int, batas_waktu: int}
     */
    private function konfigurasi(int $batasToken, int $batasWaktu): array
    {
        $pengaturan = $this->pengaturan->ambil();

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
            'batas_token' => $batasToken,
            'batas_waktu' => $batasWaktu,
        ];
    }

    /** @param array<string, mixed>|null $json */
    private function ringkasTeks(?array $json, int $maksKarakter, bool $adaMedia = false): string
    {
        if ($json === null) {
            return $adaMedia ? '[Soal memiliki stimulus media gambar/audio]' : '';
        }

        $mentah = (string) ($json['teks'] ?? $json['text'] ?? $json['html'] ?? '');
        $bersih = trim((string) preg_replace('/\s+/', ' ', strip_tags($mentah)));

        if ($adaMedia) {
            $bersih = trim($bersih.' [Ada stimulus media]');
        }

        return mb_substr($bersih, 0, $maksKarakter, 'UTF-8');
    }

    private function ringkasKunciPembahasan(Question $soal): string
    {
        $kunci = $soal->answer_key_json ?? [];
        $teksKunci = '';

        if (isset($kunci['kunci']) && is_string($kunci['kunci'])) {
            $teksKunci = $kunci['kunci'];
        } elseif (isset($kunci['kunci']) && is_array($kunci['kunci'])) {
            $teksKunci = implode(', ', array_map('strval', $kunci['kunci']));
        } elseif ($soal->relationLoaded('options')) {
            $benar = $soal->options->where('is_correct', true)->pluck('option_key')->all();
            if ($benar !== []) {
                $teksKunci = implode(', ', $benar);
            }
        }

        $pembahasan = $this->ringkasTeks($soal->explanation_json, 160);

        return trim(($teksKunci !== '' ? "Kunci: {$teksKunci}. " : '').$pembahasan);
    }

    private function normalisasiLevel(string $nilai): string
    {
        $atas = strtoupper(trim($nilai));

        if (str_contains($atas, 'L1') || str_contains($atas, 'C1') || str_contains($atas, 'C2')) {
            return 'L1';
        }

        if (str_contains($atas, 'L3') || str_contains($atas, 'C4') || str_contains($atas, 'C5') || str_contains($atas, 'C6')) {
            return 'L3';
        }

        return 'L2';
    }

    private function normalisasiDimensi(string $nilai, string $levelFallback): string
    {
        if (preg_match('/C[1-6]/i', $nilai, $cocok) === 1) {
            return strtoupper($cocok[0]);
        }

        return match ($levelFallback) {
            'L1' => 'C2',
            'L3' => 'C4',
            default => 'C3',
        };
    }

    private function bersihSingkat(string $nilai, string $cadangan): string
    {
        $bersih = trim((string) preg_replace('/\s+/', ' ', $nilai));

        return $bersih !== '' ? $bersih : $cadangan;
    }
}
