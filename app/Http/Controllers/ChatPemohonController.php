<?php

namespace App\Http\Controllers;

use App\Models\ChatPemohon;
use App\Models\ChatPemohonPesan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Petugas membalas chat pemohon dari ADMINTEL. */
class ChatPemohonController extends Controller
{
    public function index(Request $request)
    {
        $this->cekPetugas($request);

        return Inertia::render('ChatPemohon/Index', ['awal' => $this->daftar('terbuka'), 'idAwal' => $request->integer('id') ?: null]);
    }

    /** Daftar dan, bila dipilih, isi percakapannya. Membuka percakapan menandainya sudah dibaca. */
    public function data(Request $request): JsonResponse
    {
        $this->cekPetugas($request);
        $d = $request->validate(['status' => 'nullable|in:terbuka,selesai', 'id' => 'nullable|integer']);
        $c = isset($d['id']) ? ChatPemohon::find($d['id']) : null;
        if ($c && $c->belum_dibaca > 0) {
            $c->update(['belum_dibaca' => 0]);
        }

        return response()->json([
            'daftar' => $this->daftar($d['status'] ?? 'terbuka'),
            'chat' => $c ? $this->baris($c) + [
                'no_wa' => $c->no_wa,
                'skhpp_id' => $c->skhpp_id,
                'pesan' => $c->isiPercakapan()->map(fn ($p) => ['id' => $p->id, 'petugas' => $p->user_id ? ($p->petugas?->name ?? 'Petugas') : null, 'isi' => $p->isi, 'waktu' => $p->created_at?->toIso8601String()]),
            ] : null,
        ]);
    }

    /** Pesan pemohon paling baru, untuk suara notifikasi. Isi pesan tidak dikirim dan status baca tidak berubah. */
    public function terbaru(Request $request): JsonResponse
    {
        $this->cekPetugas($request);
        $id = ChatPemohonPesan::whereNull('user_id')->max('id');
        $c = $id ? ChatPemohon::find(ChatPemohonPesan::whereKey($id)->value('chat_pemohon_id')) : null;

        return response()->json(['id' => (int) $id, 'chat' => $c?->id, 'nama' => $c?->nama]);
    }

    public function balas(Request $request, ChatPemohon $chat): JsonResponse
    {
        $this->cekPetugas($request);
        $d = $request->validate(['isi' => 'required|string|max:1000'], ['isi.required' => 'Tulis balasannya dulu.', 'isi.max' => 'Balasan maksimal 1000 huruf.']);
        $chat->dariPetugas($request->user(), $d['isi']);

        return response()->json(['ok' => true]);
    }

    public function status(Request $request, ChatPemohon $chat): JsonResponse
    {
        $this->cekPetugas($request);
        $chat->update(['status' => $request->validate(['status' => 'required|in:terbuka,selesai'])['status'], 'belum_dibaca' => 0]);

        return response()->json(['ok' => true]);
    }

    private function daftar(string $status)
    {
        return ChatPemohon::where('status', $status)->latest('pesan_terakhir_at')->limit(100)->get()->map($this->baris(...));
    }

    private function baris(ChatPemohon $c): array
    {
        return ['id' => $c->id, 'nama' => $c->nama, 'status' => $c->status, 'terverifikasi' => $c->terverifikasi(), 'belum_dibaca' => $c->belum_dibaca, 'waktu' => $c->pesan_terakhir_at?->toIso8601String()];
    }

    private function cekPetugas(Request $request): void
    {
        abort_unless(ChatPemohon::bolehMembalas($request->user()), 403);
    }
}
