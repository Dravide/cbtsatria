<?php

namespace App\Domain\Grading\Support;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Academic\Models\TeachingAssignment;
use App\Domain\Event\Models\EventClass;
use App\Domain\Event\Models\EventTeacherAssignment;
use App\Domain\Exam\Models\Exam;
use Illuminate\Support\Collection;

/**
 * Resolusi kelas yang diampu seorang Guru pada ujian maupun event tertentu.
 *
 * Dipakai bersama oleh `KoreksiController` dan `NilaiController` agar cakupan
 * kelas guru identik di seluruh layar koreksi dan nilai (termasuk pada ujian
 * gabungan lintas tingkat yang memakai satu `Exam`).
 */
class AmpuanKelasGuru
{
    /**
     * Mata pelajaran dan kelas yang diampu guru, dikelompokkan per nama mapel.
     *
     * @return array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>
     */
    public static function daftar(int $guruId): array
    {
        $kelompok = [];

        $tambah = function (?string $namaMapel, ?SchoolClass $kelas) use (&$kelompok): void {
            $nama = trim((string) $namaMapel);

            if ($nama === '') {
                return;
            }

            if (! isset($kelompok[$nama])) {
                $kelompok[$nama] = [];
            }

            if ($kelas !== null) {
                $kelompok[$nama][(int) $kelas->id] = [
                    'id' => (string) $kelas->id,
                    'label' => $kelas->name,
                ];
            }
        };

        TeachingAssignment::query()
            ->where('teacher_id', $guruId)
            ->with(['subject:id,name', 'kelas:id,name'])
            ->get()
            ->each(fn (TeachingAssignment $t) => $tambah($t->subject?->name, $t->kelas));

        EventTeacherAssignment::query()
            ->where('teacher_id', $guruId)
            ->with(['subject:id,name', 'kelas:id,name'])
            ->get()
            ->each(fn (EventTeacherAssignment $e) => $tambah($e->subject?->name, $e->kelas));

        ksort($kelompok, SORT_NATURAL | SORT_FLAG_CASE);

        $hasil = [];

        foreach ($kelompok as $mapel => $daftarKelas) {
            $kelas = array_values($daftarKelas);
            usort($kelas, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

            $hasil[] = [
                'mapel' => $mapel,
                'kelas' => $kelas,
            ];
        }

        return $hasil;
    }

    /**
     * @param  array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>  $ampuan
     * @return array<int, int>
     */
    public static function idKelasDari(array $ampuan, ?string $mapel): array
    {
        $ids = [];

        foreach ($ampuan as $satu) {
            if ($mapel !== null && $satu['mapel'] !== $mapel) {
                continue;
            }

            foreach ($satu['kelas'] as $k) {
                $ids[] = (int) $k['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Daftar ID kelas diampu guru untuk satu ujian.
     *
     * @param  array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>|null  $ampuan
     * @param  array<int, int>|null  $eventClassIds
     * @return array<int, int>
     */
    public static function untukUjianIds(
        int $guruId,
        Exam $ujian,
        ?array $ampuan = null,
        ?array $eventClassIds = null,
    ): array {
        $namaMapel = $ujian->subject?->name;
        $ampuan ??= self::daftar($guruId);
        $ids = $namaMapel !== null ? self::idKelasDari($ampuan, $namaMapel) : [];

        $ujian->loadMissing('classes:id,exam_id,class_id');
        $examClassIds = $ujian->classes
            ->pluck('class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $cakupanKelasUjian = $examClassIds !== []
            ? $examClassIds
            : ($eventClassIds ?? EventClass::query()
                ->where('event_id', $ujian->event_id)
                ->pluck('class_id')
                ->map(fn ($id) => (int) $id)
                ->all());

        if ($ids !== []) {
            return $cakupanKelasUjian !== []
                ? array_values(array_intersect($ids, $cakupanKelasUjian))
                : $ids;
        }

        // Cadangan bila penugasan hanya lewat EventTeacherAssignment tanpa class_id.
        return $cakupanKelasUjian;
    }

    /**
     * Peta `[exam_id => class_id[]]` untuk sekumpulan ujian milik guru tanpa query N+1.
     *
     * @param  Collection<int, Exam>  $daftar
     * @param  array<int, array{mapel: string, kelas: array<int, array{id: string, label: string}>}>|null  $ampuan
     * @return array<int, array<int, int>>
     */
    public static function petaUntukUjianBanyak(
        int $guruId,
        Collection $daftar,
        ?array $ampuan = null,
        ?int $filterKelasId = null,
    ): array {
        if ($daftar->isEmpty()) {
            return [];
        }

        $ampuan ??= self::daftar($guruId);
        $daftar->loadMissing('classes:id,exam_id,class_id');

        $eventClasses = EventClass::query()
            ->whereIn('event_id', $daftar->pluck('event_id')->filter()->unique()->all())
            ->get(['event_id', 'class_id'])
            ->groupBy('event_id');

        $kelasPerUjian = [];

        foreach ($daftar as $satu) {
            $eventIds = ($eventClasses->get($satu->event_id) ?? collect())
                ->pluck('class_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $idsUjian = self::untukUjianIds($guruId, $satu, $ampuan, $eventIds);

            if ($filterKelasId !== null) {
                $kelasPerUjian[$satu->id] = in_array($filterKelasId, $idsUjian, true) ? [$filterKelasId] : [];
            } else {
                $kelasPerUjian[$satu->id] = $idsUjian;
            }
        }

        return $kelasPerUjian;
    }

    /**
     * Daftar kelas diampu guru untuk satu ujian, dipakai penyaring pada layar.
     *
     * @return array<int, array{id: string, label: string}>
     */
    public static function opsiKelasUjian(int $guruId, Exam $ujian): array
    {
        $terpakai = self::untukUjianIds($guruId, $ujian);

        if ($terpakai === []) {
            return [];
        }

        $kelas = SchoolClass::query()
            ->whereIn('id', $terpakai)
            ->get(['id', 'name'])
            ->map(fn (SchoolClass $k) => ['id' => (string) $k->id, 'label' => $k->name])
            ->all();

        usort($kelas, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

        return $kelas;
    }
}
