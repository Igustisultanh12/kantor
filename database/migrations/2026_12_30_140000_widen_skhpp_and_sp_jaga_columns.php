<?php

use App\Casts\Rahasia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Kolom SKHPP dan SP Jaga yang akan berisi teks terenkripsi diubah menjadi teks. Isinya tidak diubah di sini. */
return new class extends Migration
{
    private const KOLOM = [
        'skhpps' => [
            'nomor_skhpp', 'nomor_manual', 'surat_pengantar', 'nama', 'pangkat_korps_nrp', 'jabatan_pekerjaan', 'tempat_lahir',
            'jenis_kelamin', 'agama', 'alamat', 'satuan', 'peruntukan', 'kegiatan', 'label_foto_1', 'label_foto_2',
            'operator_name', 'operator_nrp_pangkat', 'catatan_revisi', 'tinjauan_catatan',
        ],
        'skhpp_members' => ['nama', 'pangkat_nrp_nik', 'jabatan', 'usaha', 'lokasi_usaha'],
        'skhpp_photo_requests' => ['nama', 'pengantar_dari', 'pengantar_nomor', 'kegiatan'],
        'sp_jagas' => [
            'nomor_sprin', 'revisi_alasan', 'perwira_tertua_nama', 'perwira_tertua_pangkat_nrp', 'perwira_tertua_jabatan',
            'tukar_libur', 'penandatangan_nama', 'penandatangan_pangkat_nrp', 'penandatangan_jabatan',
        ],
        'sp_jaga_perwiras' => ['nama', 'pangkat_korps', 'nrp', 'tgl_1', 'tgl_2', 'tgl_3', 'tgl_4', 'tgl_5', 'tgl_6', 'tgl_7', 'tgl_list'],
        'sp_jaga_anggotas' => ['tanggal_list_text', 'tanggal_array', 'anggota_items'],
    ];

    /** Dulu json; isinya bisa panjang. */
    private const PANJANG = ['tukar_libur', 'tgl_list', 'tanggal_array', 'anggota_items'];

    public function up(): void
    {
        foreach (self::KOLOM as $tabel => $kolom) {
            if (!Schema::hasTable($tabel)) {
                continue;
            }
            $kolom = array_filter($kolom, fn ($k) => Schema::hasColumn($tabel, $k));
            foreach (Schema::getIndexes($tabel) as $i) {
                if (!$i['primary'] && array_intersect($i['columns'], $kolom)) {
                    Schema::table($tabel, fn (Blueprint $t) => $i['unique'] ? $t->dropUnique($i['name']) : $t->dropIndex($i['name']));
                }
            }
            Schema::table($tabel, function (Blueprint $t) use ($kolom) {
                foreach ($kolom as $k) {
                    $t->{in_array($k, self::PANJANG, true) ? 'longText' : 'text'}($k)->nullable()->change();
                }
            });
        }
    }

    /** Kode versi lama berjalan normal dengan kolom teks, jadi tipenya dibiarkan; yang wajib hanya isinya sudah dibuka. */
    public function down(): void
    {
        foreach (self::KOLOM as $tabel => $kolom) {
            foreach ($kolom as $k) {
                if (Schema::hasTable($tabel) && Schema::hasColumn($tabel, $k)
                    && Rahasia::terkunci(DB::table($tabel)->where($k, 'like', 'eyJpdiI6%')->value($k))) {
                    throw new RuntimeException('Data masih terenkripsi. Jalankan dulu: php artisan data:enkripsi --balik --simpan');
                }
            }
        }
    }
};
