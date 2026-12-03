<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Enums\PeranTandaTangan;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\SessionReport;
use App\Domain\Attendance\Models\SessionReportSignature;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Models\SupervisionAssignment;
use App\Domain\Facility\Models\Room;
use App\Support\Cetak\KopSekolah;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Generator PDF Daftar Hadir Pengawas per sesi ujian (A4 Portrait).
 * Format kolom: No | Nama | Ruang | Kelas | Kehadiran | Tanda Tangan.
 */
final class DaftarHadirPengawasPdf
{
    public function __construct(
        private readonly KehadiranService $kehadiran,
    ) {}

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
                ->orderBy('access_opens_at')
                ->orderBy('session_number')
                ->orderBy('id')
                ->get();

        $ruangSemua = $sessions->isEmpty()
            ? collect()
            : ExamSessionRoom::query()
                ->whereIn('exam_session_id', $sessions->pluck('id'))
                ->with('eventRoom.room:id,code,name,khusus_perangkat')
                ->withCount(['supervisors as pengawas_aktif_count' => fn ($q) => $q->where('status', 'aktif')])
                ->get()
                ->reject(fn (ExamSessionRoom $r): bool => $this->adalahRuangKhusus($r->eventRoom?->room));

        $ruangRegulerBySession = $ruangSemua->groupBy('exam_session_id');

        $examById = $exams->keyBy('id');
        $sessionsByEvent = $sessions->groupBy(function (ExamSession $s) use ($examById): int {
            return (int) ($examById->get($s->exam_id)?->event_id ?? 0);
        });

