# Desain: API Integrasi untuk Aplikasi Lain (Sinkron Data + Penyimpanan PC Backup)

**Tanggal:** 2026-12-10
**Status:** Disetujui dan diimplementasikan (branch `fitur/api-integrasi`). Panduan pengembang: `docs/API_V1.md`.

**Penyesuaian saat implementasi:**
- Surat dianggap RAHASIA bila klasifikasinya **bukan "biasa"** (termasuk kosong); nomor surat keluar rahasia bila sifatnya bukan `B`.
- Tanda tangan webhook = HMAC-SHA256 dari `"<X-Sisinden-Timestamp>.<body>"` (mencegah pengiriman ulang lama).
- URL webhook wajib HTTPS dan tidak boleh menuju server SISINDEN sendiri (loopback/link-local), agar tidak bisa dipakai menembak gateway WA lokal.
- Gembok Integrasi API terbuka 10 menit untuk beberapa aksi (bisa dikunci manual), tidak terkunci setelah satu simpan.
- Logika gembok dijadikan kelas umum `GembokOtp` (dipakai Identitas Komandan dan Integrasi API).
- Halaman admin: `Settings/ApiClients.vue` (route `settings.api-clients.*`), ditautkan dari Pengaturan.

## Tujuan

Aplikasi lain (sistem satuan atas, aplikasi arsip, server cadangan, dll.) dapat:

1. **Menarik data SISINDEN secara sinkron (baca saja):** Surat & Agenda, SKHPP, Pengajuan SC. Penarikan bersifat
   *incremental* ("yang berubah sejak waktu X"), termasuk daftar data yang dihapus, dan dapat menerima **webhook**
   saat data berubah.
2. **Membaca dan menulis Penyimpanan (PC Backup):** melihat folder/berkas, mengunduh, mengunggah (langsung atau per
   potongan), membuat folder, mengganti nama/memindah, dan (bila diizinkan) menghapus. Semua berkas tetap
   dienkripsi di disk, kena kuota, dan lolos pemeriksaan keamanan berkas yang sama dengan unggahan web.

Admin mengatur semuanya dari halaman **Pengaturan → Integrasi API**.

## Di luar cakupan (bisa menyusul)

- Menulis data surat/SKHPP/SC dari aplikasi lain.
- Modul lain (Personel, SP Jaga, Keuangan, Koperasi).
- Dump database penuh.
- OAuth / login pengguna pihak ketiga. Yang dipakai adalah kunci per aplikasi (mesin ke mesin).

## Konsep: Klien API

Satu aplikasi luar = satu **Klien API**, dibuat Admin. Isi pengaturannya:

| Isian | Keterangan |
|---|---|
| Nama & keterangan | Misal "Server Arsip Lantamal V". |
| Hak (scope) | `letters.read`, `skhpp.read`, `sc.read`, `storage.read`, `storage.write`, `storage.delete`. Dipilih per centang. |
| Penyimpanan yang boleh diakses | Daftar PC Backup tertentu (bukan semua). Wajib diisi bila memilih scope `storage.*`. |
| Sertakan berkas | Boleh mengunduh berkas lampiran surat (PDF arsip), naskah SKHPP, dan pas foto SKHPP. Bawaan: mati. |
| Sertakan surat RAHASIA | Bawaan: mati. Bila mati, surat ber-`security_level = rahasia` tidak ikut sama sekali (tidak muncul di daftar, detail, maupun ID). |
| Batas IP | Opsional, daftar IP/CIDR. Kosong = dari mana saja. |
| Webhook | URL HTTPS opsional + rahasia penandatanganan (dibuat sistem). |
| Masa berlaku | Opsional, tanggal kedaluwarsa kunci. |
| Aktif | Bisa dinonaktifkan sementara tanpa menghapus. |

**Kunci API** berbentuk `snd_<awalan 8>_<rahasia 40>`. Kunci hanya ditampilkan **sekali** saat dibuat atau
diputar ulang ("Buat kunci baru"). Yang disimpan di database hanya awalan dan hash SHA-256-nya. Kunci lama langsung
tidak berlaku saat diputar ulang.

**Gembok:** membuat klien, memutar ulang kunci, mengubah scope/penyimpanan, dan menghapus klien memakai gembok
yang sama dengan Identitas Komandan (kata sandi Admin + OTP WhatsApp, terbuka 10 menit). Melihat daftar klien dan
log, serta menonaktifkan klien (tindakan darurat), tidak perlu gembok. Semua perubahan dicatat di Audit Log.

