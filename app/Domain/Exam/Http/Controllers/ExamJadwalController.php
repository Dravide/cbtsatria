<?php

namespace App\Domain\Exam\Http\Controllers;

use App\Domain\Academic\Models\SchoolClass;
use App\Domain\Audit\Services\ActivityLogger;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\Exam;
use App\Domain\Exam\Models\ExamClass;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use App\Domain\Exam\Services\ExamRegistrar;
use App\Domain\Exam\Services\ExamSusulanService;
use App\Domain\Exam\Services\KonflikJadwal;
use App\Domain\Exam\Services\PenempatanService;
use App\Domain\Exam\Services\SesiService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Pengelolaan ujian, sesi, validasi konflik jadwal, dan pendaftaran peserta susulan per event. */
class ExamJadwalController
{
    public function index(SchoolEvent $event, KonflikJadwal $konflik, PenempatanService $penempatan, ExamSusulanService $susulan): Response
    {
        Gate::authorize('view', $event);

        return Inertia::render('Admin/Event/Jadwal', $this->muatanJadwal($event, $konflik, $penempatan, $susulan));
    }

    public function pdf(SchoolEvent $event): HttpResponse
    {
        Gate::authorize('view', $event);
        $event->loadMissing(['school', 'academicYear', 'semester']);

        $sesi = ExamSession::query()
            ->whereIn('exam_id', $event->exams()->pluck('id'))
            ->with(['exam.subject:id,code,name'])
            ->orderBy('access_opens_at')
            ->orderBy('session_number')
            ->get();

        $baris = $sesi->map(function (ExamSession $s): array {
            return [
                'hari_tanggal' => $s->access_opens_at?->locale('id')->translatedFormat('l, d M Y') ?? '—',
                'waktu' => $s->access_opens_at
                    ? $s->access_opens_at->format('H:i').'–'.($s->hard_end_at?->format('H:i') ?? '?')
                    : '—',
                'sesi' => $s->label(),
                'mapel' => $s->exam?->subject?->name ?? $s->exam?->title ?? 'Ujian',
            ];
        })->all();

        $kode = preg_replace('/[^A-Za-z0-9\-_]+/', '-', strtolower($event->code)) ?: (string) $event->id;

        return Pdf::loadView('laporan.jadwal-event', [
            'sekolah' => $event->school,
            'event' => $event,
            'baris' => $baris,
            'dicetak' => now()->format('d/m/Y H:i'),
        ])
            ->setPaper('a4', 'portrait')
            ->download("jadwal-{$kode}.pdf");
    }

