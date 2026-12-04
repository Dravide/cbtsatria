import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import GuruLayout from '@/Layouts/GuruLayout';
import { Chip, Field, Inbox, Peringatan, Tombol, kelasInput } from '@/Components/ui';
import { Html } from '@/Components/PratinjauButir';
import { formatPoin } from '@/Components/angka';
import { selesaikanResponsAi } from '@/lib/pantauTugasAi';

/**
 * Satu jawaban uraian - wireframe-peran.html plate 06.
 *
 * ---------------------------------------------------------------------
 * Yang diketik Guru adalah CENTANG, bukan poin bebas
 * ---------------------------------------------------------------------
 * Kalimat di kaki plate 06: "Kalau Guru mengetik poin bebas, dua pengoreksi
 * berbeda akan memberi nilai berbeda untuk jawaban yang sama." Karena itu
 * bentuk formnya adalah daftar kriteria dari rubrik yang dibekukan, masing-
 * masing dengan satu kotak centang dan poinnya sendiri. Totalnya dijumlahkan
 * di sini hanya untuk DIBACA - yang disimpan adalah satu poin per kriteria.
 *
 * Kotak angka di tiap kriteria tetap ada, tetapi batasnya poin kriteria itu
 * sendiri. Guru yang ingin memberi 2 dari 4 poin karena langkahnya setengah
 * benar memang perlu bisa melakukannya; yang tidak boleh adalah memberi 4,5
 * pada kriteria bernilai 4.
 *
 * ---------------------------------------------------------------------
 * Terkunci berarti terkunci
 * ---------------------------------------------------------------------
 * `terkunci` berasal dari `SchoolEvent::koreksiTerkunci()` - event sudah
 * mempublikasikan hasilnya. Seluruh kontrol dinonaktifkan, dan yang
 * menjelaskannya adalah kotak peringatan di atas, bukan tombol mati tanpa
 * kalimat. Yang membukanya adalah Admin, dengan alasan tercatat.
 */

type Kriteria = { kriteria: string; maks?: number; poin?: number };

type Props = {
    ujian: {
        id: number;
        judul: string;
        kode: string | null;
        mapel: string | null;
        event: string | null;
    };
    siswa: { nama: string | null; kelas?: string | null; nomor_soal: number | null };
    soal: {
        judul: string | null;
        teks: string | null;
        bobot: number;
        rubrik: Kriteria[];
    };
    jawaban: { id: number; teks: string; terjawab: boolean };
    koreksi: {
        score: number;
        kriteria: Kriteria[];
        feedback: string | null;
        dinilai_pada: string | null;
    } | null;
    terkunci: boolean;
    /** Sekolah sudah mengatur AI - tombol usulan hanya muncul bila true. */
    ai_siap: boolean;
    berikutnya: number | null;
    filter?: { kelas?: string; status?: string };
};

export default function KoreksiJawaban(props: Props) {
    // `key={props.jawaban.id}` memastikan seluruh state rubrik, catatan, dan
    // pratinjau usulan AI di-reset bersih saat berpindah antar jawaban siswa
    // lewat "Simpan & lanjut" maupun "Lewati" pada komponen Inertia yang sama.
    return <KoreksiJawabanForm key={props.jawaban.id} {...props} />;
}

