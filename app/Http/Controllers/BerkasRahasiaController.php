<?php

namespace App\Http\Controllers;

use App\Support\BerkasRahasia;
use Illuminate\Http\Request;

/** Membuka berkas sensitif yang tersimpan terenkripsi. */
class BerkasRahasiaController extends Controller
{
    /** Web: wajib login, hak akses dicek per berkas. */
    public function show(Request $request)
    {
        $path = (string) $request->query('p');
        abort_unless(BerkasRahasia::bolehBuka($request->user(), $path), 403, 'Anda tidak berhak membuka berkas ini.');

        return BerkasRahasia::respons($path, $request->boolean('unduh'));
    }

    /** Aplikasi Android: keabsahan tautan dicek middleware signed. */
    public function tertanda(Request $request)
    {
        return BerkasRahasia::respons((string) $request->query('p'));
    }
}
