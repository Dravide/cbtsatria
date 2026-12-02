<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Support\Cetak\KopSekolah;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Generator PDF Daftar Hadir Pengawas per sesi ujian (A4 Portrait).
 * Format tabel: No | Nama | Ruang | Kelas | Kehadiran | Tanda Tangan.
 */
final class DaftarHadirPengawasPdf
{
    /**
     * Daftar event milik sekolah beserta daftar sesinya untuk pemilih di /admin/unduhan.
     *
     * @return array<int, array{
     *     id: int,
     *     kode: string,
     *     nama: string,
     *     status: string,
     *     sesi: array<int, array{
     *         id: int,
     *         label: string,
     *         mapel: string,
     *         hari_tanggal: string,
     *         waktu: string,
     *         susulan: bool,
     *         ruang_count: int,
     *         pengawas_count: int
     *     }>
     * }>
     */
    public function daftarEventUntukSekolah(int $schoolId): array
    {
        $events = SchoolEvent::query()
            ->where('school_id', $schoolId)
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->get(['id', 'code', 'name', 'status', 'start_at']);

        if ($events->isEmpty()) {
            return [];
        }

        $exams = Exam::query()
            ->whereIn('event_id', $events->pluck('id'))
            ->with('subject:id,name')
            ->get(['id', 'event_id', 'title', 'subject_id']);

        $sessions = $exams->isEmpty()
            ? collect()
            : ExamSession::query()
                ->whereIn('exam_id', $exams->pluck('id'))
                ->withCount('rooms')
                ->orderBy('access_opens_at')
                ->orderBy('session_number')
                ->orderBy('id')
                ->get();

        $pengawasCountBySession = $sessions->isEmpty()
            ? collect()
            : SupervisionAssignment::query()
                ->join('exam_session_rooms', 'exam_session_rooms.id', '=', 'supervision_assignments.exam_session_room_id')
                ->whereIn('exam_session_rooms.exam_session_id', $sessions->pluck('id'))
                ->where('supervision_assignments.status', 'aktif')
                ->selectRaw('exam_session_rooms.exam_session_id as sesi_id, COUNT(*) as total')
                ->groupBy('exam_session_rooms.exam_session_id')
                ->pluck('total', 'sesi_id');

        $examById = $exams->keyBy('id');
        $sessionsByEvent = $sessions->groupBy(function (ExamSession $s) use ($examById): int {
            return (int) ($examById->get($s->exam_id)?->event_id ?? 0);
        });

        return $events->map(function (SchoolEvent $ev) use ($sessionsByEvent, $examById, $pengawasCountBySession): array {
            $sesiEvent = ($sessionsByEvent->get($ev->id) ?? collect())->map(function (ExamSession $s) use ($examById, $pengawasCountBySession): array {
                $exam = $examById->get($s->exam_id);
                $mapel = $exam?->subject?->name ?? $exam?->title ?? 'Ujian';
                $hariTanggal = $s->access_opens_at?->locale('id')->translatedFormat('D, d M Y') ?? '—';
                $waktu = $s->access_opens_at
                    ? $s->access_opens_at->format('H:i').'–'.($s->hard_end_at?->format('H:i') ?? '?')
                    : '—';

                return [
                    'id' => $s->id,
                    'label' => $s->label(),
                    'mapel' => $mapel,
                    'hari_tanggal' => $hariTanggal,
                    'waktu' => $waktu,
                    'susulan' => $s->susulan(),
                    'ruang_count' => (int) ($s->rooms_count ?? 0),
                    'pengawas_count' => (int) ($pengawasCountBySession->get($s->id) ?? 0),
                ];
            })->values()->all();

            return [
                'id' => $ev->id,
                'kode' => $ev->code,
                'nama' => $ev->name,
                'status' => $ev->status->value ?? (string) $ev->status,
                'sesi' => $sesiEvent,
            ];
        })->values()->all();
    }

    public function muatEvent(int $eventId, int $schoolId): SchoolEvent
    {
        return SchoolEvent::query()
            ->where('school_id', $schoolId)
            ->findOrFail($eventId);
    }

