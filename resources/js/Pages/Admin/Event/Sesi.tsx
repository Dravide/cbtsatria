import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { konfirmasi, tanyaTeks } from '@/Components/dialog';
import {
    Baris,
    JadwalEvent,
    KPI,
    KandidatSusulan,
    PemilihEvent,
    RuangEvent,
    TemuanJadwal,
    Ujian,
    ValidasiItem,
    ValidasiStrip,
} from '@/Components/JadwalKomponen';
import {
    Chip,
    Field,
    Inbox,
    Kotak,
    Peringatan,
    Tombol,
    kelasInput,
    nadaStatus,
} from '@/Components/ui';

type RingkasanTingkatSusulan = {
    tingkat: number;
    label: string;
    total: number;
    sudah_mengerjakan: number;
    belum_mengerjakan: number;
};

type Props = {
    event: JadwalEvent;
    ujian_aktif: Ujian;
    baris: Baris[];
    temuan: TemuanJadwal[];
    validasi: ValidasiItem[];
    ruang: RuangEvent[];
    susulan_kandidat: Record<number, KandidatSusulan[]>;
    susulan_tingkat: Record<number, RingkasanTingkatSusulan[]>;
    angka: { ujian: number; sesi: number; konflik: number; belum_ditempatkan: number };
};

