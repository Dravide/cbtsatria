import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { Chip, Field, Kotak, Tombol, kelasInput } from '@/Components/ui';
import { MediaButir, MediaSoal } from '@/Components/MediaSoal';

const EditorRumusVisual = lazy(() =>
    import('@/Components/EditorRumusVisual').then((m) => ({
        default: m.EditorRumusVisual,
    })),
);

/**
 * Editor HTML berbasis contenteditable tanpa pustaka eksternal; output dibersihkan server-side oleh PembersihHtml.
 * Sinkronisasi innerHTML hanya dilakukan saat elemen tidak fokus agar kursor tidak melompat ke awal.
 */
export function EditorSoal({
    nilai,
    padaUbah,
    label = 'Teks soal',
    galat,
    tinggi = 'min-h-32',
    placeholder,
    ringkas = false,
}: {
    nilai: string;
    padaUbah: (html: string) => void;
    label?: string;
    galat?: string;
    tinggi?: string;
    placeholder?: string;
    /** Mode sebaris tanpa label atau bingkai Field untuk dipakai di baris pilihan jawaban. */
    ringkas?: boolean;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [bukaRumus, setBukaRumus] = useState(false);
    const [ekspresiRumus, setEkspresiRumus] = useState('\\frac{a}{b}');
    const [modeBlokRumus, setModeBlokRumus] = useState(false);

    // Hanya sinkronkan saat tidak fokus dan isi berubah agar kursor tidak melompat.
    useEffect(() => {
        const el = ref.current;

        if (el === null || document.activeElement === el) {
            return;
        }

        if (el.innerHTML !== nilai) {
            el.innerHTML = nilai;
        }
    }, [nilai]);

    const perintah = (cmd: string, arg?: string) => {
        ref.current?.focus();
        document.execCommand(cmd, false, arg);
        if (ref.current) {
            padaUbah(ref.current.innerHTML);
        }
    };

    const sisipRtl = () => {
        const seleksi = window.getSelection();
        const teksTerpilih = seleksi?.toString().trim() ?? '';

        if (teksTerpilih !== '') {
            perintah('insertHTML', `<p dir="rtl" style="text-align: right">${teksTerpilih}</p>`);
            return;
        }

        perintah('insertHTML', '<p dir="rtl" style="text-align: right">اكتب النص هنا</p>');
    };

    const sisipRumus = () => {
        const isi = ekspresiRumus.trim();
        if (isi === '') {
            return;
        }
        const sintaks = modeBlokRumus ? `$$${isi}$$` : `$${isi}$`;
        perintah('insertText', sintaks);
        setBukaRumus(false);
    };

    const semuaTombol: { label: string; judul: string; cmd: string; arg?: string }[] = [
        { label: 'B', judul: 'Tebal', cmd: 'bold' },
        { label: 'I', judul: 'Miring', cmd: 'italic' },
        { label: 'U', judul: 'Garis bawah', cmd: 'underline' },
        { label: 'x²', judul: 'Pangkat', cmd: 'superscript' },
        { label: 'x₂', judul: 'Indeks bawah', cmd: 'subscript' },
        { label: '• Daftar', judul: 'Daftar butir', cmd: 'insertUnorderedList' },
        { label: '1. Daftar', judul: 'Daftar bernomor', cmd: 'insertOrderedList' },
        { label: 'Kiri', judul: 'Rata kiri', cmd: 'justifyLeft' },
        { label: 'Tengah', judul: 'Rata tengah', cmd: 'justifyCenter' },
        { label: 'Kanan', judul: 'Rata kanan', cmd: 'justifyRight' },
    ];

    // Mode ringkas menyembunyikan perataan dan tabel agar toolbar muat di baris pilihan.
    const tombol = ringkas
        ? semuaTombol.filter((t) =>
              ['bold', 'italic', 'underline', 'superscript', 'subscript', 'insertUnorderedList', 'insertOrderedList'].includes(t.cmd),
          )
        : semuaTombol;

    const gayaTombol = ringkas
        ? 'rounded-wf border border-line bg-surface px-1.5 py-0.5 text-[10px] font-medium text-ink-2 hover:bg-surface-2 hover:text-ink'
        : 'rounded-wf border border-line bg-surface px-2 py-0.5 text-[11px] font-medium text-ink-2 hover:bg-surface-2 hover:text-ink';

    const kotak = (
        <div
            className={
                'overflow-hidden rounded-wf border border-line bg-surface focus-within:border-accent' +
                (ringkas ? ' min-w-0 flex-1' : '')
            }
        >
            <div
                className={
                    'flex flex-wrap items-center gap-1 border-b border-line bg-surface-2/60 ' +
                    (ringkas ? 'px-1.5 py-1' : 'px-2 py-1.5')
                }
            >
                {tombol.map((t) => (
                    <button
                        key={t.cmd}
                        type="button"
                        title={t.judul}
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => perintah(t.cmd)}
                        className={gayaTombol}
                    >
                        {t.label}
                    </button>
                ))}
                {!ringkas && (
                    <button
                        type="button"
                        title="Sisipkan tabel 3×3"
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() =>
                            perintah(
                                'insertHTML',
                                '<table><tbody>' +
                                    '<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>'.repeat(3) +
                                    '</tbody></table><p><br></p>',
                            )
                        }
                        className={gayaTombol}
                    >
                        Tabel
                    </button>
                )}
                <button
                    type="button"
                    title="Paragraf kanan-ke-kiri (Bahasa Arab)"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={sisipRtl}
                    className={gayaTombol}
                >
                    RTL (Arab)
                </button>
                <button
                    type="button"
                    title="Sisipkan rumus matematika (LaTeX)"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => setBukaRumus((v) => !v)}
                    className={gayaTombol}
                >
                    fx Rumus
                </button>
            </div>

            {bukaRumus && (
                <Suspense
                    fallback={
                        <div className="mb-2 border border-line bg-wf-soft px-3 py-2 text-xs text-ink-2">
                            Memuat editor rumus...
                        </div>
                    }
                >
                    <EditorRumusVisual
                        nilai={ekspresiRumus}
                        padaUbah={setEkspresiRumus}
                        modeBlok={modeBlokRumus}
                        padaUbahModeBlok={setModeBlokRumus}
                        padaSisipkan={sisipRumus}
                        padaTutup={() => setBukaRumus(false)}
                    />
                </Suspense>
            )}

            <div
                ref={ref}
                contentEditable
                suppressContentEditableWarning
                role="textbox"
                aria-multiline="true"
                data-placeholder={placeholder ?? ''}
                onInput={(e) => padaUbah((e.target as HTMLDivElement).innerHTML)}
                onBlur={(e) => padaUbah((e.target as HTMLDivElement).innerHTML)}
                className={
                    (ringkas ? 'px-2.5 py-1.5' : 'px-3 py-2') +
                    ' text-sm text-ink outline-none ' +
                    tinggi +
                    ' [&_table]:my-2 [&_table]:border-collapse [&_td]:border [&_td]:border-line [&_td]:px-2 [&_td]:py-1 [&_ol]:ml-5 [&_ol]:list-decimal [&_ul]:ml-5 [&_ul]:list-disc'
                }
            />
        </div>
    );

    if (ringkas) {
        return kotak;
    }

    return (
        <Field label={label} galat={galat}>
            {kotak}
        </Field>
    );
}

