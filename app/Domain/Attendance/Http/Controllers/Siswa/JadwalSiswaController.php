<?php

namespace App\Domain\Attendance\Http\Controllers\Siswa;

use App\Domain\Attendance\Enums\StatusPresensi;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\ExamAttempt;
use App\Domain\Attendance\Services\KlinikRemedialService;
use App\Domain\Attendance\Services\TempatUjianSiswa;
use App\Domain\Event\Enums\EventStatus;
use App\Domain\Event\Models\EventAnnouncement;
use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamSession;
use App\Domain\Exam\Models\ExamSessionRoom;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Jadwal ujian saya - wireframe plate 19.
 *
 * ---------------------------------------------------------------------
 * Ujian hari ini muncul sebagai KARTU, bukan baris pertama tabel
 * ---------------------------------------------------------------------
 * Plate 19 menulis alasannya sendiri: "Anak yang membuka laman ini sedang
 * mencari satu hal - apa yang harus saya kerjakan sekarang - dan jawabannya
 * tidak boleh memerlukan pembacaan tabel."
 *
 * Karena itu kartu utamanya dipisah dari daftarnya, dan yang menentukan
 * kartu mana yang muncul BUKAN tanggal hari ini di peramban siswa,
 * melainkan urutan penempatan: yang pertama kali ditemukan belum dikerjakan
 * dan jendelanya belum lewat.
 *
 * ---------------------------------------------------------------------
 * Tanggal hari ini TIDAK dipakai untuk memilih kartunya
 * ---------------------------------------------------------------------
 * Membandingkan `access_opens_at` dengan `now()` peramban berarti jam
 * perangkat anak menentukan apa yang ia lihat - dan ponsel yang jamnya
 * meleset satu hari akan menampilkan ujian yang salah sebagai "hari ini".
 * Yang dibandingkan adalah waktu SERVER, dan tanggalnya hanya dipakai untuk
 * mengelompokkan label.
 *
 * ---------------------------------------------------------------------
 * Yang dikirim hanya penempatan MILIK sendiri
 * ---------------------------------------------------------------------
 * `exam_participants` tidak punya global scope per-siswa, jadi penyaringnya
 * ditulis eksplisit di sini. Tanpa itu, seorang siswa menerima seluruh
 * jadwal ujian sekolahnya - dan lewat `peserta_id` yang dikirim balik, ia
 * bisa membuka gerbang anak lain.
 */
