<?php

namespace App\Support;

use App\Models\ScSubmission;
use App\Services\WhatsappService;

/**
 * WhatsApp ke pemohon berisi posisi berkasnya di Tracking SC. Nomor identitas dan tanggal lahir (kunci masuk
 * pemohon) tidak ditulis di pesan: pesan bisa diteruskan atau dibaca orang lain.
 */
class TrackingWa
{
    /** Dikirim langsung supaya petugas melihat hasilnya. @return WhatsappService::TERKIRIM|WhatsappService::TIDAK_PASTI|WhatsappService::GAGAL */
    public static function kirim(ScSubmission $sc): string
    {
        return WhatsappService::kirim($sc->phone, self::pesan($sc));
    }

    public static function pesan(ScSubmission $sc): string
    {
        $admintel = Admintel::url();

        return implode("\n", [
            '*INFORMASI PROSES BERKAS SKHPP / SC*',
            '*DENINTEL KODAERAL V*',
            '',
            "Yth. *{$sc->nama}*",
            '',
            'Posisi berkas Anda saat ini:',
            "*Tahap {$sc->current_stage} dari " . count(ScSubmission::STAGES) . ": {$sc->stage_title}*",
            $sc->stage_description,
            '- *Status:* ' . strtoupper($sc->status),
            '',
            'Untuk memantau perkembangannya, buka ' . ($admintel ?: route('tracking-sc.index')) . ' lalu isi '
                . strtoupper($sc->identifier_type ?: 'nomor identitas') . ($admintel ? ' dan tanggal lahir' : '') . ' Anda.',
            '',
            'Petugas tidak pernah meminta kata sandi atau kode OTP.',
            'Terima kasih.',
        ]);
    }
}
