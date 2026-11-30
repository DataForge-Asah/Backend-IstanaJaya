<?php

namespace App\Services;

use App\Models\AiLog;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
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

        $timeout = max(
            5,
            (int) config('services.ai_service.timeout', 120)
        );

        if ($baseUrl === '') {
            throw new RuntimeException(
                'URL AI Service belum dikonfigurasi.',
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
            set_time_limit(max(180, $httpTimeout + 30));
        }
    }

    /**
     * Handle unsuccessful FastAPI responses.
     */
    private function handleAiResponseError(Response $response): never
    {
        $status = $response->status();
        $detail = $response->json('detail');

        $message = 'Layanan AI mengembalikan error (HTTP '.$status.').';

        if (is_string($detail) && $detail !== '') {
            $message .= ' '.$detail;
        } elseif (is_array($detail)) {
            $message .= ' '.json_encode(
                $detail,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        $exceptionCode = in_array($status, [429, 503, 504], true)
            ? 503
            : 502;

        throw new RuntimeException($message, $exceptionCode);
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
            throw new RuntimeException(
                'Layanan AI FastAPI tidak dapat dihubungi. '
                .'Pastikan server AI berjalan pada port 8001.',
                503,
                $e
            );
        }

        if ($response->failed()) {
            $this->handleAiResponseError($response);
        }

        $data = $response->json();

        if (!is_array($data)) {
            throw new RuntimeException(
                'Respons klasifikasi AI tidak valid.',
                502
            );
        }

        $predictedCategory = trim((string) (
            $data['predicted_category']
            ?? $data['category']
            ?? $data['kategori']
            ?? $data['label']
            ?? ''
        ));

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
            ? round((float) $confidenceRaw, 4)
            : null;

        $modelName = isset($data['model_name']) || isset($data['model'])
            ? (string) ($data['model_name'] ?? $data['model'])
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
     * @param array<string, mixed> $payload
     *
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

        $namaBarang = trim((string) ($payload['nama_barang'] ?? ''));

        if ($namaBarang === '') {
            throw new RuntimeException(
                'Nama barang tidak boleh kosong.',
                422
            );
        }

        // Prepare product information for FastAPI / Gemini.
        // Keep numeric zero values such as harga = 0.
        $requestBody = array_filter([
            'nama_barang' => $namaBarang,
            'kategori' => $payload['kategori'] ?? null,
            'harga' => $payload['harga'] ?? null,
            'satuan' => $payload['satuan'] ?? null,
            'merek' => $payload['merek'] ?? null,
            'tipe' => $payload['tipe'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');

        try {
            $response = Http::connectTimeout(10)
                ->timeout($config['timeout'])
                ->acceptJson()
                ->post(
                    $config['base_url'].'/generate-description',
                    $requestBody
                );
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                'Layanan AI FastAPI tidak dapat dihubungi atau waktu '
                .'tunggu koneksi terlampaui. Pastikan server AI berjalan '
                .'pada port 8001.',
                503,
                $e
            );
        }

        if ($response->failed()) {
            $this->handleAiResponseError($response);
        }

        $data = $response->json();

        if (!is_array($data)) {
            throw new RuntimeException(
                'Respons Generative AI tidak valid.',
                502
            );
        }

        $description = trim((string) (
            $data['deskripsi']
            ?? $data['description']
            ?? $data['output_result']
            ?? ''
        ));

        if ($description === '') {
            throw new RuntimeException(
                'Respons Gemini tidak berisi teks deskripsi.',
                502
            );
        }

        $modelName = isset($data['model_name']) || isset($data['model'])
            ? (string) ($data['model_name'] ?? $data['model'])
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

        // Apply generated description to an existing product if requested.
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
}
