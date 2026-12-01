<?php

namespace App\Domain\Attendance\Http\Controllers\Siswa;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\JendelaLuang;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Services\NomorKursi;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Dasar seluruh laman siswa - siapa yang boleh melihat apa.
 *
 * ---------------------------------------------------------------------
 * Kepemilikan baris diperiksa di SATU tempat, dan jawabannya 404
 * ---------------------------------------------------------------------
 * Setiap rute siswa memuat `{peserta}` - id `exam_participants`. Model itu
 * di-bind implisit dan sudah tersaring tenant, tetapi ia TIDAK tersaring
 * per-siswa: `exam_participants` milik seluruh sekolah terlihat oleh siapa
 * pun yang punya konteks sekolahnya, dan seluruh siswa satu sekolah
 * konteksnya sama.
 *
 * Karena itu satu pemeriksaan tambahan diperlukan di setiap laman, dan
 * menuliskannya di enam controller berarti enam tempat yang bisa lupa.
 * Yang dipakai di sini adalah pola yang sama dengan KonteksRuang: barisnya
 * dicari LEWAT kepemilikan itu sendiri, sehingga penempatan milik anak lain
 * tampak TIDAK ADA.
 *
 * Jawabannya 404, bukan 403. 403 pada laman ini akan memberi tahu seorang
 * siswa bahwa id penempatan tertentu benar-benar ada - dan daftar id yang
 * ada adalah separuh pekerjaan untuk menebak yang lain.
 *
 * ---------------------------------------------------------------------
 * Attempt TERAKHIR, bukan attempt berjalan
 * ---------------------------------------------------------------------
 * Hampir setiap laman di sini menanyakan "apa yang terakhir terjadi pada
 * pengerjaan anak ini", dan jawabannya harus tetap ada SESUDAH ujiannya
 * selesai - plate 27 dan 26 menggambar keadaan sesudah dikumpulkan, dan
 * plate 25 menggambar yang terkunci. Helper ini karena itu mengembalikan
 * attempt bernomor terbesar, apa pun statusnya, dan yang memutuskan apa
 * artinya adalah laman masing-masing.
 */
abstract class SiswaDasar
{
    /**
     * Penempatan milik siswa yang sedang masuk, atau 404.
     */
    protected function milikSaya(ExamParticipant $peserta): ExamParticipant
    {
        if ((int) $peserta->student_id !== (int) auth()->id()) {
            abort(404);
        }

        return $peserta;
    }

    /** Attempt terakhir pada satu penempatan, bila ada. */
    protected function attemptTerakhir(ExamParticipant $peserta): ?ExamAttempt
    {
        return ExamAttempt::query()
            ->where('exam_participant_id', $peserta->id)
            ->orderByDesc('attempt_number')
            ->first();
    }

    /**
     * Nomor kursi siswa di ruangnya.
     *
     * Dihitung dari urutan penempatan di ruang itu, dan BUKAN dari kolom -
     * tabelnya memang tidak punya kolom kursi. Aturan urutannya ada di
     * `NomorKursi`, dan itu SATU aturan yang sama dengan yang dipakai daftar
     * hadir pengawas, denah, dan tablo.
     *
     * Sebelum 2026-11-09 method ini mengurutkan sendiri dengan `orderBy('id')`
     * sambil menyatakan di docblock-nya bahwa urutannya sama dengan papan
     * pengawas. Itu tidak benar - papan pengawas mengurutkan dengan abjad
     * nama - sehingga nomor di ponsel anak bisa berbeda dari nomor yang
     * dibacakan pengawas di ruang yang sama.
     *
     * @return int|null Null bila siswa ini belum ditempatkan di ruang mana pun.
     */
    protected function nomorKursi(ExamParticipant $peserta): ?int
    {
        return app(NomorKursi::class)->satu($peserta);
    }

