<?php

namespace App\Console\Commands;

use App\Support\SkhppFoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Pindahkan pas foto SKHPP lama dari disk public (bisa dibuka lewat web) ke penyimpanan privat. */
class PindahFotoSkhpp extends Command
{
    protected $signature = 'skhpp:pindah-foto {--simpan : Pindahkan sungguhan; tanpa opsi ini hanya pratinjau}';

    protected $description = 'Pindahkan pas foto SKHPP lama ke luar web root (storage/app/private)';

    public function handle(): int
    {
        $lama = Storage::disk(SkhppFoto::DISK_LAMA);
        $baru = Storage::disk(SkhppFoto::DISK);
        $berkas = $lama->allFiles(SkhppFoto::FOLDER);

        if (!$this->option('simpan')) {
            $this->info(count($berkas) . ' foto masih di folder publik. Jalankan lagi dengan --simpan untuk memindahkan.');
            return self::SUCCESS;
        }

        $pindah = $gagal = 0;
        foreach ($berkas as $path) {
            try {
                if (!$baru->exists($path)) {
                    $aliran = $lama->readStream($path);
                    $baru->writeStream($path, $aliran);
                    if (is_resource($aliran)) {
                        fclose($aliran);
                    }
                }
                // Berkas publik baru dihapus setelah salinannya terbukti sama persis.
                if (!$baru->exists($path) || hash_file('sha256', $lama->path($path)) !== hash_file('sha256', $baru->path($path))) {
                    throw new \RuntimeException('salinan tidak sama dengan aslinya');
                }
                if (!$lama->delete($path)) {
                    throw new \RuntimeException('salinan sudah dibuat, tetapi berkas publik tidak bisa dihapus');
                }
                $pindah++;
            } catch (\Throwable $e) {
                $gagal++;
                $this->error("{$path}: {$e->getMessage()}");
            }
        }

        $this->info("Dipindahkan: {$pindah}. Gagal: {$gagal}.");
        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
