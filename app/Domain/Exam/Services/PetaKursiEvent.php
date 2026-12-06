<?php

namespace App\Domain\Exam\Services;

use App\Domain\Event\Models\EventParticipant;
use App\Domain\Event\Models\EventRoom;
use App\Domain\Event\Models\SchoolEvent;
use App\Domain\Exam\Models\ExamEventShuffle;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSessionRoom;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Penomoran kursi di tingkat ruang event (`event_room_id`), bukan per ruang sesi.
 * Penghuni dihitung ulang dari benih `exam_event_shuffles` (jatuh ke baris tersimpan bila belum ada benih) dan dideduplikasi per `student_id`.
 */
final class PetaKursiEvent
{
    /**
     * Cache `per_ruang` per event dalam satu permintaan (class ini diikat `scoped` di ExamServiceProvider).
     *
     * @var array<int, array<int, array<int, EventParticipant>>|null>
     */
    private array $susunan = [];

    /**
     * @var array<int, array<int, array{id: ?int, student_id: int, kursi: int, nama: ?string, nis: ?string, kelas: ?string}>>
     */
    private array $isi = [];

    /**
     * Cache baris `exam_participants` per `event_room_id` dalam satu permintaan.
     *
     * @var array<int, Collection<int, ExamParticipant>>
     */
    private array $barisRuangCache = [];

    /**
     * Cache ringkas penghuni ruang hanya dengan kolom nama untuk penomoran kursi.
     *
     * @var array<int, Collection<int, ExamParticipant>>
     */
    private array $barisRingkasCache = [];

    /** @var array<int, array<int, int>> */
    private array $kursiCache = [];

    /**
     * Cache baris `exam_participants` yang dikelompokkan per `student_id` (Collection biasa dari `groupBy`).
     *
     * @var Collection<int, Collection<int, ExamParticipant>>|null
     */
    private ?Collection $penempatan = null;

    /** @var array<int, bool> */
    private array $adaBenihRuang = [];

    /** @var array<int, bool> */
    private array $adaBenihEvent = [];

    public function __construct(
        private readonly PenempatanKocok $kocok,
        private readonly NomorKursi $kursi,
    ) {}

    /**
     * Penghuni satu ruang event menurut benih tersimpan.
     *
     * @return Collection<int, EventParticipant>|null Null bila belum ada benih.
     */
    public function anggotaBenih(int $eventRoomId): ?Collection
    {
        $perRuang = $this->perRuang($eventRoomId);

        if ($perRuang === null) {
            return null;
        }

        return collect($perRuang[$eventRoomId] ?? []);
    }

    /**
     * Penghuni seluruh ruang event beserta data siswa; memuat penempatan sekaligus agar tidak N+1 per ruang.
     *
     * @return array<int, array<int, array{id: ?int, student_id: int, kursi: int, nama: ?string, nis: ?string, kelas: ?string}>>|null Kunci = event_room_id, null bila belum ada benih.
     */
    public function rosterEvent(SchoolEvent $event): ?array
    {
        $peta = $this->perRuangDariEvent($event);

        if ($peta === null) {
            return null;
        }

        $idSiswa = [];

        foreach ($peta as $anggota) {
            foreach ($anggota as $p) {
                $idSiswa[(int) $p->student_id] = true;
            }
        }

        $this->muatPenempatan(array_keys($idSiswa));

        $hasil = [];

        foreach ($peta as $idRuang => $anggota) {
            $hasil[(int) $idRuang] = $this->payload(collect($anggota));
        }

        return $hasil;
    }

    /**
     * Penghuni satu ruang event dari baris tersimpan (cadangan bila event belum pernah dikocok).
     *
     * @return Collection<int, ExamParticipant>
     */
    public function anggota(int $eventRoomId): Collection
    {
        return $this->kursi->urutkan(
            $this->baris($eventRoomId)->unique('student_id')->values(),
        );
    }

    /**
     * Nomor kursi tiap siswa di satu ruang event (dari benih tersimpan, atau baris tersimpan bila belum ada benih).
     *
     * @return array<int, int> student_id => kursi (mulai 1)
     */
    public static function lupakanCacheRuang(int $eventRoomId): void
    {
        if ($eventRoomId > 0) {
            Cache::forget("peta_kursi_ruang:{$eventRoomId}");
        }
    }

