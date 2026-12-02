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
use App\Domain\Exam\Models\Exam;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $ujianId = $request->integer('ujian_id') ?: null;
        $ruangId = $request->integer('ruang_id') ?: null;

        $ambangPutus = now()->subSeconds(90);

        $dasar = ExamAttempt::query()
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('exam_attempts as lebih_baru')
                    ->whereColumn('lebih_baru.exam_participant_id', 'exam_attempts.exam_participant_id')
                    ->whereColumn('lebih_baru.attempt_number', '>', 'exam_attempts.attempt_number');
            })
            ->whereHas('penempatan')
            ->when($eventId !== null, fn (Builder $q) => $q->whereHas(
                'penempatan.exam',
                fn (Builder $e) => $e->where('event_id', $eventId),
            ))
            ->when($ujianId !== null, fn (Builder $q) => $q->whereHas(
                'penempatan',
                fn (Builder $p) => $p->where('exam_id', $ujianId),
            ))
            ->when($ruangId !== null, fn (Builder $q) => $q->whereHas(
                'penempatan.room.eventRoom',
                fn (Builder $r) => $r->where('room_id', $ruangId),
            ))
            ->when($cari !== '', function (Builder $q) use ($cari): void {
                $pola = '%'.$cari.'%';
                $q->whereHas('penempatan', function (Builder $p) use ($pola): void {
                    $p->whereHas('student', function (Builder $s) use ($pola): void {
                        $s->where('name', 'like', $pola)
                            ->orWhere('username', 'like', $pola)
                            ->orWhereHas('studentProfile', fn (Builder $sp) => $sp->where('nis', 'like', $pola));
                    })->orWhereHas('pesertaEvent.kelas', fn (Builder $k) => $k->where('name', 'like', $pola));
                });
            });

        $rekapSql = (clone $dasar)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'berjalan' THEN 1 ELSE 0 END) as mengerjakan")
            ->selectRaw(
                "SUM(CASE WHEN status = 'berjalan' AND (last_heartbeat_at IS NULL OR last_heartbeat_at < ?) THEN 1 ELSE 0 END) as terputus",
                [$ambangPutus],
            )
            ->selectRaw("SUM(CASE WHEN status = 'dikunci' THEN 1 ELSE 0 END) as terkunci")
            ->selectRaw("SUM(CASE WHEN status = 'dikirim' THEN 1 ELSE 0 END) as selesai")
            ->selectRaw("SUM(CASE WHEN status = 'kedaluwarsa' THEN 1 ELSE 0 END) as kedaluwarsa")
            ->selectRaw("SUM(CASE WHEN status = 'batal' THEN 1 ELSE 0 END) as batal")
            ->first();

        $kueriTabel = (clone $dasar)->when($status !== 'semua', function (Builder $q) use ($status, $ambangPutus): void {
            match ($status) {
                'aktif' => $q->whereIn('status', [ExamAttempt::STATUS_BERJALAN, ExamAttempt::STATUS_DIKUNCI]),
                'mengerjakan' => $q->where('status', ExamAttempt::STATUS_BERJALAN),
                'terputus' => $q->where('status', ExamAttempt::STATUS_BERJALAN)
                    ->where(fn (Builder $sub) => $sub->whereNull('last_heartbeat_at')->orWhere('last_heartbeat_at', '<', $ambangPutus)),
                'dikunci' => $q->where('status', ExamAttempt::STATUS_DIKUNCI),
                'dikirim' => $q->where('status', ExamAttempt::STATUS_DIKIRIM),
                'kedaluwarsa' => $q->where('status', ExamAttempt::STATUS_KEDALUWARSA),
                'batal' => $q->where('status', ExamAttempt::STATUS_BATAL),
                default => null,
            };
        });

        $halaman = $kueriTabel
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
            ->orderByRaw("CASE status WHEN 'berjalan' THEN 1 WHEN 'dikunci' THEN 2 WHEN 'dikirim' THEN 3 WHEN 'kedaluwarsa' THEN 4 ELSE 5 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $attemptIds = collect($halaman->items())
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

        $events = SchoolEvent::query()
            ->orderByDesc('id')
            ->get(['id', 'code', 'name'])
            ->map(fn (SchoolEvent $e): array => [
                'nilai' => (string) $e->id,
                'label' => $e->code.' · '.$e->name,
            ])
            ->values()
            ->all();

        $ujians = Exam::query()
            ->with('subject:id,name')
            ->when($eventId !== null, fn (Builder $q) => $q->where('event_id', $eventId))
            ->orderBy('title')
            ->get(['id', 'subject_id', 'title'])
            ->map(fn (Exam $ex): array => [
                'nilai' => (string) $ex->id,
                'label' => ($ex->subject?->name ? $ex->subject->name.' · ' : '').$ex->title,
            ])
            ->values()
            ->all();

        $ruangs = Room::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (Room $r): array => [
                'nilai' => (string) $r->id,
                'label' => $r->code.($r->name ? ' · '.$r->name : ''),
            ])
            ->values()
            ->all();

        return Inertia::render('Admin/Pengerjaan/Index', [
            'pengerjaan' => $pengerjaan,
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
                'ujian_id' => $ujianId !== null ? (string) $ujianId : '',
                'ruang_id' => $ruangId !== null ? (string) $ruangId : '',
            ],
            'opsi' => [
                'events' => $events,
                'ujians' => $ujians,
                'ruangs' => $ruangs,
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
}
