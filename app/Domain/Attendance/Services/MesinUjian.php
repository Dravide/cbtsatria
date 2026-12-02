<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Contracts\PenilaiPengerjaan;
use App\Domain\Attendance\Models\AttemptQuestion;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\TokenSesi;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\Support\PengaturanBawaan;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membuat dan menutup attempt - PRD §11.1-§11.8, plate 21-27.
 *
 * ---------------------------------------------------------------------
 * Mengapa mesin ujian hidup di modul Attendance, bukan di Exam
 * ---------------------------------------------------------------------
 * Arah impor modul di aplikasi ini satu arah: Attendance menunjuk Exam,
 * Exam tidak pernah menunjuk Attendance (`DomainBoundariesTest`). Mesin
 * ujian menulis `attempt_questions` dan `student_answers` - dua tabel
 * Attendance - sambil membaca `ExamParticipant`, `ExamQuestion`, dan
 * `ExamSession`. Kalau ia ditulis di modul Exam, ia akan mengimpor model
 * Attendance dan arahnya berbalik, lingkaran modulnya terjadi, dan seluruh
 * peta ketergantungan berhenti menjelaskan apa pun.
 *
 * Yang membuat penempatan ini masuk akal, bukan sekadar menghindari
 * pelanggaran: attempt memang KELANJUTAN presensi. Gerbang presensi-lah yang
 * membuka pintunya (`StatusPresensi::membukaGerbang()`), dan kolom
 * `last_heartbeat_at` yang diisi mesin ini adalah yang dibaca papan
 * monitoring ruang. Fase 6 sudah membaca tabel ini dari sini; Fase 7 mulai
 * menulisnya, di tempat yang sama.
 *
 * ---------------------------------------------------------------------
 * `deadline_at` dihitung di sini, dan hanya di sini
 * ---------------------------------------------------------------------
 * PRD §11.5 menetapkannya sebagai rumus, bukan sebagai preferensi:
 *
 *   deadline_at = MIN(started_at + duration, hard_end_at)
 *
 * Dua batas yang berbeda dan tidak boleh disatukan: durasi ujian bisa
 * 90 menit sementara sesinya hanya menyisakan 40 menit. Yang berlaku adalah
 * yang lebih dulu, dan menyimpan hasil MIN-nya (bukan kedua komponennya
 * secara terpisah lalu menghitungnya lagi di klien) adalah yang membuat jam
 * perangkat siswa tidak pernah menentukan waktu akhir ujian.
 *
 * ---------------------------------------------------------------------
 * Pembuatan attempt mengunci barisnya
 * ---------------------------------------------------------------------
 * Dua ketukan pada tombol "Mulai" yang berjarak 200 ms - hal biasa di
 * ponsel dengan sinyal buruk - akan membuat dua attempt kalau tidak dikunci.
 * `lockForUpdate()` pada baris peserta, di dalam satu transaksi, membuat
 * ketukan kedua menunggu lalu menemukan attempt yang sudah ada.
 *
 * ---------------------------------------------------------------------
 * Snapshot dibaca lewat `ExamQuestion`, urutannya ditulis ke attempt_questions
 * ---------------------------------------------------------------------
 * `exam_questions` adalah snapshot yang dibekukan Fase 4 - isinya tidak
 * berubah, dan karena itu aman dibaca berkali-kali. Yang PER ATTEMPT adalah
 * urutan, dan itulah yang ditulis di sini. Soal yang dikirim ke siswa tetap
 * lewat `untukSiswa()`, satu-satunya bentuk yang membuang kunci - lihat
 * docblock ExamQuestion.
 */
class MesinUjian
{
    public function __construct(
        private readonly KelayakanUjian $kelayakan,
        private readonly TokenSesi $token,
        private readonly PenilaiPengerjaan $penilai,
    ) {}

