<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventNotification;
use App\Domain\Event\Services\NotifikasiEventService;
use App\Domain\Exam\Enums\StatusSesi;
use Illuminate\Support\Facades\DB;

/**
 * Deteksi lonjakan peserta terputus secara bersamaan pada satu ruang sesi.
 *
 * Dijalankan periodik oleh penjadwal `event:sinkron-status` atau dapat dipanggil langsung
 * untuk menghasilkan notifikasi kritis `terputus_massal` dengan cooldown per ruang.
 */
class DeteksiTerputusMassal
{
    public const AMBANG_MINIMAL = 3;

    public const AMBANG_PERSEN = 0.30;

    public const JEDA_DENYUT_DETIK = 90;

    public const COOLDOWN_DETIK = 600;

    public function __construct(
        private readonly NotifikasiEventService $notifikasi,
    ) {}

    public function periksa(?int $schoolId = null): int
    {
        $batas = now()->subSeconds(self::JEDA_DENYUT_DETIK);

        $ruangBermasalah = DB::table('exam_attempts as ea')
            ->join('exam_participants as ep', 'ep.id', '=', 'ea.exam_participant_id')
            ->join('exam_session_rooms as esr', 'esr.id', '=', 'ep.exam_session_room_id')
            ->join('event_rooms as er', 'er.id', '=', 'esr.event_room_id')
            ->join('rooms as r', 'r.id', '=', 'er.room_id')
            ->join('exam_sessions as es', 'es.id', '=', 'ep.exam_session_id')
            ->join('exams as ex', 'ex.id', '=', 'es.exam_id')
            ->join('school_events as se', 'se.id', '=', 'ex.event_id')
            ->where('se.status', EventStatus::Ongoing->value)
            ->whereIn('es.status', [StatusSesi::Siap->value, StatusSesi::Berjalan->value])
            ->where('ea.status', ExamAttempt::STATUS_BERJALAN)
            ->when($schoolId !== null, fn ($q) => $q->where('se.school_id', $schoolId))
            ->groupBy('se.school_id', 'ex.event_id', 'es.id', 'esr.id', 'r.code')
            ->selectRaw('se.school_id, ex.event_id, es.id as exam_session_id, esr.id as exam_session_room_id, r.code as room_code')
            ->selectRaw('COUNT(*) as total_berjalan')
            ->selectRaw(
                'SUM(CASE WHEN COALESCE(ea.last_heartbeat_at, ea.started_at) < ? THEN 1 ELSE 0 END) as total_terputus',
                [$batas],
            )
            ->get();

        $tercatat = 0;

        foreach ($ruangBermasalah as $baris) {
            $total = (int) $baris->total_berjalan;
            $putus = (int) $baris->total_terputus;

            if ($putus < self::AMBANG_MINIMAL) {
                continue;
            }

            if ($putus < 5 && ($putus / max(1, $total)) < self::AMBANG_PERSEN) {
                continue;
            }

            $notif = $this->notifikasi->catatJikaBelumAda([
                'school_id' => (int) $baris->school_id,
                'event_id' => (int) $baris->event_id,
                'exam_session_id' => (int) $baris->exam_session_id,
                'exam_session_room_id' => (int) $baris->exam_session_room_id,
                'jenis' => EventNotification::JENIS_TERPUTUS,
                'tingkat' => EventNotification::TINGKAT_BAD,
                'judul' => 'Lonjakan peserta terputus',
                'pesan' => "{$baris->room_code}: {$putus} dari {$total} peserta aktif terputus (>".self::JEDA_DENYUT_DETIK.' detik tanpa denyut).',
                'konteks_label' => "PUTUS · {$baris->room_code}",
                'tautan' => "/admin/events/{$baris->event_id}/monitoring/ruang/{$baris->exam_session_room_id}",
            ], self::COOLDOWN_DETIK);

            if ($notif !== null) {
                $tercatat++;
            }
        }

        return $tercatat;
    }
}
