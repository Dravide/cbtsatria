<?php

namespace App\Domain\Question\Http\Controllers;

use App\Domain\Academic\Models\Subject;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionMedia;
use App\Domain\Question\Models\QuestionOption;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Question\Services\PaketSoalService;
use App\Support\Cetak\KopSekolah;
use App\Support\TabelQuery;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Paket soal - wireframe-peran.html plate 05.
 *
 * =====================================================================
 * Paket adalah KEMASAN, soal adalah ISINYA
 * =====================================================================
 * Blueprint `:861`: "menghapus paket tidak pernah menghapus soal." Karena itu
 * tidak ada satu pun method di sini yang menghapus soal. `buangButir()` hanya
 * memutus rujukannya, dan soalnya tetap ada di bank soal Guru.
 *
 * =====================================================================
 * Panel "Bank soal" di laman detail, dan mengapa bukan halaman terpisah
 * =====================================================================
 * Wireframe plate 05 menaruh daftar butir dan bank soal BERDAMPINGAN, dengan
 * catatan yang menjelaskan mengapa: tanpa itu Guru harus keluar ke bank soal,
 * memilih, menandai paket tujuan, lalu kembali - tiga perpindahan halaman
 * untuk satu pekerjaan yang ia lakukan puluhan kali saat menyusun satu paket.
 *
 * Yang membuat itu mungkin: laman detail mengirim 50 soal pertama bank soal
 * DARI MAPEL PAKET ITU. Paket Matematika tidak menawarkan soal Fisika, karena
 * PaketSoalService::tambahButir() akan menolaknya - dan pemilih yang
 * menawarkan sesuatu yang akan ditolak adalah pemilih yang mengajari Guru
 * untuk tidak mempercayai layarnya.
 */
