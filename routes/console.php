<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pembersihan harian (butuh cron: * * * * * cd /jalur/proyek && php artisan schedule:run >> /dev/null 2>&1).
// Token login yang sudah kedaluwarsa lebih dari 24 jam dihapus, dan pratinjau impor SKU yang sudah lewat 30 hari.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('model:prune')->daily();
