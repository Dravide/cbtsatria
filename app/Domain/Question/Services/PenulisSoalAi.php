<?php

namespace App\Domain\Question\Services;

use App\Domain\Academic\Models\Subject;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Support\PembersihHtml;
use App\Domain\Question\Support\SkemaJenisSoal;
use App\Domain\Tenancy\Services\PengaturanAiSekolah;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\KlienAi;
use App\Support\Ai\UrlPenyedia;
use Illuminate\Validation\ValidationException;

/**
 * Menyusun draf soal dari LLM untuk pratinjau/builder (tidak menyimpan ke DB); satu soal cacat membatalkan seluruh paket permintaan.
 * HTML dibersihkan dulu sebelum validasi `SkemaJenisSoal`, dan `bangun()` memetakan serta memvalidasi ulang kiriman peramban sebelum disimpan lewat `BankSoalService::buat()`.
 */
class PenulisSoalAi
{
    /**
     * Jenis soal yang boleh dihasilkan AI (`Media` dikecualikan karena butuh berkas stimulus).
     *
     * @var array<int, string>
     */
    public const JENIS_DIDUKUNG = [
        JenisSoal::PilihanGanda->value,
        JenisSoal::JawabanGanda->value,
        JenisSoal::BenarSalah->value,
        JenisSoal::IsianSingkat->value,
        JenisSoal::IsianRumpang->value,
        JenisSoal::Menjodohkan->value,
        JenisSoal::Mengurutkan->value,
        JenisSoal::Angka->value,
        JenisSoal::Uraian->value,
    ];

    /** Batas soal per permintaan agar keluaran JSON tidak terpotong `max_tokens` penyedia. */
    public const BATAS_JUMLAH = 10;

    private const HURUF_OPSI = ['a', 'b', 'c', 'd'];

    /** Batas atas anggaran token saat batas per-soal di pengaturan dikalikan jumlah soal. */
    private const BATAS_TOKEN_MAKS = 16000;

    /** Tambahan waktu tunggu per soal setelah yang pertama, detik. */
    private const TAMBAHAN_WAKTU = 20;

    /** Batas waktu tertinggi, detik. Sepuluh soal: 45 + 9 x 20 = 225. */
    private const BATAS_WAKTU_MAKS = 240;

    public function __construct(
        private readonly PengaturanAiSekolah $pengaturan,
        private readonly KlienAi $klien,
        private readonly PembersihHtml $pembersih,
        private readonly SkemaJenisSoal $skema,
    ) {}

    /**
     * Susun satu atau beberapa soal dalam satu permintaan; satu soal cacat membatalkan seluruh hasil.
     *
     * @return array<int, array{
     *     judul: string,
     *     jenis: string,
     *     pertanyaan: string,
     *     pembahasan: string|null,
     *     opsi: array<int, array{kunci: string, teks: string}>,
     *     kunci: array<int, string>,
     *     varian: array<int, string>,
     *     rumpang: array<int, array<int, string>>,
     *     butir: array<int, array{kunci: string, grup: string, teks: string, pasangan: string|null}>,
     *     pasangan: array<string, string>,
     *     urutan: array<int, string>,
     *     nilai: float|null,
     *     toleransi: float,
     *     satuan: string|null,
     *     rubrik: array<int, array{kriteria: string, keterangan: string, skor_maks: int}>
     * }>
     *
     * @throws GalatPenyedia
     * @throws ValidationException
     */
    public function susun(int $subjectId, JenisSoal $jenis, string $topik, string $tingkat, int $jumlah = 1): array
    {
        // Patok batas di service agar pemanggil non-controller (artisan/job) tidak bisa meminta berlebihan.
        $jumlah = max(1, min(self::BATAS_JUMLAH, $jumlah));

        $konfigurasi = $this->konfigurasi($jumlah);

        $mapel = Subject::query()->find($subjectId);

        // Validasi ulang URL penyedia (SSRF guard) karena nilai di DB bisa berubah di luar jalur simpan UI.
        UrlPenyedia::pastikan((string) $konfigurasi['base_url']);

        $mentah = $this->klien->kirim($konfigurasi, [
            ['role' => 'system', 'content' => $this->instruksi($jenis, $jumlah)],
            ['role' => 'user', 'content' => $this->permintaan($mapel?->name ?? 'umum', $topik, $tingkat, $jumlah)],
        ]);

        $hasil = [];

        foreach ($this->daftarSoal($mentah, $jumlah) as $satu) {
            $peta = $this->petakan($jenis, $satu);

            // Validasi keluaran model di server sebelum dikembalikan agar draf cacat tidak lolos ke form.
            $this->skema->validasi(
                $jenis,
                $peta['kunci_mentah'],
                $peta['bobot'],
                $peta['opsi_mentah'],
                $peta['butir_mentah'],
                $peta['rubrik_mentah'],
                ['bobot' => $peta['bobot']],
                // Sertakan teks pertanyaan agar jumlah penanda rumpang `{{n}}` ikut divalidasi.
                $peta['kiriman']['pertanyaan'],
            );

            $hasil[] = $peta['kiriman'];
        }

        return $hasil;
    }

