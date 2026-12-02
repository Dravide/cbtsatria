import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import {
    Chip,
    Field,
    Peringatan,
    Tombol,
    TombolTautan,
    kelasInput,
} from '@/Components/ui';
import { selesaikanResponsAi } from '@/lib/pantauTugasAi';

type PaketOpsi = {
    id: number;
    kode: string;
    nama: string;
    mapel: string;
    tingkat: string;
    butir: number;
    status: string;
    status_label: string;
    penulis: string;
};

type KisiRow = {
    nomor: number;
    question_id: number;
    kode_soal: string;
    jenis: string;
    bobot: number;
    tingkat_kesulitan: string;
    cuplikan: string;
    cp_kd: string;
    materi_pokok: string;
    indikator_soal: string;
    level_kognitif: 'L1' | 'L2' | 'L3';
    dimensi_kognitif: string;
    kunci_singkat: string;
    edited_manually: boolean;
    verified: boolean;
    belum_digenerate: boolean;
    perlu_sinkron: boolean;
};

type DataAktif = {
    paket: {
        id: number;
        kode: string;
        nama: string;
        mapel: string;
        tingkat: string;
        penulis: string;
        status: string;
        jumlah_butir: number;
        total_bobot: number;
    };
    blueprint: {
        id: number | null;
        kurikulum: string;
        kurikulum_label: string;
        gaya_indikator: string;
        judul_asesmen: string;
        tahun_pelajaran: string;
        alokasi_waktu: string;
        nama_penyusun: string;
        nip_penyusun: string;
        nama_pengetahui: string;
        nip_pengetahui: string;
        jabatan_pengetahui: string;
        arahan_cp: string;
        sertakan_kunci: boolean;
        model_ai: string | null;
        generated_at: string | null;
    };
    rows: KisiRow[];
    rekap_level: Record<'L1' | 'L2' | 'L3', { jumlah: number; bobot: number; nomor: number[] }>;
    rekap_jenis: Record<string, number>;
    sync: {
        tersedia: boolean;
        sinkron: boolean;
        butir_baru: number;
        total_butir: number;
    };
    kop: {
        nama?: string | null;
        alamat?: string | null;
        npsn?: string | null;
    };
};

type KuotaAi = { batas: number; terpakai: number; sisa: number } | null;

type Props = {
    paket_opsi: PaketOpsi[];
    aktif: DataAktif | null;
    kuota_ai: KuotaAi;
    ai_siap: boolean;
    kurikulum_opsi: { nilai: string; label: string }[];
    gaya_opsi: { nilai: string; label: string }[];
    boleh_kelola: boolean;
};

function xsrfToken(): string {
    const cocok = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return cocok ? decodeURIComponent(cocok[1]) : '';
}