class JadwalSiswaController extends SiswaDasar
{
    public function index(Request $request, TempatUjianSiswa $tempatUjian, KlinikRemedialService $remedial): Response
    {
        $penempatan = ExamParticipant::query()
            ->where('student_id', $request->user()->id)
            // Event yang sudah DIARSIPKAN atau DIBATALKAN tidak ditampilkan -
            // lihat `EventStatus::tampilKeSiswa()` tentang mengapa `Selesai`
            // tetap ikut. Penyaringnya di sini, bukan di peramban: baris yang
            // sudah dikirim ke peramban adalah baris yang akan ditemukannya
            // lewat devtools, dan "hilang dari daftar" bukan keamanan.
            ->whereHas('exam.event', fn ($q) => $q->whereIn(
                'status',
                array_map(fn (EventStatus $s) => $s->value, EventStatus::tampilKeSiswa()),
            ))
            ->with([
                'exam.subject:id,name,grade_level',
                'exam.event:id,name,status,results_published_at',
                'exam.classes.kelas:id,grade_level',
                'pesertaEvent.kelas:id,name,grade_level',
                'session',
                'room.eventRoom.room:id,code,name,location,capacity',
                'originRoom:id,event_room_id',
            ])
            ->get();

        if ($penempatan->isEmpty()) {
            $attempt = collect();
            $presensi = collect();
            $infoSoalPeta = [];
        } else {
            $pesertaIds = $penempatan->pluck('id');

            $attempt = ExamAttempt::query()
                ->whereIn('exam_participant_id', $pesertaIds)
                ->orderBy('attempt_number')
                ->get()
                ->groupBy('exam_participant_id')
                ->map(fn ($baris) => $baris->last());

            // Presensi seluruh penempatan anak ini, SATU kueri. Dipakai baris
            // jadwal (status kehadiran) dan ringkasan di atas daftar.
            $presensi = AttendanceRecord::query()
                ->whereIn('exam_participant_id', $pesertaIds)
                ->get()
                ->keyBy('exam_participant_id');

            $infoSoalPeta = $this->infoSoalPenempatan($penempatan);
        }

        $sekarang = now();

        $baris = $penempatan
            ->map(fn (ExamParticipant $p) => $this->bentukBaris(
                $p,
                $attempt->get($p->id),
                $presensi->get($p->id),
                $sekarang,
                $infoSoalPeta[$p->id] ?? null,
            ))
            // Urutan jadwal, bukan urutan id: yang dibaca anak adalah
            // "setelah ini apa", dan id tidak menjawabnya.
            ->sortBy(fn (array $b) => [$b['mulai'] ?? '9999', $b['mapel'] ?? ''])
            ->values();

        // Kartu besar: satu ujian yang paling mendesak - sedang berjalan,
        // atau yang paling cepat dibuka. Kriterianya "belum selesai", bukan
        // "hari ini" - lihat catatan kelas ini.
        $utama = $baris->first(fn (array $b) => $b['utama']);

        // Denah kursi HANYA untuk kartu utama, dan itu disengaja.
        //
        // Setiap denah menuntut satu pemanggilan `PetaKursiEvent::sel()` -
        // empat puluh kursi untuk satu ruang. Menempelkannya ke setiap baris
        // daftar berarti membayar seluruh ruangan untuk baris-baris yang
        // tidak akan ada yang membuka panelnya. Yang dibuka anak di hari-H
        // adalah baris pertama, dan itu tebakan yang layak disebut.
        //
        // `untuk()` dipakai alih-alih `terdekat()` supaya denahnya menunjuk
        // penempatan yang SAMA dengan kartu di atasnya. Dua pilihan yang
        // berbeda bisa menyebut ujian yang berbeda - kartu "Ruang 02, kursi
        // 7" dengan denah ruang 1 di belakangnya adalah layar yang
        // bertengkar dengan dirinya sendiri.
        if ($utama !== null) {
            $pesertaUtama = $penempatan->firstWhere('id', $utama['peserta_id']);
            $utama['tempat'] = $pesertaUtama === null ? null : $tempatUjian->untuk($pesertaUtama);
        }

        $penggunaId = $request->user()->id;

        return Inertia::render('Siswa/Jadwal', [
            'nama' => $request->user()->name,
            'kelas' => $penempatan->first()?->pesertaEvent?->kelas?->name,
            'sekarang' => $sekarang->toIso8601String(),
            'utama' => $utama,
            'jadwal' => $baris->all(),
            'nilai_keluar' => fn () => $this->adaNilaiKeluar($penggunaId),
            'remedial_tersedia' => fn () => count($remedial->untukSiswa($penggunaId)),
            'pengumuman' => $this->pengumumanBerlaku($penempatan),

            // Tab "Main" di tabbar - lihat `SiswaDasar::luangTerbuka()`.
            // Dikirim sebagai boolean karena tabbar hanya perlu tahu AKAN ADA
            // atau TIDAK, bukan jam berapa jedanya berakhir (itu urusan laman
            // permainannya sendiri).
            'luang' => fn () => $this->luangTerbuka($request),

            // Ringkasan kemajuan ujian anak ini - dihitung dari baris yang
            // SAMA dengan daftar di bawahnya. Angka di atas daftar yang
            // dihitung dengan cara lain adalah angka yang suatu hari berbeda
            // dari isinya, dan yang membacanya berhenti memercayai keduanya.
            'kemajuan' => $this->kemajuan($baris),
        ]);
    }

