import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import { Chip, Inbox, Tombol, kelasInput, nadaStatus } from '@/Components/ui';

/**
 * Rincian paket soal — daftar butir lebar penuh & modal pemilih bank soal.
 *
 * Panel samping sempit dipindahkan ke modal agar daftar butir mendapat lebar
 * penuh (menampilkan teks soal, ringkasan opsi/kunci, tingkat, status, dan
 * media) sekaligus memberi ruang baca yang lega saat guru memilih soal dari
 * bank soal.
 */
type OpsiRingkas = {
    kunci: string;
    teks: string;
    benar: boolean;
};

type Butir = {
    id: number;
    question_id: number;
    kode: string | null;
    judul: string | null;
    jenis_pendek: string;
    jenis_label: string;
    objektif: boolean;
    poin: number;
    bobot_asli: number;
    poin_override: number | null;
    urutan: number;
    penulis: string | null;
    milik_saya: boolean;
    teks: string;
    tingkat: string | null;
    status: string;
    media: number;
    ada_pembahasan: boolean;
    opsi: OpsiRingkas[];
    ringkas_kunci: string | null;
};

type SoalBank = {
    id: number;
    kode: string;
    judul: string;
    jenis: string;
    jenis_pendek: string;
    jenis_label: string;
    objektif: boolean;
    bobot: number;
    penulis: string | null;
    milik_saya: boolean;
    dipakai: number;
    teks: string;
    tingkat: string | null;
    status: string;
    media: number;
    ada_pembahasan: boolean;
    opsi: OpsiRingkas[];
    ringkas_kunci: string | null;
};

type Paket = {
    id: number;
    kode: string;
    nama: string;
    mapel_id: number;
    mapel: string | null;
    tingkat: string | null;
    keterangan: string | null;
    status: string;
    penulis: string | null;
};

type Kisi = {
    tingkat: {
        mudah: number;
        sedang: number;
        sulit: number;
        belum_diatur: number;
    };
    jenis: Record<string, number>;
    peringatan: string[];
};

type Props = {
    paket: Paket;
    butir: Butir[];
    ringkasan: {
        butir: number;
        poin: number;
        objektif: number;
        uraian: number;
    };
    kisi?: Kisi;
    bank: SoalBank[];
    jenis: { nilai: string; label: string; pendek: string }[];
    bolehUbah: boolean;
};

const labelTingkat = (t: string | null): string => {
    if (t === 'mudah') return 'Mudah';
    if (t === 'sedang') return 'Sedang';
    if (t === 'sulit') return 'Sulit';
    return '—';
};

const labelStatusSoal = (s: string): string => {
    if (s === 'siap') return 'Siap';
    if (s === 'arsip') return 'Arsip';
    return 'Draft';
};