class QuestionPackageController
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Question::class);

        $user = $request->user();

        $query = QuestionPackage::query()
            ->with(['subject:id,name', 'penulis:id,name'])
            ->withCount('butir')
            // Paket Guru lain TIDAK disembunyikan: ia boleh dibaca, dan Guru
            // yang menyusun ujian paralel ingin tahu paket apa yang sudah ada
            // untuk mapelnya. Yang tidak boleh adalah mengubahnya.
            ->when(
                ! $user->role->isAdmin(),
                fn ($q) => $q->whereIn('subject_id', $this->mapelDiampu($user)),
            );

        $halaman = TabelQuery::buat(
            $query,
            $request,
            // `code` ikut dicari: satu-satunya alasan Guru menyebut kode
            // adalah supaya bisa mengetiknya di kotak ini.
            cariDi: ['name', 'code', 'description'],
            bolehDiurut: ['name', 'status'],
            penyaring: ['mapel' => 'subject_id', 'status' => 'status'],
            urutBawaan: 'id',
            arahBawaan: 'desc',
        );

        return Inertia::render('Guru/Paket/Index', [
            'baris' => $halaman->through(fn (QuestionPackage $paket) => [
                'id' => $paket->id,
                'kode' => $paket->code,
                'nama' => $paket->name,
                'mapel' => $paket->subject?->name,
                'tingkat' => $paket->grade_level,
                'status' => $paket->status->value,
                'status_label' => $paket->status->label(),
                'butir' => (int) $paket->butir_count,
                'penulis' => $paket->penulis?->name,
                'milik_saya' => (int) $paket->created_by === (int) $user->id,
            ]),
            'filter' => [
                'cari' => $request->query('cari', ''),
                'mapel' => $request->query('mapel', ''),
                'status' => $request->query('status', ''),
            ],
            'mapel' => $this->pilihanMapel($user),
            'bolehMenulis' => $user->role->value === 'teacher',
        ]);
    }

    public function show(Request $request, QuestionPackage $paket): Response
    {
        if (! Gate::allows('viewPaket', $paket)) {
            abort(404, 'Paket tidak ditemukan.');
        }

        $bolehUbah = Gate::allows('ubahPaket', $paket);

        $paket->load([
            'subject:id,name',
            'penulis:id,name',
            'butir.question' => fn ($q) => $q
                ->with(['penulis:id,name', 'options'])
                ->withCount(['media', 'rubrik', 'items']),
        ]);

        $userId = (int) $request->user()->id;

        return Inertia::render('Guru/Paket/Detail', [
            'paket' => [
                'id' => $paket->id,
                'kode' => $paket->code,
                'nama' => $paket->name,
                'mapel_id' => $paket->subject_id,
                'mapel' => $paket->subject?->name,
                'tingkat' => $paket->grade_level,
                'keterangan' => $paket->description,
                'status' => $paket->status->value,
                'penulis' => $paket->penulis?->name,
            ],
            'butir' => $paket->butir->map(function (QuestionPackageItem $b) use ($userId): array {
                $soal = $b->question;
                $detail = $soal !== null ? $this->ringkasanSoal($soal) : [
                    'teks' => '',
                    'tingkat' => null,
                    'status' => 'draft',
                    'media' => 0,
                    'ada_pembahasan' => false,
                    'opsi' => [],
                    'ringkas_kunci' => null,
                ];

                return [
                    'id' => $b->id,
                    'question_id' => $b->question_id,
                    'kode' => $soal?->code,
                    'judul' => $soal?->title,
                    'jenis_pendek' => $soal?->question_type->pendek(),
                    'jenis_label' => $soal?->question_type->label(),
                    'objektif' => (bool) $soal?->question_type->otomatis(),
                    'poin' => $b->bobotBerlaku(),
                    'bobot_asli' => (float) ($soal?->scoring_config_json['bobot'] ?? 1),
                    'poin_override' => $b->points_override !== null ? (float) $b->points_override : null,
                    'urutan' => $b->position,
                    // Soal Guru lain boleh ada di paket ini - Guru A memakai soal
                    // Guru B. Tetapi MILIK siapa soalnya harus terbaca: yang
                    // hendak menyuntingnya perlu tahu ke siapa ia bertanya.
                    'penulis' => $soal?->penulis?->name,
                    'milik_saya' => (int) $soal?->created_by === $userId,
                    ...$detail,
                ];
            })->all(),
            'ringkasan' => $this->ringkasan($paket),
            'kisi' => $this->kisi($paket),
            // Panel bank soal - hanya mapel paket ini.
            'bank' => $this->bankSejenis($paket, $userId),
            'jenis' => JenisSoal::untukTab(),
            'bolehUbah' => $bolehUbah,
        ]);
    }

    public function store(Request $request, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('create', Question::class);

        $data = $request->validate([
            'subject_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'grade_level' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();

        if ($user->role->value === 'teacher' && ! in_array((int) $data['subject_id'], $this->mapelDiampu($user), true)) {
            throw ValidationException::withMessages([
                'subject_id' => 'Anda tidak mengampu mata pelajaran tersebut.',
            ]);
        }

        $paket = $service->buat($data, (int) $user->school_id, (int) $user->id);

        return redirect()
            ->route('guru.paket.detail', $paket->id)
            ->with('sukses', 'Paket '.$paket->name.' dibuat. Tambahkan butir dari panel bank soal.');
    }

    public function unduhNaskah(Request $request, QuestionPackage $paket): HttpResponse
    {
        if (! Gate::allows('viewPaket', $paket)) {
            abort(404, 'Paket tidak ditemukan.');
        }

        $mode = $request->query('mode') === 'kunci' ? 'kunci' : 'soal';

        $paket->load([
            'subject:id,name',
            'butir.question.options.media',
            'butir.question.media',
        ]);

        $user = $request->user();
        $sekolah = KopSekolah::dari($user->school);

        $butir = $paket->butir->map(function (QuestionPackageItem $item): array {
            $soal = $item->question;

            $gambarSoal = $soal?->media
                ->whereNull('option_id')
                ->map(fn (QuestionMedia $m) => $this->mediaKeDataUri($m))
                ->filter()
                ->values()
                ->all() ?? [];

            return [
                'soal_html' => $this->ekstrakHtml($soal?->prompt_json),
                'gambar' => $gambarSoal,
                'opsi' => $soal?->options->sortBy('position')->values()->map(fn ($o) => [
                    'kunci' => $o->option_key,
                    'teks_html' => $this->ekstrakHtml($o->content_json),
                    'gambar' => $o->media
                        ->map(fn (QuestionMedia $m) => $this->mediaKeDataUri($m))
                        ->filter()
                        ->values()
                        ->all(),
                ])->all() ?? [],
                'kunci_teks' => $soal !== null ? $this->formatKunci($soal) : '',
                'pembahasan_teks' => $this->ekstrakTeks($soal?->explanation_json),
            ];
        })->all();

        $totalBobot = (float) $paket->butir->sum(fn (QuestionPackageItem $b) => $b->bobotBerlaku());
        $namaBerkas = ($mode === 'kunci' ? 'kunci-' : 'naskah-').str($paket->code ?: $paket->name)->slug().'.pdf';

        return Pdf::loadView('paket.naskah', [
            'mode' => $mode,
            'sekolah' => $sekolah,
            'paket' => [
                'kode' => $paket->code,
                'nama' => $paket->name,
                'mapel' => $paket->subject?->name,
            ],
            'butir' => $butir,
            'totalBobot' => $totalBobot,
        ])->setPaper('a4', 'portrait')->download($namaBerkas);
    }

    public function update(Request $request, QuestionPackage $paket, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('ubahPaket', $paket);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'grade_level' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:1000'],
            // Mapel TIDAK boleh berpindah: butirnya sudah dipilih dari mapel
            // lama, dan memindahkan paket ke mapel lain akan meninggalkan
            // butir yang mapelnya tidak cocok - pelanggaran yang baru
            // ketahuan saat snapshot menolaknya.
            'status' => ['nullable', Rule::in(['draft', 'siap'])],
        ]);

        $service->perbarui($paket, $data);

        if (($data['status'] ?? null) === 'siap') {
            $service->tandaiSiap($paket);
        }

        return back()->with('sukses', 'Paket '.$paket->name.' tersimpan.');
    }

    /**
     * Tambah beberapa butir sekaligus.
     *
     * Rute-nya satu karena wireframe plate 05 memang begitu: "Tambah 3 butir",
     * bukan tiga kali "Tambah 1 butir".
     */
    public function tambahButir(Request $request, QuestionPackage $paket, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('ubahPaket', $paket);

        $data = $request->validate([
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['integer'],
            'poin' => ['nullable', 'array'],
        ]);

        $jumlah = $service->tambahButir($paket, $data['question_ids'], $data['poin'] ?? null);

        return back()->with(
            'sukses',
            $jumlah === 0
                ? 'Tidak ada butir baru - semuanya sudah ada di paket ini.'
                : $jumlah.' butir ditambahkan ke paket.',
        );
    }

    public function ubahButir(Request $request, QuestionPackage $paket, QuestionPackageItem $butir, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('ubahPaket', $paket);

        // Butir harus benar-benar milik paket di URL. Tanpa pemeriksaan ini,
        // id butir paket Guru lain bisa disunting lewat URL paket sendiri -
        // dan binding implisit tidak menolong, karena keduanya sah-sah saja
        // sebagai baris.
        if ((int) $butir->question_package_id !== (int) $paket->id) {
            abort(404, 'Butir tidak ada di paket ini.');
        }

        $data = $request->validate([
            'poin' => ['nullable', 'numeric', 'gt:0'],
            'urutan' => ['nullable', 'integer', 'min:1'],
        ]);

        $service->ubahButir(
            $butir,
            array_key_exists('poin', $data) && $data['poin'] !== null ? (float) $data['poin'] : null,
            $data['urutan'] ?? null,
        );

        return back()->with('sukses', 'Butir diperbarui.');
    }

    public function buangButir(QuestionPackage $paket, QuestionPackageItem $butir, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('ubahPaket', $paket);

        if ((int) $butir->question_package_id !== (int) $paket->id) {
            abort(404, 'Butir tidak ada di paket ini.');
        }

        $service->buangButir($butir);

        return back()->with('sukses', 'Butir dikeluarkan dari paket. Soalnya tetap ada di bank soal.');
    }

    public function susunUlang(Request $request, QuestionPackage $paket, PaketSoalService $service): RedirectResponse
    {
        Gate::authorize('ubahPaket', $paket);

        $data = $request->validate([
            'urutan' => ['required', 'array'],
            'urutan.*' => ['integer'],
        ]);

        $service->susunUlang($paket, $data['urutan']);

        return back()->with('sukses', 'Urutan butir disimpan.');
    }

    /* ------------------------------------------------------------- Pembantu */

    /** @return array<int, int> */
    private function mapelDiampu($user): array
    {
        return TeachingAssignment::query()
            ->where('teacher_id', $user->id)
            ->distinct()
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function pilihanMapel($user): array
    {
        return Subject::query()
            ->when(! $user->role->isAdmin(), fn ($q) => $q->whereIn('id', $this->mapelDiampu($user)))
            ->where('status', 'aktif')
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (Subject $m) => ['id' => $m->id, 'nama' => $m->name, 'kode' => $m->code])
            ->all();
    }

    /**
     * Angka-angka di kepala laman detail - wireframe plate 05.
     *
     * @return array<string, mixed>
     */
    private function ringkasan(QuestionPackage $paket): array
    {
        $butir = $paket->butir;

        return [
            'butir' => $butir->count(),
            'poin' => round((float) $butir->sum(fn (QuestionPackageItem $b) => $b->bobotBerlaku()), 2),
            // Objektif dan uraian dipisah karena keduanya menuntut pekerjaan
            // yang berbeda setelah ujian selesai: yang satu dinilai mesin,
            // yang lain menunggu Guru di laman koreksi.
            'objektif' => $butir->filter(fn (QuestionPackageItem $b) => $b->question?->question_type->otomatis())->count(),
            'uraian' => $butir->filter(fn (QuestionPackageItem $b) => ! $b->question?->question_type->otomatis())->count(),
        ];
    }

    /**
     * Bank soal untuk modal pemilih - mapel paket ini saja.
     *
     * Dibatasi 50 dan TIDAK dipaginasi: pemilih cepat menyaring daftar
     * secara langsung di modal tanpa permintaan jaringan per halaman.
     *
     * @return array<int, array<string, mixed>>
     */
    private function bankSejenis(QuestionPackage $paket, int $userId): array
    {
        $sudah = $paket->butir->pluck('question_id')->all();

        return Question::query()
            ->where('subject_id', $paket->subject_id)
            ->whereNotIn('id', $sudah === [] ? [0] : $sudah)
            ->with(['penulis:id,name', 'options'])
            ->withCount(['media', 'rubrik', 'items', 'pemakaian'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Question $soal) => [
                'id' => $soal->id,
                'kode' => $soal->code,
                'judul' => $soal->title,
                'jenis' => $soal->question_type->value,
                'jenis_pendek' => $soal->question_type->pendek(),
                'jenis_label' => $soal->question_type->label(),
                'objektif' => $soal->question_type->otomatis(),
                'bobot' => (float) ($soal->scoring_config_json['bobot'] ?? 1),
                'penulis' => $soal->penulis?->name,
                'milik_saya' => (int) $soal->created_by === $userId,
                'dipakai' => (int) $soal->pemakaian_count,
                ...$this->ringkasanSoal($soal),
            ])
            ->all();
    }

    /**
     * Ringkasan detail isi soal untuk daftar butir paket & modal bank soal.
     *
     * @return array{
     *     teks: string,
     *     tingkat: string|null,
     *     status: string,
     *     media: int,
     *     ada_pembahasan: bool,
     *     opsi: array<int, array{kunci: string, teks: string, benar: bool}>,
     *     ringkas_kunci: string|null
     * }
     */
    private function ringkasanSoal(Question $soal): array
    {
        $teks = $this->ekstrakTeks($soal->prompt_json);
        $kunci = $soal->answer_key_json ?? [];
        $skor = $soal->scoring_config_json ?? [];
        $opsi = $soal->options->map(fn (QuestionOption $o) => [
            'kunci' => strtoupper($o->option_key),
            'teks' => $this->ekstrakTeks($o->content_json),
            'benar' => (bool) $o->is_correct,
        ])->values()->all();

        $ringkasKunci = match ($soal->question_type) {
            JenisSoal::Uraian => $soal->rubrik_count > 0
                ? 'Rubrik: '.$soal->rubrik_count.' kriteria'
                : 'Belum ada rubrik',
            JenisSoal::IsianSingkat => ! empty($kunci['teks']) && is_array($kunci['teks'])
                ? 'Jawaban: '.implode(', ', array_map('strval', $kunci['teks']))
                : null,
            JenisSoal::IsianRumpang => ! empty($kunci['rumpang']) && is_array($kunci['rumpang'])
                ? 'Rumpang: '.count($kunci['rumpang']).' bagian'
                : null,
            JenisSoal::Angka => isset($kunci['nilai'])
                ? 'Nilai: '.$kunci['nilai'].(! empty($kunci['satuan']) ? ' '.$kunci['satuan'] : '')
                : null,
            JenisSoal::Menjodohkan, JenisSoal::Mengurutkan => $soal->items_count > 0
                ? $soal->items_count.' pasangan/urutan'
                : null,
            JenisSoal::JawabanGanda => ! empty($skor['skor_parsial'])
                ? 'Skor parsial aktif'
                : null,
            default => null,
        };

        return [
            'teks' => mb_substr($teks, 0, 400),
            'tingkat' => $soal->difficulty,
            'status' => (string) $soal->status,
            'media' => (int) ($soal->media_count ?? 0),
            'ada_pembahasan' => $this->ekstrakTeks($soal->explanation_json) !== '',
            'opsi' => $opsi,
            'ringkas_kunci' => $ringkasKunci,
        ];
    }

    /**
     * Ringkasan kisi-kisi dan peringatan kesiapan paket.
     *
     * @return array{
     *     tingkat: array<string, int>,
     *     jenis: array<string, int>,
     *     peringatan: array<int, string>
     * }
     */
    private function kisi(QuestionPackage $paket): array
    {
        $butir = $paket->butir;
        $tingkat = ['mudah' => 0, 'sedang' => 0, 'sulit' => 0, 'belum_diatur' => 0];
        $jenis = [];
        $nonAktif = 0;
        $bobotNol = 0;

        foreach ($butir as $item) {
            $soal = $item->question;

            if ($soal === null) {
                continue;
            }

            $keyTingkat = in_array($soal->difficulty, ['mudah', 'sedang', 'sulit'], true)
                ? $soal->difficulty
                : 'belum_diatur';
            $tingkat[$keyTingkat]++;

            $labelJenis = $soal->question_type->label();
            $jenis[$labelJenis] = ($jenis[$labelJenis] ?? 0) + 1;

            if ($soal->status !== 'aktif') {
                $nonAktif++;
            }

            if ($item->bobotBerlaku() <= 0) {
                $bobotNol++;
            }
        }

        $peringatan = [];

        if ($butir->isEmpty()) {
            $peringatan[] = 'Paket belum memiliki butir soal.';
        }

        if ($nonAktif > 0) {
            $peringatan[] = $nonAktif.' butir berstatus belum aktif (draft/arsip).';
        }

        if ($bobotNol > 0) {
            $peringatan[] = $bobotNol.' butir memiliki bobot 0 atau negatif.';
        }

        return [
            'tingkat' => $tingkat,
            'jenis' => $jenis,
            'peringatan' => $peringatan,
        ];
    }

    /** @param array<string, mixed>|null $json */
    private function ekstrakHtml(?array $json): string
    {
        if ($json === null) {
            return '';
        }

        if (is_string($json['html'] ?? null) && trim($json['html']) !== '') {
            return $this->sematkanGambarHtml($json['html']);
        }

        return nl2br(e($this->ekstrakTeks($json)));
    }

    /**
     * Ubah tautan gambar internal (`/guru/berkas/{id}`) di dalam HTML menjadi data URI
     * agar DomPDF dapat merendernya tanpa permintaan HTTP.
     */
    private function sematkanGambarHtml(string $html): string
    {
        if (! str_contains($html, '/guru/berkas/')) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/<img\b([^>]*?)\bsrc=(["\'])([^"\']*\/guru\/berkas\/(\d+))\2([^>]*)>/i',
            function (array $cocok): string {
                $media = QuestionMedia::query()->find((int) $cocok[4]);
                $dataUri = $media !== null ? $this->mediaKeDataUri($media) : null;

                if ($dataUri === null) {
                    return $cocok[0];
                }

                return '<img'.$cocok[1].'src='.$cocok[2].$dataUri.$cocok[2].$cocok[5].'>';
            },
            $html,
        );
    }

    private function mediaKeDataUri(QuestionMedia $media): ?string
    {
        if (! $media->berkasGambar() || empty($media->storage_path)) {
            return null;
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($media->storage_path)) {
            return null;
        }

        $isi = $disk->get($media->storage_path);

        if ($isi === null || $isi === '') {
            return null;
        }

        $mime = $media->mime_type ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($isi);
    }

    /** @param array<string, mixed>|null $json */
    private function ekstrakTeks(?array $json): string
    {
        if ($json === null) {
            return '';
        }

        $teks = $json['teks'] ?? $json['text'] ?? $json['html'] ?? '';

        return trim(strip_tags((string) $teks));
    }

    private function formatKunci(Question $soal): string
    {
        $kunci = $soal->answer_key_json ?? [];

        if (isset($kunci['kunci']) && is_string($kunci['kunci'])) {
            return $kunci['kunci'];
        }

        if (isset($kunci['kunci']) && is_array($kunci['kunci'])) {
            return implode(', ', array_map('strval', $kunci['kunci']));
        }

        $benar = $soal->options->where('is_correct', true)->pluck('option_key')->all();

        if ($benar !== []) {
            return implode(', ', $benar);
        }

        return '';
    }
}