    /** @return array<string, mixed> */
    protected function ringkasPeserta(ExamParticipant $peserta): array
    {
        $ujian = $peserta->exam;
        $sesi = $peserta->session;
        $ruang = $peserta->room;

        return [
            'peserta_id' => $peserta->id,
            'ujian' => $ujian?->title,
            'mapel' => $ujian?->subject?->name,
            'durasi' => $sesi?->durasiMenit(),
            'sesi' => $sesi?->label(),
            'mulai' => ($ruang?->bukaEfektif($sesi) ?? $sesi?->access_opens_at)?->toIso8601String(),
            'berakhir' => ($ruang?->akhirEfektif($sesi) ?? $sesi?->hard_end_at)?->toIso8601String(),
            'ruang' => $ruang?->eventRoom?->room?->code,
            'ruang_nama' => $ruang?->eventRoom?->room?->name,
            'kursi' => $this->nomorKursi($peserta),
        ];
    }

    /** Identitas peramban yang dikirim setiap laman siswa. */
    protected function peramban(Request $request): array
    {
        return [
            'ip' => $request->ip(),
        ];
    }

    /**
     * Apakah tab "Main" di tabbar harus muncul di laman ini.
     *
     * ---------------------------------------------------------------------
     * Sejak 2026-11-15 jawabannya HAMPIR SELALU ya
     * ---------------------------------------------------------------------
     * Aturannya kini satu saja: tab ini disembunyikan bila siswa sedang
     * mengerjakan ujian. Siswa tanpa ujian, siswa di sela ujian, dan siswa
     * yang baru mengumpulkan ujian terakhirnya semuanya melihatnya - lihat
     * `JendelaLuang` tentang mengapa syarat "ada ujian berikutnya" dibuang.
     *
     * ---------------------------------------------------------------------
     * Mengapa boolean, bukan seluruh jendelanya
     * ---------------------------------------------------------------------
     * Tabbar hanya perlu tahu AKAN ADA atau TIDAK. Mengirim jam berakhirnya
     * ke setiap laman berarti setiap laman siswa ikut membawa data yang hanya
     * dibaca satu laman.
     *
     * ---------------------------------------------------------------------
     * Dipanggil per laman, bukan dari shared props
     * ---------------------------------------------------------------------
     * `HandleInertiaRequests` mengirim props ke SETIAP permintaan, termasuk
     * laman pengerjaan - yang justru paling sensitif terhadap kueri
     * tambahan, karena denyutnya berjalan selama ujian. Memeriksa jendela di
     * sana berarti setiap ketukan denyut membayar kueri yang jawabannya
     * tidak dipakai siapa pun: laman itu tidak punya tabbar.
     */
    protected function luangTerbuka(Request $request): bool
    {
        return app(JendelaLuang::class)->untukSiswa(
            $this->penempatan($request->user()->id),
            now(),
        ) !== null;
    }

    /**
     * Penempatan milik siswa ini, lengkap dengan sesi dan kelasnya.
     *
     * ---------------------------------------------------------------------
     * Dipakai DUA laman, jadi tinggal di sini
     * ---------------------------------------------------------------------
     * `/siswa/luang` dan `/siswa/luang/lomba` menanyakan pertanyaan yang sama
     * persis - "jendelanya terbuka atau tidak" - dan jawabannya bergantung
     * pada daftar penempatan yang sama. Fungsi yang disalin ke dua controller
     * adalah fungsi yang suatu hari berbeda; yang satu akan menambah saringan
     * dan yang lain tidak.
     *
     * Disaring dua kali dan itu disengaja: `student_id` menjawab "milik
     * siapa", `EventStatus::tampilKeSiswa()` menjawab "masih relevan atau
     * tidak". Tanpa yang kedua, anak yang eventnya sudah diarsipkan masih
     * bisa membuka permainan dari event tahun lalu - dan jeda setahun lalu
     * bukan jeda.
     *
     * @return Collection<int, ExamParticipant>
     */
    protected function penempatan(int $studentId): Collection
    {
        return ExamParticipant::query()
            ->where('student_id', $studentId)
            ->whereHas('exam.event', fn ($q) => $q->whereIn(
                'status',
                array_map(fn (EventStatus $s) => $s->value, EventStatus::tampilKeSiswa()),
            ))
            ->with([
                'session',
                'exam.subject:id,name',
                'pesertaEvent.kelas:id,name',
            ])
            ->get();
    }
}
