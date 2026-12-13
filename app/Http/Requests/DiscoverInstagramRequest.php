<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DiscoverInstagramRequest extends FormRequest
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
            'access_token' => ['bail', 'required', 'string', 'max:4096', 'regex:/^[A-Za-z0-9._~+\/=-]+$/D'],
        ];
    }
}
