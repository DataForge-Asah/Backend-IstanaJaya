<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReceiveReceiptStockRequest;
use App\Http\Resources\ProductResource;
use App\Models\ReceiptScan;
use App\Services\ReceiptStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ReceiptController extends Controller
{
    public function __construct(private readonly ReceiptStockService $receiptStockService) {}

    public function exists(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier' => ['nullable', 'string', 'max:150'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
        ]);

        $hash = ReceiptScan::makeHash(
            $validated['supplier'] ?? null,
            $validated['invoice_number'] ?? null,
        );

        $exists = $hash !== null && ReceiptScan::query()
            ->where('receipt_hash', $hash)
            ->exists();

        return response()->json([
            'data' => [
                'exists' => $exists,
            ],
        ]);
    }

    public function receive(ReceiveReceiptStockRequest $request): JsonResponse
    {
        try {
            $result = $this->receiptStockService->receive(
                payload: $request->validated(),
                userId: $request->user()->id,
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() === 409) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'code' => 'DUPLICATE_RECEIPT',
                ], 409);
            }

            throw $e;
        }

        $message = $result['direction'] === 'OUT'
            ? sprintf(
                'Stok keluar tersimpan: %d barang dikurangi stoknya (total -%d unit).',
                $result['updated'],
                $result['total_qty'],
            )
            : sprintf(
                'Stok masuk tersimpan: %d barang ditambah stoknya, %d barang baru dibuat (total +%d unit).',
                $result['updated'],
                $result['created'],
                $result['total_qty'],
            );

        return response()->json([
            'message' => $message,
            'data' => [
                'direction' => $result['direction'],
                'doc_type' => $result['doc_type'],
                'updated' => $result['updated'],
                'created' => $result['created'],
                'total' => $result['total'],
                'total_qty' => $result['total_qty'],
                'products' => ProductResource::collection($result['products']),
            ],
        ]);
    }
}
