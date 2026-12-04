<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Product::query()->with('category');

        $isActiveParam = $request->query('is_active', 'true');
        if ($isActiveParam !== 'all') {
            $isActive = filter_var($isActiveParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $query->where('is_active', $isActive ?? true);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('nama_barang', 'like', "%{$search}%")
                    ->orWhere('kode_barang', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%")
                    ->orWhere('lokasi_rak', 'like', "%{$search}%");
            });
        }

        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', (int) $categoryId);
        }

        if ($categoryCode = trim((string) $request->query('category_code', ''))) {
            $query->whereHas('category', fn ($q) => $q->where('code', strtoupper($categoryCode)));
        }

        if ($dept = trim((string) $request->query('dept', ''))) {
            $query->where('dept', strtoupper($dept));
        }

        if ($request->filled('needs_stock_check')) {
            $needsCheck = filter_var($request->query('needs_stock_check'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($needsCheck !== null) {
                $query->where('needs_stock_check', $needsCheck);
            }
        }

        if ($status = strtoupper(trim((string) $request->query('status', '')))) {
            if ($status === 'HABIS') {
                $query->where('qty', 0);
            } elseif ($status === 'MENIPIS') {
                $query->where('qty', '>', 0)->whereColumn('qty', '<=', 'min_stock');
            } elseif ($status === 'AMAN') {
                $query->whereColumn('qty', '>', 'min_stock');
            }
        }

        $allowedSort = ['nama_barang', 'kode_barang', 'harga', 'qty', 'updated_at', 'created_at'];
        $sortBy = in_array($request->query('sort_by'), $allowedSort, true)
            ? (string) $request->query('sort_by')
            : 'nama_barang';
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $products = $query
            ->orderBy($sortBy, $sortDir)
            ->paginate($perPage)
            ->withQueryString();

        return ProductResource::collection($products);
    }


    /**
     * Import products from an Excel workbook parsed by the frontend.
     * Existing products are matched by their 8-digit product code.
     * Stock differences are recorded as OPNAME entries for audit history.
     */
    public function import(Request $request): JsonResponse
    {
        if ($request->user()?->role !== 'owner' || ! $request->user()?->is_active) {
            abort(403, 'Hanya akun pemilik toko yang dapat menyinkronkan file Excel.');
        }

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.kode_barang' => ['required', 'string', 'max:8'],
            'rows.*.nama_barang' => ['required', 'string', 'max:150'],
            'rows.*.kategori' => ['required', 'string', 'max:100'],
            'rows.*.harga' => ['required', 'integer', 'min:0'],
            'rows.*.qty' => ['required', 'integer', 'min:0'],
            'rows.*.dept' => ['nullable', 'string', 'max:10'],
            'rows.*.barcode' => ['nullable', 'string', 'max:30'],
            'rows.*.qty_asli' => ['nullable', 'integer'],
            'rows.*.satuan' => ['nullable', 'string', 'max:30'],
            'rows.*.min_stock' => ['nullable', 'integer', 'min:0'],
            'rows.*.lokasi_rak' => ['nullable', 'string', 'max:50'],
            'rows.*.deskripsi' => ['nullable', 'string'],
            'rows.*.needs_stock_check' => ['nullable', 'boolean'],
            'rows.*.is_active' => ['nullable', 'boolean'],
        ]);

        $rows = $validated['rows'];
        $categoryMap = Category::query()->get()->keyBy(
            fn (Category $category): string => mb_strtolower(trim($category->name))
        );

        $seenCodes = [];
        $seenBarcodes = [];

        foreach ($rows as $index => &$row) {
            $rawCode = trim((string) $row['kode_barang']);
            $code = strlen($rawCode) < 8 ? str_pad($rawCode, 8, '0', STR_PAD_LEFT) : $rawCode;

            if (strlen($code) !== 8) {
                throw ValidationException::withMessages([
                    "rows.{$index}.kode_barang" => ['Kode barang harus terdiri dari maksimal 8 digit.'],
                ]);
            }

            if (isset($seenCodes[$code])) {
                throw ValidationException::withMessages([
                    "rows.{$index}.kode_barang" => ["Kode barang {$code} muncul lebih dari satu kali di file."],
                ]);
            }
            $seenCodes[$code] = true;

            $categoryName = mb_strtolower(trim((string) $row['kategori']));
            $category = $categoryMap->get($categoryName);
            if (! $category) {
                throw ValidationException::withMessages([
                    "rows.{$index}.kategori" => ["Kategori '{$row['kategori']}' belum terdaftar di website. Tambahkan kategori tersebut terlebih dahulu."],
                ]);
            }

            $barcode = trim((string) ($row['barcode'] ?? ''));
            $barcode = $barcode === '' ? null : $barcode;

            if ($barcode !== null) {
                if (isset($seenBarcodes[$barcode])) {
                    throw ValidationException::withMessages([
                        "rows.{$index}.barcode" => ["Barcode {$barcode} muncul lebih dari satu kali di file."],
                    ]);
                }
                $seenBarcodes[$barcode] = true;

                $barcodeOwner = Product::query()
                    ->where('barcode', $barcode)
                    ->where('kode_barang', '!=', $code)
                    ->exists();

                if ($barcodeOwner) {
                    throw ValidationException::withMessages([
                        "rows.{$index}.barcode" => ["Barcode {$barcode} sudah digunakan oleh produk lain."],
                    ]);
                }
            }

            $row['kode_barang'] = $code;
            $row['category_id'] = $category->id;
            $row['barcode'] = $barcode;
        }
        unset($row);

        $userId = $request->user()?->id;

        $counts = DB::transaction(function () use ($rows, $userId): array {
            $created = 0;
            $updated = 0;
            $unchanged = 0;

            foreach ($rows as $row) {
                $product = Product::query()
                    ->where('kode_barang', $row['kode_barang'])
                    ->lockForUpdate()
                    ->first();

                $isNew = $product === null;
                $qtyBefore = $product?->qty ?? 0;
                $qtyAfter = (int) $row['qty'];

                $attributes = [
                    'nama_barang' => trim($row['nama_barang']),
                    'category_id' => $row['category_id'],
                    'dept' => trim((string) ($row['dept'] ?? '')) ?: null,
                    'barcode' => $row['barcode'],
                    'harga' => (int) $row['harga'],
                    'qty' => $qtyAfter,
                    'qty_asli' => $row['qty_asli'] ?? $product?->qty_asli,
                    'needs_stock_check' => (bool) ($row['needs_stock_check'] ?? false),
                    'satuan' => trim((string) ($row['satuan'] ?? $product?->satuan ?? 'pcs')) ?: ($product?->satuan ?? 'pcs'),
                    'min_stock' => (int) ($row['min_stock'] ?? $product?->min_stock ?? 5),
                    'lokasi_rak' => array_key_exists('lokasi_rak', $row)
                        ? ($row['lokasi_rak'] === null ? $product?->lokasi_rak : (trim((string) $row['lokasi_rak']) ?: null))
                        : $product?->lokasi_rak,
                    'deskripsi' => array_key_exists('deskripsi', $row)
                        ? ($row['deskripsi'] === null ? $product?->deskripsi : (trim((string) $row['deskripsi']) ?: null))
                        : $product?->deskripsi,
                    'is_active' => (bool) ($row['is_active'] ?? $product?->is_active ?? true),
                ];

                if ($isNew) {
                    $product = Product::query()->create([
                        'kode_barang' => $row['kode_barang'],
                        ...$attributes,
                    ]);
                    $created++;

                    if ($qtyAfter > 0) {
                        StockLog::query()->create([
                            'product_id' => $product->id,
                            'user_id' => $userId,
                            'change_type' => 'IN',
                            'qty_before' => 0,
                            'qty_change' => $qtyAfter,
                            'qty_after' => $qtyAfter,
                            'note' => 'Stok awal melalui impor Excel',
                        ]);
                    }
                } else {
                    $product->fill($attributes);
                    if ($product->isDirty()) {
                        $product->save();
                        $updated++;
                    } else {
                        $unchanged++;
                    }

                    if ($qtyBefore !== $qtyAfter) {
                        StockLog::query()->create([
                            'product_id' => $product->id,
                            'user_id' => $userId,
                            'change_type' => 'OPNAME',
                            'qty_before' => $qtyBefore,
                            'qty_change' => $qtyAfter - $qtyBefore,
                            'qty_after' => $qtyAfter,
                            'note' => 'Penyesuaian stok melalui sinkronisasi Excel',
                        ]);
                    }
                }
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'unchanged' => $unchanged,
                'total' => count($rows),
            ];
        });

        return response()->json([
            'message' => 'Sinkronisasi Excel berhasil diterapkan ke inventaris website.',
            'data' => $counts,
        ]);
    }

    public function lookup(Request $request): JsonResponse|ProductResource
    {
        $code = trim((string) $request->query('code', $request->query('barcode', $request->query('kode_barang', ''))));

        if ($code === '') {
            return response()->json([
                'message' => 'Parameter code, barcode, atau kode_barang wajib diisi.',
            ], 422);
        }

        $paddedCode = strlen($code) < 8 ? str_pad($code, 8, '0', STR_PAD_LEFT) : $code;

        $product = Product::query()
            ->with('category')
            ->where('barcode', $code)
            ->orWhere('kode_barang', $code)
            ->orWhere('kode_barang', $paddedCode)
            ->first();

        if (! $product) {
            return response()->json([
                'message' => 'Produk tidak ditemukan.',
            ], 404);
        }

        return new ProductResource($product);
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $userId = $request->user('sanctum')?->id;

        $product = DB::transaction(function () use ($validated, $userId): Product {
            $product = Product::query()->create([
                'kode_barang' => $validated['kode_barang'],
                'nama_barang' => $validated['nama_barang'],
                'category_id' => $validated['category_id'],
                'dept' => $validated['dept'] ?? null,
                'barcode' => $validated['barcode'] ?? null,
                'harga' => $validated['harga'],
                'qty' => $validated['qty'] ?? 0,
                'satuan' => $validated['satuan'] ?? 'pcs',
                'min_stock' => $validated['min_stock'] ?? 5,
                'lokasi_rak' => $validated['lokasi_rak'] ?? null,
                'deskripsi' => $validated['deskripsi'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            if ($product->qty > 0) {
                StockLog::query()->create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'change_type' => 'IN',
                    'qty_before' => 0,
                    'qty_change' => $product->qty,
                    'qty_after' => $product->qty,
                    'note' => 'Stok awal saat penambahan produk baru',
                ]);
            }

            return $product->load('category');
        });

        return (new ProductResource($product))
            ->additional(['message' => 'Produk berhasil ditambahkan.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Product $product): ProductResource
    {
        $product->load([
            'category',
            'stockLogs' => fn ($q) => $q->with('user')->latest()->limit(20),
            'aiLogs' => fn ($q) => $q->latest()->limit(10),
        ]);

        return new ProductResource($product);
    }

    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        $product->update($request->validated());

        return (new ProductResource($product->fresh()->load('category')))
            ->additional(['message' => 'Data produk berhasil diperbarui.']);
    }

    public function destroy(Product $product): JsonResponse
    {
        $product->update(['is_active' => false]);

        return response()->json([
            'message' => 'Produk berhasil dinonaktifkan.',
            'data' => new ProductResource($product->fresh()->load('category')),
        ]);
    }
}