function KoreksiJawabanForm({
    ujian,
    siswa,
    soal,
    jawaban,
    koreksi,
    terkunci,
    ai_siap,
    berikutnya,
    filter,
}: Props) {
    const queryFilter = useMemo(() => {
        const p = new URLSearchParams();
        if (filter?.kelas) p.set('kelas', filter.kelas);
        if (filter?.status) p.set('status', filter.status);
        const s = p.toString();
        return s ? `?${s}` : '';
    }, [filter?.kelas, filter?.status]);
    /**
     * Kriteria yang dipakai laman ini.
     *
     * Urutannya: rubrik SNAPSHOT lebih dulu, lalu kriteria yang tersimpan di
     * koreksi. Rubrik snapshot adalah kebenarannya - koreksi lama yang
     * kriteria-nya berbeda (rubrik sudah diubah sesudahnya) tetap ditampilkan,
     * karena itulah yang benar-benar dinilai saat itu.
     */
    const kriteria: Kriteria[] = useMemo(() => {
        if (soal.rubrik.length > 0) {
            return soal.rubrik;
        }

        return koreksi?.kriteria ?? [];
    }, [soal.rubrik, koreksi]);

    /**
     * Poin per kriteria, diindeks.
     *
     * Nilai awalnya diambil dari koreksi lama bila ada, supaya laman
     * "Tinjau" menampilkan apa yang benar-benar tersimpan - bukan daftar
     * kosong yang menuntut Guru mengingat-ingat apa yang tadi ia beri.
     */
    const [poin, setPoin] = useState<number[]>(() => {
        const lama = koreksi?.kriteria ?? [];

        return kriteria.map((k) => {
            const cocok = lama.find((l) => l.kriteria === k.kriteria);

            return Number(cocok?.poin ?? k.poin ?? 0);
        });
    });

    const [feedback, setFeedback] = useState(koreksi?.feedback ?? '');
    const [kirim, setKirim] = useState(false);
    const [galat, setGalat] = useState<Record<string, string>>({});

    // Usulan AI - PRATINJAU, tidak disimpan sampai Guru menekan Simpan.
    //
    // `usulan` tetap ditampilkan setelah diterapkan, karena yang mengubah
    // nilai tetap Guru - usulan yang menghilang begitu diterapkan membuatnya
    // tidak bisa membandingkan hasil ketikan model dengan rubriknya.
    const [usulan, setUsulan] = useState<{
        kriteria: { kriteria: string; maks: number; poin: number }[];
        total: number;
        bobot: number;
        catatan: string | null;
    } | null>(null);
    const [mintaAi, setMintaAi] = useState(false);
    const [galatAi, setGalatAi] = useState<string | null>(null);
    // Indeks kriteria yang poinnya berasal dari usulan AI - untuk penandanya.
    const [dariAi, setDariAi] = useState<number[]>([]);
    const abortAiRef = useRef<AbortController | null>(null);

    useEffect(() => {
        return () => {
            abortAiRef.current?.abort();
        };
    }, []);

    const mintaUsulan = async () => {
        if (mintaAi || terkunci) {
            return;
        }

        abortAiRef.current?.abort();
        const ctrl = new AbortController();
        abortAiRef.current = ctrl;

        setMintaAi(true);
        setGalatAi(null);

        try {
            const jawab = await selesaikanResponsAi<{
                usulan?: {
                    kriteria: { kriteria: string; maks: number; poin: number }[];
                    total: number;
                    bobot: number;
                    catatan: string | null;
                };
                pesan?: string;
            }>(
                await fetch(`/guru/koreksi/jawaban/${jawaban.id}/ai`, {
                    method: 'POST',
                    signal: ctrl.signal,
                    headers: {
                        'X-CSRF-TOKEN':
                            document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
                                ?.content ?? '',
                        Accept: 'application/json',
                    },
                }),
                { batasTungguMs: 90_000, signal: ctrl.signal },
            );

            if (ctrl.signal.aborted) {
                return;
            }

            const isi = jawab.data;

            if (!jawab.ok || !isi.usulan) {
                setGalatAi(isi.pesan ?? 'Usulan AI tidak bisa diambil.');
                return;
            }

            setUsulan(isi.usulan);
            setDariAi([]);
        } catch {
            if (!ctrl.signal.aborted) {
                setGalatAi('Tidak bisa menghubungi server. Periksa sambungan, lalu coba lagi.');
            }
        } finally {
            if (!ctrl.signal.aborted) {
                setMintaAi(false);
            }
        }
    };

    /** Terapkan usulan ke kotak poin - atas permintaan Guru, per kriteria. */
    const terapkan = (indeks: number | 'semua') => {
        if (usulan === null) {
            return;
        }

        const baru = [...poin];

        if (indeks === 'semua') {
            usulan.kriteria.forEach((u, i) => {
                baru[i] = u.poin;
            });
            setDariAi(kriteria.map((_, i) => i));
        } else {
            baru[indeks] = usulan.kriteria[indeks]?.poin ?? baru[indeks];
            setDariAi((lama) => (lama.includes(indeks) ? lama : [...lama, indeks]));
        }

        setPoin(baru);
    };

    // Penanda "dari AI" dilepas begitu Guru mengetik sendiri di baris itu.
    const ubahPoin = (indeks: number, nilai: number) => {
        const batas = Number(kriteria[indeks]?.maks) || 0;
        const baru = [...poin];
        baru[indeks] = Math.min(batas, Math.max(0, nilai || 0));
        setPoin(baru);
        setDariAi((lama) => lama.filter((i) => i !== indeks));
    };

    const maksimal = kriteria.reduce((n, k) => n + (Number(k.maks) || 0), 0);
    const total = poin.reduce((n, p) => n + p, 0);

    // Rubrik yang totalnya berbeda dari bobot butir adalah soal yang salah
    // susun, dan server menolak SETIAP kriteria yang melebihi bobotnya -
    // artinya jawaban ini tidak akan pernah bisa dikoreksi. Yang bisa
    // dilakukan Guru di sini bukan memperbaikinya (rubriknya snapshot yang
    // dibekukan), melainkan melaporkannya; karena itu yang ditampilkan adalah
    // penjelasan, bukan tombol mati tanpa kalimat.
    const rubrikTidakCocok =
        kriteria.length > 0 && Math.abs(maksimal - Number(soal.bobot || 0)) > 0.01;

    const simpan = () => {
        if (kirim || terkunci) {
            return;
        }

        setKirim(true);
        setGalat({});

        router.post(
            `/guru/koreksi/jawaban/${jawaban.id}${queryFilter}`,
            {
                kriteria: kriteria.map((k, i) => ({
                    kriteria: k.kriteria,
                    poin: poin[i],
                })),
                feedback: feedback || null,
            },
            {
                onError: (e) => setGalat(e as Record<string, string>),
                onFinish: () => setKirim(false),
            },
        );
    };

    const batalkan = () => {
        if (kirim || terkunci) {
            return;
        }

        setKirim(true);

        router.delete(`/guru/koreksi/jawaban/${jawaban.id}${queryFilter}`, {
            onFinish: () => setKirim(false),
        });
    };

    return (
        <GuruLayout
            judul="Koreksi uraian"
            breadcrumb={`Koreksi · ${ujian.mapel ?? ujian.judul}${siswa.kelas ? ` · ${siswa.kelas}` : ''} · Soal ${siswa.nomor_soal ?? '—'}`}
            aksi={
                <>
                    {/* "Lewati" hanya muncul bila ada berikutnya. Menampilkannya
                        sebagai tombol mati di antrean yang sisa satu jawaban
                        membuat Guru menekan tombol yang tidak melakukan apa-apa
                        dan menyimpulkan lamannya rusak. */}
                    {berikutnya !== null && (
                        <Link
                            href={`/guru/koreksi/jawaban/${berikutnya}${queryFilter}`}
                            className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                        >
                            Lewati
                        </Link>
                    )}
                    <Tombol nada="pri" onClick={simpan} disabled={kirim || terkunci}>
                        {kirim ? 'Menyimpan…' : 'Simpan & lanjut'}
                    </Tombol>
                </>
            }
        >
            <Head title={`Koreksi · ${siswa.nama ?? 'Jawaban'}`} />

            {terkunci && (
                <div className="mb-3">
                    <Peringatan>
                        Koreksi ujian ini <strong>terkunci</strong> karena hasilnya sudah
                        dipublikasikan. Nilai yang sudah tersimpan tidak dapat diubah. Admin
                        dapat membukanya kembali lewat laman Hasil event, dan alasannya
                        tercatat di log aktivitas.
                    </Peringatan>
                </div>
            )}

            {kriteria.length === 0 && (
                <div className="mb-3">
                    <Inbox>
                        Soal ini tidak punya rubrik. Tanpa rubrik, poin tidak bisa diisi
                        per kriteria - nilai uraiannya akan tetap dihitung sebagai belum
                        dikoreksi sampai rubriknya ditambahkan.
                    </Inbox>
                </div>
            )}

            {rubrikTidakCocok && (
                <div className="mb-3">
                    <Peringatan>
                        Rubrik soal ini berjumlah <strong>{formatPoin(maksimal)}</strong>,
                        sedangkan bobot butirnya <strong>{formatPoin(soal.bobot)}</strong>.
                        Nilai uraian tidak boleh melebihi bobotnya, sehingga poin di atas
                        bobot tidak akan diterima - butir ini hanya bisa diberi 0 sampai
                        bobotnya diperbaiki di bank soal. Rubrik yang dipakai di sini
                        adalah salinan yang dibekukan saat ujian dibuat, jadi mengubahnya
                        setelah ujian berjalan tidak mengubah laman ini.
                    </Peringatan>
                </div>
            )}

            <div className="grid gap-3 lg:grid-cols-2">
                {/* ------------------------------------------ Jawaban siswa */}
                <section className="rounded-wf border border-line bg-surface">
                    <header className="flex items-center gap-2 border-b border-line px-4 py-2.5">
                        <h2 className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                            Jawaban siswa
                        </h2>
                        <span className="ml-auto flex items-center gap-1.5 text-xs text-ink-2">
                            <span>{siswa.nama}</span>
                            {siswa.kelas && <Chip nada="mute">{siswa.kelas}</Chip>}
                        </span>
                    </header>

                    <div className="p-4">
                        <p className="mb-3 text-xs text-ink-3">{soal.judul}</p>

                        {/* Teks soal adalah HTML berformat dari snapshot, jadi
                            dirender lewat `Html` - pola yang sama dengan
                            `Siswa/Riwayat`. Jawaban siswa di bawahnya tetap
                            teks biasa: yang ia ketik tidak pernah HTML. */}
                        {soal.teks && (
                            <div className="mb-3 rounded-wf border border-line bg-surface-2/50 px-3 py-2">
                                <Html nilai={soal.teks} />
                            </div>
                        )}

                        {jawaban.terjawab ? (
                            <div className="text-sm leading-relaxed whitespace-pre-line text-ink">
                                {jawaban.teks}
                            </div>
                        ) : (
                            // Jawaban kosong BUKAN nol yang tersembunyi. Guru
                            // harus tahu bahwa tidak ada yang diketik, karena
                            // memberi poin penuh pada jawaban kosong adalah
                            // kekeliruan yang mungkin terjadi saat mengoreksi
                            // tiga puluh jawaban berturut-turut.
                            <p className="text-sm text-ink-3 italic">
                                Siswa tidak menulis jawaban apa pun.
                            </p>
                        )}
                    </div>
                </section>

                {/* ------------------------------------------------- Rubrik */}
                <section className="rounded-wf border border-line bg-surface">
                    <header className="flex items-center gap-2 border-b border-line px-4 py-2.5">
                        <h2 className="text-xs font-medium tracking-wide text-ink-2 uppercase">
                            Rubrik
                        </h2>
                        {ai_siap && !terkunci && (
                            <button
                                type="button"
                                onClick={mintaUsulan}
                                disabled={mintaAi || kriteria.length === 0}
                                title="Minta usulan poin dari AI. Yang tersimpan tetap yang Anda setujui."
                                className="ml-1 rounded-wf border border-accent/50 bg-accent/5 px-2 py-0.5 text-[11px] font-medium text-accent hover:bg-accent/10 disabled:opacity-50"
                            >
                                {mintaAi ? 'Menilai…' : 'Koreksi dengan AI'}
                            </button>
                        )}
                        <span className="ml-auto text-[11px] text-ink-3">
                            bobot butir {formatPoin(soal.bobot)}
                        </span>
                    </header>

                    <div className="space-y-2 p-4">
                        {galatAi && (
                            <div className="rounded-wf border border-bad/30 bg-bad-bg px-3 py-2 text-[11px] text-bad">
                                {galatAi}
                            </div>
                        )}

                        {/* Pratinjau usulan AI - DI ATAS kotak poin, bukan
                            menggantikannya. Guru membandingkan, menerapkan
                            yang ia setujui, lalu menyimpan seperti biasa. */}
                        {usulan && (
                            <div className="rounded-wf border border-accent/40 bg-accent/5 px-3 py-2">
                                <div className="flex items-center gap-2">
                                    <Chip nada="info">usulan AI</Chip>
                                    <span className="font-mono text-[11px] text-ink-2">
                                        {formatPoin(usulan.total)} / {formatPoin(usulan.bobot)}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => terapkan('semua')}
                                        className="ml-auto rounded-wf border border-accent bg-accent px-2 py-0.5 text-[11px] font-medium text-on-accent hover:bg-accent/90"
                                    >
                                        Pakai semua
                                    </button>
                                </div>

                                {usulan.catatan && (
                                    <p className="mt-1.5 text-[11px] leading-relaxed text-ink-2">
                                        {usulan.catatan}
                                    </p>
                                )}

                                <p className="mt-1.5 text-[11px] text-ink-3">
                                    Belum tersimpan. Periksa dulu, lalu tekan{' '}
                                    <em>Simpan &amp; lanjut</em>.
                                </p>
                            </div>
                        )}

                        {kriteria.map((k, i) => {
                            const batas = Number(k.maks) || 0;

                            return (
                                <div
                                    key={`${k.kriteria}-${i}`}
                                    className="flex items-center gap-2 rounded-wf border border-line px-3 py-2"
                                >
                                    <input
                                        type="checkbox"
                                        checked={poin[i] >= batas && batas > 0}
                                        disabled={terkunci}
                                        onChange={(e) => ubahPoin(i, e.target.checked ? batas : 0)}
                                        className="h-3.5 w-3.5 accent-[var(--color-accent)]"
                                        aria-label={k.kriteria}
                                    />

                                    <span className="min-w-0 flex-1 truncate text-xs text-ink">
                                        {k.kriteria}
                                        {dariAi.includes(i) && (
                                            <span className="ml-1.5 text-[10px] text-accent">
                                                dari AI
                                            </span>
                                        )}
                                    </span>

                                    {/* Tombol per-kriteria: satu baris boleh
                                        diterapkan tanpa baris lain - Guru yang
                                        setuju sebagian saja tidak perlu
                                        mengetik ulang yang sudah benar. */}
                                    {usulan && usulan.kriteria[i] && !terkunci && (
                                        <button
                                            type="button"
                                            onClick={() => terapkan(i)}
                                            title={`Pakai usulan AI: ${formatPoin(usulan.kriteria[i].poin)}`}
                                            aria-label={`Pakai usulan AI untuk ${k.kriteria}: ${formatPoin(usulan.kriteria[i].poin)} poin`}
                                            className="rounded-wf border border-accent/40 px-1.5 py-0.5 font-mono text-[10px] text-accent hover:bg-accent/10"
                                        >
                                            {formatPoin(usulan.kriteria[i].poin)}
                                        </button>
                                    )}

                                    {/* Poin sebagian. Guru yang perlu memberi 2
                                        dari 4 mengetiknya di sini; batasnya
                                        poin kriteria itu, bukan totalnya. */}
                                    <input
                                        type="number"
                                        min={0}
                                        max={batas}
                                        step={0.5}
                                        value={poin[i]}
                                        disabled={terkunci}
                                        onChange={(e) => ubahPoin(i, Number(e.target.value))}
                                        className="w-16 rounded-wf border border-line bg-surface px-2 py-1 text-right font-mono text-xs text-ink outline-none focus:border-accent disabled:bg-surface-2"
                                    />

                                    <span className="w-8 text-right font-mono text-[11px] text-ink-3">
                                        / {formatPoin(batas)}
                                    </span>
                                </div>
                            );
                        })}

                        <div className="flex items-center justify-between border-t border-line pt-3">
                            <span className="text-xs text-ink-2">Poin diberikan</span>
                            <span className="font-mono text-sm font-semibold text-ink">
                                {formatPoin(total)}{' '}
                                <span className="font-normal text-ink-3">/ {formatPoin(maksimal)}</span>
                            </span>
                        </div>

                        {koreksi && (
                            <div className="flex items-center gap-2 pt-1 text-[11px] text-ink-3">
                                <Chip nada="ok">sudah dikoreksi</Chip>
                                <span>{formatPoin(koreksi.score)} poin tersimpan</span>
                                {!terkunci && (
                                    <button
                                        onClick={batalkan}
                                        disabled={kirim}
                                        className="ml-auto text-[11px] font-medium text-bad hover:underline disabled:opacity-50"
                                    >
                                        Batalkan koreksi
                                    </button>
                                )}
                            </div>
                        )}
                    </div>
                </section>
            </div>

            {/* ------------------------------------------------- Catatan */}
            <div className="mt-3">
                <Field
                    label="Catatan untuk siswa"
                    galat={galat.feedback}
                    petunjuk="Tampil ke siswa hanya bila pembahasan dibuka Admin. Catatan ini bukan tempat mencatat kekeliruan siswa. Itu ada di kolom pelanggaran."
                >
                    <textarea
                        value={feedback}
                        disabled={terkunci}
                        maxLength={2000}
                        onChange={(e) => setFeedback(e.target.value)}
                        rows={2}
                        className={kelasInput}
                        placeholder="Contoh: langkahnya benar, satuan belum ditulis."
                    />
                    <p className="mt-1 text-right text-[10px] text-ink-3">
                        {feedback.length}/2000 karakter
                    </p>
                </Field>
            </div>

            {Object.entries(galat)
                .filter(([k]) => k !== 'feedback')
                .map(([k, pesan]) => (
                    <p key={k} className="mt-2 text-[11px] text-bad">
                        {pesan}
                    </p>
                ))}

            <div className="mt-3 flex flex-wrap items-center justify-end gap-2">
                <Link
                    href={`/guru/koreksi/${ujian.id}${queryFilter}`}
                    className="rounded-wf border border-line bg-surface px-3 py-1.5 text-xs font-medium text-ink hover:bg-surface-2"
                >
                    Kembali ke antrean
                </Link>

                <Tombol nada="pri" onClick={simpan} disabled={kirim || terkunci || kriteria.length === 0}>
                    {kirim ? 'Menyimpan…' : 'Simpan & lanjut'}
                </Tombol>
            </div>
        </GuruLayout>
    );
}
