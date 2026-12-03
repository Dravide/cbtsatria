<?php

namespace App\Domain\Attendance\Http\Controllers;

use App\Domain\Attendance\Models\RoomSignal;
use App\Domain\Attendance\Services\PantauPublik;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventAnnouncement;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamToken;
use App\Domain\Tenancy\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Layar publik mode IFP / TV - `/tv/{slug}`, TANPA login.
 *
 * =====================================================================
 * Mengapa terpisah dari `/pantau/{slug}`
 * =====================================================================
 * `/pantau/{slug}` dirancang untuk dibaca dan digulir di ponsel/laptop.
 * Laman ini dirancang khusus untuk layar besar 16:9 (IFP 65"-86" / TV
 * lorong) yang berjalan penuh satu layar tanpa scrollbar, berhuruf besar,
 * berganti halaman ruang otomatis, dan memadukan angka live dengan jam
 * hitung mundur, token sesi berjalan, pengumuman panitia, serta jadwal
 * sesi berikutnya.
 *
 * Batas privasi siswa identik dengan `/pantau/{slug}` dan `/jadwal/{slug}`:
 * tidak pernah memuat nama siswa, NIS, nomor kursi, atau nilai.
 */
class TvPublikController
{
    public function __construct(private readonly PantauPublik $pantau) {}

    public function tampilkan(string $slug): Response
    {
        $sekolah = $this->sekolah($slug);

        return Inertia::render('Publik/Tv', [
            'slug' => $slug,
            'denyut_url' => "/tv/{$slug}/denyut",
            ...$this->susunMuatan($sekolah),
        ]);
    }

    public function denyut(string $slug): JsonResponse
    {
        $sekolah = School::query()->where('papan_slug', $slug)->first();

        if ($sekolah === null) {
            return response()->json(['pesan' => 'Layar tidak ditemukan.'], 404);
        }

        return response()->json($this->susunMuatan($sekolah, true));
    }

    /** @return array<string, mixed> */
    private function susunMuatan(School $sekolah, bool $gunakanCache = false): array
    {
        $potret = $gunakanCache
            ? $this->pantau->susunTercache($sekolah)
            : $this->pantau->susun($sekolah);

        // Ketika sesi sudah selesai (tidak ada sesi berjalan maupun berikutnya),
        // layar TV kembali ke angka 0 dan mengosongkan daftar ruang.
        if (($potret['keadaan'] ?? null) === 'selesai') {
            $potret = [
                'ada' => false,
                'keadaan' => 'kosong',
                'sekolah' => $potret['sekolah'] ?? $sekolah->name,
                'diperbarui_jam' => $potret['diperbarui_jam'] ?? now()->format('H:i:s'),
                'sesi' => null,
                'ruang' => [],
                'angka' => [
                    'peserta' => 0,
                    'mengerjakan' => 0,
                    'selesai' => 0,
                    'belum_mulai' => 0,
                    'terputus' => 0,
                    'terkunci' => 0,
                ],
                'laporan' => [
                    'selesai' => 0,
                    'total' => 0,
                ],
            ];
        }

        $sesiAktifId = isset($potret['sesi']['id']) ? (int) $potret['sesi']['id'] : null;

        $mulaiIso = null;
        $selesaiIso = null;
        $soalVersi = null;
        $soalDiperbaruiJam = null;
        $tokens = [];

        if ($sesiAktifId !== null) {
            $sesiModel = ExamSession::query()
                ->withoutGlobalScopes()
                ->where('school_id', $sekolah->id)
                ->whereKey($sesiAktifId)
                ->with([
                    'exam' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'updated_at'),
                ])
                ->first(['id', 'exam_id', 'access_opens_at', 'hard_end_at']);

            $mulaiIso = $sesiModel?->access_opens_at?->toIso8601String();
            $selesaiIso = $sesiModel?->hard_end_at?->toIso8601String();
            $soalVersi = $sesiModel?->exam?->updated_at?->getTimestamp();
            $soalDiperbaruiJam = $sesiModel?->exam?->updated_at?->format('H:i');

            if (($potret['keadaan'] ?? null) === 'berjalan') {
                $tokens = $this->tokensAktif($sekolah->id, $sesiAktifId);
            }
        }

