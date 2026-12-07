<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) ($this->user()?->is_active ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('change_type') && is_string($this->input('change_type'))) {
            $this->merge(['change_type' => strtoupper(trim($this->input('change_type')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $minAmount = in_array($this->input('change_type'), ['IN', 'OUT'], true) ? 1 : 0;

        return [
            'change_type' => ['required', 'string', Rule::in(['IN', 'OUT', 'OPNAME'])],
            'amount' => ['required', 'integer', "min:{$minAmount}", 'max:'.Product::MAX_INT_VALUE],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
