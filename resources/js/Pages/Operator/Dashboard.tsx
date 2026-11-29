import { Head, Link, usePage } from '@inertiajs/react';
import Ikon, { NamaIkon } from '@/Components/Ikon';
import { Chip } from '@/Components/ui';
import OperatorLayout from '@/Layouts/OperatorLayout';

type Props = {
    sekolah: { nama: string; npsn: string };
    ringkasan: {
        siswa: number;
        guru: number;
        pengawas: number;
        ruang: number;
    };
    event_aktif_id: number | null;
    peringatan: {
        kunci: string;
        judul: string;
        pesan: string;
        nada: string;
        href: string;
    }[];
    event_ringkasan?: {
        id: number;
        angka: {
            sesi: number;
            peserta: number;
            mengerjakan: number;
            selesai: number;
            terkunci: number;
            notifikasi: number;
        };
        sesi_terdekat: {
            id: number;
            label: string;
            ujian: string | null;
            tanggal: string;
            jam: string;
            status: string;
            status_label: string;
        }[];
        notifikasi_terbaru: {
            id: number;
            tingkat: string;
            judul: string;
            pesan: string;
            konteks_label: string | null;
            tautan: string | null;
            dibaca: boolean;
            waktu: string;
        }[];
    } | null;
};

const KPI: { kunci: keyof Props['ringkasan']; label: string; ikon: NamaIkon; href: string }[] = [
    { kunci: 'siswa', label: 'Siswa aktif', ikon: 'peserta', href: '/operator/pengguna?tab=student' },
    { kunci: 'ruang', label: 'Ruang aktif', ikon: 'ruang', href: '/operator/ruang' },
    { kunci: 'pengawas', label: 'Pengawas', ikon: 'perisai', href: '/operator/pengguna?tab=supervisor' },
    { kunci: 'guru', label: 'Guru', ikon: 'pengguna', href: '/operator/pengguna?tab=teacher' },
];

