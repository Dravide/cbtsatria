<?php

namespace App\Support\Ai;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Penyimpanan status sementara di Redis/Cache untuk tugas AI berbasis queue.
 *
 * Setiap tugas dikunci ke `user_id` dan `school_id` pemohon supaya endpoint
 * status tidak bisa dibaca pengguna atau sekolah lain. Saat `QUEUE_CONNECTION=sync`
 * (misalnya di suite test), job selesai langsung sehingga `responsSetelahDispatch()`
 * tetap mengembalikan `200`/`422` seketika; saat `redis`, ia mengembalikan `202`
 * beserta `poll_url` agar worker PHP-FPM bebas seketika.
 */
final class TugasAiCache
{
    private const TTL_MENIT = 15;

    public static function buatId(): string
    {
        return (string) Str::uuid();
    }

    public static function kunci(string $tugasId): string
    {
        return "ai_tugas:{$tugasId}";
    }

    public static function antre(string $tugasId, int $userId, int $schoolId): void
    {
        Cache::put(self::kunci($tugasId), [
            'status' => 'antre',
            'user_id' => $userId,
            'school_id' => $schoolId,
            'http_status' => 202,
            'muatan' => null,
        ], now()->addMinutes(self::TTL_MENIT));
    }

    /**
     * @param  array<string, mixed>  $muatan
     */
    public static function selesai(string $tugasId, int $userId, int $schoolId, array $muatan, int $httpStatus = 200): void
    {
        Cache::put(self::kunci($tugasId), [
            'status' => 'selesai',
            'user_id' => $userId,
            'school_id' => $schoolId,
            'http_status' => $httpStatus,
            'muatan' => $muatan,
        ], now()->addMinutes(self::TTL_MENIT));
    }

    /**
     * @param  array<string, mixed>  $muatan
     */
    public static function gagal(string $tugasId, int $userId, int $schoolId, array $muatan, int $httpStatus = 422): void
    {
        Cache::put(self::kunci($tugasId), [
            'status' => 'gagal',
            'user_id' => $userId,
            'school_id' => $schoolId,
            'http_status' => $httpStatus,
            'muatan' => $muatan,
        ], now()->addMinutes(self::TTL_MENIT));
    }

    /**
     * @return array{status: string, user_id: int, school_id: int, http_status: int, muatan: array<string, mixed>|null}|null
     */
    public static function ambilMilik(string $tugasId, int $userId, int $schoolId): ?array
    {
        if (! Str::isUuid($tugasId)) {
            return null;
        }

        $rekaman = Cache::get(self::kunci($tugasId));

        if (! is_array($rekaman)) {
            return null;
        }

        if ((int) ($rekaman['user_id'] ?? 0) !== $userId || (int) ($rekaman['school_id'] ?? 0) !== $schoolId) {
            return null;
        }

        return $rekaman;
    }

    public static function responsSetelahDispatch(string $tugasId, int $userId, int $schoolId, string $pollUrl): JsonResponse
    {
        $rekaman = self::ambilMilik($tugasId, $userId, $schoolId);

        if ($rekaman !== null && $rekaman['status'] !== 'antre' && is_array($rekaman['muatan'])) {
            return response()->json($rekaman['muatan'], (int) ($rekaman['http_status'] ?: 200));
        }

        return response()->json([
            'status' => 'antre',
            'tugas_id' => $tugasId,
            'poll_url' => $pollUrl,
        ], 202);
    }

    public static function responsStatus(string $tugasId, int $userId, int $schoolId): JsonResponse
    {
        $rekaman = self::ambilMilik($tugasId, $userId, $schoolId);

        if ($rekaman === null) {
            return response()->json([
                'status' => 'kedaluwarsa',
                'pesan' => 'Tugas AI tidak ditemukan atau sudah kedaluwarsa. Silakan ulangi permintaan.',
            ], 404);
        }

        if ($rekaman['status'] === 'antre') {
            return response()->json([
                'status' => 'antre',
                'tugas_id' => $tugasId,
            ], 202);
        }

        $muatan = is_array($rekaman['muatan']) ? $rekaman['muatan'] : [];
        $httpStatus = (int) ($rekaman['http_status'] ?: ($rekaman['status'] === 'gagal' ? 422 : 200));

        return response()->json([
            'status' => $rekaman['status'],
            'tugas_id' => $tugasId,
            ...$muatan,
        ], $httpStatus);
    }
}
