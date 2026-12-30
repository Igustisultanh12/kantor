<?php

namespace App\Http\Controllers;

use App\Models\WhatsappLog;
use App\Support\PemilikNomorWa;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/** Log WhatsApp (khusus admin): pesan yang terkirim, tidak pasti, dan gagal lewat gateway. */
class WhatsappLogController extends Controller
{
    public function index(Request $request)
    {
        $date = fn ($v) => $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : null;
        $filters = [
            'search' => trim((string) $request->query('search', '')) ?: null,
            'status' => in_array($request->query('status'), ['terkirim', 'tidak_pasti', 'gagal'], true) ? $request->query('status') : null,
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
        ];

        if (!Schema::hasTable('whatsapp_logs')) {
            return Inertia::render('WhatsappLogs/Index', [
                'logs' => ['data' => [], 'total' => 0, 'last_page' => 1, 'links' => []],
                'filters' => $filters,
                'counts' => ['terkirim' => 0, 'tidak_pasti' => 0, 'gagal' => 0],
                'belumMigrasi' => true,
            ]);
        }

        $base = WhatsappLog::query()
            ->when($filters['from'], fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'], fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($filters['search'], function ($q, $v) {
                $like = '%' . addcslashes($v, '%_\\') . '%';
                $q->where(fn ($w) => $w->where('phone', 'like', $like)->orWhere('summary', 'like', $like)
                    ->orWhere('source', 'like', $like)->orWhere('error', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)));
            });

        $counts = (clone $base)->selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');

        $logs = (clone $base)->with('user:id,name,pangkat')
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->latest('id')->paginate(50)->withQueryString()
            ->through(fn (WhatsappLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'phone' => $l->phone,
                'status' => $l->status,
                'summary' => $l->summary,
                'source' => $l->source,
                'error' => $l->error,
                'essential' => $l->essential,
                'user' => $l->user ? trim(($l->user->pangkat ? $l->user->pangkat . ' ' : '') . $l->user->name) : null,
            ]);

        return Inertia::render('WhatsappLogs/Index', [
            'logs' => $logs,
            'filters' => $filters,
            'counts' => [
                'terkirim' => (int) ($counts['terkirim'] ?? 0),
                'tidak_pasti' => (int) ($counts['tidak_pasti'] ?? 0),
                'gagal' => (int) ($counts['gagal'] ?? 0),
            ],
            'belumMigrasi' => false,
        ]);
    }

    /** Rincian satu pesan: pemilik nomor dan isi pesan (kode rahasia sudah disamarkan saat disimpan). */
    public function show(WhatsappLog $log)
    {
        return response()->json([
            'penerima' => PemilikNomorWa::cari($log->phone),
            // rescue: isi tidak terbaca bila APP_KEY pernah diganti.
            'isi' => rescue(fn () => $log->body, null, false),
        ])->header('Cache-Control', 'no-store');
    }
}
