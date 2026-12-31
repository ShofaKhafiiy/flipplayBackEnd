<?php

namespace App\Http\Requests;

use App\Models\MediaProposal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'title' => is_string($this->title) ? trim($this->title) : $this->title,
            'reason' => is_string($this->reason) ? trim($this->reason) : $this->reason,
        ]);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::in(MediaProposal::ALLOWED_TYPES)],
            'reason' => ['required', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Judul usulan wajib diisi dan tidak boleh hanya spasi.',
            'title.string' => 'Judul usulan harus berupa teks.',
            'title.max' => 'Judul usulan maksimal 100 karakter.',
            'type.required' => 'Jenis media wajib dipilih.',
            'type.in' => 'Jenis media harus salah satu dari: Anime, Manga, Drama, Light Novel.',
            'reason.required' => 'Alasan usulan wajib diisi dan tidak boleh hanya spasi.',
            'reason.string' => 'Alasan usulan harus berupa teks.',
            'reason.max' => 'Alasan usulan maksimal 200 karakter.',
        ];
    }
}
