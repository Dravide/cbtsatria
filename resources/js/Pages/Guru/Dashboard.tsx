import { Head, Link, router } from '@inertiajs/react';
import { useEffect } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import { konfirmasi } from '@/Components/dialog';
import { Chip, Inbox, Peringatan, TombolTautan, nadaStatus } from '@/Components/ui';

/**
 * Laman Guru 01 - dashboard. Wireframe-peran.html plate 01.
 *
 * ---------------------------------------------------------------------
 * Dua KPI, bukan empat - dan yang hilang bukan kelalaian
 * ---------------------------------------------------------------------
 * Wireframe menampilkan empat kotak: soal, paket, perlu koreksi, kelas
 * diampu. Yang dirender di sini tiga: soal, paket, kelas.
 *
 * "Perlu koreksi" TIDAK dirender, dan alasannya ditulis di
 * DashboardGuruController: angkanya akan benar-benar nol, tetapi nol itu
 * berarti "belum ada yang BISA dikoreksi", bukan "sudah tidak ada yang perlu
 * dikoreksi". Dua keadaan yang berbentuk sama di layar, dan yang salah
 * dibaca akan membuat Guru menyimpulkan kelasnya sudah beres.
 *
 * "Jadwal mengajar hari ini" juga tidak dirender: jam ujian adalah properti
 * SESI, bukan properti Guru, dan mengarang jadwal dari waktu sekarang berarti
 * menampilkan baris yang tidak pernah benar-benar terjadi.
 *
 * ---------------------------------------------------------------------
 * Kartu "Bank soal" di bawah KPI bukan hiasan
 * ---------------------------------------------------------------------
 * Tiga KPI tanpa jalan keluar adalah laporan, bukan konsol. Guru yang melihat
 * "Soal saya: 412" hampir selalu ingin menuju soal itu, dan tanpa kartu ini
 * ia harus menemukan sendiri menu di sidebar.
 */
type Ampuan = {
    mapel: string;
    kelas: string[];
};

type SesiUjian = {
    id: number;
    label: string;
    mulai: string | null;
    selesai: string | null;
    durasi_menit: number;
    susulan: boolean;
    status: string;
};

type JadwalUjian = {
    event_id: number;
    event_nama: string;
    event_status: string;
    event_status_label: string;
    event_mulai: string | null;
    event_selesai: string | null;
    mapel_id: number;
    mapel_nama: string;
    sesi: SesiUjian[];
    jumlah_soal_bank: number;
    jumlah_paket: number;
    paket_terpasang: {
        id: number;
        nama: string;
        status: string;
        butir: number;
    } | null;
    kesiapan: {
        kode: 'siap' | 'belum_ada_soal' | 'belum_ada_paket' | 'paket_belum_selesai' | 'belum_dipasang';
        nada: 'ok' | 'warn' | 'bad';
        pesan: string;
        aksi_label: string;
        aksi_href: string;
    };
};

type Props = {
    ringkasan: {
        soal: number;
        paket: number;
        kelas: number;
        perlu_koreksi: number;
    };
    ampuan?: Ampuan[];
    jadwal_ujian?: JadwalUjian[];
    sandi_bawaan?: boolean;
};

function formatTanggalWaktu(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(iso));
}

function formatRentangSesi(mulaiIso: string | null, selesaiIso: string | null): string {
    if (!mulaiIso) {
        return 'Waktu belum ditentukan';
    }

    const mulai = new Date(mulaiIso);
    const tanggal = new Intl.DateTimeFormat('id-ID', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }).format(mulai);

    const jamMulai = new Intl.DateTimeFormat('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
    }).format(mulai);

    if (!selesaiIso) {
        return `${tanggal} • ${jamMulai}`;
    }

    const selesai = new Date(selesaiIso);
    const jamSelesai = new Intl.DateTimeFormat('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
    }).format(selesai);

    return `${tanggal} • ${jamMulai}–${jamSelesai}`;
}

function labelKesiapan(kesiapan: JadwalUjian['kesiapan'], butir?: number): string {
    switch (kesiapan.kode) {
        case 'siap':
            return butir !== undefined ? `Siap • ${butir} butir` : 'Siap';
        case 'belum_ada_soal':
            return 'Belum ada soal';
        case 'belum_ada_paket':
            return 'Belum ada paket';
        case 'paket_belum_selesai':
            return 'Paket belum selesai';
        case 'belum_dipasang':
            return 'Belum dipasang';
    }
}