    public function kursi(int $eventRoomId): array
    {
        if ($eventRoomId <= 0) {
            return [];
        }

        if (isset($this->kursiCache[$eventRoomId])) {
            return $this->kursiCache[$eventRoomId];
        }

        $hitung = function () use ($eventRoomId): array {
            if ($this->eventPunyaBenih($eventRoomId)) {
                $aktual = $this->barisRingkas($eventRoomId)
                    ->filter(fn (ExamParticipant $p) => $p->status === ExamParticipant::STATUS_TERDAFTAR)
                    ->unique('student_id')
                    ->values();

                $anggota = $aktual->isNotEmpty() ? $aktual : $this->anggotaBenih($eventRoomId);

                return $this->nomorDari($anggota);
            }

            $penempatan = $this->barisRingkas($eventRoomId)->unique('student_id')->values();

            return $this->kursi->beriNomor(
                $this->kursi->urutkan($penempatan),
                fn (ExamParticipant $p) => (int) $p->student_id,
            );
        };

        if (app()->runningUnitTests()) {
            return $this->kursiCache[$eventRoomId] = $hitung();
        }

        return $this->kursiCache[$eventRoomId] = Cache::remember(
            "peta_kursi_ruang:{$eventRoomId}",
            30,
            $hitung,
        );
    }

    /** Nomor kursi satu siswa di ruang event asalnya (tetap pada ruang terkunci meski pindah lab sementara). */
    public function kursiSatu(ExamParticipant $peserta): ?int
    {
        $peserta->loadMissing(['room:id,event_room_id', 'originRoom:id,event_room_id']);

        $idRuang = (int) ($peserta->originRoom?->event_room_id ?? $peserta->room?->event_room_id);

        if ($idRuang <= 0) {
            return null;
        }

        return $this->kursi($idRuang)[(int) $peserta->student_id] ?? null;
    }

    /**
     * Cacah penghuni tiap ruang event (dari benih tersimpan, atau fallback lewat `room.session.exam` karena `exam_participants` tidak punya kolom `event_id`).
     *
     * @return Collection<int, int> event_room_id => jumlah siswa
     */
    public function terisiPerRuang(SchoolEvent $event): Collection
    {
        $perRuang = $this->perRuangDariEvent($event);

        if ($perRuang !== null) {
            return collect($perRuang)
                ->map(fn (array $anggota) => collect($anggota)->unique('student_id')->count());
        }

        return ExamParticipant::query()
            ->whereHas('room.session', fn ($q) => $q
                ->where('jenis', '!=', 'susulan')
                ->whereHas('exam', fn ($e) => $e->where('event_id', $event->id)))
            ->with(['room:id,event_room_id', 'originRoom:id,event_room_id'])
            ->get()
            ->groupBy(fn (ExamParticipant $p) => (int) ($p->originRoom?->event_room_id ?? $p->room?->event_room_id))
            // Jangan beri typehint int pada $idRuang karena Collection::filter meneruskan kunci apa adanya.
            ->filter(fn (Collection $anggota, $idRuang) => (int) $idRuang > 0)
            ->map(fn (Collection $anggota) => $anggota->unique('student_id')->count());
    }

    /**
     * Seluruh kursi satu ruang event termasuk yang kosong, dengan struktur sama seperti `NomorKursi::denah()`.
     *
     * @return array<int, array{kursi: int, meja: int, kolom: int, baris: int, peserta: array<string, mixed>|null}>
     */
    /**
     * Denah kursi ringkas tanpa nama/NIS/kelas untuk laman siswa:
     * langsung memakai jumlah penghuni dari peta `kursi()` tanpa query tambahan.
     *
     * @return array<int, array{kursi: int, meja: int, baris: int, kolom: int, terisi: bool}>
     */
    public function selTanpaIdentitas(int $eventRoomId, int $kapasitas): array
    {
        $terisiJumlah = count($this->kursi($eventRoomId));
        $jumlah = max($kapasitas, $terisiJumlah);
        $sel = [];

        for ($nomor = 1; $nomor <= $jumlah; $nomor++) {
            $meja = NomorKursi::meja($nomor);
            $sel[] = [
                'kursi' => $nomor,
                'meja' => $meja,
                'baris' => intdiv($meja - 1, NomorKursi::MEJA_PER_BARIS) + 1,
                'kolom' => (($meja - 1) % NomorKursi::MEJA_PER_BARIS) + 1,
                'terisi' => $nomor <= $terisiJumlah,
            ];
        }

        return $sel;
    }

    public function sel(int $eventRoomId, int $kapasitas): array
    {
        $anggota = $this->anggotaEfektifBenih($eventRoomId);

        if ($anggota === null) {
            return $this->kursi->denah($this->anggota($eventRoomId), $kapasitas);
        }

        $isi = $this->payload($anggota);

        return $this->rakitSel($isi, $kapasitas);
    }

