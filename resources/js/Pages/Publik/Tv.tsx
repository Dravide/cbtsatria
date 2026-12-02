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

function ringkasBeritaAcara(laporan: string): { teks: string; kelas: string } {
    switch (laporan) {
        case 'selesai':
            return { teks: 'Selesai', kelas: 'text-ok' };
        case 'siap':
            return { teks: 'Siap', kelas: 'text-accent' };
        case 'draf':
            return { teks: 'Draf', kelas: 'text-warn' };
        default:
            return { teks: 'Belum', kelas: 'text-ink-3' };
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

function KartuRuangTv({
    ruang: r,
    adaSinyal,
    ukuranMarquee,
}: {
    ruang: RuangTv;
    adaSinyal: boolean;
    ukuranMarquee: boolean;
}) {
    const persenSelesai = r.peserta > 0 ? Math.round((r.selesai / r.peserta) * 100) : 0;
    const persenAktif = r.peserta > 0 ? Math.round((r.mengerjakan / r.peserta) * 100) : 0;
    const adaTerkunci = r.terkunci > 0;
    const adaTerputus = r.terputus > 0;
    const ba = ringkasBeritaAcara(r.laporan);

    const statusUrgent = adaSinyal || adaTerkunci;
    const kelasKartu = statusUrgent
        ? 'border-bad/45 bg-bad-bg'
        : adaTerputus
          ? 'border-warn/45 bg-warn-bg'
          : 'border-line bg-surface';

    const statusLabel = adaSinyal
        ? 'Sinyal teknisi'
        : adaTerkunci
          ? `${r.terkunci} terkunci`
          : adaTerputus
            ? `${r.terputus} terputus`
            : r.laporan === 'selesai'
              ? 'BA selesai'
              : `${r.peserta} peserta`;

    const statusKelas = statusUrgent
        ? 'text-bad'
        : adaTerputus
          ? 'text-warn'
          : r.laporan === 'selesai'
            ? 'text-ok'
            : 'text-ink-2';

    return (
        <article
            className={
                `flex shrink-0 flex-col justify-between rounded-wf border p-3.5 shadow-kotak ` +
                (ukuranMarquee ? 'w-[300px] sm:w-[316px] ' : 'w-full ') +
                kelasKartu
            }
        >
            <div>
                <div className="flex items-baseline justify-between gap-2">
                    <div className="min-w-0">
                        <div className="flex items-baseline gap-2">
                            <span className="font-mono text-lg font-bold tracking-tight text-ink">
                                {r.kode}
                            </span>
                            {r.nama && (
                                <span className="truncate text-xs font-medium text-ink-2">
                                    {r.nama}
                                </span>
                            )}
                        </div>
                        {r.lokasi && (
                            <p className="mt-0.5 truncate text-[11px] text-ink-3">{r.lokasi}</p>
                        )}
                    </div>
                    <span className={`shrink-0 font-mono text-[11px] font-semibold ${statusKelas}`}>
                        {statusLabel}
                    </span>
                </div>

                <p className="mt-1.5 truncate text-xs text-ink-3">
                    Pengawas:{' '}
                    <span className="text-ink-2">
                        {r.pengawas.length > 0 ? r.pengawas.join(', ') : 'Belum ditetapkan'}
                    </span>
                </p>
            </div>

            <div className="mt-3">
                <div
                    className="flex h-1.5 w-full overflow-hidden rounded-full bg-surface-2"
                    aria-hidden="true"
                >
                    <div
                        className="bg-ok transition-[width] duration-300"
                        style={{ width: `${persenSelesai}%` }}
                    />
                    <div
                        className="bg-accent transition-[width] duration-300"
                        style={{ width: `${persenAktif}%` }}
                    />
                </div>

                <div className="mt-2.5 grid grid-cols-5 divide-x divide-line border-t border-line pt-2 text-center">
                    <div className="px-1">
                        <p className="font-mono text-sm font-semibold text-accent">
                            {r.mengerjakan}
                        </p>
                        <p className="text-[10px] text-ink-3">Aktif</p>
                    </div>
                    <div className="px-1">
                        <p className="font-mono text-sm font-semibold text-ok">{r.selesai}</p>
                        <p className="text-[10px] text-ink-3">Selesai</p>
                    </div>
                    <div className="px-1">
                        <p
                            className={`font-mono text-sm font-semibold ${
                                adaTerputus ? 'text-warn' : 'text-ink-3'
                            }`}
                        >
                            {r.terputus}
                        </p>
                        <p className="text-[10px] text-ink-3">Putus</p>
                    </div>
                    <div className="px-1">
                        <p
                            className={`font-mono text-sm font-semibold ${
                                adaTerkunci ? 'text-bad' : 'text-ink-3'
                            }`}
                        >
                            {r.terkunci}
                        </p>
                        <p className="text-[10px] text-ink-3">Kunci</p>
                    </div>
                    <div className="px-1">
                        <p className={`text-[11px] font-semibold leading-5 ${ba.kelas}`}>
                            {ba.teks}
                        </p>
                        <p className="text-[10px] text-ink-3">BA</p>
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
    const [gelap, setGelap] = useState(false);
    const [suaraAktif, setSuaraAktif] = useState(false);
    const [layarPenuh, setLayarPenuh] = useState(false);
    const [galatKoneksi, setGalatKoneksi] = useState<string | null>(null);
    const [sedangMenyegarkan, setSedangMenyegarkan] = useState(false);
    const [qrDataUrl, setQrDataUrl] = useState<string | null>(null);

    const sinyalSebelumnyaRef = useRef<Set<number>>(new Set(sinyalAwal.map((s) => s.id)));
    const terkunciSebelumnyaRef = useRef<number>(potretAwal.angka.terkunci);
    const soalVersiSebelumnyaRef = useRef<number | null>(soalVersiAwal);

    const { potret, mulai_iso, selesai_iso, pengumuman, sesi_berikutnya } = muatan;
    const sinyal = muatan.sinyal ?? [];

    const sinyalPerRuang = useMemo(() => new Set(sinyal.map((s) => s.ruang_id)), [sinyal]);

    useEffect(() => {
        if (typeof window === 'undefined') {
            return;
        }
        const urlPantau = `${window.location.origin}/pantau/${slug}`;
        QRCode.toDataURL(urlPantau, { width: 112, margin: 1 })
            .then((url) => setQrDataUrl(url))
            .catch(() => setQrDataUrl(null));
    }, [slug]);

    useEffect(() => {
        const id = window.setInterval(() => setSekarangMs(Date.now()), 1000);
        return () => window.clearInterval(id);
    }, []);

    useEffect(() => {
        const onChange = () => setLayarPenuh(document.fullscreenElement !== null);
        document.addEventListener('fullscreenchange', onChange);
        return () => document.removeEventListener('fullscreenchange', onChange);
    }, []);

    const segarkan = useCallback(async () => {
        setSedangMenyegarkan(true);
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
        } finally {
            setSedangMenyegarkan(false);
        }
    }, [denyut_url, suaraAktif]);

    useEffect(() => {
        const id = window.setInterval(() => {
            void segarkan();
        }, INTERVAL_DENYUT_MS);

        return () => window.clearInterval(id);
    }, [segarkan]);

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

    const statusTeks =
        potret.keadaan === 'berjalan'
            ? 'LIVE'
            : potret.keadaan === 'menunggu'
              ? 'MENUNGGU'
              : 'SIAGA';

    const statusKelas =
        potret.keadaan === 'berjalan'
            ? 'text-ok'
            : potret.keadaan === 'menunggu'
              ? 'text-warn'
              : 'text-ink-3';

    const kelasTombol =
        'inline-flex min-h-[44px] items-center justify-center rounded-wf border border-line bg-surface px-3 py-2 text-xs font-medium text-ink transition-colors hover:bg-surface-2';

    return (
        <>
            <Head title={`Layar IFP · ${potret.sekolah}`} />

            <div
                className={
                    'konsol-admin tv-ifp flex min-h-screen w-full flex-col bg-paper text-ink' +
                    (gelap ? ' rangka-ujian' : '')
                }
            >
                {koneksiTertunda && (
                    <div
                        role="status"
                        className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-warn/40 bg-warn-bg px-5 py-2 text-xs font-medium text-warn"
                    >
                        <span>
                            {galatKoneksi ?? 'Sinkronisasi tertunda'}, menampilkan data terakhir (
                            <span className="font-mono">{detikTertunda} detik</span> lalu)
                        </span>
                        <span className="font-mono">Diperbarui: {potret.diperbarui_jam}</span>
                    </div>
                )}

                <header className="grid shrink-0 grid-cols-1 items-center gap-3 border-b border-line bg-surface px-5 py-3 lg:grid-cols-[1fr_auto_1fr] lg:gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-baseline gap-2.5">
                            <h1 className="font-display truncate text-lg font-bold tracking-tight text-ink lg:text-xl">
                                {potret.sekolah}
                            </h1>
                            <span
                                className={`inline-flex shrink-0 items-center gap-1.5 font-mono text-[11px] font-semibold uppercase tracking-wider ${statusKelas}`}
                            >
                                {potret.keadaan === 'berjalan' && (
                                    <span className="inline-block size-2 rounded-full bg-ok" />
                                )}
                                {statusTeks}
                            </span>
                            {muatan.soal_diperbarui_jam && potret.keadaan === 'berjalan' && (
                                <span className="font-mono text-[11px] text-ink-3">
                                    · Paket soal diperbarui {muatan.soal_diperbarui_jam}
                                </span>
                            )}
                        </div>
                        <p className="mt-0.5 truncate text-xs text-ink-2 lg:text-sm">
                            {judulSesi(potret.sesi)}
                            {potret.sesi && (
                                <span className="ml-2 font-mono text-ink-3">
                                    · {potret.sesi.label} · {potret.sesi.jam}
                                    {potret.sesi.selesai ? `–${potret.sesi.selesai}` : ''}
                                </span>
                            )}
                        </p>
                    </div>

                    <div className="order-first flex items-center justify-center lg:order-none">
                        {identitasAplikasi?.logo ? (
                            <img
                                src={identitasAplikasi.logo}
                                alt={identitasAplikasi.nama || potret.sekolah}
                                width={180}
                                height={44}
                                className="h-10 w-auto max-w-[180px] object-contain"
                            />
                        ) : (
                            <span className="hidden lg:block" aria-hidden="true" />
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-start gap-3 lg:justify-end">
                        {daftarToken.length === 1 && (
                            <div className="rounded-wf border border-accent/40 bg-accent-soft px-3.5 py-1 text-right">
                                <p className="text-[10px] font-medium uppercase tracking-wider text-ink-2">
                                    Token {daftarToken[0].mapel || daftarToken[0].ujian || 'sesi'}
                                    {daftarToken[0].berlaku_hingga
                                        ? ` · s.d. ${daftarToken[0].berlaku_hingga}`
                                        : ''}
                                </p>
                                <p className="font-mono text-xl font-bold leading-tight tracking-widest text-accent lg:text-2xl">
                                    {daftarToken[0].kode}
                                </p>
                            </div>
                        )}

                        {sisaDetikSesi !== null && (
                            <div className="rounded-wf border border-line bg-surface-2 px-3.5 py-1 text-right">
                                <p className="text-[10px] font-medium uppercase tracking-wider text-ink-3">
                                    Sisa waktu sesi
                                </p>
                                <p
                                    className={
                                        'font-mono text-xl font-bold leading-tight lg:text-2xl ' +
                                        (sisaDetikSesi <= 180
                                            ? 'text-bad'
                                            : sisaDetikSesi <= 600
                                              ? 'text-warn'
                                              : 'text-ink')
                                    }
                                >
                                    {formatHitungMundur(sisaDetikSesi)}
                                </p>
                            </div>
                        )}

                        {sisaDetikMulai !== null && (
                            <div className="rounded-wf border border-warn/40 bg-warn-bg px-3.5 py-1 text-right">
                                <p className="text-[10px] font-medium uppercase tracking-wider text-ink-2">
                                    Mulai dalam
                                </p>
                                <p className="font-mono text-xl font-bold leading-tight text-warn lg:text-2xl">
                                    {formatHitungMundur(sisaDetikMulai)}
                                </p>
                            </div>
                        )}

                        <div className="text-right">
                            <p className="text-[10px] uppercase tracking-wider text-ink-3">
                                {formatTanggalSingkat(waktuServerMs)}
                            </p>
                            <p className="font-mono text-xl font-bold leading-tight text-ink lg:text-2xl">
                                {formatJam(waktuServerMs)}
                            </p>
                        </div>

                        <div className="flex items-center gap-1.5 border-l border-line pl-3">
                            <button
                                type="button"
                                aria-pressed={suaraAktif}
                                onClick={() => {
                                    const next = !suaraAktif;
                                    setSuaraAktif(next);
                                    if (next) {
                                        bunyikanChime();
                                    }
                                }}
                                className={
                                    suaraAktif
                                        ? 'inline-flex min-h-[44px] items-center justify-center rounded-wf border border-ok/50 bg-ok-bg px-3 py-2 text-xs font-medium text-ok transition-colors'
                                        : kelasTombol
                                }
                                title="Aktifkan atau bisukan tanda suara saat ada sinyal atau peserta terkunci baru"
                            >
                                {suaraAktif ? 'Suara aktif' : 'Suara mati'}
                            </button>
                            <button
                                type="button"
                                aria-pressed={gelap}
                                onClick={() => setGelap((v) => !v)}
                                className={kelasTombol}
                            >
                                {gelap ? 'Mode terang' : 'Mode gelap'}
                            </button>
                            <button
                                type="button"
                                aria-pressed={layarPenuh}
                                onClick={() => void toggleFullscreen()}
                                className={kelasTombol}
                            >
                                {layarPenuh ? 'Keluar layar penuh' : 'Layar penuh'}
                            </button>
                        </div>
                    </div>
                </header>

                {daftarToken.length > 1 && (
                    <section
                        className="flex flex-wrap items-center gap-3 border-b border-line bg-surface px-5 py-2"
                        aria-label="Token Mapel Aktif"
                    >
                        <span className="text-[11px] font-semibold uppercase tracking-wider text-ink-3">
                            Token mapel aktif
                        </span>
                        <div className="flex flex-1 flex-wrap items-center gap-2.5">
                            {daftarToken.map((t) => (
                                <div
                                    key={t.sesi_id ?? `${t.mapel ?? t.ujian ?? 'sesi'}-${t.kode}`}
                                    className="flex items-center gap-3 rounded-wf border border-accent/35 bg-accent-soft px-3 py-1"
                                >
                                    <div className="min-w-0 leading-tight">
                                        <p className="truncate text-xs font-semibold text-ink">
                                            {t.mapel || t.ujian || 'Ujian'}
                                        </p>
                                        <p className="font-mono text-[10px] text-ink-2">
                                            {[t.sesi, t.berlaku_hingga ? `s.d. ${t.berlaku_hingga}` : null]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                    </div>
                                    <span className="font-mono text-lg font-bold tracking-widest text-accent">
                                        {t.kode}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                <main className="flex flex-1 flex-col gap-4 px-5 py-4">
                    {/* Bagian Atas: Carousel Ruang Ujian (kiri ke kanan otomatis) */}
                    <section
                        className="flex flex-col gap-3 rounded-wf border border-line bg-surface py-3.5 shadow-wf"
                        aria-label="Status Ruang Ujian"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2 px-4">
                            <div className="flex flex-wrap items-baseline gap-2.5">
                                <h2 className="font-display text-sm font-bold uppercase tracking-wider text-ink">
                                    Status Ruang Ujian
                                </h2>
                                <span className="font-mono text-xs text-ink-3">
                                    {potret.ruang.length} ruang
                                    {pakaiMarquee
                                        ? jedaCarousel
                                            ? ' · dijeda'
                                            : ' · bergerak kiri ke kanan'
                                        : ''}
                                </span>
                            </div>

                            {potret.ruang.length > 0 && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <div
                                        className="inline-flex rounded-wf border border-line bg-surface-2 p-0.5"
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
                                                    'inline-flex min-h-[44px] items-center rounded-md px-3 py-1.5 text-xs font-medium transition-colors ' +
                                                    (filterRuang === kode
                                                        ? 'bg-surface font-semibold text-ink shadow-kotak'
                                                        : 'text-ink-3 hover:text-ink')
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
                                                className={kelasTombol}
                                            >
                                                Kecepatan: {LABEL_KECEPATAN[kecepatan]}
                                            </button>
                                            <button
                                                type="button"
                                                aria-pressed={jedaCarousel}
                                                onClick={() => setJedaCarousel((v) => !v)}
                                                className={kelasTombol}
                                            >
                                                {jedaCarousel ? 'Lanjut' : 'Jeda'}
                                            </button>
                                        </>
                                    )}
                                </div>
                            )}
                        </div>

                        {ruangKendala.length > 0 && (
                            <div className="mx-4 flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-wf border border-bad/40 bg-bad-bg px-3.5 py-2 text-xs">
                                <span className="font-semibold uppercase tracking-wider text-bad">
                                    Butuh perhatian:
                                </span>
                                <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-ink">
                                    {ruangKendala.slice(0, 6).map((rk) => {
                                        const rincian = [
                                            sinyalPerRuang.has(rk.id) ? 'sinyal' : null,
                                            rk.terkunci > 0 ? `${rk.terkunci} terkunci` : null,
                                            rk.terputus > 0 ? `${rk.terputus} putus` : null,
                                        ]
                                            .filter(Boolean)
                                            .join(', ');
                                        return (
                                            <span key={rk.id} className="font-mono">
                                                <strong>{rk.kode}</strong>{' '}
                                                <span className="text-ink-2">({rincian})</span>
                                            </span>
                                        );
                                    })}
                                    {ruangKendala.length > 6 && (
                                        <span className="font-mono text-ink-2">
                                            +{ruangKendala.length - 6} ruang lainnya
                                        </span>
                                    )}
                                </div>
                            </div>
                        )}

                        {potret.ruang.length === 0 ? (
                            <div className="px-4 py-8 text-center">
                                <p className="text-base font-semibold text-ink">
                                    {potret.keadaan === 'menunggu'
                                        ? 'Sesi ujian bersiap dimulai'
                                        : 'Belum ada sesi ujian yang sedang berjalan'}
                                </p>
                                <p className="mx-auto mt-1 max-w-xl text-xs text-ink-3">
                                    {potret.keadaan === 'menunggu'
                                        ? 'Daftar ruang ujian tampil otomatis begitu sesi dibuka oleh admin atau panitia.'
                                        : 'Layar siaga publik aktif. Jadwal sesi berikutnya dan pengumuman panitia ditampilkan di bawah.'}
                                </p>
                            </div>
                        ) : ruangTampil.length === 0 ? (
                            <div className="px-4 py-6 text-center">
                                <p className="text-sm font-medium text-ink">
                                    Tidak ada ruang pada filter ini
                                </p>
                                <button
                                    type="button"
                                    onClick={() => setFilterRuang('semua')}
                                    className={`mt-2 ${kelasTombol}`}
                                >
                                    Tampilkan semua ruang
                                </button>
                            </div>
                        ) : pakaiMarquee ? (
                            <div className="tv-carousel-viewport relative w-full overflow-hidden">
                                <div
                                    aria-hidden="true"
                                    className="pointer-events-none absolute inset-y-0 left-0 z-10 w-8 bg-gradient-to-r from-surface to-transparent"
                                />
                                <div
                                    aria-hidden="true"
                                    className="pointer-events-none absolute inset-y-0 right-0 z-10 w-8 bg-gradient-to-l from-surface to-transparent"
                                />
                                <div
                                    className={`tv-carousel-track ${jedaCarousel ? 'is-paused' : ''}`}
                                    style={
                                        {
                                            '--tv-marquee-duration': `${durasiMarqueeDetik}s`,
                                        } as CSSProperties
                                    }
                                >
                                    <div className="flex items-stretch gap-3 px-1.5">
                                        {ruangTampil.map((r) => (
                                            <KartuRuangTv
                                                key={r.id}
                                                ruang={r}
                                                adaSinyal={sinyalPerRuang.has(r.id)}
                                                ukuranMarquee
                                            />
                                        ))}
                                    </div>
                                    <div
                                        className="flex items-stretch gap-3 px-1.5"
                                        aria-hidden="true"
                                    >
                                        {ruangTampil.map((r) => (
                                            <KartuRuangTv
                                                key={`dup-${r.id}`}
                                                ruang={r}
                                                adaSinyal={sinyalPerRuang.has(r.id)}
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
                                        ukuranMarquee={false}
                                    />
                                ))}
                            </div>
                        )}
                    </section>

                    {/* Bagian Bawah: Ringkasan Peserta + 3 Kolom Informasi */}
                    <section
                        className="grid grid-cols-2 divide-x divide-y divide-line rounded-wf border border-line bg-surface shadow-kotak lg:grid-cols-4 lg:divide-y-0"
                        aria-label="Ringkasan Peserta"
                    >
                        <div className="px-4 py-3">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-ink-3">
                                Total peserta
                            </p>
                            <p className="mt-1 font-mono text-2xl font-bold text-ink lg:text-3xl">
                                {potret.angka.peserta}
                            </p>
                            <p className="mt-0.5 text-xs text-ink-3">
                                {potret.angka.belum_mulai} belum mulai
                            </p>
                        </div>

                        <div className="px-4 py-3">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-ink-3">
                                Sedang mengerjakan
                            </p>
                            <p className="mt-1 font-mono text-2xl font-bold text-accent lg:text-3xl">
                                {potret.angka.mengerjakan}
                            </p>
                            <p className="mt-0.5 text-xs text-ink-3">
                                Aktif di {potret.ruang.length} ruang
                            </p>
                        </div>

                        <div className="px-4 py-3">
                            <p className="text-[11px] font-medium uppercase tracking-wider text-ink-3">
                                Sudah selesai
                            </p>
                            <p className="mt-1 font-mono text-2xl font-bold text-ok lg:text-3xl">
                                {potret.angka.selesai}
                            </p>
                            <p className="mt-0.5 text-xs text-ink-3">
                                Berita acara {potret.laporan.selesai}/{potret.laporan.total}
                            </p>
                        </div>

                        <div className={`px-4 py-3 ${totalKendala > 0 ? 'bg-bad-bg' : ''}`}>
                            <p className="text-[11px] font-medium uppercase tracking-wider text-ink-3">
                                Terkunci / putus
                            </p>
                            <p
                                className={`mt-1 font-mono text-2xl font-bold lg:text-3xl ${
                                    totalKendala > 0 ? 'text-bad' : 'text-ink-3'
                                }`}
                            >
                                {totalKendala}
                            </p>
                            <p className="mt-0.5 text-xs text-ink-3">
                                {potret.angka.terkunci} terkunci, {potret.angka.terputus} putus
                            </p>
                        </div>
                    </section>

                    <div className="grid flex-1 grid-cols-1 gap-4 lg:grid-cols-12">
                        {/* Sinyal Teknisi / Panitia */}
                        <section
                            className={
                                'flex flex-col rounded-wf border p-4 shadow-kotak lg:col-span-4 ' +
                                (sinyal.length > 0
                                    ? 'border-bad/45 bg-bad-bg'
                                    : 'border-line bg-surface')
                            }
                        >
                            <div className="mb-3 flex items-baseline justify-between gap-2">
                                <h2
                                    className={`font-display text-xs font-bold uppercase tracking-wider ${
                                        sinyal.length > 0 ? 'text-bad' : 'text-ink-2'
                                    }`}
                                >
                                    Sinyal teknisi &amp; panitia
                                </h2>
                                <span className="font-mono text-xs text-ink-3">
                                    {sinyal.length} aktif
                                </span>
                            </div>

                            {sinyal.length === 0 ? (
                                <p className="text-sm text-ink-3">
                                    Tidak ada sinyal teknisi atau panitia yang aktif saat ini.
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {sinyal.slice(0, 4).map((s) => (
                                        <article
                                            key={s.id}
                                            className="rounded-wf border border-bad/35 bg-surface px-3 py-2"
                                        >
                                            <div className="flex items-baseline justify-between gap-2">
                                                <p className="truncate text-sm font-semibold text-ink">
                                                    {s.ruang}
                                                    {s.lokasi ? ` · ${s.lokasi}` : ''} · {s.label}
                                                </p>
                                                {s.jam && (
                                                    <span className="shrink-0 font-mono text-[11px] text-ink-3">
                                                        {s.jam}
                                                    </span>
                                                )}
                                            </div>
                                            {(s.catatan || s.pelapor) && (
                                                <p className="mt-0.5 truncate text-xs text-ink-2">
                                                    {[
                                                        s.catatan,
                                                        s.pelapor ? `Pelapor: ${s.pelapor}` : null,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </p>
                                            )}
                                        </article>
                                    ))}
                                    {sinyal.length > 4 && (
                                        <p className="text-right font-mono text-xs text-bad">
                                            +{sinyal.length - 4} sinyal lainnya menunggu
                                        </p>
                                    )}
                                </div>
                            )}
                        </section>

                        {/* Pengumuman Panitia */}
                        <section className="flex flex-col rounded-wf border border-line bg-surface p-4 shadow-kotak lg:col-span-4">
                            <h2 className="font-display mb-3 text-xs font-bold uppercase tracking-wider text-ink-2">
                                Pengumuman panitia
                            </h2>
                            {pengumuman.length === 0 ? (
                                <p className="text-sm text-ink-3">
                                    Belum ada pengumuman aktif saat ini.
                                </p>
                            ) : (
                                <div className="space-y-2.5">
                                    {pengumuman.map((p) => (
                                        <article
                                            key={p.id}
                                            className={
                                                'rounded-wf border border-l-2 border-line px-3 py-2.5 ' +
                                                (p.nada === 'penting'
                                                    ? 'border-l-warn bg-warn-bg'
                                                    : 'border-l-accent bg-surface-2')
                                            }
                                        >
                                            <div className="flex items-baseline justify-between gap-2">
                                                <p className="text-sm font-semibold text-ink">
                                                    {p.judul}
                                                </p>
                                                {p.dibuat && (
                                                    <span className="shrink-0 font-mono text-[11px] text-ink-3">
                                                        {p.dibuat}
                                                    </span>
                                                )}
                                            </div>
                                            <p className="mt-1 line-clamp-3 text-xs leading-relaxed text-ink-2">
                                                {p.isi}
                                            </p>
                                        </article>
                                    ))}
                                </div>
                            )}
                        </section>

                        {/* Sesi Berikutnya & Tautan Pantau HP */}
                        <section className="flex flex-col justify-between gap-3 rounded-wf border border-line bg-surface p-4 shadow-kotak lg:col-span-4">
                            <div>
                                <h2 className="font-display mb-3 text-xs font-bold uppercase tracking-wider text-ink-2">
                                    Sesi berikutnya
                                </h2>
                                {sesi_berikutnya.length === 0 ? (
                                    <p className="text-sm text-ink-3">
                                        Belum ada jadwal sesi berikutnya.
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-line rounded-wf border border-line bg-surface-2">
                                        {sesi_berikutnya.map((s) => (
                                            <li
                                                key={s.id}
                                                className="flex items-center justify-between gap-3 px-3 py-2"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm font-semibold text-ink">
                                                        {s.mapel || s.ujian || 'Ujian'}
                                                    </p>
                                                    <p className="text-xs text-ink-3">
                                                        {s.hari} · {s.label}
                                                    </p>
                                                </div>
                                                <span className="shrink-0 font-mono text-xs font-semibold text-accent">
                                                    {s.jam}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            {qrDataUrl && (
                                <div className="flex items-center gap-3 border-t border-line pt-3">
                                    <img
                                        src={qrDataUrl}
                                        alt={`Kode QR menuju laman pantau publik /pantau/${slug}`}
                                        width={48}
                                        height={48}
                                        className="h-12 w-12 shrink-0 rounded border border-line bg-white p-0.5"
                                    />
                                    <div className="min-w-0">
                                        <p className="text-xs font-medium text-ink">
                                            Pantau melalui ponsel
                                        </p>
                                        <p className="truncate font-mono text-[11px] text-ink-3">
                                            /pantau/{slug}
                                        </p>
                                    </div>
                                </div>
                            )}
                        </section>
                    </div>
                </main>

                <footer className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-line bg-surface px-5 py-2 text-xs text-ink-3">
                    <span>
                        {galatKoneksi ? (
                            <span className="text-warn">{galatKoneksi}</span>
                        ) : (
                            <>
                                {sedangMenyegarkan ? 'Menyegarkan' : 'Tersambung'} · diperbarui{' '}
                                <span className="font-mono text-ink-2">
                                    {potret.diperbarui_jam}
                                </span>{' '}
                                · Berita acara selesai{' '}
                                <span className="font-mono text-ink-2">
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
