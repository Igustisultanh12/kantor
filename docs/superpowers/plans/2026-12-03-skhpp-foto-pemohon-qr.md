# Foto SKHPP dari Pemohon lewat QR — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Petugas membuat "permintaan foto" dengan 5 isian, pemohon mengunggah pas foto lewat QR/link sekali pakai, lalu petugas melanjutkan ke form SKHPP biasa dengan isian & foto sudah terisi.

**Architecture:** Tabel baru `skhpp_photo_requests` + model `SkhppPhotoRequest`; controller petugas (JSON, di grup `auth`) dan controller publik (halaman Inertia tanpa login). `SkhppController::create/store` hanya ditambah dukungan `photo_request_id`. Realtime memakai mekanisme yang ada: model didaftarkan ke `Realtime::MODULES` sebagai modul `skhpp`, sehingga setiap tulis otomatis menyiarkan `DataChanged(['skhpp'])`.

**Tech Stack:** Laravel 12, Inertia + Vue 3, PHPUnit (skema tes dibangun dengan `require` migrasi seperti `tests/Feature/SkhppFormFlowTest.php`), `qrcode.vue` (sudah ada), Reverb (`resources/js/Utils/realtime.js`).

**Spec:** `docs/superpowers/specs/2026-12-03-skhpp-foto-pemohon-qr-design.md`

## Global Constraints

- Link sekali pakai: terpakai saat foto **berhasil tersimpan** (bukan saat dipindai); berlaku **72 jam**; "Buat link baru" membatalkan link lama.
- Halaman pemohon hanya menerima/menampilkan: logo/nama instansi (pengaturan publik), nama pemohon, jumlah & label foto. Tidak ada data surat lain.
- Validasi foto sama dengan form SKHPP: `image|mimes:jpeg,jpg,png|max:10240`; disimpan di disk `public`, folder `skhpp_photos`.
- Label foto: biasa = "Foto Utama Personel"; pernikahan = "Foto Calon Suami" (`foto_1`) & "Foto Calon Istri" (`foto_2`).
- Perilaku `SkhppController::store()` untuk permintaan tanpa `photo_request_id` tidak berubah (tes `SkhppFormFlowTest` tetap hijau).
- Status permintaan: `menunggu_foto`, `foto_diterima`, `selesai`, `batal`.
- Teks UI berbahasa Indonesia, gaya mengikuti halaman SKHPP yang ada; tanpa emoji.

## Review Focus

1. Pemohon menekan "Kirim" dua kali / dua HP memakai link yang sama → kiriman kedua ditolak dengan pesan "Link sudah tidak berlaku", foto dari kiriman pertama tetap. (Tes: Task 3 `test_link_cannot_be_used_twice`)
2. Link kedaluwarsa atau sudah diganti link baru → halaman menampilkan pesan, tanpa nama/data, dan unggah ditolak. (Task 3 `test_expired_link_shows_message_without_data`, Task 2 `test_relink_invalidates_old_link`)
3. Berkas bukan gambar / > 10 MB → pesan error di halaman pemohon dan **link tetap bisa dipakai lagi**. (Task 3 `test_invalid_file_keeps_link_usable`)
4. "Lanjutkan ke SKHPP" dikirim dua kali untuk permintaan yang sama → SKHPP kedua ditolak (422), tidak ada SKHPP ganda. (Task 4 `test_request_cannot_become_two_skhpps`)
5. Permintaan pernikahan dikirim pemohon hanya dengan 1 foto → ditolak, link tetap aktif. (Task 3 `test_wedding_requires_two_photos`)

---

### Task 1: Tabel, model, dan modul realtime

**Files:**
- Create: `database/migrations/2026_12_03_100000_create_skhpp_photo_requests_table.php`
- Create: `app/Models/SkhppPhotoRequest.php`
- Modify: `app/Support/Realtime.php` (`MODULES`: tambah `'SkhppPhotoRequest' => 'skhpp'`)
- Test: `tests/Feature/SkhppPhotoRequestModelTest.php`

