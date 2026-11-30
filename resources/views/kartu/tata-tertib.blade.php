{{--
    Dokumen PDF Tata Tertib Peserta & Tata Tertib Pengawas (A4 Portrait).
    Menggunakan tabel DomPDF (tanpa flexbox/grid) serta mendukung mode berwarna/monokrom.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $dokumen['judul'] }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')
        @php
            $identitasDok = \App\Domain\Tenancy\Support\IdentitasAplikasi::nilai();
            $warnaTema = $identitasDok['warna'] ?? '#1e4fa3';
            $hexTema = ltrim($warnaTema, '#');
            $temaGelap = true;

            if (preg_match('/^[0-9a-f]{6}$/i', $hexTema) === 1) {
                $kanal = array_map(static function (int $i) use ($hexTema): float {
                    $c = hexdec(substr($hexTema, $i, 2)) / 255;

                    return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
                }, [0, 2, 4]);

                $temaGelap = (0.2126 * $kanal[0] + 0.7152 * $kanal[1] + 0.0722 * $kanal[2]) < 0.22;
            }

            $headerTeks = $temaGelap ? '#ffffff' : '#161b24';
            $headerSub = $temaGelap ? '#e3ebf9' : '#4a5565';
            $lencanaBg = $temaGelap ? '#ffffff' : '#161b24';
            $lencanaTeks = $temaGelap ? $warnaTema : '#ffffff';
        @endphp

        @page { margin: 9mm 11mm; }

        body {
            margin: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 11px;
            line-height: 1.45;
            color: #161b24;
        }

        /* Kop Monokrom override bila mode hemat tinta dipilih */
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
        .kop-mono .pdf-kop-lencana { background: #ffffff; color: #161b24; border: 1pt solid #161b24; }

        .doc-title {
            text-align: center;
            margin: 1.5mm 0 3mm;
            padding-bottom: 2mm;
            border-bottom: 1px solid #d3d9e2;
        }

        .doc-title h1 {
            margin: 0;
            font-size: 16.5px;
            font-weight: bold;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            color: #161b24;
        }

        .doc-title p {
            margin: 0.8mm 0 0;
            font-size: 10px;
            color: #4a5565;
        }

        .sec-head {
            margin: 3.2mm 0 1.2mm;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: {{ $monokrom ? '#161b24' : $warnaTema }};
        }

        ol.rule-list {
            margin: 0;
            padding-left: 5.5mm;
            font-size: 10.5px;
            line-height: 1.45;
            color: #161b24;
        }

        ol.rule-list li { margin-bottom: 1mm; }

        .info-box {
            margin-top: 3.5mm;
            padding: 2.5mm 3.5mm;
            border: 1px solid {{ $monokrom ? '#161b24' : '#c6cedb' }};
            border-radius: 1.5mm;
            background: {{ $monokrom ? '#ffffff' : '#f2f4f8' }};
        }

        .info-box-title {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 8.8px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: {{ $monokrom ? '#161b24' : $warnaTema }};
            margin-bottom: 1.5mm;
        }

        table.link-tbl { width: 100%; table-layout: fixed; border-collapse: collapse; }
        table.link-tbl td { vertical-align: top; padding: 0.8mm 2mm 0.8mm 0; font-size: 9.2px; }
        .link-lbl { font-weight: bold; color: #161b24; }
        .link-url {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 8.5px;
            color: #4a5565;
            word-break: break-all;
        }

        .doc-footer {
            margin-top: 4mm;
            padding-top: 2.5mm;
            border-top: 1px dashed #c6cedb;
        }

        table.footer-tbl { width: 100%; border-collapse: collapse; }
        table.footer-tbl td { vertical-align: bottom; padding: 0; }

        .catatan { font-size: 9px; color: #4a5565; }

        table.ttd-tbl { border-collapse: collapse; margin-left: auto; }
        table.ttd-tbl td { vertical-align: middle; padding: 0; }

        .qr-frame {
            width: 16mm;
            height: 16mm;
            border: 1px solid #c6cedb;
            border-radius: 1.2mm;
            background: #ffffff;
            padding: 0.8mm;
        }

        .qr-img { width: 16mm; height: 16mm; display: block; }
        .ttd-jabatan { font-size: 9px; color: #4a5565; }
        .ttd-nama { font-size: 10px; font-weight: bold; color: #161b24; margin-top: 0.6mm; }
        .ttd-nip { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-size: 8.2px; color: #77808f; margin-top: 0.3mm; }
    </style>
</head>
<body>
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
                    <td style="vertical-align: middle; text-align: right; width: 46mm;">
                        <span class="pdf-kop-lencana">{{ $dokumen['badge'] }}</span>
                    </td>
                </tr>
            </table>
        </div>
    @else
        @include('partials.pdf-kop', [
            'lencana' => $dokumen['badge'],
            'sub' => 'Dokumen Resmi Ujian CBT',
        ])
    @endif

    <div class="doc-title">
        <h1>{{ $dokumen['judul'] }}</h1>
        <p>{{ $dokumen['sub'] }}</p>
    </div>

    @foreach ($dokumen['bagian'] as $b)
        <div class="sec-head">{{ $b['judul'] }}</div>
        <ol class="rule-list">
            @foreach ($b['butir'] as $t)
                <li>{{ $t }}</li>
            @endforeach
        </ol>
    @endforeach

    <div class="info-box">
        <div class="info-box-title">{{ $dokumen['tautan_judul'] }}</div>
        <table class="link-tbl">
            @foreach (array_chunk($dokumen['tautan'], 2) as $baris)
                <tr>
                    @foreach ($baris as $item)
                        <td style="width: 50%;">
                            <div class="link-lbl">{{ $item['label'] }}:</div>
                            <div class="link-url">{{ $item['url'] }}</div>
                        </td>
                    @endforeach
                    @if (count($baris) === 1)
                        <td style="width: 50%;">&nbsp;</td>
                    @endif
                </tr>
            @endforeach
        </table>
    </div>

    <div class="doc-footer">
        <table class="footer-tbl">
            <tr>
                <td style="width: 55%;">
                    <div class="catatan">{{ $dokumen['catatan'] }}</div>
                </td>
                <td style="width: 45%; text-align: right;">
                    <table class="ttd-tbl">
                        <tr>
                            <td style="width: 18mm; padding-right: 2.5mm;">
                                <div class="qr-frame">
                                    <img class="qr-img" src="{{ $ttd['qr'] }}" alt="QR TTD Kepala Sekolah">
                                </div>
                            </td>
                            <td style="text-align: left;">
                                <div class="ttd-jabatan">Kepala Sekolah,</div>
                                <div class="ttd-nama">{{ $ttd['nama'] }}</div>
                                @if (! empty($ttd['nip']))
                                    <div class="ttd-nip">NIP {{ $ttd['nip'] }}</div>
                                @endif
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
