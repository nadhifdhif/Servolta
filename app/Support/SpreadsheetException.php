<?php

namespace App\Support;

use RuntimeException;

/** Berkas tidak bisa dibaca atau tidak sesuai format. Pesannya aman ditampilkan ke pengguna. */
class SpreadsheetException extends RuntimeException {}
