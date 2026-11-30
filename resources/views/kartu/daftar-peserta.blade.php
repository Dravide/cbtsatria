{{--
    Daftar nama peserta per ruang - tanpa kolom tanda tangan maupun blok pengesahan.
    Menyelaraskan sistem desain konsol Admin (warna tema, Bricolage Grotesque & IBM Plex Mono).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Daftar nama peserta</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 7mm 9mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            color: #161b24;
            font-size: 10.5px;
        }

        .halaman { page-break-after: always; }
        .halaman.terakhir { page-break-after: auto; }

        .pdf-kop-bar { padding: 2mm 4mm; margin-bottom: 2mm; }
        .pdf-kop-logo-img { max-height: 8.5mm; max-width: 14mm; }
        .pdf-kop-sekolah { font-size: 10.5px; }
        .pdf-kop-sub { font-size: 7.2px; margin-top: 0.3mm; }
        .pdf-meta-bar { padding: 1.8mm 3mm; margin-bottom: 2mm; }

        .logo { max-height: 9mm; max-width: 20mm; display: block; }

        .judul { font-size: 13.5px; font-weight: bold; color: #161b24; margin: 0 0 0.4mm; }
        .anak { font-size: 9px; color: #4a5565; margin: 0; }

        table.daftar {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
        }

        table.daftar th {
            background: #edf1f7;
            border: 1px solid #d3d9e2;
            padding: 1.3mm 2mm;
            font-size: 8.5px;
            font-weight: bold;
            color: #4a5565;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        table.daftar td {
            border: 1px solid #e6eaf0;
            padding: 0.75mm 2mm;
            font-size: 10.5px;
            line-height: 1.15;
            color: #161b24;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        table.daftar.longgar td {
            padding: 1.1mm 2mm;
            font-size: 11.5px;
        }

        table.daftar.padat td {
            padding: 0.5mm 1.8mm;
            font-size: 9.5px;
        }

        .c { text-align: center; }
        .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        .kaki {
            margin-top: 2mm;
            padding-top: 1.5mm;
            border-top: 1px solid #e6eaf0;
            font-size: 8.5px;
            color: #77808f;
        }

        .kaki-table {
            width: 100%;
            border-collapse: collapse;
        }
    </style>
</head>
<body>
    @foreach ($halaman as $i => $h)
        @php
            $terakhir = $i === count($halaman) - 1;
            $peserta = array_values(array_filter(
                $h['baris'],
                static fn (array $b): bool => trim((string) ($b['nama'] ?? '')) !== '',
            ));
        @endphp
        <div class="halaman {{ $terakhir ? 'terakhir' : '' }}">
            @include('partials.pdf-kop', [
                'lencana' => 'Daftar Peserta',
                'sub' => $h['ujian'] ?? 'Ujian',
            ])

            <div class="pdf-meta-bar">
                <div class="judul">{{ $h['nama'] ? $h['kode'].' · '.$h['nama'] : 'Ruang '.$h['kode'] }}</div>
                <div class="anak">
                    {{ $h['ujian'] ?? 'Ujian' }}
                    @if ($h['sesi']) · {{ $h['sesi'] }} @endif
                    @if ($h['jam']) · {{ $h['jam'] }} @endif
                    · {{ count($peserta) }} peserta
                </div>
            </div>

            @php
                $jumlah = count($peserta);
                $kelasTabel = $jumlah <= 32 ? 'longgar' : ($jumlah > 40 ? 'padat' : '');
            @endphp
            <table class="daftar {{ $kelasTabel }}">
                <thead>
                    <tr>
                        <th class="c" style="width:14mm">Kursi</th>
                        <th>Nama peserta</th>
                        <th style="width:26mm">NIS</th>
                        <th style="width:24mm">Kelas</th>
                        <th class="c" style="width:16mm">Meja</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($peserta as $b)
                        <tr>
                            <td class="c mono">{{ str_pad($b['kursi'], 2, '0', STR_PAD_LEFT) }}</td>
                            <td>{{ $b['nama'] }}</td>
                            <td class="mono">{{ $b['nis'] ?? '-' }}</td>
                            <td>{{ $b['kelas'] ?? '-' }}</td>
                            <td class="c mono">M-{{ $b['meja'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="c" style="padding: 5mm; color: #77808f;">
                                Belum ada peserta yang ditempatkan di ruang ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>

            <div class="kaki">
                <table class="kaki-table">
                    <tr>
                        <td>Total peserta: <strong style="color: #161b24;">{{ count($peserta) }}</strong></td>
                        <td style="text-align: right;" class="mono">{{ now()->format('d/m/Y') }}</td>
                    </tr>
                </table>
            </div>
        </div>
    @endforeach
</body>
</html>
