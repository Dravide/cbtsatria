{{--
    Berkas PDF ekspor laporan.
    Menyelaraskan sistem desain konsol Admin (warna tema, Bricolage Grotesque & IBM Plex Mono).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $judul }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 14mm 12mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 9.5px;
            color: #000000;
        }

        table.data {
            width: 100%;
            border-collapse: collapse;
        }

        table.data th {
            background: #e2e8f0;
            border: 1px solid #475569;
            padding: 2mm 2mm;
            text-align: left;
            font-size: 8px;
            font-weight: bold;
            color: #0f172a;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        table.data td {
            border: 1px solid #64748b;
            padding: 1.6mm 2mm;
            text-align: left;
            color: #000000;
        }

        .angka { text-align: right; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        .catatan {
            margin-top: 3.5mm;
            padding: 2mm 3mm;
            background: #f1f5f9;
            border: 1px solid #475569;
            border-radius: 1.5mm;
            font-size: 8.5px;
            color: #1e293b;
        }
    </style>
</head>
<body>
    @include('partials.pdf-kop', [
        'lencana' => 'Laporan Hasil',
        'sub' => $judul,
        'kananSub' => 'Dibuat ' . $dibuat . ' · ' . $total . ' baris',
    ])

    <table class="data">
        <thead>
            <tr>
                @foreach ($kolom as $label)
                    <th>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($baris as $satu)
                <tr>
                    @foreach ($satu as $sel)
                        <td>{{ $sel ?? '-' }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($kolom) }}" style="text-align: center; padding: 5mm; color: #77808f;">
                        Tidak ada baris untuk penyaring ini.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if ($total > count($baris))
        <div class="catatan">
            Menampilkan {{ count($baris) }} dari {{ $total }} baris. Untuk daftar
            lengkap, unduh berkas XLSX dari laman Laporan &amp; ekspor.
        </div>
    @endif
</body>
</html>
