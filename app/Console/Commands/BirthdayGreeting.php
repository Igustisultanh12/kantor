<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\Personnel;
use App\Models\UcapanConfig; // Menggunakan model baru agar tidak bentrok
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BirthdayGreeting extends Command
{
    /**
     * Nama komando yang akan dipanggil di terminal
     * Jalankan via CRON atau manual: php artisan sinden:birthday-greeting
     */
    protected $signature = 'sinden:birthday-greeting';

    /**
     * Deskripsi tugas komando
     */
    protected $description = 'Memeriksa personel yang ulang tahun dan mengirimkan ucapan via WhatsApp berdasarkan template';

    public function handle()
    {
        // Mendapatkan tanggal hari ini (Bulan-Tanggal)
        $today = now()->format('m-d');
        $this->info(" Radar HUT Aktif: Memindai pangkalan untuk tanggal $today...");

        // 1. SCAN TARGET: PERSONEL PUNYA AKUN (USERS)
        // Mengambil data dari tabel users (pangkat, name, phone, birth_date)
        // Tanggal lahir tersimpan terenkripsi, jadi disaring di sini, bukan lewat SQL.
        $ulangTahun = fn ($p) => $p->birth_date && substr($p->birth_date, 5) === $today;
        $users = User::whereNotNull('birth_date')->get()->filter($ulangTahun);

        foreach ($users as $user) {
            // Mengirim parameter pangkat (kolom 'pangkat' di tabel users) ke fungsi kirimPesan
            $this->kirimPesan($user->phone, $user->name, $user->pangkat, "Personel Terdaftar");
        }

        // 2. SCAN TARGET: PERSONEL NON-AKUN (PERSONNELS)
        // Mengambil data dari tabel personnels (pangkat, name, phone, birth_date)
        $personnels = Personnel::whereNotNull('birth_date')->get()->filter($ulangTahun);

        foreach ($personnels as $p) {
            // Mengirim parameter pangkat (kolom 'pangkat' di tabel personnels) ke fungsi kirimPesan
            $this->kirimPesan($p->phone, $p->name, $p->pangkat, "Personel Tidak Terdaftar");
        }

        $this->info(" Selesai. Seluruh ucapan telah dipancarkan.");
    }

    /**
     * Protokol Pengiriman via WA Gateway (Port 3000)
     */
    private function kirimPesan($phone, $name, $pangkat, $type)
    {
        // Validasi Nomor Telepon
        if (!$phone) {
            $this->error(" Gagal mengirim ke $name ($type): Nomor telepon tidak ditemukan.");
            return;
        }

        // --- AMBIL TEMPLATE DARI DATABASE (UCAPAN CONFIG) ---
        // Mencari berdasarkan slug 'birthday_message' yang dikelola di Admin Panel
        $config = UcapanConfig::where('slug', 'birthday_message')->first();
        
        // Pesan Cadangan jika di database belum di-set narasi-nya
        $fallback = "KOMANDO DAERAH TNI ANGKATAN LAUT V\nDETASEMEN INTELIJEN\n\nSelamat Ulang Tahun, *{name}*!\n\nSemoga panjang umur, sehat selalu, dan senantiasa dalam lindungan Tuhan YME.\n\n*JALESVEVA JAYAMAHE!*";
        
        $template = $config ? $config->narasi : $fallback;

        // --- PROSES PENGGABUNGAN PANGKAT DAN NAMA ---
        // Jika pangkat ada, tambahkan spasi setelah pangkat. Jika tidak ada (kosong), hanya nama.
        $identitasLengkap = ($pangkat ? $pangkat . ' ' : '') . $name;

        // Injeksi: Ganti variabel {name} menjadi (Pangkat) (Nama) secara dinamis
        $message = str_replace('{name}', $identitasLengkap, $template);

        // Lewat WhatsappService agar tercatat di Log WhatsApp. essential: tetap dikirim walau notifikasi
        // WA dimatikan, sama seperti sebelumnya (dulu memanggil gateway langsung).
        $hasil = \App\Services\WhatsappService::kirim($phone, $message, null, true);

        if ($hasil === \App\Services\WhatsappService::GAGAL) {
            Log::error("Gagal mengirim WA ucapan ke $identitasLengkap");
            $this->error(" Gagal mengirim ke: $identitasLengkap [$type]. Pastikan PM2 wa-gateway sedang aktif!");
        } else {
            $this->info(" Berhasil mengirim ke: $identitasLengkap [$type]");
        }
    }
}