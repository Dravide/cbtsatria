import { Link, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import KerangkaSiswa from '@/Layouts/KerangkaSiswa';
import PemindaiQr, { bukaPengakuan } from '@/Components/PemindaiQr';
import { escapeHtml, konfirmasi } from '@/Components/dialog';
import { Field, kelasInput } from '@/Components/ui';
import * as layar from '@/Components/layar';

/**
 * Gerbang ujian mengikuti keputusan `layak.boleh` dari server (divalidasi ulang di endpoint mulai).
 * Tombol mulai tetap ditampilkan dalam keadaan nonaktif saat belum layak, dan setiap sesi wajib punya token aktif.
 */

type Peserta = {
    peserta_id: number;
    ujian: string | null;
    mapel: string | null;
    event?: string | null;
    tingkat?: string | null;
    jumlah_soal?: number | null;
    paket?: string | null;
    durasi: number | null;
    sesi: string | null;
    tanggal?: string | null;
    jam?: string | null;
    mulai: string | null;
    berakhir: string | null;
    ruang: string | null;
    ruang_nama: string | null;
    kursi: number | null;
};

type Props = {
    peserta: Peserta;
    layak: { boleh: boolean; alasan: string | null; petunjuk: string | null };
    ber_token: boolean;
    wajib_token?: boolean;
    melanjutkan: boolean;
    sisa_detik: number | null;
    aturan: string[];
    wajib_layar_penuh: boolean;
};

const SELANG_MS = 15_000;
const JITTER_MAKS_MS = 5_000;

export default function Gerbang({
    peserta,
    layak,
    ber_token,
    wajib_token = true,
    melanjutkan,
    sisa_detik,
    aturan,
    wajib_layar_penuh,
}: Props) {
    const form = useForm({ token: '' });
    const [mengonfirmasi, setMengonfirmasi] = useState(false);

    // Gunakan ref agar polling tidak memicu render ulang yang mengosongkan input token.
    const menyegar = useRef(false);

    // Polling hanya aktif untuk status yang bisa berubah otomatis (menunggu presensi atau token).
    const menungguPresensi = !layak.boleh && layak.alasan === PESAN_BELUM_DIPRESENSI;

    const butuhToken = wajib_token ?? true;
    const menungguToken = butuhToken && layak.boleh && !ber_token;

    const menyegarSendiri = menungguPresensi || menungguToken;

    useEffect(() => {
        if (!menyegarSendiri) {
            return;
        }

        let aktif = true;
        let timer = 0;

        const jadwalkan = () => {
            const tunda = SELANG_MS + Math.floor(Math.random() * JITTER_MAKS_MS);
            timer = window.setTimeout(() => {
                if (!aktif || menyegar.current) {
                    if (aktif) {
                        jadwalkan();
                    }
                    return;
                }

                menyegar.current = true;

                router.reload({
                    only: ['layak', 'melanjutkan', 'sisa_detik', 'ber_token'],
                    onFinish: () => {
                        menyegar.current = false;
                        if (aktif) {
                            jadwalkan();
                        }
                    },
                });
            }, tunda);
        };

        jadwalkan();

        return () => {
            aktif = false;
            window.clearTimeout(timer);
        };
    }, [menyegarSendiri]);

    const kirim = async (e: React.FormEvent) => {
        e.preventDefault();

        if (form.processing || mengonfirmasi || (butuhToken && !ber_token)) {
            return;
        }

        // Biarkan validasi server menangani token kosong langsung agar pesan galat tampil di kolom token.
        if (butuhToken && form.data.token.trim() === '') {
            form.post(`/siswa/ujian/${peserta.peserta_id}/gerbang`);

            return;
        }

        const judulUjian = peserta.mapel ?? peserta.ujian ?? 'Ujian';
        const subjudulUjian = [
            peserta.ujian && peserta.ujian !== judulUjian ? peserta.ujian : null,
            peserta.event,
            peserta.paket ? `Paket ${peserta.paket}` : null,
        ]
            .filter(Boolean)
            .join(' · ');

        const infoSoal =
            peserta.jumlah_soal !== null && peserta.jumlah_soal !== undefined
                ? `${peserta.jumlah_soal} soal`
                : '—';
        const labelWaktu = melanjutkan && sisa_detik !== null ? 'Sisa waktu' : 'Durasi';
        const nilaiWaktu =
            melanjutkan && sisa_detik !== null
                ? formatSisa(sisa_detik)
                : peserta.durasi
                  ? `${peserta.durasi} menit`
                  : '—';

        const catatan = melanjutkan
            ? 'Jawaban Anda yang sudah tersimpan tetap aman. Waktu ujian terus berjalan hingga selesai.'
            : 'Waktu ujian akan langsung berjalan setelah Anda menekan tombol mulai. Pastikan koneksi stabil dan tidak berpindah tab atau aplikasi.';
        const catatanLayarPenuh = wajib_layar_penuh
            ? ' Mode layar penuh akan diaktifkan.'
            : '';

        const html = `
            <div class="swal-cbt-detail">
                <div>
                    <p class="swal-cbt-ujian">${escapeHtml(judulUjian)}</p>
                    ${subjudulUjian ? `<p class="swal-cbt-subjudul">${escapeHtml(subjudulUjian)}</p>` : ''}
                </div>
                <div class="swal-cbt-ringkasan">
                    <div class="swal-cbt-stat">
                        <span class="swal-cbt-stat-label">Jumlah soal</span>
                        <span class="swal-cbt-stat-nilai">${escapeHtml(infoSoal)}</span>
                    </div>
                    <div class="swal-cbt-stat swal-cbt-stat--accent">
                        <span class="swal-cbt-stat-label">${labelWaktu}</span>
                        <span class="swal-cbt-stat-nilai">${escapeHtml(nilaiWaktu)}</span>
                    </div>
                </div>
                <p class="swal-cbt-catatan">${escapeHtml(catatan + catatanLayarPenuh)}</p>
            </div>
        `;

        setMengonfirmasi(true);
        const lanjut = await konfirmasi({
            judul: melanjutkan ? 'Lanjutkan ujian sekarang?' : 'Mulai ujian sekarang?',
            html,
            ikon: 'question',
            labelYa: melanjutkan ? 'Ya, lanjutkan ujian' : 'Ya, mulai ujian',
            labelTidak: 'Batal',
            // requestFullscreen() wajib dipanggil sinkron dari gestur klik tombol Ya.
            sebelumYa: () => {
                if (wajib_layar_penuh) {
                    layar.minta();
                }
            },
        });
        setMengonfirmasi(false);

        if (!lanjut) {
            return;
        }

        // Validasi presensi, sesi, dan token dilakukan penuh di server.
        form.post(`/siswa/ujian/${peserta.peserta_id}/gerbang`);
    };

    const labelTombol = form.processing
        ? 'Menyiapkan…'
        : butuhToken && !ber_token
          ? 'Menunggu token'
          : melanjutkan
            ? 'Lanjutkan ujian'
            : 'Mulai ujian';

    return (
        <KerangkaSiswa
            judul="Gerbang ujian"
            tanpaKeluar
            kiri={
                <span className="truncate text-[12px] font-medium text-ink">
                    {[peserta.mapel, peserta.sesi].filter(Boolean).join(' · ') || peserta.ujian}
                </span>
            }
            kanan={
                layak.boleh ? (
                    <span className="border border-line-2 bg-ok-bg px-1.5 py-0.5 text-[11px] font-medium text-ok">
                        presensi ok
                    </span>
                ) : (
                    <span className="border border-line-2 bg-warn-bg px-1.5 py-0.5 text-[11px] font-medium text-warn">
                        menunggu
                    </span>
                )
            }
            aksiBawah={
                // Ditaruh di bilah melayang bawah agar tetap terjangkau setelah menggulir daftar aturan.
                // Tautan kembali selalu ditampilkan penuh agar siswa tidak terjebak pada status penolakan final.
                <div className="space-y-1.5">
                    {layak.boleh ? (
                        <button
                            type="submit"
                            form="gerbang-mulai"
                            disabled={form.processing || mengonfirmasi || (butuhToken && !ber_token)}
                            className="tombol tombol--pri w-full"
                        >
                            {labelTombol}
                        </button>
                    ) : (
                        <span className="tombol w-full" aria-disabled="true">
                            Mulai ujian
                        </span>
                    )}

                    <Link href="/siswa" className="tombol w-full">
                        Kembali ke jadwal
                    </Link>
                </div>
            }
        >
            <div className="space-y-3 py-2">
                <RingkasanUjian peserta={peserta} />

                {layak.boleh ? (
                    <SiapMulai
                        form={form}
                        kirim={kirim}
                        berToken={ber_token}
                        wajibToken={butuhToken}
                        melanjutkan={melanjutkan}
                        sisaDetik={sisa_detik}
                        aturan={aturan}
                        ruang={peserta.ruang}
                    />
                ) : (
                    <BelumBoleh
                        alasan={layak.alasan}
                        petunjuk={layak.petunjuk}
                        ruang={peserta.ruang}
                        menungguPresensi={menungguPresensi}
                    />
                )}
            </div>
        </KerangkaSiswa>
    );
}

function RingkasanUjian({ peserta }: { peserta: Peserta }) {
    const judulSoal = peserta.ujian ?? peserta.mapel ?? 'Ujian';
    const subjudul = [
        peserta.mapel && peserta.mapel !== judulSoal ? peserta.mapel : null,
        peserta.event,
        peserta.paket ? `Paket ${peserta.paket}` : null,
    ]
        .filter(Boolean)
        .join(' · ');

    const jadwal = [peserta.tanggal, peserta.jam].filter(Boolean).join(' · ') || '—';
    const tempat =
        [
            peserta.sesi,
            peserta.ruang_nama ?? peserta.ruang,
            peserta.kursi !== null ? `Kursi ${peserta.kursi}` : null,
        ]
            .filter(Boolean)
            .join(' · ') || '—';

    return (
        <section className="daftar overflow-hidden">
            <header className="daftar-kepala justify-between">
                <h2>Informasi ujian</h2>
                {peserta.tingkat && (
                    <span className="shrink-0 rounded border border-line bg-surface-2 px-1.5 py-0.5 font-mono text-[10px] font-medium text-ink">
                        {peserta.tingkat}
                    </span>
                )}
            </header>

            <div className="p-3">
                <p className="font-display text-[15px] leading-snug text-ink">{judulSoal}</p>
                {subjudul && <p className="mt-0.5 text-[12px] text-ink-2">{subjudul}</p>}

                <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 border-t border-line pt-2.5 text-[12px]">
                    <div>
                        <dt className="catatan">Jumlah soal</dt>
                        <dd className="angka mt-0.5 font-medium text-ink">
                            {peserta.jumlah_soal !== null && peserta.jumlah_soal !== undefined
                                ? `${peserta.jumlah_soal} soal`
                                : '—'}
                        </dd>
                    </div>
                    <div>
                        <dt className="catatan">Durasi</dt>
                        <dd className="angka mt-0.5 font-medium text-ink">
                            {peserta.durasi ? `${peserta.durasi} menit` : '—'}
                        </dd>
                    </div>
                    <div>
                        <dt className="catatan">Waktu</dt>
                        <dd className="angka mt-0.5 font-medium text-ink">{jadwal}</dd>
                    </div>
                    <div>
                        <dt className="catatan">Sesi &amp; ruang</dt>
                        <dd className="mt-0.5 font-medium text-ink">{tempat}</dd>
                    </div>
                </dl>
            </div>
        </section>
    );
}

/**
 * Harus sama dengan `Kelayakan::PESAN_BELUM_DIPRESENSI` untuk mendeteksi status menunggu presensi.
 * Jika pesan server berubah, hanya polling otomatis yang berhenti; pesan penolakan tetap tampil.
 */
const PESAN_BELUM_DIPRESENSI =
    'Anda belum mendapatkan verifikasi kehadiran dari Pengawas ruang ujian. ' +
    'Silakan menghubungi Pengawas yang bertugas untuk melakukan verifikasi sebelum memulai ujian.';

function BelumBoleh({
    alasan,
    petunjuk,
    ruang,
    menungguPresensi,
}: {
    alasan: string | null;
    petunjuk: string | null;
    ruang: string | null;
    menungguPresensi: boolean;
}) {
    return (
        <section className="daftar overflow-hidden">
            <header className="daftar-kepala">
                <h2 className="text-warn">Akses Ujian Belum Tersedia</h2>
            </header>

            <div className="space-y-2.5 p-3 text-center">
                <p className="text-[12px] leading-relaxed text-warn">{alasan}</p>

                {/* Tombol "Mulai ujian" nonaktif sudah berada di bilah bawah agar tidak ganda. */}

                {petunjuk && <p className="text-[12px] leading-relaxed text-ink-2">{petunjuk}</p>}

                {/* Pemindai QR in-app mencegah kamera bawaan membuka /hadir/{kode} di browser lain tanpa sesi login.
                    Tetap tampilkan tombol sebagai fallback input kode manual jika kamera tidak tersedia. */}
                {menungguPresensi && <PemindaiQr padaKode={bukaPengakuan} />}

                {menungguPresensi && (
                    <p className="catatan">Halaman ini menyegar sendiri setiap 15 detik</p>
                )}

                {ruang && (
                    <p className="catatan">
                        Ruang Anda: <b className="angka text-ink">{ruang}</b>
                    </p>
                )}
            </div>
        </section>
    );
}

function SiapMulai({
    form,
    kirim,
    berToken,
    wajibToken,
    melanjutkan,
    sisaDetik,
    aturan,
    ruang,
}: {
    form: ReturnType<typeof useForm<{ token: string }>>;
    kirim: (e: React.FormEvent) => void;
    berToken: boolean;
    wajibToken: boolean;
    melanjutkan: boolean;
    sisaDetik: number | null;
    aturan: string[];
    ruang: string | null;
}) {
    return (
        // Dihubungkan dengan tombol submit form="gerbang-mulai" di bilah bawah KerangkaSiswa.
        <form id="gerbang-mulai" onSubmit={kirim} className="grid justify-items-center gap-3 pt-1">
            <p className="max-w-[22rem] text-[12px] leading-relaxed text-ink-2">
                {!wajibToken ? (
                    <>
                        Presensi Anda sudah diverifikasi Pengawas. Tekan tombol di bawah untuk
                        langsung memulai ujian.
                    </>
                ) : berToken ? (
                    <>
                        Presensi Anda sudah diverifikasi Pengawas. Token ujian ditulis di papan
                        tulis ruang {ruang ?? 'ujian'}.
                    </>
                ) : (
                    <>
                        Presensi Anda sudah diverifikasi Pengawas. Token ujian sesi ini belum
                        diterbitkan. Tunggu Pengawas ruang atau Admin menerbitkannya, lalu ketik
                        tokennya di sini.
                    </>
                )}
            </p>

            {wajibToken && (
                <>
                    <div className="w-[9.5rem]">
                        <Field label="" galat={form.errors.token}>
                            <input
                                value={form.data.token}
                                onChange={(e) => form.setData('token', e.target.value.toUpperCase())}
                                disabled={!berToken}
                                autoComplete="off"
                                autoCorrect="off"
                                autoCapitalize="characters"
                                spellCheck={false}
                                inputMode="text"
                                maxLength={12}
                                placeholder="— — — — — —"
                                className={
                                    kelasInput + ' text-center font-mono text-base disabled:opacity-50'
                                }
                            />
                        </Field>
                    </div>

                    {!berToken && (
                        <p className="catatan">Halaman ini menyegar sendiri setiap 15 detik</p>
                    )}
                </>
            )}

            {melanjutkan && sisaDetik !== null && (
                <p className="text-[12px] font-medium text-warn">
                    Ujian Anda sedang berjalan. Sisa waktu{' '}
                    <b className="angka">{formatSisa(sisaDetik)}</b>.
                </p>
            )}

            <section className="daftar overflow-hidden">
                <header className="daftar-kepala">
                    <h2>Aturan ujian</h2>
                </header>

                <ul className="space-y-1.5 p-3 text-left">
                    {aturan.map((a) => (
                        <li key={a} className="flex gap-2 text-[12px] leading-relaxed text-ink-2">
                            <span className="angka w-4 shrink-0 text-ink-3">
                                {aturan.indexOf(a) + 1}
                            </span>
                            <span>{a}</span>
                        </li>
                    ))}
                </ul>
            </section>
        </form>
    );
}

function formatSisa(detik: number): string {
    const j = Math.floor(detik / 3600);
    const m = Math.floor((detik % 3600) / 60);
    const d = detik % 60;

    const dua = (n: number) => String(n).padStart(2, '0');

    return j > 0 ? `${j}:${dua(m)}:${dua(d)}` : `${dua(m)}:${dua(d)}`;
}
