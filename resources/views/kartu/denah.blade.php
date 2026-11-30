{{--
    Denah tempat duduk - lembar yang ditempel di meja pengawas.
    Menyelaraskan sistem desain konsol Admin (warna tema, Bricolage Grotesque & IBM Plex Mono).
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Denah tempat duduk</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 6mm 8mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            color: #161b24;
            font-size: 8.5px;
        }

        .halaman { page-break-after: always; }
        .halaman.terakhir { page-break-after: auto; }

        .pdf-kop-bar { padding: 2mm 4mm; margin-bottom: 1.8mm; }
        .pdf-kop-logo-img { max-height: 8.5mm; max-width: 14mm; }
        .pdf-kop-sekolah { font-size: 10px; }
        .pdf-kop-sub { font-size: 7px; margin-top: 0.3mm; }
        .pdf-meta-bar { padding: 1.5mm 3mm; margin-bottom: 1.8mm; }

        .logo { max-height: 9mm; max-width: 20mm; display: block; }

        .judul { font-size: 11px; font-weight: bold; color: #161b24; margin: 0 0 0.4mm; }
        .anak { font-size: 7.5px; color: #4a5565; margin: 0; }

        .papan {
            margin: 1.5mm 0 1.2mm;
            border: 1px solid #d3d9e2;
            background: #edf1f7;
            border-radius: 1.5mm;
            text-align: center;
            padding: 0.9mm;
            font-size: 6.8px;
            font-weight: bold;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: #4a5565;
        }

        table.denah { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 1mm; }

        table.denah td.baris-kosong {
            border: none;
            background: none;
        }

        .meja {
            border: 1px solid #d3d9e2;
            border-radius: 1.2mm;
            background: #f2f4f8;
            padding: 0.7mm;
        }

        table.kursi { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 0.6mm; }

        td.kursi {
            border: 1px solid #d3d9e2;
            border-radius: 0.8mm;
            background: #ffffff;
            padding: 0.8mm 1mm;
            vertical-align: top;
            width: 50%;
        }

        td.kursi.kosong {
            border: 1px dashed #c6cedb;
            background: #f8fafc;
        }

        .nomor { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-size: 6.8px; line-height: 1.1; color: #77808f; }
        .nama {
            font-size: 7.8px;
            line-height: 1.15;
            font-weight: bold;
            color: #161b24;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .kecil {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6.5px;
            line-height: 1.1;
            color: #77808f;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        table.bawah { width: 100%; border-collapse: collapse; margin-top: 1.5mm; }
        table.bawah td { vertical-align: bottom; padding: 0; }

        .kaki {
            padding: 1.5mm 2.5mm;
            background: #f2f4f8;
            border: 1px solid #d3d9e2;
            border-radius: 1.2mm;
            font-size: 7px;
            line-height: 1.3;
            color: #4a5565;
        }

        .kaki .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-weight: bold; color: #161b24; }

        .tanda { text-align: right; padding-left: 4mm; }
        .tanda .nama {
            margin-top: 8.5mm;
            border-top: 1px solid #161b24;
            padding-top: 0.8mm;
            display: inline-block;
            min-width: 48mm;
            font-weight: normal;
            font-size: 7.5px;
        }
        .tanda .label { font-size: 7.2px; color: #4a5565; }
    </style>
</head>
<body>
    @foreach ($halaman as $i => $h)
        @php $terakhir = $i === count($halaman) - 1; @endphp
        <div class="halaman {{ $terakhir ? 'terakhir' : '' }}">
            @include('partials.pdf-kop', [
                'lencana' => 'Denah Tempat Duduk',
                'sub' => $h['ujian'] ?? 'Ujian',
            ])

            <div class="pdf-meta-bar">
                <div class="judul">{{ $h['nama'] ? $h['kode'].' · '.$h['nama'] : 'Ruang '.$h['kode'] }}</div>
                <div class="anak">
                    {{ $h['ujian'] ?? 'Ujian' }}
                    @if ($h['sesi']) · {{ $h['sesi'] }} @endif
                    @if ($h['tanggal']) · {{ $h['tanggal'] }} @endif
                    @if ($h['jam']) · {{ $h['jam'] }} @endif
                    · {{ $h['terisi'] }} peserta dari {{ $h['kapasitas'] }} kursi
                    · {{ $h['jumlah_meja'] }} meja, {{ $h['kursi_per_meja'] }} kursi per meja
                </div>
            </div>

            <div class="papan">Papan tulis / arah depan · pintu masuk di sisi bawah</div>

            <table class="denah">
                @foreach ($h['baris_meja'] as $baris)
                    <tr>
                        @for ($k = 0; $k < $h['meja_per_baris']; $k++)
                            @php $meja = $baris[$k] ?? null; @endphp
                            <td class="{{ $meja === null ? 'baris-kosong' : '' }}" style="width:{{ round(100 / $h['meja_per_baris'], 2) }}%">
                                @if ($meja !== null)
                                    <div class="meja">
                                        <table class="kursi">
                                            <tr>
                                                @foreach ($meja as $s)
                                                    <td class="kursi {{ $s['peserta'] === null ? 'kosong' : '' }}">
                                                        <div class="nomor">{{ str_pad($s['kursi'], 2, '0', STR_PAD_LEFT) }}</div>
                                                        @if ($s['peserta'] === null)
                                                            <div class="nomor">-</div>
                                                        @else
                                                            <div class="nama">{{ $s['peserta']['nama'] }}</div>
                                                            <div class="kecil">
                                                                {{ $s['peserta']['kelas'] ?? '-' }}@if ($s['peserta']['nis']) · {{ $s['peserta']['nis'] }}@endif
                                                            </div>
                                                        @endif
                                                    </td>
                                                @endforeach
                                            </tr>
                                        </table>
                                        <div class="kecil" style="text-align:right; padding-right:1mm;">M-{{ $meja[0]['meja'] }}</div>
                                    </div>
                                @endif
                            </td>
                        @endfor
                    </tr>
                @endforeach
            </table>

            <table class="bawah">
                <tr>
                    <td style="width: 72%;">
                        <div class="kaki">
                            Kursi terisi: <span class="mono">{{ $h['terisi'] }}</span>
                            &nbsp;·&nbsp; Kursi kosong: <span class="mono">{{ max(0, $h['kapasitas'] - $h['terisi']) }}</span>
                            &nbsp;·&nbsp; Nomor kursi sama dengan yang dibaca pengawas di daftar hadir.
                            &nbsp;·&nbsp; Lembar ini memuat nama: simpan di dalam ruang, jangan di koridor.
                        </div>
                    </td>
                    <td style="width: 28%;">
                        <div class="tanda">
                            <div class="label">Pengawas ruang {{ $h['kode'] }}</div>
                            <div class="nama">&nbsp;</div>
                        </div>
                    </td>
                </tr>
            </table>
        </div>
    @endforeach
</body>
</html>
