<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Halaman pemohon tanpa login di SINDEN. Setelah ADMINTEL_URL diisi, halaman ini ditutup:
 * yang punya padanan dialihkan ke ADMINTEL, sisanya dijawab 410.
 */
class HalamanPemohonLama
{
    public function handle(Request $request, Closure $next, ?string $tujuan = null)
    {
        $admintel = config('services.admintel.url');
        if (!$admintel) {
            return $next($request);
        }
        if ($request->isMethod('get') && $tujuan === 'foto') {
            return redirect()->away("{$admintel}/foto#" . rawurlencode((string) $request->route('token')));
        }
        if ($request->isMethod('get') && $tujuan === 'beranda') {
            return redirect()->away($admintel);
        }
        abort(410, 'Layanan pemohon sudah pindah ke ADMINTEL.');
    }
}
