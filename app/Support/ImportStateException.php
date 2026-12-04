<?php

namespace App\Support;

use RuntimeException;

/** Aksi impor tidak bisa dilakukan pada keadaan batch sekarang (sudah disimpan, kedaluwarsa, belum ada pilihan). */
class ImportStateException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
