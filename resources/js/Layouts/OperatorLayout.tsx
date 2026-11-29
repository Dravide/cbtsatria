import { usePage } from '@inertiajs/react';
import { ReactNode } from 'react';
import KonsolLayout, { ItemNav, KelompokNav } from './KonsolLayout';

/**
 * Kerangka konsol Operator - pelaksana teknis & administrasi operasional CBT.
 *
 * Menampilkan menu operasional (peserta, kelas, ruang, jadwal, penempatan,
 * pengawas, token, presensi, monitoring, susulan, laporan operasional),
 * tanpa menu Bank Soal, Nilai/Koreksi, Pengaturan Sistem, atau Manajemen Admin.
 */

type Props = {
    judul: string;
    breadcrumb?: string;
    aksi?: ReactNode;
    children: ReactNode;
};

const OPERASIONAL_MASTER: ItemNav[] = [
    { label: 'Beranda', href: '/operator', awalan: false, ikon: 'dashboard' },
    { label: 'Data Kelas', href: '/operator/kelas', awalan: false, ikon: 'kelas' },
    { label: 'Mata Pelajaran', href: '/operator/mapel', awalan: false, ikon: 'buku' },
    { label: 'Ruang Ujian', href: '/operator/ruang', awalan: true, ikon: 'ruang' },
    { label: 'Akun & Pengguna', href: '/operator/pengguna', awalan: false, ikon: 'pengguna' },
];

type MenuEvent = {
    label: string;
    segmen?: string;
    href?: string;
    awalan?: boolean;
    ikon?: ItemNav['ikon'];
};

const EVENT_PENYIAPAN: MenuEvent[] = [
    { label: 'Ringkasan Event', segmen: '', ikon: 'ringkasan' },
    { label: 'Kesiapan & Peluncuran', segmen: 'peluncuran', ikon: 'bendera' },
    { label: 'Peserta Ujian', segmen: 'peserta', ikon: 'peserta' },
    { label: 'Jadwal & Sesi', segmen: 'jadwal', ikon: 'jam' },
    { label: 'Penempatan Ruang', segmen: 'penempatan', awalan: true, ikon: 'peserta' },
    { label: 'Jadwal Pengawas', segmen: 'pengawas', ikon: 'perisai' },
];

const EVENT_HARI_H: MenuEvent[] = [
    { label: 'Token Ujian', segmen: 'token', ikon: 'kunci' },
    { label: 'Presensi Peserta', segmen: 'presensi', ikon: 'presensi' },
    { label: 'Monitoring Ujian', segmen: 'monitoring', ikon: 'denyut' },
    { label: 'Siswa Terkunci', segmen: 'monitoring/terkunci', ikon: 'kunci' },
    { label: 'Notifikasi Anomali', segmen: 'notifikasi', ikon: 'daftar' },
];

export default function OperatorLayout({ judul, breadcrumb, aksi, children }: Props) {
    const { eventAktif } = usePage().props as unknown as {
        eventAktif: { id: number; kode: string; nama: string; status_label: string } | null;
    };

    const dasarEvent = eventAktif ? `/operator/events/${eventAktif.id}` : null;

    const kelompok: KelompokNav[] = [
        { judul: 'Data Operasional', item: OPERASIONAL_MASTER },
    ];

    if (dasarEvent) {
        const susun = (daftar: MenuEvent[]): ItemNav[] =>
            daftar.map((item) => ({
                label: item.label,
                href: item.href ?? (item.segmen ? `${dasarEvent}/${item.segmen}` : dasarEvent),
                awalan: item.awalan ?? false,
                ikon: item.ikon,
            }));

        kelompok.push(
            { judul: 'Penyiapan Event', kartuEvent: true, item: susun(EVENT_PENYIAPAN) },
            { judul: 'Pelaksanaan (Hari-H)', item: susun(EVENT_HARI_H) },
        );
    }

    return (
        <KonsolLayout
            judul={judul}
            breadcrumb={breadcrumb}
            aksi={aksi}
            marka={{ inisial: 'O', nada: 'admin' }}
            kelompok={kelompok}
            tampilkanPemilihEvent
            headerTema
            kelasPembungkus="konsol-admin"
        >
            {children}
        </KonsolLayout>
    );
}