export default function OperatorDashboard({
    sekolah,
    ringkasan,
    event_aktif_id,
    peringatan,
    event_ringkasan = null,
}: Props) {
    const { eventAktif } = usePage().props as unknown as {
        eventAktif: { id: number; kode: string; nama: string; status_label: string } | null;
    };

    const dasarEvent = event_aktif_id ? `/operator/events/${event_aktif_id}` : null;

    return (
        <OperatorLayout judul="Pusat Kendali Operator" breadcrumb={sekolah.nama}>
            <Head title="Beranda Operator" />

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {KPI.map((k) => (
                    <Link
                        key={k.kunci}
                        href={k.href}
                        className="group rounded-wf border border-line bg-surface px-4 py-3 transition-colors duration-150 hover:border-accent/40 hover:bg-accent-soft/30"
                    >
                        <div className="flex items-center gap-2 text-ink-3">
                            <Ikon nama={k.ikon} ukuran={16} />
                            <p className="text-xs">{k.label}</p>
                        </div>
                        <p className="mt-1.5 font-mono text-2xl font-medium text-ink">
                            {ringkasan[k.kunci]}
                        </p>
                    </Link>
                ))}
            </div>

            {peringatan.length > 0 && (
                <section className="mt-4 space-y-2">
                    <h2 className="text-xs font-medium uppercase tracking-wide text-ink-3">
                        Perlu Tindakan Segera
                    </h2>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {peringatan.map((p) => (
                            <Link
                                key={p.kunci}
                                href={p.href}
                                className="flex items-start justify-between gap-3 rounded-wf border border-line bg-surface px-4 py-3 hover:border-accent/40"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-ink">{p.judul}</p>
                                    <p className="mt-0.5 text-xs text-ink-2">{p.pesan}</p>
                                </div>
                                <Chip nada={p.nada === 'bad' ? 'bad' : p.nada === 'warn' ? 'warn' : 'info'}>
                                    Buka
                                </Chip>
                            </Link>
                        ))}
                    </div>
                </section>
            )}

            <section className="mt-5 grid gap-4 lg:grid-cols-2">
                <div className="rounded-wf border border-line bg-surface p-4">
                    <div className="flex items-center justify-between gap-2 border-b border-line pb-2.5">
                        <div>
                            <h2 className="text-sm font-semibold text-ink">
                                {eventAktif ? `Event Aktif: ${eventAktif.nama}` : 'Belum Ada Event Aktif'}
                            </h2>
                            <p className="text-xs text-ink-3">
                                {eventAktif
                                    ? `${eventAktif.kode} · ${eventAktif.status_label}`
                                    : 'Pilih event pada bilah atas untuk kontrol hari-H.'}
                            </p>
                        </div>
                        {dasarEvent && (
                            <Link
                                href={`${dasarEvent}/token`}
                                className="rounded-wf bg-accent px-3 py-1.5 text-xs font-medium text-on-accent hover:opacity-90"
                            >
                                Kontrol Token
                            </Link>
                        )}
                    </div>

                    {event_ringkasan ? (
                        <div className="mt-3 grid grid-cols-3 gap-2 text-center">
                            <div className="rounded-wf border border-line bg-surface-2/40 p-2.5">
                                <p className="font-mono text-lg font-semibold text-ink">
                                    {event_ringkasan.angka.mengerjakan}
                                </p>
                                <p className="text-[11px] text-ink-3">Mengerjakan</p>
                            </div>
                            <div className="rounded-wf border border-line bg-surface-2/40 p-2.5">
                                <p className="font-mono text-lg font-semibold text-warn">
                                    {event_ringkasan.angka.terkunci}
                                </p>
                                <p className="text-[11px] text-ink-3">Terkunci</p>
                            </div>
                            <div className="rounded-wf border border-line bg-surface-2/40 p-2.5">
                                <p className="font-mono text-lg font-semibold text-ok">
                                    {event_ringkasan.angka.selesai}
                                </p>
                                <p className="text-[11px] text-ink-3">Selesai</p>
                            </div>
                        </div>
                    ) : (
                        <p className="mt-3 text-xs text-ink-3">
                            Statistik pelaksanaan sesi akan tampil setelah event aktif dipilih.
                        </p>
                    )}

                    {dasarEvent && (
                        <div className="mt-3 flex flex-wrap gap-2 border-t border-line pt-3">
                            <Link
                                href={`${dasarEvent}/monitoring`}
                                className="rounded-wf border border-line px-2.5 py-1 text-xs text-ink hover:bg-surface-2"
                            >
                                Pantau Semua Ruang
                            </Link>
                            <Link
                                href={`${dasarEvent}/monitoring/terkunci`}
                                className="rounded-wf border border-line px-2.5 py-1 text-xs text-ink hover:bg-surface-2"
                            >
                                Reset Login / Terkunci
                            </Link>
                            <Link
                                href={`${dasarEvent}/penempatan`}
                                className="rounded-wf border border-line px-2.5 py-1 text-xs text-ink hover:bg-surface-2"
                            >
                                Penempatan Ruang
                            </Link>
                            <Link
                                href={`${dasarEvent}/presensi`}
                                className="rounded-wf border border-line px-2.5 py-1 text-xs text-ink hover:bg-surface-2"
                            >
                                Presensi &amp; Berita Acara
                            </Link>
                        </div>
                    )}
                </div>

                <div className="rounded-wf border border-line bg-surface p-4">
                    <h2 className="border-b border-line pb-2.5 text-sm font-semibold text-ink">
                        Akses Cepat Penyiapan Data
                    </h2>
                    <div className="mt-3 grid gap-2 sm:grid-cols-2">
                        <Link
                            href="/operator/pengguna?tab=student"
                            className="rounded-wf border border-line px-3 py-2.5 text-xs hover:border-accent/40 hover:bg-surface-2/40"
                        >
                            <p className="font-medium text-ink">Peserta &amp; Reset Password</p>
                            <p className="mt-0.5 text-ink-3">Kelola akun siswa, guru, pengawas</p>
                        </Link>
                        <Link
                            href="/operator/pengguna/impor"
                            className="rounded-wf border border-line px-3 py-2.5 text-xs hover:border-accent/40 hover:bg-surface-2/40"
                        >
                            <p className="font-medium text-ink">Impor Data XLSX</p>
                            <p className="mt-0.5 text-ink-3">Unggah massal peserta &amp; pengawas</p>
                        </Link>
                        <Link
                            href="/operator/ruang"
                            className="rounded-wf border border-line px-3 py-2.5 text-xs hover:border-accent/40 hover:bg-surface-2/40"
                        >
                            <p className="font-medium text-ink">Ruang &amp; Tautan Pengawas</p>
                            <p className="mt-0.5 text-ink-3">Atur kapasitas &amp; kode pintu ruang</p>
                        </Link>
                        <Link
                            href="/operator/kelas"
                            className="rounded-wf border border-line px-3 py-2.5 text-xs hover:border-accent/40 hover:bg-surface-2/40"
                        >
                            <p className="font-medium text-ink">Data Kelas &amp; Kartu</p>
                            <p className="mt-0.5 text-ink-3">Cetak kartu login peserta per kelas</p>
                        </Link>
                    </div>
                </div>
            </section>
        </OperatorLayout>
    );
}
