# SISINDEN API Integrasi v1: Panduan untuk Aplikasi Lain

API ini dipakai aplikasi lain (mesin ke mesin) untuk:

1. **Menyinkronkan data** Surat & Agenda, SKHPP, dan Pengajuan SC (baca saja).
2. **Membaca dan menulis Penyimpanan (PC Backup):** lihat folder/berkas, unduh, unggah, buat folder, ganti nama/pindah, hapus.

Akses diberikan oleh Admin SISINDEN di **Pengaturan → Integrasi API**. Setiap aplikasi mendapat satu **kunci API** dan
hak (scope) tertentu.

- **Alamat dasar:** `https://sisinden.my.id/api/v1`
- **Format:** JSON (UTF-8). Waktu memakai ISO 8601 dengan zona waktu, mis. `2026-12-10T08:00:00+07:00`.
- **HTTPS wajib.**

---

## 1. Autentikasi

Kirim kunci di header setiap permintaan:

```http
Authorization: Bearer snd_ab12cd34_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX
```

(atau `X-Api-Key: snd_...`). Kunci di query string (`?api_key=`) **ditolak**. Simpan kunci seperti kata sandi. Kunci
hanya ditampilkan sekali kepada Admin; bila hilang, minta Admin membuat kunci baru (kunci lama langsung tidak berlaku).

Uji koneksi:

```bash
curl -H "Authorization: Bearer $SISINDEN_KEY" https://sisinden.my.id/api/v1/ping
```

```json
{
  "status": "success",
  "client": { "id": 3, "name": "Server Arsip", "scopes": ["letters.read", "storage.read"], "include_files": false, "include_secret": false, "expires_at": null },
  "storage_pcs": [{ "id": 7, "name": "PC Staf Ops", "owner": "Serka ...", "current_usage": 1048576, "max_quota": 214748364800, "updated_at": "..." }],
  "api_version": "1",
  "server_time": "2026-12-10T08:00:00+07:00"
}
```

### Hak (scope)

| Scope | Isi |
|---|---|
| `letters.read` | Surat & telegram (`/letters`), buku nomor surat keluar (`/letter-numbers`) |
| `skhpp.read` | SKHPP (`/skhpp`) |
| `sc.read` | Pengajuan SC (`/sc-submissions`) |
| `pemohon.access` | Layanan pemohon untuk ADMINTEL (bagian 6). Tidak membuka data massal |
| `storage.read` | Lihat & unduh Penyimpanan |
| `storage.write` | Unggah, buat folder, ganti nama, pindah |
| `storage.delete` | Hapus berkas/folder |

Pengaturan tambahan per aplikasi (diatur Admin): **berkas** (boleh unduh PDF surat / naskah & foto SKHPP; tanpa izin ini `tracking_code` dan `nomor_resi` pengajuan SC bernilai `null`),
**surat RAHASIA** (bila tidak diizinkan, surat/nomor yang klasifikasinya bukan "biasa" tidak terlihat sama sekali),
**batas IP**, **masa berlaku**, dan **penyimpanan PC** mana saja yang boleh diakses.

### Kesalahan

Semua kesalahan berbentuk:

```json
{ "status": "error", "code": "forbidden", "message": "Klien API ini tidak memiliki hak untuk tindakan ini.", "required_scope": "letters.read" }
```

| HTTP | `code` | Arti |
|---|---|---|
| 401 | `invalid_key` | Kunci salah / dicabut |
| 401 | `key_expired` | Kunci kedaluwarsa |
| 403 | `client_inactive` | Aplikasi dinonaktifkan Admin |
| 403 | `ip_not_allowed` | IP Anda tidak ada di daftar izin |
| 403 | `forbidden` | Scope kurang (lihat `required_scope`) |
| 403 | `files_disabled` | Unduh berkas tidak diizinkan |
| 403 | `awaiting_disposition` | Surat masuk belum didisposisi Komandan |
| 404 | `not_found` | Data tidak ada / tidak boleh dilihat |
| 422 | (beragam) | Parameter / berkas ditolak; `errors` berisi rincian validasi |
| 429 | `rate_limited` | Lebih dari 120 permintaan/menit (unggah potongan: 600/menit). Lihat header `Retry-After` |

---

## 2. Sinkron data (baca saja)

### Endpoint