    /**
     * Mulai attempt baru, atau lanjutkan yang sedang berjalan.
     *
     * Mengembalikan attempt yang berlaku untuk siswa ini SESUDAH syaratnya
     * diperiksa ulang - PRD §10.8: "Validasi dilakukan kembali pada endpoint
     * start exam." Pemeriksaan di laman gerbang sudah terjadi, tetapi
     * jendela sesi bisa menutup di antara keduanya.
     *
     * @param  string|null  $kodeToken  Token yang diketik siswa, bila ada.
     */
    public function mulai(ExamParticipant $peserta, ?string $kodeToken = null): ExamAttempt
    {
        $peserta->loadMissing([
            'exam.subject:id,name,grade_level',
            'session.exam.subject:id,name,grade_level',
            'room:id,event_room_id,wave_number,access_opens_at,hard_end_at',
            'pesertaEvent.kelas:id,grade_level',
        ]);

        $layak = $this->kelayakan->periksa($peserta);

        if (! $layak->boleh) {
            throw ValidationException::withMessages(['gerbang' => $layak->alasan]);
        }

        // Syarat 9 - token. Diperiksa di sini, bukan di gerbang: token adalah
        // kredensial yang diketik SAAT memulai, dan laman gerbang yang
        // menolak karena token salah sebelum siswa sempat mengetiknya adalah
        // laman yang tidak bisa dipakai. Bisa dimatikan dari /admin/pengaturan.
        if ($this->wajibToken($peserta)) {
            $this->periksaToken($peserta->session, $kodeToken);
        }

        return DB::transaction(function () use ($peserta) {
            // Baris peserta yang terkunci: dua permintaan bersamaan
            // berbaris di sini, bukan di tempat lain.
            $terkunci = ExamParticipant::query()
                ->whereKey($peserta->id)
                ->lockForUpdate()
                ->firstOrFail();

            $berjalan = $this->kelayakan->attemptBerjalan($terkunci);

            if ($berjalan !== null) {
                // PRD §11.6: satu attempt aktif per peserta. Yang kedua
                // kembali ke yang pertama, bukan membuat yang baru.
                return $berjalan;
            }

            // Teruskan relasi read-only yang sudah dimuat sebelum transaksi agar
            // transaksi terkunci tidak perlu melakukan query relasi tambahan.
            foreach (['exam', 'session', 'room', 'pesertaEvent'] as $relasi) {
                if ($peserta->relationLoaded($relasi)) {
                    $terkunci->setRelation($relasi, $peserta->getRelation($relasi));
                }
            }

            return $this->buatAttempt($terkunci);
        });
    }

    /**
     * Periksa token untuk sesi ini.
     *
     * -----------------------------------------------------------------
     * Tidak ada token aktif berarti pintunya TERTUTUP, bukan terbuka
     * -----------------------------------------------------------------
     * Dulu cabang ini `return` - sesi tanpa token dianggap "tidak dijaga
     * token" - dan akibatnya sekolah yang lupa menerbitkan token di
     * `/admin/events/{event}/token` mendapati siswanya bisa mengerjakan ujian
     * tanpa satu pun kredensial. Yang bocor justru saat pengawas lupa, dan
     * tidak ada satu orang pun yang tahu.
     *
     * Keputusan yang menggantikannya: setiap sesi dijaga token. Token yang
     * belum terbit sama dengan pintu yang belum dibuka, dan satu-satunya
     * jalan membukanya adalah menerbitkannya. Token yang dicabut tanpa
     * pengganti menghasilkan keadaan yang sama - dan itu memang yang
     * dimaksud pencabutan.
     *
     * Pesannya sengaja menyebut dua kemungkinan sekaligus (belum terbit /
     * sudah dicabut) karena `tokenAktif()` mengembalikan `null` untuk
     * keduanya, dan siswa yang menebak-nebak penyebabnya akan menanyakan hal
     * yang salah ke pengawas.
     */
    private function wajibToken(ExamParticipant $peserta): bool
    {
        $pengguna = auth()->user();
        $sekolah = ($pengguna !== null && (int) $pengguna->school_id === (int) $peserta->school_id && $pengguna->relationLoaded('school'))
            ? $pengguna->school
            : School::query()->find($peserta->school_id, ['id', 'settings']);

        $pengaturan = PengaturanBawaan::gabung($sekolah?->settings);

        return (bool) ($pengaturan['wajib_token_ujian'] ?? true);
    }

    private function periksaToken(?ExamSession $sesi, ?string $kodeToken): void
    {
        if ($sesi === null) {
            throw ValidationException::withMessages(['gerbang' => 'Sesi ujian tidak ditemukan.']);
        }

        $aktif = $sesi->tokenAktif();

        if ($aktif === null) {
            throw ValidationException::withMessages([
                'token' => 'Token ujian sesi ini belum diterbitkan atau sudah dicabut. '
                    .'Tunggu Pengawas ruang atau Admin menerbitkannya, lalu ketik tokennya di sini.',
            ]);
        }

        if ($kodeToken === null || trim($kodeToken) === '') {
            throw ValidationException::withMessages([
                'token' => 'Token ujian wajib diisi. Token ditulis di papan tulis ruang ujian.',
            ]);
        }

        // Cocokkan hash ke token aktif sesi lebih dulu untuk menghindari kueri kedua saat token valid.
        $hash = $this->token->hash($kodeToken);
        $cocok = is_string($aktif->token_hash) && hash_equals($aktif->token_hash, $hash)
            ? $aktif
            : $this->token->verifikasi($kodeToken);

        if ($cocok === null || $cocok->exam_session_id !== $sesi->id) {
            throw ValidationException::withMessages([
                'token' => 'Token tidak cocok dengan sesi ini.',
            ]);
        }

        if (! $cocok->berlaku()) {
            throw ValidationException::withMessages([
                'token' => 'Token itu sudah tidak berlaku. Minta Pengawas ruang menanyakannya ke Admin.',
            ]);
        }
    }

