<?php

namespace App\Http\Requests\Mobile;

use Illuminate\Foundation\Http\FormRequest;

/** POST /mobile/refresh { refresh_token, device_id } */
class MobileRefreshRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'refresh_token' => ['required', 'string', 'max:200'],
            'device_id' => ['required', 'string', 'max:100'],
        ];
    }
}