export default function PaketDetail({
    paket,
    butir,
    ringkasan,
    kisi,
    bank,
    jenis,
    bolehUbah,
}: Props) {
    const [modalBank, setModalBank] = useState(false);
    const [cariButir, setCariButir] = useState('');
    const [diperluas, setDiperluas] = useState<number[]>([]);
    const [identitas, setIdentitas] = useState(false);

    const butirTersaring = useMemo(() => {
        const q = cariButir.trim().toLowerCase();

        if (q === '') {
            return butir;
        }

        return butir.filter(
            (b) =>
                (b.judul ?? '').toLowerCase().includes(q) ||
                (b.kode ?? '').toLowerCase().includes(q) ||
                b.teks.toLowerCase().includes(q),
        );
    }, [butir, cariButir]);

    const toggleLuas = (id: number) => {
        setDiperluas((prev) =>
            prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id],
        );
    };

    const buang = (b: Butir) => {
        router.delete(`/guru/paket/${paket.id}/butir/${b.id}`, {
            preserveScroll: true,
        });
    };

    // Urutan naik/turun ditukar dengan tetangganya, lalu seluruh urutan
    // dikirim ulang. Mengirim satu pergeseran berarti server menghitung ulang
    // posisi dari keadaan yang mungkin sudah berubah sejak halaman dirender.
    const geser = (indeks: number, arah: -1 | 1) => {
        const tujuan = indeks + arah;

        if (tujuan < 0 || tujuan >= butir.length) {
            return;
        }

        const urutan = butir.map((b) => b.id);
        [urutan[indeks], urutan[tujuan]] = [urutan[tujuan], urutan[indeks]];

        router.put(`/guru/paket/${paket.id}/urutan`, { urutan }, { preserveScroll: true });
    };

    return (
        <GuruLayout
            judul={paket.nama}
            breadcrumb={`/guru/paket / ${paket.nama}`}
            aksi={
                <>
                    {/* Pratinjau SELALU ada, juga bagi Guru yang bukan
                        penulisnya. Membaca paket Guru lain adalah izin yang
                        memang diberikan (viewPaket), dan yang paling berguna
                        dari izin itu justru melihat isinya utuh sebelum
                        memutuskan memakainya sebagai acuan. */}
                    <Link
                        href={`/guru/paket/${paket.id}/pratinjau`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Pratinjau
                    </Link>
                    <a
                        href={`/guru/paket/${paket.id}/naskah?mode=soal`}
                        target="_blank"
                        rel="noreferrer"
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh Naskah
                    </a>
                    <a
                        href={`/guru/paket/${paket.id}/naskah?mode=kunci`}
                        target="_blank"
                        rel="noreferrer"
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh Kunci
                    </a>
                    {bolehUbah && (
                        <>
                            <button
                                type="button"
                                onClick={() => setIdentitas(true)}
                                className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                            >
                                Ubah identitas
                            </button>
                            <button
                                type="button"
                                onClick={() =>
                                    router.put(`/guru/paket/${paket.id}`, {
                                        name: paket.nama,
                                        grade_level: paket.tingkat,
                                        description: paket.keterangan,
                                        status: 'siap',
                                    })
                                }
                                // Tombol tetap AKTIF meski paketnya kosong: menonaktifkannya
                                // berarti Guru tidak pernah tahu MENGAPA ia tidak bisa
                                // menandai siap. Service menolaknya dengan pesan yang
                                // menjelaskan syaratnya.
                                className="rounded-wf border border-accent bg-accent px-3 py-1.5 text-xs font-medium text-on-accent hover:bg-accent/90"
                            >
                                Tandai siap
                            </button>
                        </>
                    )}
                </>
            }
        >
            <Head title={paket.nama} />

            <div className="mb-3 space-y-2">
                {!bolehUbah && (
                    <Inbox>
                        Paket ini disusun oleh <strong>{paket.penulis ?? 'Guru lain'}</strong>.
                        Anda boleh membacanya dan memakainya sebagai acuan, tetapi perubahan
                        hanya bisa dilakukan oleh penulisnya. Bila perlu menyesuaikan,
                        buat paket baru Anda sendiri.
                    </Inbox>
                )}

                <div className="flex flex-wrap items-center gap-2 text-xs text-ink-3">
                    <span className="font-mono text-ink-2">{paket.kode}</span>
                    <Chip nada={paket.status === 'siap' ? 'ok' : 'mute'}>
                        {paket.status === 'siap' ? 'Siap' : 'Draft'}
                    </Chip>
                    {paket.mapel && <span>{paket.mapel}</span>}
                    {paket.tingkat && <span>Kelas {paket.tingkat}</span>}
                    {paket.keterangan && <span className="italic">{paket.keterangan}</span>}
                </div>
            </div>

            {/* Empat KPI, bukan lima - Durasi adalah properti sesi ujian. */}
            <div className="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                <Kpi label="Butir" nilai={ringkasan.butir} />
                <Kpi label="Poin total" nilai={ringkasan.poin} />
                <Kpi label="Objektif" nilai={ringkasan.objektif} />
                <Kpi label="Uraian" nilai={ringkasan.uraian} />
            </div>

            {kisi && (
                <div className="mb-3 rounded-wf border border-line bg-surface p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                            Kisi-kisi &amp; Pemeriksa Paket
                        </p>
                        <div className="flex flex-wrap items-center gap-2 text-[11px] text-ink-3">
                            <span>
                                Mudah: <strong className="text-ink">{kisi.tingkat.mudah}</strong>
                            </span>
                            <span>
                                Sedang: <strong className="text-ink">{kisi.tingkat.sedang}</strong>
                            </span>
                            <span>
                                Sulit: <strong className="text-ink">{kisi.tingkat.sulit}</strong>
                            </span>
                            {kisi.tingkat.belum_diatur > 0 && (
                                <span>
                                    Belum diatur:{' '}
                                    <strong className="text-ink">{kisi.tingkat.belum_diatur}</strong>
                                </span>
                            )}
                        </div>
                    </div>
                    {Object.keys(kisi.jenis).length > 0 && (
                        <div className="mt-2 flex flex-wrap gap-1.5">
                            {Object.entries(kisi.jenis).map(([label, jumlah]) => (
                                <Chip key={label} nada="mute">
                                    {label}: {jumlah}
                                </Chip>
                            ))}
                        </div>
                    )}
                    {kisi.peringatan.length > 0 && (
                        <div className="mt-2 rounded-wf border border-warn/40 bg-warn/10 px-2.5 py-1.5 text-xs text-warn">
                            {kisi.peringatan.join(' · ')}
                        </div>
                    )}
                </div>
            )}

            {/* Bilah atas Daftar Butir (Full Width) */}
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="font-display text-sm font-semibold text-ink">
                        Daftar Butir Paket ({butir.length})
                    </h2>
                    {butir.length > 0 && (
                        <input
                            value={cariButir}
                            onChange={(e) => setCariButir(e.target.value)}
                            placeholder="Cari butir paket (teks, kode, judul)…"
                            className={kelasInput + ' w-64 max-w-full py-1 text-xs'}
                        />
                    )}
                </div>

                {bolehUbah && (
                    <Tombol nada="pri" onClick={() => setModalBank(true)}>
                        + Tambah dari bank soal ({bank.length} tersedia)
                    </Tombol>
                )}
            </div>

            {/* Daftar Butir Lebar Penuh dengan Detail Soal */}
            <div className="overflow-hidden rounded-wf border border-line bg-surface">
                <div className="hidden grid-cols-[64px_minmax(0,1fr)_140px_92px_124px] items-center gap-3 border-b border-line bg-surface-2/50 px-3 py-2 text-[11px] font-medium text-ink-3 md:grid">
                    <span>Urut</span>
                    <span>Detail Butir Soal</span>
                    <span>Jenis &amp; Tingkat</span>
                    <span>Poin</span>
                    <span className="text-right">Aksi</span>
                </div>

                {butir.length === 0 ? (
                    <div className="px-4 py-10 text-center">
                        <p className="text-sm text-ink-3">
                            {bolehUbah
                                ? 'Paket ini belum berisi butir soal.'
                                : 'Paket ini belum berisi butir.'}
                        </p>
                        {bolehUbah && (
                            <div className="mt-3">
                                <Tombol nada="pri" onClick={() => setModalBank(true)}>
                                    + Pilih soal dari bank soal ({bank.length} tersedia)
                                </Tombol>
                            </div>
                        )}
                    </div>
                ) : butirTersaring.length === 0 ? (
                    <div className="px-4 py-8 text-center text-sm text-ink-3">
                        Tidak ada butir yang cocok dengan pencarian "{cariButir}".
                    </div>
                ) : (
                    <div className="divide-y divide-line/60">
                        {butirTersaring.map((b) => {
                            const indeksAsli = butir.indexOf(b);
                            const luas = diperluas.includes(b.id);
                            const panjang = b.teks.length > 140 || b.teks.includes('\n');

                            return (
                                <div
                                    key={b.id}
                                    className="grid grid-cols-1 items-start gap-3 px-3 py-3 transition-colors hover:bg-accent-soft/30 md:grid-cols-[64px_minmax(0,1fr)_140px_92px_124px]"
                                >
                                    {/* Urut */}
                                    <div className="flex items-center gap-2 pt-0.5">
                                        <span className="min-w-[1.25rem] font-mono text-xs font-semibold text-ink">
                                            {b.urutan}
                                        </span>
                                        {bolehUbah && (
                                            <span className="flex flex-col leading-none">
                                                <button
                                                    type="button"
                                                    onClick={() => geser(indeksAsli, -1)}
                                                    disabled={
                                                        cariButir.trim() !== '' || indeksAsli === 0
                                                    }
                                                    aria-label="Naikkan urutan"
                                                    className="text-[10px] text-ink-3 hover:text-accent disabled:opacity-30"
                                                >
                                                    ▲
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => geser(indeksAsli, 1)}
                                                    disabled={
                                                        cariButir.trim() !== '' ||
                                                        indeksAsli === butir.length - 1
                                                    }
                                                    aria-label="Turunkan urutan"
                                                    className="text-[10px] text-ink-3 hover:text-accent disabled:opacity-30"
                                                >
                                                    ▼
                                                </button>
                                            </span>
                                        )}
                                    </div>

                                    {/* Detail Butir Soal */}
                                    <div className="min-w-0 space-y-1.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {b.kode && (
                                                <span className="rounded bg-accent-soft px-1.5 py-0.5 font-mono text-[11px] font-medium text-accent">
                                                    {b.kode}
                                                </span>
                                            )}
                                            <span className="text-sm font-medium text-ink">
                                                {b.judul || b.kode || 'Soal'}
                                            </span>
                                            <Chip nada={nadaStatus(b.status)}>
                                                {labelStatusSoal(b.status)}
                                            </Chip>
                                            {b.media > 0 && (
                                                <Chip nada="info">{b.media} media</Chip>
                                            )}
                                        </div>

                                        {b.teks && (
                                            <p
                                                className={
                                                    'text-xs leading-relaxed text-ink-2 ' +
                                                    (luas ? 'whitespace-pre-line' : 'line-clamp-2')
                                                }
                                            >
                                                {b.teks}
                                            </p>
                                        )}

                                        {b.opsi.length > 0 && (
                                            <div className="flex flex-wrap gap-1.5 pt-0.5">
                                                {b.opsi.map((o) => (
                                                    <span
                                                        key={o.kunci}
                                                        className={
                                                            'inline-flex max-w-[15rem] items-center gap-1 rounded-wf border px-2 py-0.5 text-[11px] ' +
                                                            (o.benar
                                                                ? 'border-ok/35 bg-ok-bg text-ok'
                                                                : 'border-line bg-surface-2/60 text-ink-2')
                                                        }
                                                    >
                                                        <strong className="font-mono text-[10px]">
                                                            {o.kunci}.{o.benar ? ' ✓' : ''}
                                                        </strong>
                                                        <span className="truncate">
                                                            {o.teks || '(media/kosong)'}
                                                        </span>
                                                    </span>
                                                ))}
                                            </div>
                                        )}

                                        {b.ringkas_kunci && (
                                            <p className="text-[11px] text-ink-2">
                                                {b.ringkas_kunci}
                                            </p>
                                        )}

                                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-ink-3">
                                            <span>
                                                {b.milik_saya
                                                    ? 'Penulis: Anda'
                                                    : `Penulis: ${b.penulis ?? 'Guru lain'}`}
                                            </span>
                                            <span>·</span>
                                            <span>
                                                {b.ada_pembahasan
                                                    ? 'Ada pembahasan'
                                                    : 'Tanpa pembahasan'}
                                            </span>
                                            {panjang && (
                                                <>
                                                    <span>·</span>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleLuas(b.id)}
                                                        className="font-medium text-accent hover:underline"
                                                    >
                                                        {luas ? 'Ringkas teks' : 'Lihat penuh'}
                                                    </button>
                                                </>
                                            )}
                                            {b.milik_saya && bolehUbah && (
                                                <>
                                                    <span>·</span>
                                                    <Link
                                                        href={`/guru/bank-soal/${b.question_id}/ubah`}
                                                        className="font-medium text-accent hover:underline"
                                                    >
                                                        Ubah soal
                                                    </Link>
                                                </>
                                            )}
                                        </div>
                                    </div>

                                    {/* Jenis & Tingkat */}
                                    <div className="flex flex-wrap items-center gap-1.5 md:flex-col md:items-start">
                                        <Chip nada={b.objektif ? 'mute' : 'info'}>
                                            {b.jenis_label}
                                        </Chip>
                                        <span className="text-[11px] text-ink-3">
                                            Tingkat: {labelTingkat(b.tingkat)}
                                        </span>
                                    </div>

                                    {/* Poin */}
                                    <div>
                                        <PoinButir
                                            butir={b}
                                            paketId={paket.id}
                                            aktif={bolehUbah}
                                        />
                                        <span className="mt-1 block text-[10px] text-ink-3">
                                            {b.poin_override !== null
                                                ? `Override (asli ${b.bobot_asli})`
                                                : `Bobot soal: ${b.bobot_asli}`}
                                        </span>
                                    </div>

                                    {/* Aksi */}
                                    <div className="flex flex-wrap items-center gap-2 md:justify-end">
                                        <Link
                                            href={`/guru/bank-soal/${b.question_id}/pratinjau`}
                                            className="rounded-wf border border-line bg-surface px-2.5 py-1 text-[11px] font-medium text-ink hover:bg-surface-2"
                                        >
                                            Pratinjau
                                        </Link>
                                        {bolehUbah && (
                                            <button
                                                type="button"
                                                onClick={() => buang(b)}
                                                className="text-xs text-bad hover:underline"
                                                title="Keluarkan dari paket - soalnya tetap ada di bank soal"
                                            >
                                                Buang
                                            </button>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            {modalBank && (
                <ModalBankSoal
                    paket={paket}
                    bank={bank}
                    jenis={jenis}
                    padaTutup={() => setModalBank(false)}
                />
            )}

            {identitas && (
                <FormIdentitas paket={paket} padaTutup={() => setIdentitas(false)} />
            )}
        </GuruLayout>
    );
}

/* --------------------------------------------------- Modal Pilih Bank Soal */

function ModalBankSoal({
    paket,
    bank,
    jenis,
    padaTutup,
}: {
    paket: Paket;
    bank: SoalBank[];
    jenis: { nilai: string; label: string; pendek: string }[];
    padaTutup: () => void;
}) {
    const [pilihBank, setPilihBank] = useState<number[]>([]);
    const [cari, setCari] = useState('');
    const [filterJenis, setFilterJenis] = useState('');
    const [filterTingkat, setFilterTingkat] = useState('');
    const [filterStatus, setFilterStatus] = useState('');
    const [mengirim, setMengirim] = useState(false);

    useEffect(() => {
        const dengar = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                padaTutup();
            }
        };
        document.addEventListener('keydown', dengar);
        return () => document.removeEventListener('keydown', dengar);
    }, [padaTutup]);

    const bankTersaring = useMemo(() => {
        const q = cari.trim().toLowerCase();

        return bank.filter((s) => {
            if (
                q !== '' &&
                !s.judul.toLowerCase().includes(q) &&
                !s.kode.toLowerCase().includes(q) &&
                !s.teks.toLowerCase().includes(q)
            ) {
                return false;
            }
            if (filterJenis !== '' && s.jenis !== filterJenis) {
                return false;
            }
            if (filterTingkat !== '' && s.tingkat !== filterTingkat) {
                return false;
            }
            if (filterStatus !== '' && s.status !== filterStatus) {
                return false;
            }
            return true;
        });
    }, [bank, cari, filterJenis, filterTingkat, filterStatus]);

    const totalPoinDipilih = useMemo(
        () =>
            bank
                .filter((s) => pilihBank.includes(s.id))
                .reduce((acc, s) => acc + s.bobot, 0),
        [bank, pilihBank],
    );

    const pilihSemuaTampil = () => {
        const idsTampil = bankTersaring.map((s) => s.id);
        setPilihBank((prev) => Array.from(new Set([...prev, ...idsTampil])));
    };

    const kosongkanPilihan = () => setPilihBank([]);

    const tambah = () => {
        if (pilihBank.length === 0 || mengirim) {
            return;
        }
        setMengirim(true);
        router.post(
            `/guru/paket/${paket.id}/butir`,
            { question_ids: pilihBank },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setPilihBank([]);
                    padaTutup();
                },
                onFinish: () => setMengirim(false),
            },
        );
    };

    return (
        <div
            className="fixed inset-0 z-40 flex items-start justify-center overflow-y-auto bg-ink/45 p-4 backdrop-blur-[2px] sm:p-6"
            onClick={(e) => {
                if (e.target === e.currentTarget) {
                    padaTutup();
                }
            }}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="modal-bank-soal-judul"
                className="my-auto flex max-h-[88vh] w-full max-w-4xl flex-col overflow-hidden rounded-wf border border-line bg-surface shadow-wf"
            >
                <header className="flex items-center gap-3 border-b border-line bg-surface-2/60 px-4 py-3">
                    <div className="min-w-0">
                        <h2
                            id="modal-bank-soal-judul"
                            className="font-display text-sm font-semibold text-ink"
                        >
                            Pilih Soal dari Bank Soal
                        </h2>
                        <p className="text-[11px] text-ink-3">
                            Mapel <strong>{paket.mapel ?? 'ini'}</strong> · Soal yang sudah ada di
                            paket tidak ditampilkan ulang.
                        </p>
                    </div>
                    <Chip nada="info">{bank.length} tersedia</Chip>
                    <button
                        type="button"
                        onClick={padaTutup}
                        aria-label="Tutup"
                        className="ml-auto grid size-9 shrink-0 place-items-center rounded-wf text-ink-3 hover:bg-surface-2 hover:text-ink"
                    >
                        &#10005;
                    </button>
                </header>

                <div className="space-y-2 border-b border-line bg-surface-2/30 px-4 py-2.5">
                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            value={cari}
                            onChange={(e) => setCari(e.target.value)}
                            placeholder="Cari judul, kode soal, atau isi pertanyaan…"
                            className={kelasInput + ' min-w-[14rem] flex-1'}
                        />
                        <select
                            value={filterJenis}
                            onChange={(e) => setFilterJenis(e.target.value)}
                            aria-label="Filter jenis soal"
                            className={kelasInput + ' w-auto max-w-[11rem]'}
                        >
                            <option value="">Semua jenis</option>
                            {jenis.map((j) => (
                                <option key={j.nilai} value={j.nilai}>
                                    {j.label}
                                </option>
                            ))}
                        </select>
                        <select
                            value={filterTingkat}
                            onChange={(e) => setFilterTingkat(e.target.value)}
                            aria-label="Filter tingkat kesulitan"
                            className={kelasInput + ' w-auto max-w-[9.5rem]'}
                        >
                            <option value="">Semua tingkat</option>
                            <option value="mudah">Mudah</option>
                            <option value="sedang">Sedang</option>
                            <option value="sulit">Sulit</option>
                        </select>
                        <select
                            value={filterStatus}
                            onChange={(e) => setFilterStatus(e.target.value)}
                            aria-label="Filter status soal"
                            className={kelasInput + ' w-auto max-w-[9rem]'}
                        >
                            <option value="">Semua status</option>
                            <option value="siap">Siap</option>
                            <option value="draft">Draft</option>
                            <option value="arsip">Arsip</option>
                        </select>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] text-ink-3">
                        <span>
                            Menampilkan {bankTersaring.length} dari {bank.length} soal tersedia
                        </span>
                        {bankTersaring.length > 0 && (
                            <span className="flex items-center gap-3">
                                <button
                                    type="button"
                                    onClick={pilihSemuaTampil}
                                    className="font-medium text-accent hover:underline"
                                >
                                    Pilih semua yang tampil
                                </button>
                                {pilihBank.length > 0 && (
                                    <button
                                        type="button"
                                        onClick={kosongkanPilihan}
                                        className="text-ink-3 hover:text-ink hover:underline"
                                    >
                                        Kosongkan pilihan
                                    </button>
                                )}
                            </span>
                        )}
                    </div>
                </div>

                <div className="flex-1 space-y-2.5 overflow-y-auto p-4">
                    {bankTersaring.length === 0 ? (
                        <p className="py-10 text-center text-sm text-ink-3">
                            {bank.length === 0
                                ? 'Tidak ada soal lain untuk mapel ini di bank soal.'
                                : 'Tidak ada soal yang cocok dengan pencarian atau saringan ini.'}
                        </p>
                    ) : (
                        bankTersaring.map((s) => {
                            const terpilih = pilihBank.includes(s.id);

                            return (
                                <label
                                    key={s.id}
                                    className={
                                        'flex cursor-pointer items-start gap-3 rounded-wf border p-3 transition-colors ' +
                                        (terpilih
                                            ? 'border-accent bg-accent-soft/45'
                                            : 'border-line bg-surface hover:border-ink-3/50 hover:bg-surface-2/40')
                                    }
                                >
                                    <input
                                        type="checkbox"
                                        checked={terpilih}
                                        onChange={(e) =>
                                            setPilihBank((p) =>
                                                e.target.checked
                                                    ? [...p, s.id]
                                                    : p.filter((x) => x !== s.id),
                                            )
                                        }
                                        className="mt-1 size-4 shrink-0"
                                    />

                                    <div className="min-w-0 flex-1 space-y-1.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="rounded bg-accent-soft px-1.5 py-0.5 font-mono text-[11px] font-medium text-accent">
                                                {s.kode}
                                            </span>
                                            <span className="text-sm font-medium text-ink">
                                                {s.judul}
                                            </span>
                                            <div className="ml-auto flex flex-wrap items-center gap-1.5">
                                                <Chip nada={nadaStatus(s.status)}>
                                                    {labelStatusSoal(s.status)}
                                                </Chip>
                                                <Chip nada={s.objektif ? 'mute' : 'info'}>
                                                    {s.jenis_pendek}
                                                </Chip>
                                                <Chip nada="mute">{labelTingkat(s.tingkat)}</Chip>
                                                <Chip nada="mute">{s.bobot} poin</Chip>
                                            </div>
                                        </div>

                                        {s.teks && (
                                            <p className="text-xs leading-relaxed text-ink-2">
                                                {s.teks}
                                            </p>
                                        )}

                                        {(s.opsi.length > 0 || s.ringkas_kunci || s.penulis) && (
                                            <div
                                                className={
                                                    'space-y-1.5 rounded-wf border border-line/70 px-2.5 py-2 ' +
                                                    (terpilih ? 'bg-surface' : 'bg-surface-2/50')
                                                }
                                            >
                                                {s.opsi.length > 0 && (
                                                    <div className="flex flex-wrap gap-1.5">
                                                        {s.opsi.map((o) => (
                                                            <span
                                                                key={o.kunci}
                                                                className={
                                                                    'inline-flex max-w-[16rem] items-center gap-1 rounded-wf border px-2 py-0.5 text-[11px] ' +
                                                                    (o.benar
                                                                        ? 'border-ok/35 bg-ok-bg text-ok'
                                                                        : 'border-line bg-surface text-ink-2')
                                                                }
                                                            >
                                                                <strong className="font-mono text-[10px]">
                                                                    {o.kunci}.{o.benar ? ' ✓' : ''}
                                                                </strong>
                                                                <span className="truncate">
                                                                    {o.teks || '(media/kosong)'}
                                                                </span>
                                                            </span>
                                                        ))}
                                                    </div>
                                                )}

                                                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-ink-3">
                                                    <span>
                                                        Penulis:{' '}
                                                        <strong className="font-medium text-ink-2">
                                                            {s.milik_saya
                                                                ? `${s.penulis ?? 'Anda'} (Milik saya)`
                                                                : s.penulis ?? 'Guru lain'}
                                                        </strong>
                                                    </span>
                                                    {s.media > 0 && (
                                                        <>
                                                            <span>·</span>
                                                            <span>{s.media} lampiran media</span>
                                                        </>
                                                    )}
                                                    {s.ada_pembahasan && (
                                                        <>
                                                            <span>·</span>
                                                            <span>Ada pembahasan</span>
                                                        </>
                                                    )}
                                                    {s.dipakai > 0 && (
                                                        <>
                                                            <span>·</span>
                                                            <span>
                                                                Dipakai di {s.dipakai} paket lain
                                                            </span>
                                                        </>
                                                    )}
                                                    {s.ringkas_kunci && (
                                                        <>
                                                            <span>·</span>
                                                            <span>{s.ringkas_kunci}</span>
                                                        </>
                                                    )}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </label>
                            );
                        })
                    )}
                </div>

                <footer className="flex flex-wrap items-center justify-between gap-2 border-t border-line bg-surface-2/60 px-4 py-3">
                    <span className="text-xs text-ink-2">
                        {pilihBank.length === 0 ? (
                            'Belum ada soal dipilih.'
                        ) : (
                            <>
                                <strong>{pilihBank.length} soal dipilih</strong> · estimasi
                                tambahan{' '}
                                <strong>
                                    +{Number(totalPoinDipilih.toFixed(2))} poin
                                </strong>{' '}
                                ke paket
                            </>
                        )}
                    </span>

                    <div className="flex items-center gap-2">
                        <Tombol onClick={padaTutup}>Batal</Tombol>
                        <Tombol
                            nada="pri"
                            onClick={tambah}
                            disabled={pilihBank.length === 0 || mengirim}
                        >
                            {pilihBank.length > 0
                                ? `Tambahkan ${pilihBank.length} butir ke paket`
                                : 'Tambah butir'}
                        </Tombol>
                    </div>
                </footer>
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ KPI */

function Kpi({ label, nilai }: { label: string; nilai: number }) {
    return (
        <div className="rounded-wf border border-line bg-surface px-3 py-2">
            <span className="block text-[10px] font-medium tracking-wide text-ink-3 uppercase">
                {label}
            </span>
            <span className="font-display text-lg font-semibold text-ink">
                {nilai.toLocaleString('id-ID')}
            </span>
        </div>
    );
}

/* --------------------------------------------------------- Poin per butir */

/**
 * Poin butir, dapat disunting di tempat.
 *
 * Kosong berarti "pakai bobot soalnya" - dan itu permintaan yang berbeda dari
 * nol. Nol berarti soal bonus yang dikerjakan tetapi tidak dihitung; kosong
 * berarti ikut bobot soalnya.
 */
function PoinButir({
    butir,
    paketId,
    aktif,
}: {
    butir: Butir;
    paketId: number;
    aktif: boolean;
}) {
    const [nilai, setNilai] = useState(
        butir.poin_override !== null ? String(butir.poin_override) : '',
    );

    if (!aktif) {
        return <span className="font-mono text-xs text-ink-2">{butir.poin}</span>;
    }

    const simpan = () => {
        const dikirim = nilai.trim() === '' ? null : nilai.trim();

        router.put(
            `/guru/paket/${paketId}/butir/${butir.id}`,
            { poin: dikirim },
            { preserveScroll: true },
        );
    };

    return (
        <input
            value={nilai}
            onChange={(e) => setNilai(e.target.value)}
            onBlur={simpan}
            onKeyDown={(e) => {
                if (e.key === 'Enter') {
                    e.currentTarget.blur();
                }
            }}
            placeholder={String(butir.poin)}
            title="Kosongkan untuk memakai bobot soalnya"
            className="w-16 rounded-wf border border-line bg-surface px-1.5 py-1 font-mono text-xs text-ink outline-none focus:border-accent"
        />
    );
}

/* ------------------------------------------------------- Ubah identitas */

function FormIdentitas({ paket, padaTutup }: { paket: Paket; padaTutup: () => void }) {
    const form = useForm({
        name: paket.nama,
        grade_level: paket.tingkat ?? '',
        description: paket.keterangan ?? '',
    });

    return (
        <div className="fixed inset-0 z-40 flex items-start justify-center overflow-y-auto bg-ink/30 p-4 sm:p-8">
            <div className="w-full max-w-lg rounded-wf border border-line bg-surface shadow-wf">
                <header className="border-b border-line px-4 py-3">
                    <h2 className="font-display text-sm font-semibold text-ink">
                        Ubah identitas paket
                    </h2>
                </header>

                <div className="space-y-3 p-4">
                    <label className="block">
                        <span className="mb-1 block text-xs font-medium text-ink-2">
                            Nama paket
                        </span>
                        <input
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            className={kelasInput}
                        />
                        {form.errors.name && (
                            <span className="mt-1 block text-[11px] text-bad">
                                {form.errors.name}
                            </span>
                        )}
                    </label>

                    <label className="block">
                        <span className="mb-1 block text-xs font-medium text-ink-2">
                            Tingkat kelas
                        </span>
                        <input
                            value={form.data.grade_level}
                            onChange={(e) => form.setData('grade_level', e.target.value)}
                            className={kelasInput}
                        />
                    </label>

                    <label className="block">
                        <span className="mb-1 block text-xs font-medium text-ink-2">
                            Keterangan
                        </span>
                        <textarea
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                            rows={2}
                            className={kelasInput}
                        />
                    </label>

                    <p className="text-[11px] text-ink-3">
                        Mata pelajaran tidak dapat dipindah: butir di paket ini dipilih
                        dari mapel asalnya.
                    </p>

                    <div className="flex justify-end gap-2">
                        <Tombol onClick={padaTutup}>Batal</Tombol>
                        <Tombol
                            nada="pri"
                            disabled={form.processing}
                            onClick={() =>
                                form.put(`/guru/paket/${paket.id}`, {
                                    preserveScroll: true,
                                    onSuccess: padaTutup,
                                })
                            }
                        >
                            Simpan
                        </Tombol>
                    </div>
                </div>
            </div>
        </div>
    );
}
