import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import { Chip, Inbox, Kotak, Peringatan, PilihCari, Tabel, Tombol } from '@/Components/ui';
import { formatDayaBeda, formatPersen } from '@/Components/angka';

/**
 * Analisis butir satu ujian - wireframe-peran.html plate 08.
 *
 * ---------------------------------------------------------------------
 * Butir yang belum dianalisis TETAP ditampilkan
 * ---------------------------------------------------------------------
 * Menyembunyikannya berarti Guru melihat empat dari empat puluh baris lalu
 * menyimpulkan ujiannya cuma empat soal. Barisnya tampil dengan tanda hubung
 * di setiap angka dan chip "belum dihitung" - kalimat yang berbeda dari nol.
 *
 * ---------------------------------------------------------------------
 * Inbox merah hanya untuk daya beda NEGATIF
 * ---------------------------------------------------------------------
 * Plate 08 menulis: "Butir 29 punya daya beda negatif: siswa yang nilainya
 * tinggi justru lebih banyak menjawab salah. Biasanya tanda kunci jawaban
 * tertukar." Itu satu-satunya putusan yang menuntut tindakan hari ini, dan
 * karena itu satu-satunya yang diberi kotak merah. "Terlalu mudah" dan
 * "sulit" adalah catatan untuk tahun depan, bukan kesalahan yang harus
 * diperbaiki sekarang.
 */

type Baris = {
    butir_id: number;
    nomor: number;
    judul: string | null;
    soal?: string | null;
    opsi?: Record<string, string>;
    kunci?: string | null;
    kunci_opsi?: string[];
    jenis: string;
    jenis_label: string;
    bobot: number;
    dijawab: number | null;
    benar: number | null;
    salah: number | null;
    persen_benar: number | null;
    daya_beda: number | null;
    putusan: string | null;
    putusan_nada: string | null;
    penjelasan?: string;
    rata_durasi_detik?: number | null;
    kuadran?: string | null;
    opsi_mati?: string[];
};

type KemiripanKursi = {
    ruang: string;
    kursi_a: number;
    nama_a: string;
    kursi_b: number;
    nama_b: string;
    salah_sama: number;
};

type Props = {
    ujian: {
        id: number;
        judul: string;
        kode: string | null;
        mapel: string | null;
        event: string | null;
        kelas_label?: string | null;
    };
    baris: Baris[];
    ada_analisis: boolean;
    kemiripan_kursi?: KemiripanKursi[];
    ambang: {
        mudah: number;
        sulit: number;
        daya_beda: number;
        minimal_peserta: number;
    };
    filter?: {
        kelas: string;
    };
    kelas?: { id: string; label: string }[];
};

