<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class DiamondCatalogRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->routeIs('jewellery.weights.replace')) {
            return [
                'weight_ids' => ['present', 'array', 'list'],
                'weight_ids.*' => ['bail', 'integer:strict', 'min:1', 'distinct:strict', Rule::exists('diamond_weights', 'id')],
            ];
        }

        $creating = $this->isMethod('post');
        $presence = $creating ? ['required'] : ['sometimes', 'required'];
        $rules = [
            'sort_order' => 'sometimes|integer:strict|min:0|max:2147483647',
            'is_active' => 'sometimes|boolean:strict',
        ];

        if ($this->routeIs('jewellery.shapes.*')) {
            return $rules + [
                'name' => [...$presence, 'string', 'max:100'],
                'slug' => $creating ? ['required', 'string', 'max:100', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('diamond_shapes')] : 'missing',
                'icon_key' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            ];
        }

        $unique = Rule::unique('diamond_weights');
        if (! $creating) {
            $unique->ignore($this->route('weight'));
        }

        return $rules + [
            'carat_hundredths' => ['bail', ...$presence, 'integer:strict', 'min:1', 'max:2147483647', $unique],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->all() === []) {
                $validator->errors()->add('body', 'At least one field is required.');
            }
            foreach (array_diff_key($this->all(), $this->rules()) as $field => $value) {
                $validator->errors()->add($field, 'Unexpected field.');
            }
        }];
    }
}
