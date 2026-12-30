<?php

namespace App\Support;

use Illuminate\Validation\DatabasePresenceVerifier;

/** Membuat aturan validasi unique:users,... dan exists:users,... tetap berfungsi untuk kolom terenkripsi. */
class CekKeberadaan extends DatabasePresenceVerifier
{
    public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
    {
        return $collection === 'users' && in_array($column, KueriPengguna::KOLOM, true)
            ? $this->hitung($column, [$value], $excludeId, $extra)
            : parent::getCount($collection, $column, $value, $excludeId, $idColumn, $extra);
    }

    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        return $collection === 'users' && in_array($column, KueriPengguna::KOLOM, true)
            ? $this->hitung($column, $values, null, $extra)
            : parent::getMultiCount($collection, $column, $values, $extra);
    }

    private function hitung(string $kolom, array $nilai, mixed $kecualiId, array $syarat): int
    {
        if ($syarat) {
            throw new \InvalidArgumentException("Kolom users.{$kolom} terenkripsi, aturan validasinya tidak mendukung syarat tambahan.");
        }
        $ada = KueriPengguna::isi($kolom, $this->connection);
        unset($ada[(int) $kecualiId]);

        return count(array_filter($nilai, fn ($n) => array_filter($ada, fn ($isi) => KueriPengguna::cocok($isi, '=', (string) $n))));
    }
}