export default function AnalisisUjian({
    ujian,
    baris,
    ada_analisis,
    kemiripan_kursi = [],
    ambang,
    filter = { kelas: '' },
    kelas = [],
}: Props) {
    const [kirim, setKirim] = useState(false);
    const [butirTerpilih, setButirTerpilih] = useState<Baris | null>(null);

    const pilihKelas = (nilai: string | null) => {
        router.get(
            `/guru/analisis/${ujian.id}`,
            nilai ? { kelas: nilai } : {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const urlUnduh = filter.kelas
        ? `/guru/analisis/${ujian.id}/unduh?kelas=${encodeURIComponent(filter.kelas)}`
        : `/guru/analisis/${ujian.id}/unduh`;

    /**
     * Butir dengan daya beda negatif - satu-satunya yang diberi kotak merah.
     *
     * Yang DIBACA adalah `putusan` dari `QuestionAnalysis::putuskan()`, bukan
     * perbandingan ulang di sini: urutan keputusannya (negatif lebih dulu,
     * baru kesukaran) adalah aturan yang sudah ditegakkan di satu tempat, dan
     * menghitungnya lagi di peramban berarti dua salinan yang bisa berbeda.
     */
    const bermasalah = baris.filter(
        (b) => b.putusan === 'periksa kunci' || (b.daya_beda !== null && b.daya_beda < 0),
    );

    const hitungUlang = () => {
        if (kirim) {
            return;
        }

        setKirim(true);

        router.post(
            `/guru/analisis/${ujian.id}/hitung-ulang`,
            {},
            { onFinish: () => setKirim(false), preserveScroll: true },
        );
    };

    return (
        <GuruLayout
            judul="Analisis butir"
            breadcrumb={`Analisis · ${ujian.mapel ?? ujian.judul}`}
            aksi={
                <>
                    <span className="self-center text-[11px] text-ink-3">setelah ujian</span>
                    <Link
                        href={`/guru/nilai/${ujian.id}`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Nilai &amp; Jawaban Siswa
                    </Link>
                    <a
                        href={urlUnduh}
                        target="_blank"
                        rel="noreferrer"
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh PDF Analisis
                    </a>
                    <Tombol onClick={hitungUlang} disabled={kirim}>
                        {kirim ? 'Menghitung…' : 'Hitung ulang'}
                    </Tombol>
                </>
            }
        >
            <Head title={`Analisis · ${ujian.judul}`} />

            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs text-ink-3">
                    {[
                        ujian.mapel,
                        ujian.event,
                        ujian.kode,
                        ujian.kelas_label ? `Kelas: ${ujian.kelas_label}` : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>

                {kelas.length > 0 && (
                    <div className="w-56">
                        <PilihCari
                            label=""
                            nilai={filter.kelas || null}
                            pilihan={kelas}
                            padaPilih={pilihKelas}
                            izinkanKosong
                            labelKosong="Semua kelas yang diampu"
                            placeholder="Semua kelas yang diampu"
                        />

            {butirTerpilih && (
                <div className="mt-4">
                    <Kotak
                        judul={`Detail Soal No. ${butirTerpilih.nomor} · ${butirTerpilih.jenis_label}`}
                        aksi={
                            <Tombol nada="sek" onClick={() => setButirTerpilih(null)}>
                                Tutup
                            </Tombol>
                        }
                    >
                        <div className="space-y-3 text-sm text-ink">
                            {butirTerpilih.soal ? (
                                <div
                                    className="prose prose-sm max-w-none text-ink"
                                    dangerouslySetInnerHTML={{ __html: butirTerpilih.soal }}
                                />
                            ) : (
                                <p className="text-ink-3">Teks soal tidak tersedia.</p>
                            )}

                            {butirTerpilih.opsi && Object.keys(butirTerpilih.opsi).length > 0 && (
                                <div className="space-y-1 rounded-wf border border-line bg-surface-2/40 p-2.5 text-xs">
                                    {Object.entries(butirTerpilih.opsi).map(([k, v]) => {
                                        const adalahKunci =
                                            (butirTerpilih.kunci_opsi ?? []).includes(k) ||
                                            butirTerpilih.kunci === k;

                                        return (
                                            <div
                                                key={k}
                                                className={`flex gap-2 rounded px-2 py-1 ${
                                                    adalahKunci
                                                        ? 'bg-ok-bg font-medium text-ok'
                                                        : 'text-ink-2'
                                                }`}
                                            >
                                                <span className="font-mono font-semibold">{k}.</span>
                                                <span
                                                    className="min-w-0 flex-1"
                                                    dangerouslySetInnerHTML={{ __html: v }}
                                                />
                                                {adalahKunci && (
                                                    <span className="shrink-0 text-[10px] font-semibold uppercase">
                                                        Kunci
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}

                            {butirTerpilih.kunci && (
                                <p className="text-xs text-ink-2">
                                    Kunci jawaban:{' '}
                                    <strong className="font-mono text-ink">
                                        {butirTerpilih.kunci}
                                    </strong>
                                </p>
                            )}

                            {butirTerpilih.penjelasan && (
                                <div className="rounded-wf border border-line bg-surface-2/60 p-2.5 text-xs leading-relaxed text-ink-2">
                                    <strong className="text-ink">Analisis putusan: </strong>
                                    {butirTerpilih.penjelasan}
                                </div>
                            )}
                        </div>
                    </Kotak>
                </div>
            )}
                    </div>
                )}
            </div>

            {!ada_analisis && (
                <div className="mb-3">
                    <Inbox>
                        Ujian ini belum pernah dianalisis. Tombol <strong>Hitung ulang</strong>{' '}
                        menghitungnya sekarang. Hitung hanya setelah seluruh kelas mengumpulkan,
                        karena daya beda yang dihitung dari separuh kelas adalah angka yang salah.
                    </Inbox>
                </div>
            )}

            {bermasalah.length > 0 && (
                <div className="mb-3">
                    <Peringatan>
                        {bermasalah.length === 1 ? (
                            <>
                                Butir <strong>{bermasalah[0].nomor}</strong> punya daya beda
                                negatif: siswa yang nilainya tinggi justru lebih banyak menjawab
                                salah. Biasanya tanda kunci jawaban tertukar.
                            </>
                        ) : (
                            <>
                                <strong>{bermasalah.length} butir</strong> punya daya beda negatif
                                atau kunci yang patut diperiksa. Siswa bernilai tinggi justru lebih
                                banyak menjawab salah, dan biasanya tanda kunci jawabannya tertukar.
                                Butirnya: {bermasalah.map((b) => b.nomor).join(', ')}.
                            </>
                        )}
                    </Peringatan>
                </div>
            )}

            <Tabel<Baris>
                hal={{ data: baris, total: baris.length }}
                kunci={(b) => b.butir_id}
                kosong="Ujian ini belum punya butir."
                kolom={[
                    {
                        judul: 'No',
                        kelas: 'w-12',
                        render: (b) => (
                            <span className="font-mono text-xs text-ink-2">{b.nomor}</span>
                        ),
                    },
                    {
                        judul: 'Soal',
                        render: (b) => {
                            const ringkas = b.soal ? stripHtml(b.soal) : null;

                            return (
                                <div className="min-w-0 max-w-md space-y-1">
                                    <p className="line-clamp-2 text-sm text-ink">
                                        {ringkas || b.judul || 'Tanpa teks soal'}
                                    </p>
                                    <div className="flex flex-wrap items-center gap-2 text-[11px] text-ink-3">
                                        <span>
                                            {b.jenis_label} · bobot {b.bobot}
                                        </span>
                                        {b.kunci && (
                                            <span className="font-mono text-ink-2">
                                                Kunci: {b.kunci}
                                            </span>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setButirTerpilih(
                                                    butirTerpilih?.butir_id === b.butir_id
                                                        ? null
                                                        : b,
                                                )
                                            }
                                            className="font-medium text-accent hover:underline"
                                        >
                                            {butirTerpilih?.butir_id === b.butir_id
                                                ? 'Tutup soal'
                                                : 'Lihat soal'}
                                        </button>
                                    </div>
                                </div>
                            );
                        },
                    },
                    {
                        judul: 'Dijawab',
                        kelas: 'w-20 text-right',
                        render: (b) => (
                            <span className="font-mono text-xs text-ink-2">
                                {b.dijawab ?? '—'}
                            </span>
                        ),
                    },
                    {
                        judul: 'Benar',
                        kelas: 'w-20 text-right',
                        render: (b) => (
                            <span className="font-mono text-xs text-ink-2">
                                {formatPersen(b.persen_benar)}
                            </span>
                        ),
                    },
                    {
                        judul: 'Daya beda',
                        kelas: 'w-24 text-right',
                        render: (b) => (
                            <span
                                className={
                                    'font-mono text-xs ' +
                                    (b.daya_beda !== null && b.daya_beda < 0
                                        ? 'text-bad'
                                        : 'text-ink-2')
                                }
                                // Null saat kelompok atas/bawah tidak cukup
                                // besar. Nol akan terbaca sebagai "tidak
                                // membedakan sama sekali", dan itu putusan
                                // yang berbeda - lihat PenghitungAnalisis.
                                title={
                                    b.daya_beda === null
                                        ? `Belum bisa dihitung. Butuh minimal ${ambang.minimal_peserta} peserta`
                                        : undefined
                                }
                            >
                                {formatDayaBeda(b.daya_beda)}
                            </span>
                        ),
                    },
                    {
                        judul: 'Putusan & penjelasan',
                        kelas: 'min-w-64',
                        render: (b) => (
                            <div className="space-y-1">
                                <div>
                                    {b.putusan === null ? (
                                        <Chip nada="mute">belum dihitung</Chip>
                                    ) : (
                                        <Chip nada={nadaPutusan(b.putusan_nada)}>{b.putusan}</Chip>
                                    )}
                                </div>
                                {b.penjelasan && (
                                    <p className="text-[11px] leading-relaxed text-ink-2">
                                        {b.penjelasan}
                                    </p>
                                )}
                            </div>
                        ),
                    },
                    {
                        judul: 'Telemetri',
                        kelas: 'w-44',
                        render: (b) => (
                            <div className="space-y-0.5 text-[11px] text-ink-2">
                                <div>
                                    {b.rata_durasi_detik != null ? `${b.rata_durasi_detik} dtk` : '—'}
                                    {b.kuadran ? ` · ${b.kuadran}` : ''}
                                </div>
                                {b.opsi_mati && b.opsi_mati.length > 0 && (
                                    <div className="text-[10px] text-warn">
                                        Opsi mati: {b.opsi_mati.join(', ')}
                                    </div>
                                )}
                            </div>
                        ),
                    },
                ]}
            />

            {butirTerpilih && (
                <div className="mt-4">
                    <Kotak
                        judul={`Detail Soal No. ${butirTerpilih.nomor} · ${butirTerpilih.jenis_label}`}
                        aksi={
                            <Tombol nada="sek" onClick={() => setButirTerpilih(null)}>
                                Tutup
                            </Tombol>
                        }
                    >
                        <div className="space-y-3 text-sm text-ink">
                            {butirTerpilih.soal ? (
                                <div
                                    className="prose prose-sm max-w-none text-ink"
                                    dangerouslySetInnerHTML={{ __html: butirTerpilih.soal }}
                                />
                            ) : (
                                <p className="text-ink-3">Teks soal tidak tersedia.</p>
                            )}

                            {butirTerpilih.opsi && Object.keys(butirTerpilih.opsi).length > 0 && (
                                <div className="space-y-1 rounded-wf border border-line bg-surface-2/40 p-2.5 text-xs">
                                    {Object.entries(butirTerpilih.opsi).map(([k, v]) => {
                                        const adalahKunci =
                                            (butirTerpilih.kunci_opsi ?? []).includes(k) ||
                                            butirTerpilih.kunci === k;

                                        return (
                                            <div
                                                key={k}
                                                className={`flex gap-2 rounded px-2 py-1 ${
                                                    adalahKunci
                                                        ? 'bg-ok-bg font-medium text-ok'
                                                        : 'text-ink-2'
                                                }`}
                                            >
                                                <span className="font-mono font-semibold">{k}.</span>
                                                <span
                                                    className="min-w-0 flex-1"
                                                    dangerouslySetInnerHTML={{ __html: v }}
                                                />
                                                {adalahKunci && (
                                                    <span className="shrink-0 text-[10px] font-semibold uppercase">
                                                        Kunci
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}

                            {butirTerpilih.kunci && (
                                <p className="text-xs text-ink-2">
                                    Kunci jawaban:{' '}
                                    <strong className="font-mono text-ink">
                                        {butirTerpilih.kunci}
                                    </strong>
                                </p>
                            )}

                            {butirTerpilih.penjelasan && (
                                <div className="rounded-wf border border-line bg-surface-2/60 p-2.5 text-xs leading-relaxed text-ink-2">
                                    <strong className="text-ink">Analisis putusan: </strong>
                                    {butirTerpilih.penjelasan}
                                </div>
                            )}
                        </div>
                    </Kotak>
                </div>
            )}

            {kemiripan_kursi.length > 0 && (
                <div className="mt-4 rounded-wf border border-warn bg-surface p-3">
                    <p className="text-xs font-semibold text-ink">
                        Korelasi Jawaban Salah Berdekatan (Denah Kursi)
                    </p>
                    <p className="mt-0.5 text-[11px] text-ink-3">
                        Pasangan kursi bersebelahan dengan minimal 3 jawaban salah yang identik.
                    </p>
                    <div className="mt-2 space-y-1.5">
                        {kemiripan_kursi.map((k, i) => (
                            <div
                                key={`${k.ruang}-${k.kursi_a}-${k.kursi_b}-${i}`}
                                className="flex items-center justify-between rounded-wf border border-line bg-surface-2 px-2.5 py-1.5 text-xs"
                            >
                                <span>
                                    <strong className="font-mono">{k.ruang}</strong> · Kursi {k.kursi_a} ({k.nama_a}) & Kursi {k.kursi_b} ({k.nama_b})
                                </span>
                                <Chip nada="warn">{k.salah_sama} salah identik</Chip>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <div className="mt-4 rounded-wf border border-line bg-surface-2/40 p-3 text-[11px] leading-relaxed text-ink-2">
                <p className="mb-1.5 font-semibold text-ink">Panduan Putusan Analisis Butir</p>
                <ul className="grid gap-1 sm:grid-cols-2">
                    <li>
                        <strong className="text-ok">baik</strong>: Tingkat benar antara{' '}
                        {ambang.sulit}%–{ambang.mudah}% dan daya beda ≥{' '}
                        {formatDayaBeda(ambang.daya_beda)}. Soal efektif membedakan pemahaman
                        siswa.
                    </li>
                    <li>
                        <strong className="text-bad">periksa kunci</strong>: Daya beda negatif (&lt;
                        0) atau di bawah {formatDayaBeda(ambang.daya_beda)}. Siswa nilai tinggi
                        banyak yang salah—biasanya kunci jawaban tertukar atau soal ambigu.
                    </li>
                    <li>
                        <strong className="text-info">terlalu mudah</strong>: Tingkat benar di atas{' '}
                        {ambang.mudah}% (hampir semua siswa menjawab benar).
                    </li>
                    <li>
                        <strong className="text-warn">sulit</strong>: Tingkat benar di bawah{' '}
                        {ambang.sulit}% (mayoritas siswa gagal menjawab benar).
                    </li>
                </ul>
                <p className="mt-1.5 text-ink-3">
                    Catatan: Daya beda hanya dihitung jika jumlah peserta minimal{' '}
                    {ambang.minimal_peserta} siswa.
                </p>
            </div>
        </GuruLayout>
    );
}

function stripHtml(html: string): string {
    return html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
}

/**
 * Nada dari `QuestionAnalysis::nada()`.
 *
 * Nilainya adalah string bebas dari server, sehingga peta ini wajib punya
 * cabang default - dan defaultnya `mute`, bukan `bad`. Putusan yang tidak
 * dikenal bukan alasan menuduh soal itu bermasalah.
 */
function nadaPutusan(nada: string | null): 'ok' | 'warn' | 'bad' | 'info' | 'mute' {
    switch (nada) {
        case 'ok':
        case 'warn':
        case 'bad':
        case 'info':
            return nada;
        default:
            return 'mute';
    }
}
