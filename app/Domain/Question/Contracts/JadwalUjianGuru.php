<?php

namespace App\Domain\Question\Contracts;

/**
 * Kontrak jadwal ujian & kesiapan paket soal untuk beranda Guru.
 *
 * Berada di modul Question agar DashboardGuruController dapat membacanya
 * tanpa mengimpor model milik modul Exam atau Event (menjaga DomainBoundaries).
 */
interface JadwalUjianGuru
{
    /**
     * Daftar jadwal ujian mapel yang diampu Guru pada event aktif/mendatang,
     * beserta status ketersediaan soal dan paket soalnya.
     *
     * @return array<int, array{
     *     event_id: int,
     *     event_nama: string,
     *     event_status: string,
     *     event_status_label: string,
     *     event_mulai: ?string,
     *     event_selesai: ?string,
     *     mapel_id: int,
     *     mapel_nama: string,
     *     sesi: array<int, array{
     *         id: int,
     *         label: string,
     *         mulai: ?string,
     *         selesai: ?string,
     *         mulai_iso: ?string,
     *         durasi_menit: int,
     *         susulan: bool,
     *         status: string,
     *     }>,
     *     jumlah_soal_bank: int,
     *     jumlah_paket: int,
     *     paket_terpasang: ?array{id: int, nama: string, status: string, butir: int},
     *     kesiapan: array{
     *         kode: 'siap'|'belum_ada_soal'|'belum_ada_paket'|'paket_belum_selesai'|'belum_dipasang',
     *         nada: 'ok'|'warn'|'bad',
     *         pesan: string,
     *         aksi_label: string,
     *         aksi_href: string,
     *     },
     * }>
     */
    public function daftarUntukGuru(int $teacherId, int $schoolId): array;
}
