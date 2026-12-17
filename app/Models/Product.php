<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory;
    use MassPrunable;
    use SoftDeletes;

    public const int TRASH_RETENTION_DAYS = 30;

    public const int MAX_INT_VALUE = 2147483647;

    public const int MIN_SIGNED_INT_VALUE = -2147483648;

    public const int MAX_DESCRIPTION_LENGTH = 65535;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kode_barang',
        'nama_barang',
        'category_id',
        'dept',
        'barcode',
        'harga',
        'qty',
        'qty_asli',
        'needs_stock_check',
        'satuan',
        'min_stock',
        'lokasi_rak',
        'deskripsi',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'harga' => 'integer',
            'qty' => 'integer',
            'qty_asli' => 'integer',
            'needs_stock_check' => 'boolean',
            'min_stock' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function prunable(): Builder
    {
        return static::onlyTrashed()->where('deleted_at', '<=', now()->subDays(self::TRASH_RETENTION_DAYS));
    }

    public function stockLogs(): HasMany
    {
        return $this->hasMany(StockLog::class);
    }

    public function aiLogs(): HasMany
    {
        return $this->hasMany(AiLog::class);
    }
}
