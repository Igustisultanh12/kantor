<?php

namespace App\Services;

/** Kesalahan penyimpanan yang pesannya aman ditampilkan ke pengguna / klien API (kuota, berkas ditolak, dll.). */
class StorageException extends \RuntimeException
{
}
