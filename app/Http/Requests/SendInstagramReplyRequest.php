<?php

namespace App\Http\Requests;

use App\Services\Instagram\ReplyMedia;
use Illuminate\Foundation\Http\FormRequest;

class SendInstagramReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('administrator');
    }

    public function rules(): array
    {
        return [
            'client_id' => 'required|uuid:4',
            'generation' => 'required|string|size:64',
            'retry_attempt' => 'sometimes|integer|min:1',
            'recipient' => 'missing', 'recipient_id' => 'missing', 'url' => 'missing',
            'text' => ['bail', 'required_without:attachment', 'prohibits:attachment', 'string', function ($key, $text, $fail) {
                if (strlen($text) > 1000 || ! preg_match('/[^\s\p{Z}\p{C}]/u', $text)) {
                    $fail('Enter a message of up to 1,000 UTF-8 bytes.');
                }
            }],
            'attachment' => ['bail', 'required_without:text', 'file', 'max:25600', function ($key, $file, $fail) {
                if (! ReplyMedia::valid($file)) {
                    $fail('Choose a JPEG or PNG up to 8 MB, or a supported video up to 25 MB.');
                }
            }],
        ];
    }
}
