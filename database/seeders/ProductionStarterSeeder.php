<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

class ProductionStarterSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array{name: mixed, email: mixed, password: mixed, phone: mixed} $settings */
        $settings = config('initial_setup.super_admin', []);

        $name = trim((string) ($settings['name'] ?? ''));
        $email = Str::lower(trim((string) ($settings['email'] ?? '')));
        $password = (string) ($settings['password'] ?? '');
        $phone = trim((string) ($settings['phone'] ?? '')) ?: null;

        $missing = collect([
            'STARTER_ADMIN_NAME' => $name,
            'STARTER_ADMIN_EMAIL' => $email,
            'STARTER_ADMIN_PASSWORD' => $password,
        ])->filter(fn (string $value): bool => $value === '')->keys()->all();

        if ($missing !== []) {
            throw new RuntimeException(
                'Configure as variaveis obrigatorias do Super Admin no .env: '.implode(', ', $missing)
            );
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('STARTER_ADMIN_EMAIL deve conter um endereco de e-mail valido.');
        }

        $superAdmin = User::query()->firstOrNew(['email' => $email]);

        $superAdmin->forceFill([
            'organization_id' => null,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => $password,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'is_platform_admin' => true,
            'email_verified_at' => $superAdmin->email_verified_at ?? now(),
        ])->save();
    }
}
