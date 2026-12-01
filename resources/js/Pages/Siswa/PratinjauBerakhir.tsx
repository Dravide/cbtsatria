import KerangkaSiswa from '@/Layouts/KerangkaSiswa';

export default function PratinjauBerakhir({
    alasan,
    berakhir_pada,
}: {
    alasan: string;
    berakhir_pada: string | null;
}) {
    return (
        <KerangkaSiswa
            judul="Sesi Pratinjau Berakhir"
            tanpaKeluar
            kiri={<span className="text-[12px] font-medium text-ink">Pratinjau laman siswa</span>}
            kanan={
                <span className="border border-line-2 bg-bad-bg px-1.5 py-0.5 text-[11px] font-medium text-bad">
                    nonaktif
                </span>
            }
        >
            <div className="py-8">
                <section className="daftar overflow-hidden">
                    <header className="daftar-kepala">
                        <h2 className="text-bad">Sesi Pratinjau Berakhir</h2>
                    </header>

                    <div className="space-y-2.5 p-4">
                        <p className="text-[13px] font-medium text-ink">
                            Tautan pratinjau soal ini sudah tidak berlaku.
                        </p>
                        <p className="text-[12px] leading-relaxed text-ink-2">{alasan}</p>
                        {berakhir_pada && (
                            <p className="catatan">
                                Berakhir pada: <b className="angka text-ink">{berakhir_pada}</b>
                            </p>
                        )}
                        <p className="catatan">
                            Minta Admin membuat tautan pratinjau sementara baru dari menu Bank Soal
                            bila pengujian masih diperlukan.
                        </p>
                    </div>
                </section>
            </div>
        </KerangkaSiswa>
    );
}
