<?php

namespace App\Http\Controllers;

use App\Models\StampLog;
use App\Models\SignatureRequest;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;
use setasign\Fpdi\Fpdi;

class StampController extends Controller
{
    /**
     * Halaman Utama Manajemen Stempel
     * Memasok data Antrian dan Riwayat ke Radar Vue.
     */
    public function index()
    {
        return Inertia::render('Stamp/StampManagement', [
            // 1. ANTRIAN: Berkas yang sudah di-TTD tapi BELUM distempel
            // Perbaikan: Menambahkan pengecekan status NULL pada is_stamped
            'approvedRequests' => SignatureRequest::where('status', 'approved')
                                    ->where(function($q) {
                                        $q->where('is_stamped', false)
                                          ->orWhereNull('is_stamped');
                                    })
                                    ->latest()
                                    ->get(),

            // 2. RIWAYAT: Mengambil seluruh log berkas yang BERHASIL distempel
            'stampHistory' => StampLog::with('user')
                                    ->latest()
                                    ->get()
                                    ->map(function($log) {
                                        return [
                                            'id' => $log->id,
                                            'subject' => $log->subject,
                                            'file_url' => \App\Support\BerkasRahasia::url((string) $log->file_path),
                                            'operator' => $log->user ? $log->user->name : 'Sistem',
                                            'date' => $log->created_at->format('d M Y H:i'),
                                            'is_manual' => $log->is_manual
                                        ];
                                    }),

            // 3. MASTER STEMPEL: Untuk pratinjau di Vue
            'commanderStamp' => Setting::where('key', 'commander_stamp')->value('value')
        ]);
    }

    /**
     * AMUNISI BARU: Upload Manual Taktis
     * Berkas disimpan ke database terlebih dahulu sebelum masuk antrian.
     */
    public function uploadManual(Request $request)
    {
        $request->validate([
            'pdf_file' => 'required|mimes:pdf|max:10240',
            'subject' => 'required|string|max:255',
        ]);

        if ($request->hasFile('pdf_file')) {
            // Simpan file ke folder storage signatures agar seragam
            $path = \App\Support\BerkasRahasia::simpan($request->file('pdf_file'), 'signatures');

            // Daftarkan ke tabel signature_requests dengan status langsung 'approved'
            SignatureRequest::create([
                'user_id' => auth()->id(),
                'subject' => $request->subject,
                'file_path' => $path,
                'status' => 'approved', 
                'is_stamped' => false,
                'letter_number' => 'MANUAL-' . date('YmdHis'),
            ]);

            return back()->with('success', 'Radar: Berkas manual berhasil masuk antrian stempel.');
        }

        return back()->with('error', 'Gagal memproses upload berkas manual.');
    }

    /**
     * AMUNISI BARU: Halaman Konfigurasi Stempel
     * Melayani render StampSetting.vue untuk penggantian Master PNG Stempel.
     */
    public function setting()
    {
        return Inertia::render('Settings/StampSetting', [
            // Hanya pengaturan publik (audit K02): rahasia tidak boleh ke browser.
            'settings' => \App\Http\Middleware\HandleInertiaRequests::publicSettings(Setting::all()->pluck('value', 'key')->all())
        ]);
    }

    /**
     * Eksekusi Proses Stempel (Serangan Pamungkas)
     * Membedah PDF dan menyuntikkan gambar stempel secara fisik di koordinat terpilih.
     */
    public function apply(Request $request)
    {
        $request->validate([
            'subject' => 'required',
            'x' => 'required|numeric',
            'y' => 'required|numeric',
            'width' => 'required|numeric',
            'target_page' => 'required|integer',
            // Audit T06: berkas manual wajib PDF (dulu tanpa validasi -> ekstensi ditebak dari isi).
            'pdf_file' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        $stampFile = Setting::where('key', 'commander_stamp')->value('value');
        $originalFilePath = "";
        $isManual = false;

        // Cek Sumber Berkas: Manual atau Jalur Reguler
        if ($request->hasFile('pdf_file')) {
            $isManual = true;
        } else {
            $sigReq = SignatureRequest::findOrFail($request->request_id);
            $originalFilePath = $sigReq->file_path;
        }

        // --- PROSES BEDAH PDF MENGGUNAKAN FPDI ---
        $pdf = new Fpdi();
        $sementara = [];

        try {
            // Salinan polos di folder privat, dihapus di blok finally.
            $salin = function (string $path, string $ekstensi) use (&$sementara) {
                return \App\Support\BerkasRahasia::polos($path, function (string $polos) use (&$sementara, $ekstensi) {
                    $sementara[] = $tujuan = \App\Support\BerkasRahasia::sementara($ekstensi);
                    copy($polos, $tujuan);
                    return $tujuan;
                });
            };
            $sourcePath = $isManual ? $request->file('pdf_file')->getRealPath() : $salin($originalFilePath, 'pdf');
            $gambarStempel = \App\Support\BerkasRahasia::ada($stampFile) ? $salin($stampFile, 'png') : null;

            $pageCount = $pdf->setSourceFile($sourcePath);

            for ($i = 1; $i <= $pageCount; $i++) {
                $tplIdx = $pdf->importPage($i);
                $size = $pdf->getImportedPageSize($tplIdx);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tplIdx);

                if ($i == $request->target_page) {
                    // Kalkulasi koordinat absolut berdasarkan ukuran kertas asli PDF
                    $absX = $request->x * $size['width'];
                    $absY = $request->y * $size['height'];
                    $absW = $request->width * $size['width'];
                    
                    if ($gambarStempel) {
                        $pdf->Image($gambarStempel, $absX, $absY, $absW);
                    }
                }
            }

            // Tentukan Nama File Baru
            $newFileName = 'stamped/STAMPED_' . time() . '_' . \Illuminate\Support\Str::random(6) . '.pdf';
            $sementara[] = $hasilPolos = \App\Support\BerkasRahasia::sementara('pdf');
            $pdf->Output($hasilPolos, 'F');
            \App\Support\BerkasRahasia::simpanDari($hasilPolos, $newFileName);

            // --- PENCATATAN LOG (SANGAT VITAL) ---
            StampLog::create([
                'user_id' => auth()->id(),
                'subject' => $request->subject,
                'file_path' => $newFileName,
                'x' => $request->x,
                'y' => $request->y,
                'page' => $request->target_page,
                'is_manual' => $isManual
            ]);

            // Jika dari sistem regular, update status di tabel asal (SignatureRequest)
            if (!$isManual && isset($request->request_id)) {
                SignatureRequest::where('id', $request->request_id)->update(['is_stamped' => true]);
            }

            return back()->with('success', 'Radar: Dokumen Telah Berhasil Distempel dan Diarsipkan!');

        } catch (\Exception $e) {
            \Log::error("Gagal Stempel: " . $e->getMessage());
            return back()->with('error', 'Radar Error: ' . ' (' . \App\Support\ErrorRef::log($e) . ')');
        } finally {
            foreach ($sementara as $f) {
                @unlink($f);
            }
        }
    }
}