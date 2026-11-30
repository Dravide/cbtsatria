import { Head, Link, router } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import { konfirmasi } from '@/Components/dialog';
import { Chip, Inbox, Kotak, Tabel, Tombol, nadaStatus } from '@/Components/ui';

/**
 * Rincian ruang - tautan pintu.
 *
 * Bagian wireframe plate 09 yang tidak punya jalur sendiri di sidebar.
 *
 * ---------------------------------------------------------------------
 * Tautan menentukan RUANG; kode menentukan ORANG - dan kodenya TIDAK di sini
 * ---------------------------------------------------------------------
 * Dua hal ini mudah tertukar, dan menukarnya adalah kesalahan yang mahal:
 *
 *   Tautan boleh panjang, boleh ditempel di pintu, dan sendirian ia tidak
 *   membuka apa pun - ia hanya menampilkan satu kolom kode.
 *
 *   Kode pendek supaya bisa diketik di depan pintu, dan justru karena
 *   pendek ia tidak boleh menjadi satu-satunya penjaga.
 *
 * Sampai 2026-11-07 kodenya terbit DI SINI, menempel pada ruang - sehingga
 * kartu pintu yang difoto orang lewat membawa tautan sekaligus kodenya, dan
 * keduanya cukup untuk masuk. Kini kodenya menempel pada ORANG, dan
 * diterbitkan di laman Kepanitiaan (`/admin/events/{id}/panitia`). Laman ini
 * hanya mengurus tautannya.
 *
 * ---------------------------------------------------------------------
 * Yang tampil di sini tidak pernah berupa kode
 * ---------------------------------------------------------------------
 * Tidak ada kode dalam bentuk terbaca di laman ini, dan tidak ada di mana
 * pun setelah respons penerbitannya. Tautan yang perlu diganti diterbitkan
 * ulang - dan itu mencabut tautan lama, sehingga kartu pintu yang beredar
 * tidak menumpuk.
 */
type Tautan = {
    id: number;
    slug: string;
    url: string;
    status: string;
    berlaku: boolean;
    dipakai: number;
    terbit: string | null;
    kedaluwarsa: string | null;
    dicabut: string | null;
};

type SlotKios = {
    nomor: number;
    kios_url: string | null;
    peserta: {
        peserta_id: number;
        nama: string;
        nis: string | null;
        kelas: string | null;
        status_presensi: string;
        status_presensi_label: string;
        status_presensi_nada: string;
        status_pengerjaan: string;
        status_pengerjaan_nada: string;
        darurat: boolean;
        bisa_reset?: boolean;
        alasan_darurat: string | null;
    } | null;
};

type KiosData = {
    sesi_pilihan: { id: number; label: string; ujian: string; jam: string | null; berjalan: boolean }[];
    sesi_terpilih: {
        id: number;
        event_id: number;
        label: string;
        ujian: string;
        jam: string | null;
        berjalan: boolean;
    } | null;
    slot: SlotKios[];
    peserta_hp: {
        peserta_id: number;
        nama: string;
        nis: string | null;
        kelas: string | null;
        darurat: boolean;
        bisa_reset?: boolean;
        alasan_darurat: string | null;
    }[];
    kandidat_pc: {
        peserta_id: number;
        nama: string;
        nis: string | null;
        kelas: string | null;
        ruang_asal: string;
    }[];
};

type Props = {
    ruang: {
        id: number;
        kode: string;
        nama: string | null;
        lokasi: string | null;
        kapasitas: number;
        pc: number;
        byod: boolean;
        status: string;
    };
    tautan: Tautan[];
    aktif: { id: number; url: string; slug: string; kedaluwarsa: string | null; dipakai: number } | null;
    kios?: KiosData | null;
};

