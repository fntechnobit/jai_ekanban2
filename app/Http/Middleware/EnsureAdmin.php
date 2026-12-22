<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hanya Super Admin dan Admin. Untuk rute yang menghapus atau menimpa data secara massal dan
 * tidak punya menu sendiri (hapus jadwal, reset balance, samakan saldo): menyembunyikan
 * tombolnya saja tidak cukup, karena rutenya tetap bisa dipanggil akun mana pun.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->isAdmin()) {
            abort(403, 'Hanya Super Admin dan Admin yang boleh menjalankan aksi ini.');
        }

        return $next($request);
    }
}