    /**
     * Tulis attempt baru beserta urutan soalnya.
     *
     * Dipanggil di dalam transaksi `mulai()`, sehingga `lockForUpdate()` di
     * sana berlaku untuk seluruh penulisan di sini.
     */
    private function buatAttempt(ExamParticipant $peserta): ExamAttempt
    {
        $sesi = $peserta->session;

        if ($sesi === null) {
            throw new DomainException('Peserta tidak punya sesi; kelayakan seharusnya menolaknya lebih dulu.');
        }

        $sekarang = now();

        // PRD §11.5: yang lebih dulu antara durasi dan akhir sesi (atau gelombang ruang peserta).
        $akhirEfektif = $peserta->room?->akhirEfektif($sesi) ?? $sesi->hard_end_at;
        $batasDurasi = $sekarang->copy()->addMinutes($sesi->durasiMenit());
        $deadline = $batasDurasi->lt($akhirEfektif) ? $batasDurasi : $akhirEfektif->copy();

        $nomor = (int) ExamAttempt::query()
            ->where('exam_participant_id', $peserta->id)
            ->max('attempt_number') + 1;

        $attempt = ExamAttempt::create([
            'school_id' => $peserta->school_id,
            'exam_participant_id' => $peserta->id,
            'attempt_number' => $nomor,
            'started_at' => $sekarang,
            'deadline_at' => $deadline,
            'status' => ExamAttempt::STATUS_BERJALAN,
            'violation_count' => 0,
            'violation_worst_severity' => 0,
        ]);

        $this->tulisUrutan($attempt, $sesi, $peserta);

        return $attempt;
    }

