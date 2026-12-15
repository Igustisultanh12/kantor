<?php

/*
|--------------------------------------------------------------------------
| SISINDEN API Integrasi (/api/v1/*) untuk aplikasi lain
|--------------------------------------------------------------------------
|
| Tanpa sesi/cookie/CSRF (grup "api"). Setiap rute wajib kunci klien API yang dibuat Admin di
| Pengaturan -> Integrasi API (middleware api.client:<scope>). Dokumentasi: docs/API_V1.md.
| Desain: docs/superpowers/specs/2026-12-10-api-integrasi-design.md.
|
*/

use App\Http\Controllers\API\V1\ChatPemohonController;
use App\Http\Controllers\API\V1\DataController;
use App\Http\Controllers\API\V1\PemohonController;
use App\Http\Controllers\API\V1\StorageController;
use App\Http\Controllers\API\V1\SyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('api.v1.')->group(function () {
    Route::get('/ping', [SyncController::class, 'ping'])->middleware('api.client')->name('ping');
    Route::get('/changes', [SyncController::class, 'changes'])->middleware('api.client')->name('changes');
    Route::get('/deleted', [SyncController::class, 'deleted'])->middleware('api.client')->name('deleted');

    // Surat & Agenda (baca saja)
    Route::middleware('api.client:letters.read')->group(function () {
        Route::get('/letters', [DataController::class, 'letters'])->name('letters.index');
        Route::get('/letters/ids', [DataController::class, 'letterIds'])->name('letters.ids');
        Route::get('/letters/{id}', [DataController::class, 'letter'])->whereNumber('id')->name('letters.show');
        Route::get('/letters/{id}/file', [DataController::class, 'letterFile'])->whereNumber('id')->name('letters.file');
        Route::get('/letter-numbers', [DataController::class, 'letterNumbers'])->name('letter-numbers.index');
        Route::get('/letter-numbers/ids', [DataController::class, 'letterNumberIds'])->name('letter-numbers.ids');
        Route::get('/letter-numbers/{id}', [DataController::class, 'letterNumber'])->whereNumber('id')->name('letter-numbers.show');
    });

    // SKHPP (baca saja)
    Route::middleware('api.client:skhpp.read')->group(function () {
        Route::get('/skhpp', [DataController::class, 'skhppIndex'])->name('skhpp.index');
        Route::get('/skhpp/ids', [DataController::class, 'skhppIds'])->name('skhpp.ids');
        Route::get('/skhpp/{id}', [DataController::class, 'skhpp'])->whereNumber('id')->name('skhpp.show');
        Route::get('/skhpp/{id}/file', [DataController::class, 'skhppFile'])->whereNumber('id')->name('skhpp.file');
        Route::get('/skhpp/{id}/photos/{index}', [DataController::class, 'skhppPhoto'])->whereNumber('id')->where('index', '[12]')->name('skhpp.photo');
    });

    // Pengajuan SC (baca saja)
    Route::middleware('api.client:sc.read')->group(function () {
        Route::get('/sc-submissions', [DataController::class, 'scIndex'])->name('sc.index');
        Route::get('/sc-submissions/ids', [DataController::class, 'scIds'])->name('sc.ids');
        Route::get('/sc-submissions/{id}', [DataController::class, 'sc'])->whereNumber('id')->name('sc.show');
    });

    // ADMINTEL: data satu pemohon setelah nomor identitas + tanggal lahirnya cocok (lihat AksesPemohon)
    Route::middleware('api.client:pemohon.access')->prefix('pemohon')->name('pemohon.')->group(function () {
        Route::post('/masuk', [PemohonController::class, 'masuk'])->name('masuk');
        Route::post('/qr', [PemohonController::class, 'qr'])->name('qr');
        Route::post('/keluar', [PemohonController::class, 'keluar'])->name('keluar');
        Route::get('/ringkasan', [PemohonController::class, 'ringkasan'])->name('ringkasan');
        Route::get('/sc', [PemohonController::class, 'sc'])->name('sc');
        Route::get('/sc/{id}/pratinjau', [PemohonController::class, 'scPratinjau'])->whereNumber('id')->name('sc.pratinjau');
        Route::get('/foto', [PemohonController::class, 'foto'])->name('foto');
        Route::post('/foto/{id}', [PemohonController::class, 'unggahFoto'])->whereNumber('id')->name('foto.unggah');
        Route::get('/skhpp', [PemohonController::class, 'skhpp'])->name('skhpp');
        Route::post('/skhpp/{id}/tinjauan', [PemohonController::class, 'tinjauan'])->whereNumber('id')->name('skhpp.tinjauan');
        Route::get('/chat', [ChatPemohonController::class, 'tampil'])->name('chat');
        Route::post('/chat', [ChatPemohonController::class, 'kirim'])->name('chat.kirim');
    });

    // Penyimpanan (PC Backup)
    Route::middleware('api.client:storage.read')->group(function () {
        Route::get('/storage/pcs', [StorageController::class, 'pcs'])->name('storage.pcs');
        Route::get('/storage/pcs/{pc}/items', [StorageController::class, 'items'])->whereNumber('pc')->name('storage.items');
        Route::get('/storage/pcs/{pc}/ids', [StorageController::class, 'ids'])->whereNumber('pc')->name('storage.ids');
        Route::get('/storage/items/{id}', [StorageController::class, 'show'])->whereNumber('id')->name('storage.show');
        Route::get('/storage/items/{id}/download', [StorageController::class, 'download'])->whereNumber('id')->name('storage.download');
    });
    Route::middleware('api.client:storage.write')->group(function () {
        Route::post('/storage/pcs/{pc}/folders', [StorageController::class, 'createFolder'])->whereNumber('pc')->name('storage.folders');
        Route::post('/storage/pcs/{pc}/files', [StorageController::class, 'uploadFile'])->whereNumber('pc')->name('storage.files');
        Route::post('/storage/pcs/{pc}/uploads', [StorageController::class, 'uploadChunk'])->whereNumber('pc')->name('storage.uploads');
        Route::delete('/storage/uploads/{uploadId}', [StorageController::class, 'cancelUpload'])->name('storage.uploads.cancel');
        Route::patch('/storage/items/{id}', [StorageController::class, 'update'])->whereNumber('id')->name('storage.update');
    });
    Route::delete('/storage/items/{id}', [StorageController::class, 'destroy'])->whereNumber('id')
        ->middleware('api.client:storage.delete')->name('storage.destroy');
});