**Interfaces:**
- Produces (kolom): `id, nama, pengantar_dari, pengantar_nomor, pengantar_tanggal (date), kegiatan, is_pernikahan (bool), token_hash (string 64, nullable, unique), token (text, nullable, cast encrypted), expires_at (nullable), foto_1, foto_2 (nullable), uploaded_at (nullable), uploaded_via (nullable: pemohon|petugas), status (string, default menunggu_foto), skhpp_id (nullable), created_by, timestamps`.
  Catatan: token disimpan **terenkripsi** (selain hash) agar "Tampilkan QR" bisa memunculkan link yang sama lagi; pencarian tetap lewat `token_hash`.
- Produces (model):
  - `const MASA_LINK_JAM = 72;`
  - `issueLink(): string` — buat token acak 40 karakter, isi `token_hash` (sha256), `token`, `expires_at = now()+72 jam`, simpan, kembalikan URL absolut `route('foto-skhpp.show', $token)`.
  - `static findOpenByToken(string $token): ?self` — cari via hash; null bila `token_hash` kosong, kedaluwarsa, atau status `selesai`/`batal`.
  - `link(): ?string` — URL dari token tersimpan bila masih terbuka, selain itu null.
  - `consumeLink(): void` — kosongkan `token_hash`, `token`, `expires_at`.
  - `labelFoto(): array` — `['foto_1' => …, 'foto_2' => …|null]` sesuai Global Constraints.
  - `toPetugasArray(): array` — `id, nama, pengantar_dari, pengantar_nomor, pengantar_tanggal (Y-m-d), kegiatan, is_pernikahan, status, link, expires_at (ISO), link_kedaluwarsa (bool), foto_1_url, foto_2_url, uploaded_via, uploaded_at`.

- [ ] **Step 1: Tulis tes gagal** — `SkhppPhotoRequestModelTest` (pakai `SecuritySchema`, `require` migrasi baru di `setUp`):
  - `test_issue_link_stores_only_hash_lookup_and_expires_in_72_hours`: `$url = $r->issueLink()`; token dari akhir URL; `assertSame(hash('sha256',$token), $r->token_hash)`; `expires_at` ≈ now+72 jam; `findOpenByToken($token)->id === $r->id`.
  - `test_find_open_returns_null_when_expired_consumed_or_closed`: tiga kasus (`expires_at` lampau; setelah `consumeLink()`; status `batal`) → `null`.
  - `test_table_maps_to_skhpp_realtime_module`: `Realtime::moduleForTable('skhpp_photo_requests') === 'skhpp'`.
- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=SkhppPhotoRequestModelTest` → FAIL (kelas/tabel belum ada).
- [ ] **Step 3: Implementasi** migrasi, model (fillable, casts `is_pernikahan` bool, `pengantar_tanggal` date, `expires_at`/`uploaded_at` datetime, `token` encrypted; `$hidden = ['token','token_hash']`), dan entri `Realtime::MODULES`.
- [ ] **Step 4: Jalankan tes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "SKHPP foto pemohon: tabel & model permintaan foto (link sekali pakai 72 jam), modul realtime skhpp"`

### Task 2: Endpoint petugas (buat, status, link baru, unggah sendiri, batal) + data di halaman SKHPP

**Files:**
- Create: `app/Http/Controllers/SkhppPhotoRequestController.php`
- Modify: `routes/web.php` (di grup `auth`, **sebelum** `Route::get('/skhpp/{id}', …)`)
- Modify: `app/Http/Controllers/SkhppController.php::index` (prop baru `permintaanFoto`)
- Test: `tests/Feature/SkhppPhotoRequestPetugasTest.php`

**Interfaces:**
- Consumes: model Task 1.
- Produces (rute, semua mengembalikan JSON `toPetugasArray()` kecuali destroy → `{ok:true}`):
  - `POST /skhpp/permintaan-foto` → `skhpp.photo-requests.store`; validasi `nama, pengantar_dari, pengantar_nomor` required string max 255, `pengantar_tanggal` required date, `kegiatan` required string max 255, `is_pernikahan` required boolean. Membuat permintaan + `issueLink()`; `created_by` = user.
  - `GET /skhpp/permintaan-foto/{photoRequest}` → `skhpp.photo-requests.show` (dipakai jendela QR untuk cek status).
  - `POST /skhpp/permintaan-foto/{photoRequest}/link-baru` → `skhpp.photo-requests.relink`; ditolak 422 bila status `selesai`/`batal`.
  - `POST /skhpp/permintaan-foto/{photoRequest}/foto` → `skhpp.photo-requests.upload`; `foto_1` required, `foto_2` required bila pernikahan (aturan foto Global Constraints); ganti foto lama (hapus berkas lama), `uploaded_via=petugas`, status `foto_diterima`, `consumeLink()`.
  - `DELETE /skhpp/permintaan-foto/{photoRequest}` → `skhpp.photo-requests.destroy`; status `batal`, hapus berkas foto, `consumeLink()`; ditolak 422 bila `selesai`.
