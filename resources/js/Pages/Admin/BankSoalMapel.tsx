import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Chip, Modal, Tombol, kelasInput, nadaStatus, pakaiFilter } from '@/Components/ui';
import { Html } from '@/Components/PratinjauButir';

/**
 * Bank soal versi Admin (Laman 2: Daftar Bank Soal per Mapel + Modal Detail).
 */

type Baris = {
    id: number;
    kode: string | null;
    judul: string | null;
    cuplikan: string;
    jenis: string;
    jenis_label: string;
    jenis_pendek: string;
    tingkat: string | null;
    penulis: string | null;
    dipakai: number;
    status: string;
    status_label: string;
};

type Media = {
    id: number;
    tipe: string;
    mime: string | null;
    nama: string | null;
    ukuran: number;
    url: string;
    gambar: boolean;
};

type Opsi = {
    option_key: string;
    content_json: Record<string, unknown> | null;
    is_correct: boolean;
    position: number;
    media: Media[];
};

type Pratinjau = {
    id: number;
    kode: string | null;
    judul: string | null;
    jenis: string;
    jenis_label: string;
    tingkat: string | null;
    status: string;
    status_label: string;
    mapel: string | null;
    penulis: string | null;
    prompt: { teks?: string } | null;
    kunci: Record<string, unknown> | null;
    skor: Record<string, unknown> | null;
    pembahasan: { teks?: string } | null;
    pemakaian: number;
    opsi: Opsi[];
    butir: {
        item_key: string | null;
        item_group: string | null;
        content_json: Record<string, unknown> | null;
        position: number;
    }[];
    rubrik: { criterion: string; description: string | null; max_score: number }[];
    media: Media[];
};

type PaketBaris = {
    id: number;
    kode: string;
    nama: string;
    tingkat: string | null;
    keterangan: string | null;
    status: string;
    status_label: string;
    butir: number;
    dipakai: number;
    penulis: string | null;
};

type PaketButir = {
    id: number;
    question_id: number;
    urutan: number;
    kode: string | null;
    judul: string | null;
    jenis: string | null;
    jenis_pendek: string | null;
    jenis_label: string | null;
    poin: number;
    penulis: string | null;
    status: string | null;
    status_label: string | null;
};

type PaketPratinjau = {
    id: number;
    kode: string;
    nama: string;
    mapel: string | null;
    tingkat: string | null;
    keterangan: string | null;
    status: string;
    status_label: string;
    penulis: string | null;
    pemakaian: number;
    total_poin: number;
    butir: PaketButir[];
};

