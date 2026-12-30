<?php

namespace App\Models\Concerns;

use App\Support\KueriTerenkripsi;

/** where/orderBy pada kolom ber-cast Rahasia tetap berfungsi. */
trait BisaDicariTerenkripsi
{
    public function newEloquentBuilder($query)
    {
        return new KueriTerenkripsi($query);
    }
}
