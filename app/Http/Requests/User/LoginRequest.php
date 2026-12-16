<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => 'required|string',
            'password' => 'required|string',
        ];
    }

    /**
     * Ключ ліміту невдалих спроб (config('auth.login_password')): логін + IP, як у Fortify для веб-входу.
     */
    public function throttleKey(): string
    {
        return 'api-login:'.Str::transliterate(Str::lower((string) $this->input('login')).'|'.$this->ip());
    }
}
