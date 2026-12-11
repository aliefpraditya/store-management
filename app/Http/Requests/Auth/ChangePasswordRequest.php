<?php

namespace App\Http\Requests\Auth;

use App\Services\AppSettingService;
use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => [
                'required', 'string', 'min:'.app(AppSettingService::class)->passwordMinLength(),
                'confirmed', 'different:current_password',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'Isi password saat ini.',
            'current_password.current_password' => 'Password saat ini salah.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password minimal :min karakter.',
            'password.confirmed' => 'Ulangi password baru dengan sama persis.',
            'password.different' => 'Password baru harus berbeda dari yang sekarang.',
        ];
    }
}
