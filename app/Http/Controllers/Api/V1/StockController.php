<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdjustStockRequest;
use App\Http\Resources\ProductResource;
use App\Http\Resources\StockLogResource;
use App\Models\Product;
use App\Models\StockLog;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockController extends Controller
{
    public function __construct(private readonly StockService $stockService) {}

    public function adjust(AdjustStockRequest $request, Product $product): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->stockService->adjust(
            product: $product,
            changeType: $validated['change_type'],
            amount: (int) $validated['amount'],
            note: $validated['note'] ?? null,
            userId: $request->user()->id,
        );

        return response()->json([
            'message' => 'Stok produk berhasil diperbarui.',
            'data' => [
                'product' => new ProductResource($result['product']),
                'stock_log' => new StockLogResource($result['stock_log']),
            ],
        ]);
    }

    public function productLogs(Request $request, Product $product): AnonymousResourceCollection
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $logs = $product->stockLogs()
            ->with('user')
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return StockLogResource::collection($logs);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = StockLog::query()->with(['product', 'user']);

        if ($productId = $request->query('product_id')) {
            $query->where('product_id', (int) $productId);
        }

        $changeTypeParam = $request->query('change_type', '');
        if (is_string($changeTypeParam) && ($changeType = strtoupper(trim($changeTypeParam))) !== '') {
            if (in_array($changeType, ['IN', 'OUT', 'OPNAME'], true)) {
                $query->where('change_type', $changeType);
            }
        }

        $dateFrom = $request->query('date_from');
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $query->whereDate('created_at', '>=', trim($dateFrom));
        }

        $dateTo = $request->query('date_to');
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $query->whereDate('created_at', '<=', trim($dateTo));
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $logs = $query
            ->latest()
            ->paginate($perPage)
            ->withQueryString();

        return StockLogResource::collection($logs);
    }

    public function updateLog(Request $request, StockLog $stockLog): JsonResponse
    {
        $validated = $request->validate([
            'change_type' => ['sometimes', 'string', 'in:IN,OUT'],
            'quantity' => ['sometimes', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($stockLog, $validated) {
            /** @var StockLog $lockedLog */
            $lockedLog = StockLog::query()->lockForUpdate()->findOrFail($stockLog->id);
            $product = Product::query()->lockForUpdate()->find($lockedLog->product_id);

            $newType = $validated['change_type'] ?? $lockedLog->change_type;
            $newQty = isset($validated['quantity'])
                ? (int) $validated['quantity']
                : abs((int) $lockedLog->qty_change);

            $oldSigned = (int) $lockedLog->qty_change;
            $newSigned = $newType === 'OUT' ? -$newQty : ($newType === 'IN' ? $newQty : $oldSigned);
            $delta = $newSigned - $oldSigned;

            if ($product && $delta !== 0) {
                $nextProductQty = (int) $product->qty + $delta;
                if ($nextProductQty < 0) {
                    throw ValidationException::withMessages([
                        'quantity' => ['Perubahan ini membuat stok produk saat ini menjadi negatif.'],
                    ]);
                }
                $product->qty = $nextProductQty;
                $product->save();
            }

            $lockedLog->change_type = $newType;
            $lockedLog->qty_change = $newSigned;
            $lockedLog->qty_after = max(0, (int) $lockedLog->qty_before + $newSigned);
            if (array_key_exists('note', $validated)) {
                $lockedLog->note = $validated['note'];
            }
            $lockedLog->save();

            return [
                'stock_log' => $lockedLog->fresh(['product', 'user']),
                'product' => $product?->fresh(['category']),
            ];
        });

        return response()->json([
            'message' => 'Riwayat stok berhasil diperbarui.',
            'data' => [
                'stock_log' => new StockLogResource($result['stock_log']),
                'product' => $result['product'] ? new ProductResource($result['product']) : null,
            ],
        ]);
    }

    public function destroyLog(StockLog $stockLog): JsonResponse
    {
        $result = DB::transaction(function () use ($stockLog) {
            /** @var StockLog $lockedLog */
            $lockedLog = StockLog::query()->lockForUpdate()->findOrFail($stockLog->id);
            $product = Product::query()->lockForUpdate()->find($lockedLog->product_id);

            if ($product) {
                $product->qty = max(0, (int) $product->qty - (int) $lockedLog->qty_change);
                $product->save();
            }

            $deletedId = $lockedLog->id;
            $lockedLog->delete();

            return [
                'deleted_id' => $deletedId,
                'product' => $product?->fresh(['category']),
            ];
        });

        return response()->json([
            'message' => 'Riwayat stok berhasil dihapus.',
            'data' => [
                'deleted_id' => $result['deleted_id'],
                'product' => $result['product'] ? new ProductResource($result['product']) : null,
            ],
        ]);
    }

    public function restoreLog(int $id): JsonResponse
    {
        $result = DB::transaction(function () use ($id) {
            /** @var StockLog $lockedLog */
            $lockedLog = StockLog::onlyTrashed()->lockForUpdate()->findOrFail($id);
            $product = Product::withTrashed()->lockForUpdate()->find($lockedLog->product_id);

            if ($product) {
                $nextQty = (int) $product->qty + (int) $lockedLog->qty_change;
                if ($nextQty < 0) {
                    throw ValidationException::withMessages([
                        'quantity' => ['Memulihkan riwayat ini akan membuat stok produk menjadi negatif.'],
                    ]);
                }
                $product->qty = $nextQty;
                $product->save();
            }

            $lockedLog->restore();

            return [
                'stock_log' => $lockedLog->fresh(['product', 'user']),
                'product' => $product?->fresh(['category']),
            ];
        });

        return response()->json([
            'message' => 'Riwayat stok berhasil dipulihkan.',
            'data' => [
                'stock_log' => new StockLogResource($result['stock_log']),
                'product' => $result['product'] ? new ProductResource($result['product']) : null,
            ],
        ]);
    }

    public function forceDestroyLog(int $id): JsonResponse
    {
        $log = StockLog::onlyTrashed()->findOrFail($id);
        $log->forceDelete();

        return response()->json([
            'message' => 'Riwayat stok dihapus permanen.',
        ]);
    }
}
