<?php

namespace App\Domain\Question\Jobs;

use App\Domain\Identity\Models\TeacherProfile;
use App\Domain\Question\Models\QuestionBlueprint;
use App\Domain\Question\Models\QuestionBlueprintItem;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Question\Services\EksporKisiKisi;
use App\Domain\Question\Services\PenyusunKisiKisiAi;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Scopes\SchoolScope;
use App\Domain\Tenancy\Services\SchoolResolver;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\TugasAiCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menjalankan penyusunan kisi-kisi AI atau usulan CP/TP di worker antrean
 * agar request panjang ke LLM tidak menahan worker PHP-FPM.
 */
class GenerateKisiKisiAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 360;

    /**
     * @param  array{
     *     mode: string,
     *     kurikulum?: string,
     *     gaya_indikator?: string,
     *     judul_asesmen?: ?string,
     *     tahun_pelajaran?: ?string,
     *     alokasi_waktu?: ?string,
     *     nama_penyusun?: ?string,
     *     nip_penyusun?: ?string,
     *     nama_pengetahui?: ?string,
     *     nip_pengetahui?: ?string,
     *     jabatan_pengetahui?: ?string,
     *     arahan_cp?: ?string,
     *     sertakan_kunci?: bool,
     *     question_ids?: array<int, int>
     * }  $opsi
     */
    public function __construct(
        public readonly string $tugasId,
        public readonly int $userId,
        public readonly int $schoolId,
        public readonly int $paketId,
        public readonly array $opsi,
    ) {}

    public function handle(
        PenyusunKisiKisiAi $penyusun,
        EksporKisiKisi $ekspor,
        SchoolResolver $resolver,
    ): void {
        $resolver->untukSekolah($this->schoolId, function () use ($penyusun, $ekspor): void {
            try {
                $paket = QuestionPackage::query()
                    ->with([
                        'subject:id,name',
                        'butir.question.options',
                        'butir.question.media',
                    ])
                    ->find($this->paketId);

                if ($paket === null || $paket->butir->isEmpty()) {
                    TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                        'pesan' => 'Paket soal tidak ditemukan atau belum memiliki butir soal.',
                    ], 422);

                    return;
                }

                $mode = (string) ($this->opsi['mode'] ?? 'semua');

                if ($mode === 'usulkan_cp') {
                    $hasilCp = $penyusun->usulkanArahanCp(
                        $paket,
                        (string) ($this->opsi['kurikulum'] ?? 'merdeka'),
                    );

                    $kuotaBaru = $this->catatKuota(1);

                    TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, [
                        'arahan_cp' => $hasilCp['arahan_cp'],
                        'model_ai' => $hasilCp['model'],
                        'kuota' => $kuotaBaru,
                    ], 200);

                    return;
                }

                $blueprint = $this->simpanHeaderBlueprint($paket);
                $butirTerurut = $paket->butir->sortBy('position')->values();
                $itemTersimpan = $blueprint->items()->get()->keyBy('question_id');

                $target = match ($mode) {
                    'butir_terpilih' => $butirTerurut->filter(
                        fn (QuestionPackageItem $i) => in_array((int) $i->question_id, $this->opsi['question_ids'] ?? [], true),
                    )->values(),
                    'baru_saja' => $butirTerurut->filter(function (QuestionPackageItem $i) use ($itemTersimpan): bool {
                        $lama = $itemTersimpan->get($i->question_id);
                        if ($lama === null || $i->question === null) {
                            return true;
                        }

                        return $lama->source_fingerprint !== QuestionBlueprintItem::fingerprintSoal($i->question);
                    })->values(),
                    'semua_jaga_manual' => $butirTerurut->filter(function (QuestionPackageItem $i) use ($itemTersimpan): bool {
                        $lama = $itemTersimpan->get($i->question_id);

                        return $lama === null || ! $lama->edited_manually;
                    })->values(),
                    default => $butirTerurut,
                };

                $modelDipakai = $blueprint->model_ai;
                $kuotaTerpakai = 0;

                if ($target->isNotEmpty()) {
                    $chunks = $target->chunk(PenyusunKisiKisiAi::UKURAN_BATCH);
                    $hasilByQuestionId = [];

                    foreach ($chunks as $batch) {
                        $respon = $penyusun->susunBatch($paket, $batch, $this->opsi);
                        $modelDipakai = $respon['model'] ?: $modelDipakai;
                        $kuotaTerpakai++;

                        foreach ($respon['items'] as $baris) {
                            $hasilByQuestionId[(int) $baris['question_id']] = $baris;
                        }
                    }

                    DB::transaction(function () use ($blueprint, $target, $hasilByQuestionId, $modelDipakai, $paket): void {
                        foreach ($target as $pkgItem) {
                            $qid = (int) $pkgItem->question_id;
                            $dataAi = $hasilByQuestionId[$qid] ?? null;

                            if ($dataAi === null || $pkgItem->question === null) {
                                continue;
                            }

                            QuestionBlueprintItem::query()->updateOrCreate(
                                [
                                    'school_id' => $this->schoolId,
                                    'question_blueprint_id' => $blueprint->id,
                                    'question_id' => $qid,
                                ],
                                [
                                    'cp_kd' => $dataAi['cp_kd'],
                                    'materi_pokok' => $dataAi['materi_pokok'],
                                    'indikator_soal' => $dataAi['indikator_soal'],
                                    'level_kognitif' => $dataAi['level_kognitif'],
                                    'dimensi_kognitif' => $dataAi['dimensi_kognitif'],
                                    'kunci_singkat' => $dataAi['kunci_singkat'] !== '' ? $dataAi['kunci_singkat'] : null,
                                    'edited_manually' => false,
                                    'verified' => false,
                                    'source_fingerprint' => QuestionBlueprintItem::fingerprintSoal($pkgItem->question),
                                ],
                            );
                        }

                        $blueprint->forceFill([
                            'package_hash' => QuestionBlueprint::hitungHashPaket($paket),
                            'model_ai' => $modelDipakai,
                            'generated_at' => now(),
                            'updated_by' => $this->userId,
                        ])->save();
                    });
                } else {
                    $blueprint->forceFill([
                        'package_hash' => QuestionBlueprint::hitungHashPaket($paket),
                        'updated_by' => $this->userId,
                    ])->save();
                }

                $kuotaBaru = $kuotaTerpakai > 0 ? $this->catatKuota($kuotaTerpakai) : $this->ambilKuota();
                $school = School::query()->findOrFail($this->schoolId);
                $dataSegar = $ekspor->susunData($paket->fresh(['subject:id,name', 'penulis:id,name', 'butir.question.options']), $school);

                TugasAiCache::selesai($this->tugasId, $this->userId, $this->schoolId, [
                    'data' => $dataSegar,
                    'kuota' => $kuotaBaru,
                ], 200);
            } catch (GalatPenyedia $e) {
                TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                    'pesan' => $e->getMessage(),
                ], 422);
            } catch (Throwable $e) {
                report($e);

                TugasAiCache::gagal($this->tugasId, $this->userId, $this->schoolId, [
                    'pesan' => 'Gagal menyusun kisi-kisi melalui AI. Silakan coba lagi.',
                ], 422);
            }
        });
    }

    private function simpanHeaderBlueprint(QuestionPackage $paket): QuestionBlueprint
    {
        $existing = QuestionBlueprint::query()
            ->where('question_package_id', $paket->id)
            ->first();

        $blueprint = $existing ?? new QuestionBlueprint([
            'school_id' => $this->schoolId,
            'question_package_id' => $paket->id,
            'created_by' => $this->userId,
        ]);

        $blueprint->fill([
            'updated_by' => $this->userId,
            'kurikulum' => (string) ($this->opsi['kurikulum'] ?? $blueprint->kurikulum ?? 'merdeka'),
            'gaya_indikator' => (string) ($this->opsi['gaya_indikator'] ?? $blueprint->gaya_indikator ?? 'abcd'),
            'judul_asesmen' => $this->opsi['judul_asesmen'] ?? $blueprint->judul_asesmen,
            'tahun_pelajaran' => $this->opsi['tahun_pelajaran'] ?? $blueprint->tahun_pelajaran,
            'alokasi_waktu' => $this->opsi['alokasi_waktu'] ?? $blueprint->alokasi_waktu,
            'nama_penyusun' => $this->opsi['nama_penyusun'] ?? $blueprint->nama_penyusun,
            'nip_penyusun' => $this->opsi['nip_penyusun'] ?? $blueprint->nip_penyusun,
            'nama_pengetahui' => $this->opsi['nama_pengetahui'] ?? $blueprint->nama_pengetahui,
            'nip_pengetahui' => $this->opsi['nip_pengetahui'] ?? $blueprint->nip_pengetahui,
            'jabatan_pengetahui' => $this->opsi['jabatan_pengetahui'] ?? $blueprint->jabatan_pengetahui ?? 'Kepala Sekolah',
            'arahan_cp' => $this->opsi['arahan_cp'] ?? $blueprint->arahan_cp,
            'sertakan_kunci' => (bool) ($this->opsi['sertakan_kunci'] ?? $blueprint->sertakan_kunci ?? false),
        ]);
        $blueprint->save();

        return $blueprint;
    }

    /** @return array{batas: int, terpakai: int, sisa: int}|null */
    private function catatKuota(int $jumlah): ?array
    {
        $profil = TeacherProfile::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->schoolId)
            ->where('user_id', $this->userId)
            ->first();

        if ($profil === null) {
            return null;
        }

        $profil->increment('ai_used', max(1, $jumlah));

        return $profil->fresh()->ringkasKuotaAi();
    }

    /** @return array{batas: int, terpakai: int, sisa: int}|null */
    private function ambilKuota(): ?array
    {
        $profil = TeacherProfile::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->schoolId)
            ->where('user_id', $this->userId)
            ->first();

        return $profil?->ringkasKuotaAi();
    }
}
