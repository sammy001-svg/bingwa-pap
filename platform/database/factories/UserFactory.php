<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '2547'.fake()->unique()->numerify('########'),
            'phone_verified_at' => now(),
            'password' => 'password-123',
        ];
    }

    public function role(Role $role): static
    {
        return $this->state(['role' => $role]);
    }
}
