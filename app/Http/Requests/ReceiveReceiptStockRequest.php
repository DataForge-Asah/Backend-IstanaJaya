<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveReceiptStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'owner' && ($this->user()?->is_active ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'doc_type' => ['sometimes', 'string', Rule::in(['pembelian_supplier', 'penjualan'])],
            'direction' => ['sometimes', 'string', Rule::in(['IN', 'OUT'])],
            'supplier' => ['nullable', 'string', 'max:150'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'string', 'max:30'],
            'force' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.action' => ['required', 'string', Rule::in(['match', 'new'])],
            'lines.*.kode' => ['required_if:lines.*.action,match', 'nullable', 'string', 'max:8'],
            'lines.*.name' => ['required', 'string', 'max:150'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.Product::MAX_INT_VALUE],
            'lines.*.unit' => ['nullable', 'string', 'max:30'],
            'lines.*.category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'lines.*.category' => ['nullable', 'string', 'max:100'],
            'lines.*.selling_price' => ['nullable', 'integer', 'min:0', 'max:'.Product::MAX_INT_VALUE],
            'lines.*.lokasi_rak' => ['nullable', 'string', 'max:50'],
            'lines.*.deskripsi' => ['nullable', 'string', 'max:'.Product::MAX_DESCRIPTION_LENGTH],
        ];
    }
}
