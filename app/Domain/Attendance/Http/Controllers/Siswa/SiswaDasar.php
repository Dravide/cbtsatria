<?php

namespace App\Domain\Attendance\Http\Controllers\Siswa;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\JendelaLuang;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Services\NomorKursi;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * @param  array{tingkat: string, jumlah_soal: ?int, paket: ?string}|null  $infoSoal
     * @return array<string, mixed>
     */
    protected function ringkasPeserta(ExamParticipant $peserta, ?array $infoSoal = null): array
    {
        $ujian = $peserta->exam;
        $sesi = $peserta->session;
        $ruang = $peserta->room;
        $mulaiEfektif = $ruang?->bukaEfektif($sesi) ?? $sesi?->access_opens_at;
        $akhirEfektif = $ruang?->akhirEfektif($sesi) ?? $sesi?->hard_end_at;

        $data = [
            'peserta_id' => $peserta->id,
            'ujian' => $ujian?->title,
            'mapel' => $ujian?->subject?->name,
            'event' => $ujian?->event?->name,
            'durasi' => $sesi?->durasiMenit(),
            'sesi' => $sesi?->label(),
            'tanggal' => $mulaiEfektif?->format('d M Y'),
            'jam' => ($mulaiEfektif === null || $akhirEfektif === null)
                ? null
                : $mulaiEfektif->format('H:i').'–'.$akhirEfektif->format('H:i'),
            'mulai' => $mulaiEfektif?->toIso8601String(),
            'berakhir' => $akhirEfektif?->toIso8601String(),
            'ruang' => $ruang?->eventRoom?->room?->code,
            'ruang_nama' => $ruang?->eventRoom?->room?->name,
            'kursi' => $this->nomorKursi($peserta),
        ];

        if ($infoSoal !== null) {
            $data['tingkat'] = $infoSoal['tingkat'];
            $data['jumlah_soal'] = $infoSoal['jumlah_soal'];
            $data['paket'] = $infoSoal['paket'];
        }

        return $data;
    }

    /**
     * Ringkasan tingkat soal, jumlah butir, dan nama paket untuk tiap penempatan.
     *
     * Mengikuti penyaringan `MesinUjian::soalUntukAttempt()` agar jumlah soal dan
     * tingkat yang tampil di jadwal maupun gerbang sama dengan soal yang benar-benar
     * dikerjakan siswa.
     *
     * @param  Collection<int, ExamParticipant>  $penempatan
     * @return array<int, array{tingkat: string, jumlah_soal: ?int, paket: ?string}>
     */
    protected function infoSoalPenempatan(Collection $penempatan): array
    {
        if ($penempatan->isEmpty()) {
            return [];
        }

        EloquentCollection::make($penempatan->all())->loadMissing([
            'pesertaEvent.kelas:id,name,grade_level',
            'exam.subject:id,name,grade_level',
            'exam.classes.kelas:id,grade_level',
        ]);

        $examIds = $penempatan->pluck('exam_id')->filter()->unique()->values();
        $eventIds = $penempatan->map(fn (ExamParticipant $p) => $p->exam?->event_id)->filter()->unique()->values();

        $barisSoal = $examIds->isEmpty()
            ? collect()
            : DB::table('exam_questions')
                ->whereIn('exam_id', $examIds)
                ->selectRaw('exam_id, question_package_id, grade_level, COUNT(*) as jumlah')
                ->groupBy('exam_id', 'question_package_id', 'grade_level')
                ->get()
                ->groupBy('exam_id');

        $barisEventMapel = $eventIds->isEmpty()
            ? collect()
            : DB::table('event_subjects')
                ->join('subjects', 'subjects.id', '=', 'event_subjects.subject_id')
                ->whereIn('event_subjects.event_id', $eventIds)
                ->whereNotNull('event_subjects.question_package_id')
                ->select(
                    'event_subjects.event_id',
                    'subjects.id as subject_id',
                    'subjects.name as subject_name',
                    'subjects.grade_level',
                    'event_subjects.question_package_id',
                )
                ->get()
                ->groupBy('event_id');

        $packageIds = collect()
            ->merge($penempatan->map(fn (ExamParticipant $p) => $p->exam?->question_package_id))
            ->merge($barisSoal->flatten(1)->pluck('question_package_id'))
            ->merge($barisEventMapel->flatten(1)->pluck('question_package_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $paketInfo = $packageIds->isEmpty()
            ? collect()
            : DB::table('question_packages')
                ->whereIn('id', $packageIds)
                ->get(['id', 'name', 'grade_level'])
                ->keyBy('id');

        $butirPaketJumlah = $packageIds->isEmpty()
            ? collect()
            : DB::table('question_package_items')
                ->whereIn('question_package_id', $packageIds)
                ->selectRaw('question_package_id, COUNT(*) as jumlah')
                ->groupBy('question_package_id')
                ->pluck('jumlah', 'question_package_id');

        $hasil = [];

        foreach ($penempatan as $p) {
            $ujian = $p->exam;
            $tingkatSiswa = blank($p->pesertaEvent?->kelas?->grade_level)
                ? null
                : trim((string) $p->pesertaEvent->kelas->grade_level);

            $soalExam = $barisSoal->get($p->exam_id, collect());
            $mapelEvent = $ujian !== null ? $barisEventMapel->get($ujian->event_id, collect()) : collect();

            $paketEventTingkat = null;
            if ($tingkatSiswa !== null && $ujian?->subject !== null) {
                $paketEventTingkat = $mapelEvent->first(
                    fn ($row) => $row->subject_name === $ujian->subject->name
                        && ! blank($row->grade_level)
                        && trim((string) $row->grade_level) === $tingkatSiswa,
                );
            }

            if ($paketEventTingkat === null && $ujian?->subject_id !== null) {
                $paketEventTingkat = $mapelEvent->first(
                    fn ($row) => (int) $row->subject_id === (int) $ujian->subject_id,
                );
            }

            if ($tingkatSiswa !== null) {
                $cocok = $soalExam
                    ->filter(fn ($q) => ! blank($q->grade_level) && trim((string) $q->grade_level) === $tingkatSiswa)
                    ->values();

                if ($cocok->isEmpty() && $paketEventTingkat !== null) {
                    $cocok = $soalExam
                        ->where('question_package_id', (int) $paketEventTingkat->question_package_id)
                        ->values();
                }

                if ($cocok->isNotEmpty()) {
                    $terpilih = $cocok;
                } elseif (
                    $soalExam->pluck('question_package_id')->filter()->unique()->count() > 1
                    && $ujian?->question_package_id !== null
                ) {
                    $terpilih = $soalExam
                        ->where('question_package_id', (int) $ujian->question_package_id)
                        ->values();
                } else {
                    $terpilih = $soalExam->values();
                }
            } elseif (
                $soalExam->pluck('question_package_id')->filter()->unique()->count() > 1
                && $ujian?->question_package_id !== null
            ) {
                $terpilih = $soalExam
                    ->where('question_package_id', (int) $ujian->question_package_id)
                    ->values();
            } else {
                $terpilih = $soalExam->values();
            }

            $paketIdFallback = $paketEventTingkat !== null
                ? (int) $paketEventTingkat->question_package_id
                : ($ujian?->question_package_id !== null ? (int) $ujian->question_package_id : null);

            $paketIdsTerpilih = $terpilih
                ->pluck('question_package_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($paketIdsTerpilih->isEmpty() && $paketIdFallback !== null) {
                $paketIdsTerpilih = collect([$paketIdFallback]);
            }

            $jumlahSoal = null;
            if ($terpilih->isNotEmpty()) {
                $jumlahSoal = (int) $terpilih->sum('jumlah');
            } elseif ($paketIdFallback !== null && $paketInfo->has($paketIdFallback)) {
                $jumlahSoal = (int) ($butirPaketJumlah->get($paketIdFallback) ?? 0);
            }

            $paketNama = $paketIdsTerpilih->count() === 1 && $paketInfo->has($paketIdsTerpilih->first())
                ? $paketInfo->get($paketIdsTerpilih->first())->name
                : null;

            $tingkatList = $terpilih
                ->pluck('grade_level')
                ->map(fn ($t) => blank($t) ? null : trim((string) $t))
                ->filter()
                ->unique()
                ->values();

            if ($tingkatList->isEmpty()) {
                $tingkatList = $paketIdsTerpilih
                    ->map(fn (int $id) => $paketInfo->get($id)?->grade_level)
                    ->map(fn ($t) => blank($t) ? null : trim((string) $t))
                    ->filter()
                    ->unique()
                    ->values();
            }

            if ($tingkatList->isEmpty() && ! blank($ujian?->subject?->grade_level)) {
                $tingkatList = collect([trim((string) $ujian->subject->grade_level)]);
            }

            if ($tingkatList->isEmpty() && $ujian !== null) {
                $tingkatList = collect($ujian->tingkatSasaran())
                    ->map(fn ($t) => blank($t) ? null : trim((string) $t))
                    ->filter()
                    ->unique()
                    ->values();
            }

            $tingkatArray = $tingkatList->sort(SORT_NATURAL)->values()->all();

            $hasil[$p->id] = [
                'tingkat' => $this->formatTingkatSoal($tingkatArray),
                'jumlah_soal' => $jumlahSoal,
                'paket' => $paketNama,
            ];
        }

        return $hasil;
    }

    /** @param array<int, string> $tingkatList */
    private function formatTingkatSoal(array $tingkatList): string
    {
        if ($tingkatList === []) {
            return 'Semua tingkat';
        }

        if (count($tingkatList) === 1 && str_starts_with(mb_strtolower($tingkatList[0]), 'tingkat')) {
            return $tingkatList[0];
        }

        return 'Tingkat '.implode(', ', $tingkatList);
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
