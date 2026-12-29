<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Personel mengajukan perbaikan nama, pangkat, atau NRP; Admin menyetujui atau menolak di halaman Pengguna. */
class ProfileChangeRequestController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'pangkat' => 'required|string|max:100',
            'nrp' => ['required', 'string', 'max:50', Rule::unique(User::class, 'nrp')->ignore($user->id)],
            'alasan' => 'required|string|max:500',
        ], ['nrp.unique' => 'NRP ini sudah dipakai akun lain.', 'alasan.required' => 'Isi alasan perubahan.']);

        $perubahan = [];
        foreach (array_keys(ProfileChangeRequest::KOLOM) as $k) {
            if ($data[$k] !== (string) $user->{$k}) {
                $perubahan[$k] = ['lama' => $user->{$k}, 'baru' => $data[$k]];
            }
        }
        if (!$perubahan) {
            throw ValidationException::withMessages(['name' => 'Belum ada data yang diubah.']);
        }

        $pengajuan = DB::transaction(function () use ($user, $perubahan, $data) {
            User::whereKey($user->id)->lockForUpdate()->first(); // dua kiriman bersamaan tidak menjadi dua pengajuan
            if (ProfileChangeRequest::where('user_id', $user->id)->where('status', 'menunggu')->exists()) {
                throw ValidationException::withMessages(['name' => 'Pengajuan sebelumnya masih menunggu Admin.']);
            }

            return ProfileChangeRequest::create(['user_id' => $user->id, 'perubahan' => $perubahan, 'alasan' => $data['alasan'], 'status' => 'menunggu']);
        });

        rescue(fn () => AppNotification::notify(null, 'admin', 'Pengajuan perubahan data personel',
            "{$user->name} mengajukan perubahan. {$pengajuan->ringkasan()}", 'primary', '/users'));

        return back();
    }

    public function setujui(Request $request, ProfileChangeRequest $pengajuan): RedirectResponse
    {
        return $this->proses($request, $pengajuan, 'disetujui');
    }

    public function tolak(Request $request, ProfileChangeRequest $pengajuan): RedirectResponse
    {
        $catatan = $request->validate(['catatan_admin' => 'required|string|max:500'], ['catatan_admin.required' => 'Isi alasan penolakan.'])['catatan_admin'];

        return $this->proses($request, $pengajuan, 'ditolak', $catatan);
    }

    private function proses(Request $request, ProfileChangeRequest $pengajuan, string $status, ?string $catatan = null): RedirectResponse
    {
        [$p, $user] = DB::transaction(function () use ($request, $pengajuan, $status, $catatan) {
            $p = ProfileChangeRequest::whereKey($pengajuan->id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'menunggu') {
                throw ValidationException::withMessages(['pengajuan' => 'Pengajuan ini sudah diproses.']);
            }
            $user = User::findOrFail($p->user_id);
            if ($status === 'disetujui') {
                $baru = array_map(fn ($x) => $x['baru'], array_intersect_key($p->perubahan, ProfileChangeRequest::KOLOM));
                if (isset($baru['nrp']) && User::where('nrp', $baru['nrp'])->whereKeyNot($user->id)->exists()) {
                    throw ValidationException::withMessages(['pengajuan' => 'NRP ini sudah dipakai akun lain.']);
                }
                $user->update($baru);
            }
            $p->update(['status' => $status, 'catatan_admin' => $catatan, 'diproses_oleh' => $request->user()->id, 'diproses_at' => now()]);
            AuditLog::create([
                'user_id' => $request->user()->id,
                'admin_name' => $request->user()->name,
                'action' => $status === 'disetujui' ? 'SETUJUI PERUBAHAN DATA' : 'TOLAK PERUBAHAN DATA',
                'target_personnel' => $user->name,
                'description' => $p->ringkasan(),
                'ip_address' => $request->ip(),
            ]);

            return [$p, $user];
        });

        rescue(fn () => AppNotification::notify($user->id, null, "Pengajuan perubahan data {$status}",
            $p->ringkasan() . ($catatan ? ". Alasan: {$catatan}" : ''), $status === 'disetujui' ? 'success' : 'warning', '/profile'));

        return back();
    }
}
