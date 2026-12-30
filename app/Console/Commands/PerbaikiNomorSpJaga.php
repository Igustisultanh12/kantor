<?php

namespace App\Console\Commands;

use App\Models\SpJaga;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Samakan romawi & tahun nomor Sprin SP Jaga dengan tanggal surat dikeluarkan
 * (dulu diambil dari bulan periode jaga: SP Desember dikeluarkan 30 Nov tercetak "/XII/" padahal seharusnya "/XI/").
 * Default hanya pratinjau; perubahan disimpan dengan --simpan. Revisi ikut nomor SP aslinya.
 *
 *   php artisan sp-jaga:perbaiki-nomor
 *   php artisan sp-jaga:perbaiki-nomor --id=16 --simpan
 */
class PerbaikiNomorSpJaga extends Command
{
    protected $signature = 'sp-jaga:perbaiki-nomor
        {--id=* : Hanya SP asli dengan id ini (boleh lebih dari satu)}
        {--simpan : Simpan perubahan (tanpa ini hanya pratinjau)}';

    protected $description = 'Samakan romawi & tahun nomor Sprin SP Jaga dengan tanggal surat dikeluarkan.';

    public function handle(): int
    {
        $query = SpJaga::whereNull('revisi_dari_id')->orderBy('id');
        if ($ids = $this->option('id')) {
            $query->whereIn('id', $ids);
        }

        $ubah = [];
        foreach ($query->get() as $sp) {
            $tanggal = $sp->getAttributes()['tanggal_surat'] ?? null;
            if (!$tanggal) {
                continue;
            }
            $urut = trim((string) ($sp->nomor_urut ?: (preg_match('#Sprin/\s*([^/]+?)\s*/#', (string) $sp->nomor_sprin, $m) ? $m[1] : '')));
            if ($urut === '') {
                continue;
            }
            [$nomor, $romawi] = SpJaga::nomorSprin($urut, $tanggal);
            if ($nomor !== $sp->nomor_sprin) {
                $ubah[] = [$sp, $nomor, $romawi];
            }
        }

        if (!$ubah) {
            $this->info('Semua nomor Sprin sudah sesuai tanggal surat. Tidak ada yang diubah.');
            return self::SUCCESS;
        }

        $this->table(['id', 'Periode', 'Tanggal surat', 'Nomor sekarang', 'Nomor seharusnya', 'Revisi'], array_map(fn ($u) => [
            $u[0]->id,
            $u[0]->bulan . '/' . $u[0]->tahun,
            $u[0]->getAttributes()['tanggal_surat'],
            $u[0]->nomor_sprin,
            $u[1],
            SpJaga::where('revisi_dari_id', $u[0]->id)->count(),
        ], $ubah));

        if (!$this->option('simpan')) {
            $this->comment('Pratinjau saja. Jalankan ulang dengan --simpan (bisa dibatasi --id=...) untuk menyimpan.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($ubah) {
            foreach ($ubah as [$sp, $nomor, $romawi]) {
                // Tanpa menyentuh updated_at agar tidak terbaca sebagai perubahan isi setelah TTE.
                SpJaga::where('id', $sp->id)->orWhere('revisi_dari_id', $sp->id)
                    ->toBase()->update(['nomor_sprin' => \App\Casts\Rahasia::kunci($nomor), 'bulan_romawi' => $romawi]);
            }
        });

        $this->info(count($ubah) . ' SP Jaga (beserta revisinya) diperbarui.');
        return self::SUCCESS;
    }
}