        return $events->map(function (SchoolEvent $ev) use ($sessionsByEvent, $examById, $ruangRegulerBySession): array {
            $sesiEvent = ($sessionsByEvent->get($ev->id) ?? collect())->map(function (ExamSession $s) use ($examById, $ruangRegulerBySession): array {
                $exam = $examById->get($s->exam_id);
                $mapel = $exam?->subject?->name ?? $exam?->title ?? 'Ujian';
                $hariTanggal = $s->access_opens_at?->locale('id')->translatedFormat('D, d M Y') ?? '—';
                $waktu = $s->access_opens_at
                    ? $s->access_opens_at->format('H:i').'–'.($s->hard_end_at?->format('H:i') ?? '?')
                    : '—';
                $ruangSesi = $ruangRegulerBySession->get($s->id, collect());

                return [
                    'id' => $s->id,
                    'label' => $s->label(),
                    'mapel' => $mapel,
                    'hari_tanggal' => $hariTanggal,
                    'waktu' => $waktu,
                    'susulan' => $s->susulan(),
                    'ruang_count' => $ruangSesi->count(),
                    'pengawas_count' => (int) $ruangSesi->sum('pengawas_aktif_count'),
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
     *         rekap_siswa: array{total: int, hadir: int, tidak_hadir: int, belum_verifikasi: int},
     *         jumlah_ttd: int,
     *         baris: array<int, array{
     *             nama: string,
     *             kode_petugas: ?string,
     *             jabatan: ?string,
     *             ruang_kode: string,
     *             ruang_nama: string,
     *             kelas_ruang: string,
     *             siswa_total: int,
     *             siswa_hadir: int,
     *             siswa_terlambat: int,
     *             siswa_tidak_hadir: int,
     *             siswa_izin: int,
     *             siswa_belum_verifikasi: int,
     *             ttd_data_uri: ?string,
     *             ttd_nama: ?string,
     *             ttd_waktu: ?string,
     *             ttd_catatan: ?string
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
                    'eventRoom.room:id,code,name,location,khusus_perangkat',
                    'supervisors' => fn ($q) => $q->where('status', 'aktif')->with([
                        'supervisor:id,name,username',
                        'supervisor.supervisorProfile:id,user_id,staff_code',
                    ]),
                ])
                ->get()
                ->reject(fn (ExamSessionRoom $r): bool => $this->adalahRuangKhusus($r->eventRoom?->room))
                ->values();

        $ruangIds = $ruangan->pluck('id');

        // Peserta terdaftar per ruang-sesi (beserta kelas peserta sebagai cadangan jika lokasi ruang kosong).
        $pesertaSemua = $ruangIds->isEmpty()
            ? collect()
            : ExamParticipant::query()
                ->leftJoin('event_participants', 'event_participants.id', '=', 'exam_participants.event_participant_id')
                ->leftJoin('classes', 'classes.id', '=', 'event_participants.class_id')
                ->whereIn('exam_participants.exam_session_room_id', $ruangIds)
                ->where('exam_participants.status', ExamParticipant::STATUS_TERDAFTAR)
                ->select(
                    'exam_participants.id as id',
                    'exam_participants.exam_session_room_id as exam_session_room_id',
                    'classes.name as kelas_nama',
                )
                ->get();

        $pesertaPerRuang = $pesertaSemua->groupBy('exam_session_room_id');

        $recordsByPeserta = $pesertaSemua->isEmpty()
            ? collect()
            : AttendanceRecord::query()
                ->whereIn('exam_participant_id', $pesertaSemua->pluck('id'))
                ->get(['id', 'exam_participant_id', 'attendance_status'])
                ->keyBy('exam_participant_id');

        // Berita acara & tanda tangan digital pengawas per ruang-sesi.
        $laporanPerRuang = $ruangIds->isEmpty()
            ? collect()
            : SessionReport::query()
                ->whereIn('exam_session_room_id', $ruangIds)
                ->with(['tandaTangan' => fn ($q) => $q->where('peran', PeranTandaTangan::Pengawas->value)])
                ->get()
                ->keyBy('exam_session_room_id');

        $panitiaByUserId = $event->committee()
            ->where('status', 'aktif')
            ->where('position', 'not like', '%pengawas%')
            ->whereNotNull('user_id')
            ->pluck('position', 'user_id')
            ->all();

        $totalPenugasan = 0;

        $daftarSesi = $sesiList->map(function (ExamSession $s) use (
            $ruangan,
            $pesertaPerRuang,
            $recordsByPeserta,
            $laporanPerRuang,
            $panitiaByUserId,
            $sesiId,
            &$totalPenugasan,
        ): ?array {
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
            $rekapSesi = ['total' => 0, 'hadir' => 0, 'tidak_hadir' => 0, 'belum_verifikasi' => 0];
            $jumlahTtd = 0;

            foreach ($ruangSesi as $r) {
                $kodeRuang = $r->eventRoom?->room?->code ?? '—';
                $namaRuang = $r->eventRoom?->room?->name ?? '—';
                $lokasi = trim((string) ($r->eventRoom?->room?->location ?? ''));

                /** @var Collection<int, object> $pesertaRuang */
                $pesertaRuang = $pesertaPerRuang->get($r->id, collect());
                $kelasPeserta = $pesertaRuang
                    ->pluck('kelas_nama')
                    ->filter()
                    ->unique()
                    ->sort(SORT_NATURAL | SORT_FLAG_CASE)
                    ->values()
                    ->all();

                // Kolom Kelas menunjukkan ruang tersebut berada di kelas/lokasi mana.
                $kelasRuang = $lokasi !== ''
                    ? $lokasi
                    : ($kelasPeserta !== [] ? implode(', ', $kelasPeserta) : '—');

                $totalSiswa = $pesertaRuang->count();
                $recordsRuang = $pesertaRuang
                    ->map(fn ($p) => $recordsByPeserta->get($p->id))
                    ->filter()
                    ->values();
                $rekap = $this->kehadiran->rekapDari($recordsRuang);

                $siswaHadir = $rekap['hadir'] + $rekap['terlambat'];
                $siswaTidakHadir = $rekap['tidak_hadir'] + $rekap['izin'];
                $siswaBelum = max(0, $totalSiswa - ($siswaHadir + $siswaTidakHadir));

                $rekapSesi['total'] += $totalSiswa;
                $rekapSesi['hadir'] += $siswaHadir;
                $rekapSesi['tidak_hadir'] += $siswaTidakHadir;
                $rekapSesi['belum_verifikasi'] += $siswaBelum;

                /** @var SessionReport|null $laporan */
                $laporan = $laporanPerRuang->get($r->id);
                $ttdModel = $laporan?->tandaTanganPeran(PeranTandaTangan::Pengawas);
                $ttdDataUri = $this->ttdDataUri($ttdModel);

                $tugasRuang = $r->supervisors
                    ->filter(fn (SupervisionAssignment $t) => $t->status === 'aktif' && $t->supervisor !== null)
                    ->sortBy(fn (SupervisionAssignment $t): string => $t->supervisor?->name ?? '', SORT_NATURAL | SORT_FLAG_CASE)
                    ->values();

                foreach ($tugasRuang as $t) {
                    $totalPenugasan++;
                    $sid = (int) $t->supervisor_id;

                    $milikPengawasIni = $ttdModel !== null && (
                        $ttdModel->ditandatangani_oleh === null
                        || (int) $ttdModel->ditandatangani_oleh === $sid
                        || $tugasRuang->count() === 1
                    );

                    $ttdBarisUri = $milikPengawasIni ? $ttdDataUri : null;
                    if ($ttdBarisUri !== null) {
                        $jumlahTtd++;
                    }

                    $ttdCatatan = null;
                    if ($ttdModel !== null && ! $milikPengawasIni) {
                        $ttdCatatan = 'TTD berita acara oleh '.$ttdModel->nama;
                    }

                    $baris[] = [
                        'nama' => $t->supervisor->name,
                        'kode_petugas' => $t->supervisor->supervisorProfile?->staff_code,
                        'jabatan' => $panitiaByUserId[$sid] ?? null,
                        'ruang_kode' => $kodeRuang,
                        'ruang_nama' => $namaRuang,
                        'kelas_ruang' => $kelasRuang,
                        'siswa_total' => $totalSiswa,
                        'siswa_hadir' => $siswaHadir,
                        'siswa_terlambat' => $rekap['terlambat'],
                        'siswa_tidak_hadir' => $siswaTidakHadir,
                        'siswa_izin' => $rekap['izin'],
                        'siswa_belum_verifikasi' => $siswaBelum,
                        'ttd_data_uri' => $ttdBarisUri,
                        'ttd_nama' => $milikPengawasIni ? $ttdModel?->nama : null,
                        'ttd_waktu' => $milikPengawasIni ? $ttdModel?->ditandatangani_pada?->format('d/m H:i') : null,
                        'ttd_catatan' => $ttdCatatan,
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
                'rekap_siswa' => $rekapSesi,
                'jumlah_ttd' => $jumlahTtd,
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
        ])->setPaper('a4', 'landscape')->output();
    }

    public function namaBerkas(SchoolEvent $event, ?int $sesiId = null): string
    {
        $kode = preg_replace('/[^A-Za-z0-9\-_]+/', '-', strtolower($event->code)) ?: (string) $event->id;

        if ($sesiId !== null) {
            return "daftar-hadir-pengawas-{$kode}-sesi-{$sesiId}.pdf";
        }

        return "daftar-hadir-pengawas-{$kode}.pdf";
    }

    private function adalahRuangKhusus(?Room $room): bool
    {
        if ($room === null) {
            return false;
        }

        if ((bool) $room->khusus_perangkat) {
            return true;
        }

        $teks = trim(($room->code ?? '').' '.($room->name ?? ''));

        return preg_match('/\b(media\s*center|lab(?:oratorium)?)\b/i', $teks) === 1;
    }

    private function ttdDataUri(?SessionReportSignature $ttd): ?string
    {
        if ($ttd === null || empty($ttd->path)) {
            return null;
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($ttd->path)) {
            return null;
        }

        $isi = $disk->get($ttd->path);

        if ($isi === null || $isi === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($isi);
    }
}
