<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublishingRequest extends FormRequest
{
    public function rules(): array
    {
        $action = $this->route('action', 'create');
        $rules = $action === 'create' ? ['identity' => 'required|string|max:96', 'type' => 'required|in:post,story,reel,carousel'] : ['revision' => 'required|integer|min:1'];

        return $rules + match ($action) {
            'create','save','schedule','publish' => ['caption' => ['nullable', 'string', 'max:2200', function (string $key, mixed $value, \Closure $fail): void {
                if (is_string($value) && (substr_count($value, '#') > 30 || substr_count($value, '@') > 20)) {
                    $fail('Use up to 30 hashtags and 20 mentions.');
                }
            }]] + ($action === 'schedule' ? ['scheduled_at' => 'required|date_format:Y-m-d\TH:i'] : []),
            'upload' => ['file' => 'required|file|max:'.(1024 * max(config('publishing.video_mb'), config('publishing.image_mb')))],
            'remove' => ['asset_id' => 'required|integer|min:1'],
            'order' => ['ids' => 'required|array|list|min:1|max:10', 'ids.*' => 'integer|distinct|min:1'],
            default => []
        };
    }
}
