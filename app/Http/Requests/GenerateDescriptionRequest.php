<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

class GenerateDescriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) ($this->user()?->is_active ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $applyToProduct = $this->boolean('apply_to_product');

        return [
            'nama_barang' => [$applyToProduct ? 'nullable' : 'required', 'string', 'min:2', 'max:150'],
            'kategori' => ['nullable', 'string', 'max:100'],
            'harga' => ['nullable', 'integer', 'min:0', 'max:'.Product::MAX_INT_VALUE],
            'satuan' => ['nullable', 'string', 'max:30'],

            // Informasi tambahan produk untuk Gemini AI (hanya dipakai saat pratinjau/non-apply)
            'merek' => ['nullable', 'string', 'max:100'],
            'tipe' => ['nullable', 'string', 'max:100'],

            'product_id' => [$applyToProduct ? 'required' : 'nullable', 'integer', 'exists:products,id'],
            'apply_to_product' => ['sometimes', 'boolean'],
        ];
    }
}