export default function UnduhKisiKisiIndex({
    paket_opsi,
    aktif,
    kuota_ai,
    ai_siap,
    kurikulum_opsi,
    gaya_opsi,
    boleh_kelola,
}: Props) {
    const [kuota, setKuota] = useState<KuotaAi>(kuota_ai);
    const [dataAktif, setDataAktif] = useState<DataAktif | null>(aktif);

    // State form header kisi-kisi
    const [kurikulum, setKurikulum] = useState(aktif?.blueprint.kurikulum ?? 'merdeka');
    const [gayaIndikator, setGayaIndikator] = useState(aktif?.blueprint.gaya_indikator ?? 'abcd');
    const [judulAsesmen, setJudulAsesmen] = useState(aktif?.blueprint.judul_asesmen ?? '');
    const [tahunPelajaran, setTahunPelajaran] = useState(aktif?.blueprint.tahun_pelajaran ?? '');
    const [alokasiWaktu, setAlokasiWaktu] = useState(aktif?.blueprint.alokasi_waktu ?? '90 Menit');
    const [namaPenyusun, setNamaPenyusun] = useState(aktif?.blueprint.nama_penyusun ?? '');
    const [nipPenyusun, setNipPenyusun] = useState(aktif?.blueprint.nip_penyusun ?? '');
    const [namaPengetahui, setNamaPengetahui] = useState(aktif?.blueprint.nama_pengetahui ?? '');
    const [nipPengetahui, setNipPengetahui] = useState(aktif?.blueprint.nip_pengetahui ?? '');
    const [jabatanPengetahui, setJabatanPengetahui] = useState(aktif?.blueprint.jabatan_pengetahui ?? 'Kepala Sekolah');
    const [arahanCp, setArahanCp] = useState(aktif?.blueprint.arahan_cp ?? '');
    const [sertakanKunci, setSertakanKunci] = useState(Boolean(aktif?.blueprint.sertakan_kunci ?? false));

    // State editor tabel
    const [rows, setRows] = useState<KisiRow[]>(aktif?.rows ?? []);
    const [tercentang, setTercentang] = useState<number[]>([]);
    const [filterTab, setFilterTab] = useState<'semua' | 'tinjau' | 'manual' | 'hots'>('semua');
    const [cariTeks, setCariTeks] = useState('');
    const [tabPratinjau, setTabPratinjau] = useState<'editor' | 'pratinjau'>('editor');

    // State proses AI & simpan
    const [sedangUsulCp, setSedangUsulCp] = useState(false);
    const [sedangGenerate, setSedangGenerate] = useState(false);
    const [sedangSimpan, setSedangSimpan] = useState(false);
    const [pesanGalat, setPesanGalat] = useState<string | null>(null);
    const [pesanSukses, setPesanSukses] = useState<string | null>(null);

    const sinkronkanState = (sumber: DataAktif | null) => {
        setDataAktif(sumber);
        setKurikulum(sumber?.blueprint.kurikulum ?? 'merdeka');
        setGayaIndikator(sumber?.blueprint.gaya_indikator ?? 'abcd');
        setJudulAsesmen(sumber?.blueprint.judul_asesmen ?? '');
        setTahunPelajaran(sumber?.blueprint.tahun_pelajaran ?? '');
        setAlokasiWaktu(sumber?.blueprint.alokasi_waktu ?? '90 Menit');
        setNamaPenyusun(sumber?.blueprint.nama_penyusun ?? '');
        setNipPenyusun(sumber?.blueprint.nip_penyusun ?? '');
        setNamaPengetahui(sumber?.blueprint.nama_pengetahui ?? '');
        setNipPengetahui(sumber?.blueprint.nip_pengetahui ?? '');
        setJabatanPengetahui(sumber?.blueprint.jabatan_pengetahui ?? 'Kepala Sekolah');
        setArahanCp(sumber?.blueprint.arahan_cp ?? '');
        setSertakanKunci(Boolean(sumber?.blueprint.sertakan_kunci ?? false));
        setRows(sumber?.rows ?? []);
        setTercentang([]);
    };

    useEffect(() => {
        setKuota(kuota_ai);
        sinkronkanState(aktif);
    }, [aktif, kuota_ai]);

    const paketId = dataAktif?.paket.id ?? null;

    const rowsTersaring = useMemo(() => {
        const q = cariTeks.trim().toLowerCase();

        return rows.filter((r) => {
            if (filterTab === 'tinjau' && r.verified) return false;
            if (filterTab === 'manual' && !r.edited_manually) return false;
            if (filterTab === 'hots' && r.level_kognitif !== 'L3') return false;

            if (q !== '') {
                const cocok =
                    r.cp_kd.toLowerCase().includes(q) ||
                    r.materi_pokok.toLowerCase().includes(q) ||
                    r.indikator_soal.toLowerCase().includes(q) ||
                    r.kode_soal.toLowerCase().includes(q) ||
                    String(r.nomor) === q;
                if (!cocok) return false;
            }

            return true;
        });
    }, [rows, filterTab, cariTeks]);

    const hitungRekap = useMemo(() => {
        const hasil = {
            L1: { jumlah: 0, bobot: 0 },
            L2: { jumlah: 0, bobot: 0 },
            L3: { jumlah: 0, bobot: 0 },
            terverifikasi: 0,
            manual: 0,
        };

        for (const r of rows) {
            hasil[r.level_kognitif].jumlah += 1;
            hasil[r.level_kognitif].bobot += r.bobot;
            if (r.verified) hasil.terverifikasi += 1;
            if (r.edited_manually) hasil.manual += 1;
        }

        return hasil;
    }, [rows]);

    const ubahPaket = (baruId: string) => {
        setPesanGalat(null);
        setPesanSukses(null);
        router.get('/guru/unduh-kisi-kisi', { paket: baruId }, { preserveScroll: true });
    };

    const ubahRow = (questionId: number, bagian: Partial<KisiRow>) => {
        setRows((lama) =>
            lama.map((r) =>
                r.question_id === questionId
                    ? { ...r, ...bagian, edited_manually: true }
                    : r,
            ),
        );
    };

    const toggleCentang = (questionId: number) => {
        setTercentang((lama) =>
            lama.includes(questionId)
                ? lama.filter((id) => id !== questionId)
                : [...lama, questionId],
        );
    };

    const usulkanCpViaAi = async () => {
        if (!paketId) return;
        setSedangUsulCp(true);
        setPesanGalat(null);
        setPesanSukses(null);

        try {
            const jawab = await selesaikanResponsAi<{
                arahan_cp?: string;
                kuota?: KuotaAi;
                pesan?: string;
            }>(
                await fetch(`/guru/unduh-kisi-kisi/${paketId}/usulkan-cp`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ kurikulum }),
                }),
                { batasTungguMs: 180_000 },
            );

            if (jawab.status === 419) {
                window.location.reload();
                return;
            }

            if (jawab.data.kuota) setKuota(jawab.data.kuota);

            if (!jawab.ok) {
                setPesanGalat(jawab.data.pesan ?? 'Gagal meminta usulan CP dari AI.');
                return;
            }

            if (jawab.data.arahan_cp) {
                setArahanCp(jawab.data.arahan_cp);
                setPesanSukses('Usulan CP/TP dari AI sudah diisikan ke kolom arahan. Silakan tinjau atau sunting sebelum generate.');
            }
        } catch {
            setPesanGalat('Tidak dapat menghubungi layanan AI. Silakan coba lagi.');
        } finally {
            setSedangUsulCp(false);
        }
    };

    const jalankanGenerate = async (
        mode: 'semua' | 'semua_jaga_manual' | 'baru_saja' | 'butir_terpilih',
    ) => {
        if (!paketId) return;
        setSedangGenerate(true);
        setPesanGalat(null);
        setPesanSukses(null);

        try {
            const jawab = await selesaikanResponsAi<{
                data?: DataAktif;
                kuota?: KuotaAi;
                pesan?: string;
                errors?: Record<string, string[]>;
            }>(
                await fetch(`/guru/unduh-kisi-kisi/${paketId}/generate`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({
                        mode,
                        question_ids: mode === 'butir_terpilih' ? tercentang : [],
                        kurikulum,
                        gaya_indikator: gayaIndikator,
                        judul_asesmen: judulAsesmen,
                        tahun_pelajaran: tahunPelajaran,
                        alokasi_waktu: alokasiWaktu,
                        nama_penyusun: namaPenyusun,
                        nip_penyusun: nipPenyusun,
                        nama_pengetahui: namaPengetahui,
                        nip_pengetahui: nipPengetahui,
                        jabatan_pengetahui: jabatanPengetahui,
                        arahan_cp: arahanCp,
                        sertakan_kunci: sertakanKunci,
                    }),
                }),
                { batasTungguMs: 360_000 },
            );

            if (jawab.status === 419) {
                window.location.reload();
                return;
            }

            if (jawab.data.kuota) setKuota(jawab.data.kuota);

            if (!jawab.ok) {
                const pertama = jawab.data.errors
                    ? Object.values(jawab.data.errors)[0]?.[0]
                    : undefined;
                setPesanGalat(pertama ?? jawab.data.pesan ?? 'Gagal menyusun kisi-kisi AI.');
                return;
            }

            if (jawab.data.data) {
                sinkronkanState(jawab.data.data);
                setPesanSukses('Kisi-kisi berhasil disusun oleh AI. Periksa atau sunting seperlunya sebelum mengunduh PDF/Excel.');
            }
        } catch {
            setPesanGalat('Koneksi terputus saat menunggu AI menyusun kisi-kisi.');
        } finally {
            setSedangGenerate(false);
        }
    };

    const simpanPerubahan = () => {
        if (!paketId) return;
        setSedangSimpan(true);
        setPesanGalat(null);
        setPesanSukses(null);

        router.put(
            `/guru/unduh-kisi-kisi/${paketId}`,
            {
                kurikulum,
                gaya_indikator: gayaIndikator,
                judul_asesmen: judulAsesmen,
                tahun_pelajaran: tahunPelajaran,
                alokasi_waktu: alokasiWaktu,
                nama_penyusun: namaPenyusun,
                nip_penyusun: nipPenyusun,
                nama_pengetahui: namaPengetahui,
                nip_pengetahui: nipPengetahui,
                jabatan_pengetahui: jabatanPengetahui,
                arahan_cp: arahanCp,
                sertakan_kunci: sertakanKunci,
                items: rows.map((r) => ({
                    question_id: r.question_id,
                    cp_kd: r.cp_kd,
                    materi_pokok: r.materi_pokok,
                    indikator_soal: r.indikator_soal,
                    level_kognitif: r.level_kognitif,
                    dimensi_kognitif: r.dimensi_kognitif,
                    kunci_singkat: r.kunci_singkat,
                    verified: r.verified,
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => setPesanSukses('Perubahan kisi-kisi dan metadata dokumen tersimpan.'),
                onFinish: () => setSedangSimpan(false),
            },
        );
    };

    const tandaiSemuaTerverifikasi = () => {
        setRows((lama) => lama.map((r) => ({ ...r, verified: true })));
    };

    return (
        <GuruLayout
            judul="Unduh Kisi-kisi"
            breadcrumb="Bank Soal / Unduh Kisi-kisi"
            aksi={
                <div className="flex flex-wrap items-center gap-2">
                    {kuota && (
                        <Chip nada={kuota.sisa > 0 ? 'info' : 'bad'}>
                            Kuota AI: {kuota.sisa}/{kuota.batas} sisa
                        </Chip>
                    )}
                    {paketId && (
                        <>
                            <TombolTautan href={`/guru/paket/${paketId}/naskah`}>
                                Unduh Naskah PDF
                            </TombolTautan>
                            <TombolTautan href={`/guru/unduh-kisi-kisi/${paketId}/excel`}>
                                Unduh Excel (.xlsx)
                            </TombolTautan>
                            <TombolTautan href={`/guru/unduh-kisi-kisi/${paketId}/pdf`} nada="pri">
                                Unduh PDF Kisi-kisi
                            </TombolTautan>
                        </>
                    )}
                </div>
            }
        >
            <Head title="Unduh Kisi-kisi" />

            <div className="grid gap-5">
                {!ai_siap && (
                    <Peringatan>
                        <strong>Penyedia AI belum aktif.</strong> Admin sekolah belum mengaktifkan konfigurasi AI di pengaturan sekolah. Anda tetap dapat mengisi atau mengunduh kisi-kisi secara manual, namun tombol generate otomatis dinonaktifkan.
                    </Peringatan>
                )}

                {pesanGalat && (
                    <div className="rounded-wf border border-bad/30 bg-bad-bg px-3 py-2.5 text-xs leading-relaxed text-bad">
                        {pesanGalat}
                    </div>
                )}
                {pesanSukses && (
                    <div className="rounded-wf border border-ok/30 bg-ok-bg px-3 py-2.5 text-xs leading-relaxed text-ok">
                        {pesanSukses}
                    </div>
                )}

                {paket_opsi.length === 0 || !dataAktif ? (
                    <section className="rounded-wf border border-line bg-surface p-6 text-center">
                        <p className="text-sm font-medium text-ink">Belum ada Paket Soal pada mata pelajaran yang Anda ampu.</p>
                        <p className="mt-1 text-xs text-ink-3">Buat paket soal terlebih dahulu di menu Paket Soal untuk menyusun dan mengunduh kisi-kisi.</p>
                        <div className="mt-4">
                            <Link
                                href="/guru/paket"
                                className="inline-flex items-center justify-center rounded-wf border border-accent bg-accent px-3 py-1.5 text-xs font-medium text-on-accent hover:bg-accent/90"
                            >
                                Buka Paket Soal
                            </Link>
                        </div>
                    </section>
                ) : (
                    <>
                        {/* Langkah 1: Pilih Paket & Konteks Kurikulum */}
                        <section className="overflow-hidden rounded-wf border border-line bg-surface">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface-2/60 px-4 py-2.5">
                                <div className="flex items-center gap-2">
                                    <span className="grid h-5 w-5 place-items-center rounded bg-accent font-mono text-[11px] font-bold text-white">1</span>
                                    <h2 className="text-xs font-semibold text-ink">Pilih Paket Soal &amp; Konteks Kurikulum</h2>
                                </div>
                                <Chip nada={dataAktif.sync.sinkron ? 'ok' : dataAktif.sync.tersedia ? 'warn' : 'mute'}>
                                    {dataAktif.sync.sinkron
                                        ? `Sinkron (${dataAktif.sync.total_butir}/${dataAktif.sync.total_butir} butir)`
                                        : dataAktif.sync.tersedia
                                            ? `Paket berubah (+${dataAktif.sync.butir_baru} butir perlu sinkron)`
                                            : 'Belum digenerate AI'}
                                </Chip>
                            </div>

                            <div className="grid gap-4 p-4">
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-12">
                                    <div className="md:col-span-6">
                                        <Field label="Paket Soal Sumber" petunjuk="Butir diurutkan sesuai urutan pada paket soal.">
                                            <select
                                                className={kelasInput}
                                                value={String(dataAktif.paket.id)}
                                                onChange={(e) => ubahPaket(e.target.value)}
                                            >
                                                {paket_opsi.map((p) => (
                                                    <option key={p.id} value={p.id}>
                                                        {(p.kode ? `${p.kode} · ` : '') + p.nama} ({p.butir} butir · {p.status_label})
                                                    </option>
                                                ))}
                                            </select>
                                        </Field>
                                    </div>

                                    <div className="md:col-span-3">
                                        <Field label="Kerangka Kurikulum">
                                            <select
                                                className={kelasInput}
                                                value={kurikulum}
                                                onChange={(e) => setKurikulum(e.target.value)}
                                            >
                                                {kurikulum_opsi.map((k) => (
                                                    <option key={k.nilai} value={k.nilai}>{k.label}</option>
                                                ))}
                                            </select>
                                        </Field>
                                    </div>

                                    <div className="md:col-span-3">
                                        <Field label="Gaya Kalimat Indikator">
                                            <select
                                                className={kelasInput}
                                                value={gayaIndikator}
                                                onChange={(e) => setGayaIndikator(e.target.value)}
                                            >
                                                {gaya_opsi.map((g) => (
                                                    <option key={g.nilai} value={g.nilai}>{g.label}</option>
                                                ))}
                                            </select>
                                        </Field>
                                    </div>

                                    <div className="md:col-span-4">
                                        <Field label="Judul Asesmen di Kop">
                                            <input
                                                className={kelasInput}
                                                value={judulAsesmen}
                                                onChange={(e) => setJudulAsesmen(e.target.value)}
                                                placeholder="Contoh: SUMATIF AKHIR SEMESTER GENAP"
                                            />
                                        </Field>
                                    </div>

                                    <div className="md:col-span-2">
                                        <Field label="Tahun Pelajaran">
                                            <input
                                                className={kelasInput}
                                                value={tahunPelajaran}
                                                onChange={(e) => setTahunPelajaran(e.target.value)}
                                            />
                                        </Field>
                                    </div>

                                    <div className="md:col-span-2">
                                        <Field label="Alokasi Waktu">
                                            <input
                                                className={kelasInput}
                                                value={alokasiWaktu}
                                                onChange={(e) => setAlokasiWaktu(e.target.value)}
                                            />
                                        </Field>
                                    </div>

                                    <div className="md:col-span-4">
                                        <Field label="Penyusun & NIP (TTD Kanan)">
                                            <div className="grid grid-cols-2 gap-2">
                                                <input
                                                    className={kelasInput}
                                                    value={namaPenyusun}
                                                    onChange={(e) => setNamaPenyusun(e.target.value)}
                                                    placeholder="Nama Guru"
                                                />
                                                <input
                                                    className={kelasInput}
                                                    value={nipPenyusun}
                                                    onChange={(e) => setNipPenyusun(e.target.value)}
                                                    placeholder="NIP (opsional)"
                                                />
                                            </div>
                                        </Field>
                                    </div>

                                    <div className="md:col-span-4">
                                        <Field label="Jabatan Mengetahui (TTD Kiri)">
                                            <input
                                                className={kelasInput}
                                                value={jabatanPengetahui}
                                                onChange={(e) => setJabatanPengetahui(e.target.value)}
                                                placeholder="Kepala Sekolah"
                                            />
                                        </Field>
                                    </div>

                                    <div className="md:col-span-4">
                                        <Field label="Nama Mengetahui">
                                            <input
                                                className={kelasInput}
                                                value={namaPengetahui}
                                                onChange={(e) => setNamaPengetahui(e.target.value)}
                                                placeholder="Nama Kepala Sekolah / Waka"
                                            />
                                        </Field>
                                    </div>

                                    <div className="md:col-span-4">
                                        <Field label="NIP Mengetahui">
                                            <input
                                                className={kelasInput}
                                                value={nipPengetahui}
                                                onChange={(e) => setNipPengetahui(e.target.value)}
                                                placeholder="NIP (opsional)"
                                            />
                                        </Field>
                                    </div>
                                </div>

                                <div className="grid gap-1.5">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <label className="text-xs font-semibold text-ink-2">
                                            Arahan CP / TP / Fokus Materi (Opsional — boleh dikosongkan untuk auto-detect AI)
                                        </label>
                                        {boleh_kelola && (
                                            <Tombol
                                                onClick={usulkanCpViaAi}
                                                disabled={!ai_siap || sedangUsulCp || sedangGenerate || dataAktif.paket.jumlah_butir === 0}
                                            >
                                                {sedangUsulCp ? 'Mendeteksi CP dari Soal...' : 'Usulkan CP via AI'}
                                            </Tombol>
                                        )}
                                    </div>
                                    <textarea
                                        className={kelasInput}
                                        rows={2}
                                        value={arahanCp}
                                        onChange={(e) => setArahanCp(e.target.value)}
                                        placeholder="Kosongkan agar AI mendeteksi otomatis CP/materi dari isi soal paket, atau klik 'Usulkan CP via AI' untuk melihat ringkasannya terlebih dahulu."
                                    />
                                    <label className="mt-1 inline-flex cursor-pointer items-center gap-2 text-xs text-ink-2">
                                        <input
                                            type="checkbox"
                                            checked={sertakanKunci}
                                            onChange={(e) => setSertakanKunci(e.target.checked)}
                                        />
                                        Sertakan kolom Kunci Singkat pada tabel PDF &amp; Excel
                                    </label>
                                </div>

                                <div className="grid grid-cols-2 gap-3 rounded-wf border border-line bg-surface-2/40 p-3 text-xs sm:grid-cols-4">
                                    <div>
                                        <span className="block font-mono text-[10px] uppercase text-ink-3">Mapel &amp; Tingkat</span>
                                        <strong className="text-ink">{dataAktif.paket.mapel} · {dataAktif.paket.tingkat}</strong>
                                    </div>
                                    <div>
                                        <span className="block font-mono text-[10px] uppercase text-ink-3">Jumlah &amp; Bobot</span>
                                        <strong className="text-ink">{dataAktif.paket.jumlah_butir} Butir (Bobot {dataAktif.paket.total_bobot})</strong>
                                    </div>
                                    <div>
                                        <span className="block font-mono text-[10px] uppercase text-ink-3">Komposisi Soal</span>
                                        <strong className="text-ink">
                                            {Object.entries(dataAktif.rekap_jenis)
                                                .map(([j, n]) => `${n} ${j}`)
                                                .join(' · ') || '-'}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="block font-mono text-[10px] uppercase text-ink-3">Terakhir Digenerate</span>
                                        <strong className="text-ink">
                                            {dataAktif.blueprint.generated_at
                                                ? `${dataAktif.blueprint.generated_at}${dataAktif.blueprint.model_ai ? ` (${dataAktif.blueprint.model_ai})` : ''}`
                                                : 'Belum pernah'}
                                        </strong>
                                    </div>
                                </div>
                            </div>
                        </section>

                        {/* Langkah 2: Aksi Generate AI */}
                        {boleh_kelola && (
                            <section className="flex flex-wrap items-center justify-between gap-3 rounded-wf border border-line bg-surface p-4">
                                <div>
                                    <div className="flex items-center gap-2">
                                        <span className="grid h-5 w-5 place-items-center rounded bg-accent font-mono text-[11px] font-bold text-white">2</span>
                                        <h2 className="text-xs font-semibold text-ink">Generate &amp; Sinkronisasi Kisi-kisi AI</h2>
                                    </div>
                                    <p className="mt-1 text-xs text-ink-2">
                                        Butir soal diproses otomatis di antrean latar per batch 15 soal. Suntingan manual Anda tetap aman bila memakai opsi sinkronisasi/jaga manual.
                                    </p>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    {dataAktif.sync.tersedia && dataAktif.sync.butir_baru > 0 && (
                                        <Tombol
                                            nada="pri"
                                            disabled={!ai_siap || sedangGenerate}
                                            onClick={() => jalankanGenerate('baru_saja')}
                                        >
                                            {sedangGenerate
                                                ? 'Menyusun dengan AI...'
                                                : `Sinkronkan ${dataAktif.sync.butir_baru} Butir Baru/Berubah`}
                                        </Tombol>
                                    )}
                                    {dataAktif.sync.tersedia && (
                                        <Tombol
                                            disabled={!ai_siap || sedangGenerate || dataAktif.paket.jumlah_butir === 0}
                                            onClick={() => jalankanGenerate('semua_jaga_manual')}
                                        >
                                            Regenerasi (Jaga Editan Manual)
                                        </Tombol>
                                    )}
                                    <Tombol
                                        nada={dataAktif.sync.tersedia ? 'sek' : 'pri'}
                                        disabled={!ai_siap || sedangGenerate || dataAktif.paket.jumlah_butir === 0}
                                        onClick={() => jalankanGenerate('semua')}
                                    >
                                        {sedangGenerate
                                            ? 'Sedang Memproses AI...'
                                            : dataAktif.sync.tersedia
                                                ? 'Generate Ulang Semua'
                                                : `Generate Kisi-kisi AI (${dataAktif.paket.jumlah_butir} Butir)`}
                                    </Tombol>
                                </div>
                            </section>
                        )}

                        {/* Langkah 3 & 4: Editor Verifikasi + Pratinjau */}
                        <section className="overflow-hidden rounded-wf border border-line bg-surface">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface-2/60 px-4 py-2.5">
                                <div className="flex items-center gap-2">
                                    <span className="grid h-5 w-5 place-items-center rounded bg-accent font-mono text-[11px] font-bold text-white">3</span>
                                    <div className="flex gap-1.5">
                                        <Tombol
                                            nada={tabPratinjau === 'editor' ? 'pri' : 'sek'}
                                            onClick={() => setTabPratinjau('editor')}
                                        >
                                            Editor Verifikasi ({rows.length})
                                        </Tombol>
                                        <Tombol
                                            nada={tabPratinjau === 'pratinjau' ? 'pri' : 'sek'}
                                            onClick={() => setTabPratinjau('pratinjau')}
                                        >
                                            Pratinjau Dokumen PDF
                                        </Tombol>
                                    </div>
                                </div>

                                {boleh_kelola && (
                                    <div className="flex flex-wrap items-center gap-2">
                                        {tercentang.length > 0 && (
                                            <Tombol
                                                disabled={!ai_siap || sedangGenerate}
                                                onClick={() => jalankanGenerate('butir_terpilih')}
                                            >
                                                Regenerasi Tercentang ({tercentang.length})
                                            </Tombol>
                                        )}
                                        <Tombol onClick={tandaiSemuaTerverifikasi}>
                                            Tandai Semua Terverifikasi
                                        </Tombol>
                                        <Tombol nada="pri" disabled={sedangSimpan} onClick={simpanPerubahan}>
                                            {sedangSimpan ? 'Menyimpan...' : 'Simpan Perubahan'}
                                        </Tombol>
                                    </div>
                                )}
                            </div>

                            <div className="grid gap-4 p-4">
                                {/* Strip Sebaran Level Kognitif */}
                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    <div className="rounded-wf border border-line bg-surface-2/40 px-3 py-2">
                                        <span className="font-mono text-[10px] uppercase text-ink-3">L1 · Pemahaman (C1-C2)</span>
                                        <p className="mt-0.5 text-sm font-bold text-ink">
                                            {hitungRekap.L1.jumlah} Butir ({rows.length > 0 ? Math.round((hitungRekap.L1.jumlah * 100) / rows.length) : 0}%)
                                        </p>
                                        <span className="text-[11px] text-ink-3">Bobot {hitungRekap.L1.bobot.toFixed(1)}</span>
                                    </div>
                                    <div className="rounded-wf border border-line bg-surface-2/40 px-3 py-2">
                                        <span className="font-mono text-[10px] uppercase text-ink-3">L2 · Aplikasi (C3)</span>
                                        <p className="mt-0.5 text-sm font-bold text-ink">
                                            {hitungRekap.L2.jumlah} Butir ({rows.length > 0 ? Math.round((hitungRekap.L2.jumlah * 100) / rows.length) : 0}%)
                                        </p>
                                        <span className="text-[11px] text-ink-3">Bobot {hitungRekap.L2.bobot.toFixed(1)}</span>
                                    </div>
                                    <div className="rounded-wf border border-line bg-surface-2/40 px-3 py-2">
                                        <span className="font-mono text-[10px] uppercase text-ink-3">L3 · Penalaran / HOTS (C4-C6)</span>
                                        <p className="mt-0.5 text-sm font-bold text-ink">
                                            {hitungRekap.L3.jumlah} Butir ({rows.length > 0 ? Math.round((hitungRekap.L3.jumlah * 100) / rows.length) : 0}%)
                                        </p>
                                        <span className="text-[11px] text-ink-3">Bobot {hitungRekap.L3.bobot.toFixed(1)}</span>
                                    </div>
                                    <div className="rounded-wf border border-line bg-surface-2/40 px-3 py-2">
                                        <span className="font-mono text-[10px] uppercase text-ink-3">Status Verifikasi Guru</span>
                                        <p className="mt-0.5 text-sm font-bold text-ink">
                                            {hitungRekap.terverifikasi} / {rows.length} Terverifikasi
                                        </p>
                                        <span className="text-[11px] text-ink-3">{hitungRekap.manual} disunting manual</span>
                                    </div>
                                </div>

                                {tabPratinjau === 'editor' ? (
                                    <>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap gap-1.5">
                                                <Tombol nada={filterTab === 'semua' ? 'pri' : 'sek'} onClick={() => setFilterTab('semua')}>
                                                    Semua ({rows.length})
                                                </Tombol>
                                                <Tombol nada={filterTab === 'tinjau' ? 'pri' : 'sek'} onClick={() => setFilterTab('tinjau')}>
                                                    Perlu Tinjau ({rows.filter((r) => !r.verified).length})
                                                </Tombol>
                                                <Tombol nada={filterTab === 'manual' ? 'pri' : 'sek'} onClick={() => setFilterTab('manual')}>
                                                    Disunting Manual ({hitungRekap.manual})
                                                </Tombol>
                                                <Tombol nada={filterTab === 'hots' ? 'pri' : 'sek'} onClick={() => setFilterTab('hots')}>
                                                    HOTS / L3 ({hitungRekap.L3.jumlah})
                                                </Tombol>
                                            </div>
                                            <input
                                                className={`${kelasInput} max-w-xs`}
                                                value={cariTeks}
                                                onChange={(e) => setCariTeks(e.target.value)}
                                                placeholder="Cari materi, indikator, atau no soal..."
                                            />
                                        </div>

                                        <div className="overflow-x-auto rounded-wf border border-line">
                                            <table className="min-w-[960px] w-full border-collapse text-xs">
                                                <thead>
                                                    <tr className="border-b border-line bg-surface-2/60 text-left font-mono text-[11px] uppercase text-ink-2">
                                                        <th className="w-8 p-2.5">
                                                            <input
                                                                type="checkbox"
                                                                checked={rows.length > 0 && tercentang.length === rows.length}
                                                                onChange={(e) =>
                                                                    setTercentang(
                                                                        e.target.checked
                                                                            ? rows.map((r) => r.question_id)
                                                                            : [],
                                                                    )
                                                                }
                                                            />
                                                        </th>
                                                        <th className="w-16 p-2.5">No.</th>
                                                        <th className="w-52 p-2.5">CP / KD</th>
                                                        <th className="w-40 p-2.5">Materi Pokok</th>
                                                        <th className="p-2.5">Indikator Soal</th>
                                                        <th className="w-32 p-2.5">Level</th>
                                                        <th className="w-28 p-2.5">Bentuk &amp; Bobot</th>
                                                        <th className="w-28 p-2.5">Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-line">
                                                    {rowsTersaring.map((r) => (
                                                        <tr key={r.question_id} className="align-top hover:bg-surface-2/25">
                                                            <td className="p-2.5">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={tercentang.includes(r.question_id)}
                                                                    onChange={() => toggleCentang(r.question_id)}
                                                                />
                                                            </td>
                                                            <td className="p-2.5 font-mono">
                                                                <strong className="text-ink">{r.nomor}</strong>
                                                                <div className="text-[10px] text-ink-3">{r.kode_soal}</div>
                                                            </td>
                                                            <td className="p-2">
                                                                <textarea
                                                                    className={kelasInput}
                                                                    rows={2}
                                                                    value={r.cp_kd}
                                                                    disabled={!boleh_kelola}
                                                                    onChange={(e) => ubahRow(r.question_id, { cp_kd: e.target.value })}
                                                                />
                                                            </td>
                                                            <td className="p-2">
                                                                <textarea
                                                                    className={kelasInput}
                                                                    rows={2}
                                                                    value={r.materi_pokok}
                                                                    disabled={!boleh_kelola}
                                                                    onChange={(e) => ubahRow(r.question_id, { materi_pokok: e.target.value })}
                                                                />
                                                            </td>
                                                            <td className="p-2">
                                                                <textarea
                                                                    className={kelasInput}
                                                                    rows={2}
                                                                    value={r.indikator_soal}
                                                                    disabled={!boleh_kelola}
                                                                    onChange={(e) => ubahRow(r.question_id, { indikator_soal: e.target.value })}
                                                                />
                                                                {r.cuplikan && (
                                                                    <p className="mt-1 border-l-2 border-line pl-2 text-[11px] text-ink-3">
                                                                        {r.cuplikan}
                                                                    </p>
                                                                )}
                                                            </td>
                                                            <td className="p-2">
                                                                <div className="grid gap-1.5">
                                                                    <select
                                                                        className={kelasInput}
                                                                        value={r.level_kognitif}
                                                                        disabled={!boleh_kelola}
                                                                        onChange={(e) =>
                                                                            ubahRow(r.question_id, {
                                                                                level_kognitif: e.target.value as 'L1' | 'L2' | 'L3',
                                                                            })
                                                                        }
                                                                    >
                                                                        <option value="L1">L1 (C1-C2)</option>
                                                                        <option value="L2">L2 (C3)</option>
                                                                        <option value="L3">L3 (C4-C6)</option>
                                                                    </select>
                                                                    <select
                                                                        className={kelasInput}
                                                                        value={r.dimensi_kognitif}
                                                                        disabled={!boleh_kelola}
                                                                        onChange={(e) =>
                                                                            ubahRow(r.question_id, { dimensi_kognitif: e.target.value })
                                                                        }
                                                                    >
                                                                        {['C1', 'C2', 'C3', 'C4', 'C5', 'C6'].map((c) => (
                                                                            <option key={c} value={c}>{c}</option>
                                                                        ))}
                                                                    </select>
                                                                </div>
                                                            </td>
                                                            <td className="p-2.5 text-ink-2">
                                                                <div className="font-medium text-ink">{r.jenis}</div>
                                                                <div className="font-mono text-[11px]">Bobot: {r.bobot}</div>
                                                            </td>
                                                            <td className="p-2.5">
                                                                <div className="grid gap-1.5">
                                                                    <Chip nada={r.verified ? 'ok' : r.belum_digenerate ? 'mute' : 'info'}>
                                                                        {r.verified
                                                                            ? 'Terverifikasi'
                                                                            : r.belum_digenerate
                                                                                ? 'Kosong'
                                                                                : r.edited_manually
                                                                                    ? 'Disunting'
                                                                                    : 'Draf AI'}
                                                                    </Chip>
                                                                    {boleh_kelola && (
                                                                        <label className="inline-flex cursor-pointer items-center gap-1 text-[11px] text-ink-2">
                                                                            <input
                                                                                type="checkbox"
                                                                                checked={r.verified}
                                                                                onChange={(e) =>
                                                                                    ubahRow(r.question_id, { verified: e.target.checked })
                                                                                }
                                                                            />
                                                                            Verifikasi
                                                                        </label>
                                                                    )}
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    ))}
                                                    {rowsTersaring.length === 0 && (
                                                        <tr>
                                                            <td colSpan={8} className="p-6 text-center text-ink-3">
                                                                Tidak ada baris kisi-kisi yang sesuai filter.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                ) : (
                                    <div className="overflow-x-auto rounded-wf border border-line bg-surface-2/60 p-4">
                                        <div className="mx-auto max-w-5xl rounded border border-line bg-surface p-6 text-xs text-ink shadow-sm">
                                            <div className="border-b-2 border-ink pb-2 text-center">
                                                <p className="text-sm font-bold uppercase">{dataAktif.kop.nama ?? 'Sekolah'}</p>
                                                {dataAktif.kop.alamat && <p className="text-[11px] text-ink-2">{dataAktif.kop.alamat}</p>}
                                            </div>

                                            <div className="my-3 text-center">
                                                <h3 className="text-xs font-bold uppercase">
                                                    KISI-KISI PENULISAN SOAL {judulAsesmen || dataAktif.paket.nama}
                                                </h3>
                                                <p className="text-[11px] text-ink-3">
                                                    Tahun Pelajaran {tahunPelajaran} · Mapel {dataAktif.paket.mapel} · Kelas {dataAktif.paket.tingkat} · {alokasiWaktu}
                                                </p>
                                            </div>

                                            <table className="w-full border-collapse border border-ink-2 text-[11px]">
                                                <thead>
                                                    <tr className="bg-surface-2">
                                                        <th className="border border-ink-2 p-1.5">No</th>
                                                        <th className="border border-ink-2 p-1.5">CP / KD</th>
                                                        <th className="border border-ink-2 p-1.5">Materi Pokok</th>
                                                        <th className="border border-ink-2 p-1.5">Indikator Soal</th>
                                                        <th className="border border-ink-2 p-1.5">Level</th>
                                                        <th className="border border-ink-2 p-1.5">Bentuk</th>
                                                        <th className="border border-ink-2 p-1.5">No. Soal</th>
                                                        <th className="border border-ink-2 p-1.5">Bobot</th>
                                                        {sertakanKunci && <th className="border border-ink-2 p-1.5">Kunci</th>}
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {rows.map((r, idx) => (
                                                        <tr key={r.question_id}>
                                                            <td className="border border-ink-2 p-1.5 text-center">{idx + 1}</td>
                                                            <td className="border border-ink-2 p-1.5">{r.cp_kd || '-'}</td>
                                                            <td className="border border-ink-2 p-1.5">{r.materi_pokok || '-'}</td>
                                                            <td className="border border-ink-2 p-1.5">{r.indikator_soal || '-'}</td>
                                                            <td className="border border-ink-2 p-1.5 text-center">{r.level_kognitif} ({r.dimensi_kognitif})</td>
                                                            <td className="border border-ink-2 p-1.5 text-center">{r.jenis}</td>
                                                            <td className="border border-ink-2 p-1.5 text-center">{r.nomor}</td>
                                                            <td className="border border-ink-2 p-1.5 text-center">{r.bobot}</td>
                                                            {sertakanKunci && <td className="border border-ink-2 p-1.5 text-center">{r.kunci_singkat || '-'}</td>}
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>

                                            <div className="mt-6 grid grid-cols-2 gap-8 text-[11px]">
                                                <div>
                                                    <p>Mengetahui,</p>
                                                    <p>{jabatanPengetahui || 'Kepala Sekolah'}</p>
                                                    <div className="h-12" />
                                                    <p className="font-bold underline">{namaPengetahui || '........................'}</p>
                                                    <p>NIP. {nipPengetahui || '........................'}</p>
                                                </div>
                                                <div className="pl-16">
                                                    <p>Guru Mata Pelajaran</p>
                                                    <div className="h-14" />
                                                    <p className="font-bold underline">{namaPenyusun || dataAktif.paket.penulis}</p>
                                                    <p>NIP. {nipPenyusun || '........................'}</p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </section>
                    </>
                )}
            </div>
        </GuruLayout>
    );
}