    /**
     * Berapa ujian yang sudah dituntaskan, berapa yang masih menunggu, dan
     * berapa yang jendelanya sudah lewat.
     *
     * ---------------------------------------------------------------------
     * "Selesai" berarti pengerjaannya SUDAH DIKIRIM - bukan sekadar ada
     * ---------------------------------------------------------------------
     * Attempt yang `batal` adalah pengerjaan yang tidak dihitung sebagai
     * kesempatan (lihat `PengendaliPengerjaan::reset()`), jadi menghitungnya
     * sebagai "sudah dikerjakan" akan membuat anak yang direset melihat
     * "1 dari 5 selesai" untuk ujian yang justru harus ia ulangi.
     *
     * `kedaluwarsa` DIHITUNG selesai: waktunya habis, jawabannya terkunci,
     * dan tidak ada lagi yang bisa ia lakukan pada ujian itu.
     *
     * ---------------------------------------------------------------------
     * "Terlewat" BUKAN "masih menunggu" - perbaikan 2026-11-14
     * ---------------------------------------------------------------------
     * Sebelum ini `menunggu` dihitung sebagai `selesai === false`, dan baris
     * berstatus "terlewat" selalu `false` karena `selesai` hanya membaca
     * attempt. Akibatnya anak yang sudah melewati jendela sebuah ujian -
     * tanpa pernah mengerjakannya - melihat "3 masih menunggu" untuk ujian
     * yang tidak akan pernah datang, dan mengejar sesuatu yang tidak ada.
     *
     * Yang benar: terlewat adalah keadaan KETIGA, disebut apa adanya. Ia
     * tetap ditampilkan di daftar sebagai riwayat, tetapi ia tidak lagi
     * dijanjikan sebagai pekerjaan yang menunggu.
     *
     * ---------------------------------------------------------------------
     * Dikecualikan tidak dihitung sama sekali
     * ---------------------------------------------------------------------
     * Penempatan yang dikecualikan bukan ujian yang "menunggu" - ia ujian
     * yang tidak akan pernah datang, dan memasukkannya ke penyebut membuat
     * anak mengejar sesuatu yang tidak ada.
     *
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array{total: int, selesai: int, terlewat: int, menunggu: int}
     */
    private function kemajuan(Collection $baris): array
    {
        $dihitung = $baris->reject(fn (array $b) => $b['status'] === 'dikecualikan');

        $terlewat = $dihitung->where('status', 'terlewat')->count();
        $selesai = $dihitung->where('selesai', true)->count();

        return [
            'total' => $dihitung->count(),
            'selesai' => $selesai,
            'terlewat' => $terlewat,
            // Sisanya, bukan `where('selesai', false)`: baris yang terlewat
            // DAN belum dikumpulkan akan terhitung dua kali bila dihitung
            // dari keadaan `selesai`.
            'menunggu' => $dihitung->count() - $selesai - $terlewat,
        ];
    }

