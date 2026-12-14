<?php

namespace App\Support;

use App\Models\ApiClient;
use App\Models\Backup;
use App\Models\Letter;
use App\Models\LetterLog;
use App\Models\Pc;
use App\Models\ScSubmission;
use App\Models\Skhpp;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bentuk JSON setiap resource API Integrasi, dan aturan data mana yang boleh keluar.
 * Satu tempat ini menentukan kolom yang dikirim: path berkas di server, kode verifikasi, nomor HP, dan
 * id pengguna mentah tidak pernah ikut.
 */
class ApiPayload
{
    // ---------------------------------------------------------------- aturan kerahasiaan

    /** Surat dianggap RAHASIA bila klasifikasinya bukan "biasa" (termasuk kosong): aman bila ragu. */
    public static function letterIsSecret(Letter $letter): bool
    {
        return strtolower(trim((string) $letter->security_level)) !== 'biasa';
    }

    /** Nomor surat keluar: sifat B = biasa; R/K/SR (dan lainnya) = rahasia. */
    public static function letterNumberIsSecret(LetterLog $log): bool
    {
        return strtoupper(trim((string) $log->priority)) !== 'B';
    }

    public static function lettersQuery(ApiClient $client): Builder
    {
        $q = Letter::query();
        if (!$client->include_secret) {
            $q->whereRaw("LOWER(TRIM(COALESCE(letters.security_level, ''))) = 'biasa'");
        }
        return $q;
    }

    public static function letterNumbersQuery(ApiClient $client): Builder
    {
        $q = LetterLog::query();
        if (!$client->include_secret) {
            $q->whereRaw("UPPER(TRIM(COALESCE(letter_logs.priority, ''))) = 'B'");
        }
        return $q;
    }

    // ---------------------------------------------------------------- surat & agenda

    public static function letter(Letter $l): array
    {
        $d = $l->relationLoaded('disposition') ? $l->disposition : null;

        return [
            'id' => $l->id,
            'type' => $l->type,
            'letter_number' => $l->letter_number,
            'subject' => $l->subject,
            'date' => ApiSync::date($l->getRawOriginal('date')),
            'issuer' => $l->issuer,
            'security_level' => $l->security_level,
            'category' => $l->category_id ? ['id' => $l->category_id, 'name' => $l->category?->name, 'code' => $l->category?->code] : null,
            'sub_category' => $l->sub_category_id ? ['id' => $l->sub_category_id, 'name' => $l->subCategory?->name] : null,
            'agenda_number' => $l->agenda_number,
            'agenda_sequence' => $l->agenda_sequence,
            'received_at' => ApiSync::date($l->getRawOriginal('received_at')),
            'recorded_by' => $l->recorded_by ? $l->recorder?->name : null,
            'disposition_status' => $l->disposition_status,
            'awaiting_disposition' => $l->isAwaitingDisposition(),
            'twu' => $l->twu,
            'has_file' => filled($l->file_path),
            'disposition' => $d ? [
                'id' => $d->id,
                'given_by' => $d->giver?->name,
                'instructions' => $d->instructions,
                'note' => $d->note,
                'urgency' => $d->urgency,
                'due_date' => ApiSync::date($d->getRawOriginal('due_date')),
                'created_at' => ApiSync::iso($d->created_at),
                'targets' => $d->targets->map(fn ($t) => [
                    'role' => $t->role,
                    'status' => $t->status,
                    'received_by' => $t->receiver?->name,
                    'received_at' => ApiSync::iso($t->received_at),
                    'completed_by' => $t->completer?->name,
                    'completed_at' => ApiSync::iso($t->completed_at),
                    'report_note' => $t->report_note,
                ])->values(),
            ] : null,
            'created_at' => ApiSync::iso($l->created_at),
            'updated_at' => ApiSync::iso($l->updated_at ?? $l->created_at),
        ];
    }

    public static function letterWith(): array
    {
        return ['category:id,name,code', 'subCategory:id,name', 'recorder:id,name',
            'disposition.giver:id,name', 'disposition.targets.receiver:id,name', 'disposition.targets.completer:id,name'];
    }

    public static function letterNumber(LetterLog $n): array
    {
        return [
            'id' => $n->id,
            'full_number' => $n->full_number,
            'sequence' => $n->sequence,
            'priority' => $n->priority,
            'category' => $n->category_id ? ['id' => $n->category_id, 'name' => $n->category?->name, 'code' => $n->category?->code] : null,
            'sub_category_id' => $n->sub_category_id,
            'subject' => $n->subject,
            'recipient' => $n->recipient,
            'date' => ApiSync::date($n->getRawOriginal('date')),
            'is_archived' => (bool) $n->is_archived,
            'created_at' => ApiSync::iso($n->created_at),
            'updated_at' => ApiSync::iso($n->updated_at ?? $n->created_at),
        ];
    }

    // ---------------------------------------------------------------- SKHPP

