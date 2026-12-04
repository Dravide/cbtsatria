<?php

namespace App\Domain\Attendance\Http\Controllers\Siswa;

use App\Domain\Attendance\Jobs\TerjemahkanSoalAi;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\DenyutService;
use App\Domain\Attendance\Services\JawabanService;
use App\Domain\Attendance\Services\MesinUjian;
use App\Domain\Attendance\Services\PencatatPelanggaran;
use App\Domain\Attendance\Services\PenerjemahSoalAi;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Support\Ai\GalatPenyedia;
use App\Support\Ai\TugasAiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengerjaan soal ujian oleh siswa.
 * Payload butir disusun eksplisit lewat ExamQuestion::untukSiswa() agar kunci/rubrik/pembahasan tidak pernah terkirim.
 */
class KerjakanSiswaController extends SiswaDasar
{
    public function __construct(
        private readonly MesinUjian $mesin,
        private readonly JawabanService $jawaban,
    ) {}

    public function tampilkan(Request $request, ExamParticipant $peserta): Response|RedirectResponse
    {
        $peserta = $this->milikSaya($peserta);

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null) {
            return redirect()->route('siswa.gerbang', ['peserta' => $peserta->id]);
        }

        $attempt = $this->mesin->tutupBilaKedaluwarsa($attempt);

        // Attempt yang direset Admin diarahkan ke gerbang untuk mulai ulang, bukan laman selesai.
        if ($attempt->status === ExamAttempt::STATUS_BATAL) {
            return redirect()->route('siswa.gerbang', ['peserta' => $peserta->id]);
        }

