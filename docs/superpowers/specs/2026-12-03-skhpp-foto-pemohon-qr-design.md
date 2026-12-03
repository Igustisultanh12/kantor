# Desain: Foto SKHPP diunggah pemohon lewat QR sekali pakai

Tanggal: 2026-12-03 · Status: menunggu persetujuan

## Maksud

Saat membuat SKHPP, petugas wajib mengunggah pas foto pemohon (`foto_1`, dan `foto_2` untuk pernikahan).
Fotonya ada di HP pemohon, jadi petugas harus memintanya dulu. Fitur ini membuat pemohon bisa
mengunggah fotonya sendiri lewat QR/link, sementara petugas cukup memulai dengan data singkat lalu
melengkapi sisanya.

## Alur (disepakati)

1. Petugas klik **"SKHPP Baru (foto dari pemohon)"**, mengisi 5 isian: **nama pemohon, surat dari,
   nomor surat, tanggal surat, peruntukan (kegiatan)**, plus pilihan **pernikahan atau bukan**
   (pernikahan = 2 foto: calon suami & calon istri).
2. Sistem membuat **QR + link sekali pakai** untuk ditunjukkan/dikirim ke pemohon.
3. Pemohon membuka link di HP: hanya melihat nama dan kotak unggah foto. Setelah foto terkirim,
   link hangus.
4. Petugas klik **"Lanjutkan ke SKHPP"**: form SKHPP biasa terbuka dengan 5 isian dan foto sudah
   terisi; petugas melengkapi data lain (identitas, TTL, agama, alamat, dst.) lalu menyimpan seperti biasa.
5. Kapan saja petugas bisa **melewati QR**: unggah foto sendiri di permintaan itu, atau langsung
   "Lanjutkan ke SKHPP" dan unggah foto di form seperti sekarang.

## Tujuan / bukan tujuan / anti-tujuan

- Tujuan: pemohon mengunggah foto sendiri; petugas tidak perlu memindahkan foto dari WA ke komputer.
- Bukan tujuan: pemohon mengisi data diri; kirim link otomatis lewat WA Gateway; dukungan di aplikasi
  Android; pembersihan otomatis terjadwal.
- Anti-tujuan (gagal walau "jalan"):
  - pemohon bisa melihat atau mengubah data selain fotonya;
  - link bisa dipakai lebih dari sekali, atau dipakai orang lain setelah hangus;
  - alur SKHPP yang ada (penomoran, Agenda Surat, antrean TTE, PDF/DOCX) berubah perilakunya;
  - Komandan menerima SKHPP tanpa foto.

## Pendekatan

- **A. Tabel permintaan foto terpisah (DIPILIH).** Data singkat + token + foto disimpan di tabel baru;
  SKHPP baru dibuat lewat form biasa saat petugas "Lanjutkan". Alur SKHPP tidak disentuh selain
  menerima foto dari permintaan. Kekurangan: ada daftar permintaan tersendiri.
- B. SKHPP berstatus draf. Satu daftar, tetapi PDF/DOCX, pratinjau, daftar, Android, sinkronisasi SC
  semuanya menganggap data SKHPP lengkap — risiko regresi besar. Ditolak.

## Rancangan

### Data — tabel `skhpp_photo_requests`
| kolom | isi |
|---|---|
| `nama`, `pengantar_dari`, `pengantar_nomor`, `pengantar_tanggal` (date), `kegiatan` | 5 isian petugas |
| `is_pernikahan` (bool) | menentukan 1 atau 2 foto |
| `token_hash` (sha256, unik), `token` (terenkripsi), `expires_at` | link aktif |
| `foto_1`, `foto_2`, `uploaded_at`, `uploaded_via` (`pemohon`/`petugas`) | hasil unggah |
| `status` | `menunggu_foto` → `foto_diterima` → `selesai`; atau `batal` |
| `skhpp_id` (nullable), `created_by` | tautan ke SKHPP yang dibuat; pembuat |

### Link sekali pakai (keputusan saya, sudah dijelaskan ke user)
- Token acak 40 karakter; dicari lewat hash-nya, dan disimpan terenkripsi supaya "Tampilkan QR" bisa
  memunculkan link yang sama lagi. URL pendek: `/foto-skhpp/{token}` (cocok untuk QR).
- **Terpakai saat foto berhasil tersimpan**, bukan saat dipindai. Simpan dalam transaksi dengan
  kunci baris (`lockForUpdate`), jadi dua kiriman bersamaan tidak bisa sama-sama lolos.
- Berlaku **3×24 jam**. Setelah terpakai/kedaluwarsa/dibatalkan: halaman hanya menampilkan pesan
  ("Foto sudah diterima" / "Link tidak berlaku, minta link baru ke petugas"), tanpa data apa pun.
