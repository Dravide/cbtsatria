import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import { Chip, Kotak, Peringatan, Tombol, kelasInput } from '@/Components/ui';
import { Html } from '@/Components/PratinjauButir';

type KriteriaRubrik = {
    kriteria: string;
    keterangan?: string | null;
    maks?: number;
    maksimal?: number;
    poin?: number;
};

type SoalRingkas = {
    id: number;
    urutan: number;
    judul: string;
    bobot: number;
    total: number;
    sudah: number;
    sisa: number;
};

type JawabanSiswa = {
    id: number;
    siswa_nama: string;
    nis: string | null;
    kelas: string | null;
    nomor_soal: number | null;
    jawaban_teks: string;
    terjawab: boolean;
    koreksi: {
        score: number;
        kriteria: { kriteria: string; poin: number }[];
        feedback: string | null;
    } | null;
};

type Props = {
    ujian: { id: number; judul: string; kode: string | null; mapel: string | null; event: string | null };
    terkunci: boolean;
    kelas: { id: string; label: string }[];
    filter: { soal: number | null; kelas: string; status: 'semua' | 'belum' };
    daftar_soal: SoalRingkas[];
    soal_aktif: {
        id: number;
        judul: string | null;
        teks: string;
        bobot: number;
        rubrik: KriteriaRubrik[];
    } | null;
    jawaban_list: JawabanSiswa[];
};

type DraftBaris = {
    poin: number[];
    feedback: string;
    diubah: boolean;
};

