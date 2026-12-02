import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import KerangkaSiswa from '@/Layouts/KerangkaSiswa';
import { escapeHtml, konfirmasi } from '@/Components/dialog';
import { Peringatan } from '@/Components/ui';

/**
 * Konfirmasi dan penutupan - wireframe-peran.html plate 26 dan 27.
 *
 * =====================================================================
 * SATU alamat, DUA laman, dan yang memisahkannya `selesai`
 * =====================================================================
 * `/siswa/ujian/{peserta}/selesai` menggambar konfirmasi bagi attempt yang
 * masih berjalan (plate 26) dan ringkasan bagi yang sudah ditutup (plate 27).
 * Bentuk itu dipilih server - lihat SelesaiSiswaController - karena alamat
 * yang sama adalah alamat yang sama bagi siswa yang menekan "Kembali
 * mengerjakan" lalu menekan "Kumpulkan" lagi.
 *
 * ---------------------------------------------------------------------
 * TIDAK ada dialog "Yakin?"
 * ---------------------------------------------------------------------
 * Plate 26 menyatakannya sendiri: "Dialog konfirmasi hanya melatih orang
 * menekan ya tanpa membaca." Karena itu nomor soal yang belum terjawab
 * ditulis LANGSUNG di laman sebagai deretan angka yang bisa diketuk -
 * sehingga siswa yang berubah pikiran berjalan ke soalnya, bukan menekan
 * tombol.
 *
 * Satu angka yang perlu diperhatikan: nomor di deretan itu adalah
 * `display_order`, nomor YANG DILIHAT SISWA. Soal yang diacak punya nomor
 * berbeda dari posisinya di paket, dan menampilkan posisi paket berarti
 * mengirim anak ke soal yang bukan itu.
 *
 * ---------------------------------------------------------------------
 * TIDAK ada nilai di laman ini, dan itu bukan kelalaian
 * ---------------------------------------------------------------------
 * Plate 27 menulis alasannya: menampilkan nilai objektif segera setelah
 * dikumpulkan membuat siswa membandingkannya sebelum uraian selesai dinilai,
 * lalu menagih nilai yang belum final. Sampai Fase 8 memang belum ada tabel
 * nilai sama sekali.
 *
 * ---------------------------------------------------------------------
 * Redesign: deretan nomor yang benar-benar bisa diketuk
 * ---------------------------------------------------------------------
 * Deretan nomor di plate 26 sudah berupa tautan sejak awal - tetapi
 * petaknya 44px berisi angka 11px yang sama di keempat laman, dan yang
 * menandai "soal ini ditandai ragu" hanyalah warna latar yang tipis.
 *
 * Sekarang petaknya bergaris, angkanya lebih besar, dan soal yang ditandai
 * membawa tanda di sudutnya. Ukuran petaknya juga naik ke 44px: ini deretan
 * angka yang diketuk berulang kali di bawah tekanan waktu, dan salah tekan
 * berarti berpindah dari satu soal kosong ke soal kosong lainnya.
 *
 * Urutan nomornya naik karena ia memang urutan soal, dan deretan angka yang
 * tidak berurut menuntut pembacaan satu per satu.
 */

type Peserta = {
    peserta_id: number;
    ujian: string | null;
    mapel: string | null;
    ruang: string | null;
};

type Props = {
    peserta: Peserta;
    selesai: boolean;
    attempt: {
        id: number;
        status: string;
        status_label: string;
        status_nada: string;
        dikumpulkan: string | null;
        jam_kumpul: string | null;
        kedaluwarsa: boolean;
        sisa_detik: number;
        /**
         * Batas waktu MINIMAL pengerjaan, menit - `null` bila tidak ada.
         * Siswa tidak bisa mengumpulkan sebelum `sisa_minimal_detik` habis.
         */
        minimal: number | null;
        sisa_minimal_detik: number;
    };
    progres: { total: number; terjawab: number; kosong: number; ditandai: number; ringkas: string };
    belum_terjawab: { id: number; nomor: number; ditandai: boolean }[];
};

