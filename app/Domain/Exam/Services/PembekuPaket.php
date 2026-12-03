<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Event\Services\NotifikasiEventService;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Question\Enums\JenisSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionOption;
use App\Domain\Question\Models\QuestionPackage;
use App\Domain\Question\Models\QuestionPackageItem;
use App\Domain\Tenancy\Scopes\SchoolScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Membekukan isi paket soal ke dalam sebuah ujian - PRD §16.6, blueprint `:312`.
 *
 * =====================================================================
 * Mengapa ia ada di modul Exam, bukan di Question
 * =====================================================================
 * Rencana awal menempatkannya di `Question\Services`, dan peta modul
 * membantahnya. Papan peta berbaris satu arah:
 *
 *   Exam     -> Question   boleh
 *   Question -> Exam       TIDAK ADA
 *
 * `PembekuPaket` menerima `Exam` dan menulis `exam_questions` - keduanya
 * milik modul Exam. Menaruhnya di Question berarti Question menyentuh ujian,
 * dan baris peta yang selama ini menjamin bank soal bisa diuji tanpa event
 * harus dibuka. Yang menyeberang dari Question ke sini adalah MODEL-nya, dan
 * arah itu memang yang tercatat di peta.
 *
 * =====================================================================
 * Salinan penuh, bukan rujukan - dan itu satu-satunya alasan kelas ini ada
 * =====================================================================
 * Blueprint `:312`: "Bank soal tetap boleh diedit Guru tanpa merusak ujian
 * yang sedang berjalan. Tanpa ini, satu edit Guru bisa mengubah ujian 300
 * siswa yang sedang berlangsung."
 *
 * Yang disalin BUKAN hanya teks soalnya. Kunci, bobot yang berlaku,
 * konfigurasi skor, rubrik, dan penunjuk media ikut - sebab snapshot yang
 * kehilangan kuncinya adalah ujian yang tidak bisa dinilai, dan snapshot yang
 * kehilangan bobotnya adalah ujian yang nilainya berbeda dari yang disusun
 * Gurunya tanpa satu pun orang menyadarinya sampai nilai dibagikan.
 *
 * ---------------------------------------------------------------------
 * Dibuang dulu, lalu ditulis - dan itu bukan pemborosan
 * ---------------------------------------------------------------------
 * Memasang paket baru ke mapel event lalu menjalankan ulang pembekuan pada
 * ujian yang sama harus menghasilkan snapshot yang BARU, bukan campuran dua
 * paket. Karena itu seluruh baris ujian itu dihapus lebih dulu di dalam
 * transaksi yang sama: kalau penulisannya gagal separuh jalan, yang kembali
 * adalah snapshot lama yang utuh, bukan snapshot setengah baru.
 *
 * ---------------------------------------------------------------------
 * Paket kosong DITOLAK
 * ---------------------------------------------------------------------
 * `ValidationException`, bukan snapshot kosong. Ujian tanpa soal adalah ujian
 * yang bisa dijadwalkan, ditempati 300 siswa, dan baru ketahuan kosong saat
 * tokennya dibuka. Satu-satunya tempat penolakan itu berguna adalah di sini -
 * sebelum ujiannya tersimpan.
 *
 * Paket yang belum berstatus Siap TIDAK diperiksa di sini: itu tugas
 * `PemasanganPaket` saat paket dipasang. Memeriksanya dua kali berarti dua
 * pesan galat yang mungkin berbeda untuk satu keadaan yang sama.
 */