    /**
     * Susun satu jenis atau campuran beberapa jenis soal, membagi rata `$jumlah` ke seluruh jenis.
     *
     * @param  array<int, string>  $jenis
     * @return array<int, array<string, mixed>>
     *
     * @throws GalatPenyedia
     * @throws ValidationException
     */
    public function susunCampuran(int $subjectId, array $jenis, string $topik, string $tingkat, int $jumlah): array
    {
        $hasil = [];
        $dasar = intdiv($jumlah, count($jenis));
        $sisa = $jumlah % count($jenis);

        foreach ($jenis as $i => $satu) {
            $bagian = max(1, $dasar + ($i < $sisa ? 1 : 0));

            $hasil = [
                ...$hasil,
                ...$this->susun(
                    $subjectId,
                    JenisSoal::from($satu),
                    $topik,
                    $tingkat,
                    $bagian,
                ),
            ];
        }

        return $hasil;
    }

    /**
     * Ubah payload pratinjau dari peramban menjadi payload `BankSoalService::buat()` dengan validasi ulang `SkemaJenisSoal`.
     * `code` dibiarkan null agar dibangkitkan `BankSoalService` di dalam transaksi simpan.
     *
     * @param  array<string, mixed>  $soal
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function bangun(array $soal, int $subjectId, string $tingkat = 'sedang'): array
    {
        $jenis = JenisSoal::tryFrom((string) ($soal['jenis'] ?? ''));

        if ($jenis === null || ! in_array($jenis->value, self::JENIS_DIDUKUNG, true)) {
            throw ValidationException::withMessages([
                'soal' => 'Ada soal yang jenisnya belum bisa disimpan dari hasil AI.',
            ]);
        }

        // Konversi ke bentuk mentah agar seluruh normalisasi dan validasi tetap lewat satu jalur `petakan()`.
        $mentah = $this->mentahDariKiriman($jenis, $soal);
        $peta = $this->petakan($jenis, $mentah);

        $this->skema->validasi(
            $jenis,
            $peta['kunci_mentah'],
            $peta['bobot'],
            $peta['opsi_mentah'],
            $peta['butir_mentah'],
            $peta['rubrik_mentah'],
            ['bobot' => $peta['bobot']],
            $peta['kiriman']['pertanyaan'],
        );

        $k = $peta['kiriman'];

        return [
            'subject_id' => $subjectId,
            'code' => null,
            'title' => $k['judul'] !== '' ? $k['judul'] : mb_substr(trim(strip_tags($k['pertanyaan'])), 0, 120),
            'question_type' => $jenis->value,
            'difficulty' => in_array($tingkat, ['mudah', 'sedang', 'sulit'], true) ? $tingkat : 'sedang',
            'status' => 'draft',
            'prompt_json' => ['teks' => $k['pertanyaan']],
            'explanation_json' => $k['pembahasan'] === null ? null : ['teks' => $k['pembahasan']],
            'answer_key_json' => $peta['kunci_mentah'],
            // Uraian memakai total skor rubrik sebagai bobot sesuai syarat `SkemaJenisSoal`.
            'scoring_config_json' => ['bobot' => $peta['bobot']],
            'opsi' => $peta['opsi_mentah'],
            'butir' => $peta['butir_mentah'],
            'rubrik' => array_map(fn (array $r) => [
                'criterion' => $r['criterion'],
                'description' => $r['description'],
                'max_score' => $r['max_score'],
                'position' => $r['position'],
            ], $peta['rubrik_mentah']),
        ];
    }

    /**
     * Ubah bentuk kiriman peramban menjadi struktur mentah untuk diproses `petakan()`.
     *
     * @param  array<string, mixed>  $soal
     * @return array<string, mixed>
     */
    private function mentahDariKiriman(JenisSoal $jenis, array $soal): array
    {
        $dasar = [
            'judul' => (string) ($soal['judul'] ?? ''),
            'pertanyaan' => (string) ($soal['pertanyaan'] ?? ''),
            'pembahasan' => $soal['pembahasan'] ?? null,
        ];

        return match ($jenis) {
            JenisSoal::PilihanGanda, JenisSoal::JawabanGanda, JenisSoal::BenarSalah => $dasar + [
                'opsi' => is_array($soal['opsi'] ?? null) ? $soal['opsi'] : [],
                'kunci' => is_array($soal['kunci'] ?? null) ? $soal['kunci'] : [],
            ],

            JenisSoal::IsianSingkat => $dasar + [
                'kunci' => is_array($soal['varian'] ?? null) ? $soal['varian'] : [],
            ],

            JenisSoal::IsianRumpang => $dasar + [
                'rumpang' => is_array($soal['rumpang'] ?? null) ? $soal['rumpang'] : [],
            ],

            JenisSoal::Menjodohkan => $dasar + [
                'butir' => is_array($soal['butir'] ?? null) ? $soal['butir'] : [],
                'pasangan' => is_array($soal['pasangan'] ?? null) ? $soal['pasangan'] : [],
            ],

            JenisSoal::Mengurutkan => $dasar + [
                'butir' => is_array($soal['butir'] ?? null) ? $soal['butir'] : [],
                'urutan' => is_array($soal['urutan'] ?? null) ? $soal['urutan'] : [],
            ],

            JenisSoal::Angka => $dasar + [
                'nilai' => $soal['nilai'] ?? null,
                'toleransi' => $soal['toleransi'] ?? 0,
                'satuan' => $soal['satuan'] ?? null,
            ],

            JenisSoal::Uraian => $dasar + [
                'rubrik' => is_array($soal['rubrik'] ?? null) ? $soal['rubrik'] : [],
            ],

            default => $dasar,
        };
    }

