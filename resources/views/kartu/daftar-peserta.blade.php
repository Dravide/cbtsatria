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

        @page { margin: 6mm 9mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            color: #000000;
            font-size: 10px;
        }

        .halaman { page-break-after: always; }
        .halaman.terakhir { page-break-after: auto; }

        .pdf-kop-bar { padding: 1.6mm 3.5mm; margin-bottom: 1.5mm; }
        .pdf-kop-logo-img { max-height: 7.5mm; max-width: 13mm; }
        .pdf-kop-sekolah { font-size: 10px; line-height: 1.15; }
        .pdf-kop-sub { font-size: 6.8px; margin-top: 0.2mm; line-height: 1.15; }
        .pdf-meta-bar { padding: 1.4mm 3mm; margin-bottom: 1.5mm; }

        .logo { max-height: 8mm; max-width: 18mm; display: block; }

        .judul { font-size: 13px; font-weight: bold; color: #000000; margin: 0 0 0.3mm; }
        .anak { font-size: 9px; color: #1e293b; margin: 0; }

        table.daftar {
            width: 100%;
            border-collapse: collapse;
        }

        table.daftar th {
            background: #e2e8f0;
            border: 1px solid #475569;
            padding: 1mm 1.5mm;
            font-size: 8.5px;
            font-weight: bold;
            color: #0f172a;
            text-align: left;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        table.daftar td {
            border: 1px solid #64748b;
            padding: 0.55mm 1.5mm;
            font-size: 10px;
            line-height: 1.1;
            color: #000000;
            vertical-align: middle;
        }

        table.daftar.longgar td {
            padding: 0.85mm 1.5mm;
            font-size: 11px;
            line-height: 1.15;
        }

        table.daftar.padat td {
            padding: 0.4mm 1.4mm;
            font-size: 9px;
            line-height: 1.08;
        }

        .c { text-align: center; }
        .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        .kaki {
            margin-top: 1.5mm;
            padding-top: 1mm;
            border-top: 1px solid #475569;
            font-size: 8.5px;
            color: #1e293b;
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
                        <th class="c" style="width:11mm">Kursi</th>
                        <th>Nama peserta</th>
                        <th style="width:23mm">NIS</th>
                        <th style="width:20mm">Kelas</th>
                        <th class="c" style="width:12mm">Meja</th>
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
