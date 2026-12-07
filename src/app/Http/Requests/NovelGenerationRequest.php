<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NovelGenerationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'idea' => ['required', 'string', 'min:10', 'max:20000'],
            'ai_brain_id' => ['required', 'integer', 'exists:ai_brains,id'],
        ];
    }
}