    public static function skhpp(Skhpp $s): array
    {
        return [
            'id' => $s->id,
            'nomor_skhpp' => $s->nomor_skhpp,
            'nomor_urut' => $s->nomor_urut,
            'bulan_romawi' => $s->bulan_romawi,
            'tahun' => $s->tahun,
            'tanggal_skhpp' => ApiSync::date($s->getRawOriginal('tanggal_skhpp')),
            'kategori_personel' => $s->kategori_personel,
            'is_pernikahan' => (bool) $s->is_pernikahan,
            'is_mitra_pks' => (bool) $s->is_mitra_pks,
            'surat_pengantar' => $s->surat_pengantar,
            'nama' => $s->nama,
            'pangkat_korps_nrp' => $s->pangkat_korps_nrp,
            'jenis_identitas' => $s->jenis_identitas,
            'nik' => $s->nik,
            'jabatan_pekerjaan' => $s->jabatan_pekerjaan,
            'tempat_lahir' => $s->tempat_lahir,
            'tanggal_lahir' => ApiSync::date($s->getRawOriginal('tanggal_lahir')),
            'jenis_kelamin' => $s->jenis_kelamin,
            'agama' => $s->agama,
            'alamat' => $s->alamat,
            'satuan' => $s->satuan,
            'peruntukan' => $s->peruntukan,
            'kegiatan' => $s->kegiatan,
            'has_pengikut' => (bool) $s->has_pengikut,
            'members' => $s->members->map(fn ($m) => [
                'no_urut' => $m->no_urut,
                'nama' => $m->nama,
                'pangkat_nrp_nik' => $m->pangkat_nrp_nik,
                'jabatan' => $m->jabatan,
                'usaha' => $m->usaha,
                'lokasi_usaha' => $m->lokasi_usaha,
            ])->values(),
            'status' => $s->status,
            'ttd_mode' => $s->ttd_mode,
            'operator_name' => $s->operator_name,
            'submitted_at' => ApiSync::iso($s->submitted_at),
            'approved_at' => ApiSync::iso($s->approved_at),
            'catatan_revisi' => $s->catatan_revisi,
            'has_file' => $s->status === 'approved',
            'photos' => [
                ['index' => 1, 'label' => $s->label_foto_1, 'available' => filled($s->foto_1)],
                ['index' => 2, 'label' => $s->label_foto_2, 'available' => filled($s->foto_2)],
            ],
            'created_at' => ApiSync::iso($s->created_at),
            'updated_at' => ApiSync::iso($s->updated_at ?? $s->created_at),
        ];
    }

    // ---------------------------------------------------------------- Pengajuan SC

    /**
     * Kode lacak & resi membuka PDF pratinjau SC di halaman publik /tracking-sc tanpa login,
     * jadi hanya dikirim ke klien yang memang boleh mengunduh berkas.
     */
    public static function scSubmission(ScSubmission $s, ApiClient $client): array
    {
        return [
            'id' => $s->id,
            'tracking_code' => $client->include_files ? $s->tracking_code : null,
            'nomor_resi' => $client->include_files ? $s->nomor_resi : null,
            'kategori_sc' => $s->kategori_sc,
            'tipe_permohonan' => $s->tipe_permohonan,
            'nama' => $s->nama,
            'pangkat_korps' => $s->pangkat_korps,
            'identifier_type' => $s->identifier_type,
            'identifier_number' => $s->identifier_number,
            'kesatuan' => $s->kesatuan,
            'jabatan' => $s->jabatan,
            'keperluan' => $s->keperluan,
            'current_stage' => (int) $s->current_stage,
            'stage_title' => $s->stage_title,
            'status' => $s->status,
            'skhpp_id' => $s->skhpp_id,
            'nomor_surat_rh' => $s->nomor_surat_rh,
            'nomor_skhpp' => $s->nomor_skhpp,
            'nomor_sc' => $s->nomor_sc,
            'tanggal_sc' => ApiSync::date($s->getRawOriginal('tanggal_sc')),
            'is_taken' => (bool) $s->is_taken,
            'taken_at' => ApiSync::iso($s->taken_at),
            'taken_by' => $s->taken_by,
            'catatan_petugas' => $s->catatan_petugas,
            'logs' => $s->logs->map(fn ($log) => [
                'stage' => (int) $log->stage,
                'stage_title' => $log->stage_title,
                'notes' => $log->notes,
                'user_name' => $log->user_name,
                'created_at' => ApiSync::iso($log->created_at),
            ])->values(),
            'created_at' => ApiSync::iso($s->created_at),
            'updated_at' => ApiSync::iso($s->updated_at ?? $s->created_at),
        ];
    }

    // ---------------------------------------------------------------- Penyimpanan (PC Backup)

    public static function pc(Pc $pc): array
    {
        return [
            'id' => $pc->id,
            'name' => $pc->pc_name,
            'owner' => $pc->user?->name,
            'current_usage' => (int) $pc->current_usage,
            'max_quota' => (int) $pc->max_quota,
            'updated_at' => ApiSync::iso($pc->updated_at ?? $pc->created_at),
        ];
    }

    public static function storageItem(Backup $b): array
    {
        return [
            'id' => $b->id,
            'pc_id' => $b->pc_id,
            'parent_id' => $b->parent_id,
            'name' => $b->file_name,
            'is_folder' => (bool) $b->is_folder,
            'size' => $b->is_folder ? null : (int) $b->file_size,
            'type' => $b->is_folder ? 'folder' : $b->file_type,
            // Berubah setiap kali isi/nama/lokasi berubah; dipakai klien untuk mendeteksi perubahan.
            'etag' => $b->is_folder ? null : substr(sha1($b->id . '|' . $b->file_path . '|' . $b->file_size), 0, 16),
            'created_at' => ApiSync::iso($b->created_at),
            'updated_at' => ApiSync::iso($b->updated_at ?? $b->created_at),
        ];
    }
}