- Produces (prop Inertia `Skhpp/Index`): `permintaanFoto` = daftar `toPetugasArray()` berstatus `menunggu_foto`/`foto_diterima`, terbaru dulu.

- [ ] **Step 1: Tulis tes gagal** (`Storage::fake('public')`, migrasi Task 1):
  - `test_staff_creates_request_and_gets_link`: POST → 200, JSON `status=menunggu_foto`, `link` berisi `/foto-skhpp/`; baris tersimpan dengan `created_by`.
  - `test_guest_cannot_create_request`: tanpa login → redirect ke login.
  - `test_relink_invalidates_old_link`: token lama dari link pertama → `findOpenByToken` null; link baru terbuka.
  - `test_staff_upload_replaces_photos_and_closes_link`: unggah `foto_1` → `foto_diterima`, `uploaded_via=petugas`, link null, berkas ada di `skhpp_photos/`; unggah lagi → berkas lama terhapus.
  - `test_wedding_staff_upload_needs_both_photos`: pernikahan, hanya `foto_1` → 422 error `foto_2`.
  - `test_cancel_deletes_photos`: DELETE → `batal`, berkas hilang; DELETE pada `selesai` → 422.
  - `test_index_lists_open_requests`: GET `/skhpp` → prop `permintaanFoto` berisi permintaan `menunggu_foto`, tidak berisi yang `batal`/`selesai`.
- [ ] **Step 2: Jalankan** `php artisan test --filter=SkhppPhotoRequestPetugasTest` → FAIL.
- [ ] **Step 3: Implementasi** controller, rute, dan prop `permintaanFoto` di `index()`.
- [ ] **Step 4: Jalankan tes** → PASS; jalankan juga `--filter=SkhppFormFlowTest` → tetap PASS.
- [ ] **Step 5: Commit** — `"SKHPP foto pemohon: endpoint petugas (buat, status, link baru, unggah sendiri, batal)"`

### Task 3: Halaman publik pemohon `/foto-skhpp/{token}`

**Files:**
- Create: `app/Http/Controllers/SkhppFotoPemohonController.php`
- Create: `resources/js/Pages/Skhpp/FotoPemohon.vue`
- Modify: `routes/web.php` (di luar grup `auth`, dekat `/verify-skhpp/{code}`)
- Test: `tests/Feature/SkhppFotoPemohonTest.php`

**Interfaces:**
- Consumes: `SkhppPhotoRequest::findOpenByToken`, `consumeLink`, `labelFoto`.
- Produces:
  - `GET /foto-skhpp/{token}` → `foto-skhpp.show`; render `Skhpp/FotoPemohon` dengan props **hanya**: `settings` (pakai `HandleInertiaRequests::publicSettings(...)` seperti `SkhppController::verify`), `token`, `state` (`buka` | `tidak_berlaku`), dan bila `buka`: `nama`, `labelFoto`. `?terkirim=1` setelah sukses → `state = 'terkirim'` tanpa data.
  - `POST /foto-skhpp/{token}` → `foto-skhpp.store`, middleware `throttle:20,1`. Dalam `DB::transaction` + `lockForUpdate()` atas baris hasil hash token: bila tidak terbuka → redirect ke show (state `tidak_berlaku`) dengan error; validasi foto (pernikahan → `foto_2` wajib) **sebelum** link dihabiskan; simpan berkas, hapus foto lama, `uploaded_via=pemohon`, `uploaded_at=now`, status `foto_diterima`, `consumeLink()`; redirect `?terkirim=1`.
  - `FotoPemohon.vue`: tampilan HP; logo & nama instansi dari `settings`; satu/dua kotak pilih foto (`accept="image/*"`) dengan pratinjau; foto diperkecil di browser ke sisi terpanjang **1600 px**, JPEG kualitas **0.85** (canvas) sebelum `form.post`; tombol "Kirim Foto" nonaktif selama mengirim; pesan error per kotak; layar "Foto sudah diterima, terima kasih" dan "Link tidak berlaku, minta link baru ke petugas".

