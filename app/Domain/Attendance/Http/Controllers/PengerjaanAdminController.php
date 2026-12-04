<?php

namespace App\Domain\Attendance\Http\Controllers;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Models\ExamViolation;
use App\Domain\Attendance\Services\JawabanService;
use App\Domain\Attendance\Services\MesinUjian;
use App\Domain\Attendance\Services\PencatatPelanggaran;
use App\Domain\Attendance\Services\PengendaliPengerjaan;
use App\Domain\Audit\Services\ActivityLogger;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Daftar terpusat seluruh pengerjaan siswa di konsol Admin.
 *
 * Memberi Admin satu pintu untuk memantau status seluruh peserta yang sudah
 * memulai pengerjaan (mengerjakan, terputus, terkunci, selesai, batal),
 * mereset, menghentikan, membuka kunci, maupun menyelesaikan ujian siswa secara
 * paksa beserta pratinjau progres soal masuk.
 */
class PengerjaanAdminController
{
    public function __construct(
        private readonly JawabanService $jawaban,
        private readonly MesinUjian $mesin,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', User::class);

        $schoolId = (int) $request->user()->school_id;
        $cari = trim((string) $request->query('cari', ''));
        $status = (string) $request->query('status', 'semua');
        $eventId = $request->integer('event_id') ?: null;
        $ruangId = $request->integer('ruang_id') ?: null;
        $sesiParam = trim((string) $request->query('sesi_id', ''));

        $partialHeader = (string) $request->header('X-Inertia-Partial-Data', '');
        $partialKeys = $partialHeader !== ''
            ? array_filter(array_map('trim', explode(',', $partialHeader)))
            : [];
        $isPartialTanpaOpsi = $partialKeys !== [] && ! in_array('opsi', $partialKeys, true);

        $daftarSesiModel = ExamSession::query()
            ->where('status', '!=', StatusSesi::Batal)
            ->with([
                'exam:id,event_id,subject_id,title',
                'exam.subject:id,name',
                'exam.event:id,code,name',
            ])
            ->when($eventId !== null, fn (Builder $q) => $q->whereHas(
                'exam',
                fn (Builder $e) => $e->where('event_id', $eventId),
            ))
            ->orderByRaw("CASE status WHEN 'berjalan' THEN 1 WHEN 'siap' THEN 2 WHEN 'selesai' THEN 3 ELSE 4 END")
            ->orderByDesc('access_opens_at')
            ->orderBy('session_number')
            ->get();

        $sesiIds = $daftarSesiModel->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Pada pembaruan otomatis tiap 10 detik, `opsi` tidak diminta — cukup cari sesi terpilih tanpa
        // mengagregasi ulang puluhan ribu baris di seluruh sesi lainnya.
        if ($isPartialTanpaOpsi) {
            [$sesiTerpilihId, $sesiNilai] = $this->pilihSesiCepat($schoolId, $sesiParam, $daftarSesiModel, $sesiIds);
            $daftarSesi = collect();
        } else {
            $hitungPerSesi = $this->hitungAttemptPerSesi($schoolId, $sesiIds);
            $daftarSesi = $this->formatDaftarSesi($daftarSesiModel, $hitungPerSesi);

            if ($sesiParam === 'semua') {
                $sesiTerpilihId = null;
                $sesiNilai = 'semua';
            } elseif ($sesiParam !== '' && in_array((int) $sesiParam, $sesiIds, true)) {
                $sesiTerpilihId = (int) $sesiParam;
                $sesiNilai = (string) $sesiTerpilihId;
            } else {
                $terbaik = $daftarSesi->first(fn (array $s): bool => $s['aktif'] > 0 && $s['status'] === StatusSesi::Berjalan->value)
                    ?? $daftarSesi->first(fn (array $s): bool => $s['aktif'] > 0)
                    ?? $daftarSesi->first(fn (array $s): bool => $s['total'] > 0)
                    ?? $daftarSesi->first();

                $sesiTerpilihId = $terbaik['id'] ?? null;
                $sesiNilai = $sesiTerpilihId !== null ? (string) $sesiTerpilihId : 'semua';
            }
        }

        $ambangPutus = now()->subSeconds(90);

        // Memakai JOIN langsung dan `school_id` pada anti-join `lebih_baru` agar MySQL
        // memakai indeks komposit `exam_participants(school_id, exam_session_id)` & `attempt_unik`.
        $dasar = ExamAttempt::query()
            ->join('exam_participants as p', function ($join): void {
                $join->on('p.id', '=', 'exam_attempts.exam_participant_id')
                    ->on('p.school_id', '=', 'exam_attempts.school_id');
            })
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('exam_attempts as lebih_baru')
                    ->whereColumn('lebih_baru.school_id', 'exam_attempts.school_id')
                    ->whereColumn('lebih_baru.exam_participant_id', 'exam_attempts.exam_participant_id')
                    ->whereColumn('lebih_baru.attempt_number', '>', 'exam_attempts.attempt_number');
            })
            ->when($eventId !== null, fn (Builder $q) => $q
                ->join('exams as ex', function ($join): void {
                    $join->on('ex.id', '=', 'p.exam_id')
                        ->on('ex.school_id', '=', 'p.school_id');
                })
                ->where('ex.event_id', $eventId))
            ->when($sesiTerpilihId !== null, fn (Builder $q) => $q->where('p.exam_session_id', $sesiTerpilihId))
            ->when($ruangId !== null, fn (Builder $q) => $q
                ->join('exam_session_rooms as esr', function ($join): void {
                    $join->on('esr.id', '=', 'p.exam_session_room_id')
                        ->on('esr.school_id', '=', 'p.school_id');
                })
                ->join('event_rooms as er', function ($join): void {
                    $join->on('er.id', '=', 'esr.event_room_id')
                        ->on('er.school_id', '=', 'esr.school_id');
                })
                ->where('er.room_id', $ruangId))
            ->when($cari !== '', function (Builder $q) use ($cari): void {
                $pola = '%'.$cari.'%';
                $q->leftJoin('users as u', 'u.id', '=', 'p.student_id')
                    ->leftJoin('student_profiles as sp', function ($join): void {
                        $join->on('sp.user_id', '=', 'u.id')
                            ->on('sp.school_id', '=', 'p.school_id');
                    })
                    ->leftJoin('event_participants as evp', function ($join): void {
                        $join->on('evp.id', '=', 'p.event_participant_id')
                            ->on('evp.school_id', '=', 'p.school_id');
                    })
                    ->leftJoin('classes as k', 'k.id', '=', 'evp.class_id')
                    ->where(function (Builder $sub) use ($pola): void {
                        $sub->where('u.name', 'like', $pola)
                            ->orWhere('u.username', 'like', $pola)
                            ->orWhere('sp.nis', 'like', $pola)
                            ->orWhere('k.name', 'like', $pola);
                    });
            });

        $rekapSql = (clone $dasar)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN exam_attempts.status = 'berjalan' THEN 1 ELSE 0 END) as mengerjakan")
            ->selectRaw(
                "SUM(CASE WHEN exam_attempts.status = 'berjalan' AND (exam_attempts.last_heartbeat_at IS NULL OR exam_attempts.last_heartbeat_at < ?) THEN 1 ELSE 0 END) as terputus",
                [$ambangPutus],
            )
            ->selectRaw("SUM(CASE WHEN exam_attempts.status = 'dikunci' THEN 1 ELSE 0 END) as terkunci")
            ->selectRaw("SUM(CASE WHEN exam_attempts.status = 'dikirim' THEN 1 ELSE 0 END) as selesai")
            ->selectRaw("SUM(CASE WHEN exam_attempts.status = 'kedaluwarsa' THEN 1 ELSE 0 END) as kedaluwarsa")
            ->selectRaw("SUM(CASE WHEN exam_attempts.status = 'batal' THEN 1 ELSE 0 END) as batal")
            ->first();

        $totalTabel = match ($status) {
            'aktif' => (int) ($rekapSql?->mengerjakan ?? 0) + (int) ($rekapSql?->terkunci ?? 0),
            'mengerjakan' => (int) ($rekapSql?->mengerjakan ?? 0),
            'terputus' => (int) ($rekapSql?->terputus ?? 0),
            'dikunci' => (int) ($rekapSql?->terkunci ?? 0),
            'dikirim' => (int) ($rekapSql?->selesai ?? 0),
            'kedaluwarsa' => (int) ($rekapSql?->kedaluwarsa ?? 0),
            'batal' => (int) ($rekapSql?->batal ?? 0),
            default => (int) ($rekapSql?->total ?? 0),
        };

        $kueriTabel = (clone $dasar)->when($status !== 'semua', function (Builder $q) use ($status, $ambangPutus): void {
            match ($status) {
                'aktif' => $q->whereIn('exam_attempts.status', [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI]),
                'mengerjakan' => $q->where('exam_attempts.status', ExamAttempt::STATUS_BERJALAN),
                'terputus' => $q->where('exam_attempts.status', ExamAttempt::STATUS_BERJALAN)
                    ->where(fn (Builder $sub) => $sub->whereNull('exam_attempts.last_heartbeat_at')->orWhere('exam_attempts.last_heartbeat_at', '<', $ambangPutus)),
                'dikunci' => $q->where('exam_attempts.status', ExamAttempt::STATUS_DIKUNCI),
                'dikirim' => $q->where('exam_attempts.status', ExamAttempt::STATUS_DIKIRIM),
                'kedaluwarsa' => $q->where('exam_attempts.status', ExamAttempt::STATUS_KEDALUWARSA),
                'batal' => $q->where('exam_attempts.status', ExamAttempt::STATUS_BATAL),
                default => null,
            };
        });

        $perHalaman = 50;
        $halamanKe = max(1, Paginator::resolveCurrentPage());

        $items = $totalTabel === 0
            ? collect()
            : $kueriTabel
                ->select('exam_attempts.*')
                ->with([
                    'penempatan:id,exam_id,event_participant_id,student_id,exam_session_id,exam_session_room_id,emergency_seat_number',
                    'penempatan.student:id,name,username',
                    'penempatan.student.studentProfile:id,user_id,nis',
                    'penempatan.pesertaEvent:id,class_id',
                    'penempatan.pesertaEvent.kelas:id,name',
                    'penempatan.exam:id,event_id,subject_id,code,title',
                    'penempatan.exam.event:id,code,name',
                    'penempatan.exam.subject:id,name',
                    'penempatan.session:id,exam_id,session_number,access_opens_at,hard_end_at',
                    'penempatan.room:id,event_room_id',
                    'penempatan.room.eventRoom:id,room_id',
                    'penempatan.room.eventRoom.room:id,code,name',
                ])
                ->orderByRaw("CASE exam_attempts.status WHEN 'berjalan' THEN 1 WHEN 'dikunci' THEN 2 WHEN 'dikirim' THEN 3 WHEN 'kedaluwarsa' THEN 4 ELSE 5 END")
                ->orderByDesc('exam_attempts.updated_at')
                ->orderByDesc('exam_attempts.id')
                ->forPage($halamanKe, $perHalaman)
                ->get();

        $halaman = new LengthAwarePaginator(
            $items,
            $totalTabel,
            $perHalaman,
            $halamanKe,
            [
                'path' => Paginator::resolveCurrentPath(),
                'query' => $request->query(),
            ],
        );

        $attemptIds = $items
            ->map(fn (ExamAttempt $a): int => (int) $a->id)
            ->values()
            ->all();

        $progresMap = $this->jawaban->progresMassal($schoolId, $attemptIds);

        $catatanAdminMap = $attemptIds === []
            ? collect()
            : ExamViolation::query()
                ->whereIn('exam_attempt_id', $attemptIds)
                ->whereIn('violation_type', ExamViolation::JENIS_PENGAWAS)
                ->orderByDesc('id')
                ->get(['id', 'exam_attempt_id', 'violation_type', 'occurred_at', 'metadata_json'])
                ->groupBy('exam_attempt_id');

        $pengerjaan = $halaman->through(function (ExamAttempt $att) use ($progresMap, $catatanAdminMap): array {
            $p = $att->penempatan;
            $stat = $progresMap[(int) $att->id] ?? ['total' => 0, 'terjawab' => 0, 'kosong' => 0, 'ditandai' => 0];
            $tindakan = $catatanAdminMap->get($att->id)?->first();
            $meta = is_array($tindakan?->metadata_json) ? $tindakan->metadata_json : [];

            $berjalan = $att->status === ExamAttempt::STATUS_BERJALAN;
            $terhubung = $berjalan ? $att->terhubung() : null;
            $selesai = in_array($att->status, [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA], true);

            return [
                'id' => $att->id,
                'peserta_id' => $p?->id,
                'attempt_ke' => (int) $att->attempt_number,
                'nama' => $p?->student?->name ?? 'Peserta',
                'username' => $p?->student?->username,
                'nis' => $p?->student?->studentProfile?->nis,
                'kelas' => $p?->pesertaEvent?->kelas?->name,
                'event_id' => $p?->exam?->event_id,
                'event_kode' => $p?->exam?->event?->code,
                'event_nama' => $p?->exam?->event?->name,
                'ujian_id' => $p?->exam_id,
                'ujian' => $p?->exam?->subject?->name ?? $p?->exam?->title ?? '—',
                'ujian_judul' => $p?->exam?->title,
                'sesi' => $p?->session?->label() ?? '—',
                'ruang_id' => $p?->exam_session_room_id,
                'ruang_kode' => $p?->room?->eventRoom?->room?->code ?? '—',
                'ruang_nama' => $p?->room?->eventRoom?->room?->name,
                'kursi' => $p?->emergency_seat_number,
                'status' => $att->status,
                'status_label' => $att->labelStatus(),
                'status_nada' => $att->nadaStatus(),
                'terhubung' => $terhubung,
                'terkunci' => $att->dikunci(),
                'kunci_alasan' => $att->lock_reason,
                'pelanggaran' => (int) $att->violation_count,
                'soal_total' => $stat['total'],
                'soal_masuk' => $stat['terjawab'],
                'soal_kosong' => $stat['kosong'],
                'soal_ditandai' => $stat['ditandai'],
                'mulai_jam' => $att->started_at?->format('H:i:s'),
                'mulai_tanggal' => $att->started_at?->format('d M Y'),
                'deadline_jam' => $att->deadline_at?->format('H:i'),
                'selesai_jam' => $att->submitted_at?->format('H:i:s'),
                'sisa_detik' => $berjalan ? $this->mesin->sisaDetik($att) : 0,
                'denyut_terakhir' => $att->last_heartbeat_at?->diffForHumans(),
                'denyut_jam' => $att->last_heartbeat_at?->format('H:i:s'),
                'diselesaikan_admin' => $tindakan?->violation_type === 'diselesaikan_admin',
                'tindakan_admin' => $tindakan === null ? null : [
                    'jenis' => $tindakan->violation_type,
                    'label' => $tindakan->labelJenis(),
                    'oleh' => is_string($meta['oleh'] ?? null) ? $meta['oleh'] : null,
                    'alasan' => is_string($meta['alasan'] ?? null)
                        ? $meta['alasan']
                        : (is_string($meta['pesan'] ?? null) ? $meta['pesan'] : null),
                    'waktu' => $tindakan->occurred_at?->format('d M H:i'),
                ],
                'bisa_reset' => $att->status !== ExamAttempt::STATUS_BATAL,
                'bisa_hentikan' => $att->status === ExamAttempt::STATUS_BERJALAN,
                'bisa_buka' => $att->dikunci(),
                'bisa_selesaikan' => in_array($att->status, [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI], true) && ! $selesai,
            ];
        });

        $sesiAktif = null;
        if ($sesiTerpilihId !== null) {
            if (! $isPartialTanpaOpsi) {
                $sesiAktif = $daftarSesi->firstWhere('id', $sesiTerpilihId);
            } else {
                $modelAktif = $daftarSesiModel->firstWhere('id', $sesiTerpilihId);
                if ($modelAktif !== null) {
                    $sesiAktif = $this->formatSatuSesi(
                        $modelAktif,
                        (int) ($rekapSql?->total ?? 0),
                        (int) ($rekapSql?->mengerjakan ?? 0) + (int) ($rekapSql?->terkunci ?? 0),
                    );
                }
            }
        }

        return Inertia::render('Admin/Pengerjaan/Index', [
            'pengerjaan' => $pengerjaan,
            'sesi_aktif' => $sesiAktif,
            'angka' => [
                'total' => (int) ($rekapSql?->total ?? 0),
                'mengerjakan' => (int) ($rekapSql?->mengerjakan ?? 0),
                'terputus' => (int) ($rekapSql?->terputus ?? 0),
                'terkunci' => (int) ($rekapSql?->terkunci ?? 0),
                'selesai' => (int) ($rekapSql?->selesai ?? 0),
                'kedaluwarsa' => (int) ($rekapSql?->kedaluwarsa ?? 0),
                'batal' => (int) ($rekapSql?->batal ?? 0),
            ],
            'filters' => [
                'cari' => $cari,
                'status' => $status,
                'event_id' => $eventId !== null ? (string) $eventId : '',
                'sesi_id' => $sesiNilai,
                'ruang_id' => $ruangId !== null ? (string) $ruangId : '',
            ],
            'opsi' => fn () => [
                'events' => SchoolEvent::query()
                    ->orderByDesc('id')
                    ->get(['id', 'code', 'name'])
                    ->map(fn (SchoolEvent $e): array => [
                        'nilai' => (string) $e->id,
                        'label' => $e->code.' · '.$e->name,
                    ])
                    ->values()
                    ->all(),
                'sesi' => $daftarSesi->all(),
                'ruangs' => Room::query()
                    ->orderBy('code')
                    ->get(['id', 'code', 'name'])
                    ->map(fn (Room $r): array => [
                        'nilai' => (string) $r->id,
                        'label' => $r->code.($r->name ? ' · '.$r->name : ''),
                    ])
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function reset(
        ExamAttempt $attempt,
        Request $request,
        PengendaliPengerjaan $kendali,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('viewAny', User::class);

        $valid = $request->validate([
            'alasan' => ['required', 'string', 'min:4', 'max:200'],
        ], [], ['alasan' => 'alasan reset']);

        $alasan = trim($valid['alasan']);
        $pelaku = 'Admin '.($request->user()?->name ?? '');

        try {
            $nomor = $kendali->reset($attempt, $pelaku, $alasan);
        } catch (RuntimeException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Meriset pengerjaan ujian dari laman pengerjaan', $attempt, [
            'peserta_id' => $attempt->exam_participant_id,
            'attempt_number' => $nomor,
            'alasan' => $alasan,
        ]);

        return back()->with(
            'sukses',
            'Pengerjaan ke-'.$nomor.' dibatalkan. Siswa akan mengulang dari awal saat membuka gerbang.',
        );
    }

    public function hentikan(
        ExamAttempt $attempt,
        Request $request,
        PengendaliPengerjaan $kendali,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('viewAny', User::class);

        $valid = $request->validate([
            'pesan' => ['required', 'string', 'min:4', 'max:300'],
        ], [], ['pesan' => 'pesan penghentian']);

        $pesan = trim($valid['pesan']);
        $pelaku = 'Admin '.($request->user()?->name ?? '');

        try {
            $kendali->blokir($attempt, $pesan, $pelaku, $request->user()?->id);
        } catch (RuntimeException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menghentikan pengerjaan siswa dari laman pengerjaan', $attempt, [
            'peserta_id' => $attempt->exam_participant_id,
            'pesan' => $pesan,
        ]);

        return back()->with('sukses', 'Pengerjaan siswa dihentikan. Pesan Anda tampil di layar peserta.');
    }

    public function bukaKunci(
        ExamAttempt $attempt,
        Request $request,
        PencatatPelanggaran $pencatat,
    ): RedirectResponse {
        Gate::authorize('viewAny', User::class);

        if (! $attempt->dikunci()) {
            return back()->with('galat', 'Pengerjaan peserta ini tidak sedang terkunci.');
        }

        $valid = $request->validate([
            'alasan' => ['nullable', 'string', 'max:200'],
        ]);

        $alasan = trim((string) ($valid['alasan'] ?? ''));

        $pencatat->catatPembukaan(
            $attempt,
            'Admin '.($request->user()?->name ?? ''),
            $alasan === '' ? 'Dibuka dari laman pengerjaan Admin.' : $alasan,
            $request->user()?->id,
        );

        return back()->with('sukses', 'Kunci dibuka. Siswa dapat melanjutkan mengerjakan.');
    }

    public function selesaikan(
        ExamAttempt $attempt,
        Request $request,
        PengendaliPengerjaan $kendali,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('viewAny', User::class);

        $valid = $request->validate([
            'alasan' => ['required', 'string', 'min:4', 'max:300'],
        ], [], ['alasan' => 'keterangan penyelesaian']);

        $alasan = trim($valid['alasan']);
        $pelaku = 'Admin '.($request->user()?->name ?? '');

        try {
            $kendali->selesaikan($attempt, $alasan, $pelaku, $request->user()?->id);
        } catch (RuntimeException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menyelesaikan pengerjaan siswa oleh Admin', $attempt, [
            'peserta_id' => $attempt->exam_participant_id,
            'alasan' => $alasan,
        ]);

        return back()->with('sukses', 'Ujian siswa diselesaikan oleh Admin dan nilainya langsung dihitung.');
    }

    public function tambahWaktu(
        ExamAttempt $attempt,
        Request $request,
        PengendaliPengerjaan $kendali,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('viewAny', User::class);

        $valid = $request->validate([
            'menit' => ['required', 'integer', 'min:1', 'max:180'],
            'alasan' => ['required', 'string', 'min:4', 'max:200'],
        ], [], [
            'menit' => 'tambahan waktu',
            'alasan' => 'alasan penambahan waktu',
        ]);

        $menit = (int) $valid['menit'];
        $alasan = trim($valid['alasan']);
        $pelaku = 'Admin '.($request->user()?->name ?? '');

        try {
            $baru = $kendali->tambahWaktu($attempt, $menit, $alasan, $pelaku, $request->user()?->id);
        } catch (RuntimeException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menambah waktu pengerjaan siswa dari laman pengerjaan', $attempt, [
            'peserta_id' => $attempt->exam_participant_id,
            'menit' => $menit,
            'alasan' => $alasan,
            'deadline_baru' => $baru->toIso8601String(),
        ]);

        return back()->with('sukses', "Waktu pengerjaan ditambah {$menit} menit (berakhir pukul {$baru->format('H:i')}).");
    }

    /**
     * Hitung ringkasan attempt terbaru per sesi memakai indeks `attempt_unik(school_id, exam_participant_id, attempt_number)`.
     *
     * @param  array<int, int>  $sesiIds
     */
    private function hitungAttemptPerSesi(int $schoolId, array $sesiIds): Collection
    {
        if ($sesiIds === []) {
            return collect();
        }

        return DB::table('exam_attempts as a')
            ->join('exam_participants as p', function ($join): void {
                $join->on('p.id', '=', 'a.exam_participant_id')
                    ->on('p.school_id', '=', 'a.school_id');
            })
            ->where('a.school_id', $schoolId)
            ->whereIn('p.exam_session_id', $sesiIds)
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('exam_attempts as lebih_baru')
                    ->whereColumn('lebih_baru.school_id', 'a.school_id')
                    ->whereColumn('lebih_baru.exam_participant_id', 'a.exam_participant_id')
                    ->whereColumn('lebih_baru.attempt_number', '>', 'a.attempt_number');
            })
            ->groupBy('p.exam_session_id')
            ->selectRaw(
                'p.exam_session_id, COUNT(*) as total, SUM(CASE WHEN a.status IN (?, ?) THEN 1 ELSE 0 END) as aktif',
                [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI],
            )
            ->get()
            ->keyBy('exam_session_id');
    }

    /**
     * Pilih sesi aktif pada partial reload tanpa mengagregasi semua sesi yang sudah selesai.
     *
     * @param  Collection<int, ExamSession>  $daftarSesiModel
     * @param  array<int, int>  $sesiIds
     * @return array{0: int|null, 1: string}
     */
    private function pilihSesiCepat(
        int $schoolId,
        string $sesiParam,
        Collection $daftarSesiModel,
        array $sesiIds,
    ): array {
        if ($sesiParam === 'semua') {
            return [null, 'semua'];
        }

        if ($sesiParam !== '' && in_array((int) $sesiParam, $sesiIds, true)) {
            $id = (int) $sesiParam;

            return [$id, (string) $id];
        }

        if ($sesiIds === []) {
            return [null, 'semua'];
        }

        // Pakai indeks `(school_id, status)` untuk menemukan sesi yang masih punya attempt aktif saja.
        $sesiAktifIds = DB::table('exam_attempts as a')
            ->join('exam_participants as p', function ($join): void {
                $join->on('p.id', '=', 'a.exam_participant_id')
                    ->on('p.school_id', '=', 'a.school_id');
            })
            ->where('a.school_id', $schoolId)
            ->whereIn('a.status', [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI])
            ->whereIn('p.exam_session_id', $sesiIds)
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('exam_attempts as lebih_baru')
                    ->whereColumn('lebih_baru.school_id', 'a.school_id')
                    ->whereColumn('lebih_baru.exam_participant_id', 'a.exam_participant_id')
                    ->whereColumn('lebih_baru.attempt_number', '>', 'a.attempt_number');
            })
            ->distinct()
            ->pluck('p.exam_session_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $terbaik = $daftarSesiModel->first(
            fn (ExamSession $s): bool => $sesiAktifIds->has($s->id) && $s->status === StatusSesi::Berjalan,
        ) ?? $daftarSesiModel->first(
            fn (ExamSession $s): bool => $sesiAktifIds->has($s->id),
        );

        if ($terbaik === null) {
            $hitungPerSesi = $this->hitungAttemptPerSesi($schoolId, $sesiIds);
            $terbaik = $daftarSesiModel->first(
                fn (ExamSession $s): bool => ((int) ($hitungPerSesi->get($s->id)?->total ?? 0)) > 0,
            ) ?? $daftarSesiModel->first();
        }

        $sesiTerpilihId = $terbaik?->id !== null ? (int) $terbaik->id : null;

        return [$sesiTerpilihId, $sesiTerpilihId !== null ? (string) $sesiTerpilihId : 'semua'];
    }

    /**
     * @param  Collection<int, ExamSession>  $daftarSesiModel
     * @return Collection<int, array<string, mixed>>
     */
    private function formatDaftarSesi(Collection $daftarSesiModel, Collection $hitungPerSesi): Collection
    {
        return $daftarSesiModel->map(function (ExamSession $s) use ($hitungPerSesi): array {
            $rekap = $hitungPerSesi->get($s->id);

            return $this->formatSatuSesi(
                $s,
                (int) ($rekap?->total ?? 0),
                (int) ($rekap?->aktif ?? 0),
            );
        })->values();
    }

    /** @return array<string, mixed> */
    private function formatSatuSesi(ExamSession $s, int $total, int $aktif): array
    {
        $jam = $s->access_opens_at !== null && $s->hard_end_at !== null
            ? $s->access_opens_at->format('H:i').'–'.$s->hard_end_at->format('H:i')
            : null;
        $tanggal = $s->access_opens_at?->format('d M');

        return [
            'id' => (int) $s->id,
            'nilai' => (string) $s->id,
            'kode' => $s->label(),
            'ujian' => $s->exam?->subject?->name ?? $s->exam?->title ?? 'Ujian',
            'event_kode' => $s->exam?->event?->code,
            'tanggal' => $tanggal,
            'jam' => $jam,
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
            'total' => $total,
            'aktif' => $aktif,
            'label' => trim(implode(' · ', array_filter([
                $s->label(),
                $s->exam?->subject?->name ?? $s->exam?->title,
                $tanggal && $jam ? "{$tanggal} {$jam}" : ($jam ?? $tanggal),
            ]))),
        ];
    }
}
