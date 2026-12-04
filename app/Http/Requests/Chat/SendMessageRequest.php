<?php

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Text may be empty when files are attached: "just a photo" is a normal
            // message once the model can see images.
            'content'   => ['nullable', 'string', 'required_without:files'],
            'preset_id' => 'nullable|integer|exists:ai_presets,id',
            'files'     => ['nullable', 'array', 'max:10'],
            'files.*'   => ['file', 'max:51200'],
        ];
    }

}
