<?php

namespace App\Domain\Exam\Http\Controllers;

use App\Domain\Exam\Models\ExamParticipant;
use App\Domain\Exam\Models\ExamQuestion;
use App\Domain\Question\Models\QuestionMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Media soal yang dibaca SISWA yang sedang mengerjakan - wireframe plate 23.
 *
 * =====================================================================
 * Mengapa rute ini ada, padahal `/guru/berkas/{media}` sudah ada
 * =====================================================================
 * `MediaSoalController` menjaga berkasnya dengan `Gate::allows('view', $soal)`,
 * dan `QuestionPolicy::view()` bertanya "apakah Guru ini mengampu mapel soal
 * itu" lewat `TeachingAssignment`. Siswa TIDAK punya penugasan mengajar, dan
 * tidak akan pernah punya - sehingga seluruh soal bergambar di plate 23
 * berakhir 404 di layar peserta kalau rute itu yang dipakai.
 *
 * Yang tidak boleh dilakukan adalah melonggarkan `QuestionPolicy` supaya
 * Siswa lolos: policy itu satu-satunya penjaga BANK SOAL, dan satu cabang
 * `if ($user->isStudent()) return true;` di dalamnya membuka seluruh soal
 * yang belum diujikan kepada 300 anak yang menebak id-nya.
 *
 * Karena itu rutenya DIPISAH, dan yang dijaga di sini bukan soalnya
 * melainkan PENEMPATANNYA. Pertanyaan yang dijawab kelas ini: "apakah anak
 * ini memang peserta ujian yang butirnya memuat berkas ini" - dan jawabannya
 * hanya bisa ya bagi berkas yang memang sudah dikirim ke peramban anak itu.
 *
 * ---------------------------------------------------------------------
 * Yang diperiksa, dan mengapa ketiganya
 * ---------------------------------------------------------------------
 *   1. Penempatan itu MILIK siswa yang meminta. Bukan pemeriksaan sekolah -
 *      itu sudah dijawab SchoolScope saat binding. Ini pemeriksaan
 *      kepemilikan baris, dan jawabannya 404: pola yang sama dengan
 *      SiswaDasar::milikSaya().
 *   2. Butir snapshot itu milik ujian dari penempatan yang sama. Tanpa ini,
 *      siswa yang punya satu penempatan sah bisa membaca gambar dari ujian
 *      lain di sekolah yang sama - dan id snapshot itu berurutan.
 *   3. Id berkas itu memang TERCANTUM di `media_json` butir tersebut.
 *      Pemeriksaan yang paling menentukan: `exam_questions.media_json`
 *      adalah daftar berkas yang sudah sampai ke layar anak, dan berkas soal
 *      LAIN di bank soal - yang belum diujikan - tidak ada di daftar itu.
 *      Tanpa langkah ini, rutenya menjadi pintu baca seluruh bank soal satu
 *      sekolah lewat nomor id.
 *
 * ---------------------------------------------------------------------
 * Mengapa modul Exam, bukan Attendance
 * ---------------------------------------------------------------------
 * Peta modul mengizinkan `Exam -> Question` dan TIDAK mengizinkan
 * `Attendance -> Question` (`DomainBoundariesTest`). Yang dipegang kelas ini
 * adalah penempatan, snapshot, dan berkas medianya - ketiganya milik Exam
 * dan Question, dan tidak satu pun menyentuh attempt. Menaruhnya di
 * Attendance akan memaksa satu entri peta baru hanya demi satu rute
 * pembacaan berkas.
 */
