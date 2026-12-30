<?php

namespace App\Support;

use App\Casts\Rahasia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Kueri model yang tetap bisa mencari & mengurutkan kolom ber-cast Rahasia: where('email', ...),
 * where('nama', 'like', ...), dan orderBy('name') diterjemahkan menjadi daftar id.
 * Pasang lewat trait App\Models\Concerns\BisaDicariTerenkripsi.
 *
 * shortcut: membuka satu kolom untuk seluruh tabel di setiap syarat; cukup untuk ribuan baris.
 * Tidak berlaku untuk DB::table(...), toBase(), dan whereRaw: ketiganya melihat teks terenkripsi.
 */
class KueriTerenkripsi extends Builder
{
    /** Nama kolom tanpa awalan tabel bila kolom itu terenkripsi di model, selain itu null. */
    public static function kolomTerkunci(Model $model, mixed $kolom): ?string
    {
        if (!is_string($kolom)) {
            return null;
        }
        $awalan = $model->getTable() . '.';
        $kolom = str_starts_with($kolom, $awalan) ? substr($kolom, strlen($awalan)) : $kolom;

        return str_starts_with((string) ($model->getCasts()[$kolom] ?? ''), Rahasia::class) ? $kolom : null;
    }

    /** @return array<int, string> id => isi asli kolom */
    public static function isi(string $tabel, string $kolom, ?string $koneksi = null): array
    {
        return DB::connection($koneksi)->table($tabel)->whereNotNull($kolom)->pluck($kolom, 'id')
            ->map(fn ($v) => (string) Rahasia::buka($v))->all();
    }

    private function isiKolom(string $kolom): array
    {
        return self::isi($this->model->getTable(), $kolom, $this->query->getConnection()->getName());
    }

    private function kolomId(): string
    {
        return $this->model->getTable() . '.id';
    }

    /** Pembaruan massal (Model::where(...)->update([...])) tidak melewati cast; jangan sampai menulis teks biasa. */
    public function update(array $values)
    {
        foreach ($values as $k => $v) {
            if (($kolom = self::kolomTerkunci($this->model, $k)) && !Rahasia::terkunci($v)) {
                $values[$k] = $this->model->newInstance()->forceFill([$kolom => $v])->getAttributes()[$kolom];
            }
        }

        return parent::update($values);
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
        if (!$kolom = self::kolomTerkunci($this->model, $column)) {
            return parent::where(...func_get_args());
        }
        [$value, $operator] = $this->query->prepareValueAndOperator($value, $operator, func_num_args() === 2);
        if ($value === null) {
            return parent::where($column, $operator, $value, $boolean); // IS NULL / IS NOT NULL
        }
        $operator = ['<>' => '!='][$operator] ?? strtolower((string) $operator);
        if (!in_array($operator, ['=', '!=', 'like', 'not like'], true)) {
            throw new \InvalidArgumentException("Kolom {$this->model->getTable()}.{$kolom} terenkripsi, tidak bisa memakai operator {$operator}.");
        }
        $id = array_keys(array_filter($this->isiKolom($kolom), fn ($isi) => self::cocok($isi, $operator, (string) $value)));
        $this->query->whereIntegerInRaw($this->kolomId(), $id, $boolean);

        return $this;
    }

    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if (!$kolom = self::kolomTerkunci($this->model, $column)) {
            $this->query->whereIn($column, $values, $boolean, $not);
            return $this;
        }
        $cari = collect($values)->map(fn ($v) => (string) $v);
        $id = array_keys(array_filter($this->isiKolom($kolom),
            fn ($isi) => $cari->contains(fn ($c) => self::cocok($isi, '=', $c)) !== $not));
        $this->query->whereIntegerInRaw($this->kolomId(), $id, $boolean);

        return $this;
    }

    public function orderBy($column, $direction = 'asc')
    {
        if (!$kolom = self::kolomTerkunci($this->model, $column)) {
            $this->query->orderBy($column, $direction);
            return $this;
        }
        $isi = array_map(mb_strtolower(...), $this->isiKolom($kolom));
        asort($isi, SORT_STRING);
        if ($isi) {
            // Kolom kosong di urutan pertama, seperti NULL di MySQL.
            $urut = implode(' ', array_map(fn ($id, $i) => 'when ' . (int) $id . ' then ' . ($i + 1), array_keys($isi), array_keys(array_keys($isi))));
            $this->query->orderByRaw("case {$this->kolomId()} {$urut} else 0 end " . (strtolower($direction) === 'desc' ? 'desc' : 'asc'));
        }

        return $this;
    }

    public function orderByDesc($column)
    {
        return $this->orderBy($column, 'desc');
    }
}