Hanya Admin (`role:admin`) yang bisa membuka halaman ini.

## Autentikasi & batasan permintaan

- Header: `Authorization: Bearer snd_...` (atau `X-Api-Key: snd_...`).
- Ditolak dengan JSON `{status:"error", code, message}`:
  401 `invalid_key`, 401 `key_expired`, 403 `client_inactive`, 403 `ip_not_allowed`, 403 `forbidden` (scope kurang, beserta `required_scope`).
- Batas laju: **120 permintaan/menit per klien** (unggah potongan: 600/menit). Melebihi = 429 dengan `Retry-After`.
- HTTPS wajib di produksi (sudah lewat Cloudflare Tunnel).
- Setiap permintaan dicatat di `api_request_logs` (klien, metode, path, status, IP, durasi, byte). Log disimpan 90 hari.
- Respons tidak pernah berisi kata sandi, token, kode verifikasi, atau path berkas di server.

## Endpoint

Prefiks: `/api/v1`. Semua respons JSON memakai `server_time` (ISO 8601, WIB).

### Umum

| Metode & Path | Scope | Isi |
|---|---|---|
| `GET /ping` | (apa saja) | Nama klien, scope, daftar penyimpanan yang boleh, `server_time`. Untuk uji koneksi. |
| `GET /changes?since=` | (apa saja) | Ringkas: modul mana yang berubah sejak waktu `since` (`letters`, `skhpp`, `sc`, `storage`), sesuai scope. |
| `GET /deleted?since=&resource=` | sesuai resource | Daftar `{resource, id, deleted_at}` yang dihapus sejak `since`. |

### Data (baca saja)

Pola yang sama untuk setiap resource:

| Metode & Path | Isi |
|---|---|
| `GET /{resource}?updated_since=&cursor=&limit=` | Daftar berurut `(updated_at, id)`. `limit` 1–500 (bawaan 100). Respons: `data`, `next_cursor` (null bila habis), `server_time`. |
| `GET /{resource}/{id}` | Satu data lengkap. |
| `GET /{resource}/ids` | Semua ID yang ada saat ini (untuk rekonsiliasi hapus). |

Resource dan scope:

| Resource | Scope | Isi per data |
|---|---|---|
| `letters` | `letters.read` | Surat & telegram masuk/keluar: jenis, nomor, perihal, tanggal, asal/tujuan, klasifikasi, kategori/subkategori (nama), nomor & urut agenda, diterima, status disposisi, TWU, pencatat (nama). Disposisi disertakan: instruksi, catatan, urgensi, batas waktu, pemberi, dan tujuan (role, status, diterima/diselesaikan oleh & kapan, laporan). `has_file`. |
| `letter-numbers` | `letters.read` | Buku penomoran surat keluar (LetterLog): nomor lengkap, urut, sifat, kategori, perihal, tujuan, tanggal, status arsip. |
| `skhpp` | `skhpp.read` | Semua isian SKHPP kecuali path berkas internal, kode verifikasi, dan id pengguna mentah. Anggota/pengikut disertakan. Status, waktu diajukan/disetujui, nama operator. `has_file`, `photos` (jumlah). |
| `sc-submissions` | `sc.read` | Pengajuan SC: kode lacak, resi, kategori, nama, pangkat, identitas, kesatuan, jabatan, keperluan, tahap & status, nomor RH/SKHPP/SC, tanggal SC, pengambilan, catatan petugas. Riwayat tahap (log) disertakan. Nomor HP **tidak** disertakan. |

Berkas (hanya bila "Sertakan berkas" aktif):

- `GET /letters/{id}/file`: PDF arsip surat. Surat masuk yang **masih menunggu disposisi Komandan** tidak bisa diunduh (403 `awaiting_disposition`), sama seperti aturan web.
- `GET /skhpp/{id}/file`: naskah SKHPP final (berkas TTD manual bila ada, selain itu PDF yang dibuat dari data), hanya untuk status `approved`.
- `GET /skhpp/{id}/photos/{1|2}`: pas foto.