export default function Dashboard({
    ringkasan,
    ampuan = [],
    jadwal_ujian = [],
    sandi_bawaan = false,
}: Props) {
    useEffect(() => {
        if (!sandi_bawaan) {
            return;
        }

        const kunci = 'guru_rekomendasi_sandi_ditampilkan';
        if (window.sessionStorage.getItem(kunci)) {
            return;
        }

        window.sessionStorage.setItem(kunci, '1');

        void konfirmasi({
            judul: 'Disarankan ganti sandi sekarang',
            pesan:
                'Anda masih menggunakan sandi bawaan dari sekolah. ' +
                'Demi keamanan bank soal dan nilai, sebaiknya ganti sandi Anda sekarang.',
            labelYa: 'Ganti sandi sekarang',
            labelTidak: 'Nanti saja',
        }).then((ya) => {
            if (ya) {
                router.visit('/guru/sandi');
            }
        });
    }, [sandi_bawaan]);
    const kpi = [
        { label: 'Soal saya', nilai: ringkasan.soal, href: '/guru/bank-soal' },
        { label: 'Paket', nilai: ringkasan.paket, href: '/guru/paket' },
        { label: 'Kelas diampu', nilai: ringkasan.kelas, href: null },
        { label: 'Perlu dikoreksi', nilai: ringkasan.perlu_koreksi, href: '/guru/koreksi' },
    ];

    const belumSiap = jadwal_ujian.filter((j) => j.kesiapan.kode !== 'siap');

    return (
        <GuruLayout judul="Beranda" breadcrumb="/guru">
            <Head title="Beranda Guru" />

            {sandi_bawaan && (
                <div className="mb-4">
                    <Peringatan>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>
                                Anda masih memakai sandi bawaan sekolah. Segera ganti sandi demi
                                keamanan akun dan bank soal Anda.
                            </span>
                            <TombolTautan href="/guru/sandi">Ganti sandi sekarang</TombolTautan>
                        </div>
                    </Peringatan>
                </div>
            )}

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {kpi.map((k) => {
                    const isi = (
                        <>
                            <p className="text-xs text-ink-3">{k.label}</p>
                            <p className="mt-1 font-mono text-2xl font-medium text-ink">
                                {k.nilai.toLocaleString('id-ID')}
                            </p>
                        </>
                    );

                    const kelas =
                        'block rounded-wf border border-line bg-surface px-4 py-3';

                    return k.href ? (
                        <Link key={k.label} href={k.href} className={kelas + ' hover:bg-surface-2'}>
                            {isi}
                        </Link>
                    ) : (
                        <div key={k.label} className={kelas}>
                            {isi}
                        </div>
                    );
                })}
            </div>

            <div className="mt-4 rounded-wf border border-line bg-surface p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                        Jadwal ujian &amp; kesiapan paket soal
                    </p>
                    {belumSiap.length > 0 && (
                        <Chip nada="warn">
                            {belumSiap.length} mapel perlu tindak lanjut
                        </Chip>
                    )}
                </div>

                {jadwal_ujian.length === 0 ? (
                    <p className="mt-3 text-sm text-ink-3">
                        Belum ada jadwal ujian untuk mata pelajaran yang Anda ampu pada event aktif.
                    </p>
                ) : (
                    <div className="mt-3 space-y-3">
                        {jadwal_ujian.map((item) => {
                            const perluTindakan = item.kesiapan.kode !== 'siap';

                            return (
                                <div
                                    key={`${item.event_id}-${item.mapel_id}`}
                                    className="rounded-wf border border-line bg-surface-2/30 p-3"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div>
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="text-sm font-medium text-ink">
                                                    {item.mapel_nama}
                                                </p>
                                                <Chip nada={nadaStatus(item.event_status)}>
                                                    {item.event_status_label}
                                                </Chip>
                                            </div>
                                            <p className="mt-0.5 text-xs text-ink-3">
                                                {item.event_nama}
                                            </p>
                                        </div>

                                        <Chip nada={item.kesiapan.nada}>
                                            {labelKesiapan(item.kesiapan, item.paket_terpasang?.butir)}
                                        </Chip>
                                    </div>

                                    <div className="mt-2.5 border-t border-line/70 pt-2.5">
                                        {item.sesi.length > 0 ? (
                                            <ul className="space-y-1 text-xs text-ink-2">
                                                {item.sesi.map((s) => (
                                                    <li
                                                        key={s.id}
                                                        className="flex flex-wrap items-center gap-2"
                                                    >
                                                        <span className="font-mono font-medium text-ink">
                                                            {s.label}
                                                        </span>
                                                        <span>
                                                            {formatRentangSesi(s.mulai, s.selesai)}
                                                        </span>
                                                        <span className="text-ink-3">
                                                            ({s.durasi_menit} menit)
                                                        </span>
                                                        {s.susulan && <Chip nada="info">Susulan</Chip>}
                                                    </li>
                                                ))}
                                            </ul>
                                        ) : (
                                            <p className="text-xs text-ink-3">
                                                Jadwal sesi belum diatur Admin
                                                {item.event_mulai
                                                    ? ` • Rentang event: ${formatTanggalWaktu(item.event_mulai)}`
                                                    : ''}
                                            </p>
                                        )}
                                    </div>

                                    <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-line/70 pt-2.5">
                                        <div className="text-xs">
                                            <p
                                                className={
                                                    item.kesiapan.nada === 'bad'
                                                        ? 'font-medium text-bad'
                                                        : item.kesiapan.nada === 'warn'
                                                          ? 'font-medium text-warn'
                                                          : 'text-ink-2'
                                                }
                                            >
                                                {item.kesiapan.pesan}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-ink-3">
                                                Bank soal mapel: {item.jumlah_soal_bank} soal • Paket tersedia:{' '}
                                                {item.jumlah_paket} paket
                                            </p>
                                        </div>

                                        <Link
                                            href={item.kesiapan.aksi_href}
                                            className={
                                                perluTindakan
                                                    ? 'inline-flex items-center rounded-wf border border-accent bg-accent px-3 py-1.5 text-xs font-medium text-on-accent hover:bg-accent/90'
                                                    : 'inline-flex items-center rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2'
                                            }
                                        >
                                            {item.kesiapan.aksi_label}
                                        </Link>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            <div className="mt-4">
                <Inbox>
                    Bank soal berlaku lintas event: soal yang Anda tulis dapat dipakai
                    di ujian mana pun, dan soal Guru lain untuk mata pelajaran yang
                    sama tampil di bank soal Anda. Yang menentukan cakupannya adalah
                    penugasan mengajar yang diisi Admin di laman Mata pelajaran.
                </Inbox>
            </div>

            {ampuan.length > 0 && (
                <div className="mt-4 rounded-wf border border-line bg-surface p-4">
                    <p className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                        Mata pelajaran &amp; kelas diampu
                    </p>
                    <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        {ampuan.map((a) => (
                            <div
                                key={a.mapel}
                                className="rounded-wf border border-line bg-surface-2/40 px-3 py-2"
                            >
                                <p className="text-xs font-medium text-ink">{a.mapel}</p>
                                <p className="mt-0.5 text-[11px] text-ink-3">
                                    {a.kelas.length > 0 ? a.kelas.join(', ') : 'Belum ada kelas'}
                                </p>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <div className="mt-4 grid gap-3 lg:grid-cols-2">
                <div className="rounded-wf border border-line bg-surface p-4">
                    <p className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                        Menyusun soal
                    </p>
                    <ul className="mt-3 space-y-2 text-sm text-ink-2">
                        <li>
                            <Link href="/guru/bank-soal/baru" className="text-accent hover:underline">
                                Tulis satu soal baru
                            </Link>{' '}
                            Sepuluh jenis, satu tab per jenis.
                        </li>
                        <li>
                            <Link href="/guru/bank-soal/impor" className="text-accent hover:underline">
                                Impor dari berkas
                            </Link>{' '}
                            XLSX atau CSV, selalu berhenti di pratinjau dulu.
                        </li>
                        <li>
                            <Link href="/guru/paket" className="text-accent hover:underline">
                                Susun paket soal
                            </Link>{' '}
                            Kumpulkan butir dari bank dan tetapkan poinnya.
                        </li>
                    </ul>
                </div>

                <div className="rounded-wf border border-line bg-surface p-4">
                    <p className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                        Koreksi &amp; nilai
                    </p>
                    <p className="mt-3 text-sm text-ink-3">
                        Koreksi uraian, nilai kelas, dan analisis butir membaca jawaban
                        siswa. Jawaban itu baru ada setelah mesin ujian berjalan, jadi
                        keempat menunya baru dibuka pada Fase 8.
                    </p>
                </div>
            </div>
        </GuruLayout>
    );
}
