<?php

namespace App\Domain\Identity;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

final class Registration
{
    public static function normalizePhone(mixed $phone): mixed
    {
        if (! is_string($phone)) {
            return $phone;
        }

        $phone = trim($phone);
        if (str_starts_with($phone, '08')) {
            return '+62'.substr($phone, 1);
        }
        if (str_starts_with($phone, '62')) {
            return '+'.$phone;
        }

        return $phone;
    }

    public static function phoneRules(): array
    {
        return ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'];
    }

    public static function passwordRules(): array
    {
        return ['required', 'string', 'min:12', 'max:72', function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail('Password must not exceed 72 bytes.');
            }
        }];
    }

    public static function create(array $input): User
    {
        $input['phone'] = self::normalizePhone($input['phone'] ?? null);
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:160'],
            'phone' => self::phoneRules(),
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'password' => [...self::passwordRules(), 'confirmed'],
        ])->validate();

        return User::create([
            'name' => $data['name'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'password' => Hash::make($data['password']),
        ]);
    }
}
