import { Head, router } from '@inertiajs/react';
import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { tanyaTeks } from '@/Components/dialog';
import {
    BilahFilter,
    Chip,
    Field,
    Kotak,
    Modal,
    type Paginator,
    Peringatan,
    PilihCari,
    Tabel,
    Tombol,
    kelasInput,
    pakaiFilter,
} from '@/Components/ui';

type TindakanAdmin = {
    jenis: string;
    label: string;
    oleh: string | null;
    alasan: string | null;
    waktu: string | null;
};

type BarisPengerjaan = {
    id: number;
    peserta_id: number | null;
    attempt_ke: number;
    nama: string;
    username: string | null;
    nis: string | null;
    kelas: string | null;
    event_id: number | null;
    event_kode: string | null;
    event_nama: string | null;
    ujian_id: number | null;
    ujian: string;
    ujian_judul: string | null;
    sesi: string;
    ruang_id: number | null;
    ruang_kode: string;
    ruang_nama: string | null;
    kursi: number | null;
    status: string;
    status_label: string;
    status_nada: 'ok' | 'warn' | 'bad' | 'info' | 'mute';
    terhubung: boolean | null;
    terkunci: boolean;
    kunci_alasan: string | null;
    pelanggaran: number;
    soal_total: number;
    soal_masuk: number;
    soal_kosong: number;
    soal_ditandai: number;
    mulai_jam: string | null;
    mulai_tanggal: string | null;
    deadline_jam: string | null;
    selesai_jam: string | null;
    sisa_detik: number;
    denyut_terakhir: string | null;
    denyut_jam: string | null;
    diselesaikan_admin: boolean;
    tindakan_admin: TindakanAdmin | null;
    bisa_reset: boolean;
    bisa_hentikan: boolean;
    bisa_buka: boolean;
    bisa_selesaikan: boolean;
};

type OpsiFilter = { nilai: string; label: string };

type OpsiSesi = {
    id: number;
    nilai: string;
    kode: string;
    ujian: string;
    event_kode: string | null;
    tanggal: string | null;
    jam: string | null;
    status: string;
    status_label: string;
    total: number;
    aktif: number;
    label: string;
};

type Props = {
    pengerjaan: Paginator<BarisPengerjaan>;
    sesi_aktif: OpsiSesi | null;
    angka: {
        total: number;
        mengerjakan: number;
        terputus: number;
        terkunci: number;
        selesai: number;
        kedaluwarsa: number;
        batal: number;
    };
    filters: {
        cari: string;
        status: string;
        event_id: string;
        sesi_id: string;
        ruang_id: string;
    };
    opsi: {
        events: OpsiFilter[];
        sesi: OpsiSesi[];
        ruangs: OpsiFilter[];
    };
};

const SELANG_SEGARKAN_MS = 10_000;

function formatSisaDetik(detik: number): string {
    if (detik <= 0) {
        return '0m';
    }

    const jam = Math.floor(detik / 3600);
    const menit = Math.floor((detik % 3600) / 60);
    const sisa = detik % 60;

    if (jam > 0) {
        return `${jam}j ${menit}m`;
    }
    if (menit > 0) {
        return `${menit}m ${sisa}d`;
    }

    return `${sisa}d`;
}