- [ ] **Step 1: Tulis tes gagal:**
  - `test_open_link_shows_only_name_and_photo_labels`: props Inertia hanya kunci `settings, token, state, nama, labelFoto` (+ props bersama Inertia); tidak ada `pengantar_*`, `kegiatan`, `id`.
  - `test_expired_link_shows_message_without_data`: `expires_at` lampau → `state=tidak_berlaku`, tanpa `nama`.
  - `test_upload_stores_photo_and_consumes_link`: POST foto → redirect `?terkirim=1`; status `foto_diterima`, `uploaded_via=pemohon`, `token_hash` null.
  - `test_link_cannot_be_used_twice`: POST kedua dengan token sama → tidak mengubah `foto_1`, redirect dengan state `tidak_berlaku`.
  - `test_invalid_file_keeps_link_usable`: unggah PDF / gambar 11 MB → error validasi; `findOpenByToken` masih mengembalikan permintaan.
  - `test_wedding_requires_two_photos`: pernikahan, hanya `foto_1` → error `foto_2`, link masih terbuka.
  - `test_unknown_token_is_404`: token acak → 404.
- [ ] **Step 2: Jalankan** `php artisan test --filter=SkhppFotoPemohonTest` → FAIL.
- [ ] **Step 3: Implementasi** controller + rute + `FotoPemohon.vue`.
- [ ] **Step 4: Jalankan tes** → PASS; `npm run build` → sukses.
- [ ] **Step 5: Commit** — `"SKHPP foto pemohon: halaman publik unggah foto lewat link sekali pakai"`

### Task 4: "Lanjutkan ke SKHPP" — prefill form dan `store()` memakai foto permintaan

**Files:**
- Modify: `app/Http/Controllers/SkhppController.php` (`create(Request $request)`, `store()`)
- Modify: `resources/js/Pages/Skhpp/Create.vue`, `resources/js/Pages/Skhpp/Partials/SkhppForm.vue`
- Test: `tests/Feature/SkhppFormFlowTest.php` (tambah tes)

**Interfaces:**
- Consumes: model Task 1.
- Produces:
  - `create(Request $request)`: bila `?permintaan={id}` menunjuk permintaan berstatus `menunggu_foto`/`foto_diterima`, kirim prop `permintaanFoto` = `toPetugasArray()`; selain itu `null`.
  - `store()`: terima `photo_request_id` (`nullable|integer|exists:skhpp_photo_requests,id`). Bila ada: permintaan harus berstatus `menunggu_foto`/`foto_diterima` (kalau tidak → error validasi 422 pada `photo_request_id`, "Permintaan foto ini sudah dipakai atau dibatalkan."); `foto_1` boleh kosong bila permintaan punya `foto_1`, `foto_2` (pernikahan) boleh kosong bila permintaan punya `foto_2`; path foto permintaan dipakai langsung. Setelah SKHPP dibuat: permintaan → `selesai`, `skhpp_id`, `consumeLink()`. Gunakan `lockForUpdate` agar dua kiriman bersamaan tidak sama-sama lolos.
  - `SkhppForm.vue`: prop baru `permintaan` (Object|null). Bila ada: isi awal `nama`, `pengantar.dari/nomor/tanggal`, `kegiatan`, `is_pernikahan`, `form.photo_request_id`; `preview1/preview2` dari `foto_1_url/foto_2_url`; input foto tidak `required` bila foto permintaan ada; kunci draf `skhpp-draf:{user}:baru-p{id}`. `Create.vue` meneruskan prop `permintaanFoto`.

