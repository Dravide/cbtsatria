<?php

namespace App\Domain\Question\Services;

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionBlueprint;
use App\Domain\Question\Models\QuestionBlueprintItem;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Models\School;
use App\Support\Cetak\KopSekolah;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfWrapper;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Merakit data kisi-kisi paket soal untuk halaman UI, ekspor PDF (A4 Landscape),
 * dan ekspor Excel (.xlsx) dari satu sumber kebenaran.
 */
class EksporKisiKisi
{
    /**
     * @return array{
     *     paket: array<string, mixed>,
     *     blueprint: array<string, mixed>,
     *     rows: array<int, array<string, mixed>>,
     *     rekap_level: array<string, array{jumlah: int, bobot: float, nomor: array<int, int>}>,
     *     rekap_jenis: array<string, int>,
     *     sync: array{tersedia: bool, sinkron: bool, butir_baru: int, total_butir: int},
     *     kop: array<string, mixed>
     * }
     */
    public function susunData(QuestionPackage $paket, School $school): array
    {
        $paket->loadMissing([
            'subject:id,name,code',
            'penulis:id,name',
            'butir.question.options',
        ]);

        $blueprint = QuestionBlueprint::query()
            ->where('question_package_id', $paket->id)
            ->first();

        $blueprintItems = $blueprint !== null
            ? $blueprint->items()->get()->keyBy('question_id')
            : collect();

        $tahunAktif = AcademicYear::query()->where('is_active', true)->value('name');
        $sortedButir = $paket->butir->sortBy('position')->values();

        $rekapLevel = [
            'L1' => ['jumlah' => 0, 'bobot' => 0.0, 'nomor' => []],
            'L2' => ['jumlah' => 0, 'bobot' => 0.0, 'nomor' => []],
            'L3' => ['jumlah' => 0, 'bobot' => 0.0, 'nomor' => []],
        ];
        $rekapJenis = [];
        $rows = [];
        $butirBaruCount = 0;

        foreach ($sortedButir as $idx => $pkgItem) {
            $soal = $pkgItem->question;
            $nomor = $idx + 1;
            $bobot = $pkgItem->bobotBerlaku();
            $labelJenis = $soal?->question_type?->label() ?? 'Soal';
            $rekapJenis[$labelJenis] = ($rekapJenis[$labelJenis] ?? 0) + 1;

            /** @var QuestionBlueprintItem|null $bpItem */
            $bpItem = $blueprintItems->get($pkgItem->question_id);
            $sidikSaatIni = $soal !== null ? QuestionBlueprintItem::fingerprintSoal($soal) : null;
            $butirStale = $bpItem === null || ($sidikSaatIni !== null && $bpItem->source_fingerprint !== $sidikSaatIni);

            if ($bpItem === null || $butirStale) {
                $butirBaruCount++;
            }

            $level = $bpItem?->level_kognitif ?: match ($soal?->difficulty) {
                'mudah' => 'L1',
                'sulit' => 'L3',
                default => 'L2',
            };
            if (! isset($rekapLevel[$level])) {
                $level = 'L2';
            }

            $rekapLevel[$level]['jumlah']++;
            $rekapLevel[$level]['bobot'] += $bobot;
            $rekapLevel[$level]['nomor'][] = $nomor;

            $rows[] = [
                'nomor' => $nomor,
                'question_id' => (int) $pkgItem->question_id,
                'kode_soal' => (string) ($soal?->code ?? '-'),
                'jenis' => $labelJenis,
                'bobot' => $bobot,
                'tingkat_kesulitan' => (string) ($soal?->difficulty ?? 'sedang'),
                'cuplikan' => $soal !== null ? $this->cuplikanSoal($soal) : '',
                'cp_kd' => $bpItem?->cp_kd ?? '',
                'materi_pokok' => $bpItem?->materi_pokok ?? '',
                'indikator_soal' => $bpItem?->indikator_soal ?? '',
                'level_kognitif' => $level,
                'dimensi_kognitif' => $bpItem?->dimensi_kognitif ?? match ($level) {
                    'L1' => 'C2',
                    'L3' => 'C4',
                    default => 'C3',
                },
                'kunci_singkat' => $bpItem?->kunci_singkat ?? $this->formatKunciSingkat($soal),
                'edited_manually' => (bool) ($bpItem?->edited_manually ?? false),
                'verified' => (bool) ($bpItem?->verified ?? false),
                'belum_digenerate' => $bpItem === null,
                'perlu_sinkron' => $bpItem !== null && $butirStale,
            ];
        }

        $totalBobot = (float) $sortedButir->sum(fn (QuestionPackageItem $i) => $i->bobotBerlaku());
        $hashSekarang = QuestionBlueprint::hitungHashPaket($paket);
        $sudahAda = $blueprint !== null && $blueprint->generated_at !== null;
        $sinkron = $sudahAda && $blueprint->package_hash === $hashSekarang && $butirBaruCount === 0;

        return [
            'paket' => [
                'id' => (int) $paket->id,
                'kode' => (string) ($paket->code ?? ''),
                'nama' => (string) $paket->name,
                'mapel' => (string) ($paket->subject?->name ?? 'Mata Pelajaran'),
                'tingkat' => (string) ($paket->grade_level ?? '-'),
                'penulis' => (string) ($paket->penulis?->name ?? '-'),
                'status' => $paket->status->value,
                'jumlah_butir' => $sortedButir->count(),
                'total_bobot' => round($totalBobot, 2),
            ],
            'blueprint' => [
                'id' => $blueprint?->id,
                'kurikulum' => $blueprint?->kurikulum ?? 'merdeka',
                'kurikulum_label' => QuestionBlueprint::KURIKULUM[$blueprint?->kurikulum ?? 'merdeka'] ?? 'Kurikulum Merdeka',
                'gaya_indikator' => $blueprint?->gaya_indikator ?? 'abcd',
                'judul_asesmen' => $blueprint?->judul_asesmen ?: strtoupper($paket->name),
                'tahun_pelajaran' => $blueprint?->tahun_pelajaran ?: (string) ($tahunAktif ?? now()->format('Y').'/'.now()->addYear()->format('Y')),
                'alokasi_waktu' => $blueprint?->alokasi_waktu ?: '90 Menit',
                'nama_penyusun' => $blueprint?->nama_penyusun ?: (string) ($paket->penulis?->name ?? ''),
                'nip_penyusun' => $blueprint?->nip_penyusun ?: '',
                'nama_pengetahui' => $blueprint?->nama_pengetahui ?: '',
                'nip_pengetahui' => $blueprint?->nip_pengetahui ?: '',
                'jabatan_pengetahui' => $blueprint?->jabatan_pengetahui ?: 'Kepala Sekolah',
                'arahan_cp' => $blueprint?->arahan_cp ?: '',
                'sertakan_kunci' => (bool) ($blueprint?->sertakan_kunci ?? false),
                'model_ai' => $blueprint?->model_ai,
                'generated_at' => $blueprint?->generated_at?->format('d/m/Y H:i'),
            ],
            'rows' => $rows,
            'rekap_level' => $rekapLevel,
            'rekap_jenis' => $rekapJenis,
            'sync' => [
                'tersedia' => $sudahAda,
                'sinkron' => $sinkron,
                'butir_baru' => $butirBaruCount,
                'total_butir' => $sortedButir->count(),
            ],
            'kop' => KopSekolah::dari($school),
        ];
    }

