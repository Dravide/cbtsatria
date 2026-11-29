<?php

namespace App\Domain\Identity\Http\Middleware;

use App\Domain\Identity\Enums\Role;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga konsol Operator (/operator).
 *
 * Mengizinkan Operator dan Admin; Guru, Siswa, dan Pengawas ditolak 403.
 */
class AksesOperator
{
    public function handle(Request $request, Closure $next): Response
    {
        $pengguna = Auth::user();

        if ($pengguna === null) {
            return redirect()->route('login');
        }

        if (! $pengguna->role->isAdminOrOperator()) {
            abort(403, 'Konsol ini hanya untuk Operator dan Admin.');
        }

        return $next($request);
    }
}