type Props = {
    mapel: { id: number; kode: string | null; nama: string };
    tab: 'soal' | 'paket';
    baris: {
        data: Baris[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    terpilih: Pratinjau | null;
    paketBaris: {
        data: PaketBaris[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    paketTerpilih: PaketPratinjau | null;
    paketJumlah: number;
    statusPaket: { nilai: string; label: string }[];
    filter: {
        cari: string;
        jenis: string;
        tingkat: string;
        status: string;
        soal: number | null;
        paket_cari: string;
        paket_status: string;
        paket: number | null;
    };
    jumlah: number;
    jenis: { nilai: string; label: string; pendek: string }[];
    status: { nilai: string; label: string }[];
    pengguna: string;
};

export default function BankSoalMapel({
    mapel,
    tab,
    baris,
    terpilih,
    paketBaris,
    paketTerpilih,
    paketJumlah,
    statusPaket,
    filter,
    jumlah,
    jenis,
    status,
}: Props) {
    const jalur = `/admin/bank-soal/mapel/${mapel.id}`;

    const f = pakaiFilter(jalur, {
        cari: filter.cari,
        jenis: filter.jenis,
        tingkat: filter.tingkat,
        status: filter.status,
    });

    const [tabAktif, setTabAktif] = useState<'soal' | 'paket'>(tab);
    const [paketCari, setPaketCari] = useState<string>(filter.paket_cari ?? '');
    const [paketStatus, setPaketStatus] = useState<string>(filter.paket_status ?? '');
    const [dibuka, setDibuka] = useState<number | null>(filter.soal);
    const [paketDibuka, setPaketDibuka] = useState<number | null>(filter.paket);
    const [paketUjiCoba, setPaketUjiCoba] = useState<{
        id: number;
        kode: string;
        nama: string;
        butir: number;
    } | null>(null);

    useEffect(() => {
        setTabAktif(tab);
    }, [tab]);

    useEffect(() => {
        setPaketCari(filter.paket_cari ?? '');
        setPaketStatus(filter.paket_status ?? '');
    }, [filter.paket_cari, filter.paket_status]);

    useEffect(() => {
        setDibuka(filter.soal);
    }, [filter.soal]);

    useEffect(() => {
        setPaketDibuka(filter.paket);
    }, [filter.paket]);

    const paramsDasar = (tujuanTab: 'soal' | 'paket' = tabAktif) => ({
        ...(tujuanTab === 'paket' ? { tab: 'paket' } : {}),
        ...(filter.cari ? { cari: filter.cari } : {}),
        ...(filter.jenis ? { jenis: filter.jenis } : {}),
        ...(filter.tingkat ? { tingkat: filter.tingkat } : {}),
        ...(filter.status ? { status: filter.status } : {}),
        ...(paketCari ? { paket_cari: paketCari } : {}),
        ...(paketStatus ? { paket_status: paketStatus } : {}),
    });

    const gantiTab = (tujuan: 'soal' | 'paket') => {
        setTabAktif(tujuan);
        router.get(jalur, paramsDasar(tujuan), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const terapkanFilterPaket = (cariBaru: string, statusBaru: string) => {
        router.get(
            jalur,
            {
                tab: 'paket',
                ...(filter.cari ? { cari: filter.cari } : {}),
                ...(filter.jenis ? { jenis: filter.jenis } : {}),
                ...(filter.tingkat ? { tingkat: filter.tingkat } : {}),
                ...(filter.status ? { status: filter.status } : {}),
                ...(cariBaru ? { paket_cari: cariBaru } : {}),
                ...(statusBaru ? { paket_status: statusBaru } : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const buka = (id: number | null) => {
        setDibuka(id);

        router.get(
            jalur,
            {
                ...paramsDasar(),
                ...(id === null ? {} : { soal: id }),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const bukaPaket = (id: number | null) => {
        setPaketDibuka(id);

        router.get(
            jalur,
            {
                ...paramsDasar('paket'),
                ...(id === null ? {} : { paket: id }),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const indeksAktif =
        terpilih === null ? -1 : baris.data.findIndex((b) => b.id === terpilih.id);
    const soalSebelumnya = indeksAktif > 0 ? baris.data[indeksAktif - 1] : null;
    const soalBerikutnya =
        indeksAktif >= 0 && indeksAktif < baris.data.length - 1
            ? baris.data[indeksAktif + 1]
            : null;

    const indeksPaketAktif =
        paketTerpilih === null
            ? -1
            : paketBaris.data.findIndex((p) => p.id === paketTerpilih.id);
    const paketSebelumnya =
        indeksPaketAktif > 0 ? paketBaris.data[indeksPaketAktif - 1] : null;
    const paketBerikutnya =
        indeksPaketAktif >= 0 && indeksPaketAktif < paketBaris.data.length - 1
            ? paketBaris.data[indeksPaketAktif + 1]
            : null;

    return (
        <AdminLayout
            judul={`Bank soal · ${mapel.nama}`}
            breadcrumb={`/admin · Bank soal · ${mapel.nama}`}
            aksi={
                <div className="flex items-center gap-2">
                    <span className="text-[11px] text-ink-3">
                        {jumlah.toLocaleString('id-ID')} soal ·{' '}
                        {paketJumlah.toLocaleString('id-ID')} paket
                    </span>
                    <Link
                        href="/admin/bank-soal"
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        ← Semua mapel
                    </Link>
                </div>
            }
        >
            <Head title={`Bank soal · ${mapel.nama}`} />

            <div className="mb-3 flex items-center gap-1 border-b border-line">
                <button
                    type="button"
                    onClick={() => gantiTab('soal')}
                    className={
                        'border-b-2 px-3 py-2 text-xs font-medium transition-colors ' +
                        (tabAktif === 'soal'
                            ? 'border-accent text-accent'
                            : 'border-transparent text-ink-3 hover:text-ink')
                    }
                >
                    Bank soal{' '}
                    <span className="ml-1 rounded bg-surface-2 px-1.5 py-0.5 font-mono text-[10px] text-ink-2">
                        {jumlah.toLocaleString('id-ID')}
                    </span>
                </button>
                <button
                    type="button"
                    onClick={() => gantiTab('paket')}
                    className={
                        'border-b-2 px-3 py-2 text-xs font-medium transition-colors ' +
                        (tabAktif === 'paket'
                            ? 'border-accent text-accent'
                            : 'border-transparent text-ink-3 hover:text-ink')
                    }
                >
                    Paket soal{' '}
                    <span className="ml-1 rounded bg-surface-2 px-1.5 py-0.5 font-mono text-[10px] text-ink-2">
                        {paketJumlah.toLocaleString('id-ID')}
                    </span>
                </button>
            </div>

            {tabAktif === 'soal' ? (
                <>
                    <div className="mb-3 flex flex-wrap items-center gap-2">
                <input
                    value={f.nilai.cari ?? ''}
                    onChange={(e) => f.ubah('cari', e.target.value)}
                    placeholder="Cari judul atau kode soal..."
                    className={kelasInput + ' max-w-xs'}
                />

                <select
                    value={f.nilai.jenis ?? ''}
                    onChange={(e) => f.ubah('jenis', e.target.value)}
                    className={kelasInput + ' w-auto'}
                >
                    <option value="">Semua jenis</option>
                    {jenis.map((j) => (
                        <option key={j.nilai} value={j.nilai}>
                            {j.label}
                        </option>
                    ))}
                </select>

                <select
                    value={f.nilai.status ?? ''}
                    onChange={(e) => f.ubah('status', e.target.value)}
                    className={kelasInput + ' w-auto'}
                >
                    <option value="">Semua status</option>
                    {status.map((s) => (
                        <option key={s.nilai} value={s.nilai}>
                            {s.label}
                        </option>
                    ))}
                </select>

                {mapel.kode && (
                    <span className="ml-auto font-mono text-[11px] text-ink-3">
                        Kode mapel: {mapel.kode}
                    </span>
                )}
            </div>

            <section className="overflow-hidden rounded-wf border border-line bg-surface">
                {baris.data.length === 0 ? (
                    <div className="px-4 py-8 text-center">
                        <p className="text-sm leading-relaxed text-ink-2">
                            Belum ada soal pada mata pelajaran ini atau tidak ada yang cocok dengan
                            penyaring.
                        </p>
                    </div>
                ) : (
                    <table className="w-full text-left text-xs">
                        <thead className="bg-surface-2/60 text-[10px] uppercase tracking-wide text-ink-3">
                            <tr>
                                <th className="w-24 px-3 py-2 font-medium">Kode</th>
                                <th className="px-3 py-2 font-medium">Soal</th>
                                <th className="w-20 px-3 py-2 font-medium">Jenis</th>
                                <th className="hidden w-20 px-3 py-2 font-medium sm:table-cell">
                                    Tingkat
                                </th>
                                <th className="hidden w-36 px-3 py-2 font-medium md:table-cell">
                                    Penulis
                                </th>
                                <th className="hidden w-16 px-3 py-2 text-right font-medium sm:table-cell">
                                    Dipakai
                                </th>
                                <th className="w-20 px-3 py-2 font-medium">Status</th>
                                <th className="w-20 px-3 py-2 text-right font-medium">Detail</th>
                            </tr>
                        </thead>
                        <tbody>
                            {baris.data.map((b) => (
                                <tr
                                    key={b.id}
                                    onClick={() => buka(b.id)}
                                    className={
                                        'cursor-pointer border-t border-line/60 ' +
                                        (dibuka === b.id
                                            ? 'bg-accent-soft/40'
                                            : 'hover:bg-surface-2/50')
                                    }
                                >
                                    <td className="px-3 py-2 font-mono text-ink-2">
                                        {b.kode ?? '—'}
                                    </td>
                                    <td className="max-w-0 px-3 py-2">
                                        <span className="block truncate font-medium text-ink">
                                            {b.judul ?? 'Tanpa judul'}
                                        </span>
                                        <span className="block truncate text-[11px] text-ink-3">
                                            {b.cuplikan || 'Teks soal kosong'}
                                        </span>
                                    </td>
                                    <td className="px-3 py-2">
                                        <Chip nada={b.jenis === 'uraian' ? 'warn' : 'mute'}>
                                            {b.jenis_pendek}
                                        </Chip>
                                    </td>
                                    <td className="hidden px-3 py-2 text-ink-2 sm:table-cell">
                                        {b.tingkat ?? '—'}
                                    </td>
                                    <td className="hidden truncate px-3 py-2 text-ink-2 md:table-cell">
                                        {b.penulis ?? '—'}
                                    </td>
                                    <td className="hidden px-3 py-2 text-right font-mono text-ink-2 sm:table-cell">
                                        {b.dipakai > 0 ? b.dipakai : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Chip nada={nadaStatus(b.status)}>{b.status_label}</Chip>
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        <button
                                            type="button"
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                buka(b.id);
                                            }}
                                            className="text-xs font-medium text-accent hover:underline"
                                        >
                                            Lihat
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}

                {baris.links.length > 3 && (
                    <div className="flex flex-wrap items-center gap-1 border-t border-line px-3 py-2 text-[11px]">
                        {baris.links
                            .filter((l) => l.url !== null)
                            .map((l, i) => (
                                <Link
                                    key={i}
                                    href={l.url as string}
                                    preserveScroll
                                    className={
                                        'rounded-wf border px-2 py-1 ' +
                                        (l.active
                                            ? 'border-accent bg-accent-soft text-accent'
                                            : 'border-line text-ink-2 hover:bg-surface-2')
                                    }
                                    dangerouslySetInnerHTML={{ __html: l.label }}
                                />
                            ))}
                    </div>
                )}
            </section>
                </>
            ) : (
                <>
                    <div className="mb-3 flex flex-wrap items-center gap-2">
                        <input
                            value={paketCari}
                            onChange={(e) => {
                                const nilai = e.target.value;
                                setPaketCari(nilai);
                                terapkanFilterPaket(nilai, paketStatus);
                            }}
                            placeholder="Cari nama, kode, atau keterangan paket..."
                            className={kelasInput + ' max-w-xs'}
                        />

                        <select
                            value={paketStatus}
                            onChange={(e) => {
                                const nilai = e.target.value;
                                setPaketStatus(nilai);
                                terapkanFilterPaket(paketCari, nilai);
                            }}
                            className={kelasInput + ' w-auto'}
                        >
                            <option value="">Semua status</option>
                            {statusPaket.map((s) => (
                                <option key={s.nilai} value={s.nilai}>
                                    {s.label}
                                </option>
                            ))}
                        </select>

                        {mapel.kode && (
                            <span className="ml-auto font-mono text-[11px] text-ink-3">
                                Kode mapel: {mapel.kode}
                            </span>
                        )}
                    </div>

                    <section className="overflow-hidden rounded-wf border border-line bg-surface">
                        {paketBaris.data.length === 0 ? (
                            <div className="px-4 py-8 text-center">
                                <p className="text-sm leading-relaxed text-ink-2">
                                    Belum ada paket soal pada mata pelajaran ini atau tidak ada yang
                                    cocok dengan penyaring.
                                </p>
                            </div>
                        ) : (
                            <table className="w-full text-left text-xs">
                                <thead className="bg-surface-2/60 text-[10px] uppercase tracking-wide text-ink-3">
                                    <tr>
                                        <th className="w-24 px-3 py-2 font-medium">Kode</th>
                                        <th className="px-3 py-2 font-medium">Paket soal</th>
                                        <th className="hidden w-20 px-3 py-2 font-medium sm:table-cell">
                                            Tingkat
                                        </th>
                                        <th className="w-16 px-3 py-2 text-right font-medium">
                                            Butir
                                        </th>
                                        <th className="hidden w-36 px-3 py-2 font-medium md:table-cell">
                                            Penulis
                                        </th>
                                        <th className="hidden w-16 px-3 py-2 text-right font-medium sm:table-cell">
                                            Dipakai
                                        </th>
                                        <th className="w-20 px-3 py-2 font-medium">Status</th>
                                        <th className="w-56 px-3 py-2 text-right font-medium">
                                            Aksi
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {paketBaris.data.map((p) => (
                                        <tr
                                            key={p.id}
                                            onClick={() => bukaPaket(p.id)}
                                            className={
                                                'cursor-pointer border-t border-line/60 ' +
                                                (paketDibuka === p.id
                                                    ? 'bg-accent-soft/40'
                                                    : 'hover:bg-surface-2/50')
                                            }
                                        >
                                            <td className="px-3 py-2 font-mono text-ink-2">
                                                {p.kode}
                                            </td>
                                            <td className="max-w-0 px-3 py-2">
                                                <span className="block truncate font-medium text-ink">
                                                    {p.nama}
                                                </span>
                                                {p.keterangan && (
                                                    <span className="block truncate text-[11px] text-ink-3">
                                                        {p.keterangan}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="hidden px-3 py-2 text-ink-2 sm:table-cell">
                                                {p.tingkat ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 text-right font-mono text-ink-2">
                                                {p.butir}
                                            </td>
                                            <td className="hidden truncate px-3 py-2 text-ink-2 md:table-cell">
                                                {p.penulis ?? '—'}
                                            </td>
                                            <td className="hidden px-3 py-2 text-right font-mono text-ink-2 sm:table-cell">
                                                {p.dipakai > 0 ? p.dipakai : '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Chip nada={nadaStatus(p.status)}>
                                                    {p.status_label}
                                                </Chip>
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                <div
                                                    className="inline-flex items-center gap-2.5"
                                                    onClick={(e) => e.stopPropagation()}
                                                >
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setPaketUjiCoba({
                                                                id: p.id,
                                                                kode: p.kode,
                                                                nama: p.nama,
                                                                butir: p.butir,
                                                            })
                                                        }
                                                        className="rounded-wf bg-accent px-2 py-0.5 text-[11px] font-medium text-on-accent hover:opacity-90"
                                                    >
                                                        Uji coba siswa
                                                    </button>
                                                    <Link
                                                        href={`/admin/bank-soal/paket/${p.id}/pratinjau`}
                                                        className="text-xs font-medium text-ink-2 hover:text-accent hover:underline"
                                                    >
                                                        Pratinjau
                                                    </Link>
                                                    <a
                                                        href={`/admin/bank-soal/paket/${p.id}/naskah?mode=soal`}
                                                        className="text-xs font-medium text-ink-2 hover:text-accent hover:underline"
                                                    >
                                                        PDF
                                                    </a>
                                                    <button
                                                        type="button"
                                                        onClick={() => bukaPaket(p.id)}
                                                        className="text-xs font-medium text-accent hover:underline"
                                                    >
                                                        Lihat
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {paketBaris.links.length > 3 && (
                            <div className="flex flex-wrap items-center gap-1 border-t border-line px-3 py-2 text-[11px]">
                                {paketBaris.links
                                    .filter((l) => l.url !== null)
                                    .map((l, i) => (
                                        <Link
                                            key={i}
                                            href={l.url as string}
                                            preserveScroll
                                            className={
                                                'rounded-wf border px-2 py-1 ' +
                                                (l.active
                                                    ? 'border-accent bg-accent-soft text-accent'
                                                    : 'border-line text-ink-2 hover:bg-surface-2')
                                            }
                                            dangerouslySetInnerHTML={{ __html: l.label }}
                                        />
                                    ))}
                            </div>
                        )}
                    </section>
                </>
            )}

            <Modal
                judul={
                    terpilih
                        ? `${terpilih.kode ? terpilih.kode + ' · ' : ''}${terpilih.judul ?? 'Detail bank soal'}`
                        : 'Detail bank soal'
                }
                terbuka={terpilih !== null}
                padaTutup={() => buka(null)}
            >
                {terpilih !== null && (
                    <IsiModalSoal
                        pratinjau={terpilih}
                        adaSebelumnya={soalSebelumnya !== null}
                        adaBerikutnya={soalBerikutnya !== null}
                        padaSebelumnya={() => soalSebelumnya && buka(soalSebelumnya.id)}
                        padaBerikutnya={() => soalBerikutnya && buka(soalBerikutnya.id)}
                        padaTutup={() => buka(null)}
                    />
                )}
            </Modal>

            <Modal
                judul={
                    paketTerpilih
                        ? `${paketTerpilih.kode} · ${paketTerpilih.nama}`
                        : 'Detail paket soal'
                }
                terbuka={paketTerpilih !== null}
                padaTutup={() => bukaPaket(null)}
            >
                {paketTerpilih !== null && (
                    <IsiModalPaket
                        paket={paketTerpilih}
                        adaSebelumnya={paketSebelumnya !== null}
                        adaBerikutnya={paketBerikutnya !== null}
                        padaSebelumnya={() => paketSebelumnya && bukaPaket(paketSebelumnya.id)}
                        padaBerikutnya={() => paketBerikutnya && bukaPaket(paketBerikutnya.id)}
                        padaLihatSoal={(questionId) => buka(questionId)}
                        padaUjiCoba={() =>
                            setPaketUjiCoba({
                                id: paketTerpilih.id,
                                kode: paketTerpilih.kode,
                                nama: paketTerpilih.nama,
                                butir: paketTerpilih.butir.length,
                            })
                        }
                        padaTutup={() => bukaPaket(null)}
                    />
                )}
            </Modal>

            <Modal
                judul={
                    paketUjiCoba
                        ? `Uji coba laman siswa · ${paketUjiCoba.kode}`
                        : 'Uji coba laman siswa'
                }
                terbuka={paketUjiCoba !== null}
                padaTutup={() => setPaketUjiCoba(null)}
            >
                {paketUjiCoba !== null && (
                    <ModalPratinjauSiswa
                        paket={paketUjiCoba}
                        padaTutup={() => setPaketUjiCoba(null)}
                    />
                )}
            </Modal>
        </AdminLayout>
    );
}

function IsiModalSoal({
    pratinjau: s,
    adaSebelumnya,
    adaBerikutnya,
    padaSebelumnya,
    padaBerikutnya,
    padaTutup,
}: {
    pratinjau: Pratinjau;
    adaSebelumnya: boolean;
    adaBerikutnya: boolean;
    padaSebelumnya: () => void;
    padaBerikutnya: () => void;
    padaTutup: () => void;
}) {
    const adaPembahasan = stripTag(s.pembahasan?.teks ?? '') !== '';

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-1.5">
                <Chip nada={s.jenis === 'uraian' ? 'warn' : 'mute'}>{s.jenis_label}</Chip>
                <Chip nada={nadaStatus(s.status)}>{s.status_label}</Chip>
                {s.tingkat && <Chip nada="mute">{s.tingkat}</Chip>}
            </div>

            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 rounded-wf border border-line bg-surface-2/40 px-3 py-2.5 text-xs sm:grid-cols-4">
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Mapel</dt>
                    <dd className="mt-0.5 font-medium text-ink">{s.mapel ?? '—'}</dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Penulis</dt>
                    <dd className="mt-0.5 font-medium text-ink">{s.penulis ?? 'Tanpa penulis'}</dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Tingkat</dt>
                    <dd className="mt-0.5 font-medium text-ink">{s.tingkat ?? '—'}</dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Dipakai</dt>
                    <dd className="mt-0.5 font-medium text-ink">
                        {s.pemakaian > 0 ? `${s.pemakaian} paket` : 'belum dipakai'}
                    </dd>
                </div>
            </dl>

            <Bagian judul="Teks soal">
                <Html nilai={s.prompt?.teks} kosong="Teks soal kosong." />
            </Bagian>

            {s.opsi.length > 0 && (
                <Bagian judul="Pilihan jawaban">
                    <ul className="space-y-1.5">
                        {[...s.opsi]
                            .sort((a, b) => a.position - b.position)
                            .map((o) => (
                                <li
                                    key={o.option_key}
                                    className={
                                        'flex items-start gap-2 rounded-wf border px-2.5 py-1.5 ' +
                                        (o.is_correct
                                            ? 'border-ok/40 bg-ok-bg'
                                            : 'border-line/60 bg-surface')
                                    }
                                >
                                    <span className="font-mono text-xs font-medium text-ink-3">
                                        {o.option_key.toUpperCase()}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <Html nilai={o.content_json?.teks} />
                                    </span>
                                    {o.is_correct && <Chip nada="ok">kunci</Chip>}
                                </li>
                            ))}
                    </ul>
                </Bagian>
            )}

            {s.butir.length > 0 && (
                <Bagian judul="Butir">
                    <ul className="space-y-1">
                        {[...s.butir]
                            .sort((a, b) => a.position - b.position)
                            .map((b, i) => (
                                <li key={i} className="flex items-start gap-1.5 text-xs text-ink">
                                    <span className="mt-1 font-mono text-[10px] text-ink-3">
                                        {b.item_key ?? b.position}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <Html nilai={b.content_json?.teks} />
                                    </span>
                                </li>
                            ))}
                    </ul>
                </Bagian>
            )}

            <Bagian judul="Kunci">
                <Kunci kunci={s.kunci} />
            </Bagian>

            {s.rubrik.length > 0 && (
                <Bagian judul="Rubrik penilaian">
                    <ul className="space-y-1">
                        {s.rubrik.map((r, i) => (
                            <li key={i} className="flex items-baseline gap-2 text-xs">
                                <span className="min-w-0 flex-1 text-ink">{r.criterion}</span>
                                <span className="shrink-0 font-mono text-ink-3">
                                    maks {r.max_score}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Bagian>
            )}

            {s.media.length > 0 && (
                <Bagian judul="Media">
                    <div className="space-y-1">
                        {s.media.map((m) => (
                            <div key={m.id} className="text-xs text-ink-2">
                                <span className="font-mono uppercase text-ink-3">{m.tipe}</span>{' '}
                                <a
                                    href={m.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="text-accent hover:underline"
                                >
                                    {m.nama ?? 'berkas'}
                                </a>
                            </div>
                        ))}
                    </div>
                </Bagian>
            )}

            {adaPembahasan && (
                <Bagian judul="Pembahasan">
                    <Html nilai={s.pembahasan?.teks} />
                </Bagian>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
                <div className="flex items-center gap-2">
                    <Tombol disabled={!adaSebelumnya} onClick={padaSebelumnya}>
                        ← Sebelumnya
                    </Tombol>
                    <Tombol disabled={!adaBerikutnya} onClick={padaBerikutnya}>
                        Berikutnya →
                    </Tombol>
                </div>
                <Tombol nada="pri" onClick={padaTutup}>
                    Tutup
                </Tombol>
            </div>
        </div>
    );
}

function IsiModalPaket({
    paket: p,
    adaSebelumnya,
    adaBerikutnya,
    padaSebelumnya,
    padaBerikutnya,
    padaLihatSoal,
    padaUjiCoba,
    padaTutup,
}: {
    paket: PaketPratinjau;
    adaSebelumnya: boolean;
    adaBerikutnya: boolean;
    padaSebelumnya: () => void;
    padaBerikutnya: () => void;
    padaLihatSoal: (questionId: number) => void;
    padaUjiCoba: () => void;
    padaTutup: () => void;
}) {
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-1.5">
                <Chip nada={nadaStatus(p.status)}>{p.status_label}</Chip>
                {p.tingkat && <Chip nada="mute">{p.tingkat}</Chip>}
            </div>

            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 rounded-wf border border-line bg-surface-2/40 px-3 py-2.5 text-xs sm:grid-cols-4">
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Mapel</dt>
                    <dd className="mt-0.5 font-medium text-ink">{p.mapel ?? '—'}</dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Penulis</dt>
                    <dd className="mt-0.5 font-medium text-ink">{p.penulis ?? 'Tanpa penulis'}</dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Isi paket</dt>
                    <dd className="mt-0.5 font-medium text-ink">
                        {p.butir.length} soal · {p.total_poin} poin
                    </dd>
                </div>
                <div>
                    <dt className="text-[10px] uppercase tracking-wide text-ink-3">Dipakai</dt>
                    <dd className="mt-0.5 font-medium text-ink">
                        {p.pemakaian > 0 ? `${p.pemakaian} event` : 'belum dipakai'}
                    </dd>
                </div>
            </dl>

            {p.keterangan && (
                <Bagian judul="Keterangan">
                    <p className="whitespace-pre-wrap text-xs leading-relaxed text-ink-2">
                        {p.keterangan}
                    </p>
                </Bagian>
            )}

            <Bagian judul={`Daftar soal (${p.butir.length})`}>
                {p.butir.length === 0 ? (
                    <p className="text-xs text-ink-3">Paket ini belum memiliki butir soal.</p>
                ) : (
                    <div className="overflow-hidden rounded-wf border border-line/80">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-surface-2/60 text-[10px] uppercase tracking-wide text-ink-3">
                                <tr>
                                    <th className="w-10 px-2.5 py-1.5 font-medium">#</th>
                                    <th className="px-2.5 py-1.5 font-medium">Soal</th>
                                    <th className="w-16 px-2.5 py-1.5 font-medium">Jenis</th>
                                    <th className="w-14 px-2.5 py-1.5 text-right font-medium">
                                        Poin
                                    </th>
                                    <th className="w-16 px-2.5 py-1.5 text-right font-medium">
                                        Aksi
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {p.butir.map((b) => (
                                    <tr key={b.id} className="border-t border-line/60">
                                        <td className="px-2.5 py-1.5 font-mono text-ink-3">
                                            {b.urutan}
                                        </td>
                                        <td className="max-w-0 px-2.5 py-1.5">
                                            <span className="block truncate font-medium text-ink">
                                                {b.kode ? `${b.kode} · ` : ''}
                                                {b.judul ?? 'Tanpa judul'}
                                            </span>
                                            {b.penulis && (
                                                <span className="block truncate text-[10px] text-ink-3">
                                                    {b.penulis}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-2.5 py-1.5">
                                            {b.jenis_pendek ? (
                                                <Chip nada={b.jenis === 'uraian' ? 'warn' : 'mute'}>
                                                    {b.jenis_pendek}
                                                </Chip>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="px-2.5 py-1.5 text-right font-mono text-ink-2">
                                            {b.poin}
                                        </td>
                                        <td className="px-2.5 py-1.5 text-right">
                                            <button
                                                type="button"
                                                onClick={() => padaLihatSoal(b.question_id)}
                                                className="text-xs font-medium text-accent hover:underline"
                                            >
                                                Lihat
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Bagian>

            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
                <div className="flex flex-wrap items-center gap-2">
                    <Tombol disabled={!adaSebelumnya} onClick={padaSebelumnya}>
                        ← Sebelumnya
                    </Tombol>
                    <Tombol disabled={!adaBerikutnya} onClick={padaBerikutnya}>
                        Berikutnya →
                    </Tombol>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        onClick={padaUjiCoba}
                        className="rounded-wf border border-accent bg-accent-soft px-3 py-1.5 text-xs font-medium text-accent hover:bg-accent hover:text-on-accent"
                    >
                        Uji coba laman siswa
                    </button>
                    <Link
                        href={`/admin/bank-soal/paket/${p.id}/pratinjau`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Pratinjau lengkap
                    </Link>
                    <a
                        href={`/admin/bank-soal/paket/${p.id}/naskah?mode=soal`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh Naskah PDF
                    </a>
                    <a
                        href={`/admin/bank-soal/paket/${p.id}/naskah?mode=kunci`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh Kunci PDF
                    </a>
                    <Tombol nada="pri" onClick={padaTutup}>
                        Tutup
                    </Tombol>
                </div>
            </div>
        </div>
    );
}

function Bagian({ judul, children }: { judul: string; children: React.ReactNode }) {
    return (
        <section className="border-t border-line/60 pt-2.5">
            <h3 className="mb-1.5 text-[10px] font-medium uppercase tracking-wide text-ink-3">
                {judul}
            </h3>
            {children}
        </section>
    );
}

function Kunci({ kunci }: { kunci: Record<string, unknown> | null }) {
    if (kunci === null || Object.keys(kunci).length === 0) {
        return <p className="text-xs text-bad">Kunci belum diisi.</p>;
    }

    const rumpang = kunci.rumpang;

    if (Array.isArray(rumpang)) {
        return (
            <ul className="space-y-1">
                {rumpang.map((varian, i) => (
                    <li key={i} className="flex items-baseline gap-2 text-xs">
                        <span className="w-5 shrink-0 text-center font-mono text-[10px] text-accent">
                            {i + 1}
                        </span>
                        <span className="min-w-0 flex-1 text-ink">
                            {Array.isArray(varian) ? varian.join(' / ') : String(varian)}
                        </span>
                    </li>
                ))}
            </ul>
        );
    }

    const nilai = Object.values(kunci)
        .map((v) => (Array.isArray(v) ? v.join(', ') : String(v)))
        .filter((v) => v !== '');

    return (
        <p className="break-words font-mono text-xs leading-relaxed text-ink">
            {nilai.length > 0 ? nilai.join(' · ') : '—'}
        </p>
    );
}

function stripTag(html: string): string {
    return html
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/(p|div|li)>/gi, '\n')
        .replace(/<[^>]+>/g, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

type SesiPratinjauBaris = {
    id: number;
    token: string;
    url: string;
    duration_minutes: number;
    shuffle_questions: boolean;
    expires_at: string;
    expires_at_label: string;
    sisa_detik: number;
    created_at_label: string | null;
    pembuat: string | null;
};

function bacaXsrfToken(): string {
    const cocok = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    if (cocok) {
        return decodeURIComponent(cocok[1]);
    }

    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

function ModalPratinjauSiswa({
    paket,
    padaTutup,
}: {
    paket: { id: number; kode: string; nama: string; butir: number };
    padaTutup: () => void;
}) {
    const [durasi, setDurasi] = useState(30);
    const [acak, setAcak] = useState(false);
    const [daftar, setDaftar] = useState<SesiPratinjauBaris[]>([]);
    const [memuat, setMemuat] = useState(true);
    const [membuat, setMembuat] = useState(false);
    const [mematikanId, setMematikanId] = useState<number | null>(null);
    const [galat, setGalat] = useState<string | null>(null);
    const [tersalinId, setTersalinId] = useState<number | null>(null);

    useEffect(() => {
        let aktif = true;
        setMemuat(true);
        setGalat(null);

        fetch(`/admin/bank-soal/paket/${paket.id}/pratinjau-siswa`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        })
            .then(async (res) => {
                if (!res.ok) {
                    throw new Error('Gagal memuat daftar tautan pratinjau.');
                }

                return (await res.json()) as { daftar?: SesiPratinjauBaris[] };
            })
            .then((data) => {
                if (aktif) {
                    setDaftar(data.daftar ?? []);
                }
            })
            .catch((e: unknown) => {
                if (aktif) {
                    setGalat(e instanceof Error ? e.message : 'Gagal memuat data.');
                }
            })
            .finally(() => {
                if (aktif) {
                    setMemuat(false);
                }
            });

        return () => {
            aktif = false;
        };
    }, [paket.id]);

    const buatSesi = async () => {
        setMembuat(true);
        setGalat(null);

        try {
            const res = await fetch(`/admin/bank-soal/paket/${paket.id}/pratinjau-siswa`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': bacaXsrfToken(),
                },
                body: JSON.stringify({
                    duration_minutes: durasi,
                    shuffle_questions: acak,
                }),
            });

            const json = (await res.json().catch(() => null)) as {
                daftar?: SesiPratinjauBaris[];
                message?: string;
            } | null;

            if (!res.ok) {
                throw new Error(json?.message ?? 'Gagal membuat tautan pratinjau.');
            }

            setDaftar(json?.daftar ?? []);
        } catch (e: unknown) {
            setGalat(e instanceof Error ? e.message : 'Gagal membuat tautan.');
        } finally {
            setMembuat(false);
        }
    };

    const matikanSesi = async (sesiId: number) => {
        setMematikanId(sesiId);
        setGalat(null);

        try {
            const res = await fetch(`/admin/bank-soal/pratinjau-siswa/${sesiId}/matikan`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': bacaXsrfToken(),
                },
            });

            const json = (await res.json().catch(() => null)) as {
                daftar?: SesiPratinjauBaris[];
            } | null;

            if (!res.ok) {
                throw new Error('Gagal mematikan sesi pratinjau.');
            }

            setDaftar(json?.daftar ?? []);
        } catch (e: unknown) {
            setGalat(e instanceof Error ? e.message : 'Gagal mematikan sesi.');
        } finally {
            setMematikanId(null);
        }
    };

    const salin = async (sesi: SesiPratinjauBaris) => {
        try {
            await navigator.clipboard.writeText(sesi.url);
            setTersalinId(sesi.id);
            window.setTimeout(() => setTersalinId((prev) => (prev === sesi.id ? null : prev)), 2000);
        } catch {
            setGalat('Tidak bisa menyalin otomatis; pilih dan salin URL secara manual.');
        }
    };

    return (
        <div className="space-y-4 text-xs">
            <div>
                <p className="font-medium text-ink">{paket.nama}</p>
                <p className="mt-0.5 text-[11px] text-ink-3">
                    {paket.butir} butir soal · Dibuka memakai layar pengerjaan siswa asli
                    (KaTeX, gambar + zoom, isian) tanpa menulis jawaban atau nilai ke database.
                </p>
            </div>

            {galat && (
                <div className="rounded-wf border border-bad/40 bg-bad-bg px-3 py-2 text-[11px] text-bad">
                    {galat}
                </div>
            )}

            <section className="space-y-2.5 rounded-wf border border-line bg-surface-2/40 p-3">
                <h3 className="text-[11px] font-semibold text-ink">Buat tautan acak sementara</h3>

                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-[11px] text-ink-2">Masa aktif:</span>
                    {[15, 30, 60].map((m) => (
                        <button
                            key={m}
                            type="button"
                            onClick={() => setDurasi(m)}
                            className={
                                'rounded-wf border px-2.5 py-1 text-[11px] font-medium ' +
                                (durasi === m
                                    ? 'border-accent bg-accent text-on-accent'
                                    : 'border-line bg-surface text-ink-2 hover:bg-surface-2')
                            }
                        >
                            {m} menit
                        </button>
                    ))}
                    <label className="ml-1 inline-flex items-center gap-1 text-[11px] text-ink-2">
                        <span>Kustom:</span>
                        <input
                            type="number"
                            min={5}
                            max={240}
                            value={durasi}
                            onChange={(e) =>
                                setDurasi(Math.min(240, Math.max(5, Number(e.target.value) || 5)))
                            }
                            className={kelasInput + ' w-16 py-1 text-center font-mono'}
                        />
                        <span>mnt</span>
                    </label>
                </div>

                <label className="inline-flex cursor-pointer items-center gap-2 text-[11px] text-ink-2">
                    <input
                        type="checkbox"
                        checked={acak}
                        onChange={(e) => setAcak(e.target.checked)}
                        className="rounded border-line"
                    />
                    <span>Acak urutan soal pada sesi pratinjau</span>
                </label>

                <div>
                    <Tombol nada="pri" disabled={membuat || paket.butir === 0} onClick={buatSesi}>
                        {membuat ? 'Membuat URL…' : 'Buat URL acak sekarang'}
                    </Tombol>
                    {paket.butir === 0 && (
                        <span className="ml-2 text-[11px] text-warn">
                            Paket belum punya butir soal.
                        </span>
                    )}
                </div>
            </section>

            <section className="space-y-2">
                <h3 className="text-[11px] font-semibold text-ink">
                    Tautan aktif ({daftar.length})
                </h3>

                {memuat ? (
                    <p className="text-[11px] text-ink-3">Memuat tautan aktif…</p>
                ) : daftar.length === 0 ? (
                    <p className="rounded-wf border border-dashed border-line px-3 py-3 text-center text-[11px] text-ink-3">
                        Belum ada tautan pratinjau yang aktif untuk paket ini.
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {daftar.map((s) => (
                            <li
                                key={s.id}
                                className="space-y-2 rounded-wf border border-line bg-surface p-2.5"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Chip nada="ok">
                                        Aktif · sampai {s.expires_at_label} (
                                        {Math.max(1, Math.ceil(s.sisa_detik / 60))} mnt lagi)
                                    </Chip>
                                    {s.shuffle_questions && <Chip nada="mute">soal diacak</Chip>}
                                </div>

                                <input
                                    readOnly
                                    value={s.url}
                                    onClick={(e) => (e.target as HTMLInputElement).select()}
                                    className={kelasInput + ' font-mono text-[11px]'}
                                />

                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => void salin(s)}
                                        className="rounded-wf border border-line bg-surface px-2.5 py-1 text-[11px] font-medium text-ink hover:bg-surface-2"
                                    >
                                        {tersalinId === s.id ? 'Tersalin ✓' : 'Salin tautan'}
                                    </button>
                                    <a
                                        href={s.url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="rounded-wf border border-accent bg-accent px-2.5 py-1 text-[11px] font-medium text-on-accent hover:opacity-90"
                                    >
                                        Buka laman siswa ↗
                                    </a>
                                    <button
                                        type="button"
                                        disabled={mematikanId === s.id}
                                        onClick={() => void matikanSesi(s.id)}
                                        className="ml-auto rounded-wf border border-bad/40 bg-bad-bg px-2.5 py-1 text-[11px] font-medium text-bad hover:opacity-85 disabled:opacity-50"
                                    >
                                        {mematikanId === s.id ? 'Mematikan…' : 'Matikan sesi'}
                                    </button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <div className="flex justify-end border-t border-line pt-2.5">
                <Tombol onClick={padaTutup}>Tutup</Tombol>
            </div>
        </div>
    );
}
