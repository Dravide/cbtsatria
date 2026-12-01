<?php

namespace App\Domain\Exam\Services;

use App\Domain\Academic\Models\AcademicYear;
use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pembuatan dan pembaruan ujian beserta pembekuan snapshot paket soal dalam satu transaksi.
 */
class ExamRegistrar
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function buat(SchoolEvent $event, array $data, int $userId): Exam
    {
        return DB::transaction(function () use ($event, $data, $userId) {
            $ujian = Exam::create([
                'school_id' => $event->school_id,
                'event_id' => $event->id,
                'event_activity_id' => $data['event_activity_id'] ?? null,
                'subject_id' => $data['subject_id'],
                'question_package_id' => $data['question_package_id']
                    ?? $this->paketMapelEvent((int) $event->id, (int) $data['subject_id']),
                'created_by' => $userId,
                'code' => $data['code'] ?? $this->kodeBerikutnya($event),
                'title' => filled($data['title'] ?? null)
                    ? $data['title']
                    : $this->judulOtomatis(
                        $event,
                        (int) $data['subject_id'],
                        $data['exam_type'] ?? $event->event_type,
                        $data['class_id'] ?? [],
                    ),
                // Salin jenis dari event agar laporan lama yang membaca exam_type tetap terisi.
                'exam_type' => $data['exam_type'] ?? $event->event_type,
                'instructions' => $data['instructions'] ?? null,
                'duration_minutes' => (int) ($data['duration_minutes'] ?? 60),
                // Null berarti tanpa batas waktu minimal.
                'min_duration_minutes' => isset($data['min_duration_minutes'])
                    ? (int) $data['min_duration_minutes']
                    : null,
                'max_attempts' => (int) ($data['max_attempts'] ?? 1),
                'shuffle_questions' => (bool) ($data['shuffle_questions'] ?? false),
                'group_questions_by_type' => (bool) ($data['group_questions_by_type'] ?? false),
                'shuffle_options' => (bool) ($data['shuffle_options'] ?? false),
                'allow_back_navigation' => (bool) ($data['allow_back_navigation'] ?? true),
                'allow_late_entry' => (bool) ($data['allow_late_entry'] ?? false),
                'late_entry_deadline' => $data['late_entry_deadline'] ?? null,
            ]);

            $this->simpanKelas($ujian, $data['class_id'] ?? []);
            $this->bekukanPaket($ujian);

            return $ujian;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function perbarui(Exam $ujian, array $data): Exam
    {
        // Sengaja tidak mengubah code (identitas jadwal tercetak) maupun
        // question_package_id (harus lewat bekukanPaket() agar snapshot ikut terbarui).
        $kolom = [];

        foreach ([
            'title', 'exam_type', 'instructions', 'event_activity_id',
        ] as $kunci) {
            if (array_key_exists($kunci, $data)) {
                $kolom[$kunci] = $data[$kunci] ?: null;
            }
        }

        if (array_key_exists('subject_id', $data)) {
            $kolom['subject_id'] = $data['subject_id'];
        }

        foreach (['duration_minutes', 'max_attempts'] as $kunci) {
            if (array_key_exists($kunci, $data)) {
                $kolom[$kunci] = (int) $data[$kunci];
            }
        }

        // Pakai array_key_exists agar nilai null eksplisit bisa menghapus batas minimal.
        if (array_key_exists('min_duration_minutes', $data)) {
            $kolom['min_duration_minutes'] = $data['min_duration_minutes'] === null
                || $data['min_duration_minutes'] === ''
                    ? null
                    : (int) $data['min_duration_minutes'];
        }

        foreach ([
            'shuffle_questions', 'group_questions_by_type', 'shuffle_options', 'allow_back_navigation',
            'allow_late_entry',
        ] as $kunci) {
            if (array_key_exists($kunci, $data)) {
                $kolom[$kunci] = (bool) $data[$kunci];
            }
        }

        if (array_key_exists('late_entry_deadline', $data)) {
            $kolom['late_entry_deadline'] = $data['late_entry_deadline'] ?: null;
        }

        if ($kolom !== []) {
            $ujian->fill($kolom)->save();
        }

        if (array_key_exists('class_id', $data)) {
            $this->simpanKelas($ujian, $data['class_id'] ?? []);
            $this->bekukanPaket($ujian);
        }

        return $ujian;
    }

    /**
     * Bangkitkan judul `{jenis} - {mapel} #{tingkat}` saat ujian dibuat.
     * Jatuh ke "Ujian" jika jenis dan mapel kosong agar memenuhi constraint NOT NULL.
     */
    public function judulOtomatis(
        SchoolEvent $event,
        int $subjectId,
        ?string $jenis = null,
        array $classId = [],
    ): string {
        $jenis ??= $event->event_type;

        $mapel = DB::table('event_subjects')
            ->join('subjects', 'subjects.id', '=', 'event_subjects.subject_id')
            ->where('event_subjects.event_id', $event->id)
            ->where('event_subjects.subject_id', $subjectId)
            ->value('subjects.name');

        $judul = $this->gabung($jenis, $mapel);
        $tingkat = $this->tingkat($subjectId, $classId);

        if ($tingkat === null) {
            return $judul;
        }

        return $judul.' #'.$tingkat;
    }

    /**
     * Ambil tingkat dari kelas sasaran bila seragam, atau fallback ke tingkat mapel jika tanpa kelas.
     * Mengembalikan null bila kelas sasaran mencampur beberapa tingkat.
     *
     * @param  array<int, int>  $classId
     */
    private function tingkat(int $subjectId, array $classId): ?string
    {
        if ($classId !== []) {
            $tingkat = DB::table('classes')
                ->whereIn('id', $classId)
                ->whereNotNull('grade_level')
                ->distinct()
                ->pluck('grade_level')
                ->map(fn ($t) => trim((string) $t))
                ->filter()
                ->unique()
                ->values();

            return $tingkat->count() === 1 ? $tingkat->first() : null;
        }

        $tingkat = DB::table('subjects')->where('id', $subjectId)->value('grade_level');

        return blank($tingkat) ? null : trim((string) $tingkat);
    }

    private function gabung(?string $jenis, ?string $mapel): string
    {
        $bagian = array_filter([
            trim((string) $jenis),
            trim((string) $mapel),
        ], fn (string $s) => $s !== '');

        return $bagian === [] ? 'Ujian' : implode(' - ', $bagian);
    }

    /**
     * Format `UJ-2026-001`, mengambil urutan tertinggi agar kode yang dihapus tidak bertabrakan.
     */
    public function kodeBerikutnya(SchoolEvent $event): string
    {
        $tahun = AcademicYear::find($event->academic_year_id);
        $tahunAngka = $tahun ? substr($tahun->name, 0, 4) : (string) now()->year;
        $awalan = 'UJ-'.$tahunAngka.'-';

        // Cari lintas event pada tahun ajaran yang sama agar kode unik di daftar sekolah.
        $terakhir = Exam::query()
            ->where('code', 'like', $awalan.'%')
            ->orderByDesc('code')
            ->value('code');

        $urut = $terakhir ? ((int) substr($terakhir, -3)) + 1 : 1;

        return $awalan.str_pad((string) $urut, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Baca question_package_id terpasang dari event_subjects secara langsung
     * agar modul Exam tidak bergantung pada model modul lain (DomainBoundariesTest).
     */
    private function paketMapelEvent(int $eventId, int $subjectId): ?int
    {
        $terpasang = DB::table('event_subjects')
            ->where('event_id', $eventId)
            ->where('subject_id', $subjectId)
            ->value('question_package_id');

        return $terpasang === null ? null : (int) $terpasang;
    }

    /**
     * Sinkronkan dan bekukan paket soal mapel saat sesi disiapkan.
     * Dijalankan di sisi Exam agar modul Question tidak bergantung balik ke Exam.
     */
    public function bekukanPaketMapel(ExamSession $sesi): void
    {
        $ujian = $sesi->exam;

        if ($ujian === null) {
            return;
        }

        $terpasang = $this->paketMapelEvent((int) $ujian->event_id, (int) $ujian->subject_id);

        if ($terpasang !== null && $terpasang !== (int) $ujian->question_package_id) {
            $ujian->forceFill(['question_package_id' => $terpasang])->save();
        }

        $pembeku = app(PembekuPaket::class);
        $sasaran = collect($pembeku->paketUntukUjian($ujian))
            ->pluck('package_id')
            ->sort()
            ->values()
            ->all();

        $terbeku = DB::table('exam_questions')
            ->where('exam_id', $ujian->id)
            ->whereNotNull('question_package_id')
            ->distinct()
            ->pluck('question_package_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($sasaran === [] || $sasaran === $terbeku) {
            return;
        }

        // PembekuPaket menghapus snapshot yang belum dipakai attempt dan melempar ValidationException jika paket kosong.
        $this->bekukanPaket($ujian);
    }

    /**
     * Bekukan snapshot butir soal ke ujian.
     * Ujian boleh dibuat tanpa paket; paket yang dipasang belakangan dibekukan lewat bekukanPaketMapel().
     */
    public function bekukanPaket(Exam $ujian): void
    {
        $pembeku = app(PembekuPaket::class);

        if ($ujian->question_package_id === null && $pembeku->paketUntukUjian($ujian) === []) {
            Log::info('Ujian dibuat tanpa paket soal - snapshot dilewati.', [
                'exam_id' => $ujian->id,
                'code' => $ujian->code,
            ]);

            return;
        }

        $jumlah = $pembeku->bekukan($ujian);

        Log::info('Paket soal dibekukan ke ujian.', [
            'exam_id' => $ujian->id,
            'code' => $ujian->code,
            'question_package_id' => $ujian->question_package_id,
            'butir' => $jumlah,
        ]);
    }

    /**
     * Daftar kosong berarti berlaku untuk seluruh peserta event, bukan tanpa peserta.
     *
     * @param  array<int, int>  $classId
     */
    private function simpanKelas(Exam $ujian, array $classId): void
    {
        $ujian->classes()->delete();

        if ($classId === []) {
            return;
        }

        // SchoolScope menyaring kelas milik sekolah lain secara diam-diam.
        $sah = SchoolClass::query()
            ->whereIn('id', $classId)
            ->pluck('id')
            ->all();

        foreach ($sah as $id) {
            $ujian->classes()->create([
                'school_id' => $ujian->school_id,
                'class_id' => $id,
            ]);
        }
    }
}
