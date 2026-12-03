<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Nomor Ruang Ujian (A4 Landscape)</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 10mm 14mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            color: #000000;
        }

        .halaman {
            page-break-after: always;
        }

        .halaman.terakhir {
            page-break-after: auto;
        }

        .plakat {
            border: 1.5px solid #475569;
            border-radius: 3mm;
            overflow: hidden;
            background: #ffffff;
        }

        .isi {
            padding: 11mm 12mm 13mm;
            text-align: center;
        }

        .event-badge {
            display: inline-block;
            padding: 2mm 6mm;
            border-radius: 2mm;
            background: #f1f5f9;
            border: 1px solid #475569;
            font-size: 16px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #000000;
        }

        .ruang-label {
            margin-top: 8mm;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 13.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 3px;
            color: #334155;
        }

        .ruang-kode {
            margin-top: 2mm;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 112px;
            font-weight: bold;
            line-height: 1;
            letter-spacing: 3px;
        }

        .ruang-nama {
            margin-top: 3mm;
            font-size: 24px;
            font-weight: bold;
            color: #000000;
        }

        .ruang-lokasi {
            margin-top: 1.5mm;
            font-size: 13.5px;
            color: #1e293b;
        }

        .catatan-blok {
            margin-top: 10mm;
            padding: 5mm 8mm;
            border-radius: 2.5mm;
            background: #f1f5f9;
            border: 1px solid #475569;
        }

        .catatan-judul {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 2px;
            color: #161b24;
        }

        .catatan-isi {
            margin-top: 2mm;
            font-size: 14px;
            color: #4a5565;
            line-height: 1.45;
        }
    </style>
</head>
<body>
    @foreach ($halaman as $i => $h)
        @php $terakhir = $i === count($halaman) - 1; @endphp
        <div class="halaman {{ $terakhir ? 'terakhir' : '' }}">
            <div class="plakat">
                @include('partials.pdf-kop-kartu', [
                    'lencana' => 'Nomor Ruang',
                    'sub' => $h['event'] ?? null,
                ])

                <div class="isi">
                    @if (! empty($h['event']))
                        <div>
                            <span class="event-badge">{{ $h['event'] }}</span>
                        </div>
                    @endif

                    <div class="ruang-label">Ruang Ujian</div>
                    <div class="ruang-kode pdf-aksen">{{ $h['kode'] }}</div>

                    @if (! empty($h['nama']))
                        <div class="ruang-nama">{{ $h['nama'] }}</div>
                    @endif

                    @if (! empty($h['lokasi']))
                        <div class="ruang-lokasi">{{ $h['lokasi'] }}</div>
                    @endif

                    <div class="catatan-blok">
                        <div class="catatan-judul">Harap Tenang · Ujian Sedang Berlangsung</div>
                        <div class="catatan-isi">
                            Peserta harap menempati kursi sesuai nomor peserta dan mematikan alat komunikasi selama ujian berlangsung.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</body>
</html>