    /**
     * Daftar kursi satu ruang event urut nomor untuk tablo PDF.
     *
     * @return array<int, array<string, mixed>>
     */
    public function barisRuang(int $eventRoomId): array
    {
        $benih = $this->barisBenih($eventRoomId);

        if ($benih === null) {
            return $this->barisTersimpan($eventRoomId);
        }

        return $benih;
    }

    /**
     * Daftar kursi satu ruang menurut benih tersimpan, atau null bila event belum dikocok.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function barisBenih(int $eventRoomId): ?array
    {
        $anggota = $this->anggotaEfektifBenih($eventRoomId);

        if ($anggota === null) {
            return null;
        }

        $baris = [];

        foreach ($this->payload($anggota) as $p) {
            $baris[] = [
                'kursi' => $p['kursi'],
                'meja' => NomorKursi::meja($p['kursi']),
                'peserta_id' => $p['id'],
                'student_id' => $p['student_id'],
                'nama' => $p['nama'],
                'nis' => $p['nis'],
                'kelas' => $p['kelas'],
            ];
        }

        return $baris;
    }

    /**
     * Daftar kursi satu ruang dari penempatan tersimpan.
     *
     * @return array<int, array<string, mixed>>
     */
    private function barisTersimpan(int $eventRoomId): array
    {
        $penempatan = $this->anggota($eventRoomId);
        $peta = $this->kursi->peta($penempatan);
        $olehId = $penempatan->keyBy('id');

        $baris = [];

        asort($peta);

        foreach ($peta as $id => $kursi) {
            /** @var ExamParticipant|null $p */
            $p = $olehId->get($id);

            if ($p === null) {
                continue;
            }

            $baris[] = [
                'kursi' => $kursi,
                'meja' => NomorKursi::meja($kursi),
                'peserta_id' => (int) $p->id,
                'student_id' => (int) $p->student_id,
                'nama' => $p->student?->name ?? 'Peserta',
                'nis' => $p->student?->studentProfile?->nis,
                'kelas' => $p->pesertaEvent?->kelas?->name,
            ];
        }

        return $baris;
    }

    /**
     * Hitung peta `student_id => kursi` langsung dari urutan nama tanpa memuat
     * `studentProfile`, `kelas`, maupun seluruh `exam_participants` lintas mapel.
     *
     * @param  Collection<int, EventParticipant>|null  $anggota
     * @return array<int, int>
     */
    private function nomorDari(?Collection $anggota): array
    {
        if ($anggota === null || $anggota->isEmpty()) {
            return [];
        }

        $dasar = $anggota
            ->unique('student_id')
            ->sortBy(fn (EventParticipant|ExamParticipant $p) => NomorKursi::kunci(
                $p->student?->name,
                (int) $p->student_id,
            ))
            ->values();

        $peta = [];

        foreach ($dasar as $i => $p) {
            $peta[(int) $p->student_id] = $i + 1;
        }

        return $peta;
    }

    /**
     * Penghuni ruang event: memakai peserta aktual (`exam_participants`) bila
     * sudah ada penempatan di ruang ini, atau jatuh ke daftar benih tersimpan
     * bila belum ada sesi yang disebar.
     *
     * @return Collection<int, EventParticipant|ExamParticipant>|null Null bila belum ada benih.
     */
    private function anggotaEfektifBenih(int $eventRoomId): ?Collection
    {
        if (! $this->eventPunyaBenih($eventRoomId)) {
            return null;
        }

        $aktual = $this->baris($eventRoomId)
            ->filter(fn (ExamParticipant $p) => $p->status === ExamParticipant::STATUS_TERDAFTAR)
            ->unique('student_id')
            ->values();

        if ($aktual->isNotEmpty()) {
            return $aktual;
        }

        return $this->anggotaBenih($eventRoomId);
    }

    private function eventPunyaBenih(int $eventRoomId): bool
    {
        if ($eventRoomId <= 0) {
            return false;
        }

        if (isset($this->adaBenihRuang[$eventRoomId])) {
            return $this->adaBenihRuang[$eventRoomId];
        }

        $idEvent = (int) EventRoom::query()->whereKey($eventRoomId)->value('event_id');

        if ($idEvent <= 0) {
            return $this->adaBenihRuang[$eventRoomId] = false;
        }

        $this->adaBenihEvent[$idEvent] ??= ExamEventShuffle::query()
            ->where('event_id', $idEvent)
            ->where('seed', '!=', '')
            ->exists();

        return $this->adaBenihRuang[$eventRoomId] = $this->adaBenihEvent[$idEvent];
    }