class PembekuPaket
{
    /**
     * Daftar pasangan (question_package_id, grade_level) yang harus dibekukan untuk ujian ini.
     *
     * Mendukung satu ujian lintas tingkat (mis. 7, 8, 9) yang masing-masing tingkatnya
     * memakai paket soal berbeda pada `event_subjects` dengan nama mapel yang sama.
     *
     * @return array<int, array{package_id: int, grade_level: ?string}>
     */
    public function paketUntukUjian(Exam $ujian): array
    {
        $ujian->load(['subject:id,name,grade_level', 'classes.kelas:id,grade_level']);

        $tingkatSasaran = $ujian->classes
            ->map(fn ($c) => $c->kelas?->grade_level)
            ->map(fn ($t) => blank($t) ? null : trim((string) $t))
            ->filter()
            ->unique()
            ->values();

        if ($tingkatSasaran->isEmpty() && $ujian->classes->isEmpty()) {
            $tingkatSasaran = DB::table('event_classes')
                ->join('classes', 'classes.id', '=', 'event_classes.class_id')
                ->where('event_classes.event_id', $ujian->event_id)
                ->whereNotNull('classes.grade_level')
                ->pluck('classes.grade_level')
                ->map(fn ($t) => trim((string) $t))
                ->filter()
                ->unique()
                ->values();
        }

        $petaTingkat = [];

        if ($ujian->subject !== null) {
            $barisMapel = DB::table('event_subjects')
                ->join('subjects', 'subjects.id', '=', 'event_subjects.subject_id')
                ->where('event_subjects.event_id', $ujian->event_id)
                ->whereNotNull('event_subjects.question_package_id')
                ->where(function ($q) use ($ujian) {
                    $q->where('subjects.id', $ujian->subject_id)
                        ->orWhere(function ($sub) use ($ujian) {
                            $sub->where('subjects.name', $ujian->subject->name)
                                ->whereNotNull('subjects.grade_level');
                        });
                })
                ->select('subjects.id as subject_id', 'subjects.grade_level', 'event_subjects.question_package_id')
                ->get();

            foreach ($barisMapel as $baris) {
                $tingkat = blank($baris->grade_level) ? null : trim((string) $baris->grade_level);

                if (
                    $tingkatSasaran->isNotEmpty()
                    && $tingkat !== null
                    && ! $tingkatSasaran->contains($tingkat)
                ) {
                    continue;
                }

                $kunci = $tingkat ?? '__umum__';
                $petaTingkat[$kunci] = [
                    'package_id' => (int) $baris->question_package_id,
                    'grade_level' => $tingkat,
                ];
            }
        }

        if ($ujian->question_package_id !== null) {
            $tingkatUtama = blank($ujian->subject?->grade_level)
                ? null
                : trim((string) $ujian->subject->grade_level);
            $kunciUtama = $tingkatUtama ?? '__umum__';

            $petaTingkat[$kunciUtama] = [
                'package_id' => (int) $ujian->question_package_id,
                'grade_level' => $tingkatUtama,
            ];
        }

        // Deduplikasi per package_id agar satu paket yang dipakai bersama tidak menulis dua kali.
        $unik = [];

        foreach ($petaTingkat as $entri) {
            $pid = $entri['package_id'];

            if (! isset($unik[$pid])) {
                $unik[$pid] = $entri;
            }
        }

        return array_values($unik);
    }

