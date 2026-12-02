<?php

namespace App\Domain\Question\Http\Controllers;

use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\TeacherProfile;
use App\Domain\Question\Jobs\GenerateKisiKisiAi;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionBlueprint;
use App\Domain\Question\Models\QuestionBlueprintItem;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Services\EksporKisiKisi;
use App\Domain\Tenancy\Services\PengaturanAiSekolah;
use App\Support\Ai\TugasAiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pusat Unduh Kisi-kisi Soal (AI) untuk konsol Guru (`/guru/unduh-kisi-kisi`).
 */
class KisiKisiController
{
    public function index(
        Request $request,
        EksporKisiKisi $ekspor,
        PengaturanAiSekolah $pengaturanAi,
    ): Response {
        Gate::authorize('viewAny', Question::class);

        $user = $request->user();
        $mapelIds = $user->role->isAdmin()
            ? []
            : TeachingAssignment::query()
                ->where('teacher_id', $user->id)
                ->distinct()
                ->pluck('subject_id')
                ->map(fn ($id) => (int) $id)
                ->all();

        $daftarPaket = QuestionPackage::query()
            ->with(['subject:id,name', 'penulis:id,name'])
            ->withCount('butir')
            ->when(
                ! $user->role->isAdmin(),
                fn ($q) => $q->where(function ($sub) use ($mapelIds, $user): void {
                    if ($mapelIds !== []) {
                        $sub->whereIn('subject_id', $mapelIds)
                            ->orWhere('created_by', $user->id);
                    } else {
                        $sub->where('created_by', $user->id);
                    }
                }),
            )
            ->orderByDesc('id')
            ->get();

        $paketIdDiminta = (int) $request->query('paket', 0);
        /** @var QuestionPackage|null $paketAktif */
        $paketAktif = $paketIdDiminta > 0
            ? $daftarPaket->firstWhere('id', $paketIdDiminta)
            : ($daftarPaket->first(fn (QuestionPackage $p) => (int) $p->butir_count > 0) ?? $daftarPaket->first());

        $aiConfig = $pengaturanAi->ambil();
        $kuotaAi = $user->role === Role::Teacher
            ? TeacherProfile::untukGuru($user)->ringkasKuotaAi()
            : null;

        return Inertia::render('Guru/UnduhKisiKisi/Index', [
            'paket_opsi' => $daftarPaket->map(fn (QuestionPackage $p): array => [
                'id' => (int) $p->id,
                'kode' => (string) ($p->code ?? ''),
                'nama' => (string) $p->name,
                'mapel' => (string) ($p->subject?->name ?? 'Umum'),
                'tingkat' => (string) ($p->grade_level ?? '-'),
                'butir' => (int) $p->butir_count,
                'status' => $p->status->value,
                'status_label' => $p->status->label(),
                'penulis' => (string) ($p->penulis?->name ?? '-'),
            ])->values()->all(),
            'aktif' => $paketAktif !== null ? $ekspor->susunData($paketAktif, $user->school) : null,
            'kuota_ai' => $kuotaAi,
            'ai_siap' => $aiConfig !== null && $aiConfig->siap(),
            'kurikulum_opsi' => collect(QuestionBlueprint::KURIKULUM)
                ->map(fn (string $label, string $nilai) => ['nilai' => $nilai, 'label' => $label])
                ->values()
                ->all(),
            'gaya_opsi' => collect(QuestionBlueprint::GAYA_INDIKATOR)
                ->map(fn (string $label, string $nilai) => ['nilai' => $nilai, 'label' => $label])
                ->values()
                ->all(),
            'boleh_kelola' => $user->role === Role::Teacher,
        ]);
    }