    /**
     * Salin snapshot soal ke attempt_questions, dengan urutan yang berlaku.
     *
     * `shuffle_questions` dan `shuffle_options` dibaca dari ujian. Tanpa
     * pengacakan, `display_order` tetap ditulis - bukan karena sama dengan
     * `position`, melainkan karena layar siswa membaca SATU kolom untuk
     * "soal nomor berapa", dan kolom itu harus ada baik soal diacak maupun
     * tidak.
     */
    private function tulisUrutan(ExamAttempt $attempt, ExamSession $sesi, ExamParticipant $peserta): void
    {
        $ujian = $sesi->exam;
        $acakOpsi = (bool) $ujian?->shuffle_options;
        $soal = $this->soalUntukAttempt($attempt, $sesi, $peserta, $acakOpsi);

        if ($soal->isEmpty()) {
            // Snapshot kosong berarti pembekuan paketnya gagal, dan ujian
            // tanpa soal tidak boleh berjalan. Transaksinya dibatalkan, bukan
            // diteruskan dengan attempt kosong.
            throw new DomainException('Ujian ini tidak punya butir soal. Hubungi Admin sebelum memulai.');
        }

        if ($ujian?->group_questions_by_type) {
            $urutanJenis = array_flip(array_map(
                fn (JenisSoal $j) => $j->value,
                JenisSoal::cases(),
            ));

            $kelompok = $soal
                ->groupBy(fn (object $b) => (string) $b->jenis)
                ->sortBy(fn (Collection $items, string $jenis) => $urutanJenis[$jenis] ?? PHP_INT_MAX);

            $soal = $kelompok->flatMap(
                fn (Collection $items) => $ujian->shuffle_questions ? $items->shuffle() : $items,
            );
        } elseif ($ujian?->shuffle_questions) {
            $soal = $soal->shuffle();
        }

        $urutan = $soal->values();
        $sekarang = now();
        $baris = [];

        foreach ($urutan as $posisi => $butir) {
            $urutanOpsi = $this->urutanOpsi($butir, $acakOpsi);
            $baris[] = [
                'school_id' => $attempt->school_id,
                'exam_attempt_id' => $attempt->id,
                'exam_question_id' => (int) $butir->id,
                'display_order' => $posisi + 1,
                'option_order_json' => $urutanOpsi === null ? null : json_encode($urutanOpsi, JSON_THROW_ON_ERROR),
                'item_order_json' => null,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        }

        foreach (array_chunk($baris, 200) as $potongan) {
            AttemptQuestion::insert($potongan);
        }
    }

    /**
     * Ambil ringkasan butir soal dari cache Redis (fallback DB tanpa kolom JSON berat)
     * agar pembuatan attempt tidak membebani PHP-FPM dan MySQL saat start massal.
     *
     * @return Collection<int, object>
     */
    private function daftarButirRingkas(int $schoolId, int $examId, bool $muatOpsi): Collection
    {
        $kunci = ExamQuestion::kunciCacheRingkas($schoolId, $examId, $muatOpsi);

        /** @var list<array<string, mixed>> $baris */
        $baris = Cache::remember($kunci, 600, function () use ($schoolId, $examId, $muatOpsi): array {
            $kolom = ['id', 'question_package_id', 'grade_level', 'jenis', 'position'];

            if ($muatOpsi) {
                $kolom[] = 'opsi_json';
            }

            return DB::table('exam_questions')
                ->where('school_id', $schoolId)
                ->where('exam_id', $examId)
                ->orderBy('position')
                ->get($kolom)
                ->map(function (object $r) use ($muatOpsi): array {
                    $optionKeys = [];

                    if ($muatOpsi && $r->opsi_json !== null) {
                        $opsi = is_string($r->opsi_json) ? json_decode($r->opsi_json, true) : $r->opsi_json;
                        $optionKeys = collect(is_array($opsi) ? $opsi : [])
                            ->pluck('option_key')
                            ->filter()
                            ->values()
                            ->all();
                    }

                    return [
                        'id' => (int) $r->id,
                        'question_package_id' => $r->question_package_id === null ? null : (int) $r->question_package_id,
                        'grade_level' => $r->grade_level,
                        'jenis' => (string) $r->jenis,
                        'position' => (int) $r->position,
                        'option_keys' => $optionKeys,
                    ];
                })
                ->all();
        });

        return collect($baris)->map(fn (array $item): object => (object) $item);
    }

    /**
     * Ambil snapshot butir soal sesuai tingkat kelas siswa pada ujian tersebut.
     *
     * @return Collection<int, object>
     */
    private function soalUntukAttempt(ExamAttempt $attempt, ExamSession $sesi, ExamParticipant $peserta, bool $acakOpsi): Collection
    {
        $ujian = $sesi->exam;
        $ujian?->loadMissing('subject:id,name,grade_level');

        $peserta->loadMissing('pesertaEvent.kelas:id,grade_level');
        $tingkatSiswa = $peserta->pesertaEvent?->kelas?->grade_level;
        $tingkatSiswa = blank($tingkatSiswa) ? null : trim((string) $tingkatSiswa);

        $semuaSoal = $this->daftarButirRingkas((int) $attempt->school_id, (int) $sesi->exam_id, $acakOpsi);

        if ($tingkatSiswa === null) {
            if ($semuaSoal->pluck('question_package_id')->filter()->unique()->count() > 1 && $ujian?->question_package_id !== null) {
                return $semuaSoal
                    ->where('question_package_id', (int) $ujian->question_package_id)
                    ->values();
            }

            return $semuaSoal;
        }

        $cocok = $semuaSoal
            ->filter(fn (object $q) => $q->grade_level !== null && trim((string) $q->grade_level) === $tingkatSiswa)
            ->values();

        if ($cocok->isNotEmpty()) {
            return $cocok;
        }

        // Jika admin baru memasang paket tingkat ini setelah ujian dibuat/dibuka, sinkronkan dulu.
        if ($ujian !== null) {
            app(ExamRegistrar::class)->bekukanPaketMapel($sesi);

            $semuaSoal = $this->daftarButirRingkas((int) $attempt->school_id, (int) $sesi->exam_id, $acakOpsi);

            $cocok = $semuaSoal
                ->filter(fn (object $q) => $q->grade_level !== null && trim((string) $q->grade_level) === $tingkatSiswa)
                ->values();

            if ($cocok->isNotEmpty()) {
                return $cocok;
            }
        }

        if ($ujian !== null && $ujian->subject !== null) {
            $mapelTingkat = DB::table('event_subjects')
                ->join('subjects', 'subjects.id', '=', 'event_subjects.subject_id')
                ->where('event_subjects.event_id', $ujian->event_id)
                ->where('subjects.name', $ujian->subject->name)
                ->where('subjects.grade_level', $tingkatSiswa)
                ->select('event_subjects.question_package_id')
                ->first();

            if ($mapelTingkat !== null) {
                if ($mapelTingkat->question_package_id !== null) {
                    $cocokPaket = $semuaSoal
                        ->where('question_package_id', (int) $mapelTingkat->question_package_id)
                        ->values();

                    if ($cocokPaket->isNotEmpty()) {
                        return $cocokPaket;
                    }
                }

                throw new DomainException(
                    "Paket soal untuk Tingkat {$tingkatSiswa} belum dipasang pada event ini. Hubungi Admin sebelum memulai.",
                );
            }
        }

        $tingkatTersedia = $semuaSoal
            ->pluck('grade_level')
            ->map(fn ($t) => blank($t) ? null : trim((string) $t))
            ->filter()
            ->unique();

        if ($tingkatTersedia->isNotEmpty() && ! $tingkatTersedia->contains($tingkatSiswa)) {
            if ($semuaSoal->pluck('question_package_id')->filter()->unique()->count() > 1) {
                throw new DomainException(
                    "Paket soal untuk Tingkat {$tingkatSiswa} belum tersedia pada ujian ini. Hubungi Admin sebelum memulai.",
                );
            }
        }

        return $semuaSoal;
    }

    /**
     * Urutan opsi yang dilihat peserta, atau null bila tidak diacak.
     *
     * Null dipilih alih-alih menyalin urutan aslinya: "tidak diacak" dan
     * "diacak kebetulan menjadi sama" adalah dua keadaan berbeda, dan hanya
     * yang pertama yang boleh diwakili null. Yang membacanya `option_order_json`
     * memperlakukan null sebagai "ikut snapshot".
     *
     * @return list<string>|null
     */
    private function urutanOpsi(object $butir, bool $acak): ?array
    {
        if (! $acak) {
            return null;
        }

        $kunci = $butir->option_keys ?? null;

        if (! is_array($kunci)) {
            $opsiMentah = $butir->opsi_json ?? null;
            $opsi = is_string($opsiMentah) ? json_decode($opsiMentah, true) : $opsiMentah;
            $kunci = collect(is_array($opsi) ? $opsi : [])
                ->pluck('option_key')
                ->filter()
                ->values()
                ->all();
        }

        if ($kunci === []) {
            return null;
        }

        shuffle($kunci);

        return $kunci;
    }

    /**
     * Tutup attempt atas permintaan siswa (plate 26-27).
     *
     * Idempotent: PRD §11.8 menuntutnya untuk penutupan otomatis, dan
     * permintaan ganda dari tombol yang ditekan dua kali adalah kejadian
     * yang sama dari arah siswa. Attempt yang sudah ditutup dikembalikan apa
     * adanya, bukan ditutup ulang dengan jam baru.
     */
    public function kumpulkan(ExamAttempt $attempt): ExamAttempt
    {
        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            return $attempt;
        }

        // Batas waktu MINIMAL ditolak di sini, bukan hanya di tombolnya.
        //
        // Tombol yang dimatikan di peramban hanya mengatur siswa yang memakai
        // layar seperti biasa; permintaan langsung ke endpoint ini akan
        // melewatinya. Dan yang dipertaruhkan bukan sekadar tampilan: ujian
        // yang boleh dikumpulkan pada menit kelima membuat nilai "selesai
        // cepat" tidak bisa dibedakan dari "berhenti lebih dulu".
        if ($this->belumMencapaiMinimal($attempt)) {
            throw new DomainException(
                'Ujian ini belum boleh dikumpulkan. Waktu minimal pengerjaan belum terpenuhi - '.
                'gunakan sisa waktu untuk memeriksa jawaban Anda.',
            );
        }

        $attempt->forceFill([
            'status' => ExamAttempt::STATUS_DIKIRIM,
            'submitted_at' => now(),
        ])->save();

        // Nilainya dihitung SESUDAH statusnya tersimpan, dan itu bukan urutan
        // yang bisa ditukar: `PenghitungHasil` menolak attempt yang masih
        // berjalan, karena angka pada ujian yang belum selesai pasti berubah.
        //
        // Penilaiannya sendiri tidak menggagalkan penutupan - lihat
        // `PenilaiPengerjaan`.
        $this->penilai->nilai($attempt);

        return $attempt;
    }

