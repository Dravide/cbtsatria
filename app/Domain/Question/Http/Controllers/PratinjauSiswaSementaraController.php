<?php

namespace App\Domain\Question\Http\Controllers;

use App\Domain\Question\Models\PackagePreviewSession;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionMedia;
use App\Domain\Question\Models\QuestionOption;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sesi pratinjau real laman siswa via tautan acak berbatas waktu.
 *
 * Memungkinkan Admin (atau penguji yang diberi URL) mencoba paket soal pada
 * komponen nyata pengerjaan siswa (`Siswa/Kerjakan`) untuk memeriksa rumus
 * KaTeX, gambar + zoom, isian rumpang, dan alur butir tanpa membuat event ujian
 * atau menulis attempt ke database.
 */
class PratinjauSiswaSementaraController
{
    /** Daftar tautan pratinjau yang masih aktif untuk satu paket. */
    public function daftar(QuestionPackage $paket): JsonResponse
    {
        if (! Gate::allows('viewPaket', $paket)) {
            abort(404, 'Paket tidak ditemukan.');
        }

        return response()->json([
            'daftar' => $this->daftarAktif($paket),
        ]);
    }

    /** Bangkitkan tautan acak baru dengan masa aktif tertentu (menit). */
    public function buat(Request $request, QuestionPackage $paket): JsonResponse
    {
        if (! Gate::allows('viewPaket', $paket)) {
            abort(404, 'Paket tidak ditemukan.');
        }

        $data = $request->validate([
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:240'],
            'shuffle_questions' => ['nullable', 'boolean'],
        ]);

        $durasi = (int) ($data['duration_minutes'] ?? 30);
        $acak = (bool) ($data['shuffle_questions'] ?? false);

        $sesi = PackagePreviewSession::create([
            'school_id' => $paket->school_id,
            'question_package_id' => $paket->id,
            'created_by' => $request->user()?->id,
            'token' => Str::random(32),
            'duration_minutes' => $durasi,
            'shuffle_questions' => $acak,
            'expires_at' => now()->addMinutes($durasi),
        ]);

        $sesi->load('creator:id,name');

        return response()->json([
            'sesi' => $this->ringkasSesi($sesi),
            'daftar' => $this->daftarAktif($paket),
        ], 201);
    }

    /** Matikan paksa tautan pratinjau sebelum waktunya habis. */
    public function matikan(PackagePreviewSession $sesi): JsonResponse
    {
        $paket = $sesi->package()->first();

        if ($paket === null || ! Gate::allows('viewPaket', $paket)) {
            abort(404, 'Sesi pratinjau tidak ditemukan.');
        }

        if ($sesi->revoked_at === null) {
            $sesi->update(['revoked_at' => now()]);
        }

        return response()->json([
            'ok' => true,
            'daftar' => $this->daftarAktif($paket),
        ]);
    }

    /** Buka laman pengerjaan siswa sungguhan menggunakan token tautan acak. */
    public function tampilkan(Request $request, string $token): Response|HttpResponse
    {
        $sesi = $this->cariSesi($token);

        if ($sesi === null || ! $sesi->masihAktif()) {
            return $this->halamanBerakhir($request, $sesi);
        }

        $paket = QuestionPackage::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('id', $sesi->question_package_id)
            ->with([
                'subject' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->select(['id', 'name', 'grade_level']),
                'butir' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->orderBy('position'),
                'butir.question' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class),
                'butir.question.options' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->orderBy('position'),
                'butir.question.options.media' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->orderBy('id'),
                'butir.question.items' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->orderBy('position'),
                'butir.question.media' => fn ($q) => $q->withoutGlobalScope(SchoolScope::class)->orderBy('id'),
            ])
            ->first();

        if ($paket === null) {
            return $this->halamanBerakhir($request, $sesi);
        }

        $daftarItem = $paket->butir
            ->filter(fn (QuestionPackageItem $b) => $b->question !== null)
            ->values();

