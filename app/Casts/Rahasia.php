<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Kolom database terenkripsi (APP_KEY). Data lama yang masih teks biasa tetap terbaca sampai
 * dikonversi dengan perintah data:enkripsi.
 *
 * Bentuk: Rahasia (teks), Rahasia:tanggal (Carbon), Rahasia:tanggal-teks ("Y-m-d"), Rahasia:array.
 */
class Rahasia implements CastsAttributes, ComparesCastableAttributes, SerializesCastableAttributes
{
    /** Awal semua teks buatan Crypt: base64 dari {"iv":" */
    private const TANDA = 'eyJpdiI6';

    public bool $withoutObjectCaching = true;

    public function __construct(private string $bentuk = 'teks') {}

    public static function terkunci(mixed $nilai): bool
    {
        return is_string($nilai) && str_starts_with($nilai, self::TANDA);
    }

    /** Isi asli dari nilai mentah kolom. Gagal membuka (APP_KEY salah) = exception, bukan kosong, supaya data tidak tertimpa. */
    public static function buka(mixed $nilai): mixed
    {
        return self::terkunci($nilai) ? Crypt::decryptString($nilai) : $nilai;
    }

    public static function kunci(mixed $nilai): ?string
    {
        return $nilai === null || $nilai === '' ? $nilai : Crypt::encryptString((string) $nilai);
    }

    /**
     * Id baris yang isi kolomnya cocok. Kolom terenkripsi tidak bisa dicari lewat SQL.
     * shortcut: membuka semua baris satu per satu, cukup untuk ribuan baris; pakai kolom hash bila sudah puluhan ribu.
     *
     * @param callable(string): bool $cocok
     * @return list<int>
     */
    public static function idCocok(Builder $query, string $kolom, callable $cocok): array
    {
        $kunci = $query->getModel()->getKeyName();
        $id = [];
        foreach ((clone $query)->whereNotNull($kolom)->toBase()->select([$kunci, $kolom])->cursor() as $b) {
            if ($cocok((string) self::buka($b->{$kolom}))) {
                $id[] = (int) $b->{$kunci};
            }
        }
        return $id;
    }

    /** Seperti LIKE %cari%, tidak membedakan huruf besar/kecil. */
    public static function idMemuat(Builder $query, string $kolom, string $cari): array
    {
        return $cari === '' ? [] : self::idCocok($query, $kolom, fn ($isi) => mb_stripos($isi, $cari) !== false);
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        $isi = self::buka($value);
        if ($isi === null || $isi === '') {
            return $this->bentuk === 'teks' ? $isi : null;
        }
        return match ($this->bentuk) {
            'tanggal' => Carbon::parse($isi)->startOfDay(),
            'tanggal-teks' => Carbon::parse($isi)->format('Y-m-d'),
            'array' => json_decode($isi, true),
            default => $isi,
        };
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || ($value === '' && $this->bentuk !== 'teks')) {
            return null;
        }
        return self::kunci(match ($this->bentuk) {
            'tanggal', 'tanggal-teks' => Carbon::parse($value)->format('Y-m-d'),
            'array' => json_encode($value),
            default => $value,
        });
    }

    /** Nilai sama yang dikunci ulang menghasilkan teks berbeda; bandingkan isinya supaya tidak dianggap berubah. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        $isi = function (mixed $mentah) use ($model, $key) {
            $nilai = $this->get($model, $key, $mentah, []);

            return $nilai instanceof \DateTimeInterface ? $nilai->format('Y-m-d') : $nilai;
        };

        return $isi($firstValue) === $isi($secondValue);
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        // Laravel sudah mengubah Carbon ke jam UTC sebelum sampai di sini, sehingga tanggalnya mundur sehari.
        return $this->bentuk === 'tanggal' ? $this->get($model, $key, $attributes[$key] ?? null, [])?->format('Y-m-d') : $value;
    }
}
