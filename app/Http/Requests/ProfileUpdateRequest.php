<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('email')) {
            $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
        }
        if ($this->filled('phone')) {
            $this->merge(['phone' => preg_replace('/[\s-]+/', '', (string) $this->input('phone'))]);
        }
    }

    public function rules(): array
    {
        // Nomor lama yang tidak diubah tidak diperiksa ulang, supaya email tetap bisa disimpan.
        $nomorBaru = $this->input('phone') !== preg_replace('/[\s-]+/', '', (string) $this->user()->phone);

        return [
            'name' => ['nullable', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // Pastikan aturan validasi ini ada agar data tidak dibuang saat masuk ke Controller
            'pangkat' => ['nullable', 'string', 'max:100'],
            'nrp'     => ['nullable', 'string', 'max:50', Rule::unique(User::class, 'nrp')->ignore($this->user()->id)],
            // OTP aktif tanpa nomor WhatsApp membuat akun tidak bisa login.
            'phone'   => ['sometimes', Rule::requiredIf((bool) $this->user()->mfa_enabled), 'nullable', 'string', 'max:20',
                ...($nomorBaru ? ['regex:/^(\+?62|0)8\d{7,12}$/', Rule::unique(User::class, 'phone')->ignore($this->user()->id)] : [])],
            'avatar'  => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
            'remove_avatar' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.required' => 'Nomor WhatsApp wajib diisi karena OTP WhatsApp aktif.',
            'phone.regex' => 'Nomor WhatsApp tidak benar. Contoh: 081234567890.',
            'phone.unique' => 'Nomor WhatsApp ini sudah dipakai akun lain.',
            'email.unique' => 'Email ini sudah dipakai akun lain.',
        ];
    }
}