    /**
     * Susun konfigurasi `KlienAi` dengan `batas_token` dan `batas_waktu` diskalakan menurut jumlah soal.
     *
     * @return array{base_url:string, model:string, api_key:string, batas_token:int, batas_waktu:int}
     */
    private function konfigurasi(int $jumlah): array
    {
        $pengaturan = $this->pengaturan->ambil();

        if ($pengaturan === null || ! $pengaturan->siap()) {
            throw GalatPenyedia::belumDiatur();
        }

        // `kunciApi()` bisa null jika dekripsi gagal (mis. APP_KEY berubah); perlakukan sebagai belum diatur.
        $kunci = $pengaturan->kunciApi();

        if (blank($kunci)) {
            throw GalatPenyedia::belumDiatur();
        }

        return [
            'base_url' => (string) $pengaturan->base_url,
            'model' => (string) $pengaturan->model,
            'api_key' => $kunci,
            'batas_token' => min(
                self::BATAS_TOKEN_MAKS,
                (int) ($pengaturan->batas_token ?: 1500) * $jumlah,
            ),
            'batas_waktu' => min(
                self::BATAS_WAKTU_MAKS,
                KlienAi::BATAS_WAKTU + ($jumlah - 1) * self::TAMBAHAN_WAKTU,
            ),
        ];
    }

    /**
     * Susun instruksi sistem per jenis soal; untuk `$jumlah > 1` dibungkus `{"soal":[...]}` karena `KlienAi::urai()` mewajibkan objek JSON.
     */
    private function instruksi(JenisSoal $jenis, int $jumlah = 1): string
    {
        $awalan = <<<'TXT'
            Anda penulis soal ujian untuk sekolah menengah di Indonesia.
            Tulis dalam Bahasa Indonesia yang baku dan jelas.
            Seluruh teks boleh memuat HTML sederhana (<p>, <b>, <i>, <sup>, <sub>), tanpa CSS dan tanpa gambar.
            Balas HANYA dengan satu objek JSON, tanpa penjelasan di luar JSON.

            TXT;

        $bentuk = match ($jenis) {
            JenisSoal::PilihanGanda => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "opsi":[{"kunci":"a","teks":"..."},{"kunci":"b","teks":"..."},{"kunci":"c","teks":"..."},{"kunci":"d","teks":"..."}],
                 "kunci":["a"]}
                Aturan: tepat empat opsi dengan kunci a, b, c, d; "kunci" berisi TEPAT SATU huruf;
                pengecoh harus masuk akal, bukan jawaban yang jelas salah.

                TXT,

            JenisSoal::JawabanGanda => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "opsi":[{"kunci":"a","teks":"..."},{"kunci":"b","teks":"..."},{"kunci":"c","teks":"..."},{"kunci":"d","teks":"..."}],
                 "kunci":["a","c"]}
                Aturan: empat sampai lima opsi dengan kunci a, b, c, d (dan e bila perlu);
                "kunci" berisi DUA sampai TIGA huruf yang benar - tidak pernah satu, dan tidak pernah semua.
                Pertanyaannya harus menyatakan bahwa jawabannya bisa lebih dari satu
                (mis. "Manakah pernyataan berikut yang BENAR?").

                TXT,