    /**
     * Urutkan penghuni benih dan lengkapi nomor kursi serta id penempatan (`id` null jika ujian belum ditarik atau siswa ikut lebih dari satu ujian).
     *
     * @param  Collection<int, EventParticipant|ExamParticipant>  $anggota
     * @return array<int, array{id: ?int, student_id: int, kursi: int, nama: ?string, nis: ?string, kelas: ?string}>
     */
    private function payload(Collection $anggota): array
    {
        $dasar = $anggota
            // Deduplikasi per student_id karena satu siswa bisa punya banyak baris penempatan.
            ->unique('student_id')
            ->sortBy(fn (EventParticipant|ExamParticipant $p) => NomorKursi::kunci(
                $p->student?->name,
                (int) $p->student_id,
            ))
            ->values();

        $idSiswa = $dasar->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $tanda = implode(',', $idSiswa);

        // Cache hasil per himpunan siswa terurut agar pemanggilan berulang dalam satu request tidak query ulang.
        if (isset($this->isi[$tanda])) {
            return $this->isi[$tanda];
        }

        $this->muatPenempatan($idSiswa);
        $idPenempatan = $this->penempatan ?? collect();

        $hasil = [];

        foreach ($dasar as $i => $p) {
            $baris = $idPenempatan->get((int) $p->student_id);
            $kelas = $p instanceof ExamParticipant
                ? $p->pesertaEvent?->kelas?->name
                : $p->kelas?->name;

            $hasil[] = [
                // Hanya sertakan id penempatan jika tunggal agar tidak menautkan ke ujian yang salah.
                'id' => $baris?->count() === 1 ? (int) $baris->first()->id : null,
                'student_id' => (int) $p->student_id,
                'kursi' => $i + 1,
                'nama' => $p->student?->name,
                'nis' => $p->student?->studentProfile?->nis,
                'kelas' => $kelas,
            ];
        }

        return $this->isi[$tanda] = $hasil;
    }

    /**
     * Semua baris `exam_participants` tiap siswa (dikelompokkan per `student_id`), memakai cache yang sama dengan `payload()`.
     *
     * @param  array<int, int>  $idSiswa
     * @return Collection<int, Collection<int, ExamParticipant>>
     */
    public function penempatanPerSiswa(array $idSiswa): Collection
    {
        $this->muatPenempatan($idSiswa);

        return $this->penempatan ?? collect();
    }

    /**
     * Muat id penempatan secara akumulatif ke cache memori, hanya menanyakan `student_id` yang belum pernah dimuat.
     *
     * @param  array<int, int>  $idSiswa
     */
    private function muatPenempatan(array $idSiswa): void
    {
        if ($idSiswa === []) {
            return;
        }

        $this->penempatan ??= collect();

        $belum = [];

        foreach ($idSiswa as $id) {
            if (! $this->penempatan->has((int) $id)) {
                $belum[] = (int) $id;
            }
        }

        if ($belum === []) {
            return;
        }

        $baru = ExamParticipant::query()
            ->whereIn('student_id', $belum)
            // Muat exam_id agar pemanggil bisa menyaring penempatan ke event tertentu.
            ->get(['id', 'student_id', 'exam_id'])
            ->groupBy('student_id');

        foreach ($baru as $id => $baris) {
            $this->penempatan->put((int) $id, $baris);
        }

        // Cache juga siswa tanpa baris penempatan agar tidak ditanyakan ulang.
        foreach ($belum as $id) {
            if (! $this->penempatan->has($id)) {
                $this->penempatan->put($id, collect());
            }
        }
    }

    /**
     * Susun sel denah dari payload terurut; kursi terisi melebihi kapasitas tetap ditampilkan.
     *
     * @param  array<int, array{id: ?int, student_id: int, kursi: int, nama: ?string, nis: ?string, kelas: ?string}>  $isi
     * @return array<int, array{kursi: int, meja: int, kolom: int, baris: int, peserta: array<string, mixed>|null}>
     */
    private function rakitSel(array $isi, int $kapasitas): array
    {
        $olehKursi = [];

        foreach ($isi as $p) {
            $olehKursi[$p['kursi']] = $p;
        }

        $jumlah = max($kapasitas, count($olehKursi));
        $sel = [];

        for ($kursi = 1; $kursi <= $jumlah; $kursi++) {
            $meja = NomorKursi::meja($kursi);
            $p = $olehKursi[$kursi] ?? null;

            $sel[] = [
                'kursi' => $kursi,
                'meja' => $meja,
                'baris' => intdiv($meja - 1, NomorKursi::MEJA_PER_BARIS) + 1,
                'kolom' => (($meja - 1) % NomorKursi::MEJA_PER_BARIS) + 1,
                'peserta' => $p === null ? null : [
                    'id' => $p['id'],
                    'student_id' => $p['student_id'],
                    'nama' => $p['nama'] ?? 'Peserta',
                    'nis' => $p['nis'],
                    'kelas' => $p['kelas'],
                ],
            ];
        }

        return $sel;
    }

