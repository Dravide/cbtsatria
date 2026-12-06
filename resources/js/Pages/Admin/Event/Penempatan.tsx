import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Chip, Inbox, Kotak, Modal, Peringatan, Tabel, Tombol, TombolTautan } from '@/Components/ui';
import { tanyaTeks } from '@/Components/dialog';

/**
 * Laman 16b - Penempatan peserta ke ruang. Wireframe plate 16b, PRD §9.5.
 *
 * ---------------------------------------------------------------------
 * Layar ini menampilkan APA YANG AKAN terjadi, bukan apa yang tersimpan
 * ---------------------------------------------------------------------
 * Seluruh isinya disusun server dengan menjalankan ulang kocokan dari
 * benihnya, bukan dengan membaca `exam_participants.exam_session_room_id`.
 * Itu yang membuat pratinjau mungkin: sebelum Admin menekan Sebar, kursinya
 * belum ada di basis data - dan justru itulah saat ia masih bisa memilih.
 *
 * Konsekuensinya terlihat di sini: tidak ada satu pun state lokal yang
 * menghitung ruang. Kalau React menghitungnya sendiri, ia dan server bisa
 * menghasilkan dua kocokan yang berbeda dari benih yang sama, dan yang salah
 * baru ketahuan saat siswa berdiri di depan pintu.
 *
 * ---------------------------------------------------------------------
 * SATU peta ruang untuk seluruh event
 * ---------------------------------------------------------------------
 * Siswa yang menghafal "saya di R-03" benar untuk SETIAP mapel, bukan hanya
 * untuk mapel pertama - dan itu yang membuat pengumuman di depan pintu bisa
 * dibaca sekali lalu berlaku sampai ujian selesai.
 *
 * Yang dibayar sebagai gantinya terlihat di tabel bawah: satu peta event hanya
 * bisa dipakai sesi yang memuat SELURUH ruang event. Karena itu tabelnya bukan
 * daftar jadwal, melainkan DAFTAR KELAYAKAN - setiap barisnya menjawab "sesi
 * ini bisa memakai petanya atau tidak, dan kalau tidak, mengapa".
 *
 * ---------------------------------------------------------------------
 * Tiga tombol, dan bedanya nyata
 * ---------------------------------------------------------------------
 *   Pratinjau  - menampilkan peta ruang dari sudut satu sesi. Tidak menulis apa pun.
 *   Sebar      - menulis kursinya untuk SELURUH sesi, memakai benih yang SUDAH
 *                tertulis di layar.
 *   Kocok ulang- benih BARU, lalu sebar - membatalkan daftar cetak semua mapel.
 *
 * "Sebar" mengirim benih yang sedang ditampilkan, sehingga siswa tidak
 * berpindah ruang hanya karena Admin membuka halamannya lagi atau menekan
 * tombol yang sama dua kali. "Kocok ulang" sengaja aksi terpisah dengan
 * konfirmasi: ia membatalkan seluruh daftar yang sudah dicetak.
 */
type PesertaPratinjau = {
    id: number;
    nis: string | null;
    nama: string | null;
    kelas: string;
};

type RuangPratinjau = {
    id: number;
    kode: string;
    nama: string | null;
    kapasitas: number;
    pc?: number;
    khusus_perangkat?: boolean;
    /** Tidak ada lagi: kursi tidak berbeda antar sesi. Selalu null. */
    kapasitas_sesi: number | null;
    dipakai_sesi: boolean;
    /** Penghuni ruang ini di peta event - angka yang sama dengan denah dan tablo. */
    terisi: number;
    /** Sama dengan `terisi`. Dipertahankan supaya bentuk propnya tidak berubah. */
    terisi_event: number;
    peserta: PesertaPratinjau[];
};

type Baris = {
    sesi_id: number;
    ujian_id: number;
    ujian: string | null;
    sesi: string;
    tanggal: string | null;
    jam: string | null;
    ruang: number;
    peserta: number;
    bisa: boolean;
    sebab: string | null;
    gelombang?: { nomor: number; total: number } | null;
};

type Pratinjau = {
    /** Null: peta ini berlaku untuk seluruh event, bukan satu sesi. */
    sesi_id: number | null;
    label: string;
    benih: string;
    ruang: RuangPratinjau[];
};

type RiwayatBenih = {
    benih: string;
    mode: string;
    mode_label: string;
    aksi: string;
    peserta: number | null;
    oleh: string | null;
    waktu: string | null;
    aktif: boolean;
};

type PerbandinganBenih = {
    punya_tersimpan: boolean;
    total_pratinjau: number;
    total_tersimpan: number;
    sama: number;
    berbeda: number;
    belum_tersimpan: number;
    hanya_di_tersimpan: number;
    contoh_berbeda: {
        nis: string | null;
        nama: string;
        kelas: string;
        ruang_lama: string;
        ruang_baru: string;
    }[];
};

type SusulanSesi = {
    sesi_id: number;
    ujian_id: number;
    ujian: string;
    sesi: string;
    tanggal: string | null;
    jam: string | null;
    peserta: number;
    tertempatkan: number;
    ruang: number;
    status: string;
    status_label: string;
};

type Props = {
    event: { id: number; kode: string; nama: string; status: string; status_label: string };
    laman: {
        benih: string;
        benih_tersimpan: string | null;
        mode: string;
        mode_tersimpan: string | null;
        mode_label: string;
        mode_pilihan: Record<string, string>;
        /** Keterangan tiap mode, dikirim server - lihat ModePenempatan. */
        mode_keterangan: Record<string, string>;
        /** Sedang mempratinjau benih/mode tertentu tanpa menyimpannya ke DB. */
        sedang_pratinjau: boolean;
        /** Kocokan sudah disebar: mode tidak bisa diganti di layar. */
        terkunci: boolean;
        /** Penempatan DIKUNCI: tidak ada jalur tulis kursi yang diizinkan. */
        dikunci: boolean;
        dikunci_pada: string | null;
        dikunci_oleh: string | null;
        dikocok_pada: string | null;
        dikocok_oleh: string | null;
        peserta: number;
        kapasitas: number;
        kurang: number;
        ruang: number;
        seisi_satu_kelas: number;
        /** Hanya diisi mode `kelas` - kelas yang terbagi ke beberapa ruang. */
        kelas_terbelah: string[];
        rincian_kelas: { nama: string; jumlah: number; ruang: string[] }[];

        // Perangkat - wireframe-ruang-lab.html L3.
        kursi_berperangkat: number;
        bertanda: number;
        perangkat_kurang: { nama: string; ruang: string }[];
        peserta_reguler?: number;
        kapasitas_reguler?: number;
        kurang_reguler?: number;
        ruang_reguler?: number;
        ruang_khusus?: number;
        kapasitas_khusus?: number;
        terisi_khusus?: number;

        /** Ada bila eventnya belum punya ruang sama sekali. */
        pesan: string | null;
        bisa_sebar: boolean;
    };
    baris: Baris[];
    susulan_sesi?: SusulanSesi[];
    pratinjau: Pratinjau | null;
    riwayat_benih: RiwayatBenih[];
    perbandingan: PerbandinganBenih | null;
    denah_url: string;
    tablo_url: string;
    kartu_peserta_url: string;
    kartu_peserta_status: {
        status: 'antre' | 'diproses' | 'selesai' | 'gagal';
        total_ruang: number;
        selesai_ruang: number;
        total_kartu: number;
        nama_berkas: string | null;
        pesan_gagal: string | null;
    } | null;
    angka: {
        peserta_event: number;
        belum_ditempatkan: number;
        sesi: number;
        bisa: number;
    };
};

