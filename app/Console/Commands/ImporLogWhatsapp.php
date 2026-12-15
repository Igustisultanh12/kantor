<?php

namespace App\Console\Commands;

use App\Models\WhatsappLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Mengisi Log WhatsApp dari catatan lama di storage/logs/laravel*.log (sebelum tabel whatsapp_logs ada).
 * Hanya nomor, waktu, dan status yang bisa diambil; judul pesan tidak tercatat di laravel.log.
 * Tanpa --simpan hanya menampilkan ringkasan. Aman dijalankan ulang (baris yang sama dilewati).
 */
class ImporLogWhatsapp extends Command
{
    protected $signature = 'wa-log:impor {--simpan : Benar-benar menyimpan ke tabel whatsapp_logs} {--hari=90 : Ambil catatan sekian hari terakhir}';

    protected $description = 'Isi Log WhatsApp dari catatan lama laravel.log';

    public const SUMBER = 'Impor laravel.log';

    /** [pola, status, alasan]. Grup "no" = nomor tujuan bila ada. */
    private const POLA = [
        ['/WA Terkirim ke: (?<no>\d+)/', 'terkirim', null],
        ['/Berhasil Terkirim ke (?<nama>.+?)\. Respon:/', 'terkirim', null],
        ['/Notifikasi WA diblokir oleh Admin.*Target: (?<no>[\d+\-\s]+)/', 'gagal', 'Notifikasi WA dimatikan di Pengaturan'],
        ['/Target phone number is empty/', 'gagal', 'Nomor tujuan kosong'],
        ['/Server WA Port 3000 merespon gagal: (?<err>.*)/', 'gagal', 'Gateway menolak: '],
        ['/Koneksi ke Server WA Gagal: (?<err>.*)/', 'gagal', ''],
        ['/Gagal mengirim WA ke (?<nama>.+?): (?<err>.*)/', 'gagal', 'Ucapan ulang tahun: '],
        ['/Gangguan Radar WA Gateway: (?<err>.*)/', 'gagal', 'Ucapan ulang tahun: '],
        ['/Gateway merespons Gagal untuk (?<nama>.+?)\. Respon: (?<err>.*)/', 'gagal', 'Tes ucapan: '],
        ['/Gagal menghubungi WA Gateway\. Pesan: (?<err>.*)/', 'gagal', 'Tes ucapan: '],
    ];

    public function handle(): int
    {
        $berkas = glob(storage_path('logs/laravel*.log')) ?: [];
        if (!$berkas) {
            $this->warn('Tidak ada berkas storage/logs/laravel*.log.');
            return self::SUCCESS;
        }

        $batas = now()->subDays(max(1, (int) $this->option('hari')));
        $baris = [];
        foreach ($berkas as $path) {
            $f = new \SplFileObject($path);
            while (!$f->eof()) {
                $line = (string) $f->fgets();
                if (!preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] \w+\.\w+: (.*)$/', $line, $m)) {
                    continue;
                }
                $item = $this->cocokkan($m[2]);
                if ($item === null) {
                    continue;
                }
                $waktu = Carbon::parse($m[1]);
                if ($waktu->lt($batas)) {
                    continue;
                }
                $baris[] = $item + ['created_at' => $waktu];
            }
        }

        $hitung = collect($baris)->countBy('status');
        $this->info(sprintf('Ditemukan %d catatan (terkirim %d, tidak pasti %d, gagal %d) dari %d berkas.',
            count($baris), $hitung['terkirim'] ?? 0, $hitung['tidak_pasti'] ?? 0, $hitung['gagal'] ?? 0, count($berkas)));

        if (!$this->option('simpan')) {
            $this->line('Pratinjau saja. Jalankan dengan --simpan untuk menyimpan.');
            return self::SUCCESS;
        }

        $baru = 0;
        foreach ($baris as $b) {
            $ada = WhatsappLog::where('source', self::SUMBER)->where('created_at', $b['created_at'])
                ->where('status', $b['status'])->where('phone', $b['phone'])->where('error', $b['error'])->exists();
            if ($ada) {
                continue;
            }
            // forceFill: created_at harus memakai waktu asli dari laravel.log (bukan kolom fillable).
            (new WhatsappLog())->forceFill($b + ['source' => self::SUMBER, 'summary' => null, 'essential' => false, 'user_id' => null])->save();
            $baru++;
        }
        $this->info("Tersimpan {$baru} catatan baru (" . (count($baris) - $baru) . ' sudah ada sebelumnya).');

        return self::SUCCESS;
    }

    /** @return array{phone: ?string, status: string, error: ?string}|null */
    private function cocokkan(string $pesan): ?array
    {
        foreach (self::POLA as [$pola, $status, $alasan]) {
            if (!preg_match($pola, $pesan, $m)) {
                continue;
            }
            $err = isset($m['err']) ? trim(preg_replace('/\s*\{.*\}\s*\[\]$|\s*\[\]\s*\[\]$/', '', $m['err'])) : null;
            if ($status === 'gagal' && $err !== null && str_contains($err, 'cURL error 28')) {
                $status = 'tidak_pasti';
            }
            $error = $status === 'terkirim' ? null : WhatsappLog::bersihkanError(trim(($alasan ?? '') . ($err ?? '')));
            $phone = isset($m['no']) ? preg_replace('/\D/', '', $m['no']) : null;
            if ($phone !== null && str_starts_with($phone, '0')) {
                $phone = '62' . substr($phone, 1);
            }
            return [
                'phone' => $phone !== '' ? $phone : null,
                'status' => $status,
                'error' => $error !== '' ? $error : null,
            ];
        }
        return null;
    }
}
