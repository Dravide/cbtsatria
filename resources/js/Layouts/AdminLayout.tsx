import { usePage } from '@inertiajs/react';
import { ReactNode } from 'react';
import KonsolLayout, { ItemNav, KelompokNav } from './KonsolLayout';
import OperatorLayout from './OperatorLayout';

/**
 * Kerangka konsol Admin - anatomi beranotasi di wireframe-admin.html.
 *
 * Tiga kelompok sidebar: Master data selalu ada, Sistem menyusul di bawahnya,
 * dan kelompok Event hanya muncul setelah satu event dipilih. Tanpa event
 * aktif kelompok ketiga disembunyikan, bukan ditampilkan kosong (anatomi
 * butir 1).
 *
 * Kelompok Event dirender utuh sejak Fase 3 - kesebelas itemnya - meskipun
 * laman yang dituju sebagian baru ada di Fase 5-8. Itu keputusan yang sengaja
 * dan batasnya jelas: setiap tautan yang tampil AKAN ada, dan urutannya
 * mengikuti sidebar wireframe.
 *
 * ---------------------------------------------------------------------
 * Badannya pindah ke KonsolLayout di Fase 4, dan berkas ini sengaja tetap ada
 * ---------------------------------------------------------------------
 * Guru mendapat konsolnya sendiri di Fase 4, dan menyalin 200 baris sidebar
 * berarti dua salinan yang akan berbeda dalam tiga fase. Yang benar-benar
 * berbeda antara kedua konsol hanyalah DAFTAR MENUNYA - seluruh anatomi lain
 * sama - sehingga yang tinggal di sini hanya daftar itu, dan sisanya di
 * KonsolLayout.
 *
 * Nama berkas ini dipertahankan karena 26 laman memakainya, dan mengganti
 * nama impor di 26 tempat demi kerapian berarti 26 kesempatan salah ketik
 * untuk keuntungan nol.
 */

type Props = {
    judul: string;
    breadcrumb?: string;
    aksi?: ReactNode;
    children: ReactNode;
};

const MASTER: ItemNav[] = [
    { label: 'Beranda', href: '/admin', awalan: false, ikon: 'dashboard' },
    { label: 'Profil Sekolah', href: '/admin/sekolah', awalan: false, ikon: 'sekolah' },
    // Identitas aplikasi - nama situs, deskripsi, warna tema, dan ikon.
    // Laman tersendiri, bukan tab di Profil sekolah: nilai di sini dipakai
    // manifest dan `<head>` SETIAP halaman, sementara profil sekolah dibaca
    // kop berita acara dan laporan. Dua pembaca berbeda, dua laman.
    { label: 'Identitas & Logo', href: '/admin/sekolah/identitas', awalan: false, ikon: 'pengaturan' },
    { label: 'Tahun Ajaran', href: '/admin/tahun-ajaran', awalan: false, ikon: 'kalender' },
    { label: 'Data Kelas', href: '/admin/kelas', awalan: false, ikon: 'kelas' },
    { label: 'Mata Pelajaran', href: '/admin/mapel', awalan: false, ikon: 'buku' },
    // Bank soal - BACA SAJA, ditambahkan 2026-11-14.
    //
    // Ia duduk di Master, bukan di kelompok Event, dan itu yang benar: soal
    // adalah aset SEKOLAH yang hidup lintas event, sama seperti mata pelajaran
    // dan kelas. Menaruhnya di kelompok Event berarti soal hanya bisa
    // ditemukan setelah satu event dibuka - padahal Admin yang memeriksa bank
    // soal sering belum tahu event mana yang akan memakainya.
    { label: 'Bank Soal', href: '/admin/bank-soal', awalan: true, ikon: 'paket' },
    // Rincian ruang (/admin/ruang/R-01) harus tetap menyalakan "Ruang" di
    // sidebar; tanpa awalan ini, Admin yang membuka satu ruang melihat tidak
    // ada menu yang aktif dan merasa tersesat.
    { label: 'Ruang Ujian', href: '/admin/ruang', awalan: true, ikon: 'ruang' },
    { label: 'Akun & Pengguna', href: '/admin/pengguna', awalan: false, ikon: 'pengguna' },
];

const SISTEM: ItemNav[] = [
    { label: 'Unduhan', href: '/admin/unduhan', awalan: false, ikon: 'daftar' },
    { label: 'Log Aktivitas', href: '/admin/log', awalan: false, ikon: 'daftar' },
    { label: 'Pengaturan Sekolah', href: '/admin/pengaturan', awalan: false, ikon: 'pengaturan' },
];