    public function usulkanCp(
        Request $request,
        QuestionPackage $paket,
        PengaturanAiSekolah $pengaturanAi,
    ): JsonResponse {
        Gate::authorize('viewPaket', $paket);
        $this->pastikanGuruDanAiSiap($request, $paket, $pengaturanAi, 1);

        $data = $request->validate([
            'kurikulum' => ['required', 'string', Rule::in(array_keys(QuestionBlueprint::KURIKULUM))],
        ]);

        $user = $request->user();
        $tugasId = TugasAiCache::buatId();
        TugasAiCache::antre($tugasId, (int) $user->id, (int) $user->school_id);

        GenerateKisiKisiAi::dispatch(
            $tugasId,
            (int) $user->id,
            (int) $user->school_id,
            (int) $paket->id,
            [
                'mode' => 'usulkan_cp',
                'kurikulum' => $data['kurikulum'],
            ],
        );

        return TugasAiCache::responsSetelahDispatch(
            $tugasId,
            (int) $user->id,
            (int) $user->school_id,
            route('guru.kisi-kisi.status', $tugasId),
        );
    }

    public function generate(
        Request $request,
        QuestionPackage $paket,
        PengaturanAiSekolah $pengaturanAi,
    ): JsonResponse {
        Gate::authorize('viewPaket', $paket);

        $data = $request->validate([
            'mode' => ['required', 'string', Rule::in(['semua', 'semua_jaga_manual', 'baru_saja', 'butir_terpilih'])],
            'question_ids' => ['nullable', 'array'],
            'question_ids.*' => ['integer'],
            'kurikulum' => ['required', 'string', Rule::in(array_keys(QuestionBlueprint::KURIKULUM))],
            'gaya_indikator' => ['required', 'string', Rule::in(array_keys(QuestionBlueprint::GAYA_INDIKATOR))],
            'judul_asesmen' => ['nullable', 'string', 'max:255'],
            'tahun_pelajaran' => ['nullable', 'string', 'max:40'],
            'alokasi_waktu' => ['nullable', 'string', 'max:60'],
            'nama_penyusun' => ['nullable', 'string', 'max:120'],
            'nip_penyusun' => ['nullable', 'string', 'max:60'],
            'nama_pengetahui' => ['nullable', 'string', 'max:120'],
            'nip_pengetahui' => ['nullable', 'string', 'max:60'],
            'jabatan_pengetahui' => ['nullable', 'string', 'max:120'],
            'arahan_cp' => ['nullable', 'string', 'max:2000'],
            'sertakan_kunci' => ['nullable', 'boolean'],
        ]);

        if ($data['mode'] === 'butir_terpilih' && empty($data['question_ids'])) {
            return response()->json([
                'pesan' => 'Pilih minimal satu nomor soal untuk digenerate ulang.',
            ], 422);
        }

        $jumlahTarget = $data['mode'] === 'butir_terpilih'
            ? count($data['question_ids'] ?? [])
            : $paket->butir()->count();

        if ($jumlahTarget === 0) {
            return response()->json([
                'pesan' => 'Paket soal belum memiliki butir soal.',
            ], 422);
        }

        $estimasiBatch = max(1, (int) ceil($jumlahTarget / 15));
        $this->pastikanGuruDanAiSiap($request, $paket, $pengaturanAi, $estimasiBatch);

        $user = $request->user();
        $tugasId = TugasAiCache::buatId();
        TugasAiCache::antre($tugasId, (int) $user->id, (int) $user->school_id);

        GenerateKisiKisiAi::dispatch(
            $tugasId,
            (int) $user->id,
            (int) $user->school_id,
            (int) $paket->id,
            [
                ...$data,
                'question_ids' => array_map('intval', $data['question_ids'] ?? []),
                'sertakan_kunci' => (bool) ($data['sertakan_kunci'] ?? false),
            ],
        );

        return TugasAiCache::responsSetelahDispatch(
            $tugasId,
            (int) $user->id,
            (int) $user->school_id,
            route('guru.kisi-kisi.status', $tugasId),
        );
    }

    public function statusAi(Request $request, string $tugas): JsonResponse
    {
        $user = $request->user();

        return TugasAiCache::responsStatus($tugas, (int) $user->id, (int) $user->school_id);
    }