    public function sesi(
        SchoolEvent $event,
        Exam $ujian,
        KonflikJadwal $konflik,
        PenempatanService $penempatan,
        ExamSusulanService $susulan,
    ): Response {
        Gate::authorize('view', $event);

        if ((int) $ujian->event_id !== (int) $event->id) {
            abort(404);
        }

        $muatan = $this->muatanJadwal($event, $konflik, $penempatan, $susulan);

        $ujianAktif = collect($muatan['ujian'])->firstWhere('id', $ujian->id);

        if ($ujianAktif === null) {
            abort(404);
        }

        $barisUjian = collect($muatan['baris'])
            ->where('ujian_id', $ujian->id)
            ->values()
            ->all();

        $sesiIds = collect($barisUjian)->pluck('id')->all();

        $temuanUjian = collect($muatan['temuan'])
            ->filter(fn (array $t) => $t['sesi_id'] === null || in_array($t['sesi_id'], $sesiIds, true))
            ->values()
            ->all();

        return Inertia::render('Admin/Event/Sesi', [
            ...$muatan,
            'ujian_aktif' => $ujianAktif,
            'baris' => $barisUjian,
            'temuan' => $temuanUjian,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function muatanJadwal(
        SchoolEvent $event,
        KonflikJadwal $konflik,
        PenempatanService $penempatan,
        ExamSusulanService $susulan,
    ): array {

        $ujian = $event->exams()
            ->with('subject:id,code,name')
            ->withCount('sessions')
            ->orderBy('code')
            ->get();

        $sesi = ExamSession::query()
            ->whereIn('exam_id', $ujian->pluck('id'))
            ->with([
                'exam:id,code,title,event_id,subject_id',
                'exam.subject:id,code,name',
                'rooms.eventRoom.room:id,code,name',
            ])
            ->orderBy('access_opens_at')
            ->orderBy('exam_id')
            ->orderBy('session_number')
            ->get();

        // Hitung label sekali untuk seluruh ujian agar tidak N+1 per sesi.
        $label = $this->labelUjian($ujian);

        // Muat kelas sasaran sekaligus; panel ubah perlu nilai awal karena daftar kosong dianggap semua peserta event.
        $kelasUjian = ExamClass::query()
            ->whereIn('exam_id', $ujian->pluck('id'))
            ->get()
            ->groupBy('exam_id');

        $semuaTemuan = $konflik->periksa($event);

        $perSesi = [];

        foreach ($semuaTemuan as $temuan) {
            if ($temuan['sesi_id'] !== null) {
                $perSesi[$temuan['sesi_id']][] = [
                    'jenis' => $temuan['jenis'],
                    'pesan' => $temuan['pesan'],
                ];
            }
        }

        $terisi = ExamParticipant::query()
            ->whereIn('exam_session_id', $sesi->pluck('id'))
            ->where('status', ExamParticipant::STATUS_TERDAFTAR)
            ->selectRaw('exam_session_id, count(*) as jumlah')
            ->groupBy('exam_session_id')
            ->pluck('jumlah', 'exam_session_id');

        return [
            'event' => $this->ringkas($event),

            'baris' => $sesi->map(fn (ExamSession $s) => [
                'id' => $s->id,
                'label' => $s->label(),
                'tanggal' => $s->access_opens_at?->format('d M'),
                'jam' => $s->access_opens_at?->format('H:i'),
                'selesai' => $s->hard_end_at?->format('H:i'),
                'ujian_id' => $s->exam_id,
                'ujian' => $label[$s->exam_id] ?? '—',
                'ruang' => $s->rooms->count(),
                'ruang_kode' => $s->rooms
                    ->map(fn (ExamSessionRoom $r) => $r->eventRoom?->room?->code)
                    ->filter()
                    ->values()
                    ->all(),
                'peserta' => (int) ($terisi[$s->id] ?? 0),
                'status' => $s->status->value,
                'status_label' => $s->status->label(),

                'jenis' => $s->jenis?->value ?? 'utama',
                'susulan' => $s->susulan(),

                'dibatalkan_pada' => $s->cancelled_at?->toIso8601String(),
                'alasan_batal' => $s->cancel_reason,

                // Format Y-m-d\TH:i terpisah untuk input datetime-local di panel ubah.
                'buka_iso' => $s->access_opens_at?->format('Y-m-d\TH:i'),
                'tutup_iso' => $s->access_closes_at?->format('Y-m-d\TH:i'),
                'akhir_iso' => $s->hard_end_at?->format('Y-m-d\TH:i'),
                // Kirim event_room_id (bukan exam_session_room_id) sesuai input SesiService.
                'ruang_id' => $s->rooms
                    ->map(fn (ExamSessionRoom $r) => $r->event_room_id)
                    ->values()
                    ->all(),

                'gelombang' => $s->rooms
                    ->filter(fn (ExamSessionRoom $r) => $r->wave_number !== null)
                    ->groupBy('wave_number')
                    ->sortKeys()
                    ->map(function (Collection $kelompok, int $nomor) use ($s): array {
                        $urut = $kelompok->sortBy(
                            fn (ExamSessionRoom $r) => $r->eventRoom?->room?->code ?? "R-{$r->event_room_id}",
                            SORT_NATURAL | SORT_FLAG_CASE,
                        )->values();
                        $pertama = $urut->first();
                        $terakhir = $urut->last();

                        return [
                            'nomor' => (int) $nomor,
                            'mulai' => $pertama?->bukaEfektif($s)?->format('H:i'),
                            'selesai' => $pertama?->akhirEfektif($s)?->format('H:i'),
                            'buka_iso' => $pertama?->bukaEfektif($s)?->format('Y-m-d\TH:i'),
                            'tutup_iso' => $pertama?->tutupEfektif($s)?->format('Y-m-d\TH:i'),
                            'akhir_iso' => $pertama?->akhirEfektif($s)?->format('Y-m-d\TH:i'),
                            'ruang_awal' => $pertama?->eventRoom?->room?->code,
                            'ruang_akhir' => $terakhir?->eventRoom?->room?->code,
                            'jumlah_ruang' => $urut->count(),
                        ];
                    })
                    ->values()
                    ->all(),

                'bentrok' => $perSesi[$s->id] ?? [],
            ])->all(),

            'temuan' => collect($semuaTemuan)->map(fn (array $t) => [
                'jenis' => $t['jenis'],
                'pesan' => $t['pesan'],
                'sesi_id' => $t['sesi_id'],
            ])->all(),

            'validasi' => $konflik->ringkas($event),

            'ujian' => $ujian->map(fn (Exam $u) => [
                'id' => $u->id,
                'kode' => $u->code,
                'judul' => $u->title,
                'mapel' => $u->subject?->name,
                'mapel_id' => $u->subject_id,
                // Penanda apakah paket soal sudah dibekukan (menentukan apakah mapel masih boleh diganti).
                'ada_paket' => $u->question_package_id !== null,
                'jenis' => $u->exam_type,
                'durasi' => $u->duration_minutes,
                'minimal' => $u->min_duration_minutes,
                'instruksi' => $u->instructions,
                'percobaan' => $u->max_attempts,
                'acak_soal' => $u->shuffle_questions,
                'urut_jenis_soal' => $u->group_questions_by_type,
                'acak_opsi' => $u->shuffle_options,
                'boleh_kembali' => $u->allow_back_navigation,
                'boleh_terlambat' => $u->allow_late_entry,
                'kelas_id' => ($kelasUjian->get($u->id) ?? collect())
                    ->pluck('class_id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all(),

                // Tingkat kelas sasaran untuk membedakan ujian mapel sama di tingkat berbeda.
                'tingkat' => ($kelasUjian->get($u->id) ?? collect())
                    ->map(fn ($k) => $k->kelas?->grade_level)
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all(),
                'sesi' => (int) $u->sessions_count,
            ])->all(),

            // Hanya tawarkan ruang milik event ini karena composite FK menolak ruang event lain.
            'ruang' => $event->rooms()->with('room:id,code,name,capacity')->get()
                ->sortBy(
                    fn (EventRoom $r) => $r->room?->code ?? "R-{$r->id}",
                    SORT_NATURAL | SORT_FLAG_CASE,
                )
                ->values()
                ->map(fn (EventRoom $r) => [
                    'id' => $r->id,
                    'kode' => $r->room?->code,
                    'nama' => $r->room?->name,
                    'kapasitas' => $r->kapasitasEfektif(),
                    'status' => $r->status,
                ])->all(),

            'kelas' => SchoolClass::query()
                ->whereIn('id', $event->classes()->pluck('class_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'grade_level'])
                ->map(fn (SchoolClass $k) => [
                    'id' => $k->id,
                    'nama' => $k->name,
                    'tingkat' => $k->grade_level,
                ])
                ->all(),

            // Sertakan tingkat agar mapel dengan nama sama antar tingkat bisa dibedakan.
            'mapel' => $event->subjects()->with('subject:id,code,name,grade_level')->get()
                ->map(fn ($s) => [
                    'id' => $s->subject?->id,
                    'kode' => $s->subject?->code,
                    'nama' => $s->subject?->name,
                    'tingkat' => $s->subject?->grade_level,
                    'ada_paket' => $s->question_package_id !== null,
                ])
                ->filter(fn (array $m) => $m['id'] !== null)
                ->values()
                ->all(),

            'susulan_kandidat' => $ujian
                ->mapWithKeys(fn (Exam $u) => [$u->id => $susulan->kandidat($u)])
                ->all(),

            'susulan_tingkat' => $ujian
                ->mapWithKeys(fn (Exam $u) => [$u->id => $susulan->ringkasanTingkat($u)])
                ->all(),

            'angka' => [
                'ujian' => $ujian->count(),
                'sesi' => $sesi->count(),
                'konflik' => count($semuaTemuan),
                'belum_ditempatkan' => $penempatan->belumDitempatkan($event),
            ],
        ];
    }

    public function simpanUjian(
        Request $request,
        SchoolEvent $event,
        ExamRegistrar $registrar,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('create', Exam::class);

        $data = $request->validate([
            'subject_id' => ['required', 'integer'],

            // Judul opsional; jika kosong dibangkitkan otomatis oleh ExamRegistrar::buat().
            'title' => ['nullable', 'string', 'max:120'],
            'exam_type' => ['nullable', 'string', 'max:60'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'min_duration_minutes' => [
                'nullable', 'integer', 'min:1', 'max:600',
                Rule::when(
                    fn () => $request->filled('duration_minutes'),
                    ['lte:duration_minutes'],
                ),
            ],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:10'],
            'class_id' => ['nullable', 'array'],
            'class_id.*' => ['integer'],

            'shuffle_questions' => ['nullable', 'boolean'],
            'group_questions_by_type' => ['nullable', 'boolean'],
            'shuffle_options' => ['nullable', 'boolean'],
            'allow_back_navigation' => ['nullable', 'boolean'],
            'allow_late_entry' => ['nullable', 'boolean'],
        ], [
            'min_duration_minutes.lte' => 'Waktu minimal tidak boleh melebihi durasi ujian - siswa tidak akan pernah bisa mengumpulkan.',
            'min_duration_minutes.min' => 'Waktu minimal minimal 1 menit.',
        ]);

        // Pastikan mapel terdaftar di event ini (scope tenant saja tidak membatasi lintas event).
        $sah = $event->subjects()->where('subject_id', $data['subject_id'])->exists();

        if (! $sah) {
            return back()->with('galat', 'Mata pelajaran itu tidak ditetapkan di event ini.');
        }

        $ujian = $registrar->buat($event, $data, (int) $request->user()->id);

        $logger->log('Membuat ujian', $event, ['kode' => $ujian->code, 'judul' => $ujian->title]);

        return back()->with('sukses', "Ujian {$ujian->code} dibuat sebagai draft.");
    }

    public function ubahUjian(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamRegistrar $registrar,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $ujian);
        $this->pastikanMilikEvent($ujian->event_id, $event);

        $data = $request->validate([
            'subject_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:120'],
            'exam_type' => ['nullable', 'string', 'max:60'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'min_duration_minutes' => [
                'nullable', 'integer', 'min:1', 'max:600',
                Rule::when(
                    fn () => $request->filled('duration_minutes'),
                    ['lte:duration_minutes'],
                ),
            ],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:10'],
            'class_id' => ['nullable', 'array'],
            'class_id.*' => ['integer'],
            'shuffle_questions' => ['nullable', 'boolean'],
            'group_questions_by_type' => ['nullable', 'boolean'],
            'shuffle_options' => ['nullable', 'boolean'],
            'allow_back_navigation' => ['nullable', 'boolean'],
            'allow_late_entry' => ['nullable', 'boolean'],
        ], [
            'min_duration_minutes.lte' => 'Waktu minimal tidak boleh melebihi durasi ujian - siswa tidak akan pernah bisa mengumpulkan.',
            'min_duration_minutes.min' => 'Waktu minimal minimal 1 menit.',
        ]);

        // Cegah ganti mapel setelah paket dibekukan karena snapshot soal berasal dari mapel lama.
        if ((int) $data['subject_id'] !== (int) $ujian->subject_id
            && $ujian->question_package_id !== null) {
            throw ValidationException::withMessages([
                'subject_id' => 'Mata pelajaran tidak bisa diganti setelah paket soal dipasang: soal yang sudah dibekukan berasal dari mapel yang lama.',
            ]);
        }

        $sah = $event->subjects()->where('subject_id', $data['subject_id'])->exists();

        if (! $sah) {
            throw ValidationException::withMessages([
                'subject_id' => 'Mata pelajaran itu tidak ditetapkan di event ini.',
            ]);
        }

        $registrar->perbarui($ujian, $data);

        $logger->log('Memperbarui ujian', $event, ['kode' => $ujian->code]);

        return back()->with('sukses', 'Ujian tersimpan.');
    }

    /**
     * Hapus ujian yang belum punya sesi berjalan/selesai; sesi Draft/Siap dibersihkan lewat `SesiService::hapus()`.
     * Baris `exam_participants` ikut terhapus via ON DELETE CASCADE setelah `exam_session_id` dilepas oleh `SesiService::hapus()`.
     */
    public function hapusUjian(
        SchoolEvent $event,
        Exam $ujian,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('delete', $ujian);
        $this->pastikanMilikEvent($ujian->event_id, $event);

        $berjalan = $ujian->sessions()
            ->whereIn('status', ['berjalan', 'selesai'])
            ->count();

        if ($berjalan > 0) {
            return back()->with(
                'galat',
                "Ujian {$ujian->code} sudah punya {$berjalan} sesi yang berjalan atau selesai. ".
                'Batalkan sesinya alih-alih menghapus ujiannya, supaya nilai dan berita acaranya tetap tersimpan.',
            );
        }

        $kode = $ujian->code;
        $judul = $ujian->title;

        try {
            foreach ($ujian->sessions()->orderBy('id')->get() as $sesi) {
                $service->hapus($sesi);
            }
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $ujian->delete();

        $logger->log('Menghapus ujian', $event, ['kode' => $kode, 'judul' => $judul]);

        return back()->with('sukses', "Ujian {$kode} dihapus.");
    }

    public function simpanSesi(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('create', Exam::class);
        $this->pastikanMilikEvent($ujian->event_id, $event);

        try {
            $sesi = $service->buat($ujian, $this->validasiSesi($request));
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Membuat sesi ujian', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
        ]);

        return back()->with('sukses', "Sesi {$sesi->label()} pada {$ujian->code} dibuat.");
    }

    public function simpanSesiSusulan(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamSusulanService $susulan,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('create', Exam::class);
        $this->pastikanMilikEvent($ujian->event_id, $event);

        try {
            $sesi = $susulan->buatSesi($ujian, $this->validasiSesi($request));
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Membuat sesi susulan', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
        ]);

        return back()->with('sukses', "Sesi susulan {$sesi->label()} pada {$ujian->code} dibuat.");
    }

    public function bagiGelombangSesi(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('create', Exam::class);
        $this->pastikanMilikEvent($ujian->event_id, $event);

        $data = $request->validate([
            'access_opens_at' => ['required', 'date'],
            'access_closes_at' => ['required', 'date'],
            'hard_end_at' => ['required', 'date'],
            'jeda_menit' => ['required', 'integer', 'min:1', 'max:240'],
            'ruang_per_gelombang' => ['required', 'integer', 'min:1', 'max:200'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);

        try {
            $hasil = $service->bagiGelombang($ujian, $data);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Mengatur gelombang ruang di dalam sesi utama', $event, [
            'ujian' => $ujian->code,
            'sesi' => $hasil['sesi']->label(),
            'gelombang' => $hasil['jumlah_gelombang'],
            'jeda_menit' => (int) $data['jeda_menit'],
            'ruang_per_gelombang' => (int) $data['ruang_per_gelombang'],
        ]);

        return back()->with(
            'sukses',
            "{$hasil['sesi']->label()} pada {$ujian->code} dibagi menjadi {$hasil['jumlah_gelombang']} gelombang ruang (tetap 1 sesi utama, tanpa mengubah plot pengawas maupun kursi peserta).",
        );
    }

    public function resetGelombangSesi(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $service->resetGelombang($sesi);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Mereset gelombang ruang pada sesi utama', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
        ]);

        return back()->with('sukses', "Gelombang pada {$sesi->label()} direset; seluruh ruang kembali mengikuti jam sesi induk.");
    }

    /** Pindahkan peserta terpilih ke sesi susulan; alasan wajib karena tindakan ini mereset presensi terverifikasi. */
    public function pindahSusulan(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        ExamSusulanService $susulan,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        $data = $request->validate([
            'peserta' => ['required', 'array'],
            'peserta.*' => ['integer'],
            'alasan' => ['required', 'string', 'max:200'],
        ]);

        try {
            $jumlah = $susulan->pindahkan($ujian, $sesi, $data['peserta'], $data['alasan']);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Memindahkan peserta ke sesi susulan', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
            'jumlah' => $jumlah,
        ]);

        return back()->with('sukses', "{$jumlah} peserta dipindahkan ke sesi susulan {$sesi->label()}.");
    }

    /** Reset pengerjaan & presensi peserta pada tingkat tertentu lalu pindahkan ke sesi susulan. */
    public function resetSusulanTingkat(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        ExamSusulanService $susulan,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        $data = $request->validate([
            'tingkat' => ['required', 'array', 'min:1'],
            'tingkat.*' => ['integer'],
            'alasan' => ['required', 'string', 'min:4', 'max:200'],
        ], [], ['tingkat' => 'tingkat', 'alasan' => 'alasan reset & pemindahan']);

        $pelaku = 'Admin '.($request->user()?->name ?? '');

        try {
            $hasil = $susulan->resetDanPindahkanTingkat(
                $ujian,
                $sesi,
                $data['tingkat'],
                $pelaku,
                $data['alasan'],
            );
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Mereset dan memindahkan peserta per tingkat ke sesi susulan', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
            'tingkat' => $data['tingkat'],
            'dipindah' => $hasil['dipindah'],
            'direset' => $hasil['direset'],
            'alasan' => $data['alasan'],
        ]);

        if ($hasil['dipindah'] === 0) {
            return back()->with('galat', 'Tidak ada peserta sesi utama pada tingkat yang dipilih.');
        }

        $pesan = "{$hasil['dipindah']} peserta dipindahkan ke {$sesi->label()}";

        if ($hasil['direset'] > 0) {
            $pesan .= " ({$hasil['direset']} pengerjaan direset)";
        }

        return back()->with('sukses', $pesan.'.');
    }

    /** Tempatkan peserta sesi susulan ke ruangnya berurutan per kelas (tanpa kocokan acak). */
    public function tempatkanSusulan(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        ExamSusulanService $susulan,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $perRuang = $susulan->tempatkanPerKelas($ujian, $sesi);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $total = array_sum($perRuang);
        $jumlahRuang = count(array_filter($perRuang, fn (int $n) => $n > 0));

        $logger->log('Menempatkan peserta sesi susulan per kelas', $event, [
            'ujian' => $ujian->code,
            'sesi' => $sesi->label(),
            'peserta' => $total,
            'ruang' => $jumlahRuang,
        ]);

        return back()->with(
            'sukses',
            "{$total} peserta {$sesi->label()} ditempatkan berurutan per kelas ke {$jumlahRuang} ruang.",
        );
    }

    public function ubahSesi(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $service->perbarui($sesi, $this->validasiSesi($request));
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Memperbarui sesi ujian', $event, ['sesi' => $sesi->label()]);

        return back()->with('sukses', "Sesi {$sesi->label()} tersimpan.");
    }

    public function mulaiSesi(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $service->mulai($sesi);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Membuka sesi ujian', $event, ['sesi' => $sesi->label()]);

        return back()->with('sukses', "Sesi {$sesi->label()} dibuka.");
    }

    public function siapkanSesi(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $service->siapkan($sesi);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menyiapkan sesi ujian', $event, ['sesi' => $sesi->label()]);

        return back()->with('sukses', "Sesi {$sesi->label()} disiapkan.");
    }

    public function tutupSesi(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        try {
            $service->tutup($sesi);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menutup sesi ujian', $event, ['sesi' => $sesi->label()]);

        return back()->with('sukses', "Sesi {$sesi->label()} ditutup.");
    }

    /** Batalkan sesi dan simpan alasannya langsung pada baris sesi (jalan keluar bila hapus ditolak karena ada berita acara). */
    public function batalSesi(
        Request $request,
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('update', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        $valid = $request->validate([
            'alasan' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $service->batalkan($sesi, $valid['alasan'] ?? null);
        } catch (DomainException $e) {
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Membatalkan sesi ujian', $event, [
            'sesi' => $sesi->label(),
            'alasan' => $valid['alasan'] ?? null,
        ]);

        return back()->with('sukses', "Sesi {$sesi->label()} dibatalkan. Tokennya dicabut, dan jadwal ini tidak dihitung lagi.");
    }

    public function hapusSesi(
        SchoolEvent $event,
        Exam $ujian,
        ExamSession $sesi,
        SesiService $service,
        ActivityLogger $logger,
    ): RedirectResponse {
        Gate::authorize('delete', $sesi);
        $this->pastikanMilikEvent($ujian->event_id, $event);
        $this->pastikanSesiMilikUjian($sesi->exam_id, $ujian);

        $label = $sesi->label();

        try {
            $service->hapus($sesi);
        } catch (DomainException $e) {
            // Teruskan penolakan domain (mis. ada berita acara final atau insiden) sebagai pesan flash.
            return back()->with('galat', $e->getMessage());
        }

        $logger->log('Menghapus sesi ujian', $event, ['sesi' => $label]);

        return back()->with('sukses', "Sesi {$label} dihapus.");
    }

    /** Jalankan ulang pemeriksaan konflik jadwal dan kembalikan ringkasannya sebagai pesan flash. */
    public function deteksi(SchoolEvent $event, KonflikJadwal $konflik): RedirectResponse
    {
        Gate::authorize('view', $event);

        $temuan = $konflik->periksa($event);

        if ($temuan === []) {
            return back()->with('sukses', 'Tidak ada konflik jadwal yang ditemukan.');
        }

        return back()->with('galat', count($temuan).' konflik jadwal: '.$temuan[0]['pesan']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validasiSesi(Request $request): array
    {
        // Validasi format di sini untuk pesan per-field; urutan jendela ditegakkan lagi di SesiService.
        return $request->validate([
            'access_opens_at' => ['required', 'date'],
            'access_closes_at' => ['required', 'date'],
            'hard_end_at' => ['required', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'event_room_id' => ['nullable', 'array'],
            'event_room_id.*' => ['integer'],
        ]);
    }

    /** Cegah akses lintas event dalam sekolah yang sama (404 agar tidak membocorkan eksistensi resource). */
    private function pastikanMilikEvent(?int $eventId, SchoolEvent $event): void
    {
        abort_unless($eventId === $event->id, 404);
    }

    private function pastikanSesiMilikUjian(?int $examId, Exam $ujian): void
    {
        abort_unless($examId === $ujian->id, 404);
    }

    /**
     * Susun label "Mapel · daftar kelas" untuk seluruh ujian dalam satu kueri.
     *
     * @param  Collection<int, Exam>  $ujian
     * @return array<int, string>
     */
    private function labelUjian(Collection $ujian): array
    {
        if ($ujian->isEmpty()) {
            return [];
        }

        $kelas = ExamClass::query()
            ->whereIn('exam_id', $ujian->pluck('id'))
            ->with('kelas:id,name,grade_level')
            ->get()
            ->groupBy('exam_id');

        $peta = [];

        foreach ($ujian as $u) {
            $nama = ($kelas->get($u->id) ?? collect())
                ->map(fn (ExamClass $k) => $k->kelas?->name)
                ->filter()
                ->unique()
                ->sort()
                ->values()
                ->all();

            $mapel = $u->subject?->name ?? $u->title;

            $peta[$u->id] = $nama === []
                ? $mapel.' · semua kelas'
                : $mapel.' · '.implode(', ', $nama);
        }

        return $peta;
    }

    /** @return array<string, mixed> */
    private function ringkas(SchoolEvent $event): array
    {
        return [
            'id' => $event->id,
            'kode' => $event->code,
            'nama' => $event->name,
            'jenis' => $event->event_type,
            'status' => $event->status->value,
            'status_label' => $event->status->label(),
        ];
    }
}
