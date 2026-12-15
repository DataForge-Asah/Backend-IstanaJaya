<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ReceiptScan;
use App\Models\StockLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ReceiptStockService
{
    /**
     * Proposed electrical/hardware categories from the receipt scanner workflow.
     * Auto-created only when explicitly selected by an owner during receipt receive.
     *
     * @var array<string, string>
     */
    private const PROPOSED_CATEGORY_CODES = [
        'stop kontak & steker' => 'SKS',
        'kabel' => 'KBL',
        'mcb/pengaman' => 'MCB',
        'lainnya' => 'LN',
    ];

    public function __construct(private readonly StockService $stockService) {}

    /**
     * Receive or deduct matched & new items from a scanned receipt atomically.
     * Supports both IN (pembelian_supplier / luar toko) and OUT (penjualan / dalam toko).
     * Respects UMKM privacy rules: never stores supplier names or purchase prices.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     direction: string,
     *     doc_type: string,
     *     updated: int,
     *     created: int,
     *     total: int,
     *     total_qty: int,
     *     products: Collection<int, Product>
     * }
     */
    public function receive(array $payload, int $userId): array
    {
        $direction = strtoupper((string) ($payload['direction'] ?? '')) === 'OUT'
            || ($payload['doc_type'] ?? '') === 'penjualan'
            ? 'OUT'
            : 'IN';
        $docType = $direction === 'OUT' ? 'penjualan' : 'pembelian_supplier';

        $supplier = isset($payload['supplier']) ? (string) $payload['supplier'] : null;
        $invoiceNumber = isset($payload['invoice_number']) ? (string) $payload['invoice_number'] : null;
        $receiptDate = isset($payload['date']) ? mb_substr(trim((string) $payload['date']), 0, 30) : null;
        $force = (bool) ($payload['force'] ?? false);
        $lines = $payload['lines'] ?? [];

        $receiptHash = ReceiptScan::makeHash($supplier, $invoiceNumber);

        return DB::transaction(function () use (
            $lines,
            $direction,
            $docType,
            $receiptHash,
            $receiptDate,
            $invoiceNumber,
            $force,
            $userId,
        ): array {
            if ($receiptHash !== null && ! $force) {
                $alreadyExists = ReceiptScan::query()
                    ->where('receipt_hash', $receiptHash)
                    ->exists();

                if ($alreadyExists) {
                    throw new RuntimeException(
                        'Faktur atau struk dengan nomor ini sudah pernah diproses ke stok.',
                        409
                    );
                }
            }

            $updatedCount = 0;
            $createdCount = 0;
            $totalQty = 0;
            $touchedProductIds = [];
            $nextCodeNumber = null;

            $cleanInvoice = trim((string) $invoiceNumber);
            $noteSuffix = $cleanInvoice !== '' ? " (Faktur {$cleanInvoice})" : '';

            foreach ($lines as $index => $line) {
                $action = (string) ($line['action'] ?? '');
                $qty = (int) ($line['qty'] ?? 0);
                $totalQty += $qty;

                if ($action === 'match') {
                    $rawCode = trim((string) ($line['kode'] ?? ''));
                    $paddedCode = strlen($rawCode) < 8 ? str_pad($rawCode, 8, '0', STR_PAD_LEFT) : $rawCode;

                    $product = Product::query()
                        ->where('kode_barang', $paddedCode)
                        ->orWhere('kode_barang', $rawCode)
                        ->lockForUpdate()
                        ->first();

                    if (! $product) {
                        throw ValidationException::withMessages([
                            "lines.{$index}.kode" => ["Produk dengan kode {$rawCode} tidak ditemukan di database."],
                        ]);
                    }

                    $note = $direction === 'OUT'
                        ? "Stok keluar dari struk toko{$noteSuffix}"
                        : "Stok masuk dari scan faktur{$noteSuffix}";

                    $result = $this->stockService->adjust(
                        product: $product,
                        changeType: $direction,
                        amount: $qty,
                        note: $note,
                        userId: $userId,
                    );

                    $updatedCount++;
                    $touchedProductIds[] = $result['product']->id;

                    continue;
                }

                if ($direction === 'OUT') {
                    throw ValidationException::withMessages([
                        "lines.{$index}.action" => ['Barang baru hanya dapat ditambahkan dari struk luar toko (barang masuk).'],
                    ]);
                }

                // action === 'new' (hanya untuk IN / dari luar toko)
                $category = $this->resolveCategory($line, $index);

                if ($nextCodeNumber === null) {
                    $nextCodeNumber = $this->findStartingCodeNumber();
                }

                do {
                    $candidateCode = str_pad((string) $nextCodeNumber, 8, '0', STR_PAD_LEFT);
                    $nextCodeNumber++;
                } while (Product::query()->where('kode_barang', $candidateCode)->exists());

                $unitRaw = trim((string) ($line['unit'] ?? 'pcs'));
                $satuan = $unitRaw !== '' ? mb_substr(strtolower($unitRaw), 0, 30) : 'pcs';

                $product = Product::query()->create([
                    'kode_barang' => $candidateCode,
                    'nama_barang' => preg_replace('/\s+/', ' ', trim((string) $line['name'])) ?? trim((string) $line['name']),
                    'category_id' => $category->id,
                    'harga' => max(0, (int) ($line['selling_price'] ?? 0)),
                    'qty' => $qty,
                    'satuan' => $satuan,
                    'min_stock' => 5,
                    'lokasi_rak' => isset($line['lokasi_rak']) && trim((string) $line['lokasi_rak']) !== ''
                        ? trim((string) $line['lokasi_rak'])
                        : null,
                    'deskripsi' => isset($line['deskripsi']) && trim((string) $line['deskripsi']) !== ''
                        ? trim((string) $line['deskripsi'])
                        : null,
                    'is_active' => true,
                ]);

                StockLog::query()->create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'change_type' => 'IN',
                    'qty_before' => 0,
                    'qty_change' => $qty,
                    'qty_after' => $qty,
                    'note' => "Barang baru dari scan faktur{$noteSuffix}",
                ]);

                $createdCount++;
                $touchedProductIds[] = $product->id;
            }

            if ($receiptHash !== null) {
                ReceiptScan::query()->create([
                    'receipt_hash' => $receiptHash,
                    'doc_type' => $docType,
                    'receipt_date' => $receiptDate ?: null,
                    'items_count' => count($lines),
                    'updated_count' => $updatedCount,
                    'created_count' => $createdCount,
                    'user_id' => $userId,
                ]);
            }

            $products = $touchedProductIds === []
                ? collect()
                : Product::query()
                    ->with('category')
                    ->whereIn('id', array_values(array_unique($touchedProductIds)))
                    ->get();

            return [
                'direction' => $direction,
                'doc_type' => $docType,
                'updated' => $updatedCount,
                'created' => $createdCount,
                'total' => count($lines),
                'total_qty' => $totalQty,
                'products' => $products,
            ];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolveCategory(array $line, int $index): Category
    {
        if (! empty($line['category_id'])) {
            $category = Category::query()->find((int) $line['category_id']);
            if ($category) {
                return $category;
            }
        }

        $categoryName = trim((string) ($line['category'] ?? ''));
        if ($categoryName === '') {
            throw ValidationException::withMessages([
                "lines.{$index}.category" => ['Kategori wajib dipilih untuk barang baru.'],
            ]);
        }

        $lower = mb_strtolower($categoryName);
        $existing = Category::query()
            ->whereRaw('LOWER(name) = ?', [$lower])
            ->orWhereRaw('LOWER(code) = ?', [$lower])
            ->first();

        if ($existing) {
            return $existing;
        }

        if (isset(self::PROPOSED_CATEGORY_CODES[$lower])) {
            $baseCode = self::PROPOSED_CATEGORY_CODES[$lower];
            $code = $baseCode;
            $suffix = 1;
            while (Category::query()->where('code', $code)->exists()) {
                $code = mb_substr($baseCode, 0, 8).$suffix;
                $suffix++;
            }

            return Category::query()->create([
                'code' => $code,
                'name' => $categoryName,
            ]);
        }

        throw ValidationException::withMessages([
            "lines.{$index}.category" => ["Kategori '{$categoryName}' belum terdaftar di master kategori."],
        ]);
    }

    private function findStartingCodeNumber(): int
    {
        $maxNumeric = 9000;

        $codes = Product::query()->pluck('kode_barang');
        foreach ($codes as $code) {
            if (preg_match('/^\d{1,8}$/', (string) $code)) {
                $val = (int) $code;
                if ($val > $maxNumeric && $val < 99999000) {
                    $maxNumeric = $val;
                }
            }
        }

        return $maxNumeric + 1;
    }
}