    /**
     * @return array<int, array<int, EventParticipant>>|null
     */
    private function perRuang(int $eventRoomId): ?array
    {
        if ($eventRoomId <= 0) {
            return null;
        }

        $idEvent = (int) EventRoom::query()->whereKey($eventRoomId)->value('event_id');

        if ($idEvent <= 0) {
            return null;
        }

        $event = SchoolEvent::query()->find($idEvent);

        return $event === null ? null : $this->perRuangDariEvent($event);
    }

    /**
     * Peta `per_ruang` seluruh event dari benih tersimpan, atau null bila belum pernah dikocok.
     *
     * @return array<int, array<int, EventParticipant>>|null
     */
    private function perRuangDariEvent(SchoolEvent $event): ?array
    {
        if (array_key_exists($event->id, $this->susunan)) {
            return $this->susunan[$event->id];
        }

        $tersimpan = ExamEventShuffle::query()
            ->where('event_id', $event->id)
            ->first(['seed', 'mode']);

        $peta = null;

        if ($tersimpan !== null && $tersimpan->seed !== '') {
            try {
                // Kirim mode tersimpan agar urutan kursi cocok dengan hasil sebar.
                $peta = $this->kocok->susun($event, $tersimpan->seed, $tersimpan->mode)['per_ruang'];
            } catch (\DomainException) {
                // Event tanpa ruang aktif dianggap belum punya peta agar denah tetap bisa dibuka.
                $peta = null;
            }
        }

        return $this->susunan[$event->id] = $peta;
    }

    /**
     * @return Collection<int, ExamParticipant>
     */
    private function baris(int $eventRoomId): Collection
    {
        if (isset($this->barisRuangCache[$eventRoomId])) {
            return $this->barisRuangCache[$eventRoomId];
        }

        $kueri = $this->kueriPenghuniRuang($eventRoomId);

        if ($kueri === null) {
            return $this->barisRuangCache[$eventRoomId] = collect();
        }

        return $this->barisRuangCache[$eventRoomId] = $kueri
            ->with([
                'student:id,name',
                'student.studentProfile:id,user_id,nis',
                'pesertaEvent.kelas:id,name',
            ])
            ->get();
    }

    /**
     * Versi ringan `baris()` untuk penomoran kursi siswa agar tidak menarik `nis`, `kelas`, dan penempatan lintas ujian.
     *
     * @return Collection<int, ExamParticipant>
     */
    private function barisRingkas(int $eventRoomId): Collection
    {
        if (isset($this->barisRuangCache[$eventRoomId])) {
            return $this->barisRuangCache[$eventRoomId];
        }

        if (isset($this->barisRingkasCache[$eventRoomId])) {
            return $this->barisRingkasCache[$eventRoomId];
        }

        $kueri = $this->kueriPenghuniRuang($eventRoomId);

        if ($kueri === null) {
            return $this->barisRingkasCache[$eventRoomId] = collect();
        }

        return $this->barisRingkasCache[$eventRoomId] = $kueri
            ->with('student:id,name')
            ->get(['id', 'student_id', 'status']);
    }

    /**
     * Selesaikan ID ruang sesi milik ruang event lebih dulu agar kueri `exam_participants`
     * memakai indeks FK langsung alih-alih subquery `EXISTS` berkorelasi lintas seluruh sekolah.
     */
    private function kueriPenghuniRuang(int $eventRoomId): ?\Illuminate\Database\Eloquent\Builder
    {
        $sessionRoomIds = ExamSessionRoom::query()
            ->where('event_room_id', $eventRoomId)
            ->whereHas('session', fn ($q) => $q->where('jenis', '!=', 'susulan'))
            ->pluck('id')
            ->all();

        if ($sessionRoomIds === []) {
            return null;
        }

        return ExamParticipant::query()
            ->where(function ($q) use ($sessionRoomIds): void {
                $q->whereIn('emergency_origin_room_id', $sessionRoomIds)
                    ->orWhere(function ($r) use ($sessionRoomIds): void {
                        $r->whereNull('emergency_origin_room_id')
                            ->whereIn('exam_session_room_id', $sessionRoomIds);
                    });
            });
    }
}