- [ ] **Step 1: Tulis tes gagal** (di `SkhppFormFlowTest`, `setUp` juga `require` migrasi Task 1):
  - `test_store_uses_photo_from_request_and_closes_it`: permintaan `foto_diterima` dengan `foto_1='skhpp_photos/a.jpg'`; POST `/skhpp` payload tanpa `foto_1` + `photo_request_id` → SKHPP `foto_1 === 'skhpp_photos/a.jpg'`; permintaan `selesai`, `skhpp_id` terisi.
  - `test_request_cannot_become_two_skhpps`: POST kedua dengan `photo_request_id` sama → error sesi `photo_request_id`; `Skhpp::count() === 1`.
  - `test_store_without_photo_and_without_request_photo_still_fails`: permintaan `menunggu_foto` tanpa foto, payload tanpa `foto_1` → error `foto_1`.
  - `test_create_prefills_from_request`: GET `/skhpp/create?permintaan={id}` → prop `permintaanFoto.nama` sesuai.
- [ ] **Step 2: Jalankan** `php artisan test --filter=SkhppFormFlowTest` → tes baru FAIL, tes lama PASS.
- [ ] **Step 3: Implementasi** perubahan controller & form.
- [ ] **Step 4: Jalankan** `php artisan test --filter=Skhpp` → semua PASS; `npm run build` → sukses.
- [ ] **Step 5: Commit** — `"SKHPP foto pemohon: Lanjutkan ke SKHPP dengan isian & foto dari permintaan"`

### Task 5: UI petugas — tombol, panel "Menunggu Foto Pemohon", jendela QR realtime

**Files:**
- Create: `resources/js/Pages/Skhpp/Partials/PermintaanFotoPanel.vue`
- Modify: `resources/js/Pages/Skhpp/Index.vue` (prop `permintaanFoto`, tombol di sebelah "skhpp.create" baris ±320, sisipkan panel di atas tabel)

**Interfaces:**
- Consumes: rute Task 2 (`skhpp.photo-requests.*`), prop `permintaanFoto`, `route('skhpp.create', { permintaan: id })` dari Task 4, event jendela `sinden:realtime` (`detail.modules` berisi `'skhpp'`) dari `realtime.js`.
- Produces: komponen `PermintaanFotoPanel` dengan prop `items` (array `toPetugasArray()`).
  - Tombol **"SKHPP Baru (foto dari pemohon)"** → dialog 5 isian + pilihan pernikahan → POST store → dialog QR.
  - Dialog QR: `<qrcode-vue :value="link" :size="220" level="M">`, link teks, tombol **Salin link**, info "Berlaku sampai …". Saat terbuka: dengarkan `sinden:realtime` → GET `skhpp.photo-requests.show`; cadangan polling tiap **10 detik**; bila status `foto_diterima` → ganti tampilan ke "Foto diterima" + pratinjau + tombol **Lanjutkan ke SKHPP**. Lepas listener/interval saat ditutup.
  - Kartu tiap permintaan: nama, surat dari, status (Menunggu foto / Foto diterima / Link kedaluwarsa), pratinjau foto, aksi **Tampilkan QR**, **Buat link baru**, **Unggah foto sendiri**, **Lanjutkan ke SKHPP**, **Batalkan** (konfirmasi lewat `ask()` dari `@/Utils/dialog`). Panel disembunyikan bila `items` kosong.
  - Setelah aksi apa pun: `router.reload({ only: ['permintaanFoto'] })`.

- [ ] **Step 1: Implementasi** komponen & integrasi Index.
- [ ] **Step 2: Build** — `npm run build` → sukses tanpa error.
- [ ] **Step 3: Uji manual di demo lokal** (`php artisan serve` + `npm run dev`, Reverb lokal bila ada): buat permintaan → buka link di tab/HP lain → kirim foto → dialog QR berubah ke "Foto diterima" tanpa refresh (dan dalam ≤10 detik dengan Reverb dimatikan) → Lanjutkan ke SKHPP → form terisi + foto → simpan → permintaan hilang dari panel. Buka link lagi → "Foto sudah diterima/Link tidak berlaku".
- [ ] **Step 4: Jalankan** `php artisan test --filter=Skhpp` → PASS.
- [ ] **Step 5: Commit** — `"SKHPP foto pemohon: panel petugas, jendela QR realtime, Lanjutkan ke SKHPP"`
