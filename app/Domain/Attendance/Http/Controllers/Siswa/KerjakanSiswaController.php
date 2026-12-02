<?php

namespace App\Domain\Attendance\Http\Controllers\Siswa;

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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'butir' => $this->butirUntukSiswa($attempt, $peserta),
            'progres' => $this->jawaban->progres($attempt),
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
     *
     * @return array<int, array<string, mixed>>
     */
    private function butirUntukSiswa(ExamAttempt $attempt, ExamParticipant $peserta): array
    {
        $butir = $this->mesin->butir($attempt);

        return $butir->map(function (AttemptQuestion $b) use ($peserta) {
            $soal = $b->soal;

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
                ...$soal->untukSiswa(),
                'id' => $b->id,
                'nomor' => $b->display_order,
                'soal_id' => $soal->id,
                // Null berarti memakai urutan asli snapshot.
                'urutan_opsi' => $b->option_order_json,
                'urutan_butir' => $b->item_order_json,
                // Susun URL berkas dinamis dengan ID peserta, soal, dan media agar tidak bisa ditebak lintas ujian.
                'media' => $this->mediaUntukSiswa($soal, $peserta->id),
                'opsi' => $this->opsiUntukSiswa($soal, $peserta->id),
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
     * Sisipkan URL berkas dinamis pada media tiap opsi; kembalikan null jika opsi tidak memiliki media.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function opsiUntukSiswa(ExamQuestion $soal, int $pesertaId): ?array
    {
        $opsi = $soal->opsi_json;

        if (! is_array($opsi)) {
            return null;
        }

        return collect($opsi)
            ->map(function ($o) use ($soal, $pesertaId) {
                if (! is_array($o)) {
                    return $o;
                }

                $media = collect($o['media'] ?? [])
                    ->filter(fn ($m) => is_array($m) && isset($m['id']))
                    ->map(fn (array $m) => [
                        ...$m,
                        'url' => route('siswa.berkas', [
                            'peserta' => $pesertaId,
                            'soal' => $soal->id,
                            'media' => $m['id'],
                        ]),
                        'gambar' => str_starts_with((string) ($m['mime'] ?? ''), 'image/'),
                    ])
                    ->values()
                    ->all();

                return [
                    ...$o,
                    'media' => $media === [] ? null : $media,
                ];
            })
            ->all();
    }

    /**
     * Susun penunjuk media butir dengan URL dinamis dan flag gambar dari MIME.
     *
     * @return array<int, array<string, mixed>>
     */
    private function mediaUntukSiswa(ExamQuestion $soal, int $pesertaId): array
    {
        return collect($soal->media_json ?? [])
            ->filter(fn ($m) => is_array($m) && isset($m['id']))
            ->map(fn (array $m) => [
                ...$m,
                'url' => route('siswa.berkas', [
                    'peserta' => $pesertaId,
                    'soal' => $soal->id,
                    'media' => $m['id'],
                ]),
                'gambar' => str_starts_with((string) ($m['mime'] ?? ''), 'image/'),
            ])
            ->values()
            ->all();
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
            'status' => $attempt->fresh()?->status,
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
            $hasil = $penerjemah->terjemahkan($soal, $infoBahasa['kode'], (int) $peserta->school_id);
        } catch (GalatPenyedia $e) {
            return response()->json(['pesan' => $e->getMessage()], 422);
        }

        return response()->json($hasil);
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

    /** Timestamp pembaruan terakhir ujian untuk mendeteksi sinkronisasi snapshot soal. */
    private function soalVersi(ExamParticipant $peserta): int
    {
        $diperbarui = Exam::query()
            ->whereKey($peserta->exam_id)
            ->value('updated_at');

        return $diperbarui === null ? 0 : (int) strtotime((string) $diperbarui);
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

        return response()->json([
            ...$tindakan->toArray(),
            'jumlah' => $attempt->fresh()?->violation_count,
            'status' => $attempt->fresh()?->status,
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
     * Tambahkan delta detik aktif pada butir milik attempt ini.
     *
     * @param  array<int|string, mixed>  $delta
     */
    private function catatDurasiButir(ExamAttempt $attempt, array $delta): void
    {
        foreach ($delta as $butirId => $detik) {
            $id = (int) $butirId;
            $nilai = (int) $detik;

            if ($id <= 0 || $nilai <= 0) {
                continue;
            }

            AttemptQuestion::query()
                ->where('id', $id)
                ->where('exam_attempt_id', $attempt->id)
                ->increment('durasi_detik', min(3600, $nilai));
        }
    }
}
