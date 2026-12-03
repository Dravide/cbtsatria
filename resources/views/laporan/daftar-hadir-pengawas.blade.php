{{--
    Daftar Hadir Pengawas per Sesi (A4 Portrait).
    Format kolom: No | Nama | Ruang | Kelas | Kehadiran | Tanda Tangan.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Daftar Hadir Pengawas · {{ $event->name }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')

        @page { margin: 10mm 11mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 9px;
            color: #161b24;
        }

        .halaman { page-break-after: always; }
        .halaman.terakhir { page-break-after: auto; }

        /* Mode monokrom hemat tinta */
        .kop-mono {
            background: #ffffff;
            color: #161b24;
            border: 1.5pt solid #161b24;
            border-bottom-width: 2.5pt;
            padding: 3mm 4mm;
            margin-bottom: 4mm;
        }
        .kop-mono .pdf-kop-sekolah { color: #161b24; }
        .kop-mono .pdf-kop-sub { color: #4a5565; }
        .kop-mono .pdf-kop-sub-kanan { color: #4a5565; }
        .kop-mono .pdf-kop-lencana { background: #ffffff; color: #161b24; border: 1pt solid #161b24; }

        .doc-judul {
            margin: 0 0 1mm;
            font-size: 13px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: #161b24;
        }

        .doc-sub {
            margin: 0;
            font-size: 8.5px;
            color: #4a5565;
            line-height: 1.4;
        }

        .lencana-sesi {
            display: inline-block;
            padding: 0.4mm 1.8mm;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 7.5px;
            font-weight: bold;
            border-radius: 1mm;
            border: 1px solid {{ $monokrom ? '#161b24' : '#c6cedb' }};
            background: #ffffff;
            color: {{ $monokrom ? '#161b24' : '#1e4fa3' }};
        }

        .lencana-susulan {
            display: inline-block;
            padding: 0.3mm 1.5mm;
            font-size: 7px;
            font-weight: bold;
            border-radius: 1mm;
            border: 1px solid {{ $monokrom ? '#161b24' : '#e2c998' }};
            background: {{ $monokrom ? '#ffffff' : '#fbf0d9' }};
            color: {{ $monokrom ? '#161b24' : '#8a5a06' }};
        }

        table.daftar {
            width: 100%;
            border-collapse: collapse;
        }

        table.daftar thead {
            display: table-header-group;
        }

        table.daftar tr {
            page-break-inside: avoid;
        }

        table.daftar th {
            background: {{ $monokrom ? '#ffffff' : '#edf1f7' }};
            border: 1px solid {{ $monokrom ? '#161b24' : '#c6cedb' }};
            padding: 2mm 1.8mm;
            font-size: 7.8px;
            font-weight: bold;
            color: {{ $monokrom ? '#161b24' : '#4a5565' }};
            text-align: left;
            text-transform: uppercase;
            letter-spacing: 0.35px;
        }

        table.daftar td {
            border: 1px solid {{ $monokrom ? '#4a5565' : '#d3d9e2' }};
            padding: 2mm 1.8mm;
            font-size: 8.6px;
            color: #161b24;
            vertical-align: middle;
            line-height: 1.3;
        }

        .c { text-align: center; }
        .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        .sub-meta {
            display: block;
            margin-top: 0.4mm;
            font-size: 7.3px;
            color: #4a5565;
        }

        .hadir-ok {
            color: {{ $monokrom ? '#161b24' : '#186b47' }};
            font-weight: bold;
        }

        .hadir-tidak {
            color: {{ $monokrom ? '#161b24' : '#9b2530' }};
            font-weight: bold;
        }

        .ttd-kotak {
            text-align: center;
            vertical-align: middle !important;
            padding: 1.2mm 1.5mm !important;
        }

        .ttd-img {
            display: block;
            margin: 0 auto;
            max-width: 30mm;
            max-height: 11mm;
        }

        .ttd-kosong {
            font-size: 7.3px;
            color: #77808f;
            font-style: italic;
        }

        .kaki-ringkas {
            margin-top: 3.5mm;
            padding: 2.2mm 3.2mm;
            background: {{ $monokrom ? '#ffffff' : '#f2f4f8' }};
            border: 1px solid {{ $monokrom ? '#161b24' : '#d3d9e2' }};
            border-radius: 1.5mm;
            font-size: 8.3px;
            color: #4a5565;
            line-height: 1.45;
        }

        .kaki-ringkas strong {
            color: #161b24;
        }

        table.pengesahan {
            width: 100%;
            border-collapse: collapse;
            margin-top: 7mm;
            page-break-inside: avoid;
        }

        table.pengesahan td {
            vertical-align: top;
            padding: 0;
            font-size: 8.5px;
            color: #4a5565;
        }

        .ttd-garis {
            margin-top: 15mm;
            border-top: 1px solid #161b24;
            padding-top: 1mm;
            display: inline-block;
            min-width: 52mm;
            color: #161b24;
            font-weight: bold;
        }

        .ttd-nip {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 7.5px;
            color: #4a5565;
            font-weight: normal;
        }

        .kosong-kotak {
            border: 1px solid #d3d9e2;
            padding: 6mm;
            text-align: center;
            color: #77808f;
            font-size: 9px;
        }
    </style>
</head>
<body>
    @forelse ($sesi as $idx => $s)
        @php $terakhir = $idx === count($sesi) - 1; @endphp
        <div class="halaman {{ $terakhir ? 'terakhir' : '' }}">
            @if ($monokrom)
                <div class="kop-mono">
                    <table class="pdf-kop-table">
                        <tr>
                            @if (! empty($sekolah['logo']))
                                <td style="width: 16mm; vertical-align: middle; padding-right: 3mm;">
                                    <span class="pdf-logo-bingkai" style="border: 1px solid #d3d9e2;">
                                        <img class="pdf-kop-logo-img" src="{{ $sekolah['logo'] }}" alt="">
                                    </span>
                                </td>
                            @endif
                            <td style="vertical-align: middle;">
                                <div class="pdf-kop-sekolah">{{ $sekolah['nama'] }}</div>
                                @if (! empty($sekolah['alamat']))
                                    <div class="pdf-kop-sub">{{ $sekolah['alamat'] }}</div>
                                @endif
                                @if (! empty($sekolah['npsn']))
                                    <div class="pdf-kop-sub">NPSN {{ $sekolah['npsn'] }}</div>
                                @endif
                            </td>
                            <td style="vertical-align: middle; text-align: right; width: 48mm;">
                                <span class="pdf-kop-lencana">Daftar Hadir Pengawas</span>
                                <div class="pdf-kop-sub-kanan">Dicetak {{ $dicetak }}</div>
                            </td>
                        </tr>
                    </table>
                </div>
            @else
                @include('partials.pdf-kop', [
                    'lencana' => 'Daftar Hadir Pengawas',
                    'sub' => $event->name,
                    'kananSub' => 'Dicetak ' . $dicetak,
                ])
            @endif

            <div class="pdf-meta-bar" style="{{ $monokrom ? 'background:#ffffff; border-color:#161b24;' : '' }}">
                <div class="doc-judul">
                    Daftar Hadir Pengawas Ruang
                    &nbsp;<span class="lencana-sesi">{{ $s['label'] }}</span>
                    @if ($s['susulan'])
                        &nbsp;<span class="lencana-susulan">Susulan</span>
                    @endif
                </div>
                <div class="doc-sub">
                    <strong>Event:</strong> {{ $event->name }} (<span class="mono">{{ $event->code }}</span>)
                    &nbsp;·&nbsp; <strong>Mata Pelajaran:</strong> {{ $s['mapel'] }}
                    <br>
                    <strong>Hari / Tanggal:</strong> {{ $s['hari_tanggal'] }}
                    &nbsp;·&nbsp; <strong>Waktu:</strong> <span class="mono">{{ $s['waktu'] }}</span>
                    &nbsp;·&nbsp; <strong>Ruang:</strong> <span class="mono">{{ $s['jumlah_ruang'] }}</span>
                    &nbsp;·&nbsp; <strong>Pengawas:</strong> <span class="mono">{{ count($s['baris']) }}</span>
                </div>
            </div>

            <table class="daftar">
                <thead>
                    <tr>
                        <th class="c" style="width: 8mm;">No</th>
                        <th style="width: 42mm;">Nama</th>
                        <th style="width: 30mm;">Ruang</th>
                        <th style="width: 34mm;">Kelas</th>
                        <th style="width: 40mm;">Kehadiran</th>
                        <th class="c" style="width: 34mm;">Tanda Tangan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($s['baris'] as $i => $b)
                        @php $nomor = $i + 1; @endphp
                        <tr>
                            <td class="c mono">{{ $nomor }}</td>
                            <td>
                                <strong>{{ $b['nama'] }}</strong>
                                @if (! empty($b['kode_petugas']))
                                    <span class="sub-meta mono">NIP/Kode: {{ $b['kode_petugas'] }}</span>
                                @elseif (! empty($b['jabatan']))
                                    <span class="sub-meta">{{ $b['jabatan'] }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="mono"><strong>{{ $b['ruang_kode'] }}</strong></span>
                                @if ($b['ruang_nama'] && $b['ruang_nama'] !== $b['ruang_kode'])
                                    <span class="sub-meta">{{ $b['ruang_nama'] }}</span>
                                @endif
                            </td>
                            <td>{{ $b['kelas_ruang'] }}</td>
                            <td>
                                @if ($b['siswa_total'] === 0)
                                    <span class="ttd-kosong">0 siswa</span>
                                @else
                                    <div>
                                        Hadir: <span class="mono hadir-ok">{{ $b['siswa_hadir'] }}</span>
                                        @if ($b['siswa_terlambat'] > 0)
                                            <span class="mono" style="font-size: 7.3px; color: #4a5565;">({{ $b['siswa_terlambat'] }} telat)</span>
                                        @endif
                                    </div>
                                    <div>
                                        Tidak hadir: <span class="mono hadir-tidak">{{ $b['siswa_tidak_hadir'] }}</span>
                                        @if ($b['siswa_izin'] > 0)
                                            <span class="mono" style="font-size: 7.3px; color: #4a5565;">({{ $b['siswa_izin'] }} izin)</span>
                                        @endif
                                    </div>
                                    <span class="sub-meta mono">
                                        Total: {{ $b['siswa_total'] }} siswa
                                        @if ($b['siswa_belum_verifikasi'] > 0)
                                            · Belum cek: {{ $b['siswa_belum_verifikasi'] }}
                                        @endif
                                    </span>
                                @endif
                            </td>
                            <td class="ttd-kotak">
                                @if (! empty($b['ttd_data_uri']))
                                    <img class="ttd-img" src="{{ $b['ttd_data_uri'] }}" alt="TTD {{ $b['ttd_nama'] ?? $b['nama'] }}">
                                    @if (! empty($b['ttd_waktu']) || (! empty($b['ttd_nama']) && $b['ttd_nama'] !== $b['nama']))
                                        <span class="sub-meta mono">
                                            @if (! empty($b['ttd_nama']) && $b['ttd_nama'] !== $b['nama'])
                                                {{ $b['ttd_nama'] }} ·
                                            @endif
                                            {{ $b['ttd_waktu'] }}
                                        </span>
                                    @endif
                                @elseif (! empty($b['ttd_catatan']))
                                    <span class="ttd-kosong">{{ $b['ttd_catatan'] }}</span>
                                @else
                                    <span class="ttd-kosong">Belum TTD berita acara</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="c" style="padding: 6mm; color: #77808f;">
                                Belum ada pengawas yang ditugaskan pada sesi ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>

            <div class="kaki-ringkas">
                <strong>Rekap Sesi {{ $s['label'] }}:</strong>
                Pengawas: <span class="mono"><strong>{{ count($s['baris']) }}</strong></span>
                (TTD berita acara: <span class="mono"><strong>{{ $s['jumlah_ttd'] }}</strong></span>)
                &nbsp;·&nbsp; Siswa ruang: <span class="mono"><strong>{{ $s['rekap_siswa']['total'] }}</strong></span>
                &nbsp;·&nbsp; Hadir: <span class="mono"><strong>{{ $s['rekap_siswa']['hadir'] }}</strong></span>
                &nbsp;·&nbsp; Tidak hadir: <span class="mono"><strong>{{ $s['rekap_siswa']['tidak_hadir'] }}</strong></span>
                @if ($s['rekap_siswa']['belum_verifikasi'] > 0)
                    &nbsp;·&nbsp; Belum diverifikasi: <span class="mono"><strong>{{ $s['rekap_siswa']['belum_verifikasi'] }}</strong></span>
                @endif
            </div>

            <table class="pengesahan">
                <tr>
                    <td style="width: 55%;">
                        @if (! empty($kepsek['nama']))
                            <div>Mengetahui,</div>
                            <div>Kepala Sekolah</div>
                            <div class="ttd-garis">
                                {{ $kepsek['nama'] }}
                                @if (! empty($kepsek['nip']))
                                    <div class="ttd-nip">NIP {{ $kepsek['nip'] }}</div>
                                @endif
                            </div>
                        @endif
                    </td>
                    <td style="width: 45%; text-align: right;">
                        <div>Panitia / Koordinator Pengawas</div>
                        <div>&nbsp;</div>
                        <div class="ttd-garis" style="text-align: left;">
                            &nbsp;
                            <div class="ttd-nip">NIP/Kode:</div>
                        </div>
                    </td>
                </tr>
            </table>
        </div>
    @empty
        <div class="halaman terakhir">
            @include('partials.pdf-kop', [
                'lencana' => 'Daftar Hadir Pengawas',
                'sub' => $event->name,
                'kananSub' => 'Dicetak ' . $dicetak,
            ])

            <div class="kosong-kotak">
                Belum ada sesi atau penugasan ruang pengawas pada event <strong>{{ $event->name }}</strong>.
            </div>
        </div>
    @endforelse
</body>
</html>