- Petugas bisa **"Buat link baru"**: token lama langsung tidak berlaku. Jika foto sudah diterima,
  link baru mengganti foto (foto lama dihapus saat foto baru tersimpan).
- Rute publik diberi `throttle`; token salah → 404 biasa.

### Halaman pemohon (publik, tanpa login, ramah HP)
- Menampilkan logo instansi, nama pemohon, dan 1 atau 2 kotak foto (label "Foto Calon Suami/Istri"
  untuk pernikahan), dengan pratinjau sebelum kirim, lalu tombol **Kirim Foto**.
- Foto diperkecil & dijadikan JPEG di browser sebelum dikirim (hemat kuota; foto HEIC dari iPhone
  ikut terkonversi). Server tetap memvalidasi `image|mimes:jpeg,jpg,png|max:10240`, sama dengan form SKHPP.
- Tidak menampilkan surat dari, nomor, peruntukan, atau data lain.

### Sisi petugas
- Di halaman **SKHPP** (Index): tombol **"SKHPP Baru (foto dari pemohon)"** dan panel
  **"Menunggu Foto Pemohon"** (permintaan berstatus `menunggu_foto`/`foto_diterima`, milik semua petugas SKHPP).
- Membuat permintaan → jendela berisi **QR** (pakai `qrcode.vue` yang sudah ada), link, tombol
  **Salin link**.
- **Realtime tanpa refresh** memakai sistem realtime yang sudah ada (Reverb, `App\Events\DataChanged`,
  `resources/js/Utils/realtime.js`): model permintaan foto didaftarkan sebagai modul `skhpp` di
  `App\Support\Realtime::MODULES`, jadi saat foto pemohon tersimpan server otomatis memancarkan
  `DataChanged(['skhpp'])`; halaman SKHPP sudah mendengarkan modul `skhpp` dan memuat ulang datanya
  sendiri, sehingga panel langsung menampilkan foto.
- Catatan: `realtime.js` menunda muat ulang selama ada dialog terbuka. Jadi jendela QR mendengarkan
  event `sinden:realtime` sendiri dan mengambil status permintaannya, lalu berganti ke tampilan
  "Foto diterima" + pratinjau seketika, tanpa menunggu jendela ditutup.
- Cadangan bila sambungan realtime tidak aktif (mis. Reverb mati): jendela QR/panel mengecek status
  tiap ~10 detik selama masih ada permintaan yang menunggu foto.
- Aksi per permintaan: **Tampilkan QR**, **Buat link baru**, **Unggah foto sendiri**,
  **Lanjutkan ke SKHPP**, **Batalkan** (hapus foto yang sudah masuk).
- **Lanjutkan ke SKHPP** = `/skhpp/create?permintaan={id}`: form SKHPP biasa dengan nama, 3 isian
  surat pengantar, kegiatan, dan jenis pernikahan terisi; foto dari permintaan tampil sebagai pratinjau.
  Petugas tetap bisa mengganti foto di form.
- `store()` menerima `photo_request_id`: foto wajib terpenuhi bila **berkas diunggah di form ATAU
  permintaan punya foto**. Setelah SKHPP tersimpan, permintaan → `selesai` + `skhpp_id`. Satu
  permintaan hanya bisa menjadi satu SKHPP. Sisa `store()` (nomor, Agenda, TTE, notifikasi) tidak berubah.
- Draf otomatis di browser (`skhpp-draf:…`) memakai kunci per permintaan supaya draf "baru" lain tidak
  menimpa isian dari permintaan.

### Hak akses & sisa kasus (keputusan saya)
- Rute petugas masuk grup yang sama dengan rute SKHPP (`auth`), jadi siapa pun yang bisa membuat SKHPP
  bisa membuat permintaan foto.
- Permintaan yang kedaluwarsa tanpa foto tetap tampil di panel bertanda "Link kedaluwarsa" dengan
  tombol "Buat link baru".
- Link QR memakai alamat aplikasi (`APP_URL`, mis. `https://sisinden.my.id/foto-skhpp/…`), jadi bisa
  dibuka pemohon dari luar kantor.

## Diserahkan ke pembangun
Nama kelas/berkas, tata letak persis panel & jendela QR, ukuran kompres foto, interval polling,
dan bentuk pesan error — ikuti gaya halaman SKHPP yang ada. Uji: token sekali pakai (termasuk dua
kiriman bersamaan), kedaluwarsa, buat link baru membatalkan yang lama, `store()` dengan foto dari
permintaan, dan bahwa halaman publik tidak membocorkan data lain.