            JenisSoal::BenarSalah => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "opsi":[{"kunci":"b","teks":"Benar"},{"kunci":"s","teks":"Salah"}],
                 "kunci":["b"]}
                Aturan: "opsi" SELALU tepat dua, dengan kunci "b" (Benar) dan "s" (Salah);
                "kunci" berisi TEPAT SATU dari "b" atau "s". Pernyataan harus utuh dan
                benar-benar bisa dinilai benar atau salah, tanpa kata "tidak selalu".

                TXT,

            JenisSoal::IsianSingkat => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "opsi":[],"kunci":["jawaban yang diterima","ejaan lain yang juga benar"]}
                Aturan: jawaban singkat, satu sampai tiga kata. Sebutkan bentuk alternatif yang
                sama-sama benar (singkatan, tanpa spasi, beda huruf besar) supaya siswa yang
                menjawab benar tidak dinilai salah karena ejaan.

                TXT,

            JenisSoal::IsianRumpang => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...","opsi":[],"kunci":[],
                 "rumpang":[["gravitasi","gaya gravitasi"],["newton"]],
                 "teksRumpang":"Gaya tarik bumi disebut {{1}}, dan satuannya adalah {{2}}."}
                Aturan: kosongkan dua sampai empat kata di dalam "pertanyaan" dengan penanda
                {{1}}, {{2}}, dan seterusnya - penanda itu HARUS berada di dalam "pertanyaan",
                bukan di kolom lain. "rumpang" berisi satu daftar varian untuk setiap lubang,
                dalam urutan nomornya, dan jumlahnya sama dengan jumlah penanda. Kolom
                "teksRumpang" hanya pengingat; yang dipakai adalah "pertanyaan".

                TXT,

            JenisSoal::Menjodohkan => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "kiri":[{"kunci":"k1","teks":"..."},{"kunci":"k2","teks":"..."},{"kunci":"k3","teks":"..."}],
                 "kanan":[{"kunci":"n1","teks":"..."},{"kunci":"n2","teks":"..."},{"kunci":"n3","teks":"..."}],
                 "pasangan":{"k1":"n1","k2":"n3","k3":"n2"}}
                Aturan: "pertanyaan" memuat perintahnya (mis. "Jodohkan istilah dengan
                pengertiannya"), TIDAK memuat daftar itemnya. Tiga sampai lima item di tiap
                sisi. "pasangan" memetakan SETIAP kunci kiri ke satu kunci kanan, dan setiap
                kunci kanan dipakai tepat sekali. Susun "kanan" dalam urutan yang berbeda dari
                pasangannya - kalau urutannya sama dengan kiri, soalnya tidak menguji apa pun.

                TXT,

            JenisSoal::Mengurutkan => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "butir":[{"kunci":"u1","teks":"..."},{"kunci":"u2","teks":"..."},{"kunci":"u3","teks":"..."}],
                 "urutan":["u1","u2","u3"]}
                Aturan: "pertanyaan" memuat perintahnya (mis. "Urutkan langkah berikut dari
                yang pertama"), TIDAK memuat daftarnya. Tiga sampai enam butir, masing-masing
                satu langkah/peristiwa yang berdiri sendiri. "urutan" memuat SELURUH kunci
                butir, tepat sekali, dalam urutan yang benar. Susun "butir" dalam urutan ACAK,
                bukan urutan benarnya.

                TXT,

            JenisSoal::Angka => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...",
                 "opsi":[],"kunci":{"nilai":42.5,"toleransi":0,"satuan":"cm"}}
                Aturan: "kunci" berupa objek dengan "nilai" bilangan (bukan teks, bukan
                pecahan campuran, gunakan titik desimal), "toleransi" bilangan tidak negatif
                (0 bila jawabannya eksak), dan "satuan" teks pendek atau null. Satuan WAJIB
                disebut juga di dalam "pertanyaan", karena layar siswa tidak membacanya dari
                kunci. Pertanyaannya harus punya satu jawaban angka yang pasti.

                TXT,

            JenisSoal::Uraian => <<<'TXT'
                {"judul":"...","pertanyaan":"...","pembahasan":"...","opsi":[],"kunci":[],
                 "rubrik":[{"kriteria":"...","keterangan":"...","skor_maks":2}]}
                Aturan: "kunci" SELALU array kosong - soal uraian dinilai manual, kuncinya adalah
                rubrik. Rubrik berisi dua sampai empat kriteria, dan jumlah skor_maks-nya adalah
                nilai penuh soal itu.

                TXT,

            default => throw new GalatPenyedia('Jenis soal itu belum bisa dibuat AI.'),
        };

        if ($jumlah === 1) {
            return $awalan.$bentuk;
        }

        return $awalan
            ."Balas dengan SATU objek JSON berbentuk {\"soal\":[ ... ]} yang memuat tepat {$jumlah} soal.\n"
            ."Tiap unsur \"soal\" berbentuk persis seperti berikut, dan setiap soal harus berdiri sendiri\n"
            ."(tidak boleh mengulang soal lain, dan tidak boleh saling bergantung):\n"
            .$bentuk;
    }

    private function permintaan(string $mapel, string $topik, string $tingkat, int $jumlah = 1): string
    {
        $peta = [
            'mudah' => 'tingkat kesulitan mudah (pemahaman dasar)',
            'sedang' => 'tingkat kesulitan sedang (penerapan)',
            'sulit' => 'tingkat kesulitan sulit (analisis)',
        ];

        $sulit = $peta[$tingkat] ?? $peta['sedang'];

        $penutup = $jumlah === 1
            ? 'Buat satu soal saja.'
            : "Buat {$jumlah} soal berbeda, semuanya pada tingkat yang sama, dan jangan mengulang soal yang sama.";

        return "Mata pelajaran: {$mapel}\n"
            ."Topik: {$topik}\n"
            ."Tingkat: {$sulit}\n"
            .$penutup;
    }

    /**
     * Ambil daftar soal dari keluaran model (objek tunggal untuk `$jumlah === 1` atau larik `{"soal":[...]}`).
     * Menolak jika jumlah soal melebihi permintaan agar soal berlebih tidak lolos diam-diam.
     *
     * @param  array<string, mixed>  $mentah
     * @return array<int, array<string, mixed>>
     */
    private function daftarSoal(array $mentah, int $jumlah): array
    {
        if ($jumlah === 1 && ! isset($mentah['soal'])) {
            return [$mentah];
        }

        $daftar = $mentah['soal'] ?? null;

        if (! is_array($daftar)) {
            throw GalatPenyedia::bukanJson('objek "soal" tidak ada pada jawaban model');
        }

        $daftar = array_values(array_filter($daftar, 'is_array'));

        if ($daftar === []) {
            throw GalatPenyedia::bukanJson('"soal" kosong pada jawaban model');
        }

        if (count($daftar) > $jumlah) {
            throw GalatPenyedia::bukanJson('model mengembalikan '.count($daftar)." soal untuk permintaan {$jumlah} soal");
        }

        return $daftar;
    }

    /**
     * Petakan keluaran model ke format builder (`kiriman`) dan format `SkemaJenisSoal`/`BankSoalService`.
     * Bobot uraian diambil dari total `skor_maks` rubrik agar lolos validasi `SkemaJenisSoal`.
     *
     * @param  array<string, mixed>  $mentah
     * @return array{bobot: float, kiriman: array<string, mixed>, opsi_mentah: array<int, array<string, mixed>>, butir_mentah: array<int, array<string, mixed>>, rubrik_mentah: array<int, array<string, mixed>>, kunci_mentah: array<string, mixed>|null}
     */
    private function petakan(JenisSoal $jenis, array $mentah): array
    {
        $judul = $this->bersihkanSatu($mentah['judul'] ?? null);
        $pertanyaan = $this->bersihkanSatu($mentah['pertanyaan'] ?? null);
        $pembahasan = $this->bersihkanSatu($mentah['pembahasan'] ?? null);

        // Pakai potongan awal pertanyaan jika model mengosongkan judul.
        if ($judul === '') {
            $judul = mb_substr(trim(strip_tags($pertanyaan)), 0, 120);
        }

        $kiriman = [
            'judul' => $judul,
            'jenis' => $jenis->value,
            'pertanyaan' => $pertanyaan,
            'pembahasan' => $pembahasan !== '' ? $pembahasan : null,
            'opsi' => [],
            'kunci' => [],
            'varian' => [],
            'rumpang' => [],
            'butir' => [],
            'pasangan' => [],
            'urutan' => [],
            'nilai' => null,
            'toleransi' => 0.0,
            'satuan' => null,
            'rubrik' => [],
        ];

        $opsiMentah = [];
        $butirMentah = [];
        $rubrikMentah = [];
        $kunciMentah = null;

        $bobot = 1.0;

        switch ($jenis) {
            case JenisSoal::PilihanGanda:
                // Paksa huruf opsi berurutan a..d agar tidak rusak saat model mengembalikan indeks angka atau huruf acak.
                [$opsiMentah, $kiriman['opsi']] = $this->opsiTerurut(
                    $mentah['opsi'] ?? [],
                    self::HURUF_OPSI,
                );

                $kunciMentah = ['opsi' => $this->kunciHuruf($mentah['kunci'] ?? [])];
                $kiriman['kunci'] = $kunciMentah['opsi'];
                break;

            case JenisSoal::JawabanGanda:
                // Terima 4 opsi, atau 5 (a..e) jika model menyertakan opsi kelima.
                [$opsiMentah, $kiriman['opsi']] = $this->opsiTerurut(
                    $mentah['opsi'] ?? [],
                    [...self::HURUF_OPSI, 'e'],
                );

                $kunciMentah = ['opsi' => $this->kunciHuruf($mentah['kunci'] ?? [], [...self::HURUF_OPSI, 'e'])];
                $kiriman['kunci'] = $kunciMentah['opsi'];
                break;

            case JenisSoal::BenarSalah:
                [$opsiMentah, $kiriman['opsi']] = $this->opsiTerurut(
                    [['kunci' => 'b', 'teks' => 'Benar'], ['kunci' => 's', 'teks' => 'Salah']],
                    ['b', 's'],
                );

                // Normalkan variasi label (true/benar/B) ke `b`/`s` sesuai syarat `SkemaJenisSoal`.
                $kunciMentah = ['opsi' => [$this->normalisasiBenarSalah($mentah['kunci'] ?? [])]];
                $kiriman['kunci'] = $kunciMentah['opsi'];
                break;

            case JenisSoal::IsianSingkat:
                $varian = $this->daftarTeks($mentah['kunci'] ?? $mentah['teks'] ?? []);

                $kunciMentah = ['teks' => $varian];
                $kiriman['varian'] = $varian;
                break;

            case JenisSoal::IsianRumpang:
                $rumpang = [];

                foreach (is_array($mentah['rumpang'] ?? null) ? $mentah['rumpang'] : [] as $lubang) {
                    $varianLubang = $this->daftarTeks($lubang);

                    // Pertahankan lubang kosong agar indeks penanda tidak bergeser pada pesan galat.
                    $rumpang[] = $varianLubang;
                }

                $kunciMentah = ['rumpang' => $rumpang];
                $kiriman['rumpang'] = $rumpang;
                break;

            case JenisSoal::Menjodohkan:
                [$butirMentah, $kiriman['butir'], $pasangan] = $this->jodohDari($mentah);

                $kunciMentah = ['pasangan' => $pasangan];
                $kiriman['pasangan'] = $pasangan;
                break;

            case JenisSoal::Mengurutkan:
                [$butirMentah, $kiriman['butir'], $urutan] = $this->urutanDari($mentah);

                $kunciMentah = ['urutan' => $urutan];
                $kiriman['urutan'] = $urutan;
                break;

            case JenisSoal::Angka:
                $nilai = $mentah['nilai'] ?? $mentah['kunci']['nilai'] ?? null;

                // Normalkan koma desimal lokal (mis. "3,14") sebelum cek `is_numeric`.
                if (is_string($nilai)) {
                    $nilai = str_replace(',', '.', trim($nilai));
                }

                $toleransi = $mentah['toleransi'] ?? $mentah['kunci']['toleransi'] ?? 0;

                if (is_string($toleransi)) {
                    $toleransi = str_replace(',', '.', trim($toleransi));
                }

                $satuan = $this->bersihkanSatu($mentah['satuan'] ?? $mentah['kunci']['satuan'] ?? null);

                $kunciMentah = [
                    // Teruskan nilai non-numerik apa adanya agar ditolak `SkemaJenisSoal` dengan pesan yang tepat.
                    'nilai' => is_numeric($nilai) ? (float) $nilai : $nilai,
                    'toleransi' => is_numeric($toleransi) ? (float) $toleransi : 0.0,
                    ...($satuan !== '' ? ['satuan' => $satuan] : []),
                ];
                $kiriman['nilai'] = $kunciMentah['nilai'];
                $kiriman['toleransi'] = $kunciMentah['toleransi'];
                $kiriman['satuan'] = $satuan !== '' ? $satuan : null;
                break;

            case JenisSoal::Uraian:
                $rubrikMentah = $this->rubrikDari($mentah['rubrik'] ?? []);
                $kiriman['rubrik'] = array_map(fn (array $r) => [
                    'kriteria' => $r['criterion'],
                    'keterangan' => $r['description'] ?? '',
                    'skor_maks' => $r['max_score'],
                ], $rubrikMentah);

                // Rubrik kosong tetap berbobot 1.0 agar galat yang muncul adalah "rubrik wajib", bukan "bobot nol".
                $bobot = $rubrikMentah === []
                    ? 1.0
                    : array_sum(array_column($rubrikMentah, 'max_score'));

                // `SkemaJenisSoal` mewajibkan kunci uraian null.
                $kunciMentah = null;
                break;

            default:
                throw new GalatPenyedia('Jenis soal itu belum bisa dibuat AI.');
        }

        return [
            'bobot' => (float) $bobot,
            'kiriman' => $kiriman,
            'opsi_mentah' => $opsiMentah,
            'butir_mentah' => $butirMentah,
            'rubrik_mentah' => $rubrikMentah,
            'kunci_mentah' => $kunciMentah,
        ];
    }

    /**
     * Petakan item menjodohkan dan pasangannya; kunci kanan dibangkitkan menjadi `p1..pN` agar konsisten dan di bawah batas 16 karakter `question_items.item_key`.
     * Fallback ke `jodohDariButir()` jika model mengirim format lama satu larik `butir`.
     *
     * @param  array<string, mixed>  $mentah
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{kunci: string, grup: string, teks: string, pasangan: string|null}>, 2: array<string, string>}
     */
    private function jodohDari(array $mentah): array
    {
        $kiri = $this->daftarItem($mentah['kiri'] ?? []);
        $kanan = $this->daftarItem($mentah['kanan'] ?? []);

        if ($kiri === [] || $kanan === []) {
            return $this->jodohDariButir($mentah);
        }

        $pasanganMentah = is_array($mentah['pasangan'] ?? null) ? $mentah['pasangan'] : [];

        /** @var array<string, int> $nomorKanan kunci kanan model -> indeksnya */
        $nomorKanan = [];

        foreach ($kanan as $i => $item) {
            $nomorKanan[$item['kunci']] = $i;
        }

        $kunciKananBaru = fn (int $i): string => 'p'.($i + 1);

        $butirMentah = [];
        $butirKirim = [];
        $pasangan = [];

        foreach ($kiri as $item) {
            $kunciKiri = $item['kunci'];

            $butirMentah[] = [
                'item_key' => $kunciKiri,
                'item_group' => 'kiri',
                'content_json' => ['teks' => $item['teks']],
                'correct_match_key' => null,
                'position' => count($butirMentah),
            ];

            // Lewati pasangan yang target kanannya tidak valid agar ditolak `SkemaJenisSoal` tanpa menebak.
            $tujuan = $pasanganMentah[$kunciKiri] ?? null;

            if (is_string($tujuan) && isset($nomorKanan[$tujuan])) {
                $pasangan[$kunciKiri] = $kunciKananBaru($nomorKanan[$tujuan]);
            }
        }

        foreach ($kanan as $i => $item) {
            $butirMentah[] = [
                'item_key' => $kunciKananBaru($i),
                'item_group' => 'kanan',
                'content_json' => ['teks' => $item['teks']],
                'correct_match_key' => null,
                'position' => count($butirMentah),
            ];
        }

        foreach ($butirMentah as $b) {
            $butirKirim[] = [
                'kunci' => $b['item_key'],
                'grup' => $b['item_group'],
                'teks' => $b['content_json']['teks'],
                // Hanya sisi kiri yang menyimpan pasangan.
                'pasangan' => $b['item_group'] === 'kiri' ? ($pasangan[$b['item_key']] ?? null) : null,
            ];
        }

        return [$butirMentah, $butirKirim, $pasangan];
    }

    /**
     * Bentuk lama: satu larik `butir` bergrup kiri/kanan.
     *
     * @param  array<string, mixed>  $mentah
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{kunci: string, grup: string, teks: string, pasangan: string|null}>, 2: array<string, string>}
     */
    private function jodohDariButir(array $mentah): array
    {
        $butirMentah = [];
        $butirKirim = [];

        foreach (is_array($mentah['butir'] ?? null) ? $mentah['butir'] : [] as $i => $b) {
            if (! is_array($b)) {
                continue;
            }

            $kunci = $this->bersihkanSatu($b['kunci'] ?? $b['item_key'] ?? null);
            $teks = $this->bersihkanSatu($b['teks'] ?? null);
            $grup = ($b['grup'] ?? $b['item_group'] ?? 'kiri') === 'kanan' ? 'kanan' : 'kiri';

            if ($kunci === '' || $teks === '') {
                continue;
            }

            $butirMentah[] = [
                'item_key' => $kunci,
                'item_group' => $grup,
                'content_json' => ['teks' => $teks],
                'correct_match_key' => null,
                'position' => count($butirMentah),
            ];
            $butirKirim[] = [
                'kunci' => $kunci,
                'grup' => $grup,
                'teks' => $teks,
                'pasangan' => null,
            ];
        }

        $pasangan = [];

        foreach (is_array($mentah['pasangan'] ?? null) ? $mentah['pasangan'] : [] as $dari => $ke) {
            $pasangan[(string) $dari] = (string) $ke;
        }

        return [$butirMentah, $butirKirim, $pasangan];
    }

    /**
     * Petakan item mengurutkan dan urutan benarnya; kunci model dipertahankan agar permutasi `urutan` tidak perlu diterjemahkan ulang.
     *
     * @param  array<string, mixed>  $mentah
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{kunci: string, grup: string, teks: string, pasangan: string|null}>, 2: array<int, string>}
     */
    private function urutanDari(array $mentah): array
    {
        $butirMentah = [];
        $butirKirim = [];
        $kunciAda = [];

        foreach (is_array($mentah['butir'] ?? null) ? $mentah['butir'] : [] as $b) {
            if (! is_array($b)) {
                continue;
            }

            $kunci = $this->bersihkanSatu($b['kunci'] ?? $b['item_key'] ?? null);
            $teks = $this->bersihkanSatu($b['teks'] ?? null);

            if ($kunci === '' || $teks === '' || in_array($kunci, $kunciAda, true)) {
                continue;
            }

            $kunciAda[] = $kunci;

            $butirMentah[] = [
                'item_key' => $kunci,
                'item_group' => 'kiri',
                'content_json' => ['teks' => $teks],
                'correct_match_key' => null,
                'correct_position' => null,
                'position' => count($butirMentah),
            ];
            $butirKirim[] = [
                'kunci' => $kunci,
                'grup' => 'kiri',
                'teks' => $teks,
                'pasangan' => null,
            ];
        }

        $urutan = array_values(array_map(
            fn ($u) => (string) $u,
            is_array($mentah['urutan'] ?? null) ? $mentah['urutan'] : [],
        ));

        return [$butirMentah, $butirKirim, $urutan];
    }

    /**
     * Larik `[{kunci, teks}]` dari keluaran model, atau dari bentuk lain yang
     * setara (`{item_key, content_json}`).
     *
     * @return array<int, array{kunci: string, teks: string}>
     */
    private function daftarItem(mixed $daftar): array
    {
        $hasil = [];

        foreach (is_array($daftar) ? $daftar : [] as $i => $satu) {
            if (! is_array($satu)) {
                continue;
            }

            $kunci = $this->bersihkanSatu($satu['kunci'] ?? $satu['item_key'] ?? null);
            $teks = $this->bersihkanSatu(
                $satu['teks'] ?? $satu['text'] ?? ($satu['content_json']['teks'] ?? null),
            );

            if ($kunci === '' || $teks === '') {
                continue;
            }

            $hasil[] = ['kunci' => $kunci, 'teks' => $teks];
        }

        return $hasil;
    }

    /**
     * Susun opsi dengan huruf tetap, dan buang yang teksnya kosong.
     *
     * @param  array<int, string>  $huruf
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{kunci: string, teks: string}>}
     */
    private function opsiTerurut(mixed $opsi, array $huruf): array
    {
        $isi = [];

        foreach (is_array($opsi) ? $opsi : [] as $satu) {
            $teks = $this->bersihkanSatu(is_array($satu) ? ($satu['teks'] ?? $satu['text'] ?? null) : $satu);

            if ($teks !== '') {
                $isi[] = $teks;
            }
        }

        $mentah = [];
        $kiriman = [];

        foreach ($huruf as $i => $k) {
            if (! isset($isi[$i])) {
                continue;
            }

            $mentah[] = [
                'option_key' => $k,
                'content_json' => ['teks' => $isi[$i]],
                'position' => $i,
            ];
            $kiriman[] = ['kunci' => $k, 'teks' => $isi[$i]];
        }

        return [$mentah, $kiriman];
    }

    /**
     * Normalkan kunci pilihan ganda ke huruf (`"a"`, `["A"]`, atau indeks berbasis 0 seperti `["0"]`).
     *
     * @param  array<int, string>  $huruf  Huruf yang boleh dipakai jenis ini.
     * @return array<int, string>
     */
    private function kunciHuruf(mixed $kunci, array $huruf = self::HURUF_OPSI): array
    {
        $daftar = is_array($kunci) ? $kunci : [$kunci];
        $hasil = [];

        foreach ($daftar as $satu) {
            $teks = strtolower(trim((string) $satu));

            if ($teks === '') {
                continue;
            }

            if (ctype_digit($teks)) {
                $teks = $huruf[(int) $teks] ?? $teks;
            }

            if (in_array($teks, $huruf, true)) {
                $hasil[] = $teks;
            }
        }

        return array_values(array_unique($hasil));
    }

    private function normalisasiBenarSalah(mixed $kunci): string
    {
        $daftar = is_array($kunci) ? $kunci : [$kunci];
        $teks = strtolower(trim((string) ($daftar[0] ?? '')));

        return match ($teks) {
            'b', 'benar', 'true', '1', 'ya' => 'b',
            's', 'salah', 'false', '0', 'tidak' => 's',
            // Teruskan nilai tak dikenal apa adanya agar ditolak `SkemaJenisSoal`.
            default => $teks,
        };
    }

    /**
     * @return array<int, string>
     */
    private function daftarTeks(mixed $nilai): array
    {
        $daftar = is_array($nilai) ? $nilai : [$nilai];
        $hasil = [];

        foreach ($daftar as $satu) {
            $teks = $this->bersihkanSatu(is_array($satu) ? ($satu['teks'] ?? $satu['text'] ?? null) : $satu);

            if ($teks !== '') {
                $hasil[] = $teks;
            }
        }

        return array_values(array_unique($hasil));
    }

    /**
     * Rubrik dalam bentuk `SkemaJenisSoal` dan `BankSoalService`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rubrikDari(mixed $rubrik): array
    {
        $hasil = [];

        foreach (is_array($rubrik) ? $rubrik : [] as $i => $baris) {
            if (! is_array($baris)) {
                continue;
            }

            $kriteria = $this->bersihkanSatu($baris['kriteria'] ?? $baris['criterion'] ?? null);

            if ($kriteria === '') {
                continue;
            }

            $hasil[] = [
                'criterion' => $kriteria,
                'description' => $this->bersihkanSatu($baris['keterangan'] ?? $baris['description'] ?? null) ?: null,
                'max_score' => (float) ($baris['skor_maks'] ?? $baris['max_score'] ?? 1),
                'position' => $i,
            ];
        }

        return $hasil;
    }

    /** Bersihkan satu nilai teks, atau string kosong bila bukan teks. */
    private function bersihkanSatu(mixed $nilai): string
    {
        if (! is_scalar($nilai) && $nilai !== null) {
            return '';
        }

        return $this->pembersih->bersihkan((string) $nilai);
    }
}
