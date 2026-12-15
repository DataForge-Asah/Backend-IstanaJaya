<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ExtractReceiptRequest extends FormRequest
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
        return [
            'image_base64' => ['nullable', 'string', 'max:15000000'],
            'mime' => ['nullable', 'string', 'max:50'],
            'text' => ['nullable', 'string', 'max:50000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hasImage = trim((string) $this->input('image_base64', '')) !== '';
            $hasText = trim((string) $this->input('text', '')) !== '';

            if (! $hasImage && ! $hasText) {
                $validator->errors()->add('image_base64', 'Foto faktur atau teks faktur wajib diisi.');
            }
        });
    }
}