    public function buatPdf(QuestionPackage $paket, School $school): DomPdfWrapper
    {
        $data = $this->susunData($paket, $school);

        return Pdf::loadView('paket.kisi-kisi', [
            'sekolah' => $data['kop'],
            'paket' => $data['paket'],
            'blueprint' => $data['blueprint'],
            'rows' => $data['rows'],
            'rekapLevel' => $data['rekap_level'],
            'rekapJenis' => $data['rekap_jenis'],
            'totalSoal' => count($data['rows']),
        ])->setPaper('a4', 'landscape');
    }

    public function buatExcelTempPath(QuestionPackage $paket, School $school): string
    {
        $data = $this->susunData($paket, $school);
        $buku = new Spreadsheet;

        // Sheet 1: Kisi-kisi Soal
        $sheet = $buku->getActiveSheet();
        $sheet->setTitle('Kisi-kisi Soal');

        $sheet->setCellValue('A1', 'KISI-KISI PENULISAN SOAL — '.($data['blueprint']['judul_asesmen'] ?: $data['paket']['nama']));
        $sheet->setCellValue('A2', ($data['kop']['nama'] ?? '').' · Mapel: '.$data['paket']['mapel'].' · Kelas/Tingkat: '.$data['paket']['tingkat'].' · Kurikulum: '.$data['blueprint']['kurikulum_label']);
        $sheet->setCellValue('A3', 'Tahun Pelajaran: '.$data['blueprint']['tahun_pelajaran'].' · Penyusun: '.$data['blueprint']['nama_penyusun'].' · Total Butir: '.$data['paket']['jumlah_butir'].' (Bobot '.$data['paket']['total_bobot'].')');

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A2:A3')->getFont()->setSize(10);

        $headers = ['No', 'Kode Soal', 'CP / KD', 'Materi Pokok', 'Indikator Soal', 'Level Kognitif', 'Dimensi', 'Bentuk Soal', 'Bobot'];
        if ($data['blueprint']['sertakan_kunci']) {
            $headers[] = 'Kunci Singkat';
        }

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

        $barisSekarang = 6;
        foreach ($data['rows'] as $row) {
            $nilai = [
                $row['nomor'],
                $row['kode_soal'],
                $row['cp_kd'],
                $row['materi_pokok'],
                $row['indikator_soal'],
                $row['level_kognitif'],
                $row['dimensi_kognitif'],
                $row['jenis'],
                $row['bobot'],
            ];
            if ($data['blueprint']['sertakan_kunci']) {
                $nilai[] = $row['kunci_singkat'];
            }

            foreach ($nilai as $idx => $val) {
                $kol = Coordinate::stringFromColumnIndex($idx + 1);
                $sheet->setCellValue($kol.$barisSekarang, $val);
            }
            $barisSekarang++;
        }

        $lastBaris = max($barisHeader, $barisSekarang - 1);
        $sheet->getStyle("A{$barisHeader}:{$lastKol}{$lastBaris}")->applyFromArray([
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
        ]);

        $lebar = ['A' => 6, 'B' => 14, 'C' => 30, 'D' => 24, 'E' => 46, 'F' => 13, 'G' => 10, 'H' => 18, 'I' => 10, 'J' => 20];
        foreach ($lebar as $kol => $w) {
            if (Coordinate::columnIndexFromString($kol) <= count($headers)) {
                $sheet->getColumnDimension($kol)->setWidth($w);
            }
        }

        // Sheet 2: Rekap Kognitif & Bobot
        $rekap = $buku->createSheet();
        $rekap->setTitle('Rekap Kognitif & Bobot');
        $rekap->setCellValue('A1', 'REKAP SEBARAN LEVEL KOGNITIF');
        $rekap->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $rekap->setCellValue('A3', 'Level');
        $rekap->setCellValue('B3', 'Jumlah Soal');
        $rekap->setCellValue('C3', 'Total Bobot');
        $rekap->setCellValue('D3', 'Nomor Soal');
        $rekap->getStyle('A3:D3')->getFont()->setBold(true);

        $r = 4;
        foreach (['L1' => 'L1 (Pemahaman / C1-C2)', 'L2' => 'L2 (Aplikasi / C3)', 'L3' => 'L3 (Penalaran / C4-C6)'] as $kode => $label) {
            $info = $data['rekap_level'][$kode];
            $rekap->setCellValue("A{$r}", $label);
            $rekap->setCellValue("B{$r}", $info['jumlah']);
            $rekap->setCellValue("C{$r}", round($info['bobot'], 2));
            $rekap->setCellValue("D{$r}", implode(', ', $info['nomor']));
            $r++;
        }

        $r += 2;
        $rekap->setCellValue("A{$r}", 'Bentuk Soal');
        $rekap->setCellValue("B{$r}", 'Jumlah');
        $rekap->getStyle("A{$r}:B{$r}")->getFont()->setBold(true);
        $r++;
        foreach ($data['rekap_jenis'] as $jenis => $jumlah) {
            $rekap->setCellValue("A{$r}", $jenis);
            $rekap->setCellValue("B{$r}", $jumlah);
            $r++;
        }

        foreach (['A' => 28, 'B' => 15, 'C' => 15, 'D' => 45] as $kol => $w) {
            $rekap->getColumnDimension($kol)->setWidth($w);
        }

        $sementara = tempnam(sys_get_temp_dir(), 'kisi_kisi_').'.xlsx';
        (new Xlsx($buku))->save($sementara);

        return $sementara;
    }

    private function cuplikanSoal(Question $soal): string
    {
        $json = $soal->prompt_json ?? [];
        $teks = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($json['teks'] ?? $json['text'] ?? $json['html'] ?? ''))));

        return mb_substr($teks, 0, 140, 'UTF-8');
    }

    private function formatKunciSingkat(?Question $soal): string
    {
        if ($soal === null) {
            return '';
        }

        $kunci = $soal->answer_key_json ?? [];

        if (isset($kunci['kunci']) && is_string($kunci['kunci'])) {
            return mb_substr($kunci['kunci'], 0, 80, 'UTF-8');
        }

        if (isset($kunci['kunci']) && is_array($kunci['kunci'])) {
            return mb_substr(implode(', ', array_map('strval', $kunci['kunci'])), 0, 80, 'UTF-8');
        }

        $benar = $soal->options->where('is_correct', true)->pluck('option_key')->all();

        return $benar !== [] ? implode(', ', $benar) : 'Sesuai rubrik';
    }
}
