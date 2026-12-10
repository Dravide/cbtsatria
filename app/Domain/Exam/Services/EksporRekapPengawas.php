<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Ekspor rekap jumlah pengawasan per pengawas (tidak termasuk panitia) ke XLSX.
 */
class EksporRekapPengawas
{
    /**
     * Susun data rekap jumlah pengawasan per pengawas dan rincian penugasannya.
     *
     * @return array{
     *   rekap: array<int, array{
     *     user_id: int,
     *     nama: string,
     *     username: string,
     *     peran: string,
     *     jumlah: int,
     *     maks: int,
     *     tugas: array<int, array{
     *       hari_tanggal: string,
     *       tanggal: string,
     *       waktu: string,
     *       sesi: string,
     *       mapel: string,
     *       ruang_kode: string,
     *       ruang_nama: string,
     *     }>,
     *   }>,
     *   rincian: array<int, array{
     *     nama: string,
     *     username: string,
     *     hari_tanggal: string,
     *     waktu: string,
     *     sesi: string,
     *     mapel: string,
     *     ruang_kode: string,
     *     ruang_nama: string,
     *   }>,
     *   ringkasan: array{total_pengawas: int, total_pengawasan: int},
     * }
     */
    public function susunData(SchoolEvent $event, PengawasService $penugasan): array
    {
        $event->loadMissing(['school', 'academicYear', 'semester']);

        $idPanitia = $event->committee()
            ->where('status', 'aktif')
            ->whereRaw('LOWER(position) NOT LIKE ?', ['%pengawas%'])
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $petaPanitia = array_flip($idPanitia);

        $aturan = $penugasan->aturan($event);
        $kuotaPerOrang = $penugasan->kuotaPerOrang($event);

        $sesi = ExamSession::query()
            ->whereIn('exam_id', $event->exams()->pluck('id'))
            ->with(['exam:id,code,title,subject_id', 'exam.subject:id,name'])
            ->orderBy('access_opens_at')
            ->orderBy('session_number')
            ->orderBy('id')
            ->get();

        $ruangan = $sesi->isEmpty()
            ? collect()
            : ExamSessionRoom::query()
                ->whereIn('exam_session_id', $sesi->pluck('id'))
                ->with([
                    'eventRoom.room:id,code,name',
                    'session:id,exam_id,session_number,access_opens_at,hard_end_at',
                    'session.exam:id,code,title,subject_id',
                    'session.exam.subject:id,name',
                    'supervisors.supervisor:id,name,username,role',
                ])
                ->orderBy('exam_session_id')
                ->orderBy('id')
                ->get();

        $rekap = [];

        foreach ($penugasan->calonPengawas($event) as $u) {
            if (isset($petaPanitia[$u->id])) {
                continue;
            }

            $rekap[$u->id] = [
                'user_id' => $u->id,
                'nama' => $u->name,
                'username' => $u->username ?? '-',
                'peran' => $u->role->label(),
                'jumlah' => 0,
                'maks' => $kuotaPerOrang[$u->id] ?? $aturan['maks_per_event'],
                'tugas' => [],
            ];
        }

        foreach ($sesi as $s) {
            $ruangSesi = $ruangan->where('exam_session_id', $s->id);
            if ($ruangSesi->isEmpty()) {
                continue;
            }

            $hariTanggal = $s->access_opens_at?->locale('id')->translatedFormat('l, d M Y') ?? '—';
            $tanggal = $s->access_opens_at?->format('d M') ?? '—';
            $waktu = $s->access_opens_at
                ? $s->access_opens_at->format('H:i').'–'.($s->hard_end_at?->format('H:i') ?? '?')
                : '—';
            $labelSesi = $s->label();
            $mapel = $s->exam?->subject?->name ?? $s->exam?->title ?? 'Ujian';

            foreach ($ruangSesi as $r) {
                $kodeRuang = $r->eventRoom?->room?->code ?? '—';
                $namaRuang = $r->eventRoom?->room?->name ?? '—';

                foreach ($r->supervisors as $t) {
                    if ($t->status !== 'aktif' || $t->supervisor === null) {
                        continue;
                    }

                    $sid = (int) $t->supervisor_id;
                    if (isset($petaPanitia[$sid])) {
                        continue;
                    }

                    if (! isset($rekap[$sid])) {
                        $rekap[$sid] = [
                            'user_id' => $sid,
                            'nama' => $t->supervisor->name,
                            'username' => $t->supervisor->username ?? '-',
                            'peran' => $t->supervisor->role->label(),
                            'jumlah' => 0,
                            'maks' => $kuotaPerOrang[$sid] ?? $aturan['maks_per_event'],
                            'tugas' => [],
                        ];
                    }

                    $rekap[$sid]['jumlah']++;
                    $rekap[$sid]['tugas'][] = [
                        'hari_tanggal' => $hariTanggal,
                        'tanggal' => $tanggal,
                        'waktu' => $waktu,
                        'sesi' => $labelSesi,
                        'mapel' => $mapel,
                        'ruang_kode' => $kodeRuang,
                        'ruang_nama' => $namaRuang,
                    ];
                }
            }
        }

        usort($rekap, fn (array $a, array $b): int => strcasecmp($a['nama'], $b['nama']));
        $rekap = array_values($rekap);

        $rincian = [];
        $totalPengawasan = 0;

        foreach ($rekap as $item) {
            $totalPengawasan += $item['jumlah'];

            foreach ($item['tugas'] as $tugas) {
                $rincian[] = [
                    'nama' => $item['nama'],
                    'username' => $item['username'],
                    'hari_tanggal' => $tugas['hari_tanggal'],
                    'waktu' => $tugas['waktu'],
                    'sesi' => $tugas['sesi'],
                    'mapel' => $tugas['mapel'],
                    'ruang_kode' => $tugas['ruang_kode'],
                    'ruang_nama' => $tugas['ruang_nama'],
                ];
            }
        }

        return [
            'rekap' => $rekap,
            'rincian' => $rincian,
            'ringkasan' => [
                'total_pengawas' => count($rekap),
                'total_pengawasan' => $totalPengawasan,
            ],
        ];
    }