        $token = collect($tokens)->firstWhere('sesi_id', $sesiAktifId) ?? ($tokens[0] ?? null);
        $statusEventAktif = $this->statusEventAktif();
        $sekarang = now();

        $pengumuman = EventAnnouncement::query()
            ->withoutGlobalScopes()
            ->where('school_id', $sekolah->id)
            ->berlaku()
            ->whereHas('event', function ($q) use ($sekolah, $statusEventAktif) {
                $q->withoutGlobalScopes()
                    ->where('school_id', $sekolah->id)
                    ->whereIn('status', $statusEventAktif);
            })
            ->orderByRaw('CASE nada WHEN ? THEN 0 ELSE 1 END', [EventAnnouncement::NADA_PENTING])
            ->orderByDesc('created_at')
            ->limit(4)
            ->get()
            ->map(fn (EventAnnouncement $a) => [
                'id' => (int) $a->id,
                'judul' => $a->title,
                'isi' => $a->body,
                'nada' => $a->nada,
                'dibuat' => $a->created_at?->format('H:i'),
            ])
            ->values()
            ->all();

        // Sertakan sesi yang belum selesai/batal dari event aktif: baik yang
        // jadwal bukanya belum tiba, maupun yang masih berjalan di jendela hari
        // ini selain sesi utama yang sedang tampil di kisi ruang.
        $sesiBerikutnya = ExamSession::query()
            ->withoutGlobalScopes()
            ->where('school_id', $sekolah->id)
            ->whereNotIn('status', [StatusSesi::Selesai->value, StatusSesi::Batal->value])
            ->where(function ($q) use ($sekarang) {
                $q->where('access_opens_at', '>', $sekarang)
                    ->orWhere('hard_end_at', '>=', $sekarang);
            })
            ->when($sesiAktifId !== null, fn ($q) => $q->where('id', '!=', $sesiAktifId))
            ->whereHas('exam.event', function ($q) use ($sekolah, $statusEventAktif) {
                $q->withoutGlobalScopes()
                    ->where('school_id', $sekolah->id)
                    ->whereIn('status', $statusEventAktif);
            })
            ->with([
                'exam' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'subject_id', 'title'),
                'exam.subject' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
            ])
            ->orderByRaw('CASE WHEN access_opens_at > ? THEN 0 ELSE 1 END', [$sekarang])
            ->orderBy('access_opens_at')
            ->orderBy('id')
            ->limit(4)
            ->get()
            ->map(fn (ExamSession $s) => [
                'id' => (int) $s->id,
                'label' => $s->label(),
                'mapel' => $s->exam?->subject?->name,
                'ujian' => $s->exam?->title,
                'hari' => $s->access_opens_at?->isToday()
                    ? 'Hari ini'
                    : $s->access_opens_at?->locale('id')->translatedFormat('D, d M'),
                'jam' => ($s->access_opens_at?->format('H:i') ?? '--:--')
                    .'–'.($s->hard_end_at?->format('H:i') ?? '--:--'),
            ])
            ->values()
            ->all();

        $sinyal = RoomSignal::query()
            ->withoutGlobalScopes()
            ->where('school_id', $sekolah->id)
            ->where('status', RoomSignal::STATUS_AKTIF)
            ->whereHas('room.session', function ($q) {
                $q->withoutGlobalScopes()
                    ->whereNotIn('status', [StatusSesi::Selesai->value, StatusSesi::Batal->value])
                    ->where(fn ($w) => $w->whereNull('hard_end_at')->orWhere('hard_end_at', '>=', now()));
            })
            ->with([
                'room' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'event_room_id'),
                'room.eventRoom' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'room_id'),
                'room.eventRoom.room' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'code', 'name', 'location'),
            ])
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (RoomSignal $s) => [
                'id' => (int) $s->id,
                'ruang_id' => (int) $s->exam_session_room_id,
                'ruang' => $s->room?->eventRoom?->room?->code ?? 'Ruang',
                'ruang_nama' => $s->room?->eventRoom?->room?->name,
                'lokasi' => $s->room?->eventRoom?->room?->location,
                'jenis' => $s->jenis,
                'label' => $s->labelJenis(),
                'catatan' => $s->catatan,
                'pelapor' => $s->pelapor_nama,
                'jam' => $s->created_at?->format('H:i'),
            ])
            ->values()
            ->all();

        return [
            'potret' => $potret,
            'mulai_iso' => $mulaiIso,
            'selesai_iso' => $selesaiIso,
            'soal_versi' => $soalVersi,
            'soal_diperbarui_jam' => $soalDiperbaruiJam,
            'server_iso' => now()->toIso8601String(),
            'token' => $token,
            'tokens' => $tokens,
            'pengumuman' => $pengumuman,
            'sesi_berikutnya' => $sesiBerikutnya,
            'sinyal' => $sinyal,
        ];
    }

    /**
     * Ambil seluruh token sesi aktif (per mapel) secara read-only
     * tanpa mencatat `exam_token_views` setiap polling 5 detik.
     *
     * @return list<array{
     *     sesi_id: int,
     *     sesi: string,
     *     mapel: ?string,
     *     ujian: ?string,
     *     kode: string,
     *     berlaku_hingga: ?string
     * }>
     */
    private function tokensAktif(int $schoolId, ?int $sesiUtamaId): array
    {
        $statusAktif = $this->statusEventAktif();

        $sesiBerjalan = ExamSession::query()
            ->withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('status', StatusSesi::Berjalan->value)
            ->where(fn ($q) => $q->whereNull('hard_end_at')->orWhere('hard_end_at', '>=', now()))
            ->whereHas('exam.event', function ($q) use ($schoolId, $statusAktif) {
                $q->withoutGlobalScopes()
                    ->where('school_id', $schoolId)
                    ->whereIn('status', $statusAktif);
            })
            ->with([
                'exam' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'subject_id', 'title'),
                'exam.subject' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
            ])
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$sesiUtamaId ?? 0])
            ->orderBy('access_opens_at')
            ->orderBy('id')
            ->get();

        if ($sesiBerjalan->isEmpty()) {
            return [];
        }

        $tokenPerSesi = ExamToken::query()
            ->withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->whereIn('exam_session_id', $sesiBerjalan->pluck('id'))
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->whereNotNull('token_encrypted')
            ->orderByDesc('id')
            ->get(['id', 'exam_session_id', 'token_encrypted', 'valid_until'])
            ->unique('exam_session_id')
            ->keyBy('exam_session_id');

        return $sesiBerjalan
            ->map(function (ExamSession $sesi) use ($tokenPerSesi): ?array {
                /** @var ExamToken|null $baris */
                $baris = $tokenPerSesi->get($sesi->id);

                if ($baris === null || $baris->token_encrypted === null) {
                    return null;
                }

                try {
                    $kode = Crypt::decryptString($baris->token_encrypted);
                } catch (Throwable) {
                    return null;
                }

                return [
                    'sesi_id' => (int) $sesi->id,
                    'sesi' => $sesi->label(),
                    'mapel' => $sesi->exam?->subject?->name,
                    'ujian' => $sesi->exam?->title,
                    'kode' => $kode,
                    'berlaku_hingga' => $baris->valid_until?->format('H:i'),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function statusEventAktif(): array
    {
        return array_values(array_map(
            fn (EventStatus $s) => $s->value,
            EventStatus::belumSelesai(),
        ));
    }

    private function sekolah(string $slug): School
    {
        $sekolah = School::query()->where('papan_slug', $slug)->first();

        if ($sekolah === null) {
            abort(404);
        }

        return $sekolah;
    }
}