class ExamMediaSiswaController
{
    public function tampilkan(
        Request $request,
        string|int $peserta,
        string|int $soal,
        string|int $media,
    ): StreamedResponse {
        if (! ctype_digit((string) $peserta) || ! ctype_digit((string) $soal) || ! ctype_digit((string) $media)) {
            abort(404);
        }

        $pesertaId = (int) $peserta;
        $soalId = (int) $soal;
        $mediaId = (int) $media;
        $user = $request->user();
        $schoolId = (int) $user->school_id;

        $infoPeserta = $this->infoPeserta($schoolId, $pesertaId);

        // 1 - kepemilikan penempatan.
        if ($infoPeserta === null || $infoPeserta['student_id'] !== (int) $user->id) {
            abort(404);
        }

        $examId = $infoPeserta['exam_id'];
        $petaMedia = $this->petaMediaUjian($schoolId, $examId);

        // 2 & 3 - snapshot milik ujian yang sama dan berkas tercantum di snapshot butir tersebut.
        if (! isset($petaMedia[$soalId][$mediaId])) {
            abort(404);
        }

        $infoBerkas = $this->infoBerkas($schoolId, $mediaId);

        if ($infoBerkas === null) {
            abort(404);
        }

        $jalur = $infoBerkas['storage_path'];

        if ($jalur === null || ! Storage::disk('local')->exists($jalur)) {
            abort(404, 'Berkasnya tidak ada di penyimpanan.');
        }

        return Storage::disk('local')->response(
            $jalur,
            $infoBerkas['nama_asli'] ?? basename($jalur),
            [
                'Content-Type' => $infoBerkas['mime_type'] ?? 'application/octet-stream',
                'Cache-Control' => 'private, max-age=86400, immutable',
            ],
        );
    }

    /**
     * @return array{student_id: int, exam_id: int}|null
     */
    private function infoPeserta(int $schoolId, int $pesertaId): ?array
    {
        $kunci = "cbt:peserta_media:{$schoolId}:{$pesertaId}";
        $tersimpan = Cache::get($kunci);
        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $baris = ExamParticipant::query()
            ->where('school_id', $schoolId)
            ->whereKey($pesertaId)
            ->first(['student_id', 'exam_id']);

        if ($baris === null) {
            return null;
        }

        $data = [
            'student_id' => (int) $baris->student_id,
            'exam_id' => (int) $baris->exam_id,
        ];

        Cache::put($kunci, $data, 600);

        return $data;
    }

    /**
     * Peta `[exam_question_id => [media_id => true]]` seluruh soal pada satu ujian.
     *
     * @return array<int, array<int, bool>>
     */
    private function petaMediaUjian(int $schoolId, int $examId): array
    {
        return Cache::remember(
            ExamQuestion::kunciCacheMedia($schoolId, $examId),
            600,
            function () use ($schoolId, $examId): array {
                $daftar = ExamQuestion::query()
                    ->where('school_id', $schoolId)
                    ->where('exam_id', $examId)
                    ->get(['id', 'media_json', 'opsi_json']);

                $peta = [];

                foreach ($daftar as $butir) {
                    $idButir = (int) $butir->id;
                    $peta[$idButir] = [];

                    foreach ($butir->media_json ?? [] as $berkas) {
                        if (is_array($berkas) && isset($berkas['id'])) {
                            $peta[$idButir][(int) $berkas['id']] = true;
                        }
                    }

                    foreach ($butir->opsi_json ?? [] as $opsi) {
                        foreach ((is_array($opsi) ? ($opsi['media'] ?? []) : []) as $berkas) {
                            if (is_array($berkas) && isset($berkas['id'])) {
                                $peta[$idButir][(int) $berkas['id']] = true;
                            }
                        }
                    }
                }

                return $peta;
            },
        );
    }

    /**
     * @return array{storage_path: ?string, nama_asli: ?string, mime_type: ?string}|null
     */
    private function infoBerkas(int $schoolId, int $mediaId): ?array
    {
        $kunci = "cbt:qmedia_meta:{$schoolId}:{$mediaId}";
        $tersimpan = Cache::get($kunci);
        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $baris = QuestionMedia::query()
            ->where('school_id', $schoolId)
            ->whereKey($mediaId)
            ->first(['storage_path', 'nama_asli', 'mime_type']);

        if ($baris === null) {
            return null;
        }

        $data = [
            'storage_path' => $baris->storage_path,
            'nama_asli' => $baris->nama_asli,
            'mime_type' => $baris->mime_type,
        ];

        Cache::put($kunci, $data, 600);

        return $data;
    }
}
