<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptScan extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'receipt_hash',
        'doc_type',
        'receipt_date',
        'items_count',
        'updated_count',
        'created_count',
        'user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items_count' => 'integer',
            'updated_count' => 'integer',
            'created_count' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function makeHash(?string $supplier, ?string $invoiceNumber): ?string
    {
        $normInvoice = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $invoiceNumber))) ?? '';
        if ($normInvoice === '') {
            return null;
        }

        $normSupplier = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $supplier))) ?? '';

        return hash('sha256', $normSupplier.'|'.$normInvoice);
    }
}
