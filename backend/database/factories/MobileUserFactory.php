<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MobileUser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<MobileUser>
 */
class MobileUserFactory extends Factory
{
    protected $model = MobileUser::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->unique()->numerify('##########'),
            'password' => Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }
}