export default function Selesai({ peserta, selesai, attempt, progres, belum_terjawab }: Props) {
    const [mengirim, setMengirim] = useState(false);
    const [mengonfirmasi, setMengonfirmasi] = useState(false);
    const [sisaDetik, setSisaDetik] = useState(attempt.sisa_detik);
    const [sisaMinimal, setSisaMinimal] = useState(attempt.sisa_minimal_detik);

    useEffect(() => {
        setSisaDetik(attempt.sisa_detik);
        setSisaMinimal(attempt.sisa_minimal_detik);
    }, [attempt.id, attempt.sisa_detik, attempt.sisa_minimal_detik]);

    useEffect(() => {
        if (selesai || attempt.sisa_detik <= 0) {
            return;
        }

        const timer = window.setInterval(() => {
            setSisaDetik((v) => {
                if (v <= 1) {
                    window.clearInterval(timer);
                    router.reload();

                    return 0;
                }

                return v - 1;
            });
            setSisaMinimal((v) => Math.max(0, v - 1));
        }, 1000);

        return () => window.clearInterval(timer);
    }, [selesai, attempt.id, attempt.sisa_detik]);

    const belumBolehKumpul = sisaMinimal > 0;

    const kumpulkan = async () => {
        if (mengirim || mengonfirmasi || belumBolehKumpul) {
            return;
        }

        const judulUjian = peserta.mapel ?? peserta.ujian ?? 'Ujian';
        const subjudulUjian = [
            peserta.ujian && peserta.ujian !== judulUjian ? peserta.ujian : null,
            peserta.ruang ? `Ruang ${peserta.ruang}` : null,
        ]
            .filter(Boolean)
            .join(' · ');

        const adaKosongDialog = progres.kosong > 0;
        const adaRaguDialog = progres.ditandai > 0;
        const nomorKosong = belum_terjawab.map((b) => b.nomor);
        const ringkasanNomorKosong =
            nomorKosong.length <= 12
                ? daftarNomor(nomorKosong)
                : `${nomorKosong.slice(0, 10).join(', ')}, dan ${nomorKosong.length - 10} lainnya`;

        const catatanStatus = adaKosongDialog
            ? `<div class="swal-cbt-catatan swal-cbt-catatan--warn">Masih ada <b>${progres.kosong} soal</b> yang belum dikerjakan${nomorKosong.length > 0 ? ` (nomor ${escapeHtml(ringkasanNomorKosong)})` : ''}.</div>`
            : adaRaguDialog
              ? `<div class="swal-cbt-catatan swal-cbt-catatan--warn">Semua <b>${progres.total} soal</b> sudah dikerjakan, namun masih ada <b>${progres.ditandai} soal</b> yang ditandai ragu.</div>`
              : `<div class="swal-cbt-catatan swal-cbt-catatan--ok">Semua <b>${progres.total} soal</b> sudah dikerjakan dan tidak ada yang ditandai ragu.</div>`;

        const html = `
            <div class="swal-cbt-detail">
                <div>
                    <p class="swal-cbt-ujian">${escapeHtml(judulUjian)}</p>
                    ${subjudulUjian ? `<p class="swal-cbt-subjudul">${escapeHtml(subjudulUjian)}</p>` : ''}
                </div>
                <div class="swal-cbt-ringkasan">
                    <div class="swal-cbt-stat swal-cbt-stat--ok">
                        <span class="swal-cbt-stat-label">Sudah dikerjakan</span>
                        <span class="swal-cbt-stat-nilai">${progres.terjawab} / ${progres.total} soal</span>
                    </div>
                    <div class="swal-cbt-stat ${adaKosongDialog ? 'swal-cbt-stat--warn' : ''}">
                        <span class="swal-cbt-stat-label">Belum dikerjakan</span>
                        <span class="swal-cbt-stat-nilai">${progres.kosong} soal</span>
                    </div>
                    <div class="swal-cbt-stat ${adaRaguDialog ? 'swal-cbt-stat--warn' : ''}">
                        <span class="swal-cbt-stat-label">Ditandai ragu</span>
                        <span class="swal-cbt-stat-nilai">${progres.ditandai} soal</span>
                    </div>
                    <div class="swal-cbt-stat swal-cbt-stat--accent">
                        <span class="swal-cbt-stat-label">Sisa waktu</span>
                        <span class="swal-cbt-stat-nilai">${escapeHtml(formatSisa(sisaDetik))}</span>
                    </div>
                </div>
                ${catatanStatus}
                <p class="swal-cbt-catatan">Setelah dikumpulkan, jawaban tidak dapat diubah lagi.</p>
            </div>
        `;

        setMengonfirmasi(true);
        const lanjut = await konfirmasi({
            judul: 'Kumpulkan jawaban ujian?',
            html,
            ikon: adaKosongDialog ? 'warning' : 'question',
            labelYa: 'Ya, kumpulkan jawaban',
            labelTidak: 'Periksa kembali',
        });
        setMengonfirmasi(false);

        if (!lanjut) {
            return;
        }

        setMengirim(true);

        // Bukan `router.post` dengan `preserveScroll` dan bukan `useForm`:
        // yang dikirim tidak punya isi sama sekali, dan satu-satunya hal yang
        // perlu dijaga adalah tombolnya tidak ditekan dua kali. Endpoint-nya
        // sendiri idempotent - lihat SelesaiSiswaController::kumpulkan() -
        // jadi penjagaan di sini hanya soal tampilan.
        router.post(
            `/siswa/ujian/${peserta.peserta_id}/selesai`,
            {},
            {
                onFinish: () => setMengirim(false),
            },
        );
    };

    const crumb = [peserta.mapel, peserta.ruang].filter(Boolean).join(' · ') || peserta.ujian;

    if (selesai) {
        return (
            <KerangkaSiswa
                judul="Ujian dikumpulkan"
                tanpaKeluar
                kiri={<span className="truncate text-[12px] text-ink-2">{crumb}</span>}
                kanan={
                    attempt.kedaluwarsa ? (
                        <span className="border border-line-2 bg-warn-bg px-1.5 py-0.5 text-[11px] font-medium text-warn">
                            waktu habis
                        </span>
                    ) : (
                        <span className="border border-line-2 bg-ok-bg px-1.5 py-0.5 text-[11px] font-medium text-ok">
                            dikumpulkan {attempt.jam_kumpul}
                        </span>
                    )
                }
                aksiBawah={
                    <a
                        href="/siswa"
                        className="tombol w-full"
                    >
                        Lihat jadwal berikutnya
                    </a>
                }
            >
                <div className="grid justify-items-center gap-2.5 py-6 text-center">
                    {/* "Jawaban diterima" HANYA muncul pada attempt yang
                        benar-benar dikumpulkan. Attempt yang kehabisan waktu
                        tidak menerima apa pun, dan laman yang menulis
                        "diterima" di atasnya akan membuat siswa menduga
                        ujiannya lengkap. */}
                    {attempt.kedaluwarsa ? (
                        <span className="border border-line-2 bg-warn-bg px-1.5 py-0.5 text-[11px] font-medium text-warn">
                            waktu ujian habis
                        </span>
                    ) : (
                        <span className="border border-line-2 bg-ok-bg px-1.5 py-0.5 text-[11px] font-medium text-ok">
                            jawaban diterima
                        </span>
                    )}

                    <b className="font-display text-base text-ink">
                        {attempt.kedaluwarsa
                            ? 'Waktu ujian Anda sudah habis'
                            : 'Ujian Anda sudah dikumpulkan'}
                    </b>

                    <p className="text-[12px] leading-relaxed text-ink-2">
                        {progres.terjawab} dari {progres.total} soal terjawab. Anda dapat menutup
                        jendela ini.
                    </p>

                    {attempt.dikumpulkan && (
                        <p className="catatan">{attempt.status_label}</p>
                    )}
                </div>

                <p className="keterangan">
                    Nilai keluar setelah seluruh uraian selesai dikoreksi Guru. Anda dapat
                    memeriksanya di tab <b>Nilai</b>.
                </p>
            </KerangkaSiswa>
        );
    }

    /* ------------------------------------------------------------ Plate 26 */

    const menitSisa = Math.floor(sisaDetik / 60);
    const adaKosong = belum_terjawab.length > 0;

    // Batas waktu MINIMAL. Server tetap menegakkannya di
    // `MesinUjian::kumpulkan()`; angka ini hanya supaya tombolnya tidak
    // menawarkan sesuatu yang akan ditolak.
    const menitMinimalTersisa = Math.ceil(sisaMinimal / 60);

    return (
        <KerangkaSiswa
            judul="Selesai ujian"
            tanpaKeluar
            kiri={<span className="truncate text-[12px] text-ink-2">Selesai ujian</span>}
            kanan={
                <span className="angka border border-line-2 bg-surface-2 px-2 py-0.5 text-[12px] text-ink-2">
                    {formatSisa(sisaDetik)}
                </span>
            }
            aksiBawah={
                <div className="space-y-1.5">
                    <button
                        type="button"
                        onClick={() => {
                            void kumpulkan();
                        }}
                        // Tombol MATI, bukan disembunyikan, selama waktu
                        // minimal belum terpenuhi - alasan yang sama dengan
                        // tombol gerbang yang mati: siswa harus tahu bahwa
                        // yang menahan adalah waktu, bukan haknya.
                        disabled={mengirim || mengonfirmasi || belumBolehKumpul}
                        className="tombol tombol--pri w-full"
                    >
                        {mengirim
                            ? 'Mengumpulkan…'
                            : belumBolehKumpul
                              ? `Bisa dikumpulkan dalam ${menitMinimalTersisa} menit`
                              : 'Kumpulkan jawaban'}
                    </button>
                    <a
                        href={`/siswa/ujian/${peserta.peserta_id}/kerjakan`}
                        className="tombol w-full"
                    >
                        Kembali mengerjakan
                    </a>
                </div>
            }
        >
            <section className="daftar grid grid-cols-4 overflow-hidden">
                <SelAngka label="Terjawab" nilai={String(progres.terjawab)} nada="ok" />
                <SelAngka
                    label="Kosong"
                    nilai={String(progres.kosong)}
                    nada={adaKosong ? 'warn' : undefined}
                />
                <SelAngka label="Ditandai" nilai={String(progres.ditandai)} />
                <SelAngka label="Sisa" nilai={`${menitSisa}′`} />
            </section>

            {/* Alasan tombolnya mati, ditulis di sini - lihat catatan yang
                sama pada tombol gerbang: tombol mati tanpa kalimat membuat
                siswa menduga aplikasinya rusak. */}
            {belumBolehKumpul && (
                <Peringatan>
                    Ujian ini punya <b>waktu minimal {attempt.minimal} menit</b>. Anda masih
                    mengerjakan, jadi jawaban belum bisa dikumpulkan. Periksa kembali jawaban
                    Anda - tombol Kumpulkan aktif dalam {menitMinimalTersisa} menit.
                </Peringatan>
            )}

            {adaKosong && (
                <Peringatan>
                    {/* Nomornya disebut SATU PER SATU, bukan dihitung. Plate 26
                        menulis alasan bentuknya: siswa yang tahu soal mana yang
                        kosong bisa langsung menuju ke sana. */}
                    Soal{' '}
                    {daftarNomor(belum_terjawab.map((b) => b.nomor))} belum terjawab. Setelah
                    dikumpulkan, jawaban tidak dapat diubah lagi.
                </Peringatan>
            )}

            {adaKosong && (
                <section className="daftar overflow-hidden">
                    <header className="daftar-kepala">
                        <h2>Nomor yang belum terjawab</h2>
                    </header>

                    <div className="grid grid-cols-5 gap-1.5 p-3">
                        {belum_terjawab.map((b) => (
                            // Diketuk, dan pindah ke butirnya. Deretan angka
                            // yang hanya bisa dilihat berarti memberi siswa
                            // daftar pekerjaan yang tidak bisa ia kerjakan.
                            <a
                                key={b.id}
                                href={`/siswa/ujian/${peserta.peserta_id}/kerjakan`}
                                className={
                                    'angka grid min-h-[2.75rem] place-items-center border text-sm ' +
                                    (b.ditandai
                                        ? 'border-warn bg-warn-bg text-warn'
                                        : 'border-line-2 bg-surface text-ink')
                                }
                            >
                                {b.nomor}
                            </a>
                        ))}
                    </div>
                </section>
            )}
        </KerangkaSiswa>
    );
}