    /**
     * Susun data terstruktur Daftar Hadir Pengawas per sesi untuk PDF/pengujian.
     *
     * @return array{
     *     sesi: array<int, array{
     *         id: int,
     *         label: string,
     *         susulan: bool,
     *         mapel: string,
     *         hari_tanggal: string,
     *         waktu: string,
     *         jumlah_ruang: int,
     *         baris: array<int, array{
     *             nama: string,
     *             kode_petugas: ?string,
     *             jabatan: ?string,
     *             ruang_kode: string,
     *             ruang_nama: string,
     *             lokasi: ?string,
     *             kelas: array<int, string>,
     *             kelas_teks: string
     *         }>
     *     }>,
     *     ringkasan: array{sesi: int, penugasan: int}
     * }
     */
    public function dataUntukPdf(SchoolEvent $event, ?int $sesiId = null): array
    {
        $examIds = $event->exams()->pluck('id');

        $sesiQuery = ExamSession::query()
            ->whereIn('exam_id', $examIds)
            ->with(['exam:id,code,title,subject_id', 'exam.subject:id,code,name'])
            ->orderBy('access_opens_at')
            ->orderBy('session_number')
            ->orderBy('id');

        if ($sesiId !== null) {
            $sesiQuery->where('id', $sesiId);
        }

        $sesiList = $sesiQuery->get();

        if ($sesiId !== null && $sesiList->isEmpty()) {
            abort(404);
        }

        $ruangan = $sesiList->isEmpty()
            ? collect()
            : ExamSessionRoom::query()
                ->whereIn('exam_session_id', $sesiList->pluck('id'))
                ->with([
                    'eventRoom.room:id,code,name,location',
                    'supervisors' => fn ($q) => $q->where('status', 'aktif')->with([
                        'supervisor:id,name,username',
                        'supervisor.supervisorProfile:id,user_id,staff_code',
                    ]),
                ])
                ->get();

        $kelasPerRuangSesi = $ruangan->isEmpty()
            ? collect()
            : ExamParticipant::query()
                ->join('event_participants', 'event_participants.id', '=', 'exam_participants.event_participant_id')
                ->join('classes', 'classes.id', '=', 'event_participants.class_id')
                ->whereIn('exam_participants.exam_session_room_id', $ruangan->pluck('id'))
                ->where('exam_participants.status', ExamParticipant::STATUS_TERDAFTAR)
                ->select('exam_participants.exam_session_room_id', 'classes.name as kelas_nama')
                ->distinct()
                ->orderBy('classes.name')
                ->get()
                ->groupBy('exam_session_room_id')
                ->map(fn ($items) => $items->pluck('kelas_nama')->values()->all());

        $panitiaByUserId = $event->committee()
            ->where('status', 'aktif')
            ->where('position', 'not like', '%pengawas%')
            ->whereNotNull('user_id')
            ->pluck('position', 'user_id')
            ->all();

        $totalPenugasan = 0;

        $daftarSesi = $sesiList->map(function (ExamSession $s) use ($ruangan, $kelasPerRuangSesi, $panitiaByUserId, $sesiId, &$totalPenugasan): ?array {
            $ruangSesi = $ruangan
                ->where('exam_session_id', $s->id)
                ->sortBy(fn (ExamSessionRoom $r): string => $r->eventRoom?->room?->code ?? '', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();

            if ($sesiId === null && $ruangSesi->isEmpty()) {
                return null;
            }

            $hariTanggal = $s->access_opens_at?->locale('id')->translatedFormat('l, d M Y') ?? '—';
            $waktu = $s->access_opens_at
                ? $s->access_opens_at->format('H:i').'–'.($s->hard_end_at?->format('H:i') ?? '?')
                : '—';
            $mapel = $s->exam?->subject?->name ?? $s->exam?->title ?? 'Ujian';

            $baris = [];

            foreach ($ruangSesi as $r) {
                $kodeRuang = $r->eventRoom?->room?->code ?? '—';
                $namaRuang = $r->eventRoom?->room?->name ?? '—';
                $lokasi = $r->eventRoom?->room?->location;
                $kelas = $kelasPerRuangSesi->get($r->id, []);
                $kelasTeks = $kelas !== [] ? implode(', ', $kelas) : '—';

                $tugasRuang = $r->supervisors
                    ->filter(fn (SupervisionAssignment $t) => $t->status === 'aktif' && $t->supervisor !== null)
                    ->sortBy(fn (SupervisionAssignment $t): string => $t->supervisor?->name ?? '', SORT_NATURAL | SORT_FLAG_CASE)
                    ->values();

                foreach ($tugasRuang as $t) {
                    $totalPenugasan++;
                    $sid = (int) $t->supervisor_id;

                    $baris[] = [
                        'nama' => $t->supervisor->name,
                        'kode_petugas' => $t->supervisor->supervisorProfile?->staff_code,
                        'jabatan' => $panitiaByUserId[$sid] ?? null,
                        'ruang_kode' => $kodeRuang,
                        'ruang_nama' => $namaRuang,
                        'lokasi' => $lokasi,
                        'kelas' => $kelas,
                        'kelas_teks' => $kelasTeks,
                    ];
                }
            }

            return [
                'id' => $s->id,
                'label' => $s->label(),
                'susulan' => $s->susulan(),
                'mapel' => $mapel,
                'hari_tanggal' => $hariTanggal,
                'waktu' => $waktu,
                'jumlah_ruang' => $ruangSesi->count(),
                'baris' => $baris,
            ];
        })->filter()->values()->all();

        return [
            'sesi' => $daftarSesi,
            'ringkasan' => [
                'sesi' => count($daftarSesi),
                'penugasan' => $totalPenugasan,
            ],
        ];
    }

    public function buatPdf(SchoolEvent $event, ?int $sesiId = null, bool $monokrom = false): string
    {
        $event->load(['school', 'academicYear', 'semester']);

        $sekolah = $event->school;
        $kop = KopSekolah::dari($sekolah);
        $kop['alamat'] = $sekolah?->address;

        $settings = $sekolah?->settings ?? [];
        $kepsekNama = trim((string) ($settings['kepala_sekolah'] ?? ''));
        $kepsekNip = trim((string) ($settings['kepala_sekolah_nip'] ?? ''));

        $data = $this->dataUntukPdf($event, $sesiId);

        return Pdf::loadView('laporan.daftar-hadir-pengawas', [
            'sekolah' => $kop,
            'event' => $event,
            'sesi' => $data['sesi'],
            'ringkasan' => $data['ringkasan'],
            'monokrom' => $monokrom,
            'kepsek' => [
                'nama' => $kepsekNama !== '' ? $kepsekNama : null,
                'nip' => $kepsekNip !== '' ? $kepsekNip : null,
            ],
            'dicetak' => now()->locale('id')->translatedFormat('d M Y H:i'),
        ])->setPaper('a4', 'portrait')->output();
    }

    public function namaBerkas(SchoolEvent $event, ?int $sesiId = null): string
    {
        $kode = preg_replace('/[^A-Za-z0-9\-_]+/', '-', strtolower($event->code)) ?: (string) $event->id;

        if ($sesiId !== null) {
            return "daftar-hadir-pengawas-{$kode}-sesi-{$sesiId}.pdf";
        }

        return "daftar-hadir-pengawas-{$kode}.pdf";
    }
}