| Endpoint | Isi |
|---|---|
| `GET /letters` | Surat masuk/keluar & telegram, beserta disposisi. Filter opsional `type=masuk\|keluar\|telegram` |
| `GET /letters/{id}` · `/letters/ids` · `/letters/{id}/file` | Satu surat · semua ID · PDF arsip |
| `GET /letter-numbers` · `/{id}` · `/ids` | Buku penomoran surat keluar |
| `GET /skhpp` · `/{id}` · `/ids` | SKHPP beserta pengikut. Filter opsional `status=` |
| `GET /skhpp/{id}/file` | Naskah SKHPP final (hanya status `approved`) |
| `GET /skhpp/{id}/photos/{1\|2}` | Pas foto |
| `GET /sc-submissions` · `/{id}` · `/ids` | Pengajuan SC beserta riwayat tahap |
| `GET /changes?since=` | Modul mana yang berubah sejak waktu tertentu |
| `GET /deleted?since=&resource=` | Data yang dihapus, termasuk surat/nomor yang berubah menjadi RAHASIA bila aplikasi Anda tidak berizin RAHASIA |

### Paginasi & incremental

Daftar diurutkan menurut waktu ubah lalu `id`. Parameter:

- `updated_since`: hanya data yang berubah sejak waktu ini (inklusif).
- `limit`: 1–500 (bawaan 100).
- `cursor`: nilai `next_cursor` dari halaman sebelumnya.

```json
{ "status": "success", "data": [ { "id": 12, "...": "..." } ], "next_cursor": "MjAyNi0xMi0xMCAwOD...", "server_time": "2026-12-10T08:05:00+07:00" }
```

`next_cursor: null` berarti halaman terakhir.

### Alur sinkron yang dianjurkan

```text
1. Tarikan pertama: GET /letters (tanpa updated_since) sampai next_cursor null.
   Simpan server_time dari respons PERTAMA sebagai T.
2. Tarikan berikutnya (mis. tiap 5 menit, atau saat menerima webhook):
   a. GET /letters?updated_since=<T dikurangi 5 menit>  -> upsert berdasarkan id, ikuti next_cursor.
   b. GET /deleted?resource=letters&since=<T dikurangi 5 menit> -> hapus id tersebut di sisi Anda.
   c. Simpan server_time respons pertama sebagai T baru.
3. Sesekali (mis. harian): GET /letters/ids dan hapus data lokal yang id-nya tidak ada lagi.
```

Pengurangan 5 menit mencegah data terlewat; data yang sama mungkin terkirim dua kali, jadi selalu lakukan **upsert**.
Perubahan data anak (disposisi, pengikut SKHPP, riwayat SC) ikut memperbarui `updated_at` induknya.

Contoh:

```bash
curl -G -H "Authorization: Bearer $SISINDEN_KEY" https://sisinden.my.id/api/v1/letters \
     --data-urlencode "updated_since=2026-12-10T07:55:00+07:00" --data-urlencode "limit=200"
```

`/deleted` memakai `cursor` berupa angka (`next_cursor`), `limit` 1–1000, dan `resource` salah satu dari
`letters`, `letter-numbers`, `skhpp`, `sc-submissions`, `storage-items`.

---

## 3. Penyimpanan (PC Backup)

Hanya PC yang dipilih Admin untuk aplikasi Anda. PC lain dijawab 404. Berkas disimpan terenkripsi di server; unduhan
selalu berupa isi asli.

| Endpoint | Scope | Isi |
|---|---|---|
| `GET /storage/pcs` | read | Daftar PC yang boleh |
| `GET /storage/pcs/{pc}/items?parent_id=` | read | Isi satu folder (tanpa `parent_id` = akar) |
| `GET /storage/pcs/{pc}/items?recursive=1&updated_since=` | read | Seluruh pohon (untuk sinkron), paginasi sama seperti data |
| `GET /storage/pcs/{pc}/ids` | read | Semua ID item |
| `GET /storage/items/{id}` | read | Metadata + `path` (folder induk) |
| `GET /storage/items/{id}/download` | read | Isi berkas. Mendukung `Range` dan `If-None-Match` |
| `POST /storage/pcs/{pc}/folders` | write | `{ "name": "LAPORAN", "parent_id": null }`. Nama sama dalam satu folder = folder lama dikembalikan |
| `POST /storage/pcs/{pc}/files` | write | Unggah langsung (multipart), maks 90 MB |
| `POST /storage/pcs/{pc}/uploads` | write | Unggah per potongan, berkas s.d. 20 GB |
| `DELETE /storage/uploads/{upload_id}` | write | Batalkan unggah per potongan |
| `PATCH /storage/items/{id}` | write | `{ "name": "baru.pdf" }` dan/atau `{ "parent_id": 15 }` (`null` = akar) |
| `DELETE /storage/items/{id}` | delete | Hapus berkas, atau folder beserta seluruh isinya |

