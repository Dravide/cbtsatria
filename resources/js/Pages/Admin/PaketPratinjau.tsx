import { Head, Link } from '@inertiajs/react';
import { useMemo } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Chip, Kotak } from '@/Components/ui';
import { ButirPratinjau, KartuButir } from '@/Components/PratinjauButir';

type Paket = {
    id: number;
    kode: string | null;
    nama: string;
    mapel_id: number | null;
    mapel: string | null;
    tingkat: string | null;
    keterangan: string | null;
    status: string;
    status_label: string;
    penulis: string | null;
};

type Props = {
    paket: Paket;
    butir: ButirPratinjau[];
};

export default function PaketPratinjau({ paket, butir }: Props) {
    const ringkas = useMemo(() => {
        const poin = butir.reduce((t, b) => t + (b.poin ?? 0), 0);
        const jenis = new Map<string, number>();

        for (const b of butir) {
            jenis.set(b.jenis_label, (jenis.get(b.jenis_label) ?? 0) + 1);
        }

        return {
            poin,
            jenis: [...jenis.entries()].sort((a, b) => b[1] - a[1]),
            bermedia: butir.filter((b) => b.media.length > 0).length,
            seratus: Math.abs(poin - 100) < 0.001,
        };
    }, [butir]);

    const tautanKembali = paket.mapel_id
        ? `/admin/bank-soal/mapel/${paket.mapel_id}?tab=paket`
        : '/admin/bank-soal';

    return (
        <AdminLayout
            judul={`Pratinjau · ${paket.nama}`}
            breadcrumb={`/admin · Bank soal · ${paket.mapel ?? 'Mapel'} · Pratinjau paket`}
            aksi={
                <div className="flex flex-wrap items-center gap-2 print:hidden">
                    <a
                        href={`/admin/bank-soal/paket/${paket.id}/naskah?mode=soal`}
                        className="rounded-wf border border-accent bg-accent px-3 py-1.5 text-xs font-medium text-on-accent hover:bg-accent/90"
                    >
                        Unduh Naskah PDF
                    </a>
                    <a
                        href={`/admin/bank-soal/paket/${paket.id}/naskah?mode=kunci`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Unduh Kunci PDF
                    </a>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Cetak (Browser)
                    </button>
                    <Link
                        href={tautanKembali}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        ← Kembali
                    </Link>
                </div>
            }
        >
            <Head title={`Pratinjau · ${paket.nama}`} />

            <div className="mb-3 flex flex-wrap items-center gap-2 text-xs text-ink-3">
                {paket.kode && (
                    <span className="rounded bg-accent-soft px-1.5 py-0.5 font-mono text-[10px] font-medium text-accent">
                        {paket.kode}
                    </span>
                )}
                <Chip nada={paket.status === 'siap' ? 'ok' : 'mute'}>{paket.status_label}</Chip>
                {paket.mapel && <span>{paket.mapel}</span>}
                {paket.tingkat && <span>Kelas {paket.tingkat}</span>}
                {paket.penulis && <span>Penyusun: {paket.penulis}</span>}
                {paket.keterangan && <span className="italic">{paket.keterangan}</span>}
            </div>

            <div className="mb-3">
                <Kotak judul="Ringkasan paket">
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <Angka label="Butir" nilai={String(butir.length)} />
                        <Angka
                            label="Poin total"
                            nilai={String(ringkas.poin)}
                            nada={ringkas.seratus ? 'ok' : undefined}
                            catatan={ringkas.seratus ? 'tepat 100' : 'bukan skala 100'}
                        />
                        <Angka
                            label="Jenis dipakai"
                            nilai={String(ringkas.jenis.length)}
                            catatan={ringkas.jenis.length === 1 ? 'satu jenis saja' : 'beragam'}
                        />
                        <Angka
                            label="Berisi media"
                            nilai={String(ringkas.bermedia)}
                            catatan={ringkas.bermedia === 0 ? 'tanpa gambar' : 'ada gambar'}
                        />
                    </div>

                    <div className="mt-3 flex flex-wrap gap-2 border-t border-line pt-3">
                        {ringkas.jenis.map(([label, jumlah]) => (
                            <span
                                key={label}
                                className="rounded-wf border border-line bg-surface-2/50 px-2 py-0.5 text-[11px] text-ink-2"
                            >
                                {label} <span className="font-mono text-ink-3">{jumlah}</span>
                            </span>
                        ))}
                    </div>
                </Kotak>
            </div>

            {butir.length === 0 ? (
                <Kotak judul="Isi paket">
                    <p className="text-sm text-ink-2">Paket ini belum memiliki butir soal.</p>
                </Kotak>
            ) : (
                <div className="space-y-3">
                    {butir.map((b) => (
                        <KartuButir key={b.id} butir={b} />
                    ))}
                </div>
            )}
        </AdminLayout>
    );
}

function Angka({
    label,
    nilai,
    catatan,
    nada,
}: {
    label: string;
    nilai: string;
    catatan?: string;
    nada?: 'ok';
}) {
    return (
        <div>
            <span className="block text-[11px] uppercase tracking-wide text-ink-3">{label}</span>
            <span className={'block font-mono text-lg ' + (nada === 'ok' ? 'text-ok' : 'text-ink')}>
                {nilai}
            </span>
            {catatan && <span className="block text-[11px] text-ink-3">{catatan}</span>}
        </div>
    );
}