export default function RuangDetail({ ruang, tautan, aktif, kios = null }: Props) {
    return (
        <AdminLayout
            judul={`Ruang ${ruang.kode}`}
            breadcrumb={`/admin/ruang · ${ruang.nama ?? ruang.kode}`}
            aksi={
                <>
                    <Link href="/admin/ruang">
                        <Tombol>Kembali</Tombol>
                    </Link>
                    <Tombol
                        nada="pri"
                        onClick={() =>
                            router.post(`/admin/ruang/${ruang.id}/terbitkan`, {}, {
                                preserveScroll: true,
                            })
                        }
                    >
                        {aktif ? 'Terbitkan ulang' : 'Terbitkan tautan'}
                    </Tombol>
                </>
            }
        >
            <Head title={`Ruang ${ruang.kode}`} />

            <div className="grid gap-4 lg:grid-cols-[1fr_20rem]">
                <div className="space-y-4">
                    <Kotak judul="Tautan masuk ruang">
                        {aktif ? (
                            <>
                                <div className="flex flex-wrap items-center gap-2">
                                    <code className="rounded-wf border border-line bg-surface-2 px-3 py-2 font-mono text-sm text-ink">
                                        {aktif.url}
                                    </code>
                                    <Tombol onClick={() => salin(aktif.url)}>Salin tautan</Tombol>
                                </div>

                                <p className="mt-3 flex flex-wrap items-center gap-2 text-xs text-ink-3">
                                    <span>
                                        Terbit {tautan[0]?.terbit} &middot;{' '}
                                        {aktif.kedaluwarsa
                                            ? `kedaluwarsa ${aktif.kedaluwarsa}`
                                            : 'tanpa kedaluwarsa'}{' '}
                                        &middot;
                                    </span>
                                    <Chip nada={aktif.dipakai > 1 ? 'warn' : 'mute'}>
                                        {aktif.dipakai} pemakaian
                                    </Chip>
                                </p>

                                <p className="mt-3 text-[11px] leading-relaxed text-ink-3">
                                    Tautan ini tidak membuka apa pun sendirian. Ia hanya
                                    menampilkan satu kolom kode di pintu ruang.
                                    {!aktif.kedaluwarsa && (
                                        <>
                                            {' '}
                                            Ia berlaku sampai dicabut, sehingga kartu yang
                                            dicetak hari ini masih bisa dipindai besok.
                                        </>
                                    )}
                                </p>
                            </>
                        ) : (
                            <p className="py-4 text-sm text-ink-3">
                                Belum ada tautan yang berlaku untuk ruang ini. Terbitkan untuk
                                membuat tautan pintu.
                            </p>
                        )}
                    </Kotak>

                    {!ruang.byod && ruang.pc > 0 && kios && (
                        <div id="kios-pc">
                            <Kotak
                                judul="Manajemen Kios PC"
                                aksi={
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Chip nada="info">
                                            {kios.slot.filter((s) => s.peserta !== null).length} /{' '}
                                            {kios.slot.length} PC terisi
                                        </Chip>
                                        {kios.sesi_pilihan.length > 0 && (
                                            <select
                                                aria-label="Pilih sesi ujian"
                                                value={kios.sesi_terpilih?.id ?? ''}
                                                onChange={(e) =>
                                                    router.get(
                                                        `/admin/ruang/${ruang.id}`,
                                                        { sesi_ruang: Number(e.target.value) },
                                                        { preserveScroll: true },
                                                    )
                                                }
                                                className="rounded-wf border border-line bg-surface px-2 py-1 text-xs text-ink"
                                            >
                                                {kios.sesi_pilihan.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.ujian} · {s.label}
                                                        {s.berjalan ? ' (berjalan)' : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                    </div>
                                }
                            >
                                {kios.sesi_terpilih ? (
                                    <p className="mb-3 text-xs text-ink-2">
                                        <strong className="text-ink">
                                            {kios.sesi_terpilih.ujian}
                                        </strong>{' '}
                                        · {kios.sesi_terpilih.label}
                                        {kios.sesi_terpilih.jam ? ` · ${kios.sesi_terpilih.jam}` : ''}
                                        {kios.sesi_terpilih.event_id > 0 && (
                                            <>
                                                {' · '}
                                                <Link
                                                    href={`/admin/events/${kios.sesi_terpilih.event_id}/monitoring/ruang/${kios.sesi_terpilih.id}`}
                                                    className="font-medium text-accent hover:underline"
                                                >
                                                    Buka monitoring ruang
                                                </Link>
                                            </>
                                        )}
                                    </p>
                                ) : (
                                    <p className="mb-3 text-xs text-ink-3">
                                        Ruang ini belum dipasang pada sesi ujian mana pun. Daftar PC
                                        di bawah menampilkan seluruh unit PC yang tersedia.
                                    </p>
                                )}

                                {kios.sesi_terpilih && kios.kandidat_pc.length > 0 && (
                                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-wf border border-warn/40 bg-warn-bg px-3 py-2">
                                        <p className="text-xs text-ink">
                                            Ada <strong>{kios.kandidat_pc.length}</strong> siswa
                                            bertanda <strong>butuh perangkat</strong> di sesi ini
                                            yang masih berada di ruang lain.
                                        </p>
                                        <Tombol
                                            nada="pri"
                                            onClick={() =>
                                                router.post(
                                                    `/admin/ruang/${ruang.id}/kios/tempatkan`,
                                                    { sesi_ruang_id: kios.sesi_terpilih!.id },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Tempatkan semua ke PC kosong
                                        </Tombol>
                                    </div>
                                )}

                                {kios.sesi_terpilih &&
                                    kios.slot.some((s) => s.peserta?.bisa_reset) && (
                                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-wf border border-line bg-wf-soft px-3 py-2">
                                            <p className="text-xs text-ink-2">
                                                Penempatan PC hasil pemindahan atau penempatan butuh
                                                perangkat dapat direset kembali ke ruang asalnya.
                                            </p>
                                            <Tombol
                                                nada="bahaya"
                                                onClick={async () => {
                                                    const ok = await konfirmasi({
                                                        judul: 'Reset semua penempatan PC?',
                                                        pesan: 'Semua siswa yang dipindahkan ke PC pada sesi ini akan dikembalikan ke ruang asalnya.',
                                                        labelYa: 'Ya, reset semua',
                                                        nada: 'bahaya',
                                                    });

                                                    if (!ok) {
                                                        return;
                                                    }

                                                    router.post(
                                                        `/admin/ruang/${ruang.id}/kios/reset`,
                                                        { sesi_ruang_id: kios.sesi_terpilih!.id },
                                                        { preserveScroll: true },
                                                    );
                                                }}
                                            >
                                                Reset semua penempatan PC
                                            </Tombol>
                                        </div>
                                    )}

                                <Tabel<SlotKios>
                                    hal={{ data: kios.slot, total: kios.slot.length }}
                                    kunci={(s) => s.nomor}
                                    kosong="Belum ada unit PC pada ruang ini."
                                    kolom={[
                                        {
                                            judul: 'Unit PC',
                                            kelas: 'w-24',
                                            render: (s) => (
                                                <span className="font-mono text-xs font-semibold text-ink">
                                                    PC {String(s.nomor).padStart(2, '0')}
                                                </span>
                                            ),
                                        },
                                        {
                                            judul: 'Siswa penghuni',
                                            render: (s) =>
                                                s.peserta ? (
                                                    <div>
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span className="font-medium text-ink">
                                                                {s.peserta.nama}
                                                            </span>
                                                            {s.peserta.darurat && (
                                                                <Chip nada="warn">
                                                                    pindahan darurat
                                                                </Chip>
                                                            )}
                                                            {s.peserta.bisa_reset &&
                                                                kios.sesi_terpilih && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            router.post(
                                                                                `/admin/ruang/${ruang.id}/kios/reset`,
                                                                                {
                                                                                    sesi_ruang_id:
                                                                                        kios
                                                                                            .sesi_terpilih!
                                                                                            .id,
                                                                                    peserta_id:
                                                                                        s.peserta!
                                                                                            .peserta_id,
                                                                                },
                                                                                {
                                                                                    preserveScroll: true,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="cursor-pointer text-[11px] font-medium text-bad hover:underline"
                                                                    >
                                                                        Hapus dari PC
                                                                    </button>
                                                                )}
                                                        </div>
                                                        <p className="font-mono text-[11px] text-ink-3">
                                                            {s.peserta.kelas ?? '-'}
                                                            {s.peserta.nis
                                                                ? ` · ${s.peserta.nis}`
                                                                : ''}
                                                            {s.peserta.alasan_darurat
                                                                ? ` · "${s.peserta.alasan_darurat}"`
                                                                : ''}
                                                        </p>
                                                    </div>
                                                ) : (
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Chip nada="mute">Kosong</Chip>
                                                        {kios.sesi_terpilih &&
                                                            kios.kandidat_pc.length > 0 && (
                                                                <select
                                                                    aria-label={`Tempatkan siswa ke PC ${s.nomor}`}
                                                                    value=""
                                                                    onChange={(e) => {
                                                                        const pid = Number(
                                                                            e.target.value,
                                                                        );

                                                                        if (!pid) {
                                                                            return;
                                                                        }

                                                                        router.post(
                                                                            `/admin/ruang/${ruang.id}/kios/tempatkan`,
                                                                            {
                                                                                sesi_ruang_id:
                                                                                    kios
                                                                                        .sesi_terpilih!
                                                                                        .id,
                                                                                peserta_id: pid,
                                                                                nomor_pc: s.nomor,
                                                                            },
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        );
                                                                    }}
                                                                    className="rounded-wf border border-line bg-surface px-2 py-0.5 text-[11px] text-ink-2"
                                                                >
                                                                    <option value="">
                                                                        + Tempatkan siswa butuh
                                                                        perangkat
                                                                    </option>
                                                                    {kios.kandidat_pc.map((k) => (
                                                                        <option
                                                                            key={k.peserta_id}
                                                                            value={k.peserta_id}
                                                                        >
                                                                            {k.nama}
                                                                            {k.kelas
                                                                                ? ` (${k.kelas})`
                                                                                : ''}
                                                                            {` · dari ${k.ruang_asal}`}
                                                                        </option>
                                                                    ))}
                                                                </select>
                                                            )}
                                                    </div>
                                                ),
                                        },
                                        {
                                            judul: 'Presensi',
                                            kelas: 'w-28',
                                            render: (s) =>
                                                s.peserta ? (
                                                    <Chip
                                                        nada={
                                                            s.peserta.status_presensi_nada as 'mute'
                                                        }
                                                    >
                                                        {s.peserta.status_presensi_label}
                                                    </Chip>
                                                ) : (
                                                    <span className="text-xs text-ink-3">-</span>
                                                ),
                                        },
                                        {
                                            judul: 'Pengerjaan',
                                            kelas: 'w-28',
                                            render: (s) =>
                                                s.peserta ? (
                                                    <Chip
                                                        nada={
                                                            s.peserta
                                                                .status_pengerjaan_nada as 'mute'
                                                        }
                                                    >
                                                        {s.peserta.status_pengerjaan}
                                                    </Chip>
                                                ) : (
                                                    <span className="text-xs text-ink-3">-</span>
                                                ),
                                        },
                                        {
                                            judul: 'Kios',
                                            kelas: 'w-32 text-right',
                                            render: (s) =>
                                                s.kios_url ? (
                                                    <span className="inline-flex items-center gap-2">
                                                        <a
                                                            href={s.kios_url}
                                                            target="_blank"
                                                            rel="noopener"
                                                            className="text-xs font-medium text-accent hover:underline"
                                                        >
                                                            Buka
                                                        </a>
                                                        <button
                                                            type="button"
                                                            onClick={() => salin(s.kios_url!)}
                                                            className="cursor-pointer text-xs text-ink-3 hover:text-ink hover:underline"
                                                        >
                                                            Salin
                                                        </button>
                                                    </span>
                                                ) : (
                                                    <span className="text-[11px] text-ink-3">
                                                        terbitkan tautan
                                                    </span>
                                                ),
                                        },
                                    ]}
                                />

                                {kios.peserta_hp.length > 0 && (
                                    <div className="mt-3 rounded-wf border border-line bg-wf-soft px-3 py-2.5">
                                        <p className="text-xs font-medium text-ink">
                                            Peserta pindahan di ruang ini menggunakan HP (
                                            {kios.peserta_hp.length})
                                        </p>
                                        <ul className="mt-1.5 space-y-1 text-xs text-ink-2">
                                            {kios.peserta_hp.map((p) => (
                                                <li key={p.peserta_id}>
                                                    <strong>{p.nama}</strong>
                                                    {p.kelas ? ` · ${p.kelas}` : ''}
                                                    {p.nis ? ` (${p.nis})` : ''}
                                                    {p.alasan_darurat
                                                        ? ` · "${p.alasan_darurat}"`
                                                        : ''}
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                            </Kotak>
                        </div>
                    )}

                    <Kotak
                        judul="Riwayat tautan"
                        aksi={
                            aktif && (
                                <Tombol
                                    nada="bahaya"
                                    onClick={() =>
                                        router.post(`/admin/ruang/${ruang.id}/cabut`, {}, {
                                            preserveScroll: true,
                                        })
                                    }
                                >
                                    Cabut semua
                                </Tombol>
                            )
                        }
                    >
                        <Tabel<Tautan>
                            hal={{ data: tautan, total: tautan.length }}
                            kunci={(t) => t.id}
                            kosong="Belum ada tautan pernah diterbitkan."
                            kolom={[
                                {
                                    judul: 'Slug',
                                    render: (t) => (
                                        <span className="font-mono text-xs text-ink-2">
                                            /p/{t.slug}
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Status',
                                    kelas: 'w-32',
                                    render: (t) => (
                                        <Chip nada={nadaStatus(t.status)}>{t.status}</Chip>
                                    ),
                                },
                                {
                                    judul: 'Dipakai',
                                    kelas: 'w-20',
                                    render: (t) => (
                                        <span className="font-mono text-xs text-ink-2">
                                            {t.dipakai}&times;
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Terbit',
                                    kelas: 'w-28',
                                    render: (t) => (
                                        <span className="font-mono text-[11px] text-ink-3">
                                            {t.terbit ?? '-'}
                                        </span>
                                    ),
                                },
                                {
                                    judul: 'Berakhir',
                                    kelas: 'w-28',
                                    render: (t) => (
                                        <span className="font-mono text-[11px] text-ink-3">
                                            {t.dicabut
                                                ? `dicabut ${t.dicabut}`
                                                : (t.kedaluwarsa ?? 'sampai dicabut')}
                                        </span>
                                    ),
                                },
                            ]}
                        />
                    </Kotak>
                </div>

                <div className="space-y-4">
                    <Kotak judul="Ruang">
                        <dl className="space-y-2 text-sm">
                            <Baris label="Kode" nilai={ruang.kode} mono />
                            <Baris label="Nama" nilai={ruang.nama ?? '-'} />
                            <Baris label="Lokasi" nilai={ruang.lokasi ?? '-'} />
                            <Baris label="Kapasitas" nilai={String(ruang.kapasitas)} mono />
                            <Baris
                                label="Perangkat"
                                nilai={ruang.byod ? 'BYOD (perangkat siswa)' : `${ruang.pc} PC`}
                                mono
                            />
                            <div className="flex items-center gap-2 pt-1">
                                <dt className="text-xs text-ink-3">Status</dt>
                                <dd className="ml-auto">
                                    <Chip nada={nadaStatus(ruang.status)}>{ruang.status}</Chip>
                                </dd>
                            </div>
                        </dl>
                    </Kotak>

                    <Kotak judul="Bagaimana keduanya bekerja">
                        <div className="space-y-3 text-xs leading-relaxed text-ink-2">
                            <div>
                                <p className="font-medium text-ink">Tautan menentukan ruang</p>
                                <p>
                                    Boleh panjang, boleh ditempel di pintu. Sendirian ia tidak
                                    membuka apa pun.
                                </p>
                            </div>
                            <div>
                                <p className="font-medium text-ink">Kode menentukan orang</p>
                                <p>
                                    Pendek supaya bisa diketik di depan pintu, dan karena itu
                                    tidak boleh menjadi satu-satunya penjaga. Ia milik
                                    pengawasnya sendiri, dan diterbitkan di laman{' '}
                                    <Link href="/admin/events" className="text-accent hover:underline">
                                        Kepanitiaan
                                    </Link>{' '}
                                    event yang bersangkutan.
                                </p>
                            </div>
                            <div>
                                <p className="font-medium text-ink">Keduanya tidak lagi sepasang</p>
                                <p>
                                    Tautan {ruang.kode} menentukan RUANG; kode menentukan SIAPA
                                    yang masuk. Kode pengawas ruang lain memang ditolak di
                                    pintu ini bukan karena kodenya salah, tetapi karena
                                    pengawas itu tidak ditugaskan di sini.
                                </p>
                            </div>
                        </div>
                    </Kotak>

                    <Inbox>
                        Kode pengawas tidak diterbitkan di laman ini, melainkan di laman
                        Kepanitiaan event, satu kode per pengawas. Ia ditampilkan sekali
                        tepat saat diterbitkan, dan yang tersimpan hanya sidik jarinya.
                    </Inbox>
                </div>
            </div>
        </AdminLayout>
    );
}

function Baris({ label, nilai, mono }: { label: string; nilai: string; mono?: boolean }) {
    return (
        <div className="flex items-center gap-2">
            <dt className="text-xs text-ink-3">{label}</dt>
            <dd className={'ml-auto text-ink ' + (mono ? 'font-mono text-xs' : 'text-sm')}>
                {nilai}
            </dd>
        </div>
    );
}

/**
 * Salin ke papan klip, dengan jalur mundur untuk konteks yang tidak aman.
 *
 * navigator.clipboard tidak tersedia di luar HTTPS dan localhost, dan
 * penggunaannya tanpa pemeriksaan menghasilkan promise yang gagal tanpa
 * pesan - Admin akan mengklik "Salin tautan" dan tidak tahu apakah berhasil.
 */
function salin(teks: string) {
    if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(teks);
        return;
    }

    const ta = document.createElement('textarea');
    ta.value = teks;
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
}
