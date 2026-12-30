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
    /** Pesan terbaru yang dimuat saat satu nomor dibuka. */
    private const MAKS_PESAN = 100;

    /** Daftar per nomor tujuan, diurutkan dari yang terakhir dikirimi pesan. */
    public function index(Request $request)
    {
        $filters = $this->filter($request);

        if (!Schema::hasTable('whatsapp_logs')) {
            return Inertia::render('WhatsappLogs/Index', [
                'logs' => ['data' => [], 'total' => 0, 'last_page' => 1, 'links' => []],
                'filters' => $filters,
                'counts' => ['terkirim' => 0, 'tidak_pasti' => 0, 'gagal' => 0],
                'belumMigrasi' => true,
            ]);
        }

        $dasar = $this->kueri($filters);
        $counts = (clone $dasar)->selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');

        $nomor = (clone $dasar)
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->selectRaw("phone, count(*) as jumlah, max(id) as terakhir_id,
                sum(case when status = 'gagal' then 1 else 0 end) as gagal,
                sum(case when status = 'tidak_pasti' then 1 else 0 end) as tidak_pasti")
            ->groupBy('phone')->orderByDesc('terakhir_id')
            ->paginate(20)->withQueryString();
        $terakhir = WhatsappLog::findMany($nomor->pluck('terakhir_id'))->keyBy('id');

        return Inertia::render('WhatsappLogs/Index', [
            'logs' => $nomor->through(fn ($n) => [
                'phone' => $n->phone,
                'jumlah' => (int) $n->jumlah,
                'gagal' => (int) $n->gagal,
                'tidak_pasti' => (int) $n->tidak_pasti,
                'terakhir' => [
                    'at' => $terakhir[$n->terakhir_id]?->created_at?->toIso8601String(),
                    'summary' => $terakhir[$n->terakhir_id]?->summary,
                    'status' => $terakhir[$n->terakhir_id]?->status,
                ],
            ]),
            'filters' => $filters,
            'counts' => [
                'terkirim' => (int) ($counts['terkirim'] ?? 0),
                'tidak_pasti' => (int) ($counts['tidak_pasti'] ?? 0),
                'gagal' => (int) ($counts['gagal'] ?? 0),
            ],
            'belumMigrasi' => false,
        ]);
    }

    /** Pesan ke satu nomor (sesuai filter yang sedang dipakai) beserta pemilik nomornya. phone kosong = tanpa nomor. */
    public function nomor(Request $request)
    {
        $phone = $request->query('phone') ?: null;
        $filters = $this->filter($request);
        $pesan = $this->kueri($filters)
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->where('phone', $phone)
            ->with('user:id,name,pangkat')->latest('id')->limit(self::MAKS_PESAN)->get();

        return response()->json([
            'penerima' => PemilikNomorWa::cari($phone),
            'pesan' => $pesan->map(fn (WhatsappLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at?->toIso8601String(),
                'phone' => $l->phone,
                'status' => $l->status,
                'summary' => $l->summary,
                // Kode rahasia sudah disamarkan saat disimpan. rescue: isi tidak terbaca bila APP_KEY pernah diganti.
                'isi' => rescue(fn () => $l->body, null, false),
                'source' => $l->asal(),
                'error' => $l->error,
                'essential' => $l->essential,
                'user' => $l->user ? trim(($l->user->pangkat ? $l->user->pangkat . ' ' : '') . $l->user->name) : null,
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    private function filter(Request $request): array
    {
        $date = fn ($v) => $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : null;

        return [
            'search' => trim((string) $request->query('search', '')) ?: null,
            'status' => in_array($request->query('status'), ['terkirim', 'tidak_pasti', 'gagal'], true) ? $request->query('status') : null,
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
        ];
    }

    /** Semua filter kecuali status, karena kartu ringkasan menghitung ketiga status. */
    private function kueri(array $filters)
    {
        return WhatsappLog::query()
            ->when($filters['from'], fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'], fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($filters['search'], function ($q, $v) {
                $like = '%' . addcslashes($v, '%_\\') . '%';
                $nomorPenerima = PemilikNomorWa::nomorDari($v);
                $q->where(fn ($w) => $w->where('phone', 'like', $like)->orWhereIn('phone', $nomorPenerima)->orWhere('summary', 'like', $like)
                    ->orWhere('source', 'like', $like)->orWhere('error', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)));
            });
    }
}