export default function EventPenempatan({
    event,
    laman,
    baris,
    susulan_sesi = [],
    pratinjau,
    riwayat_benih,
    perbandingan,
    denah_url,
    tablo_url,
    kartu_peserta_url,
    kartu_peserta_status,
    angka,
}: Props) {
    const jalur = `/admin/events/${event.id}`;

    // Tab, bukan satu halaman panjang.
    //
    // Laman ini dulu memuat LIMA blok bertumpuk: pratinjau peta, 33 chip
    // ruang, rincian 33 ruang, tabel kelayakan sesi, dan kotak "Cara
    // mengocok". Pada event 33 ruang itu ribuan piksel gulir, dan yang dicari
    // Admin - "sesi mana yang belum bisa disebar" - tenggelam di tengahnya.
    //
    // Tab memisahkan pertanyaan yang berbeda: "susunannya bagaimana",
    // "sesi mana yang siap", "siapa di ruang mana", dan "riwayat benih".
    const [tab, setTab] = useState<'peta' | 'sesi' | 'rincian' | 'riwayat'>('peta');
    const [benihCari, setBenihCari] = useState(laman.sedang_pratinjau ? laman.benih : '');
    const [modeCari, setModeCari] = useState(
        laman.sedang_pratinjau ? laman.mode : (laman.mode_tersimpan ?? laman.mode),
    );

    // Konfirmasi, bukan aksi langsung: kocok ulang membatalkan daftar ruang
    // yang sudah dicetak untuk SETIAP mapel, dan yang membatalkannya harus
    // berupa keputusan yang terlihat.
    const [konfirmasi, setKonfirmasi] = useState(false);
    const [modalKartu, setModalKartu] = useState(false);
    const [kartuRuang, setKartuRuang] = useState('');
    const [kartuKelas, setKartuKelas] = useState('');
    const [statusZip, setStatusZip] = useState(kartu_peserta_status);
    const [mengantreZip, setMengantreZip] = useState(false);

    const butuhAntreZip =
        kartuRuang === '' && kartuKelas === '' && (pratinjau?.ruang.length ?? 0) > 2;

    useEffect(() => {
        if (!modalKartu) return;
        const aktif = statusZip?.status === 'antre' || statusZip?.status === 'diproses';
        if (!aktif) return;

        const timer = window.setInterval(async () => {
            try {
                const res = await fetch(`${kartu_peserta_url}/status`, {
                    headers: { Accept: 'application/json' },
                });
                if (res.ok) {
                    const json = await res.json();
                    setStatusZip(json.status ?? null);
                }
            } catch {
                // Abaikan error jaringan sesaat saat polling.
            }
        }, 2000);

        return () => window.clearInterval(timer);
    }, [modalKartu, statusZip?.status, kartu_peserta_url]);

    const antreZipKartu = async () => {
        setMengantreZip(true);
        try {
            const token =
                document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
            const res = await fetch(`${kartu_peserta_url}/antre`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                },
            });
            if (res.ok) {
                const json = await res.json();
                setStatusZip(json.status ?? null);
            }
        } finally {
            setMengantreZip(false);
        }
    };

    const urlKartu = (() => {
        const params = new URLSearchParams();
        if (kartuRuang !== '') params.set('ruang', kartuRuang);
        if (kartuKelas !== '') params.set('kelas', kartuKelas);
        const qs = params.toString();

        return qs ? `${kartu_peserta_url}?${qs}` : kartu_peserta_url;
    })();

    // Mode yang sedang dipilih di layar. Bisa berbeda dari `laman.mode` pada
    // event yang BELUM disebar: itulah pratinjaunya. Sesudah disebar, mode
    // terkunci bersama benihnya - mengubahnya di sini hanya akan menampilkan
    // susunan yang tidak akan pernah tersimpan.
    const [mode, setMode] = useState(laman.mode);

    useEffect(() => {
        setMode(laman.mode);
    }, [laman.mode]);

    const bukaPratinjau = (benihTarget: string, modeTarget: string, keTab?: typeof tab) => {
        const bersih = benihTarget.trim().replace(/^#/, '');
        if (!bersih) return;

        setBenihCari(bersih);
        setModeCari(modeTarget);

        router.get(
            jalur + '/penempatan',
            { pratinjau_benih: bersih, pratinjau_mode: modeTarget },
            {
                preserveScroll: true,
                replace: true,
                onSuccess: () => {
                    if (keTab) setTab(keTab);
                },
            },
        );
    };

    const batalPratinjau = () => {
        router.get(jalur + '/penempatan', {}, { preserveScroll: true, replace: true });
    };

    const gantiMode = (nilai: string) => {
        setMode(nilai);

        if (laman.sedang_pratinjau) {
            bukaPratinjau(laman.benih, nilai);

            return;
        }

        // Sudah pernah disebar: mode TIDAK bisa berlaku tanpa menulis ulang
        // kursi, dan satu-satunya tombol yang boleh melakukannya adalah
        // "Kocok ulang". Jadi memilih mode di sini langsung membuka
        // konfirmasi itu - bukan menukar pratinjau diam-diam.
        //
        // Sebelum perbaikan ini tombol mode DIMATIKAN begitu kocokan disebar,
        // dan itu membuat mode tidak akan pernah bisa diganti sama sekali:
        // "Kocok ulang" membaca `mode` dari state yang tidak bisa diubah.
        if (laman.terkunci && !laman.dikunci && nilai !== laman.mode) {
            setKonfirmasi(true);

            return;
        }

        // Pratinjau dihitung SERVER dari benih dan mode - React tidak
        // menghitungnya sendiri. Kalau ia menghitung sendiri, layar dan hasil
        // sebar bisa berbeda dari masukan yang sama, dan yang salah baru
        // ketahuan saat siswa berdiri di depan pintu.
        router.get(
            jalur + '/penempatan',
            { mode: nilai },
            {
                preserveScroll: true,
                preserveState: false,
                replace: true,
                only: ['laman', 'pratinjau', 'baris', 'angka', 'riwayat_benih', 'perbandingan'],
            },
        );
    };

    const bermasalah = baris.filter((b) => !b.bisa);

    return (
        <AdminLayout
            judul="Penempatan peserta ke ruang"
            breadcrumb={`/admin/events · ${event.kode} · Penempatan`}
            aksi={
                <>
                    {/* Dua laman turunan, dan keduanya membaca kursi yang
                        SUDAH berlaku - bukan kocokan yang dihitung ulang di
                        sini. Karena itu keduanya hanya berguna sesudah
                        disebar; sebelum itu denahnya kosong dan tablonya
                        mencetak lembar tanpa satu pun nama. */}
                    <TombolTautan
                        href={denah_url}
                        title={
                            laman.terkunci
                                ? 'Denah tempat duduk seluruh ruang event'
                                : 'Kursinya belum disebar - denahnya masih kosong'
                        }
                    >
                        Denah kursi
                    </TombolTautan>
                    <TombolTautan
                        href={tablo_url}
                        title={
                            laman.terkunci
                                ? 'Daftar hadir per ruang, sebagai PDF'
                                : 'Kursinya belum disebar - tablonya masih kosong'
                        }
                    >
                        Cetak tablo
                    </TombolTautan>
                    <Tombol
                        nada="sek"
                        onClick={() => setModalKartu(true)}
                        title={
                            laman.terkunci
                                ? 'Unduh kartu peserta ujian (semua, per ruangan, atau per kelas)'
                                : 'Kursinya belum disebar - kartu pesertanya masih kosong'
                        }
                    >
                        Kartu peserta
                    </Tombol>

                    <span className="flex items-center gap-2 rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink-2">
                        <span className="text-ink-3">Event:</span>
                        <span className="font-medium text-ink">{event.nama}</span>
                    </span>
                </>
            }
        >
            <Head title={`Penempatan · ${event.nama}`} />

            <div className="mb-3 grid gap-3 sm:grid-cols-4">
                <KPI label="Peserta event" nilai={angka.peserta_event} catatan={`${laman.peserta} sudah punya kursi`} />
                <KPI
                    label="Kursi seluruh ruang"
                    nilai={laman.kapasitas}
                    nada={laman.kurang > 0 ? 'bad' : undefined}
                    catatan={laman.kurang > 0 ? `kurang ${laman.kurang} kursi` : `${laman.ruang} ruang`}
                />
                {mode === 'kelas' ? (
                    <KPI
                        label="Kelas terbelah"
                        nilai={laman.kelas_terbelah.length}
                        nada={laman.kelas_terbelah.length > 0 ? 'warn' : 'ok'}
                        catatan={
                            laman.kelas_terbelah.length > 0
                                ? 'kelas yang lebih besar daripada satu ruang'
                                : 'setiap kelas utuh di satu ruang'
                        }
                    />
                ) : (
                    <KPI
                        label="Seisi satu kelas"
                        nilai={laman.seisi_satu_kelas}
                        nada={laman.seisi_satu_kelas > 0 ? 'warn' : 'ok'}
                        catatan="ruang yang seluruh pesertanya sekelas"
                    />
                )}
                <KPI
                    label="Belum ketempatan"
                    nilai={angka.belum_ditempatkan}
                    nada={angka.belum_ditempatkan > 0 ? 'bad' : 'ok'}
                />
            </div>

            {/* ------------------------------------------------- perangkat */}
            {/* Siswa tanpa HP, dan siswa yang membawa HP tetapi tidak bisa
                memakainya (kuota habis, baterai lowbat, kamera rusak) harus
                duduk di kursi ber-PC. Angkanya dari `rooms.device_count` yang
                sudah ada - lab campuran adalah `0 < pc < kapasitas`. */}
            <div className="mb-3 grid gap-2 sm:grid-cols-3">
                <AngkaKecil label="Kursi ber-PC" nilai={laman.kursi_berperangkat} />
                <AngkaKecil
                    label="Peserta bertanda"
                    nilai={laman.bertanda}
                    nada={laman.perangkat_kurang.length > 0 ? 'bad' : 'ok'}
                />
                <AngkaKecil
                    label="Tidak kebagian PC"
                    nilai={laman.perangkat_kurang.length}
                    nada={laman.perangkat_kurang.length > 0 ? 'bad' : 'ok'}
                />
            </div>

            {(laman.ruang_khusus ?? 0) > 0 && (
                <div className="mb-3 rounded-wf border border-info/40 bg-info-bg/40 px-3 py-2 text-xs text-ink-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <Chip nada="info">Kolam Terpisah Aktif</Chip>
                        <span>
                            <strong>{laman.peserta_reguler ?? 0}</strong> peserta reguler &rarr;{' '}
                            <strong>{laman.ruang_reguler ?? 0}</strong> ruang reguler (kapasitas{' '}
                            <strong>{laman.kapasitas_reguler ?? 0}</strong>
                            {(laman.kurang_reguler ?? 0) > 0 && (
                                <span className="text-bad">
                                    {' '}
                                    · kurang {laman.kurang_reguler} kursi
                                </span>
                            )}
                            ).
                        </span>
                        <span>
                            <strong>{laman.ruang_khusus}</strong> ruang Khusus Perangkat (
                            <strong>{laman.terisi_khusus ?? 0}</strong>/{laman.kapasitas_khusus ?? 0}{' '}
                            terisi,{' '}
                            <strong>
                                {Math.max(
                                    0,
                                    (laman.kapasitas_khusus ?? 0) - (laman.terisi_khusus ?? 0),
                                )}
                            </strong>{' '}
                            siaga darurat) tidak ikut acak kelas reguler.
                        </span>
                    </div>
                </div>
            )}

            {laman.perangkat_kurang.length > 0 && (
                <div className="mb-3">
                    <Peringatan>
                        {laman.perangkat_kurang.length} peserta bertanda &ldquo;butuh
                        perangkat&rdquo; tidak mendapat kursi ber-PC:{' '}
                        <span className="font-medium">
                            {laman.perangkat_kurang
                                .map((p) => `${p.nama} (${p.ruang})`)
                                .join(', ')}
                        </span>
                        . Tambahkan ruang ber-PC, atau lepas tandanya di laman{' '}
                        <strong>Kelas &amp; peserta</strong>.
                    </Peringatan>
                </div>
            )}

            {laman.sedang_pratinjau && (
                <div className="mb-3 space-y-2 rounded-wf border border-accent/50 bg-surface p-3">
                    <Peringatan>
                        Mode Pratinjau benih <strong className="font-mono">#{laman.benih}</strong>{' '}
                        (mode <strong>{laman.mode_label}</strong>). Susunan yang tampil di layar
                        belum disimpan ke penempatan siswa.
                    </Peringatan>

                    {perbandingan && (
                        <div className="rounded-wf border border-line bg-surface-2/40 p-2.5 text-xs text-ink-2">
                            {!perbandingan.punya_tersimpan ? (
                                <p>Belum ada penempatan tersimpan di event ini untuk dibandingkan.</p>
                            ) : (
                                <>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Chip nada="ok">{perbandingan.sama} sama</Chip>
                                        <Chip nada={perbandingan.berbeda > 0 ? 'warn' : 'ok'}>
                                            {perbandingan.berbeda} berbeda ruang
                                        </Chip>
                                        {perbandingan.belum_tersimpan > 0 && (
                                            <Chip nada="info">
                                                {perbandingan.belum_tersimpan} peserta baru
                                            </Chip>
                                        )}
                                        {perbandingan.hanya_di_tersimpan > 0 && (
                                            <Chip nada="mute">
                                                {perbandingan.hanya_di_tersimpan} tidak di daftar aktif
                                            </Chip>
                                        )}
                                        <span className="text-[11px] text-ink-3">
                                            ({perbandingan.total_pratinjau} peserta pratinjau ·{' '}
                                            {perbandingan.total_tersimpan} peserta tersimpan
                                            {laman.benih_tersimpan
                                                ? ` · aktif #${laman.benih_tersimpan}`
                                                : ''}
                                            )
                                        </span>
                                    </div>

                                    {perbandingan.berbeda === 0 &&
                                    perbandingan.belum_tersimpan === 0 &&
                                    perbandingan.hanya_di_tersimpan === 0 ? (
                                        <p className="mt-2 font-medium text-ok">
                                            Cocok 100% — seluruh {perbandingan.sama} peserta berada di
                                            ruang yang sama persis dengan penempatan tersimpan.
                                        </p>
                                    ) : (
                                        perbandingan.contoh_berbeda.length > 0 && (
                                            <div className="mt-2 overflow-x-auto">
                                                <p className="mb-1 text-[11px] font-medium text-ink">
                                                    Contoh peserta yang berbeda ruang (maks. 15):
                                                </p>
                                                <table className="w-full text-left text-[11px]">
                                                    <thead>
                                                        <tr className="border-b border-line text-ink-3">
                                                            <th className="py-1 pr-2 font-medium">Nama</th>
                                                            <th className="py-1 pr-2 font-medium">NIS</th>
                                                            <th className="py-1 pr-2 font-medium">Kelas</th>
                                                            <th className="py-1 pr-2 font-medium">Tersimpan</th>
                                                            <th className="py-1 font-medium">Pratinjau</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-line/60">
                                                        {perbandingan.contoh_berbeda.map((c, idx) => (
                                                            <tr key={`${c.nis ?? c.nama}-${idx}`}>
                                                                <td className="py-1 pr-2 text-ink">{c.nama}</td>
                                                                <td className="py-1 pr-2 font-mono text-ink-3">
                                                                    {c.nis ?? '—'}
                                                                </td>
                                                                <td className="py-1 pr-2 text-ink-2">{c.kelas}</td>
                                                                <td className="py-1 pr-2 font-mono text-ink-2">
                                                                    {c.ruang_lama}
                                                                </td>
                                                                <td className="py-1 font-mono font-medium text-ink">
                                                                    {c.ruang_baru}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        )
                                    )}
                                </>
                            )}
                        </div>
                    )}

                    <div className="flex flex-wrap items-center gap-2">
                        <Tombol nada="sek" onClick={batalPratinjau}>
                            Kembali ke tersimpan
                        </Tombol>
                        {tab !== 'rincian' && (
                            <Tombol nada="sek" onClick={() => setTab('rincian')}>
                                Lihat rincian ruang
                            </Tombol>
                        )}
                        <Tombol
                            nada="pri"
                            disabled={!laman.bisa_sebar || laman.dikunci}
                            title={
                                laman.dikunci
                                    ? 'Penempatan dikunci - buka kuncinya lebih dulu untuk mengganti penempatan'
                                    : laman.bisa_sebar
                                      ? 'Simpan dan terapkan benih pratinjau ini ke seluruh sesi'
                                      : 'Belum bisa disebar - lihat daftar sesi'
                            }
                            onClick={() => sebar(jalur, laman.benih, laman.mode)}
                        >
                            Terapkan benih ini
                        </Tombol>
                    </div>
                </div>
            )}

            {/* Tab memisahkan pertanyaan yang memang berbeda. Sebelumnya
                semuanya bertumpuk di satu halaman, dan pada event 33 ruang
                yang dicari Admin tenggelam di antara ribuan piksel. */}
            <div className="mb-3 flex flex-wrap gap-1 border-b border-line">
                {[
                    { kunci: 'peta', label: 'Susunan & sebar' },
                    {
                        kunci: 'sesi',
                        label: `Kelayakan sesi (${baris.length})`,
                    },
                    { kunci: 'rincian', label: `Rincian ruang (${pratinjau?.ruang.length ?? 0})` },
                    { kunci: 'riwayat', label: `Riwayat benih (${riwayat_benih.length})` },
                ].map((t) => (
                    <button
                        key={t.kunci}
                        type="button"
                        onClick={() => setTab(t.kunci as typeof tab)}
                        aria-current={tab === t.kunci ? 'page' : undefined}
                        className={
                            '-mb-px border-b-2 px-3 py-2 text-xs font-medium transition-colors ' +
                            (tab === t.kunci
                                ? 'border-accent text-accent'
                                : 'border-transparent text-ink-3 hover:text-ink')
                        }
                    >
                        {t.label}
                    </button>
                ))}
            </div>

            {laman.pesan ? (
                <div className="mb-3">
                    <Peringatan>{laman.pesan}</Peringatan>
                    {/* Ruang yang dipakai sepanjang event dialokasikan di laman
                        Kelas & peserta, bukan di sini. Pesan di atas berbunyi
                        "belum punya ruang" tanpa mengatakan di mana ruangnya
                        diatur - dan laman ini tidak punya satu pun kendali untuk
                        memperbaikinya. Tautannya ditaruh di sebelah pesannya,
                        bukan di menu, supaya yang membacanya tidak perlu tahu
                        lebih dulu bahwa ruang itu urusan laman lain. */}
                    <p className="mt-2 text-xs text-ink-2">
                        Alokasikan ruang event di laman{' '}
                        <Link
                            href={`/admin/events/${event.id}/peserta`}
                            className="font-medium text-ink underline underline-offset-2"
                        >
                            Kelas &amp; peserta
                        </Link>
                        {' '}lalu sebar ulang di sini.
                    </p>
                </div>
            ) : (
                pratinjau &&
                tab === 'peta' && (
                    <div className="mb-3">
                        <Kotak
                            judul="Pratinjau peta ruang · berlaku sepanjang event"
                            aksi={
                                <>
                                    <Chip nada={laman.terkunci ? 'ok' : 'mute'}>
                                        {laman.terkunci ? 'sudah disebar' : 'belum disebar'}
                                    </Chip>
                                    {/* Kunci penempatan: penjagaan sesudah
                                        daftar ruang dicetak. Selama aktif, Sebar
                                        dan Kocok ulang ditolak server - lihat
                                        PenempatanKocok::sebarEvent().
                                        "Pakai penempatan" TIDAK ditolak: ia
                                        hanya menerapkan peta yang sudah ada. */}
                                    {laman.dikunci ? (
                                        <>
                                            <Chip nada="bad">dikunci</Chip>
                                            <Tombol
                                                nada="sek"
                                                title="Izinkan perubahan kursi lagi - alasannya dicatat"
                                                onClick={() => mintaBukaKunci(jalur)}
                                            >
                                                Buka kunci
                                            </Tombol>
                                        </>
                                    ) : (
                                        laman.terkunci && (
                                            <Tombol
                                                nada="sek"
                                                title="Kunci kursi supaya tidak bisa disebar ulang setelah daftar dicetak"
                                                onClick={() => kunci(jalur)}
                                            >
                                                Kunci penempatan
                                            </Tombol>
                                        )
                                    )}
                                    <Chip nada="info">benih #{laman.benih}</Chip>
                                    {laman.sedang_pratinjau && (
                                        <Chip nada="info">pratinjau · belum disimpan</Chip>
                                    )}
                                    <Tombol
                                        nada="sek"
                                        disabled={!laman.terkunci || laman.dikunci}
                                        title={
                                            laman.dikunci
                                                ? 'Penempatan dikunci - buka kuncinya lebih dulu'
                                                : laman.terkunci
                                                  ? 'Benih baru - daftar ruang yang sudah dicetak tidak berlaku lagi'
                                                  : 'Belum ada kocokan untuk dikocok ulang'
                                        }
                                        onClick={() => setKonfirmasi(true)}
                                    >
                                        Kocok ulang
                                    </Tombol>
                                    <Tombol
                                        nada="pri"
                                        disabled={!laman.bisa_sebar || laman.dikunci}
                                        title={
                                            laman.dikunci
                                                ? 'Penempatan dikunci - buka kuncinya lebih dulu'
                                                : laman.bisa_sebar
                                                  ? 'Sebar kocokan ini ke seluruh sesi'
                                                  : 'Belum bisa disebar - lihat daftar sesi di bawah'
                                        }
                                        onClick={() => sebar(jalur, laman.benih, mode)}
                                    >
                                        {laman.terkunci ? 'Sebar ulang' : 'Sebar peserta'}
                                    </Tombol>
                                </>
                            }
                        >
                            {/* Pemilih mode berdiri DI DALAM kotak pratinjau,
                                bukan di bar atas: yang ia ubah adalah susunan
                                yang sedang digambar tepat di bawahnya, dan
                                pilihan yang terpisah dari akibatnya adalah
                                pilihan yang ditekan tanpa dilihat.

                                Terkunci bersama benihnya: mengubah mode pada
                                kocokan yang sudah disebar berarti memindahkan
                                seluruh siswa, dan itu pekerjaan tombol "Kocok
                                ulang" - satu tombol, satu niat. */}
                            <div className="mb-3 flex flex-wrap items-center gap-2 border-b border-line pb-3">
                                <span className="text-[11px] text-ink-3">Susunan</span>

                                <div className="flex flex-wrap overflow-hidden rounded-wf border border-line">
                                    {Object.entries(laman.mode_pilihan).map(([nilai, label]) => (
                                        <button
                                            key={nilai}
                                            type="button"
                                            // HANYA kunci penempatan yang mematikan
                                            // pilihan ini. Status "sudah disebar"
                                            // tidak lagi - memilih mode pada
                                            // kocokan tersebar membuka konfirmasi
                                            // Kocok ulang, lihat `gantiMode()`.
                                            disabled={laman.dikunci}
                                            title={
                                                laman.dikunci
                                                    ? 'Penempatan dikunci - buka kuncinya lebih dulu untuk mengganti susunan'
                                                    : laman.terkunci && nilai !== laman.mode
                                                      ? 'Ganti susunan - konfirmasi kocok ulang akan muncul'
                                                      : undefined
                                            }
                                            onClick={() => gantiMode(nilai)}
                                            className={
                                                'px-2.5 py-1 text-[11px] font-medium transition-colors ' +
                                                (mode === nilai
                                                    ? 'bg-accent text-on-accent'
                                                    : 'bg-surface text-ink-2 hover:bg-surface-2 disabled:cursor-not-allowed disabled:text-ink-3/50')
                                            }
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>

                                <span className="text-[11px] leading-snug text-ink-3">
                                    {laman.mode_keterangan[mode] ?? ''}
                                </span>
                            </div>

                            {/* Ringkasan ruang dalam satu baris chip. Rincian
                                per ruang - 33 baris yang bisa dibuka satu per
                                satu - pindah ke tab "Rincian ruang": di sini
                                ia yang membuat halaman ini memanjang. */}
                            <div className="mb-3 flex flex-wrap gap-2">
                                {pratinjau.ruang.map((r) => (
                                    <span
                                        key={r.id}
                                        className={
                                            'inline-flex items-center gap-1.5 rounded-wf border px-2 py-1 font-mono text-[11px] ' +
                                            (r.khusus_perangkat
                                                ? 'border-info/50 bg-info-bg/50 text-info'
                                                : 'border-line bg-surface text-ink-2')
                                        }
                                        title={
                                            r.khusus_perangkat
                                                ? `${r.nama ?? ''} · Khusus Perangkat (Non-Acak Kelas) · ${r.terisi} dari ${r.kapasitas} kursi`
                                                : `${r.nama ?? ''} · ${r.terisi} dari ${r.kapasitas} kursi, berlaku untuk semua sesi`
                                        }
                                    >
                                        <span>
                                            {r.kode} {r.terisi}/{r.kapasitas}
                                        </span>
                                        {r.khusus_perangkat && (
                                            <span className="font-sans text-[10px] font-medium">
                                                {r.terisi === 0 ? '· Siaga darurat' : '· Khusus Lab'}
                                            </span>
                                        )}
                                    </span>
                                ))}
                            </div>

                            {mode === 'kelas' && laman.kelas_terbelah.length > 0 && (
                                <p className="mt-2 text-[11px] leading-relaxed text-warn">
                                    {laman.kelas_terbelah.join('; ')}. Hanya kelas yang lebih besar
                                    daripada satu ruang yang terbelah, kelas lain masing-masing
                                    menempati satu ruang utuh. Pengawas ruang tempat kelas itu
                                    berlanjut perlu lembar absen yang memuat dua bagian kelas yang sama.
                                </p>
                            )}

                            <div className="mt-3 flex flex-wrap gap-2">
                                <Tombol nada="sek" onClick={() => setTab('rincian')}>
                                    Lihat rincian {pratinjau.ruang.length} ruang
                                </Tombol>
                                <TombolTautan href={denah_url}>Denah kursi</TombolTautan>
                                <TombolTautan href={tablo_url}>Cetak tablo</TombolTautan>
                                <Tombol nada="sek" onClick={() => setModalKartu(true)}>
                                    Kartu peserta
                                </Tombol>
                            </div>
                        </Kotak>
                    </div>
                )
            )}

            {/* ------------------------------------------ Tab SUSUNAN selesai */}

            {/* Rincian ruang: 33 baris yang bisa dibuka satu per satu. Inilah
                blok yang paling memanjangkan halaman, dan ia hanya dibaca saat
                Admin memang ingin memeriksa kursi - bukan setiap kali membuka
                laman ini. */}
            {tab === 'rincian' && pratinjau && (
                <Kotak judul="Siapa di ruang mana">
                    {/* Rincian kelas berguna di mode `kelas` DAN `rata`: di
                        `kelas` ia membuktikan satu kelas satu ruang, di `rata`
                        ia membuktikan tiap kelas benar-benar tersebar merata.
                        Di `campur` daftar ini hanya mengulang apa yang sudah
                        terbaca. */}
                    {(mode === 'kelas' || mode === 'rata') && laman.rincian_kelas.length > 0 && (
                        <div className="mb-3 rounded-wf border border-line">
                            <header className="border-b border-line px-2.5 py-1.5">
                                <h3 className="text-[11px] font-medium text-ink">
                                    Kelas dan ruangnya
                                </h3>
                            </header>
                            <div className="divide-y divide-line/60">
                                {laman.rincian_kelas.map((k) => (
                                    <div
                                        key={k.nama}
                                        className="flex flex-wrap items-baseline gap-2 px-2.5 py-1.5 text-[11px]"
                                    >
                                        <b className="font-mono text-ink">{k.nama}</b>
                                        <span className="text-ink-3">{k.jumlah} siswa</span>
                                        <span className="ml-auto font-mono text-ink-2">
                                            {k.ruang.join(' · ')}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    <RincianRuang ruang={pratinjau.ruang} />

                    <p className="mt-3 text-[11px] leading-relaxed text-ink-3">
                        Angka tiap ruang adalah penghuninya, jumlah yang sama dengan yang
                        digambar laman denah dan dicetak tablo. Peta ini berlaku untuk{' '}
                        <strong className="text-ink-2">seluruh event</strong>: seorang siswa
                        memegang satu ruang yang sama sepanjang ujian.
                    </p>
                </Kotak>
            )}

            {/* ------------------------------------------------- tab SESI */}
            {tab === 'sesi' && (
                <>
                    <Kotak judul="Sesi ujian - kelayakan memakai peta ruang event">
                <Tabel<Baris>
                    hal={{ data: baris, total: baris.length }}
                    kunci={(b) => `${b.sesi_id}`}
                    kosong="Belum ada sesi. Susun jadwalnya di laman Jadwal & sesi terlebih dahulu."
                    kolom={[
                        {
                            judul: 'Ujian · sesi',
                            render: (b) => (
                                <span className="inline-flex flex-wrap items-center gap-1.5">
                                    <span className="text-sm text-ink">{b.sesi}</span>
                                    {b.gelombang && (
                                        <Chip nada="info">
                                            Gel. {b.gelombang.nomor}/{b.gelombang.total}
                                        </Chip>
                                    )}
                                    <span className="text-xs text-ink-2">{b.ujian}</span>
                                    <span className="text-[11px] text-ink-3">
                                        {b.tanggal} {b.jam}
                                    </span>
                                </span>
                            ),
                        },
                        {
                            judul: 'Kursi sesi',
                            kelas: 'w-28',
                            render: (b) => <span className="font-mono text-xs text-ink-2">{b.ruang}</span>,
                        },
                        {
                            judul: 'Peserta',
                            kelas: 'w-24',
                            render: (b) => <span className="font-mono text-xs text-ink-2">{b.peserta}</span>,
                        },
                        {
                            judul: 'Kelayakan',
                            render: (b) =>
                                b.bisa ? (
                                    <span className="text-xs text-ok">
                                        {b.gelombang
                                            ? `siap memakai peta · gelombang ${b.gelombang.nomor}/${b.gelombang.total}`
                                            : 'siap memakai peta'}
                                    </span>
                                ) : (
                                    <span className="text-xs text-bad">{b.sebab}</span>
                                ),
                        },
                        {
                            judul: 'Aksi',
                            kelas: 'w-44',
                            render: (b) => (
                                <Tombol
                                    nada={b.bisa ? 'pri' : 'sek'}
                                    title={
                                        b.bisa
                                            ? `Terapkan peta ruang event ke ${b.sesi}`
                                            : `${b.sesi} belum bisa memakai peta - ${b.sebab}`
                                    }
                                    onClick={() => pakai(jalur, b.sesi_id, laman.benih)}
                                >
                                    Pakai penempatan
                                </Tombol>
                            ),
                        },
                    ]}
                />
            </Kotak>

            {susulan_sesi.length > 0 && (
                <div className="mt-4">
                    <Kotak judul="Sesi susulan — penempatan terpisah (per kelas)">
                        <Tabel<SusulanSesi>
                            hal={{ data: susulan_sesi, total: susulan_sesi.length }}
                            kunci={(s) => `${s.sesi_id}`}
                            kosong="Belum ada sesi susulan."
                            kolom={[
                                {
                                    judul: 'Ujian · sesi',
                                    render: (s) => (
                                        <span className="inline-flex flex-wrap items-center gap-1.5">
                                            <span className="text-sm text-ink">{s.sesi}</span>
                                            <Chip nada="info">Susulan</Chip>
                                            <span className="text-xs text-ink-2">{s.ujian}</span>
                                            <span className="text-[11px] text-ink-3">
                                                {s.tanggal} {s.jam}
                                            </span>
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Ruang',
                                    kelas: 'w-24',
                                    render: (s) => (
                                        <span className="font-mono text-xs text-ink-2">
                                            {s.ruang}
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Tertempatkan',
                                    kelas: 'w-32',
                                    render: (s) => (
                                        <span className="font-mono text-xs text-ink-2">
                                            {s.tertempatkan}/{s.peserta}
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Aksi',
                                    kelas: 'w-60',
                                    render: (s) => (
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <Tombol
                                                nada="sek"
                                                disabled={s.peserta === 0}
                                                onClick={() =>
                                                    router.post(
                                                        `${jalur}/ujian/${s.ujian_id}/sesi/${s.sesi_id}/tempatkan-susulan`,
                                                        {},
                                                        { preserveScroll: true },
                                                    )
                                                }
                                            >
                                                Tempatkan per kelas
                                            </Tombol>
                                            <TombolTautan href={`${denah_url}?sesi=${s.sesi_id}`}>
                                                Denah
                                            </TombolTautan>
                                        </div>
                                    ),
                                },
                            ]}
                        />
                    </Kotak>
                </div>
            )}

            {bermasalah.length > 0 && (
                <div className="mt-3">
                    <Peringatan>
                        {bermasalah.length} sesi belum bisa memakai peta ruang event, sehingga
                        penyebaran ditolak seluruhnya, bukan diterapkan sebagian. Perbaiki
                        ruangnya di laman <strong>Jadwal &amp; sesi</strong> agar setiap sesi memakai
                        seluruh ruang event, lalu sebar lagi.
                    </Peringatan>
                </div>
            )}

            {!laman.terkunci && bermasalah.length === 0 && (
                <div className="mt-3">
                    <Inbox>
                        Kocokan ini belum disebar. Selama belum, susunan yang terlihat di pratinjau
                        masih boleh berubah sebanyak apa pun, itu gunanya pratinjau. Sesudah
                        disebar, satu-satunya cara mengubahnya adalah <strong>Kocok ulang</strong>,
                        dan itu membatalkan seluruh daftar ruang yang sudah dicetak.
                    </Inbox>
                </div>
            )}

            <div className="mt-3">
                <Kotak judul="Cara mengocok">
                    <div className="space-y-1.5 text-xs text-ink-2">
                        <Baris>Satu peta untuk seluruh event. Siswa hafal satu ruang, berlaku untuk semua mapelnya</Baris>
                        <Baris>Rotasi antar kelas: satu dari X-1, satu dari XI-2, satu dari XII-1, lalu ulang</Baris>
                        <Baris>Urutannya diacak berbenih; benih disimpan, sehingga halaman ini bisa dibuka ulang dan isinya sama persis</Baris>
                        <Baris>Kocokan dibekukan saat disebar. Daftar ruang yang sudah dicetak tetap cocok dengan layarnya</Baris>
                        <Baris>Setiap sesi harus memakai seluruh ruang event. Sesi yang ruangnya kurang ditolak, bukan ditambal</Baris>
                    </div>
                </Kotak>
            </div>
                </>
            )}

            {/* ------------------------------------------------- tab RIWAYAT BENIH */}
            {tab === 'riwayat' && (
                <div className="space-y-3">
                    <Kotak judul="Pratinjau benih tertentu tanpa menyimpan">
                        <div className="flex flex-wrap items-end gap-2">
                            <label className="flex flex-col gap-1 text-xs text-ink-2">
                                <span>Kode benih</span>
                                <input
                                    type="text"
                                    value={benihCari}
                                    onChange={(e) => setBenihCari(e.target.value)}
                                    placeholder="contoh: a1b2c3d4"
                                    className="w-44 rounded-wf border border-line bg-surface px-2.5 py-1.5 font-mono text-xs text-ink focus:border-accent focus:outline-none"
                                />
                            </label>
                            <label className="flex flex-col gap-1 text-xs text-ink-2">
                                <span>Mode susunan</span>
                                <select
                                    value={modeCari}
                                    onChange={(e) => setModeCari(e.target.value)}
                                    className="rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink focus:border-accent focus:outline-none"
                                >
                                    {Object.entries(laman.mode_pilihan).map(([nilai, label]) => (
                                        <option key={nilai} value={nilai}>
                                            {label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <Tombol
                                nada="pri"
                                disabled={benihCari.trim() === ''}
                                onClick={() => bukaPratinjau(benihCari, modeCari, 'peta')}
                            >
                                Pratinjau &amp; bandingkan
                            </Tombol>
                            {laman.sedang_pratinjau && (
                                <Tombol nada="sek" onClick={batalPratinjau}>
                                    Kembali ke tersimpan
                                </Tombol>
                            )}
                        </div>
                        <p className="mt-2 text-[11px] text-ink-3">
                            Mempratinjau benih hanya menghitung simulasi di layar dan membandingkannya
                            dengan penempatan tersimpan saat ini, tanpa mengubah data peserta atau
                            status kunci penempatan.
                        </p>
                    </Kotak>

                    <Kotak judul={`Riwayat benih yang pernah dipakai (${riwayat_benih.length})`}>
                        <Tabel<RiwayatBenih>
                            hal={{ data: riwayat_benih, total: riwayat_benih.length }}
                            kunci={(r) => `${r.benih}-${r.mode}`}
                            kosong="Belum ada riwayat benih tersimpan di event ini."
                            kolom={[
                                {
                                    judul: 'Benih',
                                    render: (r) => (
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="font-mono text-xs font-medium text-ink">
                                                #{r.benih}
                                            </span>
                                            {r.aktif && <Chip nada="ok">Aktif</Chip>}
                                            {laman.sedang_pratinjau &&
                                                laman.benih === r.benih &&
                                                laman.mode === r.mode && (
                                                    <Chip nada="info">Dipratinjau</Chip>
                                                )}
                                        </div>
                                    ),
                                },
                                {
                                    judul: 'Mode',
                                    render: (r) => (
                                        <span className="text-xs text-ink-2">{r.mode_label}</span>
                                    ),
                                },
                                {
                                    judul: 'Aksi',
                                    render: (r) => (
                                        <span className="text-xs text-ink-2">{r.aksi}</span>
                                    ),
                                },
                                {
                                    judul: 'Peserta',
                                    render: (r) => (
                                        <span className="font-mono text-xs text-ink-2">
                                            {r.peserta ?? '—'}
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Waktu & oleh',
                                    render: (r) => (
                                        <div className="text-xs text-ink-2">
                                            <div>{r.waktu ?? '—'}</div>
                                            {r.oleh && (
                                                <div className="text-[11px] text-ink-3">{r.oleh}</div>
                                            )}
                                        </div>
                                    ),
                                },
                                {
                                    judul: 'Cek',
                                    render: (r) => (
                                        <div className="flex flex-wrap gap-1.5">
                                            <Tombol
                                                nada="sek"
                                                title="Buka simulasi benih ini dan bandingkan dengan penempatan tersimpan"
                                                onClick={() => bukaPratinjau(r.benih, r.mode, 'peta')}
                                            >
                                                Pratinjau
                                            </Tombol>
                                            <Tombol
                                                nada="sek"
                                                title="Lihat daftar siswa per ruang dari benih ini tanpa menyimpan"
                                                onClick={() => bukaPratinjau(r.benih, r.mode, 'rincian')}
                                            >
                                                Rincian ruang
                                            </Tombol>
                                        </div>
                                    ),
                                },
                            ]}
                        />
                    </Kotak>
                </div>
            )}

            {/* Konfirmasi kocok ulang. Bukan kehati-hatian berlebihan: satu
                klik di sini membuat 240 nama berpindah kursi di SETIAP mapel,
                dan daftar yang sudah ditempel di pintu berubah menjadi salah. */}
            <Modal
                judul="Unduh kartu peserta ujian (PDF)"
                terbuka={modalKartu}
                padaTutup={() => setModalKartu(false)}
            >
                <p className="text-xs leading-relaxed text-ink-2">
                    Format <strong>A4 Landscape</strong> (4 kartu per lembar), dilengkapi kop sekolah,
                    ruang &amp; kursi, username &amp; password, serta QR TTD Kepala Sekolah.
                </p>

                <div className="mt-3 space-y-3">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-ink">
                            Filter ruangan
                        </label>
                        <select
                            className="w-full rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink"
                            value={kartuRuang}
                            onChange={(e) => setKartuRuang(e.target.value)}
                        >
                            <option value="">Semua ruangan</option>
                            {(pratinjau?.ruang ?? []).map((r) => (
                                <option key={r.id} value={String(r.id)}>
                                    {r.kode}
                                    {r.nama ? ` · ${r.nama}` : ''} ({r.terisi} peserta)
                                </option>
                            ))}
                        </select>
                    </div>

                    <div>
                        <label className="mb-1 block text-xs font-medium text-ink">
                            Filter kelas
                        </label>
                        <select
                            className="w-full rounded-wf border border-line bg-surface px-2.5 py-1.5 text-xs text-ink"
                            value={kartuKelas}
                            onChange={(e) => setKartuKelas(e.target.value)}
                        >
                            <option value="">Semua kelas</option>
                            {laman.rincian_kelas.map((k) => (
                                <option key={k.nama} value={k.nama}>
                                    {k.nama} ({k.jumlah} peserta)
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="mt-4 flex flex-wrap items-center justify-end gap-2">
                    {(kartuRuang !== '' || kartuKelas !== '') && (
                        <Tombol
                            nada="sek"
                            onClick={() => {
                                setKartuRuang('');
                                setKartuKelas('');
                            }}
                        >
                            Reset filter
                        </Tombol>
                    )}
                    <Tombol nada="sek" onClick={() => setModalKartu(false)}>
                        Tutup
                    </Tombol>
                    {!butuhAntreZip ? (
                        <TombolTautan href={urlKartu} target="_blank" rel="noreferrer">
                            Unduh PDF
                        </TombolTautan>
                    ) : (
                        <>
                            {statusZip?.status === 'selesai' && (
                                <TombolTautan href={`${kartu_peserta_url}/unduh`}>
                                    Unduh ZIP ({statusZip.total_kartu} kartu)
                                </TombolTautan>
                            )}
                            <Tombol
                                nada={statusZip?.status === 'selesai' ? 'sek' : 'pri'}
                                disabled={
                                    mengantreZip ||
                                    statusZip?.status === 'antre' ||
                                    statusZip?.status === 'diproses'
                                }
                                onClick={antreZipKartu}
                            >
                                {statusZip?.status === 'antre' || statusZip?.status === 'diproses'
                                    ? `Memproses ${statusZip.selesai_ruang}/${statusZip.total_ruang} ruang...`
                                    : statusZip?.status === 'selesai'
                                      ? 'Buat ulang ZIP'
                                      : 'Proses ZIP semua ruang (Queue)'}
                            </Tombol>
                        </>
                    )}
                </div>

                {butuhAntreZip && (
                    <div className="mt-3 rounded-wf border border-line bg-surface-2/60 px-3 py-2 text-[11px] text-ink-2">
                        {statusZip?.status === 'diproses' || statusZip?.status === 'antre' ? (
                            <span>
                                Antrean berjalan: <strong>{statusZip.selesai_ruang}</strong> dari{' '}
                                <strong>{statusZip.total_ruang}</strong> ruang selesai diproses.
                            </span>
                        ) : statusZip?.status === 'selesai' ? (
                            <span>
                                Arsip ZIP berisi PDF per ruang siap diunduh (
                                <strong>{statusZip.nama_berkas}</strong>).
                            </span>
                        ) : statusZip?.status === 'gagal' ? (
                            <span className="text-bad">
                                Pembuatan ZIP gagal: {statusZip.pesan_gagal ?? 'kesalahan server'}.
                            </span>
                        ) : (
                            <span>
                                Untuk mencetak semua ruang sekaligus tanpa kehabisan memori, PDF akan
                                dibuat per ruang di latar belakang (queue) lalu dikemas menjadi ZIP.
                            </span>
                        )}
                    </div>
                )}
            </Modal>

            <Modal
                judul={
                    mode !== laman.mode
                        ? `Ganti susunan ke "${laman.mode_pilihan[mode] ?? mode}"?`
                        : 'Kocok ulang seluruh event?'
                }
                terbuka={konfirmasi}
                padaTutup={() => setKonfirmasi(false)}
            >
                <Peringatan>
                    Siswa akan berpindah ruang <strong>di semua mapel</strong>. Daftar ruang yang
                    sudah dicetak dan ditempel di pintu <strong>tidak berlaku lagi</strong>.
                    Cetak ulang sesudahnya.
                </Peringatan>

                {mode !== laman.mode && (
                    <p className="mt-3 text-xs leading-relaxed text-ink-2">
                        Susunan berubah dari{' '}
                        <strong className="text-ink">{laman.mode_label}</strong> menjadi{' '}
                        <strong className="text-ink">{laman.mode_pilihan[mode] ?? mode}</strong>.
                        Mengganti susunan selalu menulis ulang kursi, jadi ia melewati jalur yang
                        sama dengan kocok ulang.
                    </p>
                )}

                <p className="mt-3 text-xs leading-relaxed text-ink-2">
                    Kocokan sekarang memakai benih{' '}
                    <span className="font-mono text-ink">#{laman.benih}</span> dan berisi{' '}
                    <span className="font-mono text-ink">{laman.peserta}</span> peserta di{' '}
                    <span className="font-mono text-ink">{laman.ruang}</span> ruang. Kocok ulang
                    membuat benih BARU; jumlah pesertanya tetap, susunan ruangnya tidak.
                </p>

                <div className="mt-4 flex justify-end gap-2">
                    <Tombol
                        nada="sek"
                        onClick={() => {
                            setKonfirmasi(false);
                            // Mode yang batal dipilih tidak boleh tertinggal di
                            // state: pratinjau dan tombol Sebar membacanya.
                            setMode(laman.mode);
                        }}
                    >
                        Batal
                    </Tombol>
                    <Tombol
                        nada="pri"
                        onClick={() => {
                            kocokUlang(jalur, mode);
                            setKonfirmasi(false);
                        }}
                    >
                        Kocok ulang &amp; sebar
                    </Tombol>
                </div>
            </Modal>
        </AdminLayout>
    );
}

/**
 * Daftar peserta satu ruang yang dibuka bergantian.
 *
 * Daftar namanya ada di sini, bukan di satu modal terpisah, karena pertanyaan
 * yang datang dari pengawas selalu berbentuk "siapa saja di R-04" - dan
 * jawaban yang harus dibuka di layar lain adalah jawaban yang tidak dibaca.
 */
function RincianRuang({ ruang }: { ruang: RuangPratinjau[] }) {
    const [buka, setBuka] = useState<number | null>(null);

    return (
        <div className="space-y-1">
            {ruang.map((r) => (
                <div key={r.id} className="rounded-wf border border-line">
                    <button
                        type="button"
                        onClick={() => setBuka(buka === r.id ? null : r.id)}
                        className="flex w-full items-center gap-2 px-2.5 py-1.5 text-left text-xs hover:bg-surface-2"
                    >
                        <span className="font-mono font-medium text-ink">{r.kode}</span>
                        <span className="text-ink-2">{r.nama}</span>
                        {r.khusus_perangkat && (
                            <Chip nada="info">Khusus Perangkat · Non-Acak</Chip>
                        )}
                        <span className="ml-auto font-mono text-[11px] text-ink-3">
                            {r.terisi}/{r.kapasitas}
                        </span>
                        <span className="text-ink-3">{buka === r.id ? '▾' : '▸'}</span>
                    </button>
                    {buka === r.id && (
                        <div className="border-t border-line px-2.5 py-2">
                            {r.peserta.length === 0 ? (
                                <p className="text-[11px] text-ink-3">Ruang ini kosong.</p>
                            ) : (
                                <div className="grid gap-x-4 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                                    {r.peserta.map((p) => (
                                        <span key={p.id} className="flex items-baseline gap-2 text-[11px]">
                                            <span className="font-mono text-ink-3">{p.nis}</span>
                                            <span className="text-ink">{p.nama}</span>
                                            <span className="ml-auto text-ink-3">{p.kelas}</span>
                                        </span>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            ))}
        </div>
    );
}

function Baris({ children }: { children: React.ReactNode }) {
    return (
        <p className="flex gap-2">
            <span className="text-ok">&#10003;</span>
            <span>{children}</span>
        </p>
    );
}

function KPI({
    label,
    nilai,
    nada,
    catatan,
}: {
    label: string;
    nilai: number;
    nada?: 'ok' | 'warn' | 'bad';
    catatan?: string;
}) {
    const warna =
        nada === 'ok'
            ? 'text-ok'
            : nada === 'warn'
              ? 'text-warn'
              : nada === 'bad'
                ? 'text-bad'
                : 'text-ink';

    return (
        <div className="rounded-wf border border-line bg-surface px-4 py-3">
            <p className="text-xs text-ink-3">{label}</p>
            <p className={'mt-1 font-mono text-2xl font-medium ' + warna}>
                {nilai.toLocaleString('id-ID')}
            </p>
            {catatan && <p className="mt-0.5 text-[11px] text-ink-3">{catatan}</p>}
        </div>
    );
}

/* --------------------------------------------------------------- Aksi */

function sebar(jalur: string, benih: string, mode: string) {
    router.post(`${jalur}/penempatan`, { benih, mode }, { preserveScroll: true });
}

function kocokUlang(jalur: string, mode: string) {
    router.post(`${jalur}/penempatan/kocok-ulang`, { mode }, { preserveScroll: true });
}

/** Kunci kursi - penjagaan sesudah daftar ruang dicetak dan ditempel. */
function kunci(jalur: string) {
    router.post(`${jalur}/penempatan/kunci`, {}, { preserveScroll: true });
}

/** Buka kunci - alasannya wajib, dan dicatat di log aktivitas. */
function bukaKunci(jalur: string, alasan: string) {
    router.post(`${jalur}/penempatan/buka-kunci`, { alasan }, { preserveScroll: true });
}

/** Minta alasan, lalu buka kunci. Dialognya sama dengan pembatalan sesi. */
async function mintaBukaKunci(jalur: string) {
    const alasan = await tanyaTeks({
        judul: 'Buka kunci penempatan?',
        pesan: 'Kursi bisa disebar ulang lagi, dan daftar ruang yang sudah dicetak tidak berlaku lagi.',
        label: 'Alasan membuka kunci',
        petunjuk: 'Alasan ini dicatat di log aktivitas - ia dibaca orang yang bertanya mengapa kursi berubah.',
        wajib: true,
        maksimal: 200,
        labelYa: 'Buka kunci',
        labelTidak: 'Jangan',
    });

    if (alasan === null) {
        return;
    }

    bukaKunci(jalur, alasan);
}

/** Terapkan peta ruang event ke SATU sesi - tombol "Pakai penempatan". */
function pakai(jalur: string, sesiId: number, benih: string) {
    router.post(`${jalur}/penempatan/sesi/${sesiId}`, { benih }, { preserveScroll: true });
}

/** Angka kecil berlabel - dipakai baris ringkas perangkat. */
function AngkaKecil({
    label,
    nilai,
    nada,
}: {
    label: string;
    nilai: number;
    nada?: 'ok' | 'bad';
}) {
    const warna = nada === 'ok' ? 'text-ok' : nada === 'bad' ? 'text-bad' : 'text-ink';

    return (
        <div className="rounded-wf border border-line/70 bg-surface-2/50 px-2.5 py-1.5">
            <p className="text-[10px] text-ink-3">{label}</p>
            <p className={'font-mono text-sm ' + warna}>{nilai}</p>
        </div>
    );
}