    public function simpan(Request $request, QuestionPackage $paket): RedirectResponse
    {
        Gate::authorize('viewPaket', $paket);

        if ($request->user()->role !== Role::Teacher) {
            abort(403, 'Hanya Guru yang dapat menyunting kisi-kisi.');
        }

        $data = $request->validate([
            'kurikulum' => ['required', 'string', Rule::in(array_keys(QuestionBlueprint::KURIKULUM))],
            'gaya_indikator' => ['required', 'string', Rule::in(array_keys(QuestionBlueprint::GAYA_INDIKATOR))],
            'judul_asesmen' => ['nullable', 'string', 'max:255'],
            'tahun_pelajaran' => ['nullable', 'string', 'max:40'],
            'alokasi_waktu' => ['nullable', 'string', 'max:60'],
            'nama_penyusun' => ['nullable', 'string', 'max:120'],
            'nip_penyusun' => ['nullable', 'string', 'max:60'],
            'nama_pengetahui' => ['nullable', 'string', 'max:120'],
            'nip_pengetahui' => ['nullable', 'string', 'max:60'],
            'jabatan_pengetahui' => ['nullable', 'string', 'max:120'],
            'arahan_cp' => ['nullable', 'string', 'max:2000'],
            'sertakan_kunci' => ['required', 'boolean'],
            'items' => ['nullable', 'array'],
            'items.*.question_id' => ['required', 'integer'],
            'items.*.cp_kd' => ['nullable', 'string', 'max:1000'],
            'items.*.materi_pokok' => ['nullable', 'string', 'max:255'],
            'items.*.indikator_soal' => ['nullable', 'string', 'max:2000'],
            'items.*.level_kognitif' => ['required', 'string', Rule::in(['L1', 'L2', 'L3'])],
            'items.*.dimensi_kognitif' => ['nullable', 'string', Rule::in(['C1', 'C2', 'C3', 'C4', 'C5', 'C6'])],
            'items.*.kunci_singkat' => ['nullable', 'string', 'max:255'],
            'items.*.verified' => ['required', 'boolean'],
        ]);

        $user = $request->user();
        $paket->loadMissing('butir.question');
        $butirPaket = $paket->butir->keyBy('question_id');

        DB::transaction(function () use ($paket, $user, $data, $butirPaket): void {
            $blueprint = QuestionBlueprint::query()->firstOrNew([
                'school_id' => (int) $user->school_id,
                'question_package_id' => (int) $paket->id,
            ]);

            if (! $blueprint->exists) {
                $blueprint->created_by = (int) $user->id;
            }

            $blueprint->fill([
                'updated_by' => (int) $user->id,
                'kurikulum' => $data['kurikulum'],
                'gaya_indikator' => $data['gaya_indikator'],
                'judul_asesmen' => ($data['judul_asesmen'] ?? null) ?: null,
                'tahun_pelajaran' => ($data['tahun_pelajaran'] ?? null) ?: null,
                'alokasi_waktu' => ($data['alokasi_waktu'] ?? null) ?: null,
                'nama_penyusun' => ($data['nama_penyusun'] ?? null) ?: null,
                'nip_penyusun' => ($data['nip_penyusun'] ?? null) ?: null,
                'nama_pengetahui' => ($data['nama_pengetahui'] ?? null) ?: null,
                'nip_pengetahui' => ($data['nip_pengetahui'] ?? null) ?: null,
                'jabatan_pengetahui' => ($data['jabatan_pengetahui'] ?? null) ?: 'Kepala Sekolah',
                'arahan_cp' => ($data['arahan_cp'] ?? null) ?: null,
                'sertakan_kunci' => (bool) $data['sertakan_kunci'],
            ]);
            $blueprint->save();

            $tersimpan = $blueprint->items()->get()->keyBy('question_id');

            foreach ($data['items'] ?? [] as $row) {
                $qid = (int) $row['question_id'];
                $pkgItem = $butirPaket->get($qid);

                if ($pkgItem === null || $pkgItem->question === null) {
                    continue;
                }

                $cpKd = trim((string) ($row['cp_kd'] ?? ''));
                $materi = trim((string) ($row['materi_pokok'] ?? ''));
                $indikator = trim((string) ($row['indikator_soal'] ?? ''));

                if ($cpKd === '' && $materi === '' && $indikator === '' && ! $tersimpan->has($qid)) {
                    continue;
                }

                /** @var QuestionBlueprintItem|null $lama */
                $lama = $tersimpan->get($qid);
                $berubah = $lama === null
                    || $lama->cp_kd !== $cpKd
                    || $lama->materi_pokok !== $materi
                    || $lama->indikator_soal !== $indikator
                    || $lama->level_kognitif !== $row['level_kognitif'];

                QuestionBlueprintItem::query()->updateOrCreate(
                    [
                        'school_id' => (int) $user->school_id,
                        'question_blueprint_id' => (int) $blueprint->id,
                        'question_id' => $qid,
                    ],
                    [
                        'cp_kd' => $cpKd !== '' ? $cpKd : ($lama?->cp_kd ?? '-'),
                        'materi_pokok' => $materi !== '' ? $materi : ($lama?->materi_pokok ?? '-'),
                        'indikator_soal' => $indikator !== '' ? $indikator : ($lama?->indikator_soal ?? '-'),
                        'level_kognitif' => $row['level_kognitif'],
                        'dimensi_kognitif' => $row['dimensi_kognitif'] ?: ($lama?->dimensi_kognitif ?? 'C3'),
                        'kunci_singkat' => filled($row['kunci_singkat'] ?? null) ? trim((string) $row['kunci_singkat']) : null,
                        'edited_manually' => $berubah ? true : (bool) ($lama?->edited_manually ?? false),
                        'verified' => (bool) $row['verified'],
                        'source_fingerprint' => QuestionBlueprintItem::fingerprintSoal($pkgItem->question),
                    ],
                );
            }
        });

        return back()->with('sukses', 'Perubahan kisi-kisi tersimpan.');
    }