export default function PerSoal({
    ujian,
    terkunci,
    kelas,
    filter,
    daftar_soal,
    soal_aktif,
    jawaban_list,
}: Props) {
    const rubrik = useMemo(() => soal_aktif?.rubrik ?? [], [soal_aktif]);

    const bangunDraftAwal = () => {
        const awal: Record<number, DraftBaris> = {};
        for (const j of jawaban_list) {
            const lama = j.koreksi?.kriteria ?? [];
            awal[j.id] = {
                poin: rubrik.map((k) => {
                    const cocok = lama.find((l) => l.kriteria === k.kriteria);
                    return Number(cocok?.poin ?? k.poin ?? 0);
                }),
                feedback: j.koreksi?.feedback ?? '',
                diubah: false,
            };
        }
        return awal;
    };

    const [draft, setDraft] = useState<Record<number, DraftBaris>>(bangunDraftAwal);
    const [terbukaJawaban, setTerbukaJawaban] = useState<Record<number, boolean>>({});
    const [kirim, setKirim] = useState(false);

    useEffect(() => {
        setDraft(bangunDraftAwal());
    }, [soal_aktif?.id, jawaban_list]);

    const pindahFilter = (patch: Partial<typeof filter>) => {
        const gabung = { ...filter, ...patch };
        router.get(
            `/guru/koreksi/${ujian.id}/per-soal`,
            {
                ...(gabung.soal ? { soal: gabung.soal } : {}),
                ...(gabung.kelas ? { kelas: gabung.kelas } : {}),
                ...(gabung.status === 'belum' ? { status: 'belum' } : {}),
            },
            { preserveScroll: false },
        );
    };

    const ubahPoin = (jawabanId: number, idxKriteria: number, nilai: number) => {
        setDraft((prev) => {
            const baris = prev[jawabanId];
            if (!baris) return prev;
            const baru = [...baris.poin];
            baru[idxKriteria] = Number.isFinite(nilai) ? Math.max(0, nilai) : 0;
            return {
                ...prev,
                [jawabanId]: { ...baris, poin: baru, diubah: true },
            };
        });
    };

    const ubahFeedback = (jawabanId: number, teks: string) => {
        setDraft((prev) => {
            const baris = prev[jawabanId];
            if (!baris) return prev;
            return {
                ...prev,
                [jawabanId]: { ...baris, feedback: teks, diubah: true },
            };
        });
    };

    const jumlahDiubah = useMemo(
        () => Object.values(draft).filter((d) => d.diubah).length,
        [draft],
    );

    const simpanBatch = (ids: number[]) => {
        if (kirim || terkunci || ids.length === 0 || rubrik.length === 0) return;

        const koreksi = ids
            .map((id) => {
                const baris = draft[id];
                if (!baris) return null;
                return {
                    jawaban_id: id,
                    kriteria: rubrik.map((k, i) => ({
                        kriteria: k.kriteria,
                        poin: baris.poin[i] ?? 0,
                    })),
                    feedback: baris.feedback.trim() || null,
                };
            })
            .filter((x): x is NonNullable<typeof x> => x !== null);

        if (koreksi.length === 0) return;

        setKirim(true);
        router.post(
            `/guru/koreksi/${ujian.id}/per-soal/simpan`,
            { koreksi },
            {
                preserveScroll: true,
                onFinish: () => setKirim(false),
            },
        );
    };

    const simpanSemuaDiubah = () => {
        const ids = Object.entries(draft)
            .filter(([, d]) => d.diubah)
            .map(([id]) => Number(id));
        simpanBatch(ids);
    };

    return (
        <GuruLayout
            judul="Koreksi per nomor soal"
            breadcrumb={`Koreksi · ${ujian.mapel ?? ujian.judul} · Horizontal`}
            aksi={
                <div className="flex flex-wrap items-center gap-2">
                    <Link
                        href={`/guru/koreksi/${ujian.id}`}
                        className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                    >
                        Kembali ke antrean
                    </Link>
                    {!terkunci && soal_aktif && (
                        <Tombol
                            nada="pri"
                            onClick={simpanSemuaDiubah}
                            disabled={kirim || jumlahDiubah === 0}
                        >
                            {kirim
                                ? 'Menyimpan…'
                                : `Simpan semua perubahan (${jumlahDiubah})`}
                        </Tombol>
                    )}
                </div>
            }
        >
            <Head title={`Koreksi per soal · ${ujian.judul}`} />

            {terkunci && (
                <div className="mb-3">
                    <Peringatan>
                        Koreksi ujian ini <strong>terkunci</strong> karena hasilnya sudah
                        dipublikasikan. Nilai yang sudah tersimpan tidak dapat diubah.
                    </Peringatan>
                </div>
            )}

            {/* Filter butir soal, kelas, dan status */}
            <div className="mb-3 flex flex-wrap items-center gap-2 rounded-wf border border-line bg-surface p-2.5">
                <div className="flex flex-wrap gap-1.5">
                    {daftar_soal.map((s) => (
                        <button
                            key={s.id}
                            type="button"
                            onClick={() => pindahFilter({ soal: s.id })}
                            className={
                                'rounded-wf border px-2.5 py-1 text-xs font-medium transition-colors ' +
                                (s.id === soal_aktif?.id
                                    ? 'border-accent bg-accent text-on-accent'
                                    : 'border-line bg-surface-2 text-ink-2 hover:text-ink')
                            }
                        >
                            #{s.urutan} {s.judul}
                            <span className="ml-1.5 opacity-80">
                                ({s.sisa > 0 ? `${s.sisa} sisa` : 'selesai'})
                            </span>
                        </button>
                    ))}
                </div>

                <div className="ml-auto flex flex-wrap items-center gap-2">
                    <select
                        value={filter.kelas}
                        onChange={(e) => pindahFilter({ kelas: e.target.value })}
                        className={kelasInput + ' w-auto text-xs'}
                    >
                        <option value="">Semua kelas</option>
                        {kelas.map((k) => (
                            <option key={k.id} value={String(k.id)}>
                                {k.label}
                            </option>
                        ))}
                    </select>

                    <select
                        value={filter.status}
                        onChange={(e) =>
                            pindahFilter({ status: e.target.value as 'semua' | 'belum' })
                        }
                        className={kelasInput + ' w-auto text-xs'}
                    >
                        <option value="semua">Semua jawaban</option>
                        <option value="belum">Belum dinilai</option>
                    </select>
                </div>
            </div>

            {!soal_aktif ? (
                <Kotak judul="Tidak ada soal uraian">
                    <p className="text-xs text-ink-3">
                        Ujian ini belum memiliki butir soal uraian untuk dikoreksi.
                    </p>
                </Kotak>
            ) : (
                <div className="space-y-3">
                    {/* Soal & Rubrik Acuan */}
                    <Kotak
                        judul={soal_aktif.judul ?? 'Soal Uraian'}
                        aksi={<Chip nada="info">Bobot maks {soal_aktif.bobot}</Chip>}
                    >
                        <div className="grid gap-3 lg:grid-cols-[1.2fr_1fr]">
                            <div className="text-xs leading-relaxed text-ink">
                                <Html nilai={soal_aktif.teks} />
                            </div>
                            <div className="rounded-wf border border-line bg-surface-2 p-2.5">
                                <p className="mb-1.5 text-[11px] font-semibold uppercase tracking-wide text-ink-3">
                                    Rubrik Penilaian
                                </p>
                                {rubrik.length === 0 ? (
                                    <p className="text-xs text-bad">
                                        Soal ini belum punya rubrik.
                                    </p>
                                ) : (
                                    <ul className="space-y-1 text-xs">
                                        {rubrik.map((r, idx) => (
                                            <li
                                                key={idx}
                                                className="flex items-start justify-between gap-2 border-b border-line/60 pb-1 last:border-0 last:pb-0"
                                            >
                                                <div className="min-w-0">
                                                    <span className="font-medium text-ink">
                                                        {r.kriteria}
                                                    </span>
                                                    {r.keterangan && (
                                                        <p className="text-[11px] text-ink-3">
                                                            {r.keterangan}
                                                        </p>
                                                    )}
                                                </div>
                                                <span className="shrink-0 font-mono text-[11px] text-ink-2">
                                                    maks {r.maks ?? r.maksimal ?? soal_aktif.bobot}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        </div>
                    </Kotak>

                    {/* Daftar Jawaban Siswa untuk Nomor Soal Ini */}
                    {jawaban_list.length === 0 ? (
                        <Kotak judul="Tidak ada jawaban">
                            <p className="text-xs text-ink-3">
                                Tidak ada jawaban siswa yang cocok dengan filter saat ini.
                            </p>
                        </Kotak>
                    ) : (
                        <div className="space-y-2.5">
                            {jawaban_list.map((j) => {
                                const baris = draft[j.id];
                                const total = (baris?.poin ?? []).reduce((a, b) => a + b, 0);

                                return (
                                    <div
                                        key={j.id}
                                        className={
                                            'rounded-wf border bg-surface p-3 ' +
                                            (baris?.diubah ? 'border-accent' : 'border-line')
                                        }
                                    >
                                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2 border-b border-line/60 pb-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="text-xs font-semibold text-ink">
                                                    {j.siswa_nama}
                                                </span>
                                                {j.kelas && (
                                                    <Chip nada="mute">{j.kelas}</Chip>
                                                )}
                                                {j.nis && (
                                                    <span className="font-mono text-[11px] text-ink-3">
                                                        {j.nis}
                                                    </span>
                                                )}
                                                <Chip nada={j.koreksi ? 'ok' : 'warn'}>
                                                    {j.koreksi ? 'Sudah dinilai' : 'Belum dinilai'}
                                                </Chip>
                                                {baris?.diubah && (
                                                    <Chip nada="info">Belum disimpan</Chip>
                                                )}
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-mono text-xs font-semibold text-ink">
                                                    Total: {total} / {soal_aktif.bobot}
                                                </span>
                                                {!terkunci && (
                                                    <Tombol
                                                        onClick={() => simpanBatch([j.id])}
                                                        disabled={kirim || rubrik.length === 0}
                                                    >
                                                        Simpan
                                                    </Tombol>
                                                )}
                                            </div>
                                        </div>

                                        <div className="grid items-start gap-3 lg:grid-cols-[1.2fr_1fr]">
                                            <div className="space-y-1">
                                                <div
                                                    className={
                                                        'rounded-wf border border-line/70 bg-surface-2 p-2.5 text-xs leading-relaxed break-words whitespace-pre-wrap text-ink ' +
                                                        (terbukaJawaban[j.id]
                                                            ? ''
                                                            : 'max-h-44 overflow-y-auto')
                                                    }
                                                >
                                                    {j.terjawab && j.jawaban_teks.trim() !== '' ? (
                                                        j.jawaban_teks
                                                    ) : (
                                                        <span className="italic text-ink-3">
                                                            (Siswa tidak mengisi jawaban)
                                                        </span>
                                                    )}
                                                </div>
                                                {j.jawaban_teks.length > 260 && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setTerbukaJawaban((prev) => ({
                                                                ...prev,
                                                                [j.id]: !prev[j.id],
                                                            }))
                                                        }
                                                        className="text-[11px] font-medium text-accent hover:underline"
                                                    >
                                                        {terbukaJawaban[j.id]
                                                            ? 'Lipat jawaban'
                                                            : `Tampilkan penuh (${j.jawaban_teks.length} karakter)`}
                                                    </button>
                                                )}
                                            </div>

                                            <div className="space-y-2">
                                                {rubrik.map((k, idx) => {
                                                    const maks = Number(
                                                        k.maks ?? k.maksimal ?? soal_aktif.bobot ?? 0,
                                                    );
                                                    const nilai = baris?.poin[idx] ?? 0;

                                                    return (
                                                        <div
                                                            key={idx}
                                                            className="flex items-start justify-between gap-2 text-xs"
                                                        >
                                                            <span
                                                                title={k.kriteria}
                                                                className="min-w-0 flex-1 line-clamp-2 leading-snug text-ink-2"
                                                            >
                                                                {k.kriteria}
                                                            </span>
                                                            <div className="flex items-center gap-1">
                                                                <button
                                                                    type="button"
                                                                    disabled={terkunci}
                                                                    onClick={() =>
                                                                        ubahPoin(j.id, idx, 0)
                                                                    }
                                                                    className="rounded border border-line px-1.5 py-0.5 text-[10px] text-ink-3 hover:text-ink disabled:opacity-40"
                                                                >
                                                                    0
                                                                </button>
                                                                <input
                                                                    type="number"
                                                                    min={0}
                                                                    max={maks}
                                                                    step="0.5"
                                                                    disabled={terkunci}
                                                                    value={nilai}
                                                                    onChange={(e) =>
                                                                        ubahPoin(
                                                                            j.id,
                                                                            idx,
                                                                            parseFloat(
                                                                                e.target.value,
                                                                            ) || 0,
                                                                        )
                                                                    }
                                                                    className={
                                                                        kelasInput +
                                                                        ' w-16 py-1 text-right font-mono text-xs'
                                                                    }
                                                                />
                                                                <button
                                                                    type="button"
                                                                    disabled={terkunci}
                                                                    onClick={() =>
                                                                        ubahPoin(j.id, idx, maks)
                                                                    }
                                                                    className="rounded border border-line px-1.5 py-0.5 text-[10px] text-ink-3 hover:text-ink disabled:opacity-40"
                                                                >
                                                                    {maks}
                                                                </button>
                                                            </div>
                                                        </div>
                                                    );
                                                })}

                                                <input
                                                    type="text"
                                                    disabled={terkunci}
                                                    value={baris?.feedback ?? ''}
                                                    onChange={(e) =>
                                                        ubahFeedback(j.id, e.target.value)
                                                    }
                                                    placeholder="Catatan singkat untuk siswa (opsional)"
                                                    className={kelasInput + ' py-1 text-xs'}
                                                />
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </GuruLayout>
    );
}