        if ($attempt->dikunci()) {
            return redirect()->route('siswa.terkunci', ['peserta' => $peserta->id]);
        }

        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            return redirect()->route('siswa.selesai', ['peserta' => $peserta->id]);
        }

        $peserta->loadMissing('session');

        // Periksa ulang token aktif karena laman ini bisa dibuka langsung lewat URL tanpa lewat gerbang.
        if ($peserta->session?->tokenAktif() === null) {
            return redirect()
                ->route('siswa.gerbang', ['peserta' => $peserta->id])
                ->withErrors([
                    'token' => 'Token ujian sesi ini belum diterbitkan atau sudah dicabut. '
                        .'Tunggu Pengawas ruang atau Admin menerbitkannya, lalu ketik tokennya di gerbang.',
                ]);
        }

        $peserta->loadMissing([
            'exam.subject:id,name',
            'exam.event:id,enforce_fullscreen,detect_split_screen,detect_float_window,show_watermark',
            'room.eventRoom.room:id,code,name',
        ]);

        $butirAttempt = $this->mesin->butirDenganJawaban($attempt);

        return Inertia::render('Siswa/Kerjakan', [
            'peserta' => $this->ringkasPeserta($peserta),
            'attempt' => [
                'id' => $attempt->id,
                'nomor' => $attempt->attempt_number,
                'status' => $attempt->status,
                'sisa_detik' => $this->mesin->sisaDetik($attempt),
                'deadline' => $attempt->deadline_at?->toIso8601String(),
                'boleh_mundur' => (bool) ($peserta->exam?->allow_back_navigation ?? true),
            ],
            'butir' => $this->butirUntukSiswa($butirAttempt, $peserta),
            'progres' => $this->jawaban->progresDariKoleksi($butirAttempt),
            'soal_versi' => (int) ($peserta->exam?->updated_at?->getTimestamp() ?? 0),
            'simpan_tiap_detik' => $this->selangSimpan(),

            // Kirim ulang di sini karena laman bisa dibuka langsung tanpa melewati gerbang.
            'wajib_layar_penuh' => $this->wajibLayarPenuh($peserta),

            // Pengaturan penjaga layar dari event (jatuh ke false bila relasi hilang); ambang pelanggaran tetap di server.
            'deteksi_layar_terbagi' => (bool) ($peserta->exam?->event?->detect_split_screen ?? false),
            'deteksi_jendela_mengambang' => (bool) ($peserta->exam?->event?->detect_float_window ?? false),
            'tanda_air_aktif' => (bool) ($peserta->exam?->event?->show_watermark ?? false),

            // Pakai nama dan username (NIS), bukan NISN, untuk identitas watermark tangkapan layar.
            'tanda_air' => [
                'nama' => (string) auth()->user()?->name,
                'nomor_induk' => (string) auth()->user()?->username,
            ],
            'qr_secret' => hash_hmac(
                'sha256',
                'qr-darurat|'.$attempt->id.'|'.$attempt->started_at?->toIso8601String(),
                (string) config('app.key'),
            ),
            'terjemahan' => $request->user()?->studentProfile?->infoBahasaTerjemahan(),
            'siaran' => $peserta->exam_session_room_id
                ? Cache::get("ruang_siaran:{$peserta->exam_session_room_id}")
                : null,
        ]);
    }

    /**
     * Baca kebijakan layar penuh dari event (jatuh ke false jika relasi tidak lengkap agar tidak memblokir ujian).
     */
    private function wajibLayarPenuh(ExamParticipant $peserta): bool
    {
        return (bool) ($peserta->exam?->event?->enforce_fullscreen ?? false);
    }

    /**
     * Susun daftar butir untuk siswa tanpa kunci, rubrik, atau pembahasan.
     * Payload soal dasar dibaca dari cache Redis per `(school_id, exam_id)` agar
     * ribuan siswa tidak men-decode ratusan ribu kolom JSON dari MySQL secara serentak.
     *
     * @param  \Illuminate\Support\Collection<int, AttemptQuestion>  $butir
     * @return array<int, array<string, mixed>>
     */
    private function butirUntukSiswa(\Illuminate\Support\Collection $butir, ExamParticipant $peserta): array
    {
        $petaSoal = $this->petaSoalUntukSiswa((int) $peserta->school_id, (int) $peserta->exam_id);

        return $butir->map(function (AttemptQuestion $b) use ($peserta, $petaSoal) {
            $soalId = (int) $b->exam_question_id;
            $soal = $petaSoal[$soalId] ?? null;

            if ($soal === null) {
                // Tetap kirim placeholder jika snapshot hilang agar nomor urut butir berikutnya tidak bergeser.
                return [
                    'id' => $b->id,
                    'nomor' => $b->display_order,
                    'jenis' => 'pilihan_ganda',
                    'jenis_label' => 'Pilihan ganda',
                    'judul' => null,
                    'soal' => null,
                    'opsi' => [],
                    'butir' => null,
                    'skor' => null,
                    'media' => null,
                    'bobot' => 0.0,
                    'rusak' => true,
                ];
            }

            return [
                ...$soal['dasar'],
                'id' => $b->id,
                'nomor' => $b->display_order,
                'soal_id' => $soalId,
                // Null berarti memakai urutan asli snapshot.
                'urutan_opsi' => $b->option_order_json,
                'urutan_butir' => $b->item_order_json,
                // Susun URL berkas dinamis dengan ID peserta, soal, dan media agar tidak bisa ditebak lintas ujian.
                'media' => $this->sisipkanUrlMedia($soal['media'], $peserta->id, $soalId),
                'opsi' => $this->opsiDenganUrlMedia($soal['opsi'], $peserta->id, $soalId),
                'jawaban' => $b->jawaban === null ? null : [
                    'isi' => $b->jawaban->answer_json,
                    'versi' => $b->jawaban->version,
                    'ditandai' => (bool) $b->jawaban->ditandai,
                    'tersimpan' => $b->jawaban->saved_at?->toIso8601String(),
                ],
                'rusak' => false,
            ];
        })->all();
    }

    /**
     * Muat dan cache peta butir soal siswa-aman (tanpa kunci/rubrik/pembahasan) per ujian.
     *
     * @return array<int, array{dasar: array<string, mixed>, media: array<int, array<string, mixed>>, opsi: array<int, mixed>|null}>
     */
    private function petaSoalUntukSiswa(int $schoolId, int $examId): array
    {
        return Cache::remember(
            ExamQuestion::kunciCacheSiswa($schoolId, $examId),
            600,
            function () use ($schoolId, $examId): array {
                $daftar = ExamQuestion::query()
                    ->where('school_id', $schoolId)
                    ->where('exam_id', $examId)
                    ->get([
                        'id',
                        'position',
                        'bobot',
                        'jenis',
                        'judul',
                        'soal_json',
                        'opsi_json',
                        'butir_json',
                        'skor_json',
                        'media_json',
                    ]);

                $peta = [];

                foreach ($daftar as $soal) {
                    $peta[(int) $soal->id] = [
                        'dasar' => $soal->untukSiswa(),
                        'media' => $this->normalisasiMedia($soal->media_json ?? []),
                        'opsi' => $this->normalisasiOpsi($soal->opsi_json),
                    ];
                }

                return $peta;
            },
        );
    }

    /**
     * @param  array<int, mixed>  $daftar
     * @return array<int, array<string, mixed>>
     */
    private function normalisasiMedia(array $daftar): array
    {
        return collect($daftar)
            ->filter(fn ($m) => is_array($m) && isset($m['id']))
            ->map(fn (array $m) => [
                ...$m,
                'gambar' => str_starts_with((string) ($m['mime'] ?? ''), 'image/'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, mixed>|null
     */
    private function normalisasiOpsi(mixed $opsi): ?array
    {
        if (! is_array($opsi)) {
            return null;
        }

        return collect($opsi)
            ->map(function ($o) {
                if (! is_array($o)) {
                    return $o;
                }

                $media = $this->normalisasiMedia($o['media'] ?? []);

                return [
                    ...$o,
                    'media' => $media === [] ? null : $media,
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $daftarMedia
     * @return array<int, array<string, mixed>>
     */
    private function sisipkanUrlMedia(array $daftarMedia, int $pesertaId, int $soalId): array
    {
        return array_map(
            fn (array $m) => [
                ...$m,
                'url' => route('siswa.berkas', [
                    'peserta' => $pesertaId,
                    'soal' => $soalId,
                    'media' => $m['id'],
                ]),
            ],
            $daftarMedia,
        );
    }

    /**
     * @param  array<int, mixed>|null  $opsi
     * @return array<int, mixed>|null
     */
    private function opsiDenganUrlMedia(?array $opsi, int $pesertaId, int $soalId): ?array
    {
        if ($opsi === null) {
            return null;
        }

        return array_map(function ($o) use ($pesertaId, $soalId) {
            if (! is_array($o) || empty($o['media'])) {
                return $o;
            }

            return [
                ...$o,
                'media' => $this->sisipkanUrlMedia($o['media'], $pesertaId, $soalId),
            ];
        }, $opsi);
    }

    /**
     * Simpan satu jawaban via JSON untuk autosave latar belakang tanpa redirect.
     */
    public function simpan(Request $request, ExamParticipant $peserta, AttemptQuestion $butir): JsonResponse
    {
        $peserta = $this->milikSaya($peserta);

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null) {
            abort(404);
        }

        $this->mesin->tutupBilaKedaluwarsa($attempt);

        $valid = $request->validate([
            'isi' => ['array'],
            'versi' => ['nullable', 'integer', 'min:0'],
            'ditandai' => ['nullable', 'boolean'],
            'durasi_butir' => ['nullable', 'array'],
        ]);

        if (! empty($valid['durasi_butir']) && $attempt->status === ExamAttempt::STATUS_BERJALAN) {
            $this->catatDurasiButir($attempt, $valid['durasi_butir']);
        }

        $tersimpan = $this->jawaban->simpan(
            $attempt,
            $butir,
            $valid['isi'] ?? [],
            $valid['versi'] ?? null,
            $valid['ditandai'] ?? null,
        );

        return response()->json([
            'versi' => $tersimpan->version,
            'tersimpan' => $tersimpan->saved_at?->toIso8601String(),
            'terjawab' => $tersimpan->terjawab(),
            'ditandai' => (bool) $tersimpan->ditandai,
            'progres' => $this->jawaban->progres($attempt),
            'status' => $attempt->status,
        ]);
    }

    /** Tandai atau lepas status ragu pada satu butir. */
    public function tandai(Request $request, ExamParticipant $peserta, AttemptQuestion $butir): JsonResponse
    {
        $peserta = $this->milikSaya($peserta);

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null) {
            abort(404);
        }

        $this->mesin->tutupBilaKedaluwarsa($attempt);

        $valid = $request->validate(['ditandai' => ['required', 'boolean']]);

        $tersimpan = $this->jawaban->tandai($attempt, $butir, (bool) $valid['ditandai']);

        return response()->json([
            'ditandai' => (bool) $tersimpan->ditandai,
            'progres' => $this->jawaban->progres($attempt),
        ]);
    }

    /**
     * Terjemahkan satu butir soal ke bahasa siswa khusus memakai AI sekolah.
     */
    public function terjemahkan(
        Request $request,
        ExamParticipant $peserta,
        AttemptQuestion $butir,
        PenerjemahSoalAi $penerjemah,
    ): JsonResponse {
        $peserta = $this->milikSaya($peserta);

        $infoBahasa = $request->user()?->studentProfile?->infoBahasaTerjemahan();

        if ($infoBahasa === null) {
            abort(403, 'Akun ini tidak memiliki akses terjemahan soal.');
        }

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null || (int) $butir->exam_attempt_id !== (int) $attempt->id) {
            abort(404);
        }

        $attempt = $this->mesin->tutupBilaKedaluwarsa($attempt);

        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            return response()->json(['pesan' => 'Sesi ujian sudah berakhir.'], 422);
        }

        $soal = $butir->soal;

        if ($soal === null) {
            return response()->json(['pesan' => 'Soal tidak tersedia untuk diterjemahkan.'], 404);
        }

        try {
            $tersimpan = $penerjemah->dariCache($soal, $infoBahasa['kode'], (int) $peserta->school_id);
        } catch (GalatPenyedia $e) {
            return response()->json(['pesan' => $e->getMessage()], 422);
        }

        if ($tersimpan !== null) {
            return response()->json($tersimpan);
        }

        $userId = (int) $request->user()->id;
        $schoolId = (int) $peserta->school_id;
        $tugasId = TugasAiCache::buatId();

        TugasAiCache::antre($tugasId, $userId, $schoolId);

        TerjemahkanSoalAi::dispatch(
            $tugasId,
            $userId,
            $schoolId,
            (int) $soal->id,
            $infoBahasa['kode'],
        );

        return TugasAiCache::responsSetelahDispatch(
            $tugasId,
            $userId,
            $schoolId,
            route('siswa.butir.terjemahkan.status', ['peserta' => $peserta->id, 'tugas' => $tugasId], false),
        );
    }

    /**
     * Status polling hasil terjemahan soal yang dijalankan di antrean.
     */
    public function terjemahanStatus(Request $request, ExamParticipant $peserta, string $tugas): JsonResponse
    {
        $peserta = $this->milikSaya($peserta);

        return TugasAiCache::responsStatus(
            $tugas,
            (int) $request->user()->id,
            (int) $peserta->school_id,
        );
    }

    /**
     * Catat heartbeat berkala; tetap diterima pada attempt yang sudah selesai agar klien berhenti mengirim.
     */
    public function denyut(Request $request, ExamParticipant $peserta, DenyutService $denyut): JsonResponse
    {
        $peserta = $this->milikSaya($peserta);

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null) {
            abort(404);
        }

        $this->mesin->tutupBilaKedaluwarsa($attempt);

        $valid = $request->validate([
            'perangkat' => ['nullable', 'string', 'max:64'],
            'layar_penuh' => ['nullable', 'boolean'],
            'pelindung' => ['nullable', 'boolean'],
            'device_type' => ['nullable', 'string', 'max:32'],
            // Nomor tampilan di layar siswa (bukan exam_questions.position karena soal bisa diacak).
            'nomor' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'durasi_butir' => ['nullable', 'array'],
        ]);

        if (! empty($valid['durasi_butir']) && $attempt->status === ExamAttempt::STATUS_BERJALAN) {
            $this->catatDurasiButir($attempt, $valid['durasi_butir']);
        }

        // Hitung progres dari server sekali saja lalu gunakan untuk pencatatan denyut dan respons.
        $progres = $this->jawaban->progres($attempt);

        $hasil = $denyut->catat($attempt, $request, [
            ...$valid,
            'progres' => $progres['ringkas'],
        ]);

        return response()->json([
            ...$hasil,
            'progres' => $progres,
            'soal_versi' => $this->soalVersi($peserta),
        ]);
    }

    /** Timestamp pembaruan terakhir ujian dari cache Redis untuk mendeteksi sinkronisasi snapshot soal. */
    private function soalVersi(ExamParticipant $peserta): int
    {
        return (int) Cache::remember(
            ExamQuestion::kunciCacheVersi((int) $peserta->school_id, (int) $peserta->exam_id),
            600,
            function () use ($peserta): int {
                $diperbarui = Exam::query()
                    ->whereKey($peserta->exam_id)
                    ->value('updated_at');

                return $diperbarui === null ? 0 : (int) strtotime((string) $diperbarui);
            },
        );
    }

    /**
     * Terima laporan pelanggaran dari klien; seluruh klasifikasi dan ambang tetap diputuskan di server.
     * Mengembalikan tindakan dan sisa toleransi tanpa membocorkan konfigurasi ambang ke peramban.
     */
    public function laporkan(Request $request, ExamParticipant $peserta, PencatatPelanggaran $pencatat): JsonResponse
    {
        $peserta = $this->milikSaya($peserta);

        $attempt = $this->attemptTerakhir($peserta);

        if ($attempt === null) {
            abort(404);
        }

        $attempt = $this->mesin->tutupBilaKedaluwarsa($attempt);

        $valid = $request->validate([
            'jenis' => ['required', 'string', 'max:40'],
            'durasi_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            // Versi attempt dari klien untuk mengenali laporan basi dari tab yang tertinggal.
            'versi' => ['nullable', 'integer', 'min:0'],
        ], [], ['jenis' => 'jenis pelanggaran']);

        $tindakan = $pencatat->catat(
            $attempt,
            $valid['jenis'],
            $valid['durasi_ms'] ?? null,
        );

        $terbaru = ExamAttempt::query()
            ->whereKey($attempt->id)
            ->first(['id', 'violation_count', 'status']);

        return response()->json([
            ...$tindakan->toArray(),
            'jumlah' => $terbaru?->violation_count,
            'status' => $terbaru?->status,
        ]);
    }

    /** Selang autosave dari pengaturan sekolah, dibatasi 5-120 detik agar tidak terlalu rapat atau terlalu jarang. */
    private function selangSimpan(): int
    {
        $sekolah = auth()->user()?->school;

        $nilai = (int) ($sekolah?->settings['simpan_otomatis_detik'] ?? 20);

        return min(120, max(5, $nilai));
    }

    /**
     * Tambahkan delta detik aktif pada butir milik attempt ini dalam satu kueri bila > 1 butir.
     *
     * @param  array<int|string, mixed>  $delta
     */
    private function catatDurasiButir(ExamAttempt $attempt, array $delta): void
    {
        $bersih = [];

        foreach ($delta as $butirId => $detik) {
            $id = (int) $butirId;
            $nilai = (int) $detik;

            if ($id > 0 && $nilai > 0) {
                $bersih[$id] = min(3600, $nilai);
            }
        }

        if ($bersih === []) {
            return;
        }

        if (count($bersih) === 1) {
            $id = array_key_first($bersih);

            AttemptQuestion::query()
                ->where('id', $id)
                ->where('exam_attempt_id', $attempt->id)
                ->increment('durasi_detik', $bersih[$id]);

            return;
        }

        $cases = [];
        $bindings = [];

        foreach ($bersih as $id => $nilai) {
            $cases[] = 'WHEN ? THEN ?';
            $bindings[] = $id;
            $bindings[] = $nilai;
        }

        $placeholders = implode(', ', array_fill(0, count($bersih), '?'));
        $bindings[] = (int) $attempt->school_id;
        $bindings[] = (int) $attempt->id;
        array_push($bindings, ...array_keys($bersih));

        $caseSql = implode(' ', $cases);

        DB::update(
            "UPDATE attempt_questions SET durasi_detik = COALESCE(durasi_detik, 0) + CASE id {$caseSql} ELSE 0 END WHERE school_id = ? AND exam_attempt_id = ? AND id IN ({$placeholders})",
            $bindings,
        );
    }
}
