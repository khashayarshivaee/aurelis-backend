<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InstagramMediaRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1', 'max:1000000'],
            'search' => ['nullable', 'string', 'max:160'],
            'type' => ['in:image,video,reel,carousel'],
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'sort' => ['in:newest,oldest'],
        ];
    }
}
