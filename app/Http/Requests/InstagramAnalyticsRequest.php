<?php

namespace App\Http\Requests;

use App\Services\Instagram\InsightRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InstagramAnalyticsRequest extends FormRequest
{
    public function rules(): array
    {
        if (! $this->is('*/content', '*/overview', '*/sync')) {
            return [];
        }
        if ($this->is('*/content')) {
            return ['sort' => [Rule::in(InsightRegistry::SORT)], 'type' => ['in:image,video,reel,carousel'], 'page' => ['integer', 'min:1', 'max:100000']];
        }
        $date = ['date_format:Y-m-d', 'after_or_equal:'.today()->subDays(90)->toDateString(), 'before:today'];

        return ['days' => ['integer', 'in:7,14,30', 'prohibits:from,to'], 'from' => ['required_with:to', ...$date], 'to' => ['required_with:from', ...$date, 'after_or_equal:from']];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if (array_diff(array_keys($this->all()), array_keys($this->rules()))) {
                $validator->errors()->add('query', 'Unexpected analytics filter.');
            }
            if (! $validator->errors()->any() && $this->filled('from') && $this->date('from')->diffInDays($this->date('to')) >= 30) {
                $validator->errors()->add('to', 'Select at most 30 complete UTC days.');
            }
        }];
    }

    public function range(): array
    {
        return [$this->validated('from') ?? today()->subDays((int) $this->validated('days', 7))->toDateString(), $this->validated('to') ?? today()->subDay()->toDateString()];
    }
}
