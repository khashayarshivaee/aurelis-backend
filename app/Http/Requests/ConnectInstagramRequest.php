<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConnectInstagramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('administrator');
    }

    public function validationData(): array
    {
        // Credentials must be supplied in the JSON body, never in the query string.
        return $this->isJson() ? $this->json()->all() : [];
    }

    public function rules(): array
    {
        return [
            'instagram_user_id' => ['bail', 'required', 'string', 'regex:/^[1-9][0-9]{0,31}$/D'],
            'access_token' => ['bail', 'required', 'string', 'max:4096', 'regex:/^[A-Za-z0-9._~+\/=-]+$/D'],
            'token_expires_at' => ['nullable', 'date_format:Y-m-d\TH:i:s.v\Z', 'after:now'],
        ];
    }
}