**Cara sinkron yang dianjurkan klien:** simpan `server_time` dari tarikan terakhir → tarik
`?updated_since=<server_time lalu dikurangi 5 menit>` sampai `next_cursor` null → tarik `/deleted?since=` → (sesekali)
cocokkan dengan `/ids`. Data yang sama boleh terkirim dua kali; klien melakukan upsert berdasarkan `id`.

### Penyimpanan (PC Backup)

Hanya PC yang dipilih Admin untuk klien tersebut. PC lain = 404.

| Metode & Path | Scope | Isi |
|---|---|---|
| `GET /storage/pcs` | `storage.read` | PC yang boleh: id, nama, pemilik (nama), pemakaian, kuota. |
| `GET /storage/pcs/{pc}/items?parent_id=&updated_since=&recursive=&cursor=&limit=` | `storage.read` | Folder/berkas: id, parent_id, nama, folder/berkas, ukuran, jenis, etag, dibuat, diubah. `recursive=1` = seluruh pohon (untuk sinkron). |
| `GET /storage/items/{id}` | `storage.read` | Metadata satu item + jalur (breadcrumb). |
| `GET /storage/items/{id}/download` | `storage.read` | Isi berkas (didekripsi), mendukung `Range` (unduhan bisa dilanjutkan) dan `ETag`. |
| `GET /storage/pcs/{pc}/ids` | `storage.read` | Semua ID item di PC tersebut. |
| `POST /storage/pcs/{pc}/folders` | `storage.write` | `{name, parent_id?}`. Nama folder sama dalam satu induk = kembalikan folder yang ada (idempoten). |
| `POST /storage/pcs/{pc}/files` | `storage.write` | Unggah langsung (multipart `file`, maks 90 MB karena batas Cloudflare 100 MB), `parent_id?`, `sha256?`. |
| `POST /storage/pcs/{pc}/uploads` | `storage.write` | Unggah per potongan (berkas besar s.d. 20 GB), alur sama dengan web: `upload_id, chunk_index, total_chunks, file_name, file_size, parent_id?, sha256?, chunk`. Potongan maks 20 MB. |
| `DELETE /storage/uploads/{upload_id}` | `storage.write` | Batalkan unggahan per potongan. |
| `PATCH /storage/items/{id}` | `storage.write` | `{name?, parent_id?}`: ganti nama / pindah (dalam PC yang sama, tidak boleh ke dalam dirinya sendiri). |
| `DELETE /storage/items/{id}` | `storage.delete` | Hapus berkas, atau folder beserta seluruh isinya. Kuota dikembalikan. |

Aturan unggah sama dengan web (satu sumber kode, lihat Arsitektur): ekstensi terlarang, pemeriksaan magic bytes /
ekstensi ganda / polyglot, kuota PC, enkripsi `SINDEN_SEC_V1`. Bila `sha256` dikirim dan tidak cocok dengan isi
yang diterima, unggahan ditolak (422 `checksum_mismatch`) dan tidak ada yang tersimpan.

## Webhook

- Saat data berubah, setiap klien aktif yang punya URL webhook dan scope untuk modul itu dikirimi:
  `POST <url>` body `{"event":"data.changed","modules":["letters"],"occurred_at":"..."}`.
  Isi data **tidak** dikirim lewat webhook. Klien lalu menarik lewat `updated_since`.
- Header `X-Sisinden-Signature: sha256=<HMAC-SHA256(body, rahasia webhook)>` dan `X-Sisinden-Delivery: <id>`.
- Sumber sinyal: mekanisme `Realtime` yang sudah ada (setiap INSERT/UPDATE/DELETE ditandai per modul). Modul
  `letters`, `skhpp`, `sc`, `backup→storage` diteruskan ke webhook, **termasuk saat Reverb belum aktif**.
- Pengiriman setelah respons terkirim (tidak memperlambat pengguna), batas waktu 5 detik. Gagal (bukan 2xx) dicoba
  ulang oleh penjadwal tiap menit dengan jeda 1, 5, 15, 60, 240 menit, lalu ditandai gagal. Riwayat pengiriman
  tampil di halaman Integrasi API. Perubahan beruntun dalam 30 detik untuk modul yang sama digabung jadi satu kiriman.
- Tombol "Kirim uji" di halaman untuk memastikan URL bisa dijangkau.

## Arsitektur

**Tabel baru**