/** Satu sel angka di papan ringkas. Label di atas, angkanya besar. */
function SelAngka({
    label,
    nilai,
    nada,
}: {
    label: string;
    nilai: string;
    nada?: 'ok' | 'warn';
}) {
    const warna = nada ? { ok: 'text-ok', warn: 'text-warn' }[nada] : 'text-ink';

    return (
        <div className="min-w-0 border-r border-line px-2 py-2 text-center last:border-r-0">
            <b className={'angka-hitung block text-[17px] leading-none ' + warna}>{nilai}</b>
            <span className="mt-1 block truncate text-[11px] text-ink-2">{label}</span>
        </div>
    );
}

/** "15", "15 dan 28", "15, 28, dan 39" - kalimat yang bisa dibaca. */
function daftarNomor(nomor: number[]): string {
    if (nomor.length === 1) {
        return String(nomor[0]);
    }

    return nomor.slice(0, -1).join(', ') + ' dan ' + nomor[nomor.length - 1];
}

/** `mm:ss` atau `h:mm:ss`. */
function formatSisa(detik: number): string {
    const j = Math.floor(detik / 3600);
    const m = Math.floor((detik % 3600) / 60);
    const d = detik % 60;

    const dua = (n: number) => String(n).padStart(2, '0');

    return j > 0 ? `${j}:${dua(m)}:${dua(d)}` : `${dua(m)}:${dua(d)}`;
}
