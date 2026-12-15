<?php

namespace App\Services;

use App\Models\AiLog;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AiIntegrationService
{
    /**
     * Get AI Service configuration.
     *
     * @return array{base_url: string, timeout: int}
     */
    private function getAiConfiguration(): array
    {
        $baseUrl = rtrim(
            (string) config('services.ai_service.url', ''),
            '/'
        );

        $timeout = min(
            120,
            max(
                5,
                (int) config('services.ai_service.timeout', 120)
            )
        );

        if ($baseUrl === '') {
            throw new RuntimeException(
                'Layanan AI belum dikonfigurasi.',
                503
            );
        }

        return [
            'base_url' => $baseUrl,
            'timeout' => $timeout,
        ];
    }

    /**
     * Give PHP enough execution time for an AI request.
     *
     * The PHP limit must be longer than the Laravel HTTP timeout,
     * otherwise PHP may terminate the request before Laravel receives
     * the AI Service response.
     */
    private function extendExecutionTime(int $httpTimeout): void
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(min(180, $httpTimeout + 30));
        }
    }

    /**
     * Handle unsuccessful upstream AI responses safely without leaking internals.
     */
    private function handleAiResponseError(Response $response, string $operation): never
    {
        $status = $response->status();
        $detail = $response->json('detail');

        Log::error('Upstream AI service returned an error response.', [
            'operation' => $operation,
            'status' => $status,
            'detail' => $detail,
        ]);

        $exceptionCode = in_array($status, [429, 503, 504], true)
            ? 503
            : 502;

        throw new RuntimeException(
            'Terjadi kesalahan saat memproses permintaan pada layanan AI. Silakan coba lagi nanti.',
            $exceptionCode
        );
    }

    /**
     * Classification using Revania's seven-category ML model.
     *
     * @return array{
     *     predicted_category: string,
     *     matched_category: Category|null,
     *     confidence_score: float|null,
     *     model_name: string|null,
     *     ai_log: AiLog
     * }
     */
    public function classify(
        string $namaBarang,
        ?int $productId = null
    ): array {
        $config = $this->getAiConfiguration();

        $namaBarang = trim($namaBarang);

        if ($namaBarang === '') {
            throw new RuntimeException(
                'Nama barang tidak boleh kosong.',
                422
            );
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout($config['timeout'])
                ->acceptJson()
                ->post(
                    $config['base_url'].'/classify',
                    [
                        'nama_barang' => $namaBarang,
                    ]
                );
        } catch (ConnectionException $e) {
            Log::error('Failed to connect to upstream AI service.', [
                'operation' => 'classify',
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'Layanan AI sedang tidak dapat dihubungi. Silakan coba lagi beberapa saat lagi.',
                503,
                $e
            );
        }

        if ($response->failed()) {
            $this->handleAiResponseError($response, 'classify');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                'Respons klasifikasi AI tidak valid.',
                502
            );
        }

        $predictedCategory = mb_substr(trim((string) (
            $data['predicted_category']
            ?? $data['category']
            ?? $data['kategori']
            ?? $data['label']
            ?? ''
        )), 0, Product::MAX_DESCRIPTION_LENGTH);

        if ($predictedCategory === '') {
            throw new RuntimeException(
                'Respons AI tidak berisi hasil prediksi kategori.',
                502
            );
        }

        $confidenceRaw = $data['confidence_score']
            ?? $data['confidence']
            ?? null;

        $confidenceScore = $confidenceRaw !== null
            ? round(min(1.0, max(0.0, (float) $confidenceRaw)), 4)
            : null;

        $modelName = isset($data['model_name']) || isset($data['model'])
            ? mb_substr((string) ($data['model_name'] ?? $data['model']), 0, 100)
            : null;

        // Match prediction with Laravel category database.
        $matchedCategory = Category::query()
            ->whereRaw(
                'LOWER(name) = ?',
                [mb_strtolower($predictedCategory)]
            )
            ->orWhereRaw(
                'LOWER(code) = ?',
                [mb_strtolower($predictedCategory)]
            )
            ->first();

        // Save classification result.
        $aiLog = AiLog::query()->create([
            'product_id' => $productId,
            'ai_type' => 'CLASSIFICATION',
            'input_text' => $namaBarang,
            'output_result' => $predictedCategory,
            'confidence_score' => $confidenceScore,
            'model_name' => $modelName,
        ]);

        return [
            'predicted_category' => $predictedCategory,
            'matched_category' => $matchedCategory,
            'confidence_score' => $confidenceScore,
            'model_name' => $modelName,
            'ai_log' => $aiLog->load('product'),
        ];
    }

    /**
     * Generate product description using Nadia's Gemini AI.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     deskripsi: string,
     *     model_name: string|null,
     *     applied_to_product: bool,
     *     ai_log: AiLog
     * }
     */
    public function generateDescription(
        array $payload,
        ?int $productId = null,
        bool $applyToProduct = false,
    ): array {
        $config = $this->getAiConfiguration();

        // PHP must not stop this request before the HTTP timeout expires.
        $this->extendExecutionTime($config['timeout']);

        if ($applyToProduct) {
            if ($productId === null) {
                throw new RuntimeException(
                    'product_id wajib diisi jika apply_to_product bernilai true.',
                    422
                );
            }

            /** @var Product $targetProduct */
            $targetProduct = Product::query()
                ->with('category')
                ->findOrFail($productId);

            $namaBarang = trim($targetProduct->nama_barang);

            // Bangun prompt sepenuhnya dari atribut produk asli di database untuk mencegah confused-deputy prompt injection.
            $requestBody = array_filter([
                'nama_barang' => $namaBarang,
                'kategori' => $targetProduct->category?->name,
                'harga' => $targetProduct->harga,
                'satuan' => $targetProduct->satuan,
            ], static fn ($value) => $value !== null && $value !== '');
        } else {
            $namaBarang = trim((string) ($payload['nama_barang'] ?? ''));

            if ($namaBarang === '') {
                throw new RuntimeException(
                    'Nama barang tidak boleh kosong.',
                    422
                );
            }

            // Prepare product information for preview generation (does not mutate DB).
            // Keep numeric zero values such as harga = 0.
            $requestBody = array_filter([
                'nama_barang' => $namaBarang,
                'kategori' => $payload['kategori'] ?? null,
                'harga' => $payload['harga'] ?? null,
                'satuan' => $payload['satuan'] ?? null,
                'merek' => $payload['merek'] ?? null,
                'tipe' => $payload['tipe'] ?? null,
            ], static fn ($value) => $value !== null && $value !== '');
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout($config['timeout'])
                ->acceptJson()
                ->post(
                    $config['base_url'].'/generate-description',
                    $requestBody
                );
        } catch (ConnectionException $e) {
            Log::error('Failed to connect to upstream AI service.', [
                'operation' => 'generate-description',
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'Layanan AI sedang tidak dapat dihubungi atau waktu tunggu terlampaui. Silakan coba lagi nanti.',
                503,
                $e
            );
        }

        if ($response->failed()) {
            $this->handleAiResponseError($response, 'generate-description');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                'Respons Generative AI tidak valid.',
                502
            );
        }

        $description = mb_substr(trim((string) (
            $data['deskripsi']
            ?? $data['description']
            ?? $data['output_result']
            ?? ''
        )), 0, Product::MAX_DESCRIPTION_LENGTH);

        if ($description === '') {
            throw new RuntimeException(
                'Respons AI tidak berisi teks deskripsi.',
                502
            );
        }

        $modelName = isset($data['model_name']) || isset($data['model'])
            ? mb_substr((string) ($data['model_name'] ?? $data['model']), 0, 100)
            : null;

        // Record generated description in AI logs.
        $aiLog = AiLog::query()->create([
            'product_id' => $productId,
            'ai_type' => 'GEN_AI_DESCRIPTION',
            'input_text' => $namaBarang,
            'output_result' => $description,
            'confidence_score' => null,
            'model_name' => $modelName,
        ]);

        // Apply generated description to the authoritative product record if requested.
        $applied = false;

        if ($applyToProduct && $productId !== null) {
            $updated = Product::query()
                ->whereKey($productId)
                ->update([
                    'deskripsi' => $description,
                ]);

            $applied = $updated > 0;
        }

        return [
            'deskripsi' => $description,
            'model_name' => $modelName,
            'applied_to_product' => $applied,
            'ai_log' => $aiLog->load('product'),
        ];
    }

    /**
     * Extract structured supplier receipt / invoice items via FastAPI Gemini Vision.
     *
     * @param  array{image_base64?: string|null, mime?: string|null, text?: string|null}  $payload
     * @return array{
     *     doc_type: string,
     *     supplier: string,
     *     invoice_number: string,
     *     date: string,
     *     printed_total: float|int,
     *     items: list<array<string, mixed>>,
     *     model_name: string|null
     * }
     */
    public function extractReceipt(array $payload): array
    {
        $config = $this->getAiConfiguration();
        $this->extendExecutionTime($config['timeout']);

        $imageBase64 = trim((string) ($payload['image_base64'] ?? ''));
        $text = trim((string) ($payload['text'] ?? ''));

        if ($imageBase64 === '' && $text === '') {
            throw new RuntimeException(
                'Foto faktur atau teks faktur wajib diisi.',
                422
            );
        }

        $categories = Category::query()
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $requestBody = array_filter([
            'image_base64' => $imageBase64 !== '' ? $imageBase64 : null,
            'mime' => ! empty($payload['mime']) ? (string) $payload['mime'] : null,
            'text' => $text !== '' ? $text : null,
            'categories' => $categories !== [] ? $categories : null,
        ], static fn ($value) => $value !== null);

        try {
            $response = Http::connectTimeout(10)
                ->timeout($config['timeout'])
                ->acceptJson()
                ->post(
                    $config['base_url'].'/extract-receipt',
                    $requestBody
                );
        } catch (ConnectionException $e) {
            Log::error('Failed to connect to upstream AI service.', [
                'operation' => 'extract-receipt',
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'Layanan AI sedang tidak dapat dihubungi atau waktu tunggu terlampaui. Silakan coba lagi nanti.',
                503,
                $e
            );
        }

        if ($response->failed()) {
            $this->handleAiResponseError($response, 'extract-receipt');
        }

        $data = $response->json();

        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
            throw new RuntimeException(
                'Respons ekstraksi faktur AI tidak valid.',
                502
            );
        }

        $docType = (string) ($data['doc_type'] ?? 'tidak_jelas');
        $receiptOrigin = (string) ($data['receipt_origin'] ?? match ($docType) {
            'penjualan' => 'dalam_toko',
            'pembelian_supplier' => 'luar_toko',
            default => 'tidak_jelas',
        });
        $stockDirection = (string) ($data['stock_direction'] ?? match ($docType) {
            'penjualan' => 'OUT',
            'pembelian_supplier' => 'IN',
            default => 'UNKNOWN',
        });

        $totalQty = $data['total_qty'] ?? array_reduce(
            $data['items'],
            static fn (float|int $carry, mixed $item): float|int => $carry + (is_array($item) ? (float) ($item['qty'] ?? 0) : 0),
            0
        );

        return [
            'doc_type' => $docType,
            'receipt_origin' => $receiptOrigin,
            'stock_direction' => $stockDirection,
            'supplier' => (string) ($data['supplier'] ?? ''),
            'invoice_number' => (string) ($data['invoice_number'] ?? ''),
            'date' => (string) ($data['date'] ?? ''),
            'printed_total' => $data['printed_total'] ?? 0,
            'total_qty' => $totalQty,
            'items' => $data['items'],
            'model_name' => isset($data['model_name']) ? (string) $data['model_name'] : null,
        ];
    }
}