export default function PengerjaanIndex({ pengerjaan, sesi_aktif, angka, filters, opsi }: Props) {
    const f = pakaiFilter('/admin/pengerjaan', filters);

    const [modalReset, setModalReset] = useState<BarisPengerjaan | null>(null);
    const [alasanReset, setAlasanReset] = useState('');

    const [modalHentikan, setModalHentikan] = useState<BarisPengerjaan | null>(null);
    const [pesanHentikan, setPesanHentikan] = useState('');

    const [modalSelesai, setModalSelesai] = useState<BarisPengerjaan | null>(null);
    const [alasanSelesai, setAlasanSelesai] = useState('');
    const [modalWaktu, setModalWaktu] = useState<BarisPengerjaan | null>(null);
    const [menitWaktu, setMenitWaktu] = useState(10);
    const [alasanWaktu, setAlasanWaktu] = useState('');

    const [memproses, setMemproses] = useState(false);
    const [autoSegar, setAutoSegar] = useState(true);
    const [menyegarkan, setMenyegarkan] = useState(false);
    const [diperbaruiPada, setDiperbaruiPada] = useState(() =>
        new Date().toLocaleTimeString('id-ID', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        }),
    );

    const adaModalTerbuka = modalReset !== null || modalHentikan !== null || modalSelesai !== null;
    const sedangMenyegarRef = useRef(false);

    const segarkanSekarang = useCallback(() => {
        if (sedangMenyegarRef.current || memproses || adaModalTerbuka) {
            return;
        }

        sedangMenyegarRef.current = true;
        setMenyegarkan(true);

        router.reload({
            only: ['pengerjaan', 'angka', 'sesi_aktif'],
            onSuccess: () => {
                setDiperbaruiPada(
                    new Date().toLocaleTimeString('id-ID', {
                        hour: '2-digit',
                        minute: '2-digit',
                        second: '2-digit',
                    }),
                );
            },
            onFinish: () => {
                sedangMenyegarRef.current = false;
                setMenyegarkan(false);
            },
        });
    }, [memproses, adaModalTerbuka]);

    useEffect(() => {
        if (!autoSegar || adaModalTerbuka) {
            return;
        }

        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                segarkanSekarang();
            }
        }, SELANG_SEGARKAN_MS);

        return () => window.clearInterval(timer);
    }, [autoSegar, adaModalTerbuka, segarkanSekarang]);

    const navigasiFilter = (patch: Partial<Props['filters']>) => {
        const baru = { ...f.nilai, ...patch };
        Object.entries(patch).forEach(([k, v]) => f.ubah(k, v ?? ''));
        const bersih = Object.fromEntries(
            Object.entries(baru).filter(([, v]) => v !== '' && v !== undefined),
        );
        router.get('/admin/pengerjaan', bersih, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const pilihStatusKpi = (nilaiStatus: string) => navigasiFilter({ status: nilaiStatus });

    const kirimReset = (e: FormEvent) => {
        e.preventDefault();
        if (!modalReset || alasanReset.trim().length < 4) {
            return;
        }

        router.post(
            `/admin/pengerjaan/${modalReset.id}/reset`,
            { alasan: alasanReset.trim() },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onSuccess: () => {
                    setModalReset(null);
                    setAlasanReset('');
                },
                onFinish: () => setMemproses(false),
            },
        );
    };

    const kirimHentikan = (e: FormEvent) => {
        e.preventDefault();
        if (!modalHentikan || pesanHentikan.trim().length < 4) {
            return;
        }

        router.post(
            `/admin/pengerjaan/${modalHentikan.id}/hentikan`,
            { pesan: pesanHentikan.trim() },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onSuccess: () => {
                    setModalHentikan(null);
                    setPesanHentikan('');
                },
                onFinish: () => setMemproses(false),
            },
        );
    };

    const bukaModalSelesaikan = (baris: BarisPengerjaan) => {
        setModalSelesai(baris);
        setAlasanSelesai('Diselesaikan oleh Admin dari papan pengerjaan');
    };

    const kirimSelesaikan = (e: FormEvent) => {
        e.preventDefault();
        if (!modalSelesai || alasanSelesai.trim().length < 4) {
            return;
        }

        router.post(
            `/admin/pengerjaan/${modalSelesai.id}/selesaikan`,
            { alasan: alasanSelesai.trim() },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onSuccess: () => {
                    setModalSelesai(null);
                    setAlasanSelesai('');
                },
                onFinish: () => setMemproses(false),
            },
        );
    };

    const kirimTambahWaktu = (e: FormEvent) => {
        e.preventDefault();
        if (!modalWaktu || alasanWaktu.trim().length < 4) {
            return;
        }

        router.post(
            `/admin/pengerjaan/${modalWaktu.id}/tambah-waktu`,
            { menit: menitWaktu, alasan: alasanWaktu.trim() },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onSuccess: () => {
                    setModalWaktu(null);
                    setAlasanWaktu('');
                },
                onFinish: () => setMemproses(false),
            },
        );
    };

    const bukaKunci = async (baris: BarisPengerjaan) => {
        const alasan = await tanyaTeks({
            judul: `Buka kunci ${baris.nama}?`,
            pesan: 'Siswa akan bisa melanjutkan pengerjaan ujian dari posisi terakhir. Penghitung pelanggaran tetap tercatat.',
            label: 'Alasan pembukaan kunci (opsional)',
            wajib: false,
            nilaiAwal: 'Dibuka dari laman pengerjaan Admin',
            labelYa: 'Buka kunci',
        });

        if (alasan === null) {
            return;
        }

        router.post(
            `/admin/pengerjaan/${baris.id}/buka`,
            { alasan },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onFinish: () => setMemproses(false),
            },
        );
    };

    const persenMasuk = (masuk: number, total: number): number =>
        total > 0 ? Math.min(100, Math.round((masuk / total) * 100)) : 0;

    return (
        <AdminLayout
            judul="Pengerjaan siswa"
            breadcrumb={
                sesi_aktif
                    ? `/admin/pengerjaan · ${sesi_aktif.kode} · ${sesi_aktif.ujian}`
                    : '/admin/pengerjaan'
            }
            aksi={
                <div className="flex flex-wrap items-center gap-2 text-xs text-ink-3">
                    <span className="font-mono text-[11px]">Diperbarui {diperbaruiPada}</span>
                    <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-wf border border-line bg-surface px-2.5 py-1 text-[11px] font-medium text-ink-2">
                        <input
                            type="checkbox"
                            checked={autoSegar}
                            onChange={(e) => setAutoSegar(e.target.checked)}
                            className="rounded border-line-2 text-accent"
                        />
                        Otomatis (10d)
                    </label>
                    <Tombol onClick={segarkanSekarang} disabled={menyegarkan || memproses}>
                        {menyegarkan ? 'Menyegarkan...' : 'Segarkan'}
                    </Tombol>
                </div>
            }
        >
            <Head title="Pengerjaan Siswa" />

            <div className="mb-3 grid gap-2 sm:grid-cols-3 lg:grid-cols-6">
                {[
                    { kunci: 'semua', label: 'Semua pengerjaan', nilai: angka.total, nada: '' },
                    { kunci: 'mengerjakan', label: 'Mengerjakan', nilai: angka.mengerjakan, nada: 'text-info' },
                    {
                        kunci: 'terputus',
                        label: 'Terputus (>90d)',
                        nilai: angka.terputus,
                        nada: angka.terputus > 0 ? 'text-bad' : 'text-ink',
                    },
                    {
                        kunci: 'dikunci',
                        label: 'Terkunci',
                        nilai: angka.terkunci,
                        nada: angka.terkunci > 0 ? 'text-warn' : 'text-ink',
                    },
                    { kunci: 'dikirim', label: 'Selesai', nilai: angka.selesai, nada: 'text-ok' },
                    { kunci: 'batal', label: 'Dibatalkan / Reset', nilai: angka.batal, nada: 'text-ink-3' },
                ].map((k) => {
                    const aktif = f.nilai.status === k.kunci;

                    return (
                        <button
                            key={k.kunci}
                            type="button"
                            onClick={() => pilihStatusKpi(k.kunci)}
                            className={
                                'rounded-wf border px-3 py-2.5 text-left transition-colors ' +
                                (aktif
                                    ? 'border-accent bg-accent-soft/40'
                                    : 'border-line bg-surface hover:border-accent/40')
                            }
                        >
                            <p className="text-[11px] text-ink-3">{k.label}</p>
                            <p className={`mt-0.5 font-mono text-xl font-medium ${k.nada || 'text-ink'}`}>
                                {k.nilai.toLocaleString('id-ID')}
                            </p>
                        </button>
                    );
                })}
            </div>

            <div className="mb-3">
                <Kotak>
                    <BilahFilter padaKirim={f.terapkan}>
                        <div className="min-w-[14rem] flex-1">
                            <Field label="Cari siswa / NIS / kelas">
                                <input
                                    type="search"
                                    value={f.nilai.cari}
                                    onChange={(e) => f.ubah('cari', e.target.value)}
                                    placeholder="Nama, username, NIS, atau kelas..."
                                    className={kelasInput}
                                />
                            </Field>
                        </div>

                        <div className="w-40">
                            <Field label="Status">
                                <select
                                    value={f.nilai.status}
                                    onChange={(e) => f.ubah('status', e.target.value)}
                                    className={kelasInput}
                                >
                                    <option value="semua">Semua status</option>
                                    <option value="aktif">Aktif (Mengerjakan &amp; Terkunci)</option>
                                    <option value="mengerjakan">Mengerjakan</option>
                                    <option value="terputus">Terputus (&gt;90d)</option>
                                    <option value="dikunci">Terkunci</option>
                                    <option value="dikirim">Selesai</option>
                                    <option value="kedaluwarsa">Waktu habis</option>
                                    <option value="batal">Dibatalkan / Reset</option>
                                </select>
                            </Field>
                        </div>

                        <div className="w-48">
                            <PilihCari<string>
                                label="Event"
                                nilai={f.nilai.event_id === '' ? null : f.nilai.event_id}
                                pilihan={opsi.events.map((ev) => ({
                                    id: ev.nilai,
                                    label: ev.label,
                                }))}
                                padaPilih={(id) =>
                                    navigasiFilter({ event_id: id ?? '', sesi_id: '' })
                                }
                                izinkanKosong
                                labelKosong="Semua event"
                                placeholder="Semua event"
                                kosong="Event tidak ditemukan."
                            />
                        </div>

                        <div className="w-72">
                            <PilihCari<string>
                                label="Sesi ujian"
                                nilai={f.nilai.sesi_id || 'semua'}
                                pilihan={[
                                    ...opsi.sesi.map((s) => ({
                                        id: s.nilai,
                                        label: s.label,
                                        ket: `${s.aktif}/${s.total}`,
                                    })),
                                    {
                                        id: 'semua',
                                        label: 'Semua sesi (gabung)',
                                        ket: `${opsi.sesi.length} sesi`,
                                    },
                                ]}
                                padaPilih={(id) => navigasiFilter({ sesi_id: id ?? 'semua' })}
                                placeholder="Pilih sesi ujian…"
                                kosong="Sesi ujian tidak ditemukan."
                            />
                        </div>

                        <div className="w-44">
                            <PilihCari<string>
                                label="Ruang"
                                nilai={f.nilai.ruang_id === '' ? null : f.nilai.ruang_id}
                                pilihan={opsi.ruangs.map((r) => ({
                                    id: r.nilai,
                                    label: r.label,
                                }))}
                                padaPilih={(id) => f.ubah('ruang_id', id ?? '')}
                                izinkanKosong
                                labelKosong="Semua ruang"
                                placeholder="Semua ruang"
                                kosong="Ruang tidak ditemukan."
                            />
                        </div>

                        <div className="flex items-center gap-1.5">
                            <Tombol type="submit" nada="pri">
                                Terapkan
                            </Tombol>
                            <Tombol type="button" onClick={f.reset}>
                                Reset filter
                            </Tombol>
                        </div>
                    </BilahFilter>
                </Kotak>
            </div>

            <Tabel
                hal={pengerjaan}
                kunci={(b) => b.id}
                kosong="Belum ada siswa yang memulai pengerjaan ujian untuk filter ini."
                kolom={[
                    {
                        judul: 'Siswa',
                        render: (b) => (
                            <div className="min-w-[10rem]">
                                <p className="font-medium text-ink">{b.nama}</p>
                                <p className="mt-0.5 text-[11px] text-ink-3">
                                    {b.nis ? <span className="font-mono">{b.nis}</span> : b.username ?? '—'}
                                    {b.kelas ? ` · ${b.kelas}` : ''}
                                </p>
                            </div>
                        ),
                    },
                    {
                        judul: 'Ujian & Ruang',
                        render: (b) => (
                            <div className="min-w-[11rem]">
                                <p className="font-medium text-ink">{b.ujian}</p>
                                <p className="mt-0.5 text-[11px] text-ink-3">
                                    {b.event_kode ? `${b.event_kode} · ` : ''}
                                    {b.sesi} · <span className="font-mono">{b.ruang_kode}</span>
                                    {b.kursi !== null ? ` (Kursi ${b.kursi})` : ''}
                                </p>
                            </div>
                        ),
                    },
                    {
                        judul: 'Status',
                        render: (b) => (
                            <div className="min-w-[9rem] space-y-1">
                                <div className="flex flex-wrap items-center gap-1">
                                    {b.status === 'berjalan' && b.terhubung === false ? (
                                        <Chip nada="bad">Terputus</Chip>
                                    ) : (
                                        <Chip nada={b.status_nada}>{b.status_label}</Chip>
                                    )}
                                    <Chip nada="mute">Ke-{b.attempt_ke}</Chip>
                                    {b.diselesaikan_admin && (
                                        <Chip nada="info">Diselesaikan Admin</Chip>
                                    )}
                                </div>

                                {b.pelanggaran > 0 && (
                                    <p className="text-[11px] text-bad">
                                        {b.pelanggaran} pelanggaran
                                    </p>
                                )}

                                {b.terkunci && b.kunci_alasan && (
                                    <p className="max-w-[15rem] truncate text-[11px] text-warn" title={b.kunci_alasan}>
                                        {b.kunci_alasan}
                                    </p>
                                )}

                                {!b.terkunci && b.tindakan_admin && (
                                    <p
                                        className="max-w-[15rem] truncate text-[11px] text-ink-3"
                                        title={b.tindakan_admin.alasan ?? b.tindakan_admin.label}
                                    >
                                        {b.tindakan_admin.label}
                                        {b.tindakan_admin.alasan ? `: ${b.tindakan_admin.alasan}` : ''}
                                    </p>
                                )}
                            </div>
                        ),
                    },
                    {
                        judul: 'Soal masuk',
                        render: (b) => {
                            const persen = persenMasuk(b.soal_masuk, b.soal_total);

                            return (
                                <div className="min-w-[7.5rem]">
                                    <div className="flex items-baseline justify-between gap-2">
                                        <span className="font-mono text-xs font-medium text-ink">
                                            {b.soal_masuk} / {b.soal_total}
                                        </span>
                                        <span className="font-mono text-[10px] text-ink-3">
                                            {persen}%
                                        </span>
                                    </div>
                                    <div className="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-surface-2">
                                        <div
                                            className="h-full rounded-full bg-accent transition-all"
                                            style={{ width: `${persen}%` }}
                                        />
                                    </div>
                                    <p className="mt-0.5 text-[10px] text-ink-3">
                                        Kosong {b.soal_kosong}
                                        {b.soal_ditandai > 0 ? ` · Ragu ${b.soal_ditandai}` : ''}
                                    </p>
                                </div>
                            );
                        },
                    },
                    {
                        judul: 'Waktu & Denyut',
                        render: (b) => (
                            <div className="min-w-[7.5rem] text-[11px] text-ink-2">
                                <p>
                                    Mulai <span className="font-mono">{b.mulai_jam ?? '—'}</span>
                                </p>
                                {b.selesai_jam ? (
                                    <p className="text-ink-3">
                                        Selesai <span className="font-mono">{b.selesai_jam}</span>
                                    </p>
                                ) : b.status === 'berjalan' ? (
                                    <p className="text-ink-3">
                                        Sisa{' '}
                                        <span className="font-mono">
                                            {formatSisaDetik(b.sisa_detik)}
                                        </span>
                                    </p>
                                ) : null}
                                <p className="text-ink-3">
                                    Denyut {b.denyut_terakhir ?? 'belum ada'}
                                </p>
                            </div>
                        ),
                    },
                    {
                        judul: 'Aksi',
                        kelas: 'text-right',
                        render: (b) => (
                            <div className="flex flex-wrap justify-end gap-1.5">
                                {b.bisa_selesaikan && (
                                    <Tombol
                                        disabled={memproses}
                                        onClick={() => {
                                            setModalWaktu(b);
                                            setMenitWaktu(10);
                                            setAlasanWaktu('');
                                        }}
                                    >
                                        + Waktu
                                    </Tombol>
                                )}
                                {b.bisa_selesaikan && (
                                    <Tombol
                                        nada="pri"
                                        disabled={memproses}
                                        onClick={() => bukaModalSelesaikan(b)}
                                    >
                                        Selesaikan
                                    </Tombol>
                                )}
                                {b.bisa_buka && (
                                    <Tombol
                                        nada="pri"
                                        disabled={memproses}
                                        onClick={() => bukaKunci(b)}
                                    >
                                        Buka kunci
                                    </Tombol>
                                )}
                                {b.bisa_hentikan && (
                                    <Tombol
                                        nada="bahaya"
                                        disabled={memproses}
                                        onClick={() => {
                                            setModalHentikan(b);
                                            setPesanHentikan('');
                                        }}
                                    >
                                        Hentikan
                                    </Tombol>
                                )}
                                {b.bisa_reset && (
                                    <Tombol
                                        disabled={memproses}
                                        onClick={() => {
                                            setModalReset(b);
                                            setAlasanReset('');
                                        }}
                                    >
                                        Reset
                                    </Tombol>
                                )}
                            </div>
                        ),
                    },
                ]}
            />

            {/* Modal Selesaikan Pengerjaan oleh Admin */}
            <Modal
                judul="Selesaikan pengerjaan siswa"
                terbuka={modalSelesai !== null}
                padaTutup={() => !memproses && setModalSelesai(null)}
            >
                {modalSelesai && (
                    <form onSubmit={kirimSelesaikan} className="space-y-3">
                        <div className="rounded-wf border border-line bg-wf-soft p-3 text-xs">
                            <div className="grid gap-2 sm:grid-cols-2">
                                <div>
                                    <p className="text-[11px] text-ink-3">Siswa</p>
                                    <p className="font-medium text-ink">{modalSelesai.nama}</p>
                                    <p className="text-ink-2">
                                        {modalSelesai.nis ? `NIS ${modalSelesai.nis}` : modalSelesai.username ?? '—'}
                                        {modalSelesai.kelas ? ` · ${modalSelesai.kelas}` : ''}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-ink-3">Ujian &amp; Ruang</p>
                                    <p className="font-medium text-ink">{modalSelesai.ujian}</p>
                                    <p className="text-ink-2">
                                        {modalSelesai.sesi} · {modalSelesai.ruang_kode}
                                        {modalSelesai.kursi !== null ? ` · Kursi ${modalSelesai.kursi}` : ''}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] text-ink-3">Status saat ini</p>
                                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
                                        <Chip nada={modalSelesai.status_nada}>
                                            {modalSelesai.status_label}
                                        </Chip>
                                        <span className="text-ink-3">
                                            Attempt ke-{modalSelesai.attempt_ke}
                                        </span>
                                        {modalSelesai.pelanggaran > 0 && (
                                            <span className="text-bad">
                                                · {modalSelesai.pelanggaran} pelanggaran
                                            </span>
                                        )}
                                    </div>
                                </div>
                                <div>
                                    <p className="text-[11px] text-ink-3">Waktu &amp; Denyut</p>
                                    <p className="text-ink-2">
                                        Mulai <span className="font-mono">{modalSelesai.mulai_jam ?? '—'}</span>
                                        {modalSelesai.status === 'berjalan'
                                            ? ` · Sisa ${formatSisaDetik(modalSelesai.sisa_detik)}`
                                            : ''}
                                    </p>
                                    <p className="text-ink-3">
                                        Denyut terakhir: {modalSelesai.denyut_terakhir ?? 'belum ada'}
                                        {modalSelesai.denyut_jam ? ` (${modalSelesai.denyut_jam})` : ''}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div>
                            <p className="mb-1.5 text-xs font-medium text-ink-2">
                                Rincian soal masuk saat ini
                            </p>
                            <div className="grid grid-cols-3 gap-2">
                                <div className="rounded-wf border border-accent/30 bg-accent-soft/30 px-3 py-2">
                                    <p className="text-[11px] text-ink-3">Soal masuk</p>
                                    <p className="mt-0.5 font-mono text-base font-semibold text-accent">
                                        {modalSelesai.soal_masuk} / {modalSelesai.soal_total}
                                    </p>
                                    <p className="font-mono text-[10px] text-ink-3">
                                        {persenMasuk(modalSelesai.soal_masuk, modalSelesai.soal_total)}% terjawab
                                    </p>
                                </div>
                                <div className="rounded-wf border border-line bg-surface px-3 py-2">
                                    <p className="text-[11px] text-ink-3">Belum dijawab</p>
                                    <p className="mt-0.5 font-mono text-base font-medium text-ink">
                                        {modalSelesai.soal_kosong}
                                    </p>
                                    <p className="text-[10px] text-ink-3">butir kosong</p>
                                </div>
                                <div className="rounded-wf border border-line bg-surface px-3 py-2">
                                    <p className="text-[11px] text-ink-3">Ditandai ragu</p>
                                    <p className="mt-0.5 font-mono text-base font-medium text-warn">
                                        {modalSelesai.soal_ditandai}
                                    </p>
                                    <p className="text-[10px] text-ink-3">butir ragu</p>
                                </div>
                            </div>
                        </div>

                        <Peringatan>
                            Pengerjaan akan ditutup menjadi <strong>Selesai (Diselesaikan oleh Admin)</strong>{' '}
                            tanpa menunggu batas waktu minimal, kunci (bila ada) dilepas, dan nilai objektifnya
                            langsung dihitung dari jawaban yang sudah masuk.
                        </Peringatan>

                        <Field
                            label="Keterangan / alasan penyelesaian oleh Admin"
                            petunjuk="Tercatat pada riwayat pengerjaan dan log aktivitas (min. 4 karakter)."
                        >
                            <textarea
                                required
                                minLength={4}
                                maxLength={300}
                                rows={2}
                                value={alasanSelesai}
                                onChange={(e) => setAlasanSelesai(e.target.value)}
                                placeholder="Mis. Perangkat peserta mati total, siswa konfirmasi selesai lewat pengawas..."
                                className={kelasInput}
                            />
                        </Field>

                        <div className="flex justify-end gap-2 pt-1">
                            <Tombol onClick={() => setModalSelesai(null)} disabled={memproses}>
                                Batal
                            </Tombol>
                            <Tombol
                                type="submit"
                                nada="pri"
                                disabled={memproses || alasanSelesai.trim().length < 4}
                            >
                                {memproses ? 'Menyelesaikan...' : 'Selesaikan ujian siswa'}
                            </Tombol>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Modal Hentikan Pengerjaan */}
            <Modal
                judul="Hentikan pengerjaan siswa"
                terbuka={modalHentikan !== null}
                padaTutup={() => !memproses && setModalHentikan(null)}
            >
                {modalHentikan && (
                    <form onSubmit={kirimHentikan} className="space-y-3">
                        <p className="text-xs leading-relaxed text-ink-2">
                            Ujian <strong>{modalHentikan.nama}</strong> ({modalHentikan.ujian}) akan
                            dihentikan dan layarnya terkunci menampilkan pesan yang Anda tulis di bawah.
                        </p>

                        <Field
                            label="Pesan penghentian untuk peserta"
                            petunjuk="Ditampilkan di layar siswa dan tercatat dalam riwayat pengerjaan."
                        >
                            <textarea
                                required
                                minLength={4}
                                maxLength={300}
                                rows={3}
                                value={pesanHentikan}
                                onChange={(e) => setPesanHentikan(e.target.value)}
                                placeholder="Mis. Pengerjaan dihentikan sementara karena pergantian perangkat, silakan hubungi pengawas..."
                                className={kelasInput}
                            />
                        </Field>

                        <div className="flex justify-end gap-2 pt-1">
                            <Tombol onClick={() => setModalHentikan(null)} disabled={memproses}>
                                Batal
                            </Tombol>
                            <Tombol
                                type="submit"
                                nada="bahaya"
                                disabled={memproses || pesanHentikan.trim().length < 4}
                            >
                                {memproses ? 'Menghentikan...' : 'Hentikan pengerjaan'}
                            </Tombol>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Modal Tambah Waktu */}
            <Modal
                judul="Tambah waktu pengerjaan"
                terbuka={modalWaktu !== null}
                padaTutup={() => !memproses && setModalWaktu(null)}
            >
                {modalWaktu && (
                    <form onSubmit={kirimTambahWaktu} className="space-y-3">
                        <p className="text-xs leading-relaxed text-ink-2">
                            Tambahkan durasi waktu pengerjaan untuk <strong>{modalWaktu.nama}</strong>{' '}
                            ({modalWaktu.ujian}).
                        </p>
                        <div className="flex flex-wrap items-center gap-1.5">
                            {[5, 10, 15, 30].map((m) => (
                                <button
                                    key={m}
                                    type="button"
                                    onClick={() => setMenitWaktu(m)}
                                    className={
                                        'rounded-wf border px-2.5 py-1 text-xs font-medium ' +
                                        (menitWaktu === m
                                            ? 'border-accent bg-accent text-on-accent'
                                            : 'border-line bg-surface-2 text-ink')
                                    }
                                >
                                    +{m} mnt
                                </button>
                            ))}
                            <input
                                type="number"
                                min={1}
                                max={180}
                                value={menitWaktu}
                                onChange={(e) => setMenitWaktu(Math.max(1, Math.min(180, Number(e.target.value) || 1)))}
                                className={kelasInput + ' w-20 py-1 text-xs'}
                            />
                        </div>
                        <Field label="Alasan penambahan waktu">
                            <textarea
                                rows={2}
                                value={alasanWaktu}
                                onChange={(e) => setAlasanWaktu(e.target.value)}
                                placeholder="Mis. Gangguan perangkat atau kendala jaringan saat ujian..."
                                className={kelasInput}
                            />
                        </Field>
                        <div className="flex justify-end gap-2 pt-1">
                            <Tombol onClick={() => setModalWaktu(null)} disabled={memproses}>
                                Batal
                            </Tombol>
                            <Tombol
                                type="submit"
                                nada="pri"
                                disabled={memproses || alasanWaktu.trim().length < 4}
                            >
                                {memproses ? 'Menyimpan...' : `Tambah +${menitWaktu} menit`}
                            </Tombol>
                        </div>
                    </form>
                )}
            </Modal>

            {/* Modal Reset Pengerjaan */}
            <Modal
                judul="Reset pengerjaan siswa"
                terbuka={modalReset !== null}
                padaTutup={() => !memproses && setModalReset(null)}
            >
                {modalReset && (
                    <form onSubmit={kirimReset} className="space-y-3">
                        <p className="text-xs leading-relaxed text-ink-2">
                            Attempt ke-{modalReset.attempt_ke} milik <strong>{modalReset.nama}</strong>{' '}
                            ({modalReset.ujian}) akan dibatalkan dan nilainya dihapus agar siswa dapat mengulang
                            dari soal pertama lewat gerbang ujian.
                        </p>

                        <Field
                            label="Alasan reset"
                            petunjuk="Tercatat di log aktivitas dan riwayat pengerjaan (min. 4 karakter)."
                        >
                            <input
                                type="text"
                                required
                                minLength={4}
                                maxLength={200}
                                value={alasanReset}
                                onChange={(e) => setAlasanReset(e.target.value)}
                                placeholder="Mis. Gangguan perangkat / jaringan di awal sesi"
                                className={kelasInput}
                            />
                        </Field>

                        <div className="flex justify-end gap-2 pt-1">
                            <Tombol onClick={() => setModalReset(null)} disabled={memproses}>
                                Batal
                            </Tombol>
                            <Tombol
                                type="submit"
                                nada="pri"
                                disabled={memproses || alasanReset.trim().length < 4}
                            >
                                {memproses ? 'Mereset...' : 'Reset pengerjaan'}
                            </Tombol>
                        </div>
                    </form>
                )}
            </Modal>
        </AdminLayout>
    );
}