    /**
     * Bangun berkas XLSX rekap pengawasan dan kembalikan isinya sebagai string biner.
     */
    public function buat(SchoolEvent $event, PengawasService $penugasan): string
    {
        $data = $this->susunData($event, $penugasan);
        $buku = new Spreadsheet;

        // Sheet 1: Rekap Pengawasan
        $sheet = $buku->getActiveSheet();
        $sheet->setTitle('Rekap Pengawasan');

        $metaBagian = array_filter([
            $event->school?->name,
            'Kode: '.$event->code,
            $event->academicYear?->name ? 'TA: '.$event->academicYear->name : null,
            $event->semester?->name ? 'Semester: '.$event->semester->name : null,
            'Tidak termasuk panitia',
        ]);

        $sheet->setCellValue('A1', 'REKAP JUMLAH PENGAWASAN PER PENGAWAS — '.$event->name);
        $sheet->setCellValue('A2', implode(' · ', $metaBagian));
        $sheet->setCellValue(
            'A3',
            sprintf(
                'Total Pengawas: %d orang · Total Pengawasan: %d sesi-ruang · Dicetak: %s',
                $data['ringkasan']['total_pengawas'],
                $data['ringkasan']['total_pengawasan'],
                now()->format('d/m/Y H:i'),
            ),
        );

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A2:A3')->getFont()->setSize(10);

        $headers = [
            'No',
            'Nama Pengawas',
            'Username',
            'Peran',
            'Jumlah Pengawasan',
            'Kuota Maks',
            'Rincian Penugasan',
        ];

        $barisHeader = 5;
        foreach ($headers as $idx => $judulKolom) {
            $kol = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue($kol.$barisHeader, $judulKolom);
        }

        $lastKol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A{$barisHeader}:{$lastKol}{$barisHeader}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E4FA3']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $barisMulaiData = 6;
        $barisSekarang = $barisMulaiData;

        if ($data['rekap'] === []) {
            $sheet->mergeCells("A{$barisSekarang}:{$lastKol}{$barisSekarang}");
            $sheet->setCellValue("A{$barisSekarang}", 'Belum ada data pengawas pada event ini.');
            $sheet->getStyle("A{$barisSekarang}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $lastBaris = $barisSekarang;
        } else {
            foreach ($data['rekap'] as $idx => $item) {
                $rincianTeks = $item['tugas'] === []
                    ? '-'
                    : implode(', ', array_map(
                        fn (array $t): string => "{$t['sesi']} ({$t['tanggal']} {$t['waktu']} · {$t['ruang_kode']})",
                        $item['tugas'],
                    ));

                $sheet->setCellValue('A'.$barisSekarang, $idx + 1);
                $sheet->setCellValue('B'.$barisSekarang, $item['nama']);
                $sheet->setCellValue('C'.$barisSekarang, $item['username']);
                $sheet->setCellValue('D'.$barisSekarang, $item['peran']);
                $sheet->setCellValue('E'.$barisSekarang, $item['jumlah']);
                $sheet->setCellValue('F'.$barisSekarang, $item['maks'] > 0 ? $item['maks'] : 'Tanpa batas');
                $sheet->setCellValue('G'.$barisSekarang, $rincianTeks);

                $sheet->getStyle("A{$barisSekarang}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("E{$barisSekarang}:F{$barisSekarang}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                $barisSekarang++;
            }

            $lastDataRow = $barisSekarang - 1;
            $totalRow = $barisSekarang;

            $sheet->mergeCells("A{$totalRow}:D{$totalRow}");
            $sheet->setCellValue("A{$totalRow}", 'TOTAL');
            $sheet->setCellValue("E{$totalRow}", "=SUM(E{$barisMulaiData}:E{$lastDataRow})");

            $sheet->getStyle("A{$totalRow}:{$lastKol}{$totalRow}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            ]);
            $sheet->getStyle("A{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("E{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $lastBaris = $totalRow;
        }

        $sheet->getStyle("A{$barisHeader}:{$lastKol}{$lastBaris}")->applyFromArray([
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
        ]);
        $sheet->getStyle("A{$barisHeader}:{$lastKol}{$barisHeader}")
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        foreach (['A' => 6, 'B' => 30, 'C' => 18, 'D' => 14, 'E' => 18, 'F' => 14, 'G' => 54] as $kol => $lebar) {
            $sheet->getColumnDimension($kol)->setWidth($lebar);
        }

        // Sheet 2: Rincian Penugasan
        $sheetRincian = $buku->createSheet();
        $sheetRincian->setTitle('Rincian Penugasan');
        $sheetRincian->setCellValue('A1', 'RINCIAN PENUGASAN PENGAWAS (TIDAK TERMASUK PANITIA) — '.$event->name);
        $sheetRincian->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $rincianHeaders = ['No', 'Nama Pengawas', 'Username', 'Hari & Tanggal', 'Waktu', 'Sesi', 'Mata Pelajaran', 'Ruang'];
        $rincianHeaderRow = 3;
        foreach ($rincianHeaders as $idx => $judulKolom) {
            $kol = Coordinate::stringFromColumnIndex($idx + 1);
            $sheetRincian->setCellValue($kol.$rincianHeaderRow, $judulKolom);
        }

        $lastRincianKol = Coordinate::stringFromColumnIndex(count($rincianHeaders));
        $sheetRincian->getStyle("A{$rincianHeaderRow}:{$lastRincianKol}{$rincianHeaderRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E4FA3']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $r = 4;
        if ($data['rincian'] === []) {
            $sheetRincian->mergeCells("A{$r}:{$lastRincianKol}{$r}");
            $sheetRincian->setCellValue("A{$r}", 'Belum ada penugasan pengawas pada event ini.');
            $sheetRincian->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $lastRincianBaris = $r;
        } else {
            foreach ($data['rincian'] as $idx => $baris) {
                $ruangLabel = $baris['ruang_nama'] !== '—' && $baris['ruang_nama'] !== $baris['ruang_kode']
                    ? "{$baris['ruang_kode']} · {$baris['ruang_nama']}"
                    : $baris['ruang_kode'];

                $sheetRincian->setCellValue('A'.$r, $idx + 1);
                $sheetRincian->setCellValue('B'.$r, $baris['nama']);
                $sheetRincian->setCellValue('C'.$r, $baris['username']);
                $sheetRincian->setCellValue('D'.$r, $baris['hari_tanggal']);
                $sheetRincian->setCellValue('E'.$r, $baris['waktu']);
                $sheetRincian->setCellValue('F'.$r, $baris['sesi']);
                $sheetRincian->setCellValue('G'.$r, $baris['mapel']);
                $sheetRincian->setCellValue('H'.$r, $ruangLabel);

                $sheetRincian->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheetRincian->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                $r++;
            }
            $lastRincianBaris = $r - 1;
        }

        $sheetRincian->getStyle("A{$rincianHeaderRow}:{$lastRincianKol}{$lastRincianBaris}")->applyFromArray([
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
        ]);
        $sheetRincian->getStyle("A{$rincianHeaderRow}:{$lastRincianKol}{$rincianHeaderRow}")
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        foreach (['A' => 6, 'B' => 30, 'C' => 18, 'D' => 22, 'E' => 14, 'F' => 16, 'G' => 28, 'H' => 24] as $kol => $lebar) {
            $sheetRincian->getColumnDimension($kol)->setWidth($lebar);
        }

        $buku->setActiveSheetIndex(0);

        $sementara = tempnam(sys_get_temp_dir(), 'rekap_pengawas_').'.xlsx';
        (new Xlsx($buku))->save($sementara);

        $isi = (string) file_get_contents($sementara);

        @unlink($sementara);

        return $isi;
    }

    public function namaBerkas(SchoolEvent $event): string
    {
        $kode = preg_replace('/[^A-Za-z0-9\-_]+/', '-', strtolower($event->code)) ?: (string) $event->id;

        return "rekap-pengawasan-{$kode}.xlsx";
    }
}