export default function EventSesi({
    event,
    ujian_aktif,
    baris,
    temuan,
    validasi,
    ruang,
    susulan_kandidat,
    susulan_tingkat,
    angka,
}: Props) {
    const [panelSesi, setPanelSesi] = useState(false);
    const [panelGelombang, setPanelGelombang] = useState(false);
    const [panelSusulan, setPanelSusulan] = useState(false);
    const [sesiDiubah, setSesiDiubah] = useState<Baris | null>(null);
    const [susulanDiisi, setSusulanDiisi] = useState<Baris | null>(null);
    const [resetSusulanDiisi, setResetSusulanDiisi] = useState<Baris | null>(null);

    const [saringStatus, setSaringStatus] = useState('semua');
    const [cari, setCari] = useState('');
    const [terbuka, setTerbuka] = useState<number | null>(null);

    const jalur = `/admin/events/${event.id}`;
    const barisBentrok = temuan.filter((t) => t.sesi_id !== null).length;

    const sesiUtama = baris.filter((b) => !b.susulan);
    const ruangAktif = ruang.filter((r) => r.status === 'aktif');
    const petaPemilikRuang = new Map<number, string[]>();

    for (const s of sesiUtama) {
        for (const idRuang of s.ruang_id) {
            const daftar = petaPemilikRuang.get(idRuang) ?? [];
            daftar.push(s.label);
            petaPemilikRuang.set(idRuang, daftar);
        }
    }

    const kodeRuangById = new Map(ruang.map((r) => [r.id, r.kode ?? `R-${r.id}`]));
    const ruangGanda = [...petaPemilikRuang.entries()]
        .filter(([, pemilik]) => pemilik.length > 1)
        .map(([idRuang, pemilik]) => `${kodeRuangById.get(idRuang) ?? `R-${idRuang}`} (${pemilik.join(', ')})`);
    const ruangBelumMasuk = ruangAktif.filter((r) => !petaPemilikRuang.has(r.id));

    const sesiSumberGelombang = sesiUtama.length === 1 ? sesiUtama[0] : undefined;
    const jumlahRuangGelombang =
        sesiSumberGelombang && sesiSumberGelombang.ruang_id.length > 0
            ? sesiSumberGelombang.ruang_id.length
            : ruangAktif.length;
    const sudahBergelombang =
        (sesiSumberGelombang?.gelombang?.length ?? 0) > 1;
    const bisaBagiGelombang =
        sesiUtama.length <= 1 &&
        jumlahRuangGelombang >= 2 &&
        (sesiSumberGelombang === undefined ||
            sesiSumberGelombang.status === 'draft' ||
            sesiSumberGelombang.status === 'siap');

    const pemilikLainUntuk = (excludeSesiId?: number) => {
        const hasil = new Map<number, string[]>();

        for (const s of sesiUtama) {
            if (excludeSesiId !== undefined && s.id === excludeSesiId) {
                continue;
            }

            for (const idRuang of s.ruang_id) {
                const daftar = hasil.get(idRuang) ?? [];
                daftar.push(s.label);
                hasil.set(idRuang, daftar);
            }
        }

        return hasil;
    };

    const tersaring = baris.filter((b) => {
        if (saringStatus !== 'semua' && b.status !== saringStatus) {
            return false;
        }
        if (cari.trim() !== '') {
            const q = cari.trim().toLowerCase();
            const teks = `${b.label} ${b.ujian} ${b.ruang_kode.join(' ')}`.toLowerCase();
            if (!teks.includes(q)) {
                return false;
            }
        }

        return true;
    });

    const grup = kelompokkan(tersaring);
    const sesiTampil = tersaring.length;
    const statusAda = [...new Set(baris.map((b) => b.status))].sort();

    return (
        <AdminLayout
            judul={`Sesi · ${ujian_aktif.mapel ?? ujian_aktif.judul}`}
            breadcrumb={`/admin/events · ${event.kode} · ${ujian_aktif.kode}`}
            aksi={
                <>
                    <PemilihEvent event={event} />

                    <Link href={`${jalur}/jadwal`}>
                        <Tombol nada="sek">Kembali ke ujian</Tombol>
                    </Link>

                    <Tombol
                        onClick={() => router.post(`${jalur}/jadwal/deteksi`, {}, { preserveScroll: true })}
                        title="Periksa ulang jadwal dan laporkan hasilnya"
                    >
                        Deteksi konflik
                    </Tombol>

                    <Tombol
                        onClick={() => setPanelSusulan(true)}
                        title="Gelombang pengganti pada ujian ini, di tanggal terpisah"
                    >
                        Tambah sesi susulan
                    </Tombol>

                    {bisaBagiGelombang && (
                        <Tombol
                            onClick={() => setPanelGelombang(true)}
                            title="Atur atau ubah gelombang waktu per kelompok ruang di dalam sesi utama"
                        >
                            {sudahBergelombang ? 'Ubah gelombang' : 'Bagi gelombang'}
                        </Tombol>
                    )}

                    <Tombol nada="pri" onClick={() => setPanelSesi(true)}>
                        Tambah sesi
                    </Tombol>
                </>
            }
        >
            <Head title={`Sesi · ${ujian_aktif.mapel ?? ujian_aktif.judul}`} />

            <div className="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                <KPI label="Sesi ujian ini" nilai={baris.length} />
                <KPI label="Durasi (menit)" nilai={ujian_aktif.durasi} />
                <KPI
                    label="Konflik jadwal"
                    nilai={angka.konflik}
                    nada={angka.konflik > 0 ? 'bad' : 'ok'}
                />
                <KPI
                    label="Belum ditempatkan"
                    nilai={angka.belum_ditempatkan}
                    nada={angka.belum_ditempatkan > 0 ? 'warn' : 'ok'}
                />
            </div>

            <ValidasiStrip validasi={validasi} adaTemuan={temuan.length > 0} />

            {temuan.length > 0 && (
                <div className="mt-2 space-y-2">
                    {temuan.slice(0, 4).map((t, i) => (
                        <div
                            key={`${t.jenis}-${i}`}
                            className="rounded-wf border border-bad/30 bg-bad-bg px-3 py-2.5 text-xs leading-relaxed text-bad"
                        >
                            {t.pesan}
                        </div>
                    ))}
                    {temuan.length > 4 && (
                        <p className="text-xs text-ink-3">
                            +{temuan.length - 4} temuan lain. Perbaiki yang di atas lebih dulu.
                        </p>
                    )}
                </div>
            )}

            {sesiUtama.length > 1 && (
                <div
                    className={
                        'mt-3 rounded-wf border px-3 py-2 text-xs leading-relaxed ' +
                        (ruangGanda.length > 0
                            ? 'border-bad/30 bg-bad-bg text-bad'
                            : ruangBelumMasuk.length > 0
                              ? 'border-warn/30 bg-warn-bg text-warn'
                              : 'border-ok/30 bg-ok-bg text-ok')
                    }
                >
                    {ruangGanda.length > 0 ? (
                        <>
                            <strong>Ruang ganda antar sesi utama:</strong> {ruangGanda.join('; ')}.
                            Pisahkan agar setiap ruang hanya berada di satu gelombang untuk penempatan peserta.
                        </>
                    ) : ruangBelumMasuk.length > 0 ? (
                        <>
                            <strong>Cakupan gelombang belum lengkap:</strong> ruang{' '}
                            {ruangBelumMasuk.map((r) => r.kode ?? `R-${r.id}`).join(', ')} belum
                            terpasang di gelombang mana pun.
                        </>
                    ) : (
                        <>
                            <strong>Cakupan gelombang lengkap ({ruangAktif.length} ruang):</strong> seluruh
                            ruang aktif terpasang di {sesiUtama.length} sesi utama tanpa ruang ganda.
                        </>
                    )}
                </div>
            )}

            {panelSesi && (
                <div className="mt-4">
                    <FormSesi
                        jalur={jalur}
                        ujianAktif={ujian_aktif}
                        ruang={ruang}
                        pemilikRuangLain={pemilikLainUntuk()}
                        padaTutup={() => setPanelSesi(false)}
                    />
                </div>
            )}

            {panelGelombang && (
                <div className="mt-4">
                    <FormGelombang
                        jalur={jalur}
                        ujianAktif={ujian_aktif}
                        ruang={ruang}
                        sesiSumber={sesiSumberGelombang}
                        padaTutup={() => setPanelGelombang(false)}
                    />
                </div>
            )}

            {panelSusulan && (
                <div className="mt-4">
                    <FormSesi
                        jalur={jalur}
                        ujianAktif={ujian_aktif}
                        ruang={ruang}
                        susulan
                        padaTutup={() => setPanelSusulan(false)}
                    />
                </div>
            )}

            {susulanDiisi && (
                <div className="mt-4">
                    <PanelSusulan
                        jalur={jalur}
                        baris={susulanDiisi}
                        kandidat={susulan_kandidat[susulanDiisi.ujian_id] ?? []}
                        padaTutup={() => setSusulanDiisi(null)}
                    />
                </div>
            )}

            {resetSusulanDiisi && (
                <div className="mt-4">
                    <PanelResetSusulanTingkat
                        jalur={jalur}
                        baris={resetSusulanDiisi}
                        tingkat={susulan_tingkat[resetSusulanDiisi.ujian_id] ?? []}
                        padaTutup={() => setResetSusulanDiisi(null)}
                    />
                </div>
            )}

            {sesiDiubah && (
                <div className="mt-4">
                    <FormSesi
                        jalur={jalur}
                        ujianAktif={ujian_aktif}
                        ruang={ruang}
                        sesiAwal={sesiDiubah}
                        pemilikRuangLain={pemilikLainUntuk(sesiDiubah.id)}
                        padaTutup={() => setSesiDiubah(null)}
                    />
                </div>
            )}

            {baris.length > 1 && (
                <div className="mt-4 flex flex-wrap items-center gap-2 rounded-wf border border-line bg-surface px-3 py-2">
                    <input
                        value={cari}
                        onChange={(e) => setCari(e.target.value)}
                        placeholder="Cari sesi atau ruang"
                        className="min-w-0 flex-1 rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink outline-none placeholder:text-ink-3 focus:border-accent focus:ring-2 focus:ring-accent/15 sm:max-w-xs"
                    />

                    <select
                        value={saringStatus}
                        onChange={(e) => setSaringStatus(e.target.value)}
                        className="rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink outline-none focus:border-accent"
                        aria-label="Saring menurut status"
                    >
                        <option value="semua">Semua status</option>
                        {statusAda.map((s) => (
                            <option key={s} value={s}>
                                {labelStatus(s)}
                            </option>
                        ))}
                    </select>

                    {(cari !== '' || saringStatus !== 'semua') && (
                        <button
                            type="button"
                            onClick={() => {
                                setCari('');
                                setSaringStatus('semua');
                            }}
                            className="text-xs text-ink-3 underline-offset-2 hover:text-ink hover:underline"
                        >
                            Bersihkan
                        </button>
                    )}

                    <span className="ml-auto text-[11px] text-ink-3">
                        {sesiTampil === baris.length
                            ? `${baris.length} sesi`
                            : `${sesiTampil} dari ${baris.length} sesi`}
                    </span>
                </div>
            )}

            <div className="mt-3 overflow-hidden rounded-wf border border-line bg-surface">
                {baris.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-ink-3">
                        Belum ada sesi untuk ujian ini. Tekan <em>Tambah sesi</em> untuk menjadwalkannya.
                    </p>
                ) : grup.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-ink-3">
                        Tidak ada sesi yang cocok dengan penyaring ini.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[44rem] text-sm">
                            <thead>
                                <tr className="border-b border-line bg-surface-2/50 text-left">
                                    {['Ujian', 'Ruang', 'Peserta', 'Status', ''].map((h, i) => (
                                        <th
                                            key={h || i}
                                            className={
                                                'px-3 py-2 text-[11px] font-medium text-ink-3 ' +
                                                ['', 'w-32', 'w-20', 'w-28', 'w-16'][i]
                                            }
                                        >
                                            {h}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            {grup.map((g) => (
                                <tbody key={g.kunci}>
                                    <tr className="border-b border-line bg-surface-2/30">
                                        <td colSpan={5} className="px-3 py-1.5">
                                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                                {g.label && (
                                                    <span className="text-xs font-medium text-ink">
                                                        {g.label}
                                                    </span>
                                                )}
                                                <span className="font-mono text-xs font-medium text-ink">
                                                    {g.tanggal ?? '—'}
                                                </span>
                                                <span className="font-mono text-xs text-ink-2">
                                                    {g.jam ?? '—'}
                                                    {g.selesai && (
                                                        <span className="text-ink-3"> – {g.selesai}</span>
                                                    )}
                                                </span>
                                                <span className="text-[11px] text-ink-3">
                                                    {g.sesi.length} sesi · {g.peserta} peserta
                                                </span>
                                                {g.konflik > 0 && (
                                                    <Chip nada="warn">{g.konflik} peringatan</Chip>
                                                )}
                                                {!g.final && <Chip nada="mute">belum lengkap</Chip>}
                                            </div>
                                        </td>
                                    </tr>

                                    {g.sesi.map((b) => (
                                        <BarisSesi
                                            key={b.id}
                                            jalur={jalur}
                                            baris={b}
                                            terbuka={terbuka === b.id}
                                            bisaGelombang={bisaBagiGelombang && !b.susulan}
                                            padaBuka={() =>
                                                setTerbuka(terbuka === b.id ? null : b.id)
                                            }
                                            padaUbah={setSesiDiubah}
                                            padaGelombang={() => setPanelGelombang(true)}
                                            padaSusulan={setSusulanDiisi}
                                            padaResetSusulan={setResetSusulanDiisi}
                                        />
                                    ))}
                                </tbody>
                            ))}
                        </table>
                    </div>
                )}
            </div>

            {barisBentrok > 0 && (
                <p className="mt-2 text-xs text-ink-3">
                    {barisBentrok} sesi bertanda <span className="text-warn">peringatan</span>.
                    Tekan <em>Rincian</em> pada barisnya untuk melihat penyebabnya.
                </p>
            )}

            <div className="mt-3">
                <Inbox>
                    Tanggal dan jam di tabel ini adalah jendela sesinya, bukan durasi ujiannya.
                    Sesi yang selesai tepat ketika sesi berikutnya dibuka{' '}
                    <strong>tidak dihitung bentrok</strong>.
                </Inbox>
            </div>
        </AdminLayout>
    );
}

type Grup = {
    kunci: string;
    label: string | null;
    tanggal: string | null;
    jam: string | null;
    selesai: string | null;
    sesi: Baris[];
    konflik: number;
    peserta: number;
    final: boolean;
};

function kelompokkan(baris: Baris[]): Grup[] {
    const peta = new Map<string, Grup>();

    for (const b of baris) {
        const kunci = `${b.tanggal ?? '—'}|${b.jam ?? '—'}|${b.label}`;
        let g = peta.get(kunci);

        if (g === undefined) {
            g = {
                kunci,
                label: b.label,
                tanggal: b.tanggal,
                jam: b.jam,
                selesai: b.selesai,
                sesi: [],
                konflik: 0,
                peserta: 0,
                final: true,
            };
            peta.set(kunci, g);
        }

        g.sesi.push(b);
        g.konflik += b.bentrok.length > 0 ? 1 : 0;
        g.peserta += b.peserta;

        if (b.status !== 'selesai' && b.status !== 'batal') {
            g.final = false;
        }
    }

    return [...peta.values()];
}

function BarisSesi({
    jalur,
    baris,
    terbuka,
    bisaGelombang,
    padaBuka,
    padaUbah,
    padaGelombang,
    padaSusulan,
    padaResetSusulan,
}: {
    jalur: string;
    baris: Baris;
    terbuka: boolean;
    bisaGelombang: boolean;
    padaBuka: () => void;
    padaUbah: (baris: Baris) => void;
    padaGelombang: () => void;
    padaSusulan: (baris: Baris) => void;
    padaResetSusulan: (baris: Baris) => void;
}) {
    const final = baris.status === 'selesai' || baris.status === 'batal';

    const bagianUjian = baris.ujian.split(/\s*·\s*/);
    const judulUjian = bagianUjian[0] ?? baris.ujian;
    const sasaranUjian = bagianUjian.length > 1 ? bagianUjian.slice(1).join(' · ') : null;
    const daftarKelas =
        sasaranUjian && sasaranUjian !== 'semua kelas'
            ? sasaranUjian.split(/\s*,\s*/).filter(Boolean)
            : [];
    const ringkasKelas =
        daftarKelas.length > 3
            ? `${daftarKelas.slice(0, 3).join(', ')} +${daftarKelas.length - 3} kelas`
            : sasaranUjian;

    const ringkasRuang =
        baris.ruang_kode.length > 3
            ? `${baris.ruang_kode.slice(0, 3).join(', ')} +${baris.ruang_kode.length - 3} ruang`
            : baris.ruang_kode.join(', ');

    return (
        <>
            <tr className="border-b border-line last:border-0 align-top">
                <td className="px-3 py-2">
                    <span className="text-sm text-ink">{judulUjian}</span>
                    {sasaranUjian === 'semua kelas' && (
                        <span className="ml-1.5 text-[11px] text-ink-3">semua kelas</span>
                    )}
                    {sasaranUjian && sasaranUjian !== 'semua kelas' && (
                        <span
                            className="ml-1.5 text-[11px] text-ink-3"
                            title={daftarKelas.length > 3 ? sasaranUjian : undefined}
                        >
                            &middot; {ringkasKelas}
                        </span>
                    )}
                    {baris.susulan && (
                        <span className="ml-1.5">
                            <Chip nada="info">susulan</Chip>
                        </span>
                    )}
                    {baris.gelombang && baris.gelombang.length > 1 && (
                        <>
                            <span className="ml-1.5">
                                <Chip nada="info">{baris.gelombang.length} gelombang</Chip>
                            </span>
                            <div className="mt-1 flex flex-wrap gap-x-2.5 gap-y-0.5 text-[11px] text-ink-3">
                                {baris.gelombang.map((g) => {
                                    const rentangRuang =
                                        g.ruang_awal && g.ruang_akhir && g.ruang_awal !== g.ruang_akhir
                                            ? `${g.ruang_awal}..${g.ruang_akhir}`
                                            : (g.ruang_awal ?? `${g.jumlah_ruang} rg`);

                                    return (
                                        <span key={g.nomor} className="font-mono">
                                            Gel.{g.nomor} {g.mulai ?? '—'} ({rentangRuang})
                                        </span>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </td>

                <td className="px-3 py-2">
                    {baris.bentrok.length > 0 ? (
                        <span className="flex items-center gap-2">
                            <Chip nada="warn">peringatan</Chip>
                            <span className="font-mono text-[11px] text-ink-3">
                                {baris.ruang} ruang
                            </span>
                        </span>
                    ) : (
                        <span
                            className="font-mono text-xs text-ink-2"
                            title={
                                baris.ruang_kode.length > 3
                                    ? baris.ruang_kode.join(', ')
                                    : undefined
                            }
                        >
                            {baris.ruang_kode.length > 0 ? ringkasRuang : '—'}
                        </span>
                    )}
                </td>

                <td className="px-3 py-2">
                    <span className="font-mono text-xs text-ink-2">{baris.peserta}</span>
                </td>

                <td className="px-3 py-2">
                    <span
                        title={
                            baris.alasan_batal ??
                            (baris.status === 'batal' ? 'Dibatalkan tanpa keterangan.' : undefined)
                        }
                    >
                        <Chip nada={nadaStatus(baris.status)}>{baris.status_label}</Chip>
                    </span>
                </td>

                <td className="px-3 py-2">
                    <div className="flex justify-end gap-1.5">
                        <LangkahBerikut jalur={jalur} baris={baris} />
                        <AksiLainnya
                            jalur={jalur}
                            baris={baris}
                            final={final}
                            terbuka={terbuka}
                            bisaGelombang={bisaGelombang}
                            padaBuka={padaBuka}
                            padaUbah={padaUbah}
                            padaGelombang={padaGelombang}
                            padaSusulan={padaSusulan}
                            padaResetSusulan={padaResetSusulan}
                        />
                    </div>
                </td>
            </tr>

            {terbuka && (
                <tr className="border-b border-line bg-surface-2/20 last:border-0">
                    <td colSpan={5} className="px-3 py-2">
                        <div className="space-y-1 text-xs leading-relaxed">
                            {baris.bentrok.length > 0 ? (
                                baris.bentrok.map((t, i) => (
                                    <p key={i} className="text-warn">
                                        <span className="font-medium">{t.jenis}</span> {t.pesan}
                                    </p>
                                ))
                            ) : (
                                <p className="text-ok">Tidak ada konflik pada sesi ini.</p>
                            )}

                            {baris.alasan_batal && (
                                <p className="text-ink-2">
                                    <span className="font-medium">Dibatalkan:</span>{' '}
                                    {baris.alasan_batal}
                                    {baris.dibatalkan_pada && (
                                        <span className="text-ink-3">
                                            {' '}
                                            · {baris.dibatalkan_pada.slice(0, 16).replace('T', ' ')}
                                        </span>
                                    )}
                                </p>
                            )}

                            <p className="text-ink-3">
                                Ruang:{' '}
                                {baris.ruang_kode.length > 0 ? baris.ruang_kode.join(', ') : 'belum ada'}
                                {' · '}Peserta: {baris.peserta}
                            </p>

                            {baris.gelombang && baris.gelombang.length > 1 && (
                                <div className="mt-1.5 flex flex-wrap items-center justify-between gap-2 rounded-wf border border-line bg-surface px-2.5 py-2">
                                    <div className="space-y-0.5">
                                        <p className="font-medium text-ink">
                                            Jadwal gelombang dalam sesi ini:
                                        </p>
                                        <div className="flex flex-wrap gap-x-3 gap-y-1 font-mono text-[11px] text-ink-2">
                                            {baris.gelombang.map((g) => (
                                                <span key={g.nomor}>
                                                    Gel. {g.nomor}: {g.mulai ?? '—'}–{g.selesai ?? '—'} (
                                                    {g.ruang_awal && g.ruang_akhir && g.ruang_awal !== g.ruang_akhir
                                                        ? `${g.ruang_awal} s.d. ${g.ruang_akhir}`
                                                        : (g.ruang_awal ?? `${g.jumlah_ruang} ruang`)}
                                                    )
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                    {(baris.status === 'draft' || baris.status === 'siap') && (
                                        <div className="flex flex-wrap gap-1.5">
                                            {bisaGelombang && (
                                                <Tombol nada="sek" onClick={padaGelombang}>
                                                    Ubah gelombang
                                                </Tombol>
                                            )}
                                            <Tombol
                                                nada="sek"
                                                onClick={() =>
                                                    router.delete(
                                                        `${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/gelombang`,
                                                        { preserveScroll: true },
                                                    )
                                                }
                                            >
                                                Reset gelombang
                                            </Tombol>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </td>
                </tr>
            )}
        </>
    );
}

function LangkahBerikut({ jalur, baris }: { jalur: string; baris: Baris }) {
    const kirim = (aksi: string) =>
        router.post(`${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/${aksi}`, {}, { preserveScroll: true });

    if (baris.status === 'draft') {
        return (
            <Tombol nada="sek" onClick={() => kirim('siapkan')}>
                Siapkan
            </Tombol>
        );
    }

    if (baris.status === 'siap') {
        return (
            <Tombol nada="pri" onClick={() => kirim('mulai')}>
                Buka
            </Tombol>
        );
    }

    if (baris.status === 'berjalan') {
        return (
            <Tombol
                nada="bahaya"
                onClick={async () => {
                    const setuju = await konfirmasi({
                        judul: `Tutup ${baris.label}?`,
                        pesan: 'Siswa yang masih mengerjakan akan diselesaikan otomatis.',
                        labelYa: 'Tutup sesi',
                        nada: 'bahaya',
                    });

                    if (setuju) {
                        kirim('tutup');
                    }
                }}
            >
                Tutup
            </Tombol>
        );
    }

    return null;
}

function AksiLainnya({
    jalur,
    baris,
    final,
    terbuka,
    bisaGelombang,
    padaBuka,
    padaUbah,
    padaGelombang,
    padaSusulan,
    padaResetSusulan,
}: {
    jalur: string;
    baris: Baris;
    final: boolean;
    terbuka: boolean;
    bisaGelombang: boolean;
    padaBuka: () => void;
    padaUbah: (baris: Baris) => void;
    padaGelombang: () => void;
    padaSusulan: (baris: Baris) => void;
    padaResetSusulan: (baris: Baris) => void;
}) {
    const [menuTerbuka, setMenuTerbuka] = useState(false);
    const [posisi, setPosisi] = useState<{
        right: number;
        top?: number;
        bottom?: number;
    }>({ right: 0, top: 0 });
    const tombolRef = useRef<HTMLButtonElement>(null);
    const menuRef = useRef<HTMLDivElement>(null);

    const bukaMenu = () => {
        if (menuTerbuka) {
            setMenuTerbuka(false);

            return;
        }

        const rect = tombolRef.current?.getBoundingClientRect();

        if (rect) {
            const ruangBawah = window.innerHeight - rect.bottom;
            const keAtas = ruangBawah < 190 && rect.top > 190;

            setPosisi({
                right: Math.max(8, window.innerWidth - rect.right),
                ...(keAtas
                    ? { bottom: window.innerHeight - rect.top + 4 }
                    : { top: rect.bottom + 4 }),
            });
        }

        setMenuTerbuka(true);
    };

    useEffect(() => {
        if (!menuTerbuka) {
            return;
        }

        const tutupKlik = (e: MouseEvent) => {
            const target = e.target as Node;

            if (
                !menuRef.current?.contains(target) &&
                !tombolRef.current?.contains(target)
            ) {
                setMenuTerbuka(false);
            }
        };

        const tutupEsc = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                setMenuTerbuka(false);
            }
        };

        const tutupGulir = () => setMenuTerbuka(false);

        document.addEventListener('mousedown', tutupKlik);
        document.addEventListener('keydown', tutupEsc);
        window.addEventListener('scroll', tutupGulir, true);

        return () => {
            document.removeEventListener('mousedown', tutupKlik);
            document.removeEventListener('keydown', tutupEsc);
            window.removeEventListener('scroll', tutupGulir, true);
        };
    }, [menuTerbuka]);

    return (
        <div className="relative">
            <button
                ref={tombolRef}
                type="button"
                onClick={bukaMenu}
                aria-expanded={menuTerbuka}
                aria-haspopup="menu"
                className="grid size-8 cursor-pointer place-items-center rounded-wf border border-line text-xs text-ink-2 hover:bg-surface-2 hover:text-ink"
                title="Tindakan lain"
                aria-label="Tindakan lain"
            >
                ⋯
            </button>

            {menuTerbuka && (
                <div
                    ref={menuRef}
                    role="menu"
                    style={posisi}
                    className="fixed z-50 w-44 overflow-hidden rounded-wf border border-line bg-surface shadow-wf"
                >
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => {
                            setMenuTerbuka(false);
                            padaBuka();
                        }}
                        className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink"
                    >
                        {terbuka ? 'Tutup rincian' : 'Rincian'}
                    </button>

                    <button
                        type="button"
                        role="menuitem"
                        disabled={final}
                        title={
                            final
                                ? 'Sesi yang sudah selesai atau batal tidak bisa diubah lagi.'
                                : undefined
                        }
                        onClick={() => {
                            setMenuTerbuka(false);
                            padaUbah(baris);
                        }}
                        className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink disabled:cursor-not-allowed disabled:text-ink-3/50"
                    >
                        Ubah jendela &amp; ruang
                    </button>

                    {bisaGelombang && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                setMenuTerbuka(false);
                                padaGelombang();
                            }}
                            className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink"
                        >
                            {(baris.gelombang?.length ?? 0) > 1 ? 'Ubah gelombang' : 'Bagi gelombang'}
                        </button>
                    )}

                    {baris.susulan && (
                        <>
                            <button
                                type="button"
                                role="menuitem"
                                disabled={final}
                                onClick={() => {
                                    setMenuTerbuka(false);
                                    padaSusulan(baris);
                                }}
                                className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink disabled:cursor-not-allowed disabled:text-ink-3/50"
                            >
                                Daftarkan peserta susulan
                            </button>
                            <button
                                type="button"
                                role="menuitem"
                                disabled={final}
                                onClick={() => {
                                    setMenuTerbuka(false);
                                    padaResetSusulan(baris);
                                }}
                                className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink disabled:cursor-not-allowed disabled:text-ink-3/50"
                            >
                                Reset &amp; pindah per tingkat
                            </button>
                            <button
                                type="button"
                                role="menuitem"
                                disabled={final || baris.peserta === 0}
                                onClick={async () => {
                                    setMenuTerbuka(false);

                                    const ok = await konfirmasi({
                                        judul: `Tempatkan ${baris.peserta} peserta ${baris.label} per kelas?`,
                                        pesan: 'Peserta di sesi susulan ini akan diurutkan per kelas lalu nama (tanpa diacak) dan dimasukkan ke ruang yang dipilih pada sesi susulan.',
                                        labelYa: 'Tempatkan sekarang',
                                        labelTidak: 'Batal',
                                    });

                                    if (!ok) {
                                        return;
                                    }

                                    router.post(
                                        `${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/tempatkan-susulan`,
                                        {},
                                        { preserveScroll: true },
                                    );
                                }}
                                className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink disabled:cursor-not-allowed disabled:text-ink-3/50"
                            >
                                Tempatkan ruang (per kelas)
                            </button>
                        </>
                    )}

                    {!final && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={async () => {
                                setMenuTerbuka(false);

                                const alasan = await tanyaTeks({
                                    judul: `Batalkan ${baris.label}?`,
                                    pesan: 'Token sesi ini dicabut, dan sesi tidak dihitung lagi di jadwal.',
                                    label: 'Alasan pembatalan (boleh dikosongkan)',
                                    petunjuk:
                                        'Alasan ini dibaca Admin berikutnya yang menyusun ulang jadwal.',
                                    wajib: false,
                                    maksimal: 200,
                                    labelYa: 'Batalkan sesi',
                                    labelTidak: 'Jangan',
                                });

                                if (alasan === null) {
                                    return;
                                }

                                router.post(
                                    `${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/batal`,
                                    { alasan },
                                    { preserveScroll: true },
                                );
                            }}
                            className="block w-full px-3 py-2 text-left text-xs text-ink-2 hover:bg-surface-2 hover:text-ink"
                        >
                            Batalkan sesi
                        </button>
                    )}

                    <button
                        type="button"
                        role="menuitem"
                        onClick={async () => {
                            setMenuTerbuka(false);

                            const setuju = await konfirmasi({
                                judul: `Hapus ${baris.label}?`,
                                pesan: 'Pesertanya dilepas dari ruang ini dan harus ditempatkan ulang. Berita acara yang sudah dikirim atau insiden yang tercatat akan menolak penghapusan.',
                                labelYa: 'Hapus sesi',
                                nada: 'bahaya',
                            });

                            if (!setuju) {
                                return;
                            }

                            router.delete(`${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}`, {
                                preserveScroll: true,
                            });
                        }}
                        className="block w-full border-t border-line px-3 py-2 text-left text-xs text-bad hover:bg-bad-bg"
                    >
                        Hapus sesi
                    </button>
                </div>
            )}
        </div>
    );
}

function PanelSusulan({
    jalur,
    baris,
    kandidat,
    padaTutup,
}: {
    jalur: string;
    baris: Baris;
    kandidat: KandidatSusulan[];
    padaTutup: () => void;
}) {
    const [pilih, setPilih] = useState<number[]>([]);
    const [alasan, setAlasan] = useState('');
    const [galat, setGalat] = useState<string | null>(null);

    const simpan = () => {
        setGalat(null);

        router.post(
            `${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/pindah-susulan`,
            { peserta: pilih, alasan },
            {
                preserveScroll: true,
                onSuccess: () => padaTutup(),
                onError: (e: Record<string, string>) =>
                    setGalat(Object.values(e)[0] ?? 'Peserta tidak bisa dipindahkan.'),
            },
        );
    };

    return (
        <Kotak
            judul={`Daftarkan peserta susulan · ${baris.label}`}
            aksi={
                <>
                    <Tombol nada="sek" onClick={padaTutup}>
                        Batal
                    </Tombol>
                    <Tombol
                        nada="pri"
                        disabled={pilih.length === 0 || alasan.trim() === ''}
                        title={
                            alasan.trim() === ''
                                ? 'Alasan wajib: pemindahan mereset presensi yang sudah diverifikasi.'
                                : undefined
                        }
                        onClick={simpan}
                    >
                        Pindahkan {pilih.length} peserta
                    </Tombol>
                </>
            }
        >
            {galat && (
                <div className="mb-3">
                    <Peringatan>{galat}</Peringatan>
                </div>
            )}

            {kandidat.length === 0 ? (
                <p className="text-sm text-ink-3">
                    Tidak ada siswa alpa, izin, atau hadir yang belum mengerjakan di sesi utama ujian
                    ini.
                </p>
            ) : (
                <>
                    <p className="mb-2 text-xs text-ink-2">
                        Siswa yang tidak hadir, izin, atau sudah dihadirkan tetapi belum mengerjakan
                        di sesi utama. Memindahkan mereka mengoreksi presensinya ke{' '}
                        <strong>pending</strong> (tercatat di log), dan nilai yang sudah ada tidak
                        berubah.
                    </p>
                    <div className="overflow-hidden rounded-wf border border-line">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b border-line bg-surface-2/50 text-left text-[11px] text-ink-3">
                                    <th className="w-8 px-3 py-2"></th>
                                    <th className="px-3 py-2">NIS</th>
                                    <th className="px-3 py-2">Nama</th>
                                    <th className="px-3 py-2">Kelas</th>
                                    <th className="px-3 py-2">Presensi sesi utama</th>
                                </tr>
                            </thead>
                            <tbody>
                                {kandidat.map((k) => (
                                    <tr key={k.peserta_id} className="border-b border-line last:border-0">
                                        <td className="px-3 py-2">
                                            <input
                                                type="checkbox"
                                                checked={pilih.includes(k.peserta_id)}
                                                onChange={(e) =>
                                                    setPilih(
                                                        e.target.checked
                                                            ? [...pilih, k.peserta_id]
                                                            : pilih.filter((x) => x !== k.peserta_id),
                                                    )
                                                }
                                            />
                                        </td>
                                        <td className="px-3 py-2 font-mono text-xs text-ink-2">{k.nis ?? '—'}</td>
                                        <td className="px-3 py-2 text-ink">{k.nama}</td>
                                        <td className="px-3 py-2 text-xs text-ink-2">{k.kelas ?? '—'}</td>
                                        <td className="px-3 py-2">
                                            <Chip nada="warn">{k.status_label}</Chip>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <div className="mt-3">
                        <Field label="Alasan pemindahan" petunjuk="Masuk ke log presensi (wajib)">
                            <input
                                value={alasan}
                                onChange={(e) => setAlasan(e.target.value)}
                                placeholder="mis. Sakit, mengikuti lomba"
                                maxLength={200}
                                className={kelasInput}
                            />
                        </Field>
                    </div>
                </>
            )}
        </Kotak>
    );
}

function PanelResetSusulanTingkat({
    jalur,
    baris,
    tingkat,
    padaTutup,
}: {
    jalur: string;
    baris: Baris;
    tingkat: RingkasanTingkatSusulan[];
    padaTutup: () => void;
}) {
    const [pilih, setPilih] = useState<number[]>([]);
    const [alasan, setAlasan] = useState('');
    const [konfirmasiTeks, setKonfirmasiTeks] = useState('');
    const [mengirim, setMengirim] = useState(false);
    const [galat, setGalat] = useState<string | null>(null);

    const tingkatTerpilih = tingkat.filter((t) => pilih.includes(t.tingkat));
    const totalDipindah = tingkatTerpilih.reduce((acc, t) => acc + t.total, 0);
    const totalDireset = tingkatTerpilih.reduce((acc, t) => acc + t.sudah_mengerjakan, 0);
    const perluKetikReset = totalDireset > 0;
    const siapKirim =
        !mengirim &&
        totalDipindah > 0 &&
        alasan.trim().length >= 4 &&
        (!perluKetikReset || konfirmasiTeks.trim() === 'RESET');

    const simpan = () => {
        setGalat(null);
        setMengirim(true);

        router.post(
            `${jalur}/ujian/${baris.ujian_id}/sesi/${baris.id}/reset-susulan-tingkat`,
            { tingkat: pilih, alasan },
            {
                preserveScroll: true,
                onFinish: () => setMengirim(false),
                onSuccess: () => padaTutup(),
                onError: (e: Record<string, string>) =>
                    setGalat(Object.values(e)[0] ?? 'Peserta tidak bisa direset dan dipindahkan.'),
            },
        );
    };

    return (
        <Kotak
            judul={`Reset & pindah ke susulan · ${baris.label}`}
            aksi={
                <>
                    <Tombol nada="sek" onClick={padaTutup}>
                        Batal
                    </Tombol>
                    <Tombol nada="pri" disabled={!siapKirim} onClick={simpan}>
                        {mengirim ? 'Memproses...' : `Reset & Pindahkan ${totalDipindah}`}
                    </Tombol>
                </>
            }
        >
            <div className="mb-3">
                <Peringatan>
                    Tindakan ini membatalkan pengerjaan dan <strong>menghapus nilai</strong> peserta
                    pada tingkat yang dipilih agar dapat mengulang di sesi susulan. Tingkat lain yang
                    tidak dipilih tetap aman.
                </Peringatan>
            </div>

            {galat && (
                <div className="mb-3">
                    <Peringatan>{galat}</Peringatan>
                </div>
            )}

            {tingkat.length === 0 ? (
                <p className="text-sm text-ink-3">
                    Tidak ada peserta sesi utama yang tersisa untuk ujian ini.
                </p>
            ) : (
                <>
                    <p className="mb-2 text-xs font-medium text-ink-2">
                        Pilih tingkat yang akan direset &amp; dipindahkan:
                    </p>
                    <div className="divide-y divide-line overflow-hidden rounded-wf border border-line">
                        {tingkat.map((t) => {
                            const aktif = pilih.includes(t.tingkat);

                            return (
                                <label
                                    key={t.tingkat}
                                    className="flex cursor-pointer items-start gap-3 px-3 py-2.5 hover:bg-surface-2/50"
                                >
                                    <input
                                        type="checkbox"
                                        className="mt-1"
                                        checked={aktif}
                                        onChange={(e) =>
                                            setPilih(
                                                e.target.checked
                                                    ? [...pilih, t.tingkat]
                                                    : pilih.filter((x) => x !== t.tingkat),
                                            )
                                        }
                                    />
                                    <div className="flex-1 text-sm">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="font-medium text-ink">{t.label}</span>
                                            <span className="text-xs text-ink-3">
                                                {t.total} peserta
                                            </span>
                                        </div>
                                        <div className="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs text-ink-2">
                                            <span>
                                                {t.sudah_mengerjakan} sudah mengerjakan / punya nilai{' '}
                                                {t.sudah_mengerjakan > 0 && (
                                                    <strong className="text-bad">→ akan DIRESET</strong>
                                                )}
                                            </span>
                                            <span>
                                                {t.belum_mengerjakan} belum mulai / alpa / izin →
                                                langsung dipindah
                                            </span>
                                        </div>
                                    </div>
                                </label>
                            );
                        })}
                    </div>

                    {totalDipindah > 0 && (
                        <div className="mt-3 rounded-wf border border-line bg-surface-2/50 px-3 py-2.5 text-xs text-ink-2">
                            <div className="flex justify-between py-0.5">
                                <span>Total dipindahkan ke {baris.label}</span>
                                <strong className="text-ink">{totalDipindah} peserta</strong>
                            </div>
                            <div className="flex justify-between py-0.5">
                                <span>Pengerjaan &amp; nilai yang dihapus</span>
                                <strong className={totalDireset > 0 ? 'text-bad' : 'text-ink'}>
                                    {totalDireset} peserta
                                </strong>
                            </div>
                            <div className="flex justify-between py-0.5">
                                <span>Presensi direset ke &quot;pending&quot;</span>
                                <strong className="text-ink">{totalDipindah} peserta</strong>
                            </div>
                        </div>
                    )}

                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                        <Field
                            label="Alasan reset & pemindahan"
                            petunjuk="Wajib diisi (min. 4 karakter), masuk ke log presensi & aktivitas"
                        >
                            <input
                                value={alasan}
                                onChange={(e) => setAlasan(e.target.value)}
                                placeholder="mis. Soal PAI kelas 7 & 8 tertukar dengan kelas 9"
                                maxLength={200}
                                className={kelasInput}
                            />
                        </Field>

                        {perluKetikReset && (
                            <Field
                                label={`Ketik "RESET" untuk menghapus nilai ${totalDireset} peserta`}
                                petunjuk="Konfirmasi penghapusan nilai yang sudah ada"
                            >
                                <input
                                    value={konfirmasiTeks}
                                    onChange={(e) => setKonfirmasiTeks(e.target.value)}
                                    placeholder="RESET"
                                    maxLength={10}
                                    className={kelasInput}
                                />
                            </Field>
                        )}
                    </div>
                </>
            )}
        </Kotak>
    );
}

function tambahMenitIso(iso: string, menit: number): string {
    if (!iso) {
        return '';
    }

    const d = new Date(iso);

    if (Number.isNaN(d.getTime())) {
        return '';
    }

    const t = new Date(d.getTime() + menit * 60_000);
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${pad(t.getHours())}:${pad(t.getMinutes())}`;
}

function FormGelombang({
    jalur,
    ujianAktif,
    ruang,
    sesiSumber,
    padaTutup,
}: {
    jalur: string;
    ujianAktif: Ujian;
    ruang: RuangEvent[];
    sesiSumber?: Baris;
    padaTutup: () => void;
}) {
    const sumberRuang =
        sesiSumber && sesiSumber.ruang_id.length > 0
            ? ruang.filter((r) => sesiSumber.ruang_id.includes(r.id))
            : ruang.filter((r) => r.status === 'aktif');

    const gelAwal = sesiSumber?.gelombang;
    const gel0 = gelAwal && gelAwal.length > 0 ? gelAwal[0] : undefined;
    const gel1 = gelAwal && gelAwal.length > 1 ? gelAwal[1] : undefined;

    const selisihMenit = (() => {
        if (!gel0?.buka_iso || !gel1?.buka_iso) {
            return 10;
        }
        const t0 = new Date(gel0.buka_iso).getTime();
        const t1 = new Date(gel1.buka_iso).getTime();
        const mnt = Math.round((t1 - t0) / 60_000);

        return Number.isFinite(mnt) && mnt >= 1 ? mnt : 10;
    })();

    const defaultUkuran =
        gel0?.jumlah_ruang ??
        (sumberRuang.length >= 22 ? 11 : Math.max(1, Math.ceil(sumberRuang.length / 2)));

    const [buka, setBuka] = useState(gel0?.buka_iso ?? sesiSumber?.buka_iso ?? '');
    const [tutup, setTutup] = useState(gel0?.tutup_iso ?? sesiSumber?.tutup_iso ?? '');
    const [akhir, setAkhir] = useState(gel0?.akhir_iso ?? sesiSumber?.akhir_iso ?? '');
    const [jedaMenit, setJedaMenit] = useState(selisihMenit);
    const [ruangPerGelombang, setRuangPerGelombang] = useState(defaultUkuran);
    const [galat, setGalat] = useState<string | null>(null);

    const ukuranValid = Math.max(1, Math.floor(ruangPerGelombang || 1));
    const jedaValid = Math.max(1, Math.floor(jedaMenit || 1));

    const pratinjauGelombang: {
        nomor: number;
        jamMulai: string;
        jamAkhir: string;
        ruang: RuangEvent[];
    }[] = [];

    for (let i = 0; i < sumberRuang.length; i += ukuranValid) {
        const nomor = pratinjauGelombang.length + 1;
        const geser = (nomor - 1) * jedaValid;

        pratinjauGelombang.push({
            nomor,
            jamMulai: tambahMenitIso(buka, geser),
            jamAkhir: tambahMenitIso(akhir, geser),
            ruang: sumberRuang.slice(i, i + ukuranValid),
        });
    }

    const bisaSimpan =
        buka !== '' &&
        tutup !== '' &&
        akhir !== '' &&
        pratinjauGelombang.length >= 2;

    const simpan = () => {
        setGalat(null);

        router.post(
            `${jalur}/ujian/${ujianAktif.id}/sesi/gelombang`,
            {
                access_opens_at: buka,
                access_closes_at: tutup,
                hard_end_at: akhir,
                jeda_menit: jedaValid,
                ruang_per_gelombang: ukuranValid,
            },
            {
                preserveScroll: true,
                onSuccess: () => padaTutup(),
                onError: (e: Record<string, string>) =>
                    setGalat(Object.values(e)[0] ?? 'Gelombang sesi tidak bisa dibuat.'),
            },
        );
    };

    return (
        <Kotak
            judul="Atur gelombang ruang di dalam 1 sesi utama"
            aksi={
                <>
                    <Tombol nada="sek" onClick={padaTutup}>
                        Batal
                    </Tombol>
                    <Tombol nada="pri" disabled={!bisaSimpan} onClick={simpan}>
                        Terapkan {pratinjauGelombang.length} gelombang
                    </Tombol>
                </>
            }
        >
            {galat && (
                <div className="mb-3">
                    <Peringatan>{galat}</Peringatan>
                </div>
            )}

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <Field label="Mulai gelombang 1" petunjuk="Akses dibuka awal">
                    <input
                        type="datetime-local"
                        value={buka}
                        onChange={(e) => setBuka(e.target.value)}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Batas mulai gel. 1" petunjuk="Orang terakhir mulai">
                    <input
                        type="datetime-local"
                        value={tutup}
                        onChange={(e) => setTutup(e.target.value)}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Batas akhir gel. 1" petunjuk="Ujian berhenti mutlak">
                    <input
                        type="datetime-local"
                        value={akhir}
                        onChange={(e) => setAkhir(e.target.value)}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Geser jeda (menit)" petunjuk="Antar gelombang">
                    <input
                        type="number"
                        min={1}
                        max={240}
                        value={jedaMenit}
                        onChange={(e) => setJedaMenit(Number(e.target.value))}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Ruang / gelombang" petunjuk={`Dari ${sumberRuang.length} ruang`}>
                    <input
                        type="number"
                        min={1}
                        max={Math.max(1, sumberRuang.length - 1)}
                        value={ruangPerGelombang}
                        onChange={(e) => setRuangPerGelombang(Number(e.target.value))}
                        className={kelasInput}
                    />
                </Field>
            </div>

            <div className="mt-4 rounded-wf border border-line bg-surface-2/40 p-3">
                <p className="mb-2 text-xs font-medium text-ink">
                    Pratinjau pembagian ({pratinjauGelombang.length} gelombang)
                </p>

                {pratinjauGelombang.length < 2 ? (
                    <p className="text-xs text-bad">
                        Kurangi jumlah ruang per gelombang agar terbentuk minimal 2 gelombang.
                    </p>
                ) : (
                    <div className="space-y-1.5 text-xs">
                        {pratinjauGelombang.map((g) => {
                            const awal = g.ruang[0]?.kode ?? `R-${g.ruang[0]?.id}`;
                            const akhirKode =
                                g.ruang[g.ruang.length - 1]?.kode ??
                                `R-${g.ruang[g.ruang.length - 1]?.id}`;

                            return (
                                <div
                                    key={g.nomor}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-wf border border-line bg-surface px-2.5 py-1.5"
                                >
                                    <span>
                                        <strong>Gelombang {g.nomor}</strong>
                                    </span>
                                    <span className="font-mono text-ink-2">
                                        {g.jamMulai && g.jamAkhir ? `${g.jamMulai} – ${g.jamAkhir}` : 'Isi jam di atas'}
                                        {' · '}
                                        {g.ruang.length > 1 ? `${awal} s.d. ${akhirKode}` : awal} ({g.ruang.length} ruang)
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                )}

                <p className="mt-2.5 text-[11px] leading-relaxed text-ink-2">
                    Tetap menjadi <strong>1 Sesi Utama</strong> (tidak menambah baris sesi di jadwal, pengawas,
                    maupun token). {sesiSumber ? 'Plot pengawas, kursi peserta, dan presensi tetap utuh 100%.' : ''}
                </p>
            </div>
        </Kotak>
    );
}

function FormSesi({
    jalur,
    ujianAktif,
    ruang,
    sesiAwal,
    susulan = false,
    pemilikRuangLain,
    padaTutup,
}: {
    jalur: string;
    ujianAktif: Ujian;
    ruang: RuangEvent[];
    sesiAwal?: Baris;
    susulan?: boolean;
    pemilikRuangLain?: Map<number, string[]>;
    padaTutup: () => void;
}) {
    const mengubah = sesiAwal !== undefined;

    const [buka, setBuka] = useState(sesiAwal?.buka_iso ?? '');
    const [tutup, setTutup] = useState(sesiAwal?.tutup_iso ?? '');
    const [akhir, setAkhir] = useState(sesiAwal?.akhir_iso ?? '');
    const ruangBebas = ruang.filter((r) => !(pemilikRuangLain?.has(r.id) ?? false));
    const [pilihRuang, setPilihRuang] = useState<number[]>(() => {
        if (sesiAwal !== undefined) {
            return sesiAwal.ruang_id;
        }

        if (susulan) {
            return ruang[0] ? [ruang[0].id] : [];
        }

        if (pemilikRuangLain && pemilikRuangLain.size > 0 && ruangBebas.length > 0) {
            return ruangBebas.map((r) => r.id);
        }

        return ruang.map((r) => r.id);
    });
    const [galat, setGalat] = useState<string | null>(null);

    const simpan = () => {
        setGalat(null);

        const isi = {
            access_opens_at: buka,
            access_closes_at: tutup,
            hard_end_at: akhir,
            event_room_id: pilihRuang,
        };

        const opsi = {
            preserveScroll: true,
            onSuccess: () => padaTutup(),
            onError: (e: Record<string, string>) =>
                setGalat(Object.values(e)[0] ?? 'Sesi tidak bisa disimpan.'),
        };

        if (mengubah) {
            router.put(`${jalur}/ujian/${ujianAktif.id}/sesi/${sesiAwal.id}`, isi, opsi);

            return;
        }

        if (susulan) {
            router.post(`${jalur}/ujian/${ujianAktif.id}/sesi/susulan`, isi, opsi);

            return;
        }

        router.post(`${jalur}/ujian/${ujianAktif.id}/sesi`, isi, opsi);
    };

    return (
        <Kotak
            judul={mengubah ? `Ubah ${sesiAwal.label}` : susulan ? 'Tambah sesi susulan' : 'Tambah sesi'}
            aksi={
                <>
                    <Tombol nada="sek" onClick={padaTutup}>
                        Batal
                    </Tombol>
                    <Tombol
                        nada="pri"
                        disabled={!buka || !tutup || !akhir}
                        onClick={simpan}
                    >
                        {mengubah ? 'Simpan perubahan' : 'Simpan sesi'}
                    </Tombol>
                </>
            }
        >
            {galat && (
                <div className="mb-3">
                    <Peringatan>{galat}</Peringatan>
                </div>
            )}

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Field label="Ujian">
                    <p className="rounded-wf border border-line bg-surface-2/60 px-2.5 py-1.5 text-sm text-ink">
                        <span className="font-mono text-xs text-ink-3">{ujianAktif.kode}</span>{' '}
                        {ujianAktif.mapel ?? ujianAktif.judul}
                    </p>
                </Field>

                <Field label="Akses dibuka" petunjuk="Kapan siswa boleh masuk">
                    <input
                        type="datetime-local"
                        value={buka}
                        onChange={(e) => setBuka(e.target.value)}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Batas mulai" petunjuk="Orang terakhir boleh MULAI">
                    <input
                        type="datetime-local"
                        value={tutup}
                        onChange={(e) => setTutup(e.target.value)}
                        className={kelasInput}
                    />
                </Field>

                <Field label="Batas akhir mutlak" petunjuk="Ujian berhenti, tanpa kecuali">
                    <input
                        type="datetime-local"
                        value={akhir}
                        onChange={(e) => setAkhir(e.target.value)}
                        className={kelasInput}
                    />
                </Field>
            </div>

            <div className="mt-4">
                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs font-medium text-ink-2">Ruang</p>
                    {ruang.length > 1 && (
                        <div className="flex flex-wrap gap-2 text-[11px]">
                            {!susulan && pemilikRuangLain && pemilikRuangLain.size > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setPilihRuang(ruangBebas.map((r) => r.id))}
                                    className="text-accent hover:underline"
                                >
                                    Pilih ruang bebas ({ruangBebas.length})
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setPilihRuang(ruang.map((r) => r.id))}
                                className="text-ink-2 hover:text-ink hover:underline"
                            >
                                Semua
                            </button>
                            <button
                                type="button"
                                onClick={() => setPilihRuang([])}
                                className="text-ink-3 hover:text-ink hover:underline"
                            >
                                Kosongkan
                            </button>
                        </div>
                    )}
                </div>
                <div className="flex flex-wrap gap-3">
                    {ruang.map((r) => {
                        const pemilikLain = !susulan ? pemilikRuangLain?.get(r.id) : undefined;

                        return (
                            <label key={r.id} className="flex items-center gap-1.5 text-sm">
                                <input
                                    type="checkbox"
                                    checked={pilihRuang.includes(r.id)}
                                    onChange={(e) =>
                                        setPilihRuang(
                                            e.target.checked
                                                ? [...pilihRuang, r.id]
                                                : pilihRuang.filter((x) => x !== r.id),
                                        )
                                    }
                                />
                                <span className="font-mono text-xs text-ink-2">{r.kode}</span>
                                <span className="text-ink">{r.nama}</span>
                                <span className="font-mono text-[11px] text-ink-3">
                                    {r.kapasitas}
                                </span>
                                {pemilikLain && pemilikLain.length > 0 && (
                                    <Chip nada="mute">di {pemilikLain.join(', ')}</Chip>
                                )}
                                {r.status !== 'aktif' && <Chip nada="warn">{r.status}</Chip>}
                            </label>
                        );
                    })}

                    {ruang.length === 0 && (
                        <p className="text-xs text-ink-3">
                            Belum ada ruang dialokasikan ke event ini.
                        </p>
                    )}
                </div>
            </div>
        </Kotak>
    );
}

function labelStatus(status: string): string {
    return (
        {
            draft: 'Draft',
            siap: 'Siap',
            berjalan: 'Berjalan',
            selesai: 'Selesai',
            batal: 'Batal',
        }[status] ?? status
    );
}