    public function unduhPdf(Request $request, QuestionPackage $paket, EksporKisiKisi $ekspor): HttpResponse
    {
        Gate::authorize('viewPaket', $paket);

        $namaBerkas = 'kisi-kisi-'.str($paket->code ?: $paket->name)->slug().'.pdf';

        return $ekspor->buatPdf($paket, $request->user()->school)->download($namaBerkas);
    }

    public function unduhExcel(Request $request, QuestionPackage $paket, EksporKisiKisi $ekspor): BinaryFileResponse
    {
        Gate::authorize('viewPaket', $paket);

        $path = $ekspor->buatExcelTempPath($paket, $request->user()->school);
        $namaBerkas = 'kisi-kisi-'.str($paket->code ?: $paket->name)->slug().'.xlsx';

        return response()->download($path, $namaBerkas, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function pastikanGuruDanAiSiap(
        Request $request,
        QuestionPackage $paket,
        PengaturanAiSekolah $pengaturanAi,
        int $butuhKuota,
    ): void {
        $user = $request->user();

        if ($user->role !== Role::Teacher) {
            abort(403, 'Hanya Guru yang dapat menjalankan generator kisi-kisi AI.');
        }

        if ($paket->butir()->count() === 0) {
            abort(422, 'Paket soal belum memiliki butir soal.');
        }

        $aiConfig = $pengaturanAi->ambil();
        if ($aiConfig === null || ! $aiConfig->siap()) {
            abort(422, 'Penyedia AI belum diaktifkan oleh Admin sekolah.');
        }

        $kuota = TeacherProfile::untukGuru($user)->ringkasKuotaAi();
        if ($kuota['sisa'] < 1) {
            abort(422, 'Kuota AI Anda habis (0 tersisa). Hubungi Admin sekolah untuk menambah atau mereset kuota.');
        }
    }
}
