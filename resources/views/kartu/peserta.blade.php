{{--
    Kartu peserta ujian - 4 kartu landscape per lembar A4 landscape (2x2).
    Menggunakan tabel DomPDF (tanpa flexbox/grid) agar presisi saat dicetak.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kartu peserta {{ $event['kode'] }}</title>
    <style>
        @include('partials.pdf-fonts')
        @include('partials.pdf-tema')
        @php
            $identitasKartu = \App\Domain\Tenancy\Support\IdentitasAplikasi::nilai();
            $warnaTema = $identitasKartu['warna'] ?? '#1e4fa3';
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

        @page { margin: 5mm; }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Bricolage Grotesque', 'DejaVu Sans', sans-serif;
            font-size: 8.5px;
            color: #161b24;
        }

        .halaman { page-break-after: always; }
        .halaman.terakhir { page-break-after: auto; }

        table.lembar {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
            border-spacing: 0;
            margin: 0;
        }

        td.kuadran {
            width: 50%;
            vertical-align: top;
        }

        td.kuadran.tl { padding: 0 4.5mm 4.5mm 0; border-right: 0.5pt dashed #b8c2d0; border-bottom: 0.5pt dashed #b8c2d0; }
        td.kuadran.tr { padding: 0 0 4.5mm 4.5mm; border-bottom: 0.5pt dashed #b8c2d0; }
        td.kuadran.bl { padding: 4.5mm 4.5mm 0 0; border-right: 0.5pt dashed #b8c2d0; }
        td.kuadran.br { padding: 4.5mm 0 0 4.5mm; }

        .kartu-box {
            height: 91mm;
            border: 1px solid #c6cedb;
            border-radius: 2mm;
            background: #ffffff;
            overflow: hidden;
        }

        .kartu-box.kosong {
            border: 1px dashed #e6eaf0;
            background: #fafbfd;
        }

        /* Kop kartu */
        .kartu-kop {
            background: {{ $warnaTema }};
            color: {{ $headerTeks }};
            padding: 2.2mm 3.5mm;
        }

        table.kop-tbl { width: 100%; border-collapse: collapse; }
        table.kop-tbl td { vertical-align: middle; padding: 0; }

        .kop-logo-box {
            display: inline-block;
            background: #ffffff;
            border-radius: 1.4mm;
            padding: 0.8mm 1.2mm;
        }

        .kop-logo-img { max-height: 8.5mm; max-width: 12mm; display: block; }
        .kop-sekolah { font-size: 9.8px; font-weight: bold; color: {{ $headerTeks }}; line-height: 1.2; }
        .kop-sub { font-size: 6.8px; color: {{ $headerSub }}; margin-top: 0.3mm; }

        .kop-lencana {
            display: inline-block;
            padding: 0.8mm 2mm;
            border-radius: 1.2mm;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            background: {{ $lencanaBg }};
            color: {{ $lencanaTeks }};
        }

        .kop-event {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6.8px;
            color: {{ $headerSub }};
            margin-top: 0.6mm;
        }

        /* Badan kartu */
        .kartu-badan { padding: 2.5mm 3.5mm 2.2mm; }

        table.atas-tbl { width: 100%; table-layout: fixed; border-collapse: collapse; }
        table.atas-tbl td { vertical-align: top; padding: 0; }

        .label-kecil {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6.4px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #77808f;
        }

        .nama-siswa {
            font-size: 11.5px;
            font-weight: bold;
            color: #161b24;
            margin: 0.5mm 0 1.2mm;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        table.meta-tbl { width: 100%; border-collapse: collapse; font-size: 8px; line-height: 1.35; }
        table.meta-tbl td { padding: 0.25mm 0; vertical-align: top; }
        table.meta-tbl td.k { width: 19mm; color: #4a5565; }
        table.meta-tbl td.v { color: #161b24; font-weight: bold; }
        .mono { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }

        /* Kotak Ruangan */
        .ruang-box {
            background: #f2f4f8;
            border: 1px solid #d3d9e2;
            border-radius: 1.8mm;
            padding: 1.8mm 2mm;
            text-align: center;
        }

        .ruang-kode {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 13px;
            font-weight: bold;
            color: {{ $warnaTema }};
            margin-top: 0.4mm;
            line-height: 1.15;
        }

        .ruang-nama {
            font-size: 7.4px;
            font-weight: bold;
            color: #161b24;
            margin-top: 0.3mm;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .ruang-lokasi {
            font-size: 6.5px;
            color: #4a5565;
            margin-top: 0.2mm;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .kursi-pill {
            margin-top: 1.2mm;
            padding: 0.6mm 1.2mm;
            border-radius: 1mm;
            background: #ffffff;
            border: 1px solid #c6cedb;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 7px;
            font-weight: bold;
            color: #161b24;
        }

        /* Garis pemisah & baris bawah */
        .pemisah {
            border-top: 1px dashed #d3d9e2;
            margin: 1.8mm 0 1.6mm;
        }

        table.bawah-tbl { width: 100%; table-layout: fixed; border-collapse: collapse; }
        table.bawah-tbl td { vertical-align: bottom; padding: 0; }

        .kred-box {
            background: #f2f4f8;
            border: 1px solid #d3d9e2;
            border-radius: 1.8mm;
            padding: 1.8mm 2.2mm;
        }

        table.kred-tbl { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 1.5mm 0; margin-top: 0.8mm; }
        table.kred-tbl td {
            background: #ffffff;
            border: 1px solid #d3d9e2;
            border-radius: 1mm;
            padding: 1mm 1.6mm;
            vertical-align: top;
        }

        .kred-lbl {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6px;
            font-weight: bold;
            text-transform: uppercase;
            color: #77808f;
        }

        .kred-val {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 9.5px;
            font-weight: bold;
            color: #161b24;
            margin-top: 0.3mm;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .kred-val.ganti {
            font-size: 7.5px;
            font-weight: normal;
            color: #77808f;
            font-style: italic;
        }

        .kred-note { font-size: 6.5px; color: #4a5565; margin-top: 1mm; line-height: 1.25; }

        /* TTD Kepsek QR Code */
        table.ttd-tbl { width: 100%; border-collapse: collapse; }
        table.ttd-tbl td { vertical-align: middle; padding: 0; }

        .qr-frame {
            width: 15.5mm;
            height: 15.5mm;
            border: 1px solid #c6cedb;
            border-radius: 1.2mm;
            background: #ffffff;
            padding: 0.8mm;
        }

        .qr-img { width: 15.5mm; height: 15.5mm; display: block; }
        .ttd-jabatan { font-size: 6.8px; color: #4a5565; }
        .ttd-badge {
            display: inline-block;
            margin: 0.5mm 0;
            padding: 0.3mm 1.2mm;
            border-radius: 0.8mm;
            background: #edf1f7;
            border: 1px solid #d3d9e2;
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 5.8px;
            font-weight: bold;
            text-transform: uppercase;
            color: {{ $warnaTema }};
        }
        .ttd-nama { font-size: 7px; font-weight: bold; color: #161b24; line-height: 1.2; }
        .ttd-nip { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-size: 6px; color: #77808f; margin-top: 0.2mm; }

        /* Tata tertib ringkas di bagian bawah kartu */
        .tatib {
            margin-top: 1.8mm;
            padding: 1.4mm 2.2mm;
            background: #f8fafc;
            border: 1px solid #d3d9e2;
            border-radius: 1.4mm;
        }
        .tatib-judul {
            font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace;
            font-size: 6.4px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #4a5565;
            margin-bottom: 0.8mm;
        }
        .tatib ol {
            margin: 0;
            padding-left: 3.8mm;
            font-size: 7px;
            line-height: 1.38;
            color: #4a5565;
        }
        .tatib li { margin-bottom: 0.3mm; }

        .kosong-info {
            padding: 16mm 10mm;
            text-align: center;
            color: #4a5565;
            font-size: 10px;
        }
    </style>
</head>
<body>
    @if (count($lembar) === 1 && count($lembar[0]) === 0)
        <div class="kosong-info">
            Belum ada peserta yang menempati ruang pada event <strong>{{ $event['nama'] }}</strong>.
            Silakan sebarkan penempatan ruang terlebih dahulu sebelum mencetak kartu peserta.
        </div>
    @else
        @foreach ($lembar as $idx => $grup)
            @php $terakhir = $idx === count($lembar) - 1; @endphp
            <div class="halaman {{ $terakhir ? 'terakhir' : '' }}">
                <table class="lembar">
                    @for ($row = 0; $row < 2; $row++)
                        <tr>
                            @for ($col = 0; $col < 2; $col++)
                                @php
                                    $k = $grup[$row * 2 + $col] ?? null;
                                    $pos = ($row === 0 ? 't' : 'b').($col === 0 ? 'l' : 'r');
                                @endphp
                                <td class="kuadran {{ $pos }}">
                                    @if ($k === null)
                                        <div class="kartu-box kosong">&nbsp;</div>
                                    @else
                                        <div class="kartu-box">
                                        <div class="kartu-kop">
                                            <table class="kop-tbl">
                                                <tr>
                                                    @if (! empty($sekolah['logo']))
                                                        <td style="width: 13mm; padding-right: 2.2mm;">
                                                            <span class="kop-logo-box">
                                                                <img class="kop-logo-img" src="{{ $sekolah['logo'] }}" alt="">
                                                            </span>
                                                        </td>
                                                    @endif
                                                    <td>
                                                        <div class="kop-sekolah">{{ $sekolah['nama'] }}</div>
                                                        <div class="kop-sub">
                                                            @if (! empty($sekolah['npsn'])) NPSN {{ $sekolah['npsn'] }} @endif
                                                            @if (! empty($sekolah['npsn']) && ! empty($sekolah['alamat'])) · @endif
                                                            @if (! empty($sekolah['alamat'])) {{ $sekolah['alamat'] }} @endif
                                                        </div>
                                                    </td>
                                                    <td style="width: 32mm; text-align: right;">
                                                        <span class="kop-lencana">Kartu Peserta</span>
                                                        <div class="kop-event">{{ $event['kode'] }}</div>
                                                    </td>
                                                </tr>
                                            </table>
                                        </div>

                                        <div class="kartu-badan">
                                            <table class="atas-tbl">
                                                <tr>
                                                    <td style="padding-right: 2.8mm;">
                                                        <div class="label-kecil">Data Peserta Ujian</div>
                                                        <div class="nama-siswa">{{ $k['nama'] }}</div>
                                                        <table class="meta-tbl">
                                                            <tr>
                                                                <td class="k">NIS</td>
                                                                <td class="v mono">: {{ $k['nis'] ?? '-' }}</td>
                                                            </tr>
                                                            <tr>
                                                                <td class="k">Kelas</td>
                                                                <td class="v">: {{ $k['kelas'] ?? '-' }}</td>
                                                            </tr>
                                                            <tr>
                                                                <td class="k">Event</td>
                                                                <td class="v">: {{ $event['nama'] }}</td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                    <td style="width: 36mm;">
                                                        <div class="ruang-box">
                                                            <div class="label-kecil">Ruangan</div>
                                                            <div class="ruang-kode">{{ $k['ruang_kode'] }}</div>
                                                            <div class="ruang-nama">{{ $k['ruang_nama'] }}</div>
                                                            @if (! empty($k['ruang_lokasi']))
                                                                <div class="ruang-lokasi">{{ $k['ruang_lokasi'] }}</div>
                                                            @endif
                                                            <div class="kursi-pill">M-{{ $k['meja'] }} · Kursi {{ str_pad((string) $k['kursi'], 2, '0', STR_PAD_LEFT) }}</div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            </table>

                                            <div class="pemisah"></div>

                                            <table class="bawah-tbl">
                                                <tr>
                                                    <td style="padding-right: 2.5mm;">
                                                        <div class="kred-box">
                                                            <div class="label-kecil">Akun Login CBT</div>
                                                            <table class="kred-tbl">
                                                                <tr>
                                                                    <td>
                                                                        <div class="kred-lbl">Username</div>
                                                                        <div class="kred-val">{{ $k['username'] }}</div>
                                                                    </td>
                                                                    <td>
                                                                        <div class="kred-lbl">Password</div>
                                                                        @if ($k['password'] !== null)
                                                                            <div class="kred-val">{{ $k['password'] }}</div>
                                                                        @else
                                                                            <div class="kred-val ganti">(sudah diganti)</div>
                                                                        @endif
                                                                    </td>
                                                                </tr>
                                                            </table>
                                                        </div>
                                                    </td>
                                                    <td style="width: 44mm;">
                                                        <table class="ttd-tbl">
                                                            <tr>
                                                                <td style="width: 17.5mm; padding-right: 1.8mm;">
                                                                    <div class="qr-frame">
                                                                        <img class="qr-img" src="{{ $ttd['qr'] }}" alt="QR TTD Kepala Sekolah">
                                                                    </div>
                                                                </td>
                                                                <td>
                                                                    <div class="ttd-jabatan">Kepala Sekolah,</div>
                                                                    <span class="ttd-badge">TTD QR Sah</span>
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

                                            <div class="tatib">
                                                <div class="tatib-judul">Tata Tertib Kartu Peserta</div>
                                                <ol>
                                                    <li>Kartu peserta wajib dibawa selama ujian berlangsung dan ditunjukkan kepada pengawas.</li>
                                                    <li>Kartu tidak boleh rusak, dicoret-coret, atau hilang; segera lapor panitia apabila hilang.</li>
                                                    <li>Jaga kerahasiaan username &amp; password serta patuhi seluruh tata tertib ruang ujian.</li>
                                                </ol>
                                            </div>
                                        </div>
                                        </div>
                                    @endif
                                </td>
                            @endfor
                        </tr>
                    @endfor
                </table>
            </div>
        @endforeach
    @endif
</body>
</html>
