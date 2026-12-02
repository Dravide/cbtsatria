import { Head, Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { tanyaTeks } from '@/Components/dialog';
import { Chip, Kotak, Tombol, TombolTautan, kelasInput } from '@/Components/ui';

type Baris = {
    peserta_id: number;
    nama: string;
    ruang_id: number;
    ruang: string;
    sesi: string;
    ujian: string | null;
    alasan: string | null;
    pelanggaran: number;
    dikunci_jam: string | null;
};

type Props = {
    event: { id: number; kode: string; nama: string; status: string; status_label: string };
    baris: Baris[];
    angka: {
        terkunci: number;
        ruang_terdampak: number;
    };
};

const SELANG_SEGARKAN_MS = 5_000;

export default function MonitoringTerkunci({ event, baris, angka }: Props) {
    const [cari, setCari] = useState('');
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
    const sedangMenyegarRef = useRef(false);

    const segarkanSekarang = useCallback(() => {
        if (sedangMenyegarRef.current || memproses) {
            return;
        }

        sedangMenyegarRef.current = true;
        setMenyegarkan(true);

        router.reload({
            only: ['baris', 'angka'],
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
    }, [memproses]);

    useEffect(() => {
        if (!autoSegar) {
            return;
        }

        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                segarkanSekarang();
            }
        }, SELANG_SEGARKAN_MS);

        const saatTerlihat = () => {
            if (document.visibilityState === 'visible') {
                segarkanSekarang();
            }
        };

        document.addEventListener('visibilitychange', saatTerlihat);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', saatTerlihat);
        };
    }, [autoSegar, segarkanSekarang]);

    const bukaSemua = async () => {
        const alasan = await tanyaTeks({
            judul: `Buka kunci ${baris.length} siswa?`,
            pesan: 'Seluruh siswa yang sedang terkunci pada event ini akan dibuka kuncinya. Penghitung pelanggaran tidak direset, dan pembukaannya tetap tercatat.',
            label: 'Alasan (opsional)',
            wajib: false,
            nilaiAwal: 'Dibuka massal dari daftar siswa terkunci Admin',
            labelYa: 'Buka kunci semua',
        });

        if (alasan === null) {
            return;
        }

        router.post(
            `/admin/events/${event.id}/monitoring/terkunci/buka-semua`,
            { alasan },
            {
                preserveScroll: true,
                onStart: () => setMemproses(true),
                onFinish: () => setMemproses(false),
            },
        );
    };

    const tersaring = baris.filter((b) => {
        const q = cari.trim().toLowerCase();
        if (!q) {
            return true;
        }
        return (
            b.nama.toLowerCase().includes(q) ||
            b.ruang.toLowerCase().includes(q) ||
            b.sesi.toLowerCase().includes(q) ||
            (b.ujian ?? '').toLowerCase().includes(q)
        );
    });

    return (
        <AdminLayout
            judul="Siswa terkunci (ke-block)"
            breadcrumb={`/admin/events · ${event.kode} · Monitoring · Siswa terkunci`}
            aksi={
                <div className="flex flex-wrap items-center gap-2">
                    {baris.length > 0 && (
                        <Tombol nada="pri" disabled={memproses} onClick={bukaSemua}>
                            {memproses
                                ? 'Membuka kunci...'
                                : `Buka kunci semua (${baris.length})`}
                        </Tombol>
                    )}
                    <TombolTautan href={`/admin/events/${event.id}/monitoring`}>
                        Kembali ke monitoring
                    </TombolTautan>
                </div>
            }
        >
            <Head title={`Siswa terkunci · ${event.nama}`} />

            <div className="mb-3 grid gap-3 sm:grid-cols-2">
                <div className="rounded-wf border border-line bg-surface px-4 py-3">
                    <p className="text-xs text-ink-3">Siswa terkunci saat ini</p>
                    <p
                        className={
                            'mt-1 font-mono text-2xl font-medium ' +
                            (angka.terkunci > 0 ? 'text-bad' : 'text-ok')
                        }
                    >
                        {angka.terkunci.toLocaleString('id-ID')}
                    </p>
                </div>
                <div className="rounded-wf border border-line bg-surface px-4 py-3">
                    <p className="text-xs text-ink-3">Ruang terdampak</p>
                    <p className="mt-1 font-mono text-2xl font-medium text-ink">
                        {angka.ruang_terdampak.toLocaleString('id-ID')}
                    </p>
                </div>
            </div>

            <div className="mb-3">
                <Kotak>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <input
                            type="search"
                            value={cari}
                            onChange={(e) => setCari(e.target.value)}
                            placeholder="Cari nama siswa, ruang (R-01), sesi, atau mapel..."
                            className={kelasInput + ' max-w-md'}
                        />
                        <div className="flex flex-wrap items-center gap-2 text-xs text-ink-3">
                            <span className="font-mono text-[11px]">
                                Diperbarui {diperbaruiPada}
                            </span>
                            <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-wf border border-line bg-surface-2 px-2.5 py-1 text-[11px] font-medium text-ink-2">
                                <input
                                    type="checkbox"
                                    checked={autoSegar}
                                    onChange={(e) => setAutoSegar(e.target.checked)}
                                    className="rounded border-line-2 text-accent"
                                />
                                Otomatis (5d)
                            </label>
                            <Tombol onClick={segarkanSekarang} disabled={menyegarkan || memproses}>
                                {menyegarkan ? 'Menyegarkan...' : 'Segarkan'}
                            </Tombol>
                        </div>
                    </div>
                </Kotak>
            </div>

            <div className="overflow-x-auto rounded-wf border border-line bg-surface">
                <table className="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr className="border-b border-line bg-surface-2/60 text-[11px] uppercase text-ink-3">
                            <th className="px-3 py-2">Siswa</th>
                            <th className="px-3 py-2">Sesi &amp; Ruang</th>
                            <th className="px-3 py-2">Alasan Terkunci</th>
                            <th className="px-3 py-2">Jam</th>
                            <th className="px-3 py-2 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-line">
                        {tersaring.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="px-3 py-8 text-center text-ink-3">
                                    {baris.length === 0
                                        ? 'Tidak ada siswa yang sedang terkunci (ke-block) pada event ini.'
                                        : 'Tidak ada siswa terkunci yang cocok dengan pencarian.'}
                                </td>
                            </tr>
                        ) : (
                            tersaring.map((b) => (
                                <tr key={b.peserta_id}>
                                    <td className="px-3 py-2.5 font-medium text-ink">{b.nama}</td>
                                    <td className="px-3 py-2.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <Chip nada="mute">
                                                {b.sesi} · {b.ruang}
                                            </Chip>
                                            {b.ujian && (
                                                <span className="text-ink-2">{b.ujian}</span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2.5 text-ink-2">
                                        {b.alasan ?? 'Melebihi ambang pelanggaran'} (
                                        <span className="font-mono">{b.pelanggaran}×</span>)
                                    </td>
                                    <td className="px-3 py-2.5 font-mono text-ink-3">
                                        {b.dikunci_jam ?? '—'}
                                    </td>
                                    <td className="px-3 py-2.5 text-right">
                                        <div className="inline-flex items-center gap-2">
                                            <Link
                                                href={`/admin/events/${event.id}/monitoring/ruang/${b.ruang_id}`}
                                                className="font-medium text-accent hover:underline"
                                            >
                                                Lihat ruang →
                                            </Link>
                                            <Tombol
                                                nada="pri"
                                                onClick={() =>
                                                    router.post(
                                                        `/admin/events/${event.id}/monitoring/peserta/${b.peserta_id}/buka`,
                                                        { alasan: 'Dibuka dari daftar siswa terkunci' },
                                                        { preserveScroll: true },
                                                    )
                                                }
                                            >
                                                Buka kunci
                                            </Tombol>
                                        </div>
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>
        </AdminLayout>
    );
}