    /**
     * Salin seluruh butir paket sasaran ke `exam_questions`.
     *
     * Dipanggil dari dalam transaksi `ExamRegistrar::buat()` atau saat sinkronisasi paket.
     */
    public function bekukan(Exam $ujian): int
    {
        $daftarSasaran = $this->paketUntukUjian($ujian);

        if ($daftarSasaran === []) {
            return 0;
        }

        $muatan = [];

        foreach ($daftarSasaran as $sasaran) {
            $paket = QuestionPackage::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('id', $sasaran['package_id'])
                ->first();

            if ($paket === null) {
                continue;
            }

            // Dimuat lengkap di muka, bukan satu kueri per butir.
            $butir = $paket->butir()
                ->with(['question.options.media', 'question.items', 'question.rubrik', 'question.media'])
                ->orderBy('position')
                ->get();

            if ($butir->isEmpty()) {
                throw ValidationException::withMessages([
                    'question_package_id' => 'Paket "'.$paket->name.'" belum berisi butir soal. Isi paketnya lebih dulu sebelum ujian dibuat.',
                ]);
            }

            $muatan[] = [
                'package_id' => (int) $paket->id,
                'grade_level' => $sasaran['grade_level'],
                'butir' => $butir,
            ];
        }

        if ($muatan === []) {
            return 0;
        }

        return DB::transaction(function () use ($ujian, $muatan) {
            // Lindungi butir yang sudah dipakai attempt siswa agar riwayat pengerjaan tetap utuh.
            $terpakaiPaket = DB::table('attempt_questions')
                ->join('exam_questions', 'exam_questions.id', '=', 'attempt_questions.exam_question_id')
                ->where('exam_questions.exam_id', $ujian->id)
                ->whereNotNull('exam_questions.question_package_id')
                ->distinct()
                ->pluck('exam_questions.question_package_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $legacyTerpakai = DB::table('attempt_questions')
                ->join('exam_questions', 'exam_questions.id', '=', 'attempt_questions.exam_question_id')
                ->where('exam_questions.exam_id', $ujian->id)
                ->whereNull('exam_questions.question_package_id')
                ->exists();

            ExamQuestion::query()
                ->where('exam_id', $ujian->id)
                ->when($terpakaiPaket !== [], fn ($q) => $q->whereNotIn('question_package_id', $terpakaiPaket))
                ->when($legacyTerpakai, fn ($q) => $q->whereNotNull('question_package_id'))
                ->delete();

            $ditulis = 0;

            foreach ($muatan as $item) {
                $paketId = $item['package_id'];
                $gradeLevel = $item['grade_level'];

                if (in_array($paketId, $terpakaiPaket, true)) {
                    ExamQuestion::query()
                        ->where('exam_id', $ujian->id)
                        ->where('question_package_id', $paketId)
                        ->whereNull('grade_level')
                        ->update(['grade_level' => $gradeLevel]);

                    continue;
                }

                $nomor = 0;

                foreach ($item['butir'] as $baris) {
                    $soal = $baris->question;

                    if ($soal === null) {
                        continue;
                    }

                    $nomor++;
                    $ditulis++;

                    ExamQuestion::create([
                        'school_id' => $ujian->school_id,
                        'exam_id' => $ujian->id,
                        'question_package_id' => $paketId,
                        'grade_level' => $gradeLevel,
                        'position' => $baris->position ?? $nomor,
                        'question_id' => $soal->id,
                        'kode' => $soal->code,
                        'jenis' => $soal->question_type,
                        ...$this->muatanSnapshot($soal, $baris->bobotBerlaku()),
                        'dibekukan_pada' => now(),
                    ]);
                }
            }

            ExamQuestion::lupakanCacheUjian((int) $ujian->school_id, (int) $ujian->id);

            return $ditulis > 0
                ? $ditulis
                : ExamQuestion::query()->where('exam_id', $ujian->id)->count();
        });
    }

    /**
     * Perbarui salinan snapshot (`exam_questions`) yang sudah dibekukan dari isi terbaru di bank soal.
     *
     * Pembaruan dilakukan di tempat (UPDATE, bukan DELETE+INSERT) agar ID snapshot yang sudah
     * terikat ke `attempt_questions` dan `student_answers` siswa tidak berubah saat ujian berjalan.
     */
    public function segarkanDariBank(SchoolEvent $event, ?int $subjectId = null, ?int $questionId = null, bool $paksa = false): int
    {
        $eventExamIds = Exam::query()
            ->where('event_id', $event->id)
            ->pluck('id');

        if ($eventExamIds->isEmpty()) {
            return 0;
        }

        $paketId = $subjectId === null
            ? null
            : DB::table('event_subjects')
                ->where('event_id', $event->id)
                ->where('subject_id', $subjectId)
                ->value('question_package_id');

        $examIdsMapel = $subjectId === null
            ? collect()
            : Exam::query()
                ->where('event_id', $event->id)
                ->where('subject_id', $subjectId)
                ->pluck('id');

        if ($subjectId !== null && $paketId === null && $examIdsMapel->isEmpty()) {
            return 0;
        }

        $snapshots = ExamQuestion::query()
            ->whereIn('exam_id', $eventExamIds)
            ->whereNotNull('question_id')
            ->when($questionId !== null, fn ($q) => $q->where('question_id', $questionId))
            ->when($subjectId !== null, function ($q) use ($paketId, $examIdsMapel): void {
                $q->where(function ($sub) use ($paketId, $examIdsMapel): void {
                    if ($paketId !== null) {
                        $sub->where('question_package_id', (int) $paketId);
                    }
                    if ($examIdsMapel->isNotEmpty()) {
                        $sub->orWhereIn('exam_id', $examIdsMapel);
                    }
                });
            })
            ->get();

        if ($snapshots->isEmpty()) {
            return 0;
        }

        $soalPeta = Question::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->whereIn('id', $snapshots->pluck('question_id')->unique())
            ->with(['options.media', 'items', 'rubrik', 'media'])
            ->get()
            ->keyBy('id');

        $paketIds = $snapshots->pluck('question_package_id')->filter()->unique();
        $itemPeta = $paketIds->isEmpty()
            ? collect()
            : QuestionPackageItem::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->whereIn('question_package_id', $paketIds)
                ->whereIn('question_id', $snapshots->pluck('question_id')->unique())
                ->get()
                ->keyBy(fn (QuestionPackageItem $item) => $item->question_package_id.':'.$item->question_id);

        $diperbarui = DB::transaction(function () use ($event, $snapshots, $soalPeta, $itemPeta, $questionId, $paksa): int {
            $sekarang = now();
            $diperbarui = 0;
            $examIdsDiperbarui = [];

            foreach ($snapshots as $eq) {
                $soal = $soalPeta->get((int) $eq->question_id);

                if ($soal === null) {
                    continue;
                }

                // Pada penyegaran massal (non-paksa), hanya perbarui butir yang benar-benar lebih baru di bank soal.
                if (
                    ! $paksa
                    && $questionId === null
                    && $eq->dibekukan_pada !== null
                    && $soal->updated_at !== null
                    && $soal->updated_at->getTimestamp() <= $eq->dibekukan_pada->getTimestamp()
                ) {
                    continue;
                }

                $item = $eq->question_package_id !== null
                    ? $itemPeta->get($eq->question_package_id.':'.$soal->id)
                    : null;

                $bobot = $item?->bobotBerlaku() ?? (float) $eq->bobot;

                $eq->forceFill([
                    ...$this->muatanSnapshot($soal, $bobot),
                    'dibekukan_pada' => $sekarang,
                ])->save();

                $examIdsDiperbarui[(int) $eq->exam_id] = true;
                $diperbarui++;
            }

            if ($examIdsDiperbarui !== []) {
                Exam::query()
                    ->whereIn('id', array_keys($examIdsDiperbarui))
                    ->update(['updated_at' => $sekarang]);

                foreach (array_keys($examIdsDiperbarui) as $examId) {
                    ExamQuestion::lupakanCacheUjian((int) $event->school_id, (int) $examId);
                }
            }

            return $diperbarui;
        });

        if ($diperbarui > 0) {
            app(NotifikasiEventService::class)->catat([
                'school_id' => (int) $event->school_id,
                'event_id' => (int) $event->id,
                'jenis' => EventNotification::JENIS_OPERASIONAL_EVENT,
                'tingkat' => EventNotification::TINGKAT_INFO,
                'judul' => 'Soal ujian disinkronkan',
                'pesan' => "{$diperbarui} butir snapshot soal diperbarui dari bank soal".($paksa ? ' (sinkronisasi paksa)' : '').'.',
                'konteks_label' => 'SINKRON SOAL',
                'tautan' => "/admin/events/{$event->id}/mapel/soal",
            ]);
        }

        return $diperbarui;
    }

    /**
     * Kolom isi snapshot yang disalin dari bank soal ke `exam_questions`.
     *
     * @return array<string, mixed>
     */
    private function muatanSnapshot(Question $soal, float $bobot): array
    {
        return [
            'bobot' => $bobot,
            'tingkat' => $soal->difficulty,
            'judul' => $soal->title,
            'soal_json' => $soal->prompt_json,
            'opsi_json' => $this->opsi($soal),
            'butir_json' => $this->butir($soal),
            'kunci_json' => $soal->answer_key_json,
            'rubrik_json' => $this->rubrik($soal),
            'skor_json' => $soal->scoring_config_json,
            'pembahasan_json' => $soal->explanation_json,
            'media_json' => $this->media($soal),
        ];
    }

    /**
     * Opsi sebagai JSON.
     *
     * Bentuknya mengikuti payload builder, bukan baris basis datanya, supaya
     * bentuk yang dibaca layar siswa sama dengan bentuk yang dikirim Guru saat
     * menyusun - dan `untukSiswa()` tidak perlu menerjemahkan apa pun.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function opsi(Question $soal): ?array
    {
        $opsi = $soal->options;

        if ($opsi->isEmpty()) {
            return null;
        }

        return $opsi->map(fn ($o) => [
            'kunci' => $o->option_key,
            'teks' => $o->content_json,
            // Gambar/audio/video yang melekat pada PILIHAN ini - bentuk
            // penunjuk yang sama dengan media tingkat soal, supaya layar siswa
            // merender keduanya dengan satu jalur. GAMBAR OPSI BUKAN media
            // tingkat soal: ia tinggal di dalam `teks` pilihannya sendiri.
            'media' => $this->mediaOpsi($o),
        ])->all();
    }

    /**
     * Penunjuk media satu pilihan jawaban, atau null bila tidak ada.
     *
     * `option_id` tidak ikut: yang dibaca layar siswa adalah daftar berkas ini,
     * dan id baris opsi berubah setiap penyuntingan. Yang stabil bagi seluruh
     * rantai baca adalah `id` baris media - dan itulah yang dipakai
     * ExamMediaSiswaController untuk memeriksa "apakah berkas ini memang
     * dikirim ke butir ini".
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function mediaOpsi(QuestionOption $opsi): ?array
    {
        $media = $opsi->media;

        if ($media->isEmpty()) {
            return null;
        }

        return $media->map(fn ($m) => [
            'id' => $m->id,
            'tipe' => $m->media_type,
            'mime' => $m->mime_type,
            'nama' => $m->nama_asli,
            'ukuran' => $m->ukuran === null ? null : (int) $m->ukuran,
            'metadata' => $m->metadata_json,
        ])->all();
    }

    /** @return array<int, array<string, mixed>>|null */
    private function butir(Question $soal): ?array
    {
        $butir = $soal->items;

        if ($butir->isEmpty()) {
            return null;
        }

        return $butir->map(fn ($b) => [
            'kunci' => $b->item_key,
            'grup' => $b->item_group,
            'teks' => $b->content_json,
            'pasangan' => $b->correct_match_key,
            'posisi' => $b->correct_position,
        ])->all();
    }

    /** @return array<int, array<string, mixed>>|null */
    private function rubrik(Question $soal): ?array
    {
        $rubrik = $soal->rubrik;

        if ($rubrik->isEmpty()) {
            return null;
        }

        return $rubrik->map(fn ($r) => [
            'kriteria' => $r->criterion,
            'keterangan' => $r->description,
            'maks' => (float) $r->max_score,
        ])->all();
    }

    /**
     * Penunjuk media, bukan berkasnya.
     *
     * Yang disalin adalah metadata - tipe, mime, jalur simpan, nama asli. Berkas
     * fisiknya tidak digandakan, dan itu disengaja: media milik soal, bukan
     * milik ujian, dan dua salinan berkas berarti menghapus salah satunya akan
     * memutus yang lain.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function media(Question $soal): ?array
    {
        // `option_id` NULL = media tingkat SOAL. Media pilihan jawaban
        // disalin ke dalam `opsi_json` masing-masing (lihat opsi()), bukan ke
        // sini - supaya ia tetap menempel pada pilihannya dan tidak muncul
        // sebagai gambar lepas di atas pilihan.
        $media = $soal->media->whereNull('option_id');

        if ($media->isEmpty()) {
            return null;
        }

        return $media->map(fn ($m) => [
            'id' => $m->id,
            'tipe' => $m->media_type,
            'mime' => $m->mime_type,
            'nama' => $m->nama_asli,
            'ukuran' => $m->ukuran === null ? null : (int) $m->ukuran,
            'metadata' => $m->metadata_json,
        ])->all();
    }

    /**
     * Jenis soal yang ada di sebuah ujian - dipakai uji dan laporan.
     *
     * @return array<int, string>
     */
    public function jenisDiUjian(Exam $ujian): array
    {
        return ExamQuestion::query()
            ->where('exam_id', $ujian->id)
            ->orderBy('position')
            ->pluck('jenis')
            ->map(fn ($j) => $j instanceof JenisSoal ? $j->value : (string) $j)
            ->unique()
            ->values()
            ->all();
    }
}