Item:

```json
{ "id": 120, "pc_id": 7, "parent_id": 15, "name": "laporan.pdf", "is_folder": false, "size": 524288,
  "type": "pdf", "etag": "9f2c1a...", "created_at": "...", "updated_at": "..." }
```

`etag` berubah bila isi/lokasi berkas berubah. Nama folder selalu disimpan HURUF BESAR.

### Unggah langsung

```bash
curl -H "Authorization: Bearer $SISINDEN_KEY" \
     -F "file=@laporan.pdf" -F "parent_id=15" -F "sha256=$(sha256sum laporan.pdf | cut -d' ' -f1)" \
     https://sisinden.my.id/api/v1/storage/pcs/7/files
```

### Unggah per potongan (berkas besar)

1. Buat `upload_id` acak (huruf, angka, `-`, `_`; maks 100).
2. Potong berkas per 8–10 MB (maks 20 MB per potongan).
3. Kirim tiap potongan (multipart) secara berurutan atau paralel:
   `upload_id, chunk_index (mulai 0), total_chunks, file_name, file_size (byte total), parent_id?, sha256? (berkas utuh), chunk (berkas potongan)`.
4. Potongan selain terakhir dijawab `{"status":"chunk_saved"}`. Potongan terakhir dijawab **201** dengan item yang tersimpan.
5. Bila ada potongan yang belum sampai, potongan terakhir dijawab 422 `missing_chunk` (potongan lain tetap disimpan):
   kirim ulang potongan yang hilang lalu potongan terakhir lagi. Potongan yang tertinggal lebih dari 24 jam dibuang.
6. Total potongan tidak boleh melebihi `file_size`, dan semua unggahan yang belum selesai tidak boleh melebihi sisa kuota
   (422 `chunk_too_large`). Batalkan unggahan yang tidak dilanjutkan dengan `DELETE /storage/uploads/{upload_id}`.

Aturan unggah sama dengan web SISINDEN: ekstensi berbahaya (php, exe, bat, sh, js, dll, jar, ...) ditolak, isi berkas
diperiksa (magic bytes, ekstensi ganda, polyglot), dan kuota PC tidak boleh terlampaui. Bila `sha256` dikirim dan tidak
cocok, tidak ada yang tersimpan (422 `checksum_mismatch`).

### Unduh & melanjutkan unduhan

```bash
curl -H "Authorization: Bearer $SISINDEN_KEY" -o laporan.pdf https://sisinden.my.id/api/v1/storage/items/120/download
# lanjutkan dari byte 1048576:
curl -H "Authorization: Bearer $SISINDEN_KEY" -H "Range: bytes=1048576-" -o sisa.part https://sisinden.my.id/api/v1/storage/items/120/download
```

---

## 4. Webhook

Bila Admin mengisi URL webhook untuk aplikasi Anda, SISINDEN mengirim `POST` saat data yang boleh Anda lihat berubah:

```http
POST /sisinden-webhook HTTP/1.1
Content-Type: application/json
User-Agent: SISINDEN-Webhook/1.0
X-Sisinden-Event: data.changed
X-Sisinden-Delivery: 5821
X-Sisinden-Timestamp: 1796900000
X-Sisinden-Signature: sha256=3b1f...

{"event":"data.changed","delivery_id":5821,"modules":["letters","storage"],"occurred_at":"2026-12-10T08:00:03+07:00"}
```

- Modul: `letters`, `skhpp`, `sc`, `storage`. **Isi data tidak dikirim**: tarik sendiri dengan `updated_since`.
- Perubahan beruntun dalam 30 detik digabung menjadi satu kiriman.
- Jawab dengan HTTP 2xx dalam 5 detik. Selain itu dicoba ulang setelah 1, 5, 15, 60, dan 240 menit, lalu dianggap gagal.
- URL wajib HTTPS dan tidak boleh menuju jaringan lokal, kecuali host-nya didaftarkan di server SISINDEN (`API_WEBHOOK_LAN_HOSTS`).
- Tombol "Kirim uji" di halaman Admin mengirim `"event":"ping"`.