    /**
     * Detik sampai batas minimal tercapai; 0 berarti sudah boleh mengumpulkan.
     *
     * Dipakai tiga tempat dengan jawaban yang harus SAMA: tombol di laman
     * siswa, endpoint `kumpulkan()`, dan papan monitoring. Satu method, supaya
     * tombol tidak pernah menjanjikan "boleh" untuk permintaan yang ditolak
     * server - atau sebaliknya.
     *
     * Diukur dari `started_at`, bukan dari jam sesi: yang dituntut adalah
     * LAMA MENGERJAKAN, dan siswa yang masuk sepuluh menit setelah sesi dibuka
     * tetap harus mengerjakan selama minimal yang sama.
     */
    public function sisaMenujuMinimal(ExamAttempt $attempt): int
    {
        $minimal = $attempt->penempatan?->exam?->minimalMenit();

        if ($minimal === null || $minimal <= 0 || $attempt->started_at === null) {
            return 0;
        }

        $bolehKumpul = $attempt->started_at->copy()->addMinutes($minimal);

        return max(0, (int) now()->diffInSeconds($bolehKumpul, false));
    }

    /** Apakah attempt ini BELUM memenuhi batas waktu minimalnya. */
    private function belumMencapaiMinimal(ExamAttempt $attempt): bool
    {
        return $this->sisaMenujuMinimal($attempt) > 0;
    }

