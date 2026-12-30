<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database. Avoids the factory: it needs Faker, a dev
     * dependency that `composer install --no-dev` leaves out in production.
     */
    public function run(): void
    {
        $creator = new User([
            'name' => 'Leonardo da Vinci',
            'email' => 'leonardo@atelier.test',
            'role' => UserRole::Creator,
            'password' => 'password',
        ]);
        $creator->forceFill(['email_verified_at' => now()])->save();
    }
}