**Periksa tanda tangan** dengan rahasia webhook (`whsec_...`, diberikan Admin sekali), dan tolak timestamp yang terlalu lama (mis. > 5 menit):

```python
import hmac, hashlib, time

def sah(secret: str, timestamp: str, body: bytes, signature: str) -> bool:
    if abs(time.time() - int(timestamp)) > 300:
        return False
    expected = "sha256=" + hmac.new(secret.encode(), timestamp.encode() + b"." + body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, signature)
```

```php
$ok = hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature);
```

---

## 5. Catatan keamanan

- Simpan kunci API dan rahasia webhook di server Anda (variabel lingkungan / brankas rahasia), jangan di aplikasi
  HP/browser atau repositori kode.
- Minta Admin membatasi IP aplikasi Anda bila alamatnya tetap.
- Permintaan dengan kunci Anda tercatat (waktu, path, status, IP), termasuk yang ditolak, dan bisa dilihat Admin.

---

## 6. Layanan pemohon (ADMINTEL)

Hak `pemohon.access`, awalan `/pemohon`. Kunci API saja tidak membuka data apa pun: pemohon harus masuk dulu dengan nomor
identitas dan tanggal lahir yang cocok. Berikan **hanya** hak ini kepada ADMINTEL, dan batasi ke IP servernya.

| Endpoint | Isi |
|---|---|
| `POST /pemohon/masuk` | `{ "nomor": "22608/P", "tanggal_lahir": "1990-05-17" }` menghasilkan `data.token`. Header `X-Pemohon-Ip` = IP pemohon (untuk batas percobaan) |
| `POST /pemohon/qr` | `{ "token": "<token QR>" }` menghasilkan token yang hanya membuka satu permintaan foto |
| `POST /pemohon/keluar` | Cabut token |
| `GET /pemohon/ringkasan` | Nama dan status tiap layanan |
| `GET /pemohon/sc` · `GET /pemohon/sc/{id}/pratinjau` | Pengajuan SC · PDF ber-watermark |
| `GET /pemohon/foto` · `POST /pemohon/foto/{id}` | Permintaan foto beserta `izin` · unggah `foto_1`/`foto_2` dengan header `X-Pemohon-Izin` (24 jam). `oleh` = `pemohon`/`petugas` bila foto sudah ada; `id` kosong bila fotonya hanya ada di SKHPP |
| `GET /pemohon/skhpp` · `POST /pemohon/skhpp/{id}/tinjauan` | Data untuk diperiksa · `{ "versi", "hasil": "benar"\|"koreksi", "koreksi": [{ "kunci", "isi" }] }` |
| `GET /pemohon/chat` · `POST /pemohon/chat` | Live chat · `{ "isi", "nama", "no_wa" }`. Pemohon yang sudah masuk memakai `X-Pemohon-Akses`; tamu wajib mengisi `nama` dan menerima `data.token` untuk header `X-Pemohon-Chat` |

Token dikirim di header `X-Pemohon-Akses`, berlaku 15 menit sejak terakhir dipakai dan paling lama 2 jam.

| HTTP | `code` | Arti |
|---|---|---|
| 404 | `belum_terinput` | Nomor dan tanggal lahir tidak cocok dengan data mana pun |
| 429 | `terkunci` | Terlalu banyak salah (5 per 15 menit atau 10 per 24 jam per nomor; 20 per 15 menit per IP). `tunggu` = detik |
| 401 | `akses_berakhir` | Token habis atau dicabut |
| 403 | `akses_terbatas` | Token dari QR dipakai untuk SC atau data SKHPP |
| 410 | `chat_berakhir` | Token chat tamu tidak dikenal lagi |
| 410 | `link_tidak_berlaku` · `sudah_terkirim` · `izin_tidak_berlaku` · `pratinjau_berakhir` | Link, izin, atau pratinjau sudah berakhir |
| 409 | `data_berubah` · `tidak_bisa_ditinjau` | Petugas baru mengubah data · SKHPP sudah disahkan atau dikembalikan |
