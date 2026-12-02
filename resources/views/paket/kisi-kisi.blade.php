<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kisi-kisi Soal · {{ $paket['nama'] }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 12mm 13mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 8.8px;
            color: #161b24;
            line-height: 1.38;
        }

        .judul-dokumen {
            text-align: center;
            margin: 2.5mm 0 3mm;
        }

        .judul-dokumen h1 {
            margin: 0;
            font-size: 12px;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: #161b24;
        }

        .judul-dokumen p {
            margin: 1mm 0 0;
            font-size: 8.5px;
            color: #4a5565;
        }

        table.identitas {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 3mm;
            font-size: 8.5px;
        }

        table.identitas td {
            padding: 0.7mm 1.5mm;
            vertical-align: top;
        }

        table.identitas .lbl {
            width: 30mm;
            color: #4a5565;
        }

        table.identitas .sep {
            width: 3mm;
        }

        table.kisi {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.2px;
        }

        table.kisi th,
        table.kisi td {
            border: 1px solid #4a5565;
            padding: 1.5mm 1.8mm;
            vertical-align: top;
        }

        table.kisi thead th {
            background: #eef2f7;
            color: #161b24;
            text-align: center;
            font-weight: bold;
            font-size: 8px;
        }

        table.kisi tbody tr {
            page-break-inside: avoid;
        }

        .tengah { text-align: center; }
        .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        .rekap-bar {
            margin-top: 2.5mm;
            padding: 1.8mm 2.5mm;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            font-size: 8px;
        }

        table.ttd {
            width: 100%;
            border-collapse: collapse;
            margin-top: 5mm;
            page-break-inside: avoid;
            font-size: 8.6px;
        }

        table.ttd td {
            width: 50%;
            vertical-align: top;
            padding-left: 10mm;
        }

        .ttd-ruang {
            height: 15mm;
        }
    </style>
</head>
<body>
    @include('partials.pdf-kop', [
        'lencana' => 'Kisi-kisi Soal',
        'sub' => $paket['mapel'] ?? 'Mata Pelajaran',
        'kananSub' => 'Dicetak ' . now()->format('d/m/Y H:i'),
    ])

    <div class="judul-dokumen">
        <h1>KISI-KISI PENULISAN SOAL {{ $blueprint['judul_asesmen'] ?: $paket['nama'] }}</h1>
        <p>Tahun Pelajaran {{ $blueprint['tahun_pelajaran'] }} · Paket Sumber: {{ $paket['nama'] }} ({{ $paket['kode'] ?: '-' }})</p>
    </div>

    <table class="identitas">
        <tr>
            <td class="lbl">Mata Pelajaran</td>
            <td class="sep">:</td>
            <td><strong>{{ $paket['mapel'] }}</strong></td>
            <td class="lbl">Jumlah / Bobot</td>
            <td class="sep">:</td>
            <td>{{ $totalSoal }} Butir (Total Bobot {{ number_format((float) $paket['total_bobot'], 1) }})</td>
        </tr>
        <tr>
            <td class="lbl">Kelas / Tingkat</td>
            <td class="sep">:</td>
            <td>{{ $paket['tingkat'] }}</td>
            <td class="lbl">Alokasi Waktu</td>
            <td class="sep">:</td>
            <td>{{ $blueprint['alokasi_waktu'] }}</td>
        </tr>
        <tr>
            <td class="lbl">Kurikulum Acuan</td>
            <td class="sep">:</td>
            <td>{{ $blueprint['kurikulum_label'] }}</td>
            <td class="lbl">Penyusun</td>
            <td class="sep">:</td>
            <td>{{ $blueprint['nama_penyusun'] ?: $paket['penulis'] }}</td>
        </tr>
    </table>

    <table class="kisi">
        <thead>
            <tr>
                <th style="width: 7mm;">No</th>
                <th style="width: 46mm;">Capaian Pembelajaran (CP) / KD</th>
                <th style="width: 34mm;">Materi Pokok</th>
                <th>Indikator Soal</th>
                <th style="width: 16mm;">Level</th>
                <th style="width: 22mm;">Bentuk Soal</th>
                <th style="width: 11mm;">No. Soal</th>
                <th style="width: 11mm;">Bobot</th>
                @if ($blueprint['sertakan_kunci'])
                    <th style="width: 24mm;">Kunci Singkat</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td class="tengah mono">{{ $loop->iteration }}</td>
                    <td>{{ $r['cp_kd'] ?: '-' }}</td>
                    <td>{{ $r['materi_pokok'] ?: '-' }}</td>
                    <td>{{ $r['indikator_soal'] ?: '-' }}</td>
                    <td class="tengah mono">{{ $r['level_kognitif'] }} ({{ $r['dimensi_kognitif'] }})</td>
                    <td class="tengah">{{ $r['jenis'] }}</td>
                    <td class="tengah mono">{{ $r['nomor'] }}</td>
                    <td class="tengah mono">{{ number_format((float) $r['bobot'], 1) }}</td>
                    @if ($blueprint['sertakan_kunci'])
                        <td class="tengah">{{ $r['kunci_singkat'] ?: '-' }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $blueprint['sertakan_kunci'] ? 9 : 8 }}" class="tengah">
                        Paket soal belum memiliki butir soal.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="rekap-bar">
        <strong>Sebaran Level Kognitif:</strong>
        L1 (Pemahaman/C1-C2) = {{ $rekapLevel['L1']['jumlah'] }} soal ({{ $totalSoal > 0 ? round($rekapLevel['L1']['jumlah'] * 100 / $totalSoal) : 0 }}%) &nbsp;·&nbsp;
        L2 (Aplikasi/C3) = {{ $rekapLevel['L2']['jumlah'] }} soal ({{ $totalSoal > 0 ? round($rekapLevel['L2']['jumlah'] * 100 / $totalSoal) : 0 }}%) &nbsp;·&nbsp;
        L3 (Penalaran/C4-C6) = {{ $rekapLevel['L3']['jumlah'] }} soal ({{ $totalSoal > 0 ? round($rekapLevel['L3']['jumlah'] * 100 / $totalSoal) : 0 }}%)
        &nbsp;|&nbsp;
        <strong>Komposisi Bentuk:</strong>
        @foreach ($rekapJenis as $jenis => $jml)
            {{ $jenis }}: {{ $jml }}@if (! $loop->last), @endif
        @endforeach
    </div>

    <table class="ttd">
        <tr>
            <td>
                <div>Mengetahui,</div>
                <div>{{ $blueprint['jabatan_pengetahui'] ?: 'Kepala Sekolah' }} {{ $sekolah['nama'] ?? '' }}</div>
                <div class="ttd-ruang"></div>
                <div><strong><u>{{ $blueprint['nama_pengetahui'] ?: '........................................' }}</u></strong></div>
                <div>NIP. {{ $blueprint['nip_pengetahui'] ?: '........................................' }}</div>
            </td>
            <td style="padding-left: 38mm;">
                <div>{{ now()->translatedFormat('d F Y') }}</div>
                <div>Guru Mata Pelajaran</div>
                <div class="ttd-ruang"></div>
                <div><strong><u>{{ $blueprint['nama_penyusun'] ?: $paket['penulis'] }}</u></strong></div>
                <div>NIP. {{ $blueprint['nip_penyusun'] ?: '........................................' }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
