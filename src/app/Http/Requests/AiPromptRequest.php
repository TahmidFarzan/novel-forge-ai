<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AiPromptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'The name field is required.',
            'name.string' => 'The name must be a string.',
            'name.max' => 'The name may not be greater than 255 characters.',
            'name.unique' => 'The name has already been taken.',
            'prompt.required' => 'The prompt field is required.',
            'prompt.string' => 'The prompt must be a string.',
        ];
    }
}
