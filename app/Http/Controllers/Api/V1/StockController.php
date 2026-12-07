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
}