export type BarisOpsi = { option_key: string; teks: string; media?: MediaButir[] };

const HURUF = 'abcdefghijklmnopqrstuvwxyz'.split('');

/** Tidak menyimpan `is_correct` di klien; server menurunkannya dari `kunci` di BankSoalService::tulisAnak. */
export function OpsiBuilder({
    opsi,
    kunci,
    padaUbah,
    padaKunci,
    tunggal,
    tetap = false,
    galat,
    galatOpsi,
    soalId = null,
    bolehUbah = true,
}: {
    opsi: BarisOpsi[];
    kunci: string[];
    padaUbah: (opsi: BarisOpsi[]) => void;
    padaKunci: (kunci: string[]) => void;
    /** Satu benar (pilihan ganda) atau boleh banyak (jawaban ganda). */
    tunggal: boolean;
    /** Pilihan tetap (benar/salah): tidak menambah atau membuang baris. */
    tetap?: boolean;
    galat?: string;
    /** Dipanggil dengan indeks larik karena validasi server memakai kunci `opsi.{i}.content_json.teks`. */
    galatOpsi?: (indeks: number) => string | undefined;
    /** Id soal tersimpan, atau null untuk soal baru (media draf). */
    soalId?: number | null;
    bolehUbah?: boolean;
}) {
    const ubahTeks = (i: number, teks: string) =>
        padaUbah(opsi.map((o, j) => (j === i ? { ...o, teks } : o)));

    const ubahMedia = (i: number, media: MediaButir[]) =>
        padaUbah(opsi.map((o, j) => (j === i ? { ...o, media } : o)));

    const tambah = () =>
        padaUbah([...opsi, { option_key: HURUF[opsi.length] ?? 'z', teks: '' }]);

    const buang = (i: number) => {
        const sisa = opsi
            .filter((_, j) => j !== i)
            // Nomori ulang option_key agar tidak ada celah huruf setelah penghapusan.
            .map((o, j) => ({ ...o, option_key: HURUF[j] }));
        padaUbah(sisa);
        padaKunci(kunci.filter((k) => sisa.some((o) => o.option_key === k)));
    };

    const tandai = (huruf: string) => {
        if (tunggal) {
            padaKunci([huruf]);
            return;
        }
        padaKunci(kunci.includes(huruf) ? kunci.filter((k) => k !== huruf) : [...kunci, huruf]);
    };

    return (
        <Kotak
            judul={tunggal ? 'Pilihan jawaban · satu benar' : 'Pilihan jawaban · boleh lebih dari satu'}
            aksi={
                !tetap ? (
                    <Tombol onClick={tambah} disabled={opsi.length >= 26}>
                        Tambah pilihan
                    </Tombol>
                ) : undefined
            }
        >
            {galat && <p className="mb-2 text-[11px] text-bad">{galat}</p>}

            <div className="space-y-3">
                {opsi.map((o, i) => (
                    <div key={`${o.option_key}-${i}`} className="space-y-1">
                        <div className="flex items-start gap-2">
                            <button
                                type="button"
                                onClick={() => tandai(o.option_key)}
                                title={tunggal ? 'Tandai sebagai jawaban benar' : 'Tandai jawaban benar'}
                                className={
                                    'mt-1.5 flex h-5 w-5 shrink-0 items-center justify-center border text-[10px] font-medium uppercase ' +
                                    (tunggal ? 'rounded-full' : 'rounded-wf') +
                                    ' ' +
                                    (kunci.includes(o.option_key)
                                        ? 'border-accent bg-accent text-on-accent'
                                        : 'border-line bg-surface text-ink-3 hover:border-accent')
                                }
                            >
                                {o.option_key}
                            </button>

                            {/* Memakai editor berformat ringkas agar pilihan mendukung pangkat, indeks, dan format teks. */}
                            <EditorSoal
                                ringkas
                                nilai={o.teks}
                                padaUbah={(html) => ubahTeks(i, html)}
                                tinggi="min-h-[2.25rem]"
                                placeholder={`Pilihan ${o.option_key.toUpperCase()}`}
                            />

                            {!tetap && (
                                <Tombol
                                    nada="bahaya"
                                    onClick={() => buang(i)}
                                    disabled={opsi.length <= 2}
                                    title={opsi.length <= 2 ? 'Soal pilihan butuh sekurang-kurangnya dua pilihan' : 'Buang pilihan ini'}
                                >
                                    Buang
                                </Tombol>
                            )}
                        </div>

                        <div className="flex items-start gap-2 pl-7">
                            <span className="mt-1 w-4 shrink-0 font-mono text-[10px] text-ink-3 uppercase">
                                {o.option_key}
                            </span>
                            <MediaSoal
                                ringkas
                                media={o.media ?? []}
                                padaUbah={(m) => ubahMedia(i, m)}
                                soalId={soalId}
                                optionKey={o.option_key}
                                bolehUbah={bolehUbah}
                            />
                        </div>

                        {galatOpsi?.(i) && (
                            <p className="pl-7 text-[11px] text-bad">{galatOpsi(i)}</p>
                        )}
                    </div>
                ))}
            </div>
        </Kotak>
    );
}

