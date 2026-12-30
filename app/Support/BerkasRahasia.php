<?php

namespace App\Support;

use App\Models\KoperasiLoan;
use App\Models\SignatureRequest;
use App\Models\User;
use App\Services\FileSecurityService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Berkas sensitif (TTD & stempel Komandan, dokumen TTE, pelanggaran, PESS, koperasi, kuitansi kas):
 * disimpan terenkripsi di storage/app/private dan hanya dibuka lewat aplikasi sesuai hak akses.
 *
 * Berkas lama di disk public tetap terbaca sampai dikonversi dengan perintah berkas:enkripsi.
 */
class BerkasRahasia
{
    public const DISK = 'local';
    public const DISK_LAMA = 'public';

    /** Folder yang dilindungi => izin MobileAccess (null = aturan khusus di bolehBuka). */
    public const FOLDER = [
        'signatures' => null,
        'signature_reqs' => null,
        'koperasi_documents' => null,
        'settings' => 'stamp.apply', // hanya berisi gambar stempel
        'stamped' => 'stamp.apply',
        'temp_stamps' => 'stamp.apply',
        'pelanggaran' => 'violations.view',
        'submissions' => 'pess.admin',
        'generated_rh' => 'pess.admin',
        'receipts' => 'cash.view',
        'receipts_technical_unit' => 'technical_cash.view',
        'ibu_beti_receipts' => 'ibu_beti.view',
    ];

    /** Tipe yang aman ditampilkan di browser; selain ini selalu diunduh. */
    private const TAMPIL = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    public static function simpan(UploadedFile $file, string $folder, ?string $nama = null): string
    {
        $path = $folder . '/' . ($nama ?? $file->hashName());
        self::simpanDari($file->getRealPath(), $path);

        return $path;
    }

    /** Enkripsi berkas di $sumber ke $path. Berkas lama baru tergantikan setelah hasilnya terbukti utuh. */
    public static function simpanDari(string $sumber, string $path): void
    {
        $tujuan = Storage::disk(self::DISK)->path($path);
        // Nama sendiri, bukan nama asli + akhiran: nama asli bisa sudah mentok batas 255 huruf.
        $sementara = dirname($tujuan) . '/' . Str::random(24) . '.tmp';
        try {
            if (!FileSecurityService::encryptAndStoreFile($sumber, $sementara)
                || self::sidik($sementara) !== hash_file('sha256', $sumber)
                || !rename($sementara, $tujuan)) {
                throw new \RuntimeException('Berkas gagal disimpan di server.');
            }
        } finally {
            if (is_file($sementara)) {
                @unlink($sementara);
            }
        }
        // Nama yang sama di folder publik (mis. TTD Komandan lama) tidak boleh tertinggal.
        Storage::disk(self::DISK_LAMA)->delete($path);
    }

    /** SHA-256 isi asli berkas (terenkripsi maupun tidak). */
    public static function sidik(string $lokasi): string
    {
        $h = hash_init('sha256');
        FileSecurityService::streamDecryptedChunks($lokasi, function (string $potong) use ($h) {
            hash_update($h, $potong);
        });

        return hash_final($h);
    }

    public static function dilindungi(?string $path): bool
    {
        return is_string($path) && $path !== '' && !str_contains($path, '..') && !preg_match('/[\\\\\x00-\x1f]/', $path)
            && str_contains($path, '/') && array_key_exists(Str::before($path, '/'), self::FOLDER);
    }

    /** Lokasi berkas di server (isinya bisa terenkripsi), atau null bila tidak ada. */
    public static function lokasi(?string $path): ?string
    {
        foreach (self::dilindungi($path) ? [self::DISK, self::DISK_LAMA] : [] as $disk) {
            $lokasi = Storage::disk($disk)->path($path);
            if (is_file($lokasi)) {
                return $lokasi;
            }
        }
        return null;
    }

    public static function ada(?string $path): bool
    {
        return self::lokasi($path) !== null;
    }

    /** Isi asli berkas, atau null bila tidak ada. */
    public static function isi(?string $path): ?string
    {
        $lokasi = self::lokasi($path);

        return $lokasi === null ? null : FileSecurityService::getDecryptedContents($lokasi, PHP_INT_MAX);
    }

    /** Jalankan $kerja(lokasi berkas polos) untuk alat yang butuh berkas fisik; salinan polosnya langsung dihapus. */
    public static function polos(string $path, callable $kerja): mixed
    {
        $lokasi = self::lokasi($path) ?? throw new \RuntimeException('Berkas tidak ditemukan di server.');
        $polos = FileSecurityService::createDecryptedTempFile($lokasi) ?? throw new \RuntimeException('Berkas tidak bisa dibuka.');
        try {
            return $kerja($polos);
        } finally {
            if ($polos !== $lokasi) {
                @unlink($polos);
            }
        }
    }

    /** Lokasi berkas sementara di luar folder publik; pemanggil wajib menghapusnya. */
    public static function sementara(string $ekstensi): string
    {
        $dir = storage_path('app/temp_dec');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . '/kerja_' . Str::random(24) . '.' . $ekstensi;
    }

    /** @param array<string|null>|string|null $paths */
    public static function hapus(array|string|null $paths): void
    {
        foreach (array_filter((array) $paths, self::dilindungi(...)) as $path) {
            Storage::disk(self::DISK)->delete($path);
            Storage::disk(self::DISK_LAMA)->delete($path);
        }
    }

    public static function bolehBuka(?User $user, string $path): bool
    {
        if (!$user || !self::dilindungi($path)) {
            return false;
        }
        $folder = Str::before($path, '/');
        if ($izin = self::FOLDER[$folder]) {
            return MobileAccess::can($user, $izin);
        }
        if ($folder === 'koperasi_documents') {
            return $user->isPengurusKoperasi() || KoperasiLoan::where('document_path', $path)->where('user_id', $user->id)->exists();
        }
        // TTD Komandan & dokumen TTE: pejabat pengesah, atau pengaju dokumen itu sendiri.
        return MobileAccess::can($user, 'signature.approve')
            || SignatureRequest::where('file_path', $path)->where('user_id', $user->id)->exists();
    }

    // Path berkas ditaruh di query, bukan di alamat: nginx melayani alamat berakhiran .png/.jpg sebagai berkas statis.

    /** Tautan untuk halaman web (wajib login, hak akses dicek saat dibuka). */
    public static function url(string $path): string
    {
        return route('berkas.rahasia', ['p' => $path]);
    }

    /**
     * Tautan bertanda tangan yang kedaluwarsa, untuk aplikasi Android: pemuat gambarnya tidak mengirim token login.
     * Hanya diberikan lewat API yang sudah mengecek hak akses. Dibulatkan per jam supaya gambar tetap bisa di-cache.
     */
    public static function urlTertanda(string $path): string
    {
        return url(URL::temporarySignedRoute('berkas.tertanda', now()->startOfHour()->addHours(3), ['p' => $path], absolute: false));
    }

    public static function respons(string $path, bool $unduh = false)
    {
        $lokasi = self::lokasi($path);
        abort_if($lokasi === null, 404, 'Berkas tidak ditemukan.');
        $nama = basename($path);
        $tampil = !$unduh && in_array(strtolower(pathinfo($nama, PATHINFO_EXTENSION)), self::TAMPIL, true);

        return $tampil
            ? FileSecurityService::streamDecryptedInline($lokasi, $nama)
            : FileSecurityService::streamDecryptedDownload($lokasi, $nama);
    }
}
