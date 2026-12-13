<?php

namespace App\Http\Requests;

class ConnectInstagramRequest extends DiscoverInstagramRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'provider' => ['sometimes', 'required', 'string', 'in:instagram,facebook'],
            'facebook_page_id' => ['bail', 'required_if:provider,facebook', 'prohibited_unless:provider,facebook', 'string', 'regex:/^[1-9][0-9]{0,31}$/D'],
            'instagram_user_id' => ['bail', 'required', 'string', 'regex:/^[1-9][0-9]{0,31}$/D'],
        ];
    }
}