export type BarisButir = {
    item_key: string;
    item_group: 'kiri' | 'kanan';
    teks: string;
    correct_match_key: string;
};

function kunciButirBerikutnya(butir: BarisButir[], awalan: string): string {
    const terpakai = new Set(butir.map((b) => b.item_key));
    let n = 1;
    while (terpakai.has(`${awalan}${n}`)) {
        n += 1;
    }
    return `${awalan}${n}`;
}

export function ButirJodohBuilder({
    butir,
    pasangan,
    padaUbah,
    padaPasangan,
    galat,
}: {
    butir: BarisButir[];
    pasangan: Record<string, string>;
    padaUbah: (butir: BarisButir[]) => void;
    padaPasangan: (pasangan: Record<string, string>) => void;
    galat?: string;
}) {
    const kiri = butir.filter((b) => b.item_group === 'kiri');
    const kanan = butir.filter((b) => b.item_group === 'kanan');

    const tambah = (grup: 'kiri' | 'kanan') => {
        const awalan = grup === 'kiri' ? 'k' : 'p';
        padaUbah([
            ...butir,
            {
                item_key: kunciButirBerikutnya(butir, awalan),
                item_group: grup,
                teks: '',
                correct_match_key: '',
            },
        ]);
    };

    const ubahTeks = (key: string, teks: string) =>
        padaUbah(butir.map((b) => (b.item_key === key ? { ...b, teks } : b)));

    /** Hapus item kiri sekaligus pasangannya agar tidak ditolak SkemaJenisSoal sebagai pasangan menggantung. */
    const buang = (key: string) => {
        padaUbah(butir.filter((b) => b.item_key !== key));
        const salinan = { ...pasangan };
        delete salinan[key];
        padaPasangan(salinan);
    };

    const lajur = (grup: 'kiri' | 'kanan', isi: BarisButir[]) => (
        <div className="space-y-2">
            {isi.map((b) => (
                <div key={b.item_key} className="flex items-start gap-2">
                    <span className="mt-2 w-6 shrink-0 font-mono text-[11px] text-ink-3">
                        {b.item_key}
                    </span>
                    <input
                        value={b.teks}
                        onChange={(e) => ubahTeks(b.item_key, e.target.value)}
                        placeholder={grup === 'kiri' ? 'Item kiri' : 'Item kanan'}
                        className={kelasInput}
                    />
                    {grup === 'kiri' ? (
                        <select
                            value={pasangan[b.item_key] ?? ''}
                            onChange={(e) =>
                                padaPasangan({ ...pasangan, [b.item_key]: e.target.value })
                            }
                            className={kelasInput + ' max-w-[9rem]'}
                            title="Pasangan yang benar"
                        >
                            <option value="">pasangan…</option>
                            {kanan.map((k) => (
                                <option key={k.item_key} value={k.item_key}>
                                    {k.item_key}: {k.teks.slice(0, 18) || '(kosong)'}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <span className="mt-2 w-9 text-[11px] text-ink-3">pasangan</span>
                    )}
                    <Tombol nada="bahaya" onClick={() => buang(b.item_key)}>
                        Buang
                    </Tombol>
                </div>
            ))}
        </div>
    );

    return (
        <Kotak judul="Item menjodohkan">
            {galat && <p className="mb-2 text-[11px] text-bad">{galat}</p>}

            <div className="grid gap-4 lg:grid-cols-2">
                <div>
                    <div className="mb-2 flex items-center gap-2">
                        <span className="text-xs font-medium text-ink-2">Lajur kiri</span>
                        <Chip nada="mute">{kiri.length}</Chip>
                        <Tombol onClick={() => tambah('kiri')}>Tambah</Tombol>
                    </div>
                    {lajur('kiri', kiri)}
                </div>

                <div>
                    <div className="mb-2 flex items-center gap-2">
                        <span className="text-xs font-medium text-ink-2">Lajur kanan</span>
                        <Chip nada="mute">{kanan.length}</Chip>
                        <Tombol onClick={() => tambah('kanan')}>Tambah</Tombol>
                    </div>
                    {lajur('kanan', kanan)}
                </div>
            </div>
        </Kotak>
    );
}

export function UrutanBuilder({
    butir,
    urutan,
    padaUbah,
    padaUrutan,
    galat,
}: {
    butir: BarisButir[];
    urutan: string[];
    padaUbah: (butir: BarisButir[]) => void;
    padaUrutan: (urutan: string[]) => void;
    galat?: string;
}) {
    const tambah = () =>
        padaUbah([
            ...butir,
            {
                item_key: kunciButirBerikutnya(butir, 'u'),
                item_group: 'kiri',
                teks: '',
                correct_match_key: '',
            },
        ]);

    const geser = (key: string, arah: -1 | 1) => {
        const i = butir.findIndex((b) => b.item_key === key);
        const j = i + arah;

        if (i < 0 || j < 0 || j >= butir.length) {
            return;
        }

        const salinan = [...butir];
        [salinan[i], salinan[j]] = [salinan[j], salinan[i]];

        // Perbarui kunci urutan bersamaan karena posisi item adalah jawaban benarnya.
        padaUbah(salinan);
        padaUrutan(salinan.map((b) => b.item_key));
    };

    const buang = (key: string) => {
        const sisa = butir.filter((b) => b.item_key !== key);
        padaUbah(sisa);
        padaUrutan(sisa.map((b) => b.item_key));
    };

    return (
        <Kotak
            judul="Langkah · urutan di bawah ini ADALAH jawaban benarnya"
            aksi={<Tombol onClick={tambah}>Tambah langkah</Tombol>}
        >
            {galat && <p className="mb-2 text-[11px] text-bad">{galat}</p>}

            <div className="space-y-2">
                {butir.map((b, i) => (
                    <div key={b.item_key} className="flex items-center gap-2">
                        <span className="w-6 shrink-0 font-mono text-xs text-ink-3">{i + 1}</span>
                        <input
                            value={b.teks}
                            onChange={(e) =>
                                padaUbah(
                                    butir.map((x) =>
                                        x.item_key === b.item_key ? { ...x, teks: e.target.value } : x,
                                    ),
                                )
                            }
                            placeholder="Langkah"
                            className={kelasInput}
                        />
                        <Tombol onClick={() => geser(b.item_key, -1)} disabled={i === 0}>
                            Naik
                        </Tombol>
                        <Tombol onClick={() => geser(b.item_key, 1)} disabled={i === butir.length - 1}>
                            Turun
                        </Tombol>
                        <Tombol nada="bahaya" onClick={() => buang(b.item_key)}>
                            Buang
                        </Tombol>
                    </div>
                ))}
            </div>

            {urutan.length === 0 && (
                <p className="mt-2 text-[11px] text-ink-3">
                    Tambahkan sekurang-kurangnya dua langkah. Soal mengurutkan membutuhkan
                    urutan yang lengkap.
                </p>
            )}
        </Kotak>
    );
}

/**
 * Ekstrak nomor penanda `{{n}}` sesuai urutan kemunculan, selaras dengan `SkemaJenisSoal::penandaRumpang()`.
 * Mengizinkan spasi di dalam kurung kurawal (mis. `{{ 1 }}`).
 */
function penandaRumpang(html: string): number[] {
    const hasil: number[] = [];
    const pola = /\{\{\s*(\d+)\s*\}\}/g;
    let cocok: RegExpExecArray | null;

    while ((cocok = pola.exec(html)) !== null) {
        hasil.push(Number.parseInt(cocok[1], 10));
    }

    return hasil;
}

/**
 * Jumlah baris kunci mengikuti penanda `{{n}}` di teks soal agar tidak terjadi selisih saat simpan.
 * Penanda disisipkan sebagai teks biasa lewat `padaTeks` supaya tidak rusak oleh perintah format contenteditable.
 */
export function RumpangBuilder({
    teks,
    rumpang,
    padaUbah,
    padaTeks,
    galat,
    bolehUbah = true,
}: {
    teks: string;
    rumpang: string[][];
    padaUbah: (rumpang: string[][]) => void;
    padaTeks: (html: string) => void;
    galat?: string;
    bolehUbah?: boolean;
}) {
    const penanda = penandaRumpang(teks);
    const jumlah = penanda.length;
    // Tampilkan jumlah maksimum antara penanda dan kunci agar kunci berlebih tetap terlihat.
    const baris = Math.max(jumlah, rumpang.length);
    const selaras = jumlah > 0 && jumlah === rumpang.length;

    const ubahVarian = (lubang: number, varian: number, nilai: string) => {
        const salinan = rumpang.map((v) => [...v]);

        while (salinan.length <= lubang) {
            salinan.push(['']);
        }

        salinan[lubang][varian] = nilai;
        padaUbah(salinan);
    };

    const tambahVarian = (lubang: number) => {
        const salinan = rumpang.map((v) => [...v]);

        while (salinan.length <= lubang) {
            salinan.push(['']);
        }

        salinan[lubang] = [...salinan[lubang], ''];
        padaUbah(salinan);
    };

    const buangVarian = (lubang: number, varian: number) => {
        const salinan = rumpang.map((v) => [...v]);

        salinan[lubang] = salinan[lubang].filter((_, j) => j !== varian);
        padaUbah(salinan);
    };

    const selaraskan = () => {
        const salinan = rumpang.map((v) => [...v]);

        while (salinan.length < jumlah) {
            salinan.push(['']);
        }

        padaUbah(salinan.slice(0, jumlah));
    };

    const sisipkan = () => {
        const berikut = (jumlah > 0 ? Math.max(...penanda) : 0) + 1;
        const pemisah = teks.trim() === '' ? '' : ' ';

        padaTeks(`${teks}${pemisah}{{${berikut}}}`);
    };

    return (
        <Kotak
            judul="Kunci isian rumpang"
            aksi={
                <>
                    <Chip nada={selaras ? 'info' : 'warn'}>
                        {jumlah} rumpang · {rumpang.length} kunci
                    </Chip>
                    {bolehUbah && (
                        <Tombol onClick={sisipkan} title="Sisipkan penanda berikutnya di akhir teks soal">
                            Sisipkan {`{{${(jumlah > 0 ? Math.max(...penanda) : 0) + 1}}}`}
                        </Tombol>
                    )}
                </>
            }
        >
            <p className="mb-2 text-[11px] text-ink-3">
                Sisipkan <code className="font-mono">{'{{1}}'}</code>,{' '}
                <code className="font-mono">{'{{2}}'}</code>, dan seterusnya pada kata yang
                dikosongkan di teks soal. Tulis setiap ejaan yang harus dianggap benar pada baris
                lubangnya; pencocokan mengabaikan huruf besar/kecil dan spasi di tepi.
            </p>

            {galat && <p className="mb-2 text-[11px] text-bad">{galat}</p>}

            {jumlah === 0 && (
                <div className="mb-2 rounded-wf border border-warn bg-warn-bg px-3 py-2 text-[11px] text-ink">
                    Teks soal belum punya penanda rumpang, jadi soal ini belum bisa disimpan.
                    Tekan tombol di kanan atas untuk menyisipkan{' '}
                    <code className="font-mono">{'{{1}}'}</code>, lalu pindahkan ke kata yang
                    ingin dikosongkan.
                </div>
            )}

            {jumlah > 0 && jumlah !== rumpang.length && bolehUbah && (
                <div className="mb-2 flex flex-wrap items-center gap-2 rounded-wf border border-warn bg-warn-bg px-3 py-2 text-[11px] text-ink">
                    <span>
                        Teks soal memuat {jumlah} rumpang, tetapi kuncinya baru {rumpang.length}.
                    </span>
                    <Tombol onClick={selaraskan}>Selaraskan kunci</Tombol>
                </div>
            )}

            <div className="space-y-2">
                {Array.from({ length: baris }).map((_, lubang) => {
                    const varianLubang = rumpang[lubang] ?? [''];
                    const kosong = varianLubang.every((v) => v.trim() === '');
                    const lebih = lubang >= jumlah;

                    return (
                        <div
                            key={lubang}
                            className={
                                'rounded-wf border p-2 ' +
                                (lebih || kosong ? 'border-bad bg-bad-bg/40' : 'border-line')
                            }
                        >
                            <div className="mb-1.5 flex items-center gap-2">
                                <span className="grid size-5 shrink-0 place-items-center rounded-wf border border-accent bg-accent-soft font-mono text-[10px] text-accent">
                                    {lubang + 1}
                                </span>
                                <span className="font-mono text-[11px] text-ink-3">
                                    {`{{${lubang + 1}}}`}
                                </span>
                                {lebih && (
                                    <span className="text-[11px] text-bad">
                                        tidak dipakai - teks soal tidak punya penanda ini
                                    </span>
                                )}
                                {bolehUbah && (
                                    <Tombol
                                        nada="sek"
                                        onClick={() => tambahVarian(lubang)}
                                        title="Tambah ejaan lain yang juga dianggap benar"
                                    >
                                        + varian
                                    </Tombol>
                                )}
                            </div>

                            <div className="space-y-1.5">
                                {varianLubang.map((v, j) => (
                                    <div key={j} className="flex gap-2">
                                        <input
                                            value={v}
                                            onChange={(e) => ubahVarian(lubang, j, e.target.value)}
                                            placeholder={
                                                j === 0
                                                    ? `Jawaban untuk rumpang ${lubang + 1}`
                                                    : 'Ejaan lain yang juga benar'
                                            }
                                            disabled={!bolehUbah}
                                            className={kelasInput}
                                        />
                                        <Tombol
                                            nada="bahaya"
                                            onClick={() => buangVarian(lubang, j)}
                                            disabled={!bolehUbah || varianLubang.length <= 1}
                                        >
                                            Buang
                                        </Tombol>
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
            </div>
        </Kotak>
    );
}

export type BarisRubrik = { criterion: string; description: string; max_score: string };

export function RubrikBuilder({
    rubrik,
    padaUbah,
    galat,
    bobot,
}: {
    rubrik: BarisRubrik[];
    padaUbah: (rubrik: BarisRubrik[]) => void;
    galat?: string;
    /** Bobot butir, dibandingkan dengan total rubrik. */
    bobot?: number;
}) {
    const tambah = () =>
        padaUbah([...rubrik, { criterion: '', description: '', max_score: '1' }]);

    const ubah = (i: number, patch: Partial<BarisRubrik>) =>
        padaUbah(rubrik.map((r, j) => (j === i ? { ...r, ...patch } : r)));

    const total = rubrik.reduce((n, r) => n + (parseFloat(r.max_score) || 0), 0);

    // Server menolak rubrik jika total skor tidak sama dengan bobot butir.
    const selisih = bobot !== undefined && rubrik.length > 0 && Math.abs(total - bobot) > 0.01;

    return (
        <Kotak
            judul="Rubrik penilaian"
            aksi={
                <>
                    <Chip nada={rubrik.length === 0 ? 'warn' : selisih ? 'bad' : 'info'}>
                        total maks {total.toLocaleString('id-ID')}
                        {selisih ? ` · bobot ${bobot.toLocaleString('id-ID')}` : ''}
                    </Chip>
                    <Tombol onClick={tambah}>Tambah kriteria</Tombol>
                </>
            }
        >
            {galat && <p className="mb-2 text-[11px] text-bad">{galat}</p>}

            {selisih && (
                <p className="mb-2 text-[11px] text-bad">
                    Jumlah skor rubrik ({total.toLocaleString('id-ID')}) harus sama dengan bobot
                    butir ({bobot.toLocaleString('id-ID')}). Rubrik adalah definisi nilai soal
                    uraian: bila jumlahnya berbeda, ada poin yang tidak bisa diberikan atau poin
                    yang tidak bisa diraih.
                </p>
            )}

            <div className="space-y-3">
                {rubrik.map((r, i) => (
                    <div key={i} className="grid items-start gap-2 sm:grid-cols-[1fr_1fr_7rem_auto]">
                        <textarea
                            value={r.criterion}
                            onChange={(e) => ubah(i, { criterion: e.target.value })}
                            rows={3}
                            maxLength={5000}
                            placeholder="Kriteria, mis. langkah lengkap"
                            className={`${kelasInput} min-h-[4.5rem] resize-y leading-relaxed`}
                        />
                        <textarea
                            value={r.description}
                            onChange={(e) => ubah(i, { description: e.target.value })}
                            rows={3}
                            maxLength={10000}
                            placeholder="Keterangan (opsional)"
                            className={`${kelasInput} min-h-[4.5rem] resize-y leading-relaxed`}
                        />
                        <input
                            value={r.max_score}
                            onChange={(e) => ubah(i, { max_score: e.target.value })}
                            inputMode="decimal"
                            placeholder="Skor maks"
                            className={kelasInput}
                        />
                        <Tombol
                            nada="bahaya"
                            onClick={() => padaUbah(rubrik.filter((_, j) => j !== i))}
                        >
                            Buang
                        </Tombol>
                    </div>
                ))}
            </div>

            {rubrik.length === 0 && (
                <p className="text-[11px] text-ink-3">
                    Soal uraian wajib punya rubrik: tanpa itu dua pengoreksi akan memberi nilai
                    berbeda untuk jawaban yang sama.
                </p>
            )}
        </Kotak>
    );
}
