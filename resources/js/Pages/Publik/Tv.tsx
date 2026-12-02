import { Head, usePage } from '@inertiajs/react';
import QRCode from 'qrcode';
import { type CSSProperties, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import '../../../css/tv-publik.css';

type RuangTv = {
    id: number;
    kode: string;
    nama: string | null;
    lokasi: string | null;
    pengawas: string[];
    peserta: number;
    mengerjakan: number;
    selesai: number;
    terputus: number;
    terkunci: number;
    laporan: 'belum' | 'draf' | 'siap' | 'selesai';
};

type SesiTv = {
    id: number;
    label: string;
    ujian: string | null;
    mapel: string | null;
    tanggal: string | null;
    jam: string;
    selesai: string | null;
    status: string;
    status_label: string;
};

type PotretTv = {
    ada: boolean;
    keadaan: 'berjalan' | 'menunggu' | 'selesai' | 'kosong';
    sekolah: string;
    diperbarui_jam: string;
    sesi: SesiTv | null;
    ruang: RuangTv[];
    angka: {
        peserta: number;
        mengerjakan: number;
        selesai: number;
        terputus: number;
        terkunci: number;
        belum_mulai: number;
    };
    laporan: {
        selesai: number;
        total: number;
    };
};

type PengumumanTv = {
    id: number;
    judul: string;
    isi: string;
    nada: string;
    dibuat: string | null;
};

type SesiBerikutnya = {
    id: number;
    label: string;
    mapel: string | null;
    ujian: string | null;
    hari: string | null;
    jam: string;
};

type SinyalTv = {
    id: number;
    ruang_id: number;
    ruang: string;
    ruang_nama: string | null;
    lokasi: string | null;
    jenis: string;
    label: string;
    catatan: string | null;
    pelapor: string | null;
    jam: string | null;
};

type TokenTv = {
    sesi_id?: number;
    sesi?: string;
    mapel?: string | null;
    ujian?: string | null;
    kode: string;
    berlaku_hingga: string | null;
};

type MuatanTv = {
    potret: PotretTv;
    mulai_iso?: string | null;
    selesai_iso: string | null;
    soal_versi?: number | null;
    soal_diperbarui_jam?: string | null;
    server_iso: string;
    token?: TokenTv | null;
    tokens?: TokenTv[];
    pengumuman: PengumumanTv[];
    sesi_berikutnya: SesiBerikutnya[];
    sinyal?: SinyalTv[];
};

type Props = MuatanTv & {
    slug: string;
    denyut_url: string;
};

type FilterRuang = 'semua' | 'kendala' | 'belum_ba';
type KecepatanCarousel = 'lambat' | 'normal' | 'cepat';

const INTERVAL_DENYUT_MS = 5_000;
const BATAS_SPARKLINE = 24;
const FAKTOR_KECEPATAN: Record<KecepatanCarousel, number> = {
    lambat: 1.55,
    normal: 1.0,
    cepat: 0.62,
};
const LABEL_KECEPATAN: Record<KecepatanCarousel, string> = {
    lambat: 'Lambat',
    normal: 'Normal',
    cepat: 'Cepat',
};

function formatJam(ms: number): string {
    return new Date(ms).toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    });
}

