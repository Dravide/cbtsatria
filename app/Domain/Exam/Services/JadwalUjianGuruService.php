<?php

namespace App\Domain\Exam\Services;

use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventSubject;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Enums\StatusSesi;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Question\Contracts\JadwalUjianGuru;
use App\Domain\Question\Enums\StatusPaket;
use App\Domain\Question\Enums\StatusSoal;
use App\Domain\Question\Models\Question;
use App\Domain\Question\Models\QuestionPackage;
use Illuminate\Support\Collection;

/**
 * Menyusun jadwal ujian dan kesiapan soal/paket untuk beranda Guru.
 *
 * Tinggal di modul Exam karena modul inilah yang diizinkan membaca Event,
 * Exam, Question, dan Academic sekaligus (lihat DomainBoundariesTest).
 */
class JadwalUjianGuruService implements JadwalUjianGuru
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function daftarUntukGuru(int $teacherId, int $schoolId): array
    {
        $mapelIds = TeachingAssignment::query()
            ->where('teacher_id', $teacherId)
            ->pluck('subject_id')
            ->unique()
            ->values();

        if ($mapelIds->isEmpty()) {
            return [];
        }

        $events = SchoolEvent::query()
            ->where('school_id', $schoolId)
            ->whereIn('status', [
                EventStatus::Draft->value,
                EventStatus::Preparation->value,
                EventStatus::Ready->value,
                EventStatus::Ongoing->value,
            ])
            ->orderBy('start_at')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if ($events->isEmpty()) {
            return [];
        }

        $eventIds = $events->keys()->all();

        $eventSubjects = EventSubject::query()
            ->where('school_id', $schoolId)
            ->whereIn('event_id', $eventIds)
            ->whereIn('subject_id', $mapelIds)
            ->with('subject:id,name')
            ->get();

        $exams = Exam::query()
            ->where('school_id', $schoolId)
            ->whereIn('event_id', $eventIds)
            ->whereIn('subject_id', $mapelIds)
            ->with([
                'subject:id,name',
                'sessions' => fn ($q) => $q
                    ->where('status', '!=', StatusSesi::Batal->value)
                    ->orderBy('access_opens_at')
                    ->orderBy('session_number'),
            ])
            ->get();

        $soalPerMapel = Question::query()
            ->where('school_id', $schoolId)
            ->whereIn('subject_id', $mapelIds)
            ->where('status', '!=', StatusSoal::Arsip->value)
            ->selectRaw('subject_id, COUNT(*) as total')
            ->groupBy('subject_id')
            ->pluck('total', 'subject_id');

        $paketPerMapel = QuestionPackage::query()
            ->where('school_id', $schoolId)
            ->whereIn('subject_id', $mapelIds)
            ->withCount('butir')
            ->orderByDesc('id')
            ->get()
            ->groupBy('subject_id');

        $pasangan = $this->gabungkanPasangan($eventSubjects, $exams);

        $hasil = [];

        foreach ($pasangan as $entri) {
            /** @var SchoolEvent|null $event */
            $event = $events->get($entri['event_id']);
            if ($event === null) {
                continue;
            }

            $mapelId = $entri['subject_id'];
            $jumlahSoalBank = (int) ($soalPerMapel->get($mapelId) ?? 0);
            /** @var Collection<int, QuestionPackage> $daftarPaket */
            $daftarPaket = $paketPerMapel->get($mapelId, collect());

            $idPaketTerpasang = $entri['question_package_id'];
            $paketTerpasang = $idPaketTerpasang !== null
                ? $daftarPaket->firstWhere('id', $idPaketTerpasang)
                : null;

            $sesi = $entri['sessions']
                ->sortBy(fn (ExamSession $s) => [$s->access_opens_at?->timestamp ?? PHP_INT_MAX, $s->session_number])
                ->values()
                ->map(fn (ExamSession $s) => [
                    'id' => $s->id,
                    'label' => $s->label(),
                    'mulai' => $s->access_opens_at?->toIso8601String(),
                    'selesai' => $s->hard_end_at?->toIso8601String(),
                    'mulai_iso' => $s->access_opens_at?->toIso8601String(),
                    'durasi_menit' => (int) $s->duration_minutes,
                    'susulan' => $s->susulan(),
                    'status' => $s->status->value,
                ])
                ->all();

            $hasil[] = [
                'event_id' => $event->id,
                'event_nama' => $event->name,
                'event_status' => $event->status->value,
                'event_status_label' => $event->status->label(),
                'event_mulai' => $event->start_at?->toIso8601String(),
                'event_selesai' => $event->end_at?->toIso8601String(),
                'mapel_id' => $mapelId,
                'mapel_nama' => $entri['subject_name'],
                'sesi' => $sesi,
                'jumlah_soal_bank' => $jumlahSoalBank,
                'jumlah_paket' => $daftarPaket->count(),
                'paket_terpasang' => $paketTerpasang ? [
                    'id' => $paketTerpasang->id,
                    'nama' => $paketTerpasang->name,
                    'status' => $paketTerpasang->status->value,
                    'butir' => (int) $paketTerpasang->butir_count,
                ] : null,
                'kesiapan' => $this->evaluasiKesiapan(
                    $jumlahSoalBank,
                    $daftarPaket,
                    $paketTerpasang,
                    $idPaketTerpasang !== null,
                ),
            ];
        }

        usort($hasil, function (array $a, array $b): int {
            $waktuA = $a['sesi'][0]['mulai_iso'] ?? $a['event_mulai'] ?? '9999-12-31';
            $waktuB = $b['sesi'][0]['mulai_iso'] ?? $b['event_mulai'] ?? '9999-12-31';

            return [$waktuA, $a['mapel_nama']] <=> [$waktuB, $b['mapel_nama']];
        });

        return $hasil;
    }

    /**
     * Gabungkan EventSubject dan Exam berdasarkan (event_id, subject_id) agar
     * jadwal sesi maupun status pemasangan paket terbaca utuh.
     *
     * @param  Collection<int, EventSubject>  $eventSubjects
     * @param  Collection<int, Exam>  $exams
     * @return array<string, array{
     *     event_id: int,
     *     subject_id: int,
     *     subject_name: string,
     *     question_package_id: ?int,
     *     sessions: Collection<int, ExamSession>,
     * }>
     */
    private function gabungkanPasangan(Collection $eventSubjects, Collection $exams): array
    {
        $peta = [];

        foreach ($eventSubjects as $es) {
            $kunci = $es->event_id.':'.$es->subject_id;
            $peta[$kunci] = [
                'event_id' => (int) $es->event_id,
                'subject_id' => (int) $es->subject_id,
                'subject_name' => $es->subject?->name ?? 'Mapel',
                'question_package_id' => $es->question_package_id !== null ? (int) $es->question_package_id : null,
                'sessions' => collect(),
            ];
        }

        foreach ($exams as $exam) {
            $kunci = $exam->event_id.':'.$exam->subject_id;
            if (! isset($peta[$kunci])) {
                $peta[$kunci] = [
                    'event_id' => (int) $exam->event_id,
                    'subject_id' => (int) $exam->subject_id,
                    'subject_name' => $exam->subject?->name ?? 'Mapel',
                    'question_package_id' => $exam->question_package_id !== null ? (int) $exam->question_package_id : null,
                    'sessions' => collect(),
                ];
            } elseif ($peta[$kunci]['question_package_id'] === null && $exam->question_package_id !== null) {
                $peta[$kunci]['question_package_id'] = (int) $exam->question_package_id;
            }

            $peta[$kunci]['sessions'] = $peta[$kunci]['sessions']->concat($exam->sessions);
        }

        return $peta;
    }

    /**
     * @param  Collection<int, QuestionPackage>  $daftarPaket
     * @return array{
     *     kode: 'siap'|'belum_ada_soal'|'belum_ada_paket'|'paket_belum_selesai'|'belum_dipasang',
     *     nada: 'ok'|'warn'|'bad',
     *     pesan: string,
     *     aksi_label: string,
     *     aksi_href: string,
     * }
     */
    private function evaluasiKesiapan(
        int $jumlahSoalBank,
        Collection $daftarPaket,
        ?QuestionPackage $paketTerpasang,
        bool $adaIdPaketTerpasang,
    ): array {
        if ($jumlahSoalBank === 0) {
            return [
                'kode' => 'belum_ada_soal',
                'nada' => 'bad',
                'pesan' => 'Soal mapel ini belum dibuat di bank soal. Segera buat soal dan paket soal.',
                'aksi_label' => 'Buat soal baru',
                'aksi_href' => '/guru/bank-soal/baru',
            ];
        }

        if ($daftarPaket->isEmpty()) {
            return [
                'kode' => 'belum_ada_paket',
                'nada' => 'bad',
                'pesan' => 'Belum ada paket soal untuk mapel ini. Segera buat paket soal.',
                'aksi_label' => 'Buat paket soal',
                'aksi_href' => '/guru/paket',
            ];
        }

        if (! $adaIdPaketTerpasang || $paketTerpasang === null) {
            $paketSiap = $daftarPaket->first(
                fn (QuestionPackage $p) => $p->status === StatusPaket::Siap && (int) $p->butir_count > 0,
            );

            if ($paketSiap === null) {
                /** @var QuestionPackage $draf */
                $draf = $daftarPaket->first();

                return [
                    'kode' => 'paket_belum_selesai',
                    'nada' => 'warn',
                    'pesan' => 'Belum ada paket terpasang dan paket yang ada masih draf/kosong. Segera selesaikan jumlah butir paket soal.',
                    'aksi_label' => 'Selesaikan paket soal',
                    'aksi_href' => '/guru/paket/'.$draf->id,
                ];
            }

            return [
                'kode' => 'belum_dipasang',
                'nada' => 'warn',
                'pesan' => 'Belum ada paket soal yang dipasang ke event ini (paket siap sudah tersedia).',
                'aksi_label' => 'Lihat paket soal',
                'aksi_href' => '/guru/paket',
            ];
        }

        $butir = (int) $paketTerpasang->butir_count;
        if ($butir === 0 || $paketTerpasang->status !== StatusPaket::Siap) {
            $alasan = $butir === 0 ? 'masih kosong (0 butir)' : "masih berstatus draf ({$butir} butir)";

            return [
                'kode' => 'paket_belum_selesai',
                'nada' => 'warn',
                'pesan' => "Paket terpasang \"{$paketTerpasang->name}\" {$alasan}. Segera selesaikan jumlah paket soal.",
                'aksi_label' => 'Selesaikan paket soal',
                'aksi_href' => '/guru/paket/'.$paketTerpasang->id,
            ];
        }

        return [
            'kode' => 'siap',
            'nada' => 'ok',
            'pesan' => "Paket \"{$paketTerpasang->name}\" siap ({$butir} butir soal).",
            'aksi_label' => 'Lihat paket',
            'aksi_href' => '/guru/paket/'.$paketTerpasang->id,
        ];
    }
}