- `api_clients`: nama, keterangan, `key_prefix` (unik), `key_hash`, `scopes` (json), `pc_ids` (json),
  `include_files`, `include_secret`, `allowed_ips` (json), `webhook_url`, `webhook_secret` (terenkripsi),
  `expires_at`, `is_active`, `last_used_at`, `last_ip`, `created_by`, timestamps.
- `api_request_logs`: `api_client_id`, metode, path, status, ip, `duration_ms`, `bytes`, `created_at`.
- `api_tombstones`: `resource`, `record_id`, `pc_id` (untuk item penyimpanan), `deleted_at`. Indeks `(resource, deleted_at)`.
- `api_webhook_deliveries`: `api_client_id`, event, payload, status (`pending/sent/failed`), `attempts`,
  `response_status`, `last_error`, `next_attempt_at`, timestamps.

**Kode baru**

- `App\Models\ApiClient` (+ pembuatan & verifikasi kunci), `ApiRequestLog`, `ApiTombstone`, `ApiWebhookDelivery`.
- `App\Http\Middleware\ApiClientAuth` (alias `api.client:<scope>`): kunci, kedaluwarsa, aktif, IP, scope, log.
- `App\Http\Controllers\Api\V1\SyncController` (ping, changes, deleted) dan
  `DataController` (letters, letter-numbers, skhpp, sc-submissions + berkas), `StorageController` (penyimpanan).
- `App\Support\ApiPayload`: bentuk JSON per resource (satu tempat untuk memutuskan kolom yang keluar).
- `App\Support\ApiTombstones`: observer `deleted` untuk Letter, LetterLog, Skhpp, ScSubmission, Backup; plus
  pencatatan eksplisit di tempat hapus massal (`BackupController::revokePc`).
- `App\Services\BackupStorageService`: **logika unggah/simpan/hapus berkas penyimpanan dipindah ke sini** dari
  `BackupController::store`/`uploadChunk`/`destroyBackup`, lalu dipakai bersama oleh web, mobile, dan API.
  Perilaku web tidak berubah.
- `App\Support\ApiWebhooks` + perintah `api:webhooks-retry` (penjadwal tiap menit) + `api:prune-logs` (harian).
- Rute di file baru `routes/api_v1.php` (di-`require` dari `web.php`, sama seperti `mobile_api.php`), dikecualikan
  dari CSRF dan dari middleware sesi web (tanpa cookie).
- Anak data ikut "menyentuh" induknya (`$touches`) agar `updated_at` induk berubah saat anaknya berubah:
  SkhppMember → Skhpp, ScSubmissionLog → ScSubmission, LetterDispositionTarget → LetterDisposition → Letter.
- Halaman `Pengaturan → Integrasi API` (Vue, tab baru di `Settings/Index.vue` atau halaman `Settings/ApiClients.vue`):
  daftar klien, form klien, dialog kunci sekali tampil, log permintaan, riwayat webhook, kirim uji.
- Dokumentasi untuk pengembang aplikasi lain: `docs/API_V1.md` (cara autentikasi, contoh `curl`, alur sinkron,
  verifikasi tanda tangan webhook, alur unggah per potongan).

## Keamanan: hal yang harus dijamin

1. Kunci salah/dicabut/kedaluwarsa/IP tidak diizinkan → tidak ada data keluar.
2. Klien tanpa scope `storage.*` atau PC yang tidak dipilih → tidak bisa melihat keberadaan PC itu (404).
3. Surat rahasia tidak pernah keluar bila "Sertakan surat RAHASIA" mati, termasuk lewat `/ids`, `/deleted`, dan berkas.
4. Unggah lewat API tidak bisa melewati kuota, daftar ekstensi terlarang, atau pemeriksaan isi berkas.
5. `parent_id` / pindah folder hanya dalam PC yang sama.
6. Kunci tidak pernah tersimpan atau tercatat dalam bentuk asli (termasuk di log).
7. Rahasia webhook terenkripsi di database.

## Pengujian

Tes fitur PHPUnit (skema dibangun eksplisit seperti `SecuritySchema`) untuk: autentikasi & scope, IP, rahasia,
paginasi kursor & `updated_since`, tombstone, unggah langsung & per potongan (kuota, ekstensi, checksum), unduh
Range, pindah lintas PC ditolak, hapus folder rekursif & kuota, webhook (tanda tangan, gabung, coba ulang), gembok
pengaturan, dan regresi unggah web lewat `BackupStorageService`.
