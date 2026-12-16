<?php

namespace App\Http\Controllers;

use App\Models\PusatDokumen;
use App\Support\MobileAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Pusat Dokumen: petugas mengunggah format dokumen, semua personel mengunduhnya. */
class PusatDokumenController extends Controller
{
    private const MAKS_KB = 20480;

    /** Ekstensi => byte awal berkas yang sah. finfo sering salah mengenali berkas Office, jadi tidak dipakai. */
    private const JENIS = [
        'pdf' => '%PDF',
        'docx' => "PK\x03\x04", 'xlsx' => "PK\x03\x04", 'pptx' => "PK\x03\x04",
        'doc' => "\xD0\xCF\x11\xE0", 'xls' => "\xD0\xCF\x11\xE0", 'ppt' => "\xD0\xCF\x11\xE0",
    ];

    public function index(Request $request)
    {
        $u = $request->user();

        return Inertia::render('PusatDokumen/Index', [
            'dokumen' => PusatDokumen::with('pengunggah:id,name,pangkat')->orderBy('kategori')->orderBy('judul')->get()
                ->map(fn (PusatDokumen $d) => [
                    'id' => $d->id, 'judul' => $d->judul, 'kategori' => $d->kategori, 'ekstensi' => $d->ekstensi, 'ukuran' => $d->ukuran,
                    'pengunggah' => $d->pengunggah ? trim("{$d->pengunggah->pangkat} {$d->pengunggah->name}") : null,
                    'diperbarui' => $d->updated_at?->toIso8601String(), 'boleh_ubah' => $d->bolehDiubah($u),
                ]),
            'bolehUnggah' => MobileAccess::can($u, 'documents.manage'),
        ]);
    }

    /** Satu berkas per permintaan; halaman mengirim beberapa berkas bergiliran. */
    public function store(Request $request): JsonResponse
    {
        $berkas = $request->file('berkas');
        if (!$request->filled('judul') && $berkas instanceof UploadedFile) {
            $request->merge(['judul' => Str::limit(trim(pathinfo($berkas->getClientOriginalName(), PATHINFO_FILENAME)), 150, '')]);
        }
        $d = $this->validasi($request);
        $dokumen = PusatDokumen::create([
            'judul' => $d['judul'], 'kategori' => $d['kategori'], 'user_id' => $request->user()->id, ...$this->simpan($d['berkas']),
        ]);

        return response()->json(['id' => $dokumen->id], 201);
    }

    public function update(Request $request, PusatDokumen $dokumen): JsonResponse
    {
        abort_unless($dokumen->bolehDiubah($request->user()), 403);
        $d = $this->validasi($request, $dokumen);
        $lama = $dokumen->path;
        $dokumen->update(['judul' => $d['judul'], 'kategori' => $d['kategori'], ...(isset($d['berkas']) ? $this->simpan($d['berkas']) : [])]);
        if ($dokumen->path !== $lama) {
            Storage::disk('local')->delete($lama);
        }

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, PusatDokumen $dokumen): JsonResponse
    {
        abort_unless($dokumen->bolehDiubah($request->user()), 403);
        $dokumen->delete();
        Storage::disk('local')->delete($dokumen->path);

        return response()->json(['ok' => true]);
    }

    public function unduh(PusatDokumen $dokumen)
    {
        abort_unless(Storage::disk('local')->exists($dokumen->path), 404, 'Berkas dokumen tidak ditemukan di server.');

        return Storage::disk('local')->download($dokumen->path, $dokumen->namaUnduhan(), ['X-Content-Type-Options' => 'nosniff']);
    }

    private function validasi(Request $request, ?PusatDokumen $dokumen = null): array
    {
        return $request->validate([
            'kategori' => ['required', 'string', 'max:60'],
            'judul' => ['required', 'string', 'max:150', Rule::unique('pusat_dokumen')->where('kategori', $request->string('kategori')->value())->ignore($dokumen)],
            'berkas' => [$dokumen ? 'nullable' : 'required', 'file', 'max:' . self::MAKS_KB, 'extensions:' . implode(',', array_keys(self::JENIS)), $this->isiSesuai(...)],
        ], [
            'kategori.required' => 'Isi kategori dokumen.',
            'judul.required' => 'Isi nama dokumen.',
            'judul.unique' => 'Nama ini sudah ada di kategori tersebut. Pakai tombol Ubah untuk mengganti berkasnya.',
            'berkas.required' => 'Pilih berkas dokumen.',
            'berkas.uploaded' => 'Berkas gagal diunggah. Ukurannya mungkin melebihi batas server.',
            'berkas.max' => 'Ukuran berkas maksimal 20 MB.',
            'berkas.extensions' => 'Jenis berkas harus PDF, Word, Excel, atau PowerPoint.',
        ]);
    }

    private function isiSesuai(string $attribute, mixed $berkas, \Closure $fail): void
    {
        $awal = $berkas instanceof UploadedFile ? self::JENIS[strtolower($berkas->getClientOriginalExtension())] ?? null : null;
        if ($awal === null || file_get_contents($berkas->getRealPath(), length: 4) !== $awal) {
            $fail('Isi berkas tidak sesuai dengan jenisnya.');
        }
    }

    /** @return array{path: string, ekstensi: string, ukuran: int} */
    private function simpan(UploadedFile $berkas): array
    {
        $ekstensi = strtolower($berkas->getClientOriginalExtension());
        $path = $berkas->storeAs('pusat-dokumen', Str::uuid() . '.' . $ekstensi, 'local');
        abort_if($path === false, 500, 'Berkas gagal disimpan di server.');

        return ['path' => $path, 'ekstensi' => $ekstensi, 'ukuran' => $berkas->getSize()];
    }
}
