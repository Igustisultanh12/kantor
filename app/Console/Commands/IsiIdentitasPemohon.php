<?php

namespace App\Console\Commands;

use App\Models\ScSubmission;
use App\Models\Skhpp;
use App\Support\IdentitasPemohon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Isi identitas_hash untuk data SKHPP & SC yang sudah ada. Aman dijalankan ulang (mis. setelah kunci diganti). */
class IsiIdentitasPemohon extends Command
{
    protected $signature = 'pemohon:isi-identitas {--simpan : Simpan sungguhan; tanpa opsi ini hanya pratinjau}';

    protected $description = 'Isi hash nomor identitas pemohon pada data SKHPP dan SC lama (untuk ADMINTEL)';

    public function handle(): int
    {
        $simpan = (bool) $this->option('simpan');
        foreach ([
            'SKHPP' => [Skhpp::query(), IdentitasPemohon::dariSkhpp(...)],
            'SC' => [ScSubmission::query()->with('skhpp:id,tanggal_lahir'), IdentitasPemohon::dariSc(...)],
        ] as $label => [$query, $hitung]) {
            $ubah = $kosong = $tanpaLahir = 0;
            $query->chunkById(200, function ($baris) use ($hitung, $simpan, &$ubah, &$kosong, &$tanpaLahir) {
                foreach ($baris as $b) {
                    $hash = $hitung($b);
                    $kosong += $hash === null ? 1 : 0;
                    $tanpaLahir += $b instanceof ScSubmission && !$b->tanggal_lahir && !$b->skhpp?->tanggal_lahir ? 1 : 0;
                    if ($hash === $b->identitas_hash) {
                        continue;
                    }
                    $ubah++;
                    if ($simpan) {
                        // Langsung ke tabel: updated_at tidak berubah, jadi tidak memicu sinkron/webhook massal.
                        DB::table($b->getTable())->where('id', $b->id)->update(['identitas_hash' => $hash]);
                    }
                }
            });
            $this->info("{$label}: {$ubah} " . ($simpan ? 'diisi' : 'perlu diisi') . ", {$kosong} tanpa nomor identitas yang jelas"
                . ($label === 'SC' ? ", {$tanpaLahir} belum punya tanggal lahir (lengkapi lewat Edit di menu SC)." : '.'));
        }
        if (!$simpan) {
            $this->line('Pratinjau saja. Jalankan lagi dengan --simpan.');
        }

        return self::SUCCESS;
    }
}
