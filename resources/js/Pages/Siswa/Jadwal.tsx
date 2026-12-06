import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import KerangkaSiswa from '@/Layouts/KerangkaSiswa';
import { formatDurasi } from '@/Components/angka';
import { DenahKursi, type TempatUjian } from '@/Components/DenahKursi';
import { konfirmasi } from '@/Components/dialog';
import { Modal } from '@/Components/ui';

/** Status, `boleh_mulai`, dan `utama` ditentukan server di `JadwalSiswaController` agar tidak bergantung pada jam perangkat siswa. */

type Baris = {
    peserta_id: number;
    mapel: string | null;
    ujian: string | null;
    event?: string | null;
    tingkat?: string | null;
    jumlah_soal?: number | null;
    durasi?: number | null;
    tanggal: string | null;
    tanggal_iso: string | null;
    jam: string | null;
    mulai: string | null;
    hard_end: string | null;
    ruang: string | null;
    ruang_nama: string | null;
    kursi: number | null;
    /** Detik sampai sesi dibuka; null bila sudah dibuka atau tak ada sesi. */
    hitung_mundur: number | null;
    presensi: {
        status: string | null;
        label: string;
        nada: string;
        jam: string | null;
        membuka_gerbang: boolean;
    };
    utama: boolean;
    boleh_mulai: boolean;
    selesai: boolean;
    sedang_berjalan?: boolean;
    terkunci?: boolean;
    nilai_terbit?: boolean;
    status: string;
    nada: string;
    susulan?: boolean;
    /** Hanya dikirim untuk kartu utama jika sudah punya ruang; bentuk mengikuti `TempatUjianSiswa`. */
    tempat?: TempatUjian | null;
};

type Pengumuman = {
    id: number;
    judul: string;
    isi: string;
    nada: string;
    berlaku_sampai: string | null;
};

type Props = {
    nama: string;
    kelas: string | null;
    sekarang: string;
    utama: Baris | null;
    jadwal: Baris[];
    nilai_keluar: boolean;
    remedial_tersedia?: number;
    pengumuman: Pengumuman[];
    kemajuan: { total: number; selesai: number; terlewat: number; menunggu: number };
    luang: boolean;
};

const NADA: Record<string, string> = {
    ok: 'bg-ok-bg text-ok',
    warn: 'bg-warn-bg text-warn',
    bad: 'bg-bad-bg text-bad',
    info: 'bg-info-bg text-info',
    mute: 'bg-surface-2 text-ink-2',
};

function SelStatus({ nada, children }: { nada: string; children: string }) {
    return (
        <span
            className={
                'inline-block rounded-full px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap ' +
                (NADA[nada] ?? NADA.mute)
            }
        >
            {children}
        </span>
    );
}

