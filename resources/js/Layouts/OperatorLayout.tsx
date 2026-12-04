import { usePage } from '@inertiajs/react';
import { ReactNode } from 'react';
import KonsolLayout, { ItemNav, KelompokNav } from './KonsolLayout';

/**
 * Kerangka konsol Operator - mengikuti struktur sidebar pada
 * docs/design/wireframe-operator.html.
 *
 * Tiga kelompok tetap:
 *   1. Operasional Hari-H (Beranda, Kontrol Sesi & Token, Pantau Semua Ruang, Reset Login / Perangkat)
 *   2. Penyiapan Ujian (Data Siswa & Kelas, Ruang & Penempatan, Jadwal Pengawas, Peserta Susulan)
 *   3. Dokumen & Arsip (Cetak Kartu & Denah, Berita Acara & Rekap)
 */

type Props = {
    judul: string;
    breadcrumb?: string;
    aksi?: ReactNode;
    children: ReactNode;
};

export default function OperatorLayout({ judul, breadcrumb, aksi, children }: Props) {
    const { eventAktif, daftarEvent } = usePage().props as unknown as {
        eventAktif: { id: number; kode: string; nama: string; status_label: string } | null;
        daftarEvent?: { id: number; kode: string; nama: string; status_label: string }[];
    };

    const eventId = eventAktif?.id ?? daftarEvent?.[0]?.id ?? null;
    const dasarEvent = eventId ? `/operator/events/${eventId}` : null;

    const butuhEvent = (segmen: string, fallbackHref?: string): Pick<ItemNav, 'href' | 'fase'> => {
        if (dasarEvent) {
            return { href: `${dasarEvent}/${segmen}` };
        }
        if (fallbackHref) {
            return { href: fallbackHref };
        }
        return { href: '/operator', fase: 'Pilih event' };
    };

    const kelompok: KelompokNav[] = [
        {
            judul: 'Operasional Hari-H',
            item: [
                { label: 'Beranda', href: '/operator', awalan: false, ikon: 'dashboard' },
                { label: 'Pengerjaan Siswa', href: '/operator/pengerjaan', awalan: false, ikon: 'denyut' },
                { label: 'Kontrol Sesi & Token', ...butuhEvent('token'), awalan: false, ikon: 'kunci' },
                { label: 'Pantau Semua Ruang', ...butuhEvent('monitoring'), awalan: false, ikon: 'denyut' },
                {
                    label: 'Reset Login / Perangkat',
                    ...butuhEvent('monitoring/terkunci'),
                    awalan: false,
                    ikon: 'perisai',
                },
                {
                    label: 'Rekap Tidak Hadir',
                    ...butuhEvent('monitoring/tidak-hadir'),
                    awalan: false,
                    ikon: 'presensi',
                },
                {
                    label: 'Notifikasi & Sinyal',
                    ...butuhEvent('notifikasi'),
                    awalan: false,
                    ikon: 'ringkasan',
                },
                {
                    label: 'Papan Pantau TV',
                    ...butuhEvent('pantau'),
                    awalan: false,
                    ikon: 'mata',
                },
            ],
        },
        {
            judul: 'Penyiapan Ujian',
            kartuEvent: Boolean(eventAktif),
            item: [
                { label: 'Data Siswa & Kelas', href: '/operator/pengguna', awalan: true, ikon: 'peserta' },
                { label: 'Master Ruang', href: '/operator/ruang', awalan: true, ikon: 'ruang' },
                { label: 'Peluncuran Event', ...butuhEvent('peluncuran'), awalan: false, ikon: 'bendera' },
                {
                    label: 'Ruang & Penempatan',
                    ...butuhEvent('penempatan', '/operator/ruang'),
                    awalan: false,
                    ikon: 'ruang',
                },
                { label: 'Jadwal Pengawas', ...butuhEvent('pengawas'), awalan: false, ikon: 'perisai' },
                { label: 'Peserta Susulan', ...butuhEvent('jadwal'), awalan: false, ikon: 'jam' },
            ],
        },
        {
            judul: 'Dokumen & Arsip',
            item: [
                {
                    label: 'Cetak Kartu & Denah',
                    ...butuhEvent('penempatan/denah', '/operator/kelas/kartu'),
                    awalan: false,
                    ikon: 'laporan',
                },
                { label: 'Berita Acara & Rekap', ...butuhEvent('presensi'), awalan: false, ikon: 'presensi' },
            ],
        },
    ];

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
