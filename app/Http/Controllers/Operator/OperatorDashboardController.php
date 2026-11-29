<?php

namespace App\Http\Controllers\Operator;

use App\Domain\Attendance\Services\RingkasanDashboardEvent;
use App\Domain\Exam\Services\PeringatanHariH;
use App\Domain\Facility\Models\Room;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\School;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Beranda konsol Operator (/operator).
 *
 * Menampilkan ringkasan operasional sekolah, peringatan hari-H, dan akses
 * cepat ke pengelolaan peserta, ruang/penempatan, token, pantau ruang,
 * susulan, serta dokumen berita acara.
 */
class OperatorDashboardController
{
    public function __construct(
        private readonly PeringatanHariH $peringatan,
        private readonly RingkasanDashboardEvent $ringkasanEvent,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $school = School::findOrFail($user->school_id);
        $aktif = $request->session()->get('event_aktif');
        $eventId = $aktif === null ? null : (int) $aktif;

        return Inertia::render('Operator/Dashboard', [
            'sekolah' => [
                'nama' => $school->name,
                'npsn' => $school->npsn,
            ],
            'ringkasan' => [
                'siswa' => User::query()->where('role', Role::Student)->where('is_active', true)->count(),
                'guru' => User::query()->where('role', Role::Teacher)->count(),
                'pengawas' => User::query()->where('role', Role::Supervisor)->count(),
                'ruang' => Room::query()->where('status', 'aktif')->count(),
            ],
            'event_aktif_id' => $eventId,
            'peringatan' => $this->peringatan->untukEventAktif($eventId),
            'event_ringkasan' => $this->ringkasanEvent->untukEventAktif($eventId),
        ]);
    }
}