export default function Jadwal({
    nama,
    kelas,
    utama,
    jadwal,
    nilai_keluar,
    remedial_tersedia = 0,
    pengumuman,
    kemajuan,
    luang,
}: Props) {
    const [online, setOnline] = useState(() =>
        typeof navigator !== 'undefined' ? navigator.onLine : true,
    );
    const [tampilRiwayat, setTampilRiwayat] = useState(false);
    const [tabUjian, setTabUjian] = useState<'utama' | 'susulan'>('utama');
    const [menyegarkan, setMenyegarkan] = useState(false);

    const segarkanJadwal = () => {
        if (!navigator.onLine || menyegarkan) {
            return;
        }
        router.reload({
            only: ['utama', 'jadwal', 'kemajuan', 'pengumuman'],
            onStart: () => setMenyegarkan(true),
            onFinish: () => setMenyegarkan(false),
        });
    };

    useEffect(() => {
        const saatOnline = () => setOnline(true);
        const saatOffline = () => setOnline(false);

        window.addEventListener('online', saatOnline);
        window.addEventListener('offline', saatOffline);

        return () => {
            window.removeEventListener('online', saatOnline);
            window.removeEventListener('offline', saatOffline);
        };
    }, []);

    // Polling 15 detik selama ujian utama menunggu sesi dibuka, presensi, atau sedang terkunci.
    useEffect(() => {
        const perluSegar =
            utama !== null &&
            (!utama.boleh_mulai ||
                utama.terkunci ||
                utama.presensi.status === null ||
                utama.presensi.status === 'pending');

        if (!perluSegar) {
            return;
        }

        let aktifPolling = true;
        let timer = 0;

        const jadwalkan = () => {
            timer = window.setTimeout(() => {
                if (!aktifPolling) {
                    return;
                }
                if (navigator.onLine) {
                    router.reload({
                        only: ['utama', 'jadwal', 'kemajuan', 'pengumuman'],
                        onFinish: () => {
                            if (aktifPolling) {
                                jadwalkan();
                            }
                        },
                    });
                    return;
                }
                jadwalkan();
            }, 15_000 + Math.floor(Math.random() * 5_000));
        };

        jadwalkan();

        return () => {
            aktifPolling = false;
            window.clearTimeout(timer);
        };
    }, [utama?.peserta_id, utama?.boleh_mulai, utama?.terkunci, utama?.presensi.status]);

    // Kecualikan ujian yang sudah tampil di pita utama agar tidak dihitung ganda pada tab Ujian Utama.
    const sisaUtama = jadwal.filter((b) => !b.susulan && b.peserta_id !== utama?.peserta_id);
    const daftarSusulan = jadwal.filter((b) => b.susulan);
    const daftarAktif = tabUjian === 'susulan' ? daftarSusulan : sisaUtama;
    const mendatang = daftarAktif.filter((b) => !b.selesai && b.status !== 'terlewat');
    const riwayat = daftarAktif.filter((b) => b.selesai || b.status === 'terlewat');

    const inisial = nama
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((s) => s[0]?.toUpperCase() ?? '')
        .join('') || 'S';

    return (
        <KerangkaSiswa
            judul="Jadwal ujian saya"
            tabbarAktif="ujian"
            luang={luang}
            kiri={
                <span className="flex min-w-0 items-center gap-2">
                    <span
                        className="grid size-7 shrink-0 place-items-center rounded-full border border-accent/20 bg-accent-soft text-[11px] font-bold text-accent"
                        aria-hidden="true"
                    >
                        {inisial}
                    </span>
                    <span className="flex min-w-0 flex-col">
                        <span className="text-[10px] leading-none font-normal text-ink-3">
                            Selamat datang,
                        </span>
                        <span className="truncate text-[12.5px] leading-tight font-semibold text-ink">
                            {nama}
                        </span>
                    </span>
                </span>
            }
            kanan={
                <div className="flex items-center gap-1.5">
                    {kelas && (
                        <span className="rounded-full border border-accent/20 bg-accent-soft px-2.5 py-0.5 text-[11px] font-semibold text-accent">
                            {kelas}
                        </span>
                    )}
                    <button
                        type="button"
                        onClick={segarkanJadwal}
                        disabled={menyegarkan || !online}
                        aria-label="Muat ulang jadwal"
                        title="Muat ulang jadwal"
                        className="grid size-7 place-items-center rounded-full border border-line bg-surface text-ink-2 transition-colors hover:border-accent hover:text-accent disabled:opacity-50"
                    >
                        <svg
                            width="13"
                            height="13"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="2"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            className={menyegarkan ? 'animate-spin' : ''}
                            aria-hidden="true"
                        >
                            <path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8" />
                            <path d="M21 3v5h-5" />
                        </svg>
                    </button>
                </div>
            }
        >
            {!online && (
                <div className="rounded-wf border border-bad/25 bg-bad-bg px-3 py-2 text-[12px] font-medium text-bad">
                    Koneksi internet terputus. Periksa Wi-Fi ruang ujian sebelum memulai.
                </div>
            )}

            {pengumuman.length > 0 && (
                <section className="pengumuman" aria-label="Pengumuman">
                    {pengumuman.map((p) => (
                        <article
                            key={p.id}
                            className={
                                'pengumuman-butir ' +
                                (p.nada === 'penting' ? 'pengumuman-butir--penting' : '')
                            }
                        >
                            <p className="pengumuman-judul">{p.judul}</p>
                            <p className="pengumuman-isi">{p.isi}</p>
                            {p.berlaku_sampai && (
                                <p className="pengumuman-waktu">
                                    berlaku sampai {p.berlaku_sampai}
                                </p>
                            )}
                        </article>
                    ))}
                </section>
            )}

            {utama && <PitaUtama baris={utama} />}

            {/* Dihitung di server dari data yang sama dengan daftar; disembunyikan jika hanya ada satu ujian. */}
            {kemajuan.total > 1 && (
                <div className="kemajuan" aria-label="Kemajuan ujian">
                    <div className="flex items-baseline justify-between gap-2">
                        <b className="kemajuan-angka">
                            {kemajuan.selesai}
                            <span className="kemajuan-dari"> / {kemajuan.total} ujian selesai</span>
                        </b>
                        <span className="kemajuan-teks text-right">
                            {kemajuan.menunggu > 0 ? `${kemajuan.menunggu} menunggu` : ''}
                            {kemajuan.menunggu > 0 && kemajuan.terlewat > 0 ? ' · ' : ''}
                            {kemajuan.terlewat > 0 ? `${kemajuan.terlewat} terlewat` : ''}
                        </span>
                    </div>
                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-surface-2">
                        <div
                            className="h-full rounded-full bg-accent transition-all"
                            style={{
                                width: `${Math.min(100, Math.round((kemajuan.selesai / kemajuan.total) * 100))}%`,
                            }}
                        />
                    </div>
                </div>
            )}

            {remedial_tersedia > 0 && (
                <Link
                    href="/siswa/luang/remedial"
                    className="flex items-center justify-between gap-2 rounded-wf border border-accent/25 bg-accent-soft px-3 py-2.5 text-[12px] text-ink transition-colors hover:brightness-[0.98]"
                >
                    <span>
                        Tersedia <b className="font-semibold text-accent">{remedial_tersedia} soal latihan</b> di Klinik Remedial Pribadi
                    </span>
                    <span className="shrink-0 font-semibold text-accent">Buka →</span>
                </Link>
            )}

            <section className="daftar overflow-hidden">
                <header className="daftar-kepala">
                    <h2>Ujian saya</h2>
                    {jadwal.length > 0 && (
                        <span className="angka ml-auto text-[12px] text-ink-2">
                            {jadwal.length}
                        </span>
                    )}
                </header>

                <div className="flex border-b border-line bg-surface-2/40 px-3 pt-1.5 gap-4">
                    <button
                        type="button"
                        onClick={() => setTabUjian('utama')}
                        className={`border-b-2 pb-2 text-[12px] font-medium transition-colors ${
                            tabUjian === 'utama'
                                ? 'border-accent text-accent'
                                : 'border-transparent text-ink-2 hover:text-ink'
                        }`}
                    >
                        Ujian Utama ({jadwal.filter((b) => !b.susulan).length})
                    </button>
                    <button
                        type="button"
                        onClick={() => setTabUjian('susulan')}
                        className={`border-b-2 pb-2 text-[12px] font-medium transition-colors ${
                            tabUjian === 'susulan'
                                ? 'border-accent text-accent'
                                : 'border-transparent text-ink-2 hover:text-ink'
                        }`}
                    >
                        Susulan ({daftarSusulan.length})
                    </button>
                </div>

                {daftarAktif.length === 0 ? (
                    <div className="px-3 py-6">
                        <p className="text-[13px] leading-relaxed text-ink-2">
                            {tabUjian === 'susulan'
                                ? 'Tidak ada jadwal ujian susulan untuk Anda.'
                                : jadwal.length === 0
                                    ? 'Belum ada ujian yang ditempatkan untuk Anda. Jadwal ditetapkan Admin lewat peserta event, dan akan muncul di sini begitu Anda terdaftar.'
                                    : 'Tidak ada ujian utama lain yang menunggu. Semua yang ditempatkan untuk Anda sudah tampil di atas.'}
                        </p>
                    </div>
                ) : (
                    <>
                        {mendatang.map((b) => (
                            <BarisDaftar key={b.peserta_id} baris={b} />
                        ))}

                        {riwayat.length > 0 && (
                            <div className="border-t border-line">
                                {mendatang.length > 0 ? (
                                    <button
                                        type="button"
                                        onClick={() => setTampilRiwayat((v) => !v)}
                                        className="flex w-full items-center justify-between bg-surface-2/60 px-3 py-2 text-left text-[11px] font-medium text-ink-2"
                                    >
                                        <span>Selesai / terlewat ({riwayat.length})</span>
                                        <span>{tampilRiwayat ? 'Sembunyikan' : 'Tampilkan'}</span>
                                    </button>
                                ) : null}
                                {(mendatang.length === 0 || tampilRiwayat) &&
                                    riwayat.map((b) => <BarisDaftar key={b.peserta_id} baris={b} />)}
                            </div>
                        )}
                    </>
                )}
            </section>

            {nilai_keluar && (
                <p className="keterangan">
                    Ada nilai yang sudah dipublikasikan.{' '}
                    <Link href="/siswa/nilai" className="font-medium underline">
                        Lihat nilai
                    </Link>
                </p>
            )}
        </KerangkaSiswa>
    );
}