/**
 * Sebelas kelompok event - sidebar wireframe.
 *
 * `fase` menandai yang belum bisa dibuka; lihat KonsolLayout untuk mengapa
 * item itu dirender sebagai teks abu, bukan tautan mati.
 *
 * `awalan: false` untuk SELURUH item event, dan itu bukan kelalaian:
 * /admin/events/12 dan /admin/events/12/jadwal adalah dua menu yang berbeda,
 * dan yang pertama tidak boleh menyala saat yang kedua dibuka.
 */
type MenuEvent = {
    label: string;
    segmen?: string;
    href?: string;
    fase?: string;
    awalan?: boolean;
    ikon?: ItemNav['ikon'];
};

const EVENT_PERSIAPAN: MenuEvent[] = [
    { label: 'Ringkasan Event', segmen: '', ikon: 'ringkasan' },
    { label: 'Kesiapan & Peluncuran', segmen: 'peluncuran', ikon: 'bendera' },
    { label: 'Panitia & Pengawas', segmen: 'panitia', ikon: 'panitia' },
    { label: 'Pengumuman', segmen: 'pengumuman', ikon: 'daftar' },
    { label: 'Peserta Ujian', segmen: 'peserta', ikon: 'peserta' },
    { label: 'Paket Soal Ujian', segmen: 'mapel', ikon: 'paket' },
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

const EVENT_EVALUASI: MenuEvent[] = [
    { label: 'Hasil & Nilai', segmen: 'hasil', ikon: 'grafik' },
    { label: 'Laporan Ujian', href: '/admin/laporan', ikon: 'laporan' },
];

export default function AdminLayout({ judul, breadcrumb, aksi, children }: Props) {
    const { auth, eventAktif } = usePage().props as unknown as {
        auth?: { pengguna?: { peran?: string } | null };
        eventAktif: { id: number; kode: string; nama: string; status_label: string } | null;
    };

    if (auth?.pengguna?.peran === 'operator') {
        return (
            <OperatorLayout judul={judul} breadcrumb={breadcrumb} aksi={aksi}>
                {children}
            </OperatorLayout>
        );
    }

    const dasarEvent = eventAktif ? `/admin/events/${eventAktif.id}` : null;

    const kelompok: KelompokNav[] = [
        { judul: 'Data Master', item: MASTER },
        // Daftar event selalu bisa dijangkau - bahkan saat tidak ada event
        // aktif, dan itulah satu-satunya jalan masuk ke kelompok di bawahnya.
        {
            judul: 'Manajemen Event',
            item: [
                {
                    label: 'Buat Event Baru',
                    href: '/admin/events',
                    awalan: false,
                    ikon: 'bendera',
                },
                {
                    label: 'Pengerjaan Siswa',
                    href: '/admin/pengerjaan',
                    awalan: false,
                    ikon: 'denyut',
                },
            ],
        },
    ];

    // Kelompok event hanya saat satu event dibuka (anatomi butir 1).
    // Dibagi menjadi 3 tahap kerja agar sidebar tetap mudah dipindai.
    if (dasarEvent) {
        const susun = (daftar: MenuEvent[]): ItemNav[] =>
            daftar.map((item) => ({
                label: item.label,
                href: item.href ?? (item.segmen ? `${dasarEvent}/${item.segmen}` : dasarEvent),
                awalan: item.awalan ?? false,
                fase: item.fase,
                ikon: item.ikon,
            }));

        kelompok.push(
            { judul: 'Persiapan Event', kartuEvent: true, item: susun(EVENT_PERSIAPAN) },
            { judul: 'Pelaksanaan (Hari-H)', item: susun(EVENT_HARI_H) },
            { judul: 'Hasil & Evaluasi', item: susun(EVENT_EVALUASI) },
        );
    }

    kelompok.push({ judul: 'Pengaturan Sistem', item: SISTEM });

    return (
        <KonsolLayout
            judul={judul}
            breadcrumb={breadcrumb}
            aksi={aksi}
            marka={{ inisial: 'S', nada: 'admin' }}
            kelompok={kelompok}
            tampilkanPemilihEvent
            headerTema
            kelasPembungkus="konsol-admin"
        >
            {children}
        </KonsolLayout>
    );
}
