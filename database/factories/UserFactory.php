<?php

namespace Database\Factories;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'uid' => 'usr_'.Str::lower(Str::random(20)),
            'display_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= 'password',
            'role' => User::ROLE_MEMBER,
            'photo_url' => '',
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * User yang juga terdaftar di allowlist `admins`.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => User::ROLE_ADMIN,
        ])->afterCreating(function (User $user): void {
            Admin::query()->updateOrInsert(
                ['uid' => $user->uid],
                [
                    'email' => $user->email,
                    'label' => 'Factory Admin',
                    'added_by' => 'factory',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        });
    }
}