function BarisDaftar({ baris }: { baris: Baris }) {
    const keterangan =
        [
            baris.tanggal,
            baris.jam,
            baris.ruang_nama ?? baris.ruang,
            baris.kursi ? `kursi ${baris.kursi}` : null,
            baris.jumlah_soal != null ? `${baris.jumlah_soal} soal` : null,
        ]
            .filter(Boolean)
            .join(', ') || null;

    // Hanya tampilkan status presensi untuk ujian yang belum selesai.
    const presensi =
        !baris.selesai && baris.presensi.status !== null && baris.presensi.status !== 'pending'
            ? baris.presensi.label.toLowerCase()
            : null;

    const tujuan = baris.selesai
        ? baris.nilai_terbit
            ? `/siswa/ujian/${baris.peserta_id}/riwayat`
            : `/siswa/ujian/${baris.peserta_id}/selesai`
        : baris.terkunci
            ? `/siswa/ujian/${baris.peserta_id}/terkunci`
            : `/siswa/ujian/${baris.peserta_id}/gerbang`;

    return (
        <Link
            href={tujuan}
            className="daftar-baris flex items-center gap-2 px-3 py-2.5"
        >
            <div className="min-w-0 flex-1">
                <div className="flex items-center gap-1.5 min-w-0">
                    <p className="truncate text-[13px] font-medium text-ink">
                        {baris.mapel ?? baris.ujian ?? 'Tanpa mapel'}
                    </p>
                    {baris.tingkat && (
                        <span className="shrink-0 rounded border border-line bg-surface-2 px-1.5 py-0.5 font-mono text-[10px] font-medium text-ink-2">
                            {baris.tingkat}
                        </span>
                    )}
                </div>
                <p className="catatan mt-0.5 truncate">
                    {baris.event && <span className="text-ink-2">{baris.event} · </span>}
                    {presensi && <span className="text-ink-2">{presensi} · </span>}
                    {/* Penempatan yang dilepas setelah ujian selesai mengosongkan kolom sesi, jadi cek baris.selesai lebih dulu. */}
                    {keterangan
                        ?? (baris.selesai
                            ? 'sudah dikerjakan, jadwalnya tidak lagi ditampilkan'
                            : 'waktu dan ruang belum ditetapkan')}
                </p>
            </div>

            <span className="shrink-0">
                <SelStatus nada={baris.nada}>{baris.status}</SelStatus>
            </span>
        </Link>
    );
}