    /**
     * Tutup attempt yang deadline-nya sudah lewat.
     *
     * Dipanggil di setiap pembacaan attempt (heartbeat, muat ulang laman,
     * simpanan jawaban), bukan oleh penjadwal: penjadwal yang mati akan
     * membuat attempt kedaluwarsa tetap "berjalan", dan papan monitoring
     * menampilkan siswa yang sudah pulang sebagai masih mengerjakan.
     */
    public function tutupBilaKedaluwarsa(ExamAttempt $attempt): ExamAttempt
    {
        if ($attempt->status !== ExamAttempt::STATUS_BERJALAN) {
            return $attempt;
        }

        if ($attempt->deadline_at !== null && now()->gte($attempt->deadline_at)) {
            $attempt->forceFill([
                'status' => ExamAttempt::STATUS_KEDALUWARSA,
                'submitted_at' => $attempt->deadline_at,
            ])->save();

            // Siswa yang kehabisan waktu tetap harus punya nilai. Tanpa
            // pemanggilan ini, `exam_results` hanya berisi siswa yang sempat
            // menekan Kumpulkan - dan justru merekalah minoritas di ujian
            // sungguhan.
            //
            // Metode ini dipanggil di SETIAP pembacaan attempt, tetapi
            // `$attempt->status` sudah bukan BERJALAN pada panggilan kedua,
            // sehingga pemeriksaan di atas menutup jalannya. Satu penilaian,
            // bukan satu per penyegaran halaman.
            $this->penilai->nilai($attempt);
        }

        return $attempt;
    }

    /**
     * Butir yang dilihat siswa, dalam urutan attempt-nya.
     * Hanya memuat kolom soal yang boleh dilihat siswa (tanpa kunci/rubrik/pembahasan).
     *
     * @return Collection<int, AttemptQuestion>
     */
    public function butir(ExamAttempt $attempt): Collection
    {
        return AttemptQuestion::query()
            ->where('exam_attempt_id', $attempt->id)
            ->with([
                'soal:id,school_id,exam_id,position,bobot,jenis,judul,soal_json,opsi_json,butir_json,skor_json,media_json',
                'jawaban',
            ])
            ->orderBy('display_order')
            ->get();
    }

    /**
     * Urutan butir attempt beserta jawaban siswa tanpa memuat relasi `exam_questions`
     * ketika payload soal dibaca dari cache Redis.
     *
     * @return Collection<int, AttemptQuestion>
     */
    public function butirDenganJawaban(ExamAttempt $attempt): Collection
    {
        return AttemptQuestion::query()
            ->where('exam_attempt_id', $attempt->id)
            ->with('jawaban')
            ->orderBy('display_order')
            ->get(['id', 'exam_attempt_id', 'exam_question_id', 'display_order', 'option_order_json', 'item_order_json']);
    }

    /** Sisa detik sampai deadline. Tidak pernah negatif. */
    public function sisaDetik(ExamAttempt $attempt): int
    {
        if ($attempt->deadline_at === null) {
            return 0;
        }

        return max(0, (int) now()->diffInSeconds($attempt->deadline_at, false));
    }
}