function formatTanggalSingkat(ms: number): string {
    return new Date(ms).toLocaleDateString('id-ID', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function formatHitungMundur(sisaDetik: number): string {
    const detik = Math.max(0, Math.floor(sisaDetik));
    const jam = Math.floor(detik / 3600);
    const menit = Math.floor((detik % 3600) / 60);
    const sis = detik % 60;

    return [jam, menit, sis].map((v) => String(v).padStart(2, '0')).join(':');
}

function hitungSisaDetik(iso: string | null | undefined, waktuServerMs: number): number | null {
    if (!iso) {
        return null;
    }
    const target = Date.parse(iso);
    if (Number.isNaN(target)) {
        return null;
    }
    return Math.max(0, Math.floor((target - waktuServerMs) / 1000));
}

function ringkasBeritaAcara(
    laporan: string,
    kelasMuted: string,
    gelap: boolean,
): { teks: string; kelas: string } {
    switch (laporan) {
        case 'selesai':
            return {
                teks: 'Selesai',
                kelas: gelap ? 'text-emerald-400' : 'text-emerald-600',
            };
        case 'siap':
            return {
                teks: 'Siap',
                kelas: gelap ? 'text-sky-400' : 'text-sky-600',
            };
        case 'draf':
            return {
                teks: 'Draf',
                kelas: gelap ? 'text-amber-400' : 'text-amber-600',
            };
        default:
            return { teks: 'Belum', kelas: kelasMuted };
    }
}

function judulSesi(s: SesiTv | null): string {
    if (!s) {
        return 'Belum ada sesi aktif';
    }

    const mapel = s.mapel?.trim() ?? '';
    const ujian = s.ujian?.trim() ?? '';

    if (ujian !== '' && mapel !== '' && !ujian.toLowerCase().includes(mapel.toLowerCase())) {
        return `${mapel} · ${ujian}`;
    }

    return ujian || mapel || 'Ujian';
}

function bunyikanChime(): void {
    if (typeof window === 'undefined') {
        return;
    }
    const Ctx =
        window.AudioContext ||
        (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctx) {
        return;
    }
    try {
        const ctx = new Ctx();
        [587.33, 880].forEach((freq, idx) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.value = freq;
            const t0 = ctx.currentTime + idx * 0.14;
            gain.gain.setValueAtTime(0.001, t0);
            gain.gain.exponentialRampToValueAtTime(0.11, t0 + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.001, t0 + 0.34);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(t0);
            osc.stop(t0 + 0.36);
        });
    } catch {
        // Abaikan bila autoplay audio diblokir oleh peramban
    }
}

function SparklineKendala({ nilai, gelap }: { nilai: number[]; gelap: boolean }) {
    if (nilai.length < 2) {
        return (
            <span
                className={`font-mono text-[10px] ${gelap ? 'text-slate-400' : 'text-ink-3'}`}
            >
                Memantau...
            </span>
        );
    }

    const lebar = 88;
    const tinggi = 28;
    const maks = Math.max(1, ...nilai);
    const titik = nilai.map((v, i) => {
        const x = 3 + (i / (nilai.length - 1)) * (lebar - 6);
        const y = tinggi - 4 - (v / maks) * (tinggi - 8);
        return { x, y };
    });
    const pathD = titik
        .map((t, idx) => `${idx === 0 ? 'M' : 'L'}${t.x.toFixed(1)} ${t.y.toFixed(1)}`)
        .join(' ');
    const terakhir = titik[titik.length - 1];
    const naik = nilai[nilai.length - 1] > nilai[0];
    const stroke = nilai[nilai.length - 1] > 0 ? '#fb7185' : '#34d399';

    return (
        <div className="flex flex-col items-end gap-0.5">
            <svg width={lebar} height={tinggi} viewBox={`0 0 ${lebar} ${tinggi}`} fill="none">
                <path
                    d={pathD}
                    stroke={stroke}
                    strokeWidth="2.2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
                <circle cx={terakhir.x} cy={terakhir.y} r="2.6" fill={stroke} />
            </svg>
            <span
                className={
                    'font-mono text-[10px] font-semibold ' +
                    (naik
                        ? 'text-rose-400'
                        : gelap
                          ? 'text-slate-400'
                          : 'text-ink-3')
                }
            >
                {naik ? '↗ Naik' : '→ Stabil'}
            </span>
        </div>
    );
}

type TemaTv = {
    akar: string;
    header: string;
    kartu: string;
    kartuSub: string;
    teks2: string;
    teks3: string;
    tombol: string;
    barBg: string;
    footer: string;
    fadeKiri: string;
    fadeKanan: string;
};

function KartuRuangTv({
    ruang: r,
    adaSinyal,
    gelap,
    tema,
    ukuranMarquee,
}: {
    ruang: RuangTv;
    adaSinyal: boolean;
    gelap: boolean;
    tema: TemaTv;
    ukuranMarquee: boolean;
}) {
    const persenSelesai = r.peserta > 0 ? Math.round((r.selesai / r.peserta) * 100) : 0;
    const persenAktif = r.peserta > 0 ? Math.round((r.mengerjakan / r.peserta) * 100) : 0;
    const adaTerkunci = r.terkunci > 0;
    const adaTerputus = r.terputus > 0;
    const ba = ringkasBeritaAcara(r.laporan, tema.teks3, gelap);

    const garisAtas =
        adaSinyal || adaTerkunci
            ? 'bg-rose-500'
            : adaTerputus
              ? 'bg-amber-400'
              : r.laporan === 'selesai'
                ? 'bg-emerald-400'
                : 'bg-sky-400';

    const batasKartu =
        adaSinyal || adaTerkunci
            ? gelap
                ? 'border-rose-500/60 bg-rose-950/35'
                : 'border-rose-300 bg-rose-50'
            : adaTerputus
              ? gelap
                  ? 'border-amber-500/50 bg-amber-950/25'
                  : 'border-amber-300 bg-amber-50'
              : tema.kartu;

    const lencanaKelas = adaSinyal
        ? gelap
            ? 'bg-rose-500/20 text-rose-300 ring-1 ring-rose-500/40'
            : 'bg-rose-100 text-rose-700 ring-1 ring-rose-300'
        : adaTerkunci
          ? gelap
              ? 'bg-rose-500/20 text-rose-300'
              : 'bg-rose-100 text-rose-700'
          : adaTerputus
            ? gelap
                ? 'bg-amber-500/20 text-amber-300'
                : 'bg-amber-100 text-amber-800'
            : r.laporan === 'selesai'
              ? gelap
                  ? 'bg-emerald-500/20 text-emerald-300'
                  : 'bg-emerald-100 text-emerald-700'
              : gelap
                ? 'bg-slate-800 text-slate-300'
                : 'bg-surface-2 text-ink-2';

    const lencanaTeks = adaSinyal
        ? 'Sinyal teknisi'
        : adaTerkunci
          ? `${r.terkunci} terkunci`
          : adaTerputus
            ? `${r.terputus} terputus`
            : r.laporan === 'selesai'
              ? 'BA Selesai'
              : `${r.peserta} peserta`;

    return (
        <article
            className={
                `relative flex shrink-0 flex-col justify-between overflow-hidden rounded-2xl border p-3.5 transition-colors ` +
                (ukuranMarquee ? 'w-[310px] sm:w-[325px] ' : 'w-full ') +
                batasKartu
            }
        >
            <span className={`absolute inset-x-0 top-0 h-1 ${garisAtas}`} aria-hidden="true" />

            <div>
                <div className="flex items-start justify-between gap-2 pt-0.5">
                    <div className="min-w-0">
                        <div className="flex items-baseline gap-2">
                            <span className="font-mono text-xl font-extrabold tracking-tight">
                                {r.kode}
                            </span>
                            {r.nama && (
                                <span className={`truncate text-xs font-semibold ${tema.teks2}`}>
                                    {r.nama}
                                </span>
                            )}
                        </div>
                        {r.lokasi && (
                            <p className={`truncate text-[11px] ${tema.teks3}`}>{r.lokasi}</p>
                        )}
                    </div>
                    <span
                        className={`shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-bold ${lencanaKelas}`}
                    >
                        {lencanaTeks}
                    </span>
                </div>

                <p className={`mt-1.5 truncate text-xs ${tema.teks3}`}>
                    Pengawas:{' '}
                    <span className={tema.teks2}>
                        {r.pengawas.length > 0 ? r.pengawas.join(', ') : 'Belum ditetapkan'}
                    </span>
                </p>
            </div>

            <div className="mt-2.5">
                <div
                    className={`flex h-2 w-full overflow-hidden rounded-full ${tema.barBg}`}
                    aria-hidden="true"
                >
                    <div
                        className="bg-emerald-500 transition-all"
                        style={{ width: `${persenSelesai}%` }}
                    />
                    <div
                        className="bg-sky-500 transition-all"
                        style={{ width: `${persenAktif}%` }}
                    />
                </div>
                <div className={`mt-1 flex justify-between font-mono text-[10.5px] ${tema.teks3}`}>
                    <span>Progres {Math.min(100, persenSelesai + persenAktif)}%</span>
                    <span>
                        {r.selesai}/{r.peserta} selesai
                    </span>
                </div>

                <div className="mt-2 grid grid-cols-5 gap-1.5 text-center">
                    <div className={`rounded-lg border px-1 py-1 ${tema.kartuSub}`}>
                        <p
                            className={`font-mono text-sm font-bold ${gelap ? 'text-sky-400' : 'text-sky-600'}`}
                        >
                            {r.mengerjakan}
                        </p>
                        <p className={`text-[9.5px] ${tema.teks3}`}>Aktif</p>
                    </div>
                    <div className={`rounded-lg border px-1 py-1 ${tema.kartuSub}`}>
                        <p
                            className={`font-mono text-sm font-bold ${gelap ? 'text-emerald-400' : 'text-emerald-600'}`}
                        >
                            {r.selesai}
                        </p>
                        <p className={`text-[9.5px] ${tema.teks3}`}>Selesai</p>
                    </div>
                    <div
                        className={`rounded-lg border px-1 py-1 ${
                            adaTerputus
                                ? gelap
                                    ? 'border-amber-500/50 bg-amber-500/15'
                                    : 'border-amber-300 bg-amber-100/70'
                                : tema.kartuSub
                        }`}
                    >
                        <p
                            className={`font-mono text-sm font-bold ${
                                adaTerputus
                                    ? gelap
                                        ? 'text-amber-300'
                                        : 'text-amber-700'
                                    : tema.teks3
                            }`}
                        >
                            {r.terputus}
                        </p>
                        <p className={`text-[9.5px] ${tema.teks3}`}>Putus</p>
                    </div>
                    <div
                        className={`rounded-lg border px-1 py-1 ${
                            adaTerkunci
                                ? gelap
                                    ? 'border-rose-500/50 bg-rose-500/15'
                                    : 'border-rose-300 bg-rose-100/80'
                                : tema.kartuSub
                        }`}
                    >
                        <p
                            className={`font-mono text-sm font-bold ${
                                adaTerkunci
                                    ? gelap
                                        ? 'text-rose-300'
                                        : 'text-rose-700'
                                    : tema.teks3
                            }`}
                        >
                            {r.terkunci}
                        </p>
                        <p className={`text-[9.5px] ${tema.teks3}`}>Kunci</p>
                    </div>
                    <div className={`rounded-lg border px-1 py-1 ${tema.kartuSub}`}>
                        <p className={`text-[11px] font-semibold leading-5 ${ba.kelas}`}>
                            {ba.teks}
                        </p>
                        <p className={`text-[9.5px] ${tema.teks3}`}>Berita Ac.</p>
                    </div>
                </div>
            </div>
        </article>
    );
}

export default function Tv({
    slug,
    potret: potretAwal,
    mulai_iso: mulaiAwal = null,
    selesai_iso: selesaiAwal,
    soal_versi: soalVersiAwal = null,
    soal_diperbarui_jam: soalJamAwal = null,
    server_iso: serverAwal,
    token: tokenAwal = null,
    tokens: tokensAwal = [],
    pengumuman: pengumumanAwal,
    sesi_berikutnya: berikutAwal,
    sinyal: sinyalAwal = [],
    denyut_url,
}: Props) {
    const { identitasAplikasi } = usePage().props as unknown as {
        identitasAplikasi?: { nama: string; logo: string | null };
    };

    const [muatan, setMuatan] = useState<MuatanTv>({
        potret: potretAwal,
        mulai_iso: mulaiAwal,
        selesai_iso: selesaiAwal,
        soal_versi: soalVersiAwal,
        soal_diperbarui_jam: soalJamAwal,
        server_iso: serverAwal,
        token: tokenAwal,
        tokens: tokensAwal,
        pengumuman: pengumumanAwal,
        sesi_berikutnya: berikutAwal,
        sinyal: sinyalAwal,
    });

    const [selisihJamMs, setSelisihJamMs] = useState<number>(
        () => Date.parse(serverAwal) - Date.now(),
    );
    const [sekarangMs, setSekarangMs] = useState<number>(() => Date.now());
    const [terakhirSuksesMs, setTerakhirSuksesMs] = useState<number>(() => Date.now());
    const [jedaCarousel, setJedaCarousel] = useState(false);
    const [kecepatan, setKecepatan] = useState<KecepatanCarousel>('normal');
    const [filterRuang, setFilterRuang] = useState<FilterRuang>('semua');
    const [gelap, setGelap] = useState(true);
    const [suaraAktif, setSuaraAktif] = useState(false);
    const [layarPenuh, setLayarPenuh] = useState(false);
    const [galatKoneksi, setGalatKoneksi] = useState<string | null>(null);
    const [qrDataUrl, setQrDataUrl] = useState<string | null>(null);
    const [riwayatKendala, setRiwayatKendala] = useState<number[]>(() => [
        potretAwal.angka.terkunci + potretAwal.angka.terputus,
    ]);

    const sinyalSebelumnyaRef = useRef<Set<number>>(new Set(sinyalAwal.map((s) => s.id)));
    const terkunciSebelumnyaRef = useRef<number>(potretAwal.angka.terkunci);
    const soalVersiSebelumnyaRef = useRef<number | null>(soalVersiAwal);

    const { potret, mulai_iso, selesai_iso, pengumuman, sesi_berikutnya } = muatan;
    const sinyal = muatan.sinyal ?? [];

    const sinyalPerRuang = useMemo(() => new Set(sinyal.map((s) => s.ruang_id)), [sinyal]);

    // Bangkitkan QR code nyata menuju halaman pantau publik di HP pengawas/panitia
    useEffect(() => {
        if (typeof window === 'undefined') {
            return;
        }
        const urlPantau = `${window.location.origin}/pantau/${slug}`;
        QRCode.toDataURL(urlPantau, { width: 128, margin: 1 })
            .then((url) => setQrDataUrl(url))
            .catch(() => setQrDataUrl(null));
    }, [slug]);

    // Jam digital & hitung mundur tiap detik
    useEffect(() => {
        const id = window.setInterval(() => setSekarangMs(Date.now()), 1000);
        return () => window.clearInterval(id);
    }, []);

    // Sinkron status fullscreen
    useEffect(() => {
        const onChange = () => setLayarPenuh(document.fullscreenElement !== null);
        document.addEventListener('fullscreenchange', onChange);
        return () => document.removeEventListener('fullscreenchange', onChange);
    }, []);

    // Polling live tiap 5 detik
    const segarkan = useCallback(async () => {
        try {
            const res = await fetch(denyut_url, {
                headers: { Accept: 'application/json' },
            });

            if (!res.ok) {
                setGalatKoneksi(
                    res.status === 429
                        ? 'Batas muat ulang tercapai, mencoba lagi...'
                        : 'Koneksi ke server terputus sementara',
                );
                return;
            }

            const data = (await res.json()) as MuatanTv;
            setMuatan(data);
            setTerakhirSuksesMs(Date.now());
            if (data.server_iso) {
                setSelisihJamMs(Date.parse(data.server_iso) - Date.now());
            }
            setGalatKoneksi(null);

            const kendalaSekarang =
                (data.potret?.angka?.terkunci ?? 0) + (data.potret?.angka?.terputus ?? 0);
            setRiwayatKendala((prev) => [...prev.slice(-(BATAS_SPARKLINE - 1)), kendalaSekarang]);

            const sinyalBaru = (data.sinyal ?? []).some(
                (s) => !sinyalSebelumnyaRef.current.has(s.id),
            );
            const terkunciBaru =
                (data.potret?.angka?.terkunci ?? 0) > terkunciSebelumnyaRef.current;
            const versiSoalBerubah =
                data.soal_versi !== null &&
                data.soal_versi !== undefined &&
                soalVersiSebelumnyaRef.current !== null &&
                data.soal_versi !== soalVersiSebelumnyaRef.current;

            if (suaraAktif && (sinyalBaru || terkunciBaru || versiSoalBerubah)) {
                bunyikanChime();
            }

            sinyalSebelumnyaRef.current = new Set((data.sinyal ?? []).map((s) => s.id));
            terkunciSebelumnyaRef.current = data.potret?.angka?.terkunci ?? 0;
            soalVersiSebelumnyaRef.current = data.soal_versi ?? null;
        } catch {
            setGalatKoneksi('Koneksi ke server terputus sementara');
        }
    }, [denyut_url, suaraAktif]);

    useEffect(() => {
        const id = window.setInterval(() => {
            void segarkan();
        }, INTERVAL_DENYUT_MS);

        return () => window.clearInterval(id);
    }, [segarkan]);

    // Urutkan ruang yang punya sinyal teknisi / kendala (terkunci/terputus) ke depan
    const ruangUrut = useMemo(() => {
        return [...potret.ruang].sort((a, b) => {
            const sinyalA = sinyalPerRuang.has(a.id) ? 1000 : 0;
            const sinyalB = sinyalPerRuang.has(b.id) ? 1000 : 0;
            const skorA = sinyalA + a.terkunci * 100 + a.terputus * 10;
            const skorB = sinyalB + b.terkunci * 100 + b.terputus * 10;
            if (skorA !== skorB) {
                return skorB - skorA;
            }
            return a.kode.localeCompare(b.kode, 'id');
        });
    }, [potret.ruang, sinyalPerRuang]);

    const ruangKendala = useMemo(
        () =>
            ruangUrut.filter(
                (r) => sinyalPerRuang.has(r.id) || r.terkunci > 0 || r.terputus > 0,
            ),
        [ruangUrut, sinyalPerRuang],
    );

    const ruangBelumBa = useMemo(
        () => ruangUrut.filter((r) => r.laporan !== 'selesai'),
        [ruangUrut],
    );

    const ruangTampil = useMemo(() => {
        if (filterRuang === 'kendala') {
            return ruangKendala;
        }
        if (filterRuang === 'belum_ba') {
            return ruangBelumBa;
        }
        return ruangUrut;
    }, [filterRuang, ruangUrut, ruangKendala, ruangBelumBa]);

    const pakaiMarquee = ruangTampil.length > 4;
    const durasiMarqueeDetik = Math.max(
        24,
        Math.round(ruangTampil.length * 4.5 * FAKTOR_KECEPATAN[kecepatan]),
    );

    const waktuServerMs = sekarangMs + selisihJamMs;
    const detikTertunda = Math.max(0, Math.floor((sekarangMs - terakhirSuksesMs) / 1000));
    const koneksiTertunda = galatKoneksi !== null || detikTertunda >= 20;

    const sisaDetikSesi = useMemo(
        () => (potret.keadaan === 'berjalan' ? hitungSisaDetik(selesai_iso, waktuServerMs) : null),
        [potret.keadaan, selesai_iso, waktuServerMs],
    );
    const sisaDetikMulai = useMemo(
        () => (potret.keadaan === 'menunggu' ? hitungSisaDetik(mulai_iso, waktuServerMs) : null),
        [potret.keadaan, mulai_iso, waktuServerMs],
    );

    const toggleFullscreen = async () => {
        try {
            if (document.fullscreenElement) {
                await document.exitFullscreen();
            } else {
                await document.documentElement.requestFullscreen();
            }
        } catch {
            // Abaikan bila peramban menolak fullscreen
        }
    };

    const gantiKecepatan = () => {
        setKecepatan((prev) =>
            prev === 'normal' ? 'cepat' : prev === 'cepat' ? 'lambat' : 'normal',
        );
    };

    const totalKendala = potret.angka.terkunci + potret.angka.terputus;
    const persenMengerjakan =
        potret.angka.peserta > 0
            ? Math.round((potret.angka.mengerjakan / potret.angka.peserta) * 100)
            : 0;
    const persenSelesai =
        potret.angka.peserta > 0
            ? Math.round((potret.angka.selesai / potret.angka.peserta) * 100)
            : 0;
    const persenBa =
        potret.laporan.total > 0
            ? Math.round((potret.laporan.selesai / potret.laporan.total) * 100)
            : 0;

    const daftarToken = useMemo(() => {
        if (potret.keadaan !== 'berjalan') {
            return [];
        }
        if (muatan.tokens && muatan.tokens.length > 0) {
            return muatan.tokens;
        }
        if (muatan.token) {
            return [
                {
                    ...muatan.token,
                    sesi_id: muatan.token.sesi_id ?? potret.sesi?.id,
                    sesi: muatan.token.sesi ?? potret.sesi?.label,
                    mapel: muatan.token.mapel ?? potret.sesi?.mapel ?? null,
                    ujian: muatan.token.ujian ?? potret.sesi?.ujian ?? null,
                },
            ];
        }
        return [];
    }, [potret.keadaan, potret.sesi, muatan.tokens, muatan.token]);

    const tema: TemaTv = gelap
        ? {
              akar: 'bg-slate-950 text-slate-100',
              header: 'border-slate-800 bg-slate-900/95',
              kartu: 'border-slate-800 bg-slate-900/90',
              kartuSub: 'border-slate-800 bg-slate-950/70',
              teks2: 'text-slate-300',
              teks3: 'text-slate-400',
              tombol: 'border-slate-700 bg-slate-800 text-slate-200 hover:bg-slate-700',
              barBg: 'bg-slate-800',
              footer: 'border-slate-800 bg-slate-900/80 text-slate-400',
              fadeKiri: 'from-slate-900/95',
              fadeKanan: 'from-slate-900/95',
          }
        : {
              akar: 'bg-paper text-ink',
              header: 'border-line bg-surface',
              kartu: 'border-line bg-surface',
              kartuSub: 'border-line bg-surface-2',
              teks2: 'text-ink-2',
              teks3: 'text-ink-3',
              tombol: 'border-line bg-surface-2 text-ink hover:bg-line/40',
              barBg: 'bg-line/50',
              footer: 'border-line bg-surface text-ink-3',
              fadeKiri: 'from-surface',
              fadeKanan: 'from-surface',
          };

    return (
        <>
            <Head title={`Layar IFP · ${potret.sekolah}`} />

            <div className={`flex min-h-screen w-full flex-col ${tema.akar}`}>
                {/* Banner peringatan saat koneksi tertunda / gagal polling */}
                {koneksiTertunda && (
                    <div
                        role="status"
                        className="flex shrink-0 items-center justify-between gap-3 border-b border-amber-500/40 bg-amber-500/15 px-5 py-2 text-xs font-semibold text-amber-300"
                    >
                        <span>
                            {galatKoneksi ?? 'Sinkronisasi tertunda'} — menampilkan data terakhir (
                            <span className="font-mono">{detikTertunda} dtk</span> lalu)
                        </span>
                        <span className="font-mono">
                            Pembaruan terakhir: {potret.diperbarui_jam}
                        </span>
                    </div>
                )}

                {/* Bar Atas IFP */}
                <header
                    className={`flex shrink-0 flex-wrap items-center justify-between gap-3 border-b px-5 py-3 ${tema.header}`}
                >
                    <div className="flex min-w-0 items-center gap-3">
                        {identitasAplikasi?.logo && (
                            <img
                                src={identitasAplikasi.logo}
                                alt={identitasAplikasi.nama || potret.sekolah}
                                className="h-10 w-auto max-w-[140px] shrink-0 object-contain"
                            />
                        )}
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="truncate text-lg font-bold tracking-tight lg:text-2xl">
                                    {potret.sekolah}
                                </h1>
                                <span
                                    className={
                                        'inline-flex shrink-0 items-center gap-1.5 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold uppercase ' +
                                        (potret.keadaan === 'berjalan'
                                            ? 'bg-emerald-500/20 text-emerald-400 ring-1 ring-emerald-500/40'
                                            : potret.keadaan === 'menunggu'
                                              ? 'bg-amber-500/20 text-amber-400 ring-1 ring-amber-500/40'
                                              : 'bg-slate-500/20 text-slate-400 ring-1 ring-slate-500/40')
                                    }
                                >
                                    {potret.keadaan === 'berjalan' && (
                                        <span className="h-2 w-2 animate-pulse rounded-full bg-emerald-400" />
                                    )}
                                    {potret.keadaan === 'berjalan'
                                        ? 'LIVE'
                                        : potret.keadaan === 'menunggu'
                                          ? 'MENUNGGU'
                                          : 'SIAGA'}
                                </span>
                                {muatan.soal_diperbarui_jam && potret.keadaan === 'berjalan' && (
                                    <span
                                        className={
                                            'inline-flex shrink-0 items-center rounded-full px-2.5 py-0.5 font-mono text-[11px] font-medium ' +
                                            (gelap
                                                ? 'bg-violet-500/15 text-violet-300 ring-1 ring-violet-500/35'
                                                : 'bg-violet-100 text-violet-700 ring-1 ring-violet-300')
                                        }
                                        title="Waktu pembaruan paket soal aktif"
                                    >
                                        ↻ Soal {muatan.soal_diperbarui_jam}
                                    </span>
                                )}
                            </div>
                            <p className={`mt-0.5 truncate text-xs lg:text-sm ${tema.teks2}`}>
                                {judulSesi(potret.sesi)}
                                {potret.sesi && (
                                    <span className={`ml-2 font-mono ${tema.teks3}`}>
                                        · {potret.sesi.label} · {potret.sesi.jam}
                                        {potret.sesi.selesai ? `–${potret.sesi.selesai}` : ''}
                                    </span>
                                )}
                            </p>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5 lg:gap-3">
                        {daftarToken.length === 1 && (
                            <div
                                className={
                                    'rounded-xl border px-3.5 py-1 text-right ' +
                                    (gelap
                                        ? 'border-emerald-500/50 bg-emerald-500/15 text-emerald-300'
                                        : 'border-emerald-600/40 bg-emerald-50 text-emerald-800')
                                }
                            >
                                <p className="text-[10px] font-medium uppercase tracking-wider opacity-85">
                                    Token {daftarToken[0].mapel || daftarToken[0].ujian || 'sesi'}
                                    {daftarToken[0].berlaku_hingga
                                        ? ` · s.d. ${daftarToken[0].berlaku_hingga}`
                                        : ''}
                                </p>
                                <p className="font-mono text-xl font-bold leading-tight tracking-widest lg:text-2xl">
                                    {daftarToken[0].kode}
                                </p>
                            </div>
                        )}

                        {sisaDetikSesi !== null && (
                            <div
                                className={
                                    'rounded-xl border px-3.5 py-1 text-right ' +
                                    (sisaDetikSesi <= 180
                                        ? 'border-rose-500/50 bg-rose-500/15 text-rose-300'
                                        : sisaDetikSesi <= 600
                                          ? 'border-amber-500/50 bg-amber-500/15 text-amber-300'
                                          : gelap
                                            ? 'border-sky-500/40 bg-sky-500/10 text-sky-300'
                                            : 'border-sky-300 bg-sky-50 text-sky-800')
                                }
                            >
                                <p className="text-[10px] font-medium uppercase tracking-wider opacity-80">
                                    Sisa waktu sesi
                                </p>
                                <p className="font-mono text-xl font-bold leading-tight lg:text-2xl">
                                    {formatHitungMundur(sisaDetikSesi)}
                                </p>
                            </div>
                        )}

                        {sisaDetikMulai !== null && (
                            <div
                                className={
                                    'rounded-xl border px-3.5 py-1 text-right ' +
                                    (gelap
                                        ? 'border-amber-500/45 bg-amber-500/15 text-amber-300'
                                        : 'border-amber-300 bg-amber-50 text-amber-800')
                                }
                            >
                                <p className="text-[10px] font-medium uppercase tracking-wider opacity-80">
                                    Mulai dalam
                                </p>
                                <p className="font-mono text-xl font-bold leading-tight lg:text-2xl">
                                    {formatHitungMundur(sisaDetikMulai)}
                                </p>
                            </div>
                        )}

                        <div className="text-right">
                            <p className={`text-[10px] uppercase tracking-wider ${tema.teks3}`}>
                                {formatTanggalSingkat(waktuServerMs)}
                            </p>
                            <p className="font-mono text-xl font-bold leading-tight lg:text-2xl">
                                {formatJam(waktuServerMs)}
                            </p>
                        </div>

                        <div className="flex items-center gap-1.5">
                            <button
                                type="button"
                                onClick={() => {
                                    const next = !suaraAktif;
                                    setSuaraAktif(next);
                                    if (next) {
                                        bunyikanChime();
                                    }
                                }}
                                className={
                                    'rounded-lg border px-2.5 py-2 text-xs font-medium ' +
                                    (suaraAktif
                                        ? gelap
                                            ? 'border-emerald-500/50 bg-emerald-500/15 text-emerald-300'
                                            : 'border-emerald-400 bg-emerald-50 text-emerald-700'
                                        : tema.tombol)
                                }
                                title="Aktifkan/bisukan chime saat ada sinyal baru atau siswa terkunci"
                            >
                                {suaraAktif ? 'Suara: ON' : 'Suara: OFF'}
                            </button>
                            <button
                                type="button"
                                onClick={() => setGelap((v) => !v)}
                                className={`rounded-lg border px-2.5 py-2 text-xs font-medium ${tema.tombol}`}
                                title="Ganti tema gelap/terang"
                            >
                                {gelap ? 'Terang' : 'Gelap'}
                            </button>
                            <button
                                type="button"
                                onClick={() => void toggleFullscreen()}
                                className={`rounded-lg border px-2.5 py-2 text-xs font-medium ${tema.tombol}`}
                                title="Layar penuh IFP"
                            >
                                {layarPenuh ? 'Keluar FS' : 'Layar Penuh'}
                            </button>
                        </div>
                    </div>
                </header>

                {/* Strip Token Mapel ketika lebih dari satu mapel berjalan bersamaan */}
                {daftarToken.length > 1 && (
                    <section
                        className={`flex flex-wrap items-center gap-2.5 border-b px-5 py-2 ${tema.header}`}
                        aria-label="Token Mapel Aktif"
                    >
                        <span
                            className={`text-[11px] font-semibold uppercase tracking-wider ${tema.teks3}`}
                        >
                            Token Mapel
                        </span>
                        <div className="flex flex-1 flex-wrap items-center gap-2">
                            {daftarToken.map((t) => (
                                <div
                                    key={t.sesi_id ?? `${t.mapel ?? t.ujian ?? 'sesi'}-${t.kode}`}
                                    className={
                                        'flex items-center gap-2.5 rounded-xl border px-3 py-1 ' +
                                        (gelap
                                            ? 'border-emerald-500/45 bg-emerald-500/15 text-emerald-300'
                                            : 'border-emerald-600/40 bg-emerald-50 text-emerald-800')
                                    }
                                >
                                    <div className="min-w-0 leading-tight">
                                        <p className="truncate text-[11px] font-semibold uppercase tracking-wide">
                                            {t.mapel || t.ujian || 'Ujian'}
                                        </p>
                                        <p className="text-[10px] opacity-80">
                                            {[t.sesi, t.berlaku_hingga ? `s.d. ${t.berlaku_hingga}` : null]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                    </div>
                                    <span className="font-mono text-lg font-bold tracking-widest">
                                        {t.kode}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                {/* Badan Utama: ATAS Carousel Ruang (Kiri -> Kanan), BAWAH Ringkasan & Info Lainnya */}
                <main className="flex flex-1 flex-col gap-4 p-4 lg:p-5">
                    {/* BAND ATAS: Carousel Status Ruang Ujian */}
                    <section
                        className={`flex flex-col gap-3 overflow-hidden rounded-2xl border py-3.5 ${tema.kartu}`}
                        aria-label="Status Ruang Ujian"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2 px-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="text-sm font-bold uppercase tracking-wider">
                                    Status Ruang Ujian ({potret.ruang.length} ruang)
                                </h2>
                                {pakaiMarquee && (
                                    <span
                                        className={
                                            'rounded-full border px-2.5 py-0.5 text-[11px] font-semibold ' +
                                            (gelap
                                                ? 'border-sky-500/40 bg-sky-500/15 text-sky-300'
                                                : 'border-sky-300 bg-sky-50 text-sky-700')
                                        }
                                    >
                                        {jedaCarousel
                                            ? 'Dijeda'
                                            : '⇄ Bergerak Otomatis (Kiri → Kanan)'}
                                    </span>
                                )}
                            </div>

                            {potret.ruang.length > 0 && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <div
                                        className={`inline-flex rounded-xl border p-0.5 ${tema.kartuSub}`}
                                        role="tablist"
                                        aria-label="Filter ruang ujian"
                                    >
                                        {(
                                            [
                                                ['semua', `Semua (${ruangUrut.length})`],
                                                ['kendala', `Kendala (${ruangKendala.length})`],
                                                ['belum_ba', `Belum BA (${ruangBelumBa.length})`],
                                            ] as const
                                        ).map(([kode, label]) => (
                                            <button
                                                key={kode}
                                                type="button"
                                                role="tab"
                                                aria-selected={filterRuang === kode}
                                                onClick={() => setFilterRuang(kode)}
                                                className={
                                                    'rounded-lg px-2.5 py-1 text-xs font-semibold transition-colors ' +
                                                    (filterRuang === kode
                                                        ? gelap
                                                            ? 'bg-slate-800 text-slate-100'
                                                            : 'bg-surface text-ink shadow-xs'
                                                        : tema.teks3)
                                                }
                                            >
                                                {label}
                                            </button>
                                        ))}
                                    </div>

                                    {pakaiMarquee && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={gantiKecepatan}
                                                className={`rounded-lg border px-2.5 py-1.5 text-xs font-medium ${tema.tombol}`}
                                                title="Ubah kecepatan gerak carousel"
                                            >
                                                Kecepatan: {LABEL_KECEPATAN[kecepatan]}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setJedaCarousel((v) => !v)}
                                                className={`rounded-lg border px-2.5 py-1.5 text-xs font-medium ${tema.tombol}`}
                                            >
                                                {jedaCarousel ? '▶ Putar' : '⏸ Jeda'}
                                            </button>
                                        </>
                                    )}
                                </div>
                            )}
                        </div>

                        {/* Strip Pinned: Ruang Butuh Tindakan Cepat agar tidak tertinggal putaran carousel */}
                        {ruangKendala.length > 0 && (
                            <div
                                className={
                                    'mx-4 flex flex-wrap items-center gap-2 rounded-xl border px-3 py-2 ' +
                                    (gelap
                                        ? 'border-rose-500/45 bg-rose-500/10'
                                        : 'border-rose-300 bg-rose-50')
                                }
                            >
                                <span
                                    className={`text-[11px] font-bold uppercase tracking-wider ${
                                        gelap ? 'text-rose-300' : 'text-rose-700'
                                    }`}
                                >
                                    ⚡ Butuh Tindakan Cepat:
                                </span>
                                {ruangKendala.slice(0, 6).map((rk) => {
                                    const tag = [
                                        sinyalPerRuang.has(rk.id) ? 'Sinyal' : null,
                                        rk.terkunci > 0 ? `${rk.terkunci} Terkunci` : null,
                                        rk.terputus > 0 ? `${rk.terputus} Putus` : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ');
                                    return (
                                        <span
                                            key={rk.id}
                                            className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${
                                                gelap
                                                    ? 'border-rose-500/40 bg-slate-900 text-slate-100'
                                                    : 'border-rose-300 bg-white text-ink'
                                            }`}
                                        >
                                            <span className="font-mono font-bold">{rk.kode}</span>
                                            {rk.nama && (
                                                <span className={tema.teks3}>{rk.nama}</span>
                                            )}
                                            <span
                                                className={
                                                    gelap ? 'text-rose-300' : 'text-rose-700'
                                                }
                                            >
                                                · {tag}
                                            </span>
                                        </span>
                                    );
                                })}
                                {ruangKendala.length > 6 && (
                                    <span
                                        className={`font-mono text-xs font-semibold ${
                                            gelap ? 'text-rose-300' : 'text-rose-700'
                                        }`}
                                    >
                                        +{ruangKendala.length - 6} ruang lagi
                                    </span>
                                )}
                            </div>
                        )}

                        {potret.ruang.length === 0 ? (
                            <div className="px-4 py-8 text-center">
                                <p className="text-lg font-semibold">
                                    {potret.keadaan === 'menunggu'
                                        ? 'Sesi ujian bersiap dimulai'
                                        : 'Belum ada sesi ujian yang sedang berjalan'}
                                </p>
                                <p className={`mx-auto mt-1.5 max-w-xl text-sm ${tema.teks3}`}>
                                    {potret.keadaan === 'menunggu'
                                        ? 'Layar ini akan menampilkan seluruh ruang secara otomatis begitu sesi dimulai.'
                                        : 'Layar siaga publik aktif. Pantau jadwal sesi berikutnya dan pengumuman panitia di bawah.'}
                                </p>
                            </div>
                        ) : ruangTampil.length === 0 ? (
                            <div className="px-4 py-6 text-center">
                                <p className="text-sm font-semibold">
                                    Tidak ada ruang yang cocok dengan filter aktif
                                </p>
                                <button
                                    type="button"
                                    onClick={() => setFilterRuang('semua')}
                                    className={`mt-2 rounded-lg border px-3 py-1.5 text-xs font-medium ${tema.tombol}`}
                                >
                                    Tampilkan Semua Ruang
                                </button>
                            </div>
                        ) : pakaiMarquee ? (
                            <div className="tv-carousel-viewport relative w-full overflow-hidden py-0.5">
                                <div
                                    aria-hidden="true"
                                    className={`pointer-events-none absolute inset-y-0 left-0 z-10 w-10 bg-gradient-to-r to-transparent ${tema.fadeKiri}`}
                                />
                                <div
                                    aria-hidden="true"
                                    className={`pointer-events-none absolute inset-y-0 right-0 z-10 w-10 bg-gradient-to-l to-transparent ${tema.fadeKanan}`}
                                />
                                <div
                                    className={`tv-carousel-track ${jedaCarousel ? 'is-paused' : ''}`}
                                    style={
                                        {
                                            '--tv-marquee-duration': `${durasiMarqueeDetik}s`,
                                        } as CSSProperties
                                    }
                                >
                                    <div className="flex items-stretch gap-3 pr-3">
                                        {ruangTampil.map((r) => (
                                            <KartuRuangTv
                                                key={r.id}
                                                ruang={r}
                                                adaSinyal={sinyalPerRuang.has(r.id)}
                                                gelap={gelap}
                                                tema={tema}
                                                ukuranMarquee
                                            />
                                        ))}
                                    </div>
                                    <div
                                        className="flex items-stretch gap-3 pr-3"
                                        aria-hidden="true"
                                    >
                                        {ruangTampil.map((r) => (
                                            <KartuRuangTv
                                                key={`dup-${r.id}`}
                                                ruang={r}
                                                adaSinyal={sinyalPerRuang.has(r.id)}
                                                gelap={gelap}
                                                tema={tema}
                                                ukuranMarquee
                                            />
                                        ))}
                                    </div>
                                </div>
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-3 px-4 sm:grid-cols-2 xl:grid-cols-4">
                                {ruangTampil.map((r) => (
                                    <KartuRuangTv
                                        key={r.id}
                                        ruang={r}
                                        adaSinyal={sinyalPerRuang.has(r.id)}
                                        gelap={gelap}
                                        tema={tema}
                                        ukuranMarquee={false}
                                    />
                                ))}
                            </div>
                        )}
                    </section>

                    {/* BAND BAWAH: KPI + Progres Sesi + 3 Panel Informasi */}
                    <section className="flex flex-1 flex-col gap-3.5" aria-label="Ringkasan dan Informasi Lainnya">
                        {/* Baris 1: 4 Kartu KPI */}
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <article className={`flex items-center justify-between gap-3 rounded-2xl border p-4 ${tema.kartu}`}>
                                <div>
                                    <p className={`text-[11px] font-bold uppercase tracking-wider ${tema.teks3}`}>
                                        Total Peserta
                                    </p>
                                    <p className="mt-1 font-mono text-3xl font-extrabold">
                                        {potret.angka.peserta}
                                    </p>
                                    <p className={`mt-0.5 text-xs ${tema.teks3}`}>
                                        Tersebar di {potret.ruang.length} ruang
                                    </p>
                                </div>
                                <span className={`rounded-xl border px-3 py-1.5 font-mono text-xs font-semibold ${tema.kartuSub}`}>
                                    {potret.angka.belum_mulai} belum mulai
                                </span>
                            </article>

                            <article className={`flex items-center justify-between gap-3 rounded-2xl border p-4 ${tema.kartu}`}>
                                <div>
                                    <p className={`text-[11px] font-bold uppercase tracking-wider ${tema.teks3}`}>
                                        Sedang Mengerjakan
                                    </p>
                                    <p className="mt-1 font-mono text-3xl font-extrabold text-sky-400">
                                        {potret.angka.mengerjakan}
                                    </p>
                                    <p className={`mt-0.5 text-xs ${tema.teks3}`}>
                                        Peserta aktif di ruang
                                    </p>
                                </div>
                                <span
                                    className={
                                        'rounded-xl border px-3 py-1.5 font-mono text-xs font-bold ' +
                                        (gelap
                                            ? 'border-sky-500/40 bg-sky-500/15 text-sky-300'
                                            : 'border-sky-300 bg-sky-50 text-sky-700')
                                    }
                                >
                                    {persenMengerjakan}%
                                </span>
                            </article>

                            <article className={`flex items-center justify-between gap-3 rounded-2xl border p-4 ${tema.kartu}`}>
                                <div>
                                    <p className={`text-[11px] font-bold uppercase tracking-wider ${tema.teks3}`}>
                                        Sudah Selesai
                                    </p>
                                    <p className="mt-1 font-mono text-3xl font-extrabold text-emerald-400">
                                        {potret.angka.selesai}
                                    </p>
                                    <p className={`mt-0.5 text-xs ${tema.teks3}`}>
                                        Berita acara selesai: {potret.laporan.selesai}/{potret.laporan.total}
                                    </p>
                                </div>
                                <span
                                    className={
                                        'rounded-xl border px-3 py-1.5 font-mono text-xs font-bold ' +
                                        (gelap
                                            ? 'border-emerald-500/40 bg-emerald-500/15 text-emerald-300'
                                            : 'border-emerald-300 bg-emerald-50 text-emerald-700')
                                    }
                                >
                                    {persenSelesai}%
                                </span>
                            </article>

                            <article
                                className={
                                    'flex items-center justify-between gap-3 rounded-2xl border p-4 ' +
                                    (totalKendala > 0
                                        ? gelap
                                            ? 'border-rose-500/55 bg-rose-950/35'
                                            : 'border-rose-300 bg-rose-50'
                                        : tema.kartu)
                                }
                            >
                                <div>
                                    <p className={`text-[11px] font-bold uppercase tracking-wider ${tema.teks3}`}>
                                        Terkunci / Putus
                                    </p>
                                    <p
                                        className={
                                            'mt-1 font-mono text-3xl font-extrabold ' +
                                            (totalKendala > 0 ? 'text-rose-400' : tema.teks3)
                                        }
                                    >
                                        {totalKendala}
                                    </p>
                                    <p className={`mt-0.5 text-xs ${tema.teks3}`}>
                                        {potret.angka.terkunci} terkunci · {potret.angka.terputus}{' '}
                                        terputus
                                    </p>
                                </div>
                                <SparklineKendala nilai={riwayatKendala} gelap={gelap} />
                            </article>
                        </div>

                        {/* Baris 2: Progres Sesi & Berita Acara Pengawas */}
                        {potret.ada && (
                            <div
                                className={`grid grid-cols-1 gap-4 rounded-2xl border px-4 py-3 md:grid-cols-2 ${tema.kartu}`}
                            >
                                <div>
                                    <div className="mb-1.5 flex items-baseline justify-between gap-2 text-xs">
                                        <span className="font-semibold">
                                            Progres Penyelesaian Peserta ({judulSesi(potret.sesi)})
                                        </span>
                                        <span className="font-mono font-bold text-sky-400">
                                            {persenSelesai}% selesai · {persenMengerjakan}% aktif
                                        </span>
                                    </div>
                                    <div
                                        className={`flex h-2 w-full overflow-hidden rounded-full ${tema.barBg}`}
                                    >
                                        <div
                                            className="bg-emerald-500 transition-all"
                                            style={{ width: `${persenSelesai}%` }}
                                        />
                                        <div
                                            className="bg-sky-500 transition-all"
                                            style={{ width: `${persenMengerjakan}%` }}
                                        />
                                    </div>
                                </div>

                                <div>
                                    <div className="mb-1.5 flex items-baseline justify-between gap-2 text-xs">
                                        <span className="font-semibold">
                                            Kelengkapan Berita Acara Pengawas
                                        </span>
                                        <span className="font-mono font-bold text-emerald-400">
                                            {potret.laporan.selesai} / {potret.laporan.total} ruang (
                                            {persenBa}%)
                                        </span>
                                    </div>
                                    <div
                                        className={`flex h-2 w-full overflow-hidden rounded-full ${tema.barBg}`}
                                    >
                                        <div
                                            className="bg-emerald-500 transition-all"
                                            style={{ width: `${persenBa}%` }}
                                        />
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Baris 3: 3 Panel Informasi Bawah */}
                        <div className="grid flex-1 grid-cols-1 gap-3.5 lg:grid-cols-12">
                            {/* Panel 1: Sinyal Teknisi / Panitia */}
                            <section
                                className={
                                    'flex flex-col rounded-2xl border p-4 lg:col-span-4 ' +
                                    (sinyal.length > 0
                                        ? gelap
                                            ? 'border-rose-500/60 bg-rose-950/35'
                                            : 'border-rose-300 bg-rose-50'
                                        : tema.kartu)
                                }
                            >
                                <div className="mb-2.5 flex items-center justify-between gap-2">
                                    <h2
                                        className={
                                            'flex items-center gap-2 text-xs font-bold uppercase tracking-wider ' +
                                            (sinyal.length > 0
                                                ? gelap
                                                    ? 'text-rose-300'
                                                    : 'text-rose-700'
                                                : 'opacity-80')
                                        }
                                    >
                                        {sinyal.length > 0 && (
                                            <span className="inline-block size-2 animate-ping rounded-full bg-rose-400" />
                                        )}
                                        Sinyal Teknisi / Panitia
                                    </h2>
                                    <span
                                        className={
                                            'rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ' +
                                            (sinyal.length > 0
                                                ? gelap
                                                    ? 'bg-rose-500/25 text-rose-200'
                                                    : 'bg-rose-100 text-rose-700'
                                                : tema.kartuSub)
                                        }
                                    >
                                        {sinyal.length} aktif
                                    </span>
                                </div>

                                {sinyal.length === 0 ? (
                                    <div
                                        className={
                                            'flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed p-5 text-center ' +
                                            (gelap
                                                ? 'border-emerald-500/35 bg-emerald-500/10 text-emerald-300'
                                                : 'border-emerald-300 bg-emerald-50 text-emerald-800')
                                        }
                                    >
                                        <p className="text-sm font-bold">
                                            Semua Ruang Terpantau Aman
                                        </p>
                                        <p className={`mt-1 text-xs ${tema.teks3}`}>
                                            Tidak ada sinyal bantuan teknisi atau panitia yang
                                            sedang aktif.
                                        </p>
                                    </div>
                                ) : (
                                    <div className="space-y-2">
                                        {sinyal.slice(0, 3).map((s) => (
                                            <article
                                                key={s.id}
                                                className={
                                                    'rounded-xl border px-3 py-2 ' +
                                                    (gelap
                                                        ? 'border-rose-500/40 bg-rose-500/10'
                                                        : 'border-rose-300 bg-white')
                                                }
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <p
                                                        className={`truncate text-sm font-bold ${
                                                            gelap
                                                                ? 'text-rose-200'
                                                                : 'text-rose-800'
                                                        }`}
                                                    >
                                                        {s.ruang}
                                                        {s.lokasi ? ` · ${s.lokasi}` : ''} —{' '}
                                                        {s.label}
                                                    </p>
                                                    {s.jam && (
                                                        <span
                                                            className={`shrink-0 font-mono text-[11px] ${
                                                                gelap
                                                                    ? 'text-rose-300'
                                                                    : 'text-rose-600'
                                                            }`}
                                                        >
                                                            {s.jam}
                                                        </span>
                                                    )}
                                                </div>
                                                {(s.catatan || s.pelapor) && (
                                                    <p
                                                        className={`mt-0.5 truncate text-xs ${
                                                            gelap
                                                                ? 'text-rose-100/80'
                                                                : 'text-ink-2'
                                                        }`}
                                                    >
                                                        {[
                                                            s.catatan,
                                                            s.pelapor
                                                                ? `Pelapor: ${s.pelapor}`
                                                                : null,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </p>
                                                )}
                                            </article>
                                        ))}
                                        {sinyal.length > 3 && (
                                            <p className="text-right font-mono text-[11px] text-rose-400">
                                                +{sinyal.length - 3} sinyal lainnya menunggu
                                                penanganan
                                            </p>
                                        )}
                                    </div>
                                )}
                            </section>

                            {/* Panel 2: Pengumuman Panitia */}
                            <section
                                className={`flex flex-col rounded-2xl border p-4 lg:col-span-4 ${tema.kartu}`}
                            >
                                <div className="mb-2.5 flex items-center justify-between gap-2">
                                    <h2 className="text-xs font-bold uppercase tracking-wider opacity-80">
                                        Pengumuman Panitia
                                    </h2>
                                    <span
                                        className={`rounded-full border px-2.5 py-0.5 font-mono text-[11px] ${tema.kartuSub}`}
                                    >
                                        {pengumuman.length} info
                                    </span>
                                </div>
                                {pengumuman.length === 0 ? (
                                    <p className={`text-sm ${tema.teks3}`}>
                                        Tidak ada pengumuman aktif saat ini.
                                    </p>
                                ) : (
                                    <div className="space-y-2.5">
                                        {pengumuman.map((p) => (
                                            <article
                                                key={p.id}
                                                className={
                                                    'rounded-xl border px-3.5 py-2.5 ' +
                                                    (p.nada === 'penting'
                                                        ? gelap
                                                            ? 'border-amber-500/50 bg-amber-500/10'
                                                            : 'border-amber-300 bg-amber-50'
                                                        : gelap
                                                          ? 'border-sky-500/35 bg-sky-500/10'
                                                          : 'border-sky-300 bg-sky-50')
                                                }
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <p className="text-sm font-semibold">
                                                        {p.judul}
                                                    </p>
                                                    {p.dibuat && (
                                                        <span
                                                            className={`shrink-0 font-mono text-[11px] ${tema.teks3}`}
                                                        >
                                                            {p.dibuat}
                                                        </span>
                                                    )}
                                                </div>
                                                <p
                                                    className={`mt-1 line-clamp-3 text-xs leading-relaxed ${tema.teks2}`}
                                                >
                                                    {p.isi}
                                                </p>
                                            </article>
                                        ))}
                                    </div>
                                )}
                            </section>

                            {/* Panel 3: Sesi Berikutnya & QR Pantau HP */}
                            <section
                                className={`flex flex-col justify-between gap-3 rounded-2xl border p-4 lg:col-span-4 ${tema.kartu}`}
                            >
                                <div>
                                    <div className="mb-2.5 flex items-center justify-between gap-2">
                                        <h2 className="text-xs font-bold uppercase tracking-wider opacity-80">
                                            Sesi Berikutnya
                                        </h2>
                                        <span
                                            className={`rounded-full border px-2.5 py-0.5 font-mono text-[11px] ${tema.kartuSub}`}
                                        >
                                            {sesi_berikutnya.length} jadwal
                                        </span>
                                    </div>
                                    {sesi_berikutnya.length === 0 ? (
                                        <p className={`text-sm ${tema.teks3}`}>
                                            Belum ada jadwal sesi berikutnya.
                                        </p>
                                    ) : (
                                        <ul className="space-y-2">
                                            {sesi_berikutnya.map((s) => (
                                                <li
                                                    key={s.id}
                                                    className={`flex items-center justify-between gap-2 rounded-xl border px-3 py-2 ${tema.kartuSub}`}
                                                >
                                                    <div className="min-w-0">
                                                        <p className="truncate text-sm font-semibold">
                                                            {s.mapel || s.ujian || 'Ujian'}
                                                        </p>
                                                        <p className={`text-xs ${tema.teks3}`}>
                                                            {s.hari} · {s.label}
                                                        </p>
                                                    </div>
                                                    <span className="shrink-0 font-mono text-xs font-bold text-sky-400">
                                                        {s.jam}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>

                                {qrDataUrl && (
                                    <div
                                        className={`flex items-center gap-3 rounded-xl border border-dashed px-3 py-2 ${tema.kartuSub}`}
                                    >
                                        <img
                                            src={qrDataUrl}
                                            alt={`QR Pantau Publik /pantau/${slug}`}
                                            className="h-12 w-12 shrink-0 rounded-md bg-white p-0.5"
                                        />
                                        <div className="min-w-0">
                                            <p className="truncate text-xs font-semibold">
                                                Pantau Cepat via HP
                                            </p>
                                            <p className={`truncate font-mono text-[11px] ${tema.teks3}`}>
                                                /pantau/{slug}
                                            </p>
                                        </div>
                                    </div>
                                )}
                            </section>
                        </div>
                    </section>
                </main>

                {/* Status Bawah */}
                <footer
                    className={`flex shrink-0 flex-wrap items-center justify-between gap-2 border-t px-5 py-2 text-xs ${tema.footer}`}
                >
                    <span className="flex items-center gap-2">
                        <span
                            className={`inline-block size-2 rounded-full ${
                                koneksiTertunda ? 'bg-amber-400' : 'bg-emerald-400'
                            }`}
                        />
                        {galatKoneksi ? (
                            <span className="text-amber-400">{galatKoneksi}</span>
                        ) : (
                            <>
                                Tersambung · diperbarui{' '}
                                <span className="font-mono">{potret.diperbarui_jam}</span> · Berita
                                acara selesai{' '}
                                <span className="font-mono">
                                    {potret.laporan.selesai}/{potret.laporan.total}
                                </span>
                            </>
                        )}
                    </span>
                    <span>Layar IFP Publik · Tanpa data personal siswa</span>
                </footer>
            </div>
        </>
    );
}
