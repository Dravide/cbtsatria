import { Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Chip, Field, Inbox, kelasInput, Kotak, Tombol, TombolTautan } from '@/Components/ui';

type DokumenItem = {
    jenis: string;
    judul: string;
    ringkasan: string;
    meta: string;
};

type SesiItem = {
    id: number;
    label: string;
    mapel: string;
    hari_tanggal: string;
    waktu: string;
    susulan: boolean;
    ruang_count: number;
    pengawas_count: number;
};

type EventItem = {
    id: number;
    kode: string;
    nama: string;
    status: string;
    sesi: SesiItem[];
};

type Props = {
    sekolah: string;
    dokumen: DokumenItem[];
    events: EventItem[];
    event_aktif_id: number | null;
};

export default function Unduhan({ sekolah, dokumen, events, event_aktif_id }: Props) {
    const [monokrom, setMonokrom] = useState(false);

    const awalEventId =
        events.find((e) => e.id === event_aktif_id)?.id ?? events[0]?.id;
    const [eventId, setEventId] = useState<string>(() =>
        awalEventId !== undefined ? String(awalEventId) : '',
    );
    const [sesiId, setSesiId] = useState<string>('');

    const eventDipilih = events.find((e) => String(e.id) === eventId) ?? null;

    useEffect(() => {
        setSesiId('');
    }, [eventId]);

    const sesiDipilih =
        eventDipilih?.sesi.find((s) => String(s.id) === sesiId) ?? null;

    const totalPengawasEvent =
        eventDipilih?.sesi.reduce((acc, s) => acc + s.pengawas_count, 0) ?? 0;

    const parameterDaftarHadir = new URLSearchParams();
    if (eventDipilih) {
        parameterDaftarHadir.set('event_id', String(eventDipilih.id));
    }
    if (sesiDipilih) {
        parameterDaftarHadir.set('sesi_id', String(sesiDipilih.id));
    }
    if (monokrom) {
        parameterDaftarHadir.set('monokrom', '1');
    }
    const hrefDaftarHadir = `/admin/unduhan/daftar-hadir-pengawas/pdf?${parameterDaftarHadir.toString()}`;

    return (
        <AdminLayout
            judul="Pusat Unduhan Dokumen"
            breadcrumb={`/admin · Pengaturan Sistem · Unduhan · ${sekolah}`}
            aksi={
                <div className="flex items-center gap-2">
                    <Tombol
                        nada={monokrom ? 'pri' : 'sek'}
                        onClick={() => setMonokrom((v) => !v)}
                    >
                        {monokrom ? 'Mode PDF: Monokrom (Hemat Tinta)' : 'Mode PDF: Berwarna Tema'}
                    </Tombol>
                </div>
            }
        >
            <Head title="Unduhan Dokumen" />

            <div className="grid gap-4 md:grid-cols-2">
                {dokumen.map((d) => {
                    const href = monokrom
                        ? `/admin/unduhan/${d.jenis}/pdf?monokrom=1`
                        : `/admin/unduhan/${d.jenis}/pdf`;

                    return (
                        <Kotak key={d.jenis} judul={d.judul}>
                            <div className="flex h-full flex-col justify-between gap-4">
                                <div>
                                    <div className="mb-2 flex flex-wrap items-center gap-2">
                                        <Chip nada="info">PDF · A4 Portrait</Chip>
                                        <span className="font-mono text-[11px] text-ink-3">
                                            {d.meta}
                                        </span>
                                    </div>
                                    <p className="text-xs leading-relaxed text-ink-2">
                                        {d.ringkasan}
                                    </p>
                                </div>

                                <div className="flex flex-wrap items-center justify-end gap-2 border-t border-line pt-3">
                                    <TombolTautan href={href}>
                                        Unduh / Cetak PDF
                                    </TombolTautan>
                                </div>
                            </div>
                        </Kotak>
                    );
                })}
            </div>

            <div className="mt-4">
                <Kotak judul="Daftar Hadir Pengawas (Per Sesi)">
                    <div className="space-y-4">
                        <div>
                            <div className="mb-2 flex flex-wrap items-center gap-2">
                                <Chip nada="info">PDF · A4 Portrait · Per Sesi</Chip>
                                <span className="font-mono text-[11px] text-ink-3">
                                    No | Nama | Ruang | Kelas | Kehadiran | Tanda Tangan
                                </span>
                            </div>
                            <p className="text-xs leading-relaxed text-ink-2">
                                Lembar daftar hadir pengawas ruang per sesi ujian (khusus ruang
                                reguler; Media Center dan Lab dikecualikan). Memuat kode ruang,
                                lokasi kelas ruangan, rekap jumlah siswa hadir dan tidak hadir di
                                ruang tersebut, serta tanda tangan digital pengawas dari berita
                                acara.
                            </p>
                        </div>

                        {events.length === 0 ? (
                            <p className="rounded-wf border border-line bg-surface-2 px-3 py-2.5 text-xs text-ink-2">
                                Belum ada event ujian pada sekolah ini. Buat event dan jadwalkan
                                sesi serta pengawas terlebih dahulu.
                            </p>
                        ) : (
                            <>
                                <div className="grid gap-3 md:grid-cols-2">
                                    <Field label="Pilih Event Ujian">
                                        <select
                                            value={eventId}
                                            onChange={(e) => setEventId(e.target.value)}
                                            className={kelasInput}
                                        >
                                            {events.map((ev) => (
                                                <option key={ev.id} value={String(ev.id)}>
                                                    {ev.nama} ({ev.kode})
                                                </option>
                                            ))}
                                        </select>
                                    </Field>

                                    <Field
                                        label="Filter Sesi"
                                        petunjuk={
                                            eventDipilih
                                                ? `${eventDipilih.sesi.length} sesi · ${totalPengawasEvent} penugasan pengawas aktif`
                                                : undefined
                                        }
                                    >
                                        <select
                                            value={sesiId}
                                            onChange={(e) => setSesiId(e.target.value)}
                                            disabled={!eventDipilih || eventDipilih.sesi.length === 0}
                                            className={kelasInput}
                                        >
                                            <option value="">
                                                {eventDipilih && eventDipilih.sesi.length > 0
                                                    ? `Semua sesi (${eventDipilih.sesi.length} sesi)`
                                                    : 'Belum ada sesi'}
                                            </option>
                                            {eventDipilih?.sesi.map((s) => (
                                                <option key={s.id} value={String(s.id)}>
                                                    {s.label}
                                                    {s.susulan ? ' (Susulan)' : ''} · {s.mapel} ·{' '}
                                                    {s.hari_tanggal} ({s.waktu}) — {s.pengawas_count}{' '}
                                                    pengawas
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3">
                                    <span className="text-xs text-ink-2">
                                        {sesiDipilih
                                            ? `Mencetak ${sesiDipilih.label} (${sesiDipilih.mapel}) · ${sesiDipilih.pengawas_count} pengawas`
                                            : eventDipilih
                                              ? `Mencetak semua sesi (${eventDipilih.sesi.length} sesi · ${totalPengawasEvent} pengawas)`
                                              : null}
                                    </span>

                                    {eventDipilih && eventDipilih.sesi.length > 0 ? (
                                        <TombolTautan href={hrefDaftarHadir} nada="pri">
                                            Unduh / Cetak Daftar Hadir PDF
                                        </TombolTautan>
                                    ) : (
                                        <Tombol disabled>
                                            Belum ada sesi untuk dicetak
                                        </Tombol>
                                    )}
                                </div>
                            </>
                        )}
                    </div>
                </Kotak>
            </div>

            <div className="mt-4">
                <Inbox>
                    Nama dan NIP Kepala Sekolah pada QR tanda tangan diambil dari{' '}
                    <strong>Pengaturan Sekolah → Penandatangan dokumen cetak</strong>. Gunakan mode{' '}
                    <strong>Monokrom (Hemat Tinta)</strong> bila dokumen akan dicetak dalam jumlah
                    banyak.
                </Inbox>
            </div>
        </AdminLayout>
    );
}
