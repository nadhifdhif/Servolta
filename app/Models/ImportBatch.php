<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Satu berkas impor (saat ini hanya jenis `sku`). */
class ImportBatch extends Model
{
    use Prunable;

    public const PREVIEW = 'preview';

    public const COMMITTED = 'committed';

    public const DISCARDED = 'discarded';

    protected $guarded = [];

    /** @var array{counts: array<string, int>, selected: array<string, int>, warnings: int}|null */
    private ?array $summaryCache = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => 'array', 'committed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    /** Dibersihkan otomatis lewat `php artisan model:prune` (lihat docs/IMPORT.md). Baris ikut terhapus (foreign key). */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(30));
    }

    public function isPreview(): bool
    {
        return $this->status === self::PREVIEW;
    }

    public function expiresAt(): \Illuminate\Support\Carbon
    {
        return $this->created_at->copy()->addHours((int) config('servolta.import_preview_hours', 24));
    }

    public function isExpired(): bool
    {
        return $this->isPreview() && $this->expiresAt()->isPast();
    }

    /**
     * Hitungan per status, jumlah yang dipilih, dan jumlah baris berperingatan (satu kali query).
     *
     * @return array{counts: array<string, int>, selected: array<string, int>, warnings: int}
     */
    public function summary(bool $fresh = false): array
    {
        if ($this->summaryCache !== null && ! $fresh) {
            return $this->summaryCache;
        }

        $summary = [
            'counts' => ['new' => 0, 'same' => 0, 'changed' => 0, 'problem' => 0],
            'selected' => ['new' => 0, 'changed' => 0],
            'warnings' => 0,
        ];

        $rows = ImportRow::query()
            ->where('import_batch_id', $this->id)
            ->selectRaw('status, count(*) as total')
            ->selectRaw('sum(case when selected then 1 else 0 end) as picked')
            ->selectRaw('sum(case when warning is not null then 1 else 0 end) as warned')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $summary['counts'][$row->status] = (int) $row->total;
            if (isset($summary['selected'][$row->status])) {
                $summary['selected'][$row->status] = (int) $row->picked;
            }
            $summary['warnings'] += (int) $row->warned;
        }

        return $this->summaryCache = $summary;
    }
}
