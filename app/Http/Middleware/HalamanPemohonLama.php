<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Halaman pemohon tanpa login di SINDEN. Setelah alamat ADMINTEL diisi, halaman ini ditutup:
 * yang punya padanan dialihkan ke ADMINTEL, sisanya dijawab 410.
 */
class HalamanPemohonLama
{
    public function handle(Request $request, Closure $next, ?string $tujuan = null)
    {
        $admintel = \App\Support\Admintel::url();
        if (!$admintel) {
            return $next($request);
        }
        if ($request->isMethod('get') && $tujuan === 'foto') {
            return redirect()->away("{$admintel}/foto#" . rawurlencode((string) $request->route('token')));
        }
        if ($request->isMethod('get') && $tujuan === 'beranda') {
            // Tautan Inertia dibuka lewat XHR: pengalihan biasa ke domain lain diblokir CORS, jadi browser yang diminta pindah.
            return Inertia::location($admintel);
        }
        abort(410, 'Layanan pemohon sudah pindah ke ADMINTEL.');
    }
}