    /**
     * Pengumuman yang sedang tayang di event-event milik anak ini.
     *
     * ---------------------------------------------------------------------
     * Dieja dari event PENEMPATANNYA, bukan dari seluruh event sekolah
     * ---------------------------------------------------------------------
     * `EventAnnouncement` adalah tabel Event, dan scope tenant-nya hanya
     * menyaring sekolah. Tanpa penyaringan tambahan, setiap siswa membaca
     * pengumuman seluruh event sekolah - termasuk kelas yang bukan
     * kelasnya, dan itu kebocoran informasi yang tidak tampak sebagai galat.
     *
     * ---------------------------------------------------------------------
     * Dibatasi lima, terbaru dulu
     * ---------------------------------------------------------------------
     * Beranda ini menjawab "apa yang harus kukerjakan sekarang". Pengumuman
     * keenam dan seterusnya tidak menambah apa pun selain panjang gulir -
     * dan yang paling penting pada hari-H biasanya yang terakhir ditulis.
     *
     * @param  Collection<int, ExamParticipant>  $penempatan
     * @return array<int, array<string, mixed>>
     */
    private function pengumumanBerlaku(Collection $penempatan): array
    {
        $idEvent = $penempatan
            ->map(fn (ExamParticipant $p) => $p->exam?->event_id)
            ->filter()
            ->unique()
            ->values();

        if ($idEvent->isEmpty()) {
            return [];
        }

        return EventAnnouncement::query()
            ->whereIn('event_id', $idEvent)
            ->berlaku()
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn (EventAnnouncement $p) => [
                'id' => $p->id,
                'judul' => $p->title,
                'isi' => $p->body,
                'nada' => $p->nada,
                'berlaku_sampai' => $p->expires_at?->format('d M H:i'),
            ])
            ->all();
    }

    /**
     * Satu baris jadwal, dari sudut pandang anak yang akan mengerjakannya.
     *
     * @param  array{tingkat: string, jumlah_soal: ?int, paket: ?string}|null  $infoSoal
     * @return array<string, mixed>
     */
    private function bentukBaris(
        ExamParticipant $p,
        ?ExamAttempt $attempt,
        ?AttendanceRecord $presensi,
        CarbonInterface $sekarang,
        ?array $infoSoal = null,
    ): array {
        $sesi = $p->session;
        $ruang = $p->room;
        $ujian = $p->exam;

        $mulaiEfektif = $ruang?->bukaEfektif($sesi) ?? $sesi?->access_opens_at;
        $akhirEfektif = $ruang?->akhirEfektif($sesi) ?? $sesi?->hard_end_at;

        $bolehMulai = $sesi !== null
            && $mulaiEfektif !== null
            && $akhirEfektif !== null
            && $sekarang >= $mulaiEfektif
            && $sekarang <= $akhirEfektif;

        $selesai = $attempt !== null
            && in_array($attempt->status, [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA], true);

        // "menunggu" pada kartu utama berarti: hari ini, dan belum selesai.
        // Kartu yang menunjuk ujian minggu depan akan membuat anak menekan
        // tombol yang pasti ditolak gerbangnya.
        //
        // `copy()` WAJIB. `$sekarang` adalah satu instance Carbon yang dipakai
        // ULANG oleh pemanggil untuk setiap baris, dan `modify()` mengubahnya
        // di tempat. Tanpa salinan, batas "besok" ini menggeser `$sekarang`
        // sehari penuh untuk sisa fungsi ini - sehingga status yang dihitung
        // baris 135 dibandingkan dengan BESOK, bukan dengan sekarang.
        //
        // Gejalanya persis kebalikan dari yang terbaca: sesi yang sudah tutup
        // dilaporkan "terlewat" (nada bad) sementara `boleh_mulai` di baris
        // yang sama bernilai true, dan `sekarang` yang dikirim ke peramban
        // bertanggal besok.
        $batasUtama = $sekarang->copy()->addDay();

        $utama = ! $selesai
            && $sesi !== null
            && $mulaiEfektif !== null
            && $akhirEfektif !== null
            && $akhirEfektif >= $sekarang
            && $mulaiEfektif <= $batasUtama;

        $status = $this->statusBaris($p, $attempt, $sesi, $ruang, $presensi, $sekarang);

        return [
            'peserta_id' => $p->id,
            'mapel' => $ujian?->subject?->name,
            'ujian' => $ujian?->title,
            'event' => $ujian?->event?->name,
            'tingkat' => $infoSoal['tingkat'] ?? 'Semua tingkat',
            'jumlah_soal' => $infoSoal['jumlah_soal'] ?? null,
            'durasi' => $sesi?->durasiMenit(),
            'tanggal' => $mulaiEfektif?->format('d M'),
            'tanggal_iso' => $mulaiEfektif?->toIso8601String(),
            'jam' => ($mulaiEfektif === null || $akhirEfektif === null)
                ? null
                : $mulaiEfektif->format('H:i').'–'.$akhirEfektif->format('H:i'),
            'mulai' => $mulaiEfektif?->toIso8601String(),
            'hard_end' => $akhirEfektif?->toIso8601String(),
            'ruang' => $ruang?->eventRoom?->room?->code,
            'ruang_nama' => $ruang?->eventRoom?->room?->name,
            'kursi' => $this->nomorKursi($p),
            'hitung_mundur' => $this->hitungMundur($mulaiEfektif, $sekarang),

            'utama' => $utama,
            'boleh_mulai' => $bolehMulai && ! $selesai,
            'selesai' => $selesai,
            'sedang_berjalan' => $attempt !== null && $attempt->status === ExamAttempt::STATUS_BERJALAN,
            'terkunci' => $attempt !== null && $attempt->dikunci(),
            'nilai_terbit' => $ujian?->event?->hasilTerbit() === true,

            // ----------------------------------------------------------
            // Presensi - keadaan yang TIDAK bisa dibaca anak dari mana pun
            // ----------------------------------------------------------
            // Sampai 2026-11-14 satu-satunya cara anak tahu presensinya
            // sudah diverifikasi adalah membuka gerbang lalu membaca
            // penolakannya. Padahal presensi adalah gerbang ujian: anak yang
            // belum diverifikasi berdiri di depan pintu tanpa cara tahu
            // apakah ia harus memanggil pengawas atau menunggu.
            //
            // `pending` dikirim sebagai status, bukan sebagai `null`: "belum
            // diverifikasi" dan "tidak ada baris presensi" adalah dua keadaan
            // berbeda, tetapi yang kedua tidak bisa terjadi di sini - baris
            // presensi lahir bersama penempatan.
            'presensi' => [
                'status' => $presensi?->attendance_status->value,
                'label' => $presensi?->attendance_status->label()
                    ?? StatusPresensi::Pending->label(),
                'nada' => $presensi?->attendance_status->nada()
                    ?? StatusPresensi::Pending->nada(),
                'jam' => $presensi?->verified_at?->format('H:i'),
                // Membuka gerbang TERGANTUNG izin terlambat milik ujian -
                // aturan yang sama dengan `KelayakanUjian`. Dihitung di sini
                // supaya laman tidak menyimpulkan sendiri dan menampilkan
                // "siap mulai" untuk anak yang gerbangnya pasti menolak.
                'membuka_gerbang' => $presensi !== null
                    && $presensi->attendance_status->membukaGerbang(
                        (bool) $ujian?->allow_late_entry,
                    ),
            ],

            'status' => $status,
            'nada' => $this->nadaBaris($status),
            'susulan' => (bool) ($sesi?->susulan() ?? false),
        ];
    }

    /**
     * Detik sampai sesi ini dibuka, dan itu yang dihitung, bukan jam dinding.
     *
     * Dihitung SERVER dan dikirim sebagai selisih, bukan sebagai waktu buka.
     * Jam peramban anak bisa meleset berjam-jam, dan hitung mundur yang
     * memakai jam perangkat akan menjanjikan "3 menit lagi" pada anak yang
     * sesinya baru dibuka dua jam kemudian. Laman hanya mengurangi angka ini
     * satu per detik sejak prop itu diterima - dan angka yang sudah lewat
     * ditampilkan sebagai nol, bukan sebagai hitung mundur negatif.
     *
     * `null` bila sesinya tidak ada, sudah dibuka, atau sudah berakhir:
     * ketiganya bukan "menunggu", dan menghitung mundur ke waktu yang tidak
     * akan datang adalah janji yang tidak ditepati.
     */
    private function hitungMundur(?CarbonInterface $mulaiEfektif, CarbonInterface $sekarang): ?int
    {
        if ($mulaiEfektif === null || $sekarang->gte($mulaiEfektif)) {
            return null;
        }

        return max(0, (int) $sekarang->diffInSeconds($mulaiEfektif));
    }

    /**
     * Label status baris - kosakata plate 19 apa adanya.
     *
     * Yang dilaporkan di sini adalah keadaan yang paling perlu diketahui
     * anak untuk MEMUTUSKAN, bukan keadaan penempatannya. "presensi belum"
     * jauh lebih berguna daripada "terdaftar" pada ujian yang mulai 20 menit
     * lagi.
     */
    private function statusBaris(
        ExamParticipant $p,
        ?ExamAttempt $attempt,
        ?ExamSession $sesi,
        ?ExamSessionRoom $ruang,
        ?AttendanceRecord $presensi,
        CarbonInterface $sekarang,
    ): string {
        if ($p->status !== ExamParticipant::STATUS_TERDAFTAR) {
            return 'dikecualikan';
        }

        if ($attempt !== null) {
            return match ($attempt->status) {
                ExamAttempt::STATUS_DIKIRIM => 'selesai',
                ExamAttempt::STATUS_KEDALUWARSA => 'waktu habis',
                ExamAttempt::STATUS_DIKUNCI => 'terkunci',
                ExamAttempt::STATUS_BATAL => 'batal',
                default => 'sedang dikerjakan',
            };
        }

        if ($sesi === null) {
            return 'belum dijadwalkan';
        }

        $mulaiEfektif = $ruang?->bukaEfektif($sesi) ?? $sesi->access_opens_at;
        $akhirEfektif = $ruang?->akhirEfektif($sesi) ?? $sesi->hard_end_at;

        if ($akhirEfektif !== null && $sekarang > $akhirEfektif) {
            return 'terlewat';
        }

        // Sesi susulan disebut apa adanya, bukan "terlewat"/"besok". Anak yang
        // dipindah ke susulan harus tahu bahwa ini ujian pengganti - lihat
        // jebakan 06 di rancangan: sesi utama yang sudah lewat membuat barisnya
        // terbaca "terlewat" seolah tidak ada jalan lagi.
        if ($sesi->susulan()) {
            return 'susulan';
        }

        $hadir = $p->exam_session_id !== null
            && $presensi !== null
            && $presensi->verified_at !== null;

        if (! $hadir) {
            if ($mulaiEfektif !== null && $sekarang >= $mulaiEfektif) {
                return 'presensi belum';
            }

            if ($mulaiEfektif !== null && $mulaiEfektif->isSameDay($sekarang)) {
                return 'hari ini';
            }

            return $mulaiEfektif !== null && $mulaiEfektif->isSameDay($sekarang->copy()->addDay())
                ? 'besok'
                : 'terjadwal';
        }

        return $mulaiEfektif !== null && $mulaiEfektif > $sekarang ? 'siap' : 'siap dimulai';
    }

    private function nadaBaris(string $status): string
    {
        return match ($status) {
            'selesai', 'siap', 'siap dimulai' => 'ok',
            'sedang dikerjakan', 'susulan' => 'info',
            'presensi belum', 'terkunci' => 'warn',
            'terlewat', 'waktu habis', 'dikecualikan' => 'bad',
            default => 'mute',
        };
    }

    /**
     * Apakah ada nilai yang sudah keluar - plate 19 menampilkan inboxnya.
     *
     * Sejak Fase 8 jawabannya datang dari `school_events.results_published_at`,
     * bukan dari `exams.publish_results` - kolom itu dijatuhkan karena
     * publikasi adalah satu aksi untuk seluruh event (plate 21).
     *
     * Rantainya peserta -> ujian -> event, dan satu simpul di tengahnya bisa
     * putus (ujian tanpa event); `whereHas` menangani itu sebagai "tidak ada",
     * yang memang jawaban yang benar.
     */
    private function adaNilaiKeluar(int $siswaId): bool
    {
        return ExamAttempt::query()
            ->whereIn('exam_participant_id', ExamParticipant::query()
                ->where('student_id', $siswaId)
                ->pluck('id'))
            ->whereIn('status', [ExamAttempt::STATUS_DIKIRIM, ExamAttempt::STATUS_KEDALUWARSA])
            ->whereHas('penempatan.exam.event', fn ($q) => $q->whereNotNull('results_published_at'))
            ->exists();
    }
}
