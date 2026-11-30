import { Head } from '@inertiajs/react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Chip, Inbox, Kotak, Tombol, TombolTautan } from '@/Components/ui';

type DokumenItem = {
    jenis: string;
    judul: string;
    ringkasan: string;
    meta: string;
};

type Props = {
    sekolah: string;
    dokumen: DokumenItem[];
};

export default function Unduhan({ sekolah, dokumen }: Props) {
    const [monokrom, setMonokrom] = useState(false);

    return (
        <AdminLayout
            judul="Pusat Unduhan Dokumen"
            breadcrumb={`/admin · Pengaturan Sistem · Unduhan · ${sekolah}`}
            aksi={
                <div className="flex items-center gap-2">
                    <Tombol
                        nada={monokrom ? 'pri' : 'sek'}
                        onClick={() => setMonokrom((v) => !v)}
                    >
                        {monokrom ? 'Mode PDF: Monokrom (Hemat Tinta)' : 'Mode PDF: Berwarna Tema'}
                    </Tombol>
                </div>
            }
        >
            <Head title="Unduhan Dokumen" />

            <div className="grid gap-4 md:grid-cols-2">
                {dokumen.map((d) => {
                    const href = monokrom
                        ? `/admin/unduhan/${d.jenis}/pdf?monokrom=1`
                        : `/admin/unduhan/${d.jenis}/pdf`;

                    return (
                        <Kotak key={d.jenis} judul={d.judul}>
                            <div className="flex h-full flex-col justify-between gap-4">
                                <div>
                                    <div className="mb-2 flex flex-wrap items-center gap-2">
                                        <Chip nada="info">PDF · A4 Portrait</Chip>
                                        <span className="font-mono text-[11px] text-ink-3">
                                            {d.meta}
                                        </span>
                                    </div>
                                    <p className="text-xs leading-relaxed text-ink-2">
                                        {d.ringkasan}
                                    </p>
                                </div>

                                <div className="flex flex-wrap items-center justify-end gap-2 border-t border-line pt-3">
                                    <TombolTautan href={href} target="_blank" rel="noreferrer">
                                        Unduh / Cetak PDF
                                    </TombolTautan>
                                </div>
                            </div>
                        </Kotak>
                    );
                })}
            </div>

            <div className="mt-4">
                <Inbox>
                    Nama dan NIP Kepala Sekolah pada QR tanda tangan diambil dari{' '}
                    <strong>Pengaturan Sekolah → Penandatangan dokumen cetak</strong>. Gunakan mode{' '}
                    <strong>Monokrom (Hemat Tinta)</strong> bila dokumen akan dicetak dalam jumlah
                    banyak.
                </Inbox>
            </div>
        </AdminLayout>
    );
}