/** Tombol utama dan "Lihat aturan" selalu lewat gerbang agar pemeriksaan presensi, token, dan sesi tidak dilewati. */
function PitaUtama({ baris }: { baris: Baris }) {
    const [mulai, selesai] = baris.jam?.split(/[–-]/) ?? [undefined, undefined];
    const [denah, setDenah] = useState(false);

    // Hitung mundur lokal memakai sisa detik awal dari server agar tidak terpengaruh jam perangkat.
    const [sisa, setSisa] = useState(baris.hitung_mundur);

    useEffect(() => {
        setSisa(baris.hitung_mundur);

        if (baris.hitung_mundur === null) {
            return;
        }

        const jam = window.setInterval(() => {
            setSisa((v) => {
                if (v === null) {
                    return null;
                }
                if (v <= 1) {
                    window.clearInterval(jam);
                    router.reload({ only: ['utama', 'jadwal', 'kemajuan', 'pengumuman'] });
                    return 0;
                }
                return v - 1;
            });
        }, 1000);

        return () => window.clearInterval(jam);
    }, [baris.peserta_id, baris.hitung_mundur]);

    const bukaGerbangDenganAlert = async () => {
        const namaUjian = baris.mapel ?? baris.ujian ?? 'ujian ini';
        const lanjut = await konfirmasi({
            judul: baris.sedang_berjalan ? 'Lanjutkan ujian sekarang?' : 'Siap memulai ujian?',
            pesan: baris.sedang_berjalan
                ? `Anda akan melanjutkan ${namaUjian}. Jawaban sebelumnya tetap tersimpan. Pastikan koneksi internet stabil.`
                : `Anda akan masuk ke gerbang ${namaUjian}. Pastikan koneksi stabil, tidak berpindah tab/aplikasi selama ujian, dan token dari pengawas sudah siap.`,
            labelYa: baris.sedang_berjalan ? 'Ya, lanjutkan' : 'Ya, mulai ujian',
            labelTidak: 'Batal',
        });

        if (lanjut) {
            router.visit(`/siswa/ujian/${baris.peserta_id}/gerbang`);
        }
    };

    return (
        <section className="pita overflow-hidden">
            <header className="pita-baris flex items-center gap-2 px-3 py-2">
                <span className="angka text-[11px] text-plate-ink-2">
                    {baris.tanggal ?? 'belum dijadwalkan'}
                </span>
                {baris.tingkat && (
                    <span className="rounded border border-plate-line px-1.5 py-0.5 font-mono text-[10px] font-medium text-plate-ink">
                        {baris.tingkat}
                    </span>
                )}
                <span className="ml-auto">
                    <SelStatus nada={baris.nada}>{baris.status}</SelStatus>
                </span>
            </header>

            <div className="p-3">
                <div className="flex items-baseline gap-2">
                    <b className="pita-angka text-[2rem]">{mulai ?? '-'}</b>
                    <span className="text-[11px] text-plate-ink-2">
                        {selesai ? `sampai ${selesai}` : 'jam belum ditetapkan'}
                    </span>
                </div>

                {sisa !== null && sisa > 0 && (
                    <p className="mt-1.5 text-[12px] text-plate-ink">
                        dibuka dalam <b className="angka">{formatDurasi(sisa)}</b>
                    </p>
                )}

                <p className="mt-2 truncate font-display text-[15px] leading-tight">
                    {baris.mapel ?? baris.ujian ?? 'Ujian'}
                </p>
                {(baris.event || (baris.ujian && baris.ujian !== baris.mapel) || baris.jumlah_soal != null || baris.durasi != null) && (
                    <p className="mt-0.5 truncate text-[11px] text-plate-ink-2">
                        {[
                            baris.event,
                            baris.ujian && baris.ujian !== baris.mapel ? baris.ujian : null,
                            baris.jumlah_soal != null ? `${baris.jumlah_soal} soal` : null,
                            baris.durasi != null ? `${baris.durasi} menit` : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                )}

                <p className="mt-1 text-[12px] text-plate-ink-2">
                    {baris.ruang_nama ?? baris.ruang ?? 'Ruang belum ditetapkan'}
                    {baris.kursi ? `, kursi ${baris.kursi}` : ''}
                </p>

                {baris.tempat != null && (
                    <button
                        type="button"
                        onClick={() => setDenah(true)}
                        className="mt-1.5 text-[12px] font-medium text-plate-ink underline decoration-dotted underline-offset-2"
                    >
                        Lihat posisi kursi
                    </button>
                )}

                <div className="mt-2.5 flex items-center gap-2 rounded-md bg-white/[0.06] px-2.5 py-2 text-[12px] text-plate-ink">
                    <span
                        className={
                            'size-2 shrink-0 rounded-full ' +
                            (baris.presensi.status === null || baris.presensi.status === 'pending'
                                ? 'bg-amber-400'
                                : baris.presensi.membuka_gerbang
                                    ? 'bg-emerald-400'
                                    : 'bg-rose-400')
                        }
                        aria-hidden="true"
                    />
                    <span>
                        {baris.presensi.status === null ||
                        baris.presensi.status === 'pending' ? (
                            <>Presensi belum diverifikasi Pengawas</>
                        ) : baris.presensi.membuka_gerbang ? (
                            <>
                                Presensi {baris.presensi.label.toLowerCase()}
                                {baris.presensi.jam && ` pukul ${baris.presensi.jam}`}
                            </>
                        ) : (
                            <>
                                Presensi {baris.presensi.label.toLowerCase()}, hubungi
                                Pengawas
                            </>
                        )}
                    </span>
                </div>

                <div className="mt-3 flex flex-wrap gap-2">
                    {baris.terkunci ? (
                        <Link
                            href={`/siswa/ujian/${baris.peserta_id}/terkunci`}
                            className="tombol tombol--pri flex-1"
                        >
                            Status terkunci
                        </Link>
                    ) : baris.boleh_mulai && baris.presensi.membuka_gerbang ? (
                        <button
                            type="button"
                            onClick={() => {
                                void bukaGerbangDenganAlert();
                            }}
                            className="tombol tombol--pri flex-1"
                        >
                            {baris.sedang_berjalan ? 'Lanjutkan ujian' : 'Mulai ujian'}
                        </button>
                    ) : baris.boleh_mulai ? (
                        <Link
                            href={`/siswa/ujian/${baris.peserta_id}/gerbang`}
                            className="tombol flex-1"
                        >
                            {baris.presensi.status === null ||
                            baris.presensi.status === 'pending'
                                ? 'Menunggu presensi'
                                : 'Periksa status presensi'}
                        </Link>
                    ) : (
                        <span
                            className="tombol flex-1"
                            aria-disabled="true"
                            title={baris.selesai ? 'Sudah dikerjakan' : 'Belum bisa dimulai'}
                        >
                            {baris.selesai ? 'Sudah dikerjakan' : 'Belum bisa dimulai'}
                        </span>
                    )}

                    <Link
                        href={`/siswa/ujian/${baris.peserta_id}/gerbang`}
                        className="tombol"
                    >
                        Lihat aturan
                    </Link>
                </div>
            </div>

            <Modal
                judul={
                    baris.tempat?.kursi !== null && baris.tempat?.kursi !== undefined
                        ? `Posisi kursi ${baris.tempat.kursi}`
                        : 'Posisi kursi'
                }
                terbuka={denah}
                padaTutup={() => setDenah(false)}
            >
                {baris.tempat != null && <DenahKursi tempat={baris.tempat} />}
            </Modal>
        </section>
    );
}
