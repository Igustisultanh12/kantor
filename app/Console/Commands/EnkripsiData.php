<?php

namespace App\Console\Commands;

use App\Casts\Rahasia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Enkripsi data pribadi & rahasia lama yang masih tersimpan sebagai teks biasa di database. */
class EnkripsiData extends Command
{
    public const KOLOM = [
        'users' => ['name', 'pangkat', 'nrp', 'email', 'google_email', 'phone', 'birth_date', 'activation_token', 'reset_token'],
        'personnels' => ['phone', 'birth_date'],
        'skhpps' => ['nik', 'tanggal_lahir', 'nomor_skhpp', 'nomor_manual', 'surat_pengantar', 'nama', 'pangkat_korps_nrp', 'jabatan_pekerjaan', 'tempat_lahir', 'jenis_kelamin', 'agama', 'alamat', 'satuan', 'peruntukan', 'kegiatan', 'label_foto_1', 'label_foto_2', 'operator_name', 'operator_nrp_pangkat', 'catatan_revisi', 'tinjauan_catatan'],
        'skhpp_members' => ['nama', 'pangkat_nrp_nik', 'jabatan', 'usaha', 'lokasi_usaha'],
        'skhpp_photo_requests' => ['nama', 'pengantar_dari', 'pengantar_nomor', 'kegiatan'],
        'sp_jagas' => ['nomor_sprin', 'revisi_alasan', 'perwira_tertua_nama', 'perwira_tertua_pangkat_nrp', 'perwira_tertua_jabatan', 'penandatangan_nama', 'penandatangan_pangkat_nrp', 'penandatangan_jabatan', 'tukar_libur'],
        'sp_jaga_perwiras' => ['nama', 'pangkat_korps', 'nrp', 'tgl_1', 'tgl_2', 'tgl_3', 'tgl_4', 'tgl_5', 'tgl_6', 'tgl_7', 'tgl_list'],
        'sp_jaga_anggotas' => ['tanggal_list_text', 'tanggal_array', 'anggota_items'],
        'sc_submissions' => ['identifier_number', 'tanggal_lahir', 'phone', 'nama', 'pangkat_korps', 'jabatan', 'kesatuan', 'keperluan', 'catatan_petugas', 'taken_by'],
        'letter_logs' => ['subject', 'recipient'],
        'letters' => ['subject', 'issuer'],
        'signature_requests' => ['subject', 'document_title', 'person_name', 'pangkat_nrp', 'jabatan', 'peruntukan', 'note'],
        'app_notifications' => ['message'],
        'applicants' => ['nomor_identitas', 'no_wa'],
        'submissions' => ['answers_json'],
        'soldier_violations' => ['case_description', 'case_development', 'lampiran_berkas'],
        'backup_shares' => ['pin'],
        'backup_share_guests' => ['whatsapp'],
        'backup_share_access_logs' => ['whatsapp'],
    ];

    protected $signature = 'data:enkripsi
        {--simpan : Kerjakan sungguhan; tanpa opsi ini hanya pratinjau}
        {--balik : Kembalikan ke teks biasa (hanya untuk membatalkan pemasangan)}';

    protected $description = 'Enkripsi data pribadi lama di database (NIK, nomor HP, tanggal lahir, uraian pelanggaran, PIN, token)';

    public function handle(): int
    {
        $simpan = (bool) $this->option('simpan');
        $balik = (bool) $this->option('balik');
        $baris = [];
        $gagal = 0;

        foreach (self::KOLOM as $tabel => $semuaKolom) {
            foreach ($semuaKolom as $kolom) {
                if (!Schema::hasTable($tabel) || !Schema::hasColumn($tabel, $kolom)) {
                    continue;
                }
                if ($simpan && !$balik && !in_array(Schema::getColumnType($tabel, $kolom), ['varchar', 'text', 'mediumtext', 'longtext'], true)) {
                    $this->error("{$tabel}.{$kolom} belum siap. Jalankan dulu: php artisan migrate");
                    return self::FAILURE;
                }
                $perlu = $selesai = 0;
                DB::table($tabel)->select(['id', $kolom])->whereNotNull($kolom)->where($kolom, '!=', '')
                    ->chunkById(500, function ($potong) use ($tabel, $kolom, $simpan, $balik, &$perlu, &$selesai, &$gagal) {
                        foreach ($potong as $b) {
                            $lama = (string) $b->{$kolom};
                            if (Rahasia::terkunci($lama) !== $balik) {
                                continue;
                            }
                            $perlu++;
                            if (!$simpan) {
                                continue;
                            }
                            try {
                                $baru = $balik ? Rahasia::buka($lama) : Rahasia::kunci($lama);
                                if (!$balik && Rahasia::buka($baru) !== $lama) {
                                    throw new \RuntimeException('hasil enkripsi tidak bisa dibuka kembali');
                                }
                                // Syarat nilai lama: perubahan pengguna di sela proses tidak tertimpa.
                                $selesai += DB::table($tabel)->where('id', $b->id)->where($kolom, $lama)->update([$kolom => $baru]);
                            } catch (\Throwable $e) {
                                $gagal++;
                                // Pesan error database bisa memuat isi datanya, jadi hanya jenisnya yang ditampilkan.
                                $this->error("{$tabel}.{$kolom} id {$b->id}: " . class_basename($e));
                            }
                        }
                    });
                $baris[] = [$tabel, $kolom, $perlu, $selesai];
            }
        }

        $this->table(['Tabel', 'Kolom', $balik ? 'Masih terenkripsi' : 'Masih teks biasa', 'Diubah'], $baris);
        $this->info($simpan ? "Selesai. Gagal: {$gagal}." : 'Pratinjau saja, belum ada yang diubah. Jalankan lagi dengan --simpan.');

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
