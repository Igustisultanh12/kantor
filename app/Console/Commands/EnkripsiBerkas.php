<?php

namespace App\Console\Commands;

use App\Support\BerkasRahasia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Pindahkan berkas sensitif lama dari folder publik ke penyimpanan privat terenkripsi. */
class EnkripsiBerkas extends Command
{
    protected $signature = 'berkas:enkripsi {--simpan : Kerjakan sungguhan; tanpa opsi ini hanya pratinjau}';

    protected $description = 'Enkripsi berkas sensitif lama dan pindahkan ke luar folder publik';

    public function handle(): int
    {
        $lama = Storage::disk(BerkasRahasia::DISK_LAMA);
        $baru = Storage::disk(BerkasRahasia::DISK);
        $simpan = (bool) $this->option('simpan');

        // Berkas buatan root tidak bisa dibaca/dihapus oleh situs (www).
        if ($simpan && function_exists('posix_geteuid') && posix_geteuid() === 0 && @fileowner(storage_path('app')) !== 0) {
            $pemilik = posix_getpwuid(fileowner(storage_path('app')))['name'] ?? 'www';
            $this->error("Jangan dijalankan sebagai root. Pakai: sudo -u {$pemilik} php artisan berkas:enkripsi --simpan");
            return self::FAILURE;
        }

        $baris = [];
        $gagal = 0;
        foreach (array_keys(BerkasRahasia::FOLDER) as $folder) {
            $berkas = $lama->allFiles($folder);
            $selesai = 0;
            foreach ($simpan ? $berkas : [] as $path) {
                try {
                    if ($baru->exists($path)) {
                        // Sisa proses yang terputus: berkas publik hanya dihapus bila isinya sama persis.
                        if (BerkasRahasia::sidik($baru->path($path)) !== hash_file('sha256', $lama->path($path))) {
                            throw new \RuntimeException('sudah ada versi lain di penyimpanan privat, tidak diubah');
                        }
                        $lama->delete($path);
                    } else {
                        BerkasRahasia::simpanDari($lama->path($path), $path);
                    }
                    if ($lama->exists($path)) {
                        throw new \RuntimeException('salinan terenkripsi sudah dibuat, tetapi berkas publik tidak bisa dihapus');
                    }
                    $selesai++;
                } catch (\Throwable $e) {
                    $gagal++;
                    $this->error("{$path}: {$e->getMessage()}");
                }
            }
            $baris[] = [$folder, count($berkas), $selesai];
        }

        $this->table(['Folder', 'Masih di folder publik', 'Dienkripsi'], $baris);
        $this->info($simpan ? "Selesai. Gagal: {$gagal}." : 'Pratinjau saja, belum ada yang diubah. Jalankan lagi dengan --simpan.');

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
