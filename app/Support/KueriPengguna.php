<?php

namespace App\Support;

use App\Casts\Rahasia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Kueri model User yang tetap bisa mencari & mengurutkan kolom terenkripsi: where('email', ...),
 * where('name', 'like', ...), dan orderBy('name') diterjemahkan menjadi daftar id.
 *
 * shortcut: membuka seluruh tabel users di setiap syarat; cukup untuk ratusan akun.
 * Tidak berlaku untuk DB::table('users') dan whereRaw: keduanya melihat teks terenkripsi.
 */
class KueriPengguna extends Builder
{
    public const KOLOM = ['name', 'pangkat', 'nrp', 'email', 'phone', 'google_email'];

    private static function terkunci(mixed $kolom): ?string
    {
        $kolom = is_string($kolom) ? preg_replace('/^users\./', '', $kolom) : null;

        return in_array($kolom, self::KOLOM, true) ? $kolom : null;
    }

    /** @return array<int, string> id => isi asli kolom */
    public static function isi(string $kolom, ?string $koneksi = null): array
    {
        return DB::connection($koneksi)->table('users')->whereNotNull($kolom)->pluck($kolom, 'id')
            ->map(fn ($v) => (string) Rahasia::buka($v))->all();
    }

    /** Sama seperti perbandingan MySQL: huruf besar/kecil dan spasi di akhir diabaikan. */
    public static function cocok(string $isi, string $operator, string $cari): bool
    {
        [$isi, $cari] = [mb_strtolower($isi), mb_strtolower($cari)];
        if (in_array($operator, ['like', 'not like'], true)) {
            $pola = '';
            foreach (preg_split('/(\\\\.|%|_)/us', $cari, -1, PREG_SPLIT_DELIM_CAPTURE) as $p) {
                $pola .= match (true) {
                    $p === '%' => '.*',
                    $p === '_' => '.',
                    strlen($p) > 1 && $p[0] === '\\' => preg_quote(mb_substr($p, 1), '/'),
                    default => preg_quote($p, '/'),
                };
            }
            return (preg_match('/^' . $pola . '$/us', $isi) === 1) === ($operator === 'like');
        }
        return (rtrim($isi) === rtrim($cari)) === ($operator === '=');
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        // Bentuk where(['email' => $x]) / where([['email', '=', $x]]).
        if (is_array($column)) {
            return $this->where(function ($q) use ($column) {
                foreach ($column as $kunci => $isi) {
                    is_int($kunci) && is_array($isi) ? $q->where(...array_values($isi)) : $q->where($kunci, '=', $isi);
                }
            }, null, null, $boolean);
        }
        if (!$kolom = self::terkunci($column)) {
            return parent::where(...func_get_args());
        }
        [$value, $operator] = $this->query->prepareValueAndOperator($value, $operator, func_num_args() === 2);
        if ($value === null) {
            return parent::where($column, $operator, $value, $boolean); // IS NULL / IS NOT NULL
        }
        $operator = ['<>' => '!='][$operator] ?? strtolower((string) $operator);
        if (!in_array($operator, ['=', '!=', 'like', 'not like'], true)) {
            throw new \InvalidArgumentException("Kolom users.{$kolom} terenkripsi, tidak bisa memakai operator {$operator}.");
        }
        $id = array_keys(array_filter(self::isi($kolom, $this->query->getConnection()->getName()), fn ($isi) => self::cocok($isi, $operator, (string) $value)));
        $this->query->whereIntegerInRaw('users.id', $id, $boolean);

        return $this;
    }

    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if (!$kolom = self::terkunci($column)) {
            $this->query->whereIn($column, $values, $boolean, $not);
            return $this;
        }
        $cari = collect($values)->map(fn ($v) => (string) $v);
        $id = array_keys(array_filter(self::isi($kolom, $this->query->getConnection()->getName()),
            fn ($isi) => $cari->contains(fn ($c) => self::cocok($isi, '=', $c)) !== $not));
        $this->query->whereIntegerInRaw('users.id', $id, $boolean);

        return $this;
    }

    public function orderBy($column, $direction = 'asc')
    {
        if (!$kolom = self::terkunci($column)) {
            $this->query->orderBy($column, $direction);
            return $this;
        }
        $isi = array_map(mb_strtolower(...), self::isi($kolom, $this->query->getConnection()->getName()));
        asort($isi, SORT_STRING);
        if ($isi) {
            // Kolom kosong di urutan pertama, seperti NULL di MySQL.
            $urut = implode(' ', array_map(fn ($id, $i) => 'when ' . (int) $id . ' then ' . ($i + 1), array_keys($isi), array_keys(array_keys($isi))));
            $this->query->orderByRaw("case users.id {$urut} else 0 end " . (strtolower($direction) === 'desc' ? 'desc' : 'asc'));
        }

        return $this;
    }

    public function orderByDesc($column)
    {
        return $this->orderBy($column, 'desc');
    }
}
