{{--
    Kartu pengawas ukuran CR-80 (8,56 × 5,4 cm) - 8 kartu (2 kolom × 4 baris) per lembar A4.
    Menyelaraskan sistem desain konsol Admin (warna tema, Bricolage Grotesque & IBM Plex Mono).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kartu pengawas {{ $event['kode'] }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 10mm; }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 7.5px;
            color: #161b24;
        }

        .halaman {
            page-break-after: always;
        }

        .halaman.terakhir {
            page-break-after: auto;
        }

        table.lembar {
            width: auto;
            margin: 0 auto;
            border-collapse: separate;
            border-spacing: 5mm 5mm;
        }

        td.kartu {
            width: 85.6mm;
            height: 54mm;
            box-sizing: border-box;
            border: 0.8px solid #d3d9e2;
            border-radius: 2mm;
            padding: 0;
            vertical-align: top;
            overflow: hidden;
            background: #ffffff;
        }

        .kartu-kop {
            padding: 1.6mm 2.6mm;
        }

        .kartu-isi {
            padding: 2mm 2.6mm 1.8mm;
        }

        .sekolah { font-size: 7.5px; font-weight: bold; line-height: 1.15; }
        .npsn { font-size: 5.5px; margin-top: 0.2mm; }
        .event { font-size: 5.5px; margin-top: 0.3mm; }

        .kepala-baris {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 1.2mm;
        }

        .nama {
            font-size: 10px;
            font-weight: bold;
            color: #161b24;
            margin: 0;
            line-height: 1.15;
        }

        .jabatan {
            display: inline-block;
            font-size: 5.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #4a5565;
            background: #f2f4f8;
            border: 0.8px solid #d3d9e2;
            border-radius: 0.8mm;
            padding: 0.4mm 1.4mm;
            white-space: nowrap;
        }

        .label {
            font-size: 5.5px;
            font-weight: bold;
            color: #77808f;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .cakupan {
            font-size: 7px;
            color: #161b24;
            margin-top: 0.2mm;
            line-height: 1.2;
        }

        .kode-box {
            margin-top: 1.5mm;
            padding: 1.3mm 2.2mm;
            background: #f2f4f8;
            border: 0.8px solid #d3d9e2;
            border-radius: 1.2mm;
        }

        .kode {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 15px;
            font-weight: bold;
            letter-spacing: 2.2px;
            line-height: 1.1;
            margin-top: 0.3mm;
        }

        .petunjuk {
            font-size: 5.5px;
            color: #77808f;
            margin: 1mm 0 0;
            line-height: 1.25;
        }

        .akun {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 5.8px;
            color: #4a5565;
        }
    </style>
</head>
<body>
    @foreach (collect($kartu)->chunk(8) as $halaman)
        <div class="halaman {{ $loop->last ? 'terakhir' : '' }}">
            <table class="lembar">
                @foreach ($halaman->chunk(2) as $dua)
                    <tr>
                        @foreach ($dua as $satu)
                            <td class="kartu">
                                @include('partials.pdf-kop-kartu', [
                                    'kelas' => 'kartu-kop',
                                    'kelasNama' => 'sekolah',
                                    'kelasSub' => 'npsn',
                                    'kelasSub2' => 'event',
                                    'sub' => $event['nama'] . ' · ' . $event['kode'],
                                ])

                                <div class="kartu-isi">
                                    <table class="kepala-baris">
                                        <tr>
                                            <td style="vertical-align: middle;">
                                                <p class="nama">{{ $satu['nama'] }}</p>
                                            </td>
                                            <td style="vertical-align: middle; text-align: right; padding-left: 1.5mm;">
                                                <span class="jabatan">{{ $satu['jabatan'] }}</span>
                                            </td>
                                        </tr>
                                    </table>

                                    <div>
                                        <span class="label">Cakupan</span>
                                        <div class="cakupan">{{ $satu['cakupan'] }}</div>
                                    </div>

                                    @if ($satu['kode'] !== null)
                                        <div class="kode-box">
                                            <span class="label">Kode pengawas</span>
                                            <div class="kode pdf-aksen">{{ $satu['kode'] }}</div>
                                        </div>

                                        <p class="petunjuk">
                                            Kode milik orang, bukan ruang. Berlaku di ruang mana pun yang ditugaskan.
                                        </p>
                                    @endif

                                    @if ($satu['akun'] !== null)
                                        <p class="petunjuk" style="margin-top:0.8mm">
                                            Akun: <span class="akun">{{ $satu['akun'] }}</span>
                                        </p>
                                    @endif
                                </div>
                            </td>
                        @endforeach

                        @for ($i = $dua->count(); $i < 2; $i++)
                            <td class="kartu" style="border:none; background:none;"></td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        </div>
    @endforeach
</body>
</html>