        if ($sesi->shuffle_questions) {
            $daftarItem = $daftarItem->shuffle()->values();
        }

        $butirPayload = $daftarItem
            ->map(fn (QuestionPackageItem $item, int $index) => $this->bentukButirSiswa($item, $index + 1, $sesi->token))
            ->values()
            ->all();

        $total = count($butirPayload);

        return Inertia::render('Siswa/Kerjakan', [
            'peserta' => [
                'peserta_id' => 0,
                'ujian' => $paket->name,
                'mapel' => $paket->subject?->name,
                'ruang' => 'PRATINJAU',
                'kursi' => null,
            ],
            'attempt' => [
                'id' => $sesi->id,
                'nomor' => 1,
                'status' => 'berjalan',
                'sisa_detik' => $sesi->sisaDetik(),
                'deadline' => $sesi->expires_at->toIso8601String(),
                'boleh_mundur' => true,
            ],
            'butir' => $butirPayload,
            'progres' => [
                'total' => $total,
                'terjawab' => 0,
                'kosong' => $total,
                'ditandai' => 0,
                'ringkas' => '0/'.$total,
            ],
            'simpan_tiap_detik' => 60,
            'wajib_layar_penuh' => false,
            'deteksi_layar_terbagi' => false,
            'deteksi_jendela_mengambang' => false,
            'tanda_air_aktif' => false,
            'tanda_air' => [
                'nama' => 'Pratinjau Admin',
                'nomor_induk' => $paket->code,
            ],
            'terjemahan' => null,
            'mode_pratinjau' => [
                'token' => $sesi->token,
                'paket_nama' => $paket->name,
                'kode' => $paket->code,
                'tingkat' => $paket->grade_level ? 'Tingkat '.$paket->grade_level : 'Semua tingkat',
                'expires_at' => $sesi->expires_at->toIso8601String(),
                'status_url' => route('pratinjau-siswa.status', ['token' => $sesi->token], false),
            ],
        ]);
    }

    /** Alirkan media soal/opsi selama tautan pratinjau masih aktif dan milik paket yang sama. */
    public function media(string $token, int $media): StreamedResponse
    {
        $sesi = $this->cariSesi($token);

        if ($sesi === null || ! $sesi->masihAktif()) {
            abort(410, 'Sesi pratinjau telah berakhir.');
        }

        $berkas = QuestionMedia::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->find($media);

        if ($berkas === null || $berkas->question_id === null) {
            abort(404, 'Berkas media tidak ditemukan.');
        }

        $tercantum = QuestionPackageItem::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('question_package_id', $sesi->question_package_id)
            ->where('question_id', $berkas->question_id)
            ->exists();

        if (! $tercantum) {
            abort(404, 'Berkas media tidak ditemukan.');
        }

        $jalur = $berkas->storage_path;

        if ($jalur === null || ! Storage::disk('local')->exists($jalur)) {
            abort(404, 'Berkasnya tidak ada di penyimpanan.');
        }

        return Storage::disk('local')->response(
            $jalur,
            $berkas->nama_asli ?? basename($jalur),
            ['Content-Type' => $berkas->mime_type ?? 'application/octet-stream'],
        );
    }

    /** Cek cepat apakah tautan masih aktif (dipakai polling berkala di layar pratinjau). */
    public function status(string $token): JsonResponse
    {
        $sesi = $this->cariSesi($token);

        if ($sesi === null || ! $sesi->masihAktif()) {
            return response()->json([
                'aktif' => false,
                'sisa_detik' => 0,
            ], 410);
        }

        return response()->json([
            'aktif' => true,
            'sisa_detik' => $sesi->sisaDetik(),
        ]);
    }

    private function cariSesi(string $token): ?PackagePreviewSession
    {
        return PackagePreviewSession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('token', $token)
            ->first();
    }

    private function halamanBerakhir(Request $request, ?PackagePreviewSession $sesi): HttpResponse
    {
        $alasan = match (true) {
            $sesi === null => 'Tautan pratinjau tidak ditemukan atau tidak valid.',
            $sesi->revoked_at !== null => 'Sesi pratinjau ini telah dimatikan oleh Admin.',
            default => 'Waktu akses pratinjau sementara telah habis.',
        };

        return Inertia::render('Siswa/PratinjauBerakhir', [
            'alasan' => $alasan,
            'berakhir_pada' => ($sesi?->revoked_at ?? $sesi?->expires_at)?->format('d M Y H:i'),
        ])->toResponse($request)->setStatusCode(410);
    }

    /** @return array<int, array<string, mixed>> */
    private function daftarAktif(QuestionPackage $paket): array
    {
        return PackagePreviewSession::query()
            ->where('question_package_id', $paket->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with('creator:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PackagePreviewSession $s) => $this->ringkasSesi($s))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function ringkasSesi(PackagePreviewSession $sesi): array
    {
        return [
            'id' => $sesi->id,
            'token' => $sesi->token,
            'url' => route('pratinjau-siswa.tampilkan', ['token' => $sesi->token]),
            'duration_minutes' => $sesi->duration_minutes,
            'shuffle_questions' => (bool) $sesi->shuffle_questions,
            'expires_at' => $sesi->expires_at->toIso8601String(),
            'expires_at_label' => $sesi->expires_at->format('H:i'),
            'sisa_detik' => $sesi->sisaDetik(),
            'created_at_label' => $sesi->created_at?->format('H:i'),
            'pembuat' => $sesi->creator?->name,
        ];
    }

    /**
     * Format satu butir mengikuti bentuk payload `KerjakanSiswaController::butirUntukSiswa()`.
     * Kunci jawaban, rubrik, dan pembahasan sengaja tidak pernah dikirim.
     *
     * @return array<string, mixed>
     */
    private function bentukButirSiswa(QuestionPackageItem $item, int $nomor, string $token): array
    {
        /** @var Question $soal */
        $soal = $item->question;

        $mediaSoal = $soal->media
            ->whereNull('option_id')
            ->map(fn (QuestionMedia $m) => $this->bentukMediaSiswa($m, $token))
            ->values()
            ->all();

        $opsi = $soal->options->isEmpty()
            ? null
            : $soal->options
                ->map(fn (QuestionOption $o) => [
                    'kunci' => $o->option_key,
                    'teks' => $o->content_json,
                    'media' => $o->media->isEmpty()
                        ? null
                        : $o->media
                            ->map(fn (QuestionMedia $m) => $this->bentukMediaSiswa($m, $token))
                            ->values()
                            ->all(),
                ])
                ->values()
                ->all();

        $butir = $soal->items->isEmpty()
            ? null
            : $soal->items
                ->map(fn ($bi) => [
                    'kunci' => $bi->item_key,
                    'grup' => $bi->item_group,
                    'teks' => $bi->content_json,
                    'pasangan' => null,
                    'posisi' => $bi->position,
                ])
                ->values()
                ->all();

        return [
            'id' => $item->id,
            'nomor' => $nomor,
            'jenis' => $soal->question_type->value,
            'jenis_label' => $soal->question_type->label(),
            'judul' => $soal->title,
            'soal' => $soal->prompt_json,
            'opsi' => $opsi,
            'butir' => $butir,
            'skor' => $soal->scoring_config_json,
            'media' => $mediaSoal === [] ? null : $mediaSoal,
            'bobot' => $item->bobotBerlaku(),
            'urutan_opsi' => null,
            'urutan_butir' => null,
            'jawaban' => null,
            'rusak' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function bentukMediaSiswa(QuestionMedia $m, string $token): array
    {
        return [
            'id' => $m->id,
            'tipe' => $m->media_type,
            'mime' => $m->mime_type,
            'nama' => $m->nama_asli,
            'ukuran' => $m->ukuran === null ? null : (int) $m->ukuran,
            'url' => route('pratinjau-siswa.media', ['token' => $token, 'media' => $m->id], false),
            'gambar' => $m->berkasGambar(),
        ];
    }
